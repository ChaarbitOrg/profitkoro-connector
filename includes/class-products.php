<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

use WC_Product;
use WC_Product_Variable;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Products {

	public const REST_ROUTE      = '/product';
	public const LIST_REST_ROUTE = '/products';

	private const MAX_PER_PAGE    = 100;
	private const AFTER_ID_FILTER = 'profitkoro_after_id';

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
	}

	public static function register_route(): void {
		foreach ( Ping::REST_NAMESPACES as $namespace ) {
			foreach ( [ self::REST_ROUTE => 'handle', self::LIST_REST_ROUTE => 'handle_list' ] as $route => $handler ) {
				register_rest_route(
					$namespace,
					$route,
					[
						'methods'             => 'POST',
						'callback'            => [ __CLASS__, $handler ],
						// Signed by the platform and checked in the handler, like the ping route.
						'permission_callback' => '__return_true',
					]
				);
			}
		}
	}

	public static function handle( WP_REST_Request $request ): WP_REST_Response {
		$refused = Ping::authenticate( $request );
		if ( null !== $refused ) {
			return $refused;
		}

		$data = json_decode( (string) $request->get_body(), true );
		$url  = is_array( $data ) && is_string( $data['url'] ?? null ) ? trim( $data['url'] ) : '';
		if ( '' === $url ) {
			return new WP_REST_Response( [ 'status' => 'bad_request', 'detail' => 'The request carried no product link.' ], 400 );
		}

		$product_id = url_to_postid( $url ) ?: self::id_from_default_address( $url );
		$product    = $product_id ? wc_get_product( $product_id ) : null;
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() ) {
			return new WP_REST_Response( [ 'status' => 'not_found', 'detail' => 'No published product has this link.' ], 404 );
		}

		return new WP_REST_Response(
			[
				'status'    => 'ok',
				'connector' => VERSION,
				'currency'  => get_woocommerce_currency(),
				'product'   => self::describe( $product ),
			]
		);
	}

	public static function handle_list( WP_REST_Request $request ): WP_REST_Response {
		$refused = Ping::authenticate( $request );
		if ( null !== $refused ) {
			return $refused;
		}

		$data           = json_decode( (string) $request->get_body(), true );
		$data           = is_array( $data ) ? $data : [];
		$per_page       = min( self::MAX_PER_PAGE, max( 1, (int) ( $data['per_page'] ?? self::MAX_PER_PAGE ) ) );
		$category_id    = (int) ( $data['category_id'] ?? 0 );
		$modified_after = $data['modified_after'] ?? null;
		if ( null !== $modified_after ) {
			$modified_after = is_string( $modified_after ) ? strtotime( $modified_after ) : false;
			if ( false === $modified_after ) {
				return new WP_REST_Response( [ 'status' => 'bad_request', 'detail' => 'modified_after is not a date.' ], 400 );
			}
		}

		$posts    = self::find_posts( (int) ( $data['after_id'] ?? 0 ), $per_page + 1, $category_id, $modified_after );
		$has_more = count( $posts ) > $per_page;
		$posts    = array_slice( $posts, 0, $per_page );
		$last     = end( $posts );

		$products = [];
		foreach ( $posts as $post ) {
			$product = wc_get_product( $post->ID );
			if ( $product instanceof WC_Product ) {
				$products[] = self::describe( $product );
			}
		}

		return new WP_REST_Response(
			[
				'status'        => 'ok',
				'connector'     => VERSION,
				'currency'      => get_woocommerce_currency(),
				'products'      => $products,
				'next_after_id' => $has_more && $last ? $last->ID : null,
			]
		);
	}

	// Pages continue from the last ID because page numbers skip products when one is deleted between two requests.
	private static function find_posts( int $after_id, int $limit, int $category_id, ?int $modified_after ): array {
		$args = [
			'post_type'           => 'product',
			'post_status'         => 'publish',
			'has_password'        => false,
			'posts_per_page'      => $limit,
			'orderby'             => 'ID',
			'order'               => 'ASC',
			'no_found_rows'       => true,
			self::AFTER_ID_FILTER => $after_id,
			'tax_query'           => [
				[
					'taxonomy' => 'product_visibility',
					'field'    => 'name',
					'terms'    => [ 'exclude-from-catalog' ],
					'operator' => 'NOT IN',
				],
			],
		];
		if ( $category_id > 0 ) {
			$args['tax_query'][] = [
				'taxonomy'         => 'product_cat',
				'field'            => 'term_id',
				'terms'            => [ $category_id ],
				'include_children' => true,
			];
		}
		if ( null !== $modified_after ) {
			$args['date_query'] = [
				[
					'column'    => 'post_modified_gmt',
					'after'     => gmdate( 'Y-m-d H:i:s', $modified_after ),
					'inclusive' => true,
				],
			];
		}

		add_filter( 'posts_where', [ __CLASS__, 'filter_after_id' ], 10, 2 );
		$query = new WP_Query( $args );
		remove_filter( 'posts_where', [ __CLASS__, 'filter_after_id' ], 10 );
		return $query->posts;
	}

	public static function filter_after_id( string $where, WP_Query $query ): string {
		global $wpdb;
		$after_id = (int) $query->get( self::AFTER_ID_FILTER );
		return $after_id > 0 ? $where . $wpdb->prepare( " AND {$wpdb->posts}.ID > %d", $after_id ) : $where;
	}

	private static function describe( WC_Product $product ): array {
		$variable = $product instanceof WC_Product_Variable;
		$modified = $product->get_date_modified();

		return [
			'product_id'        => (string) $product->get_id(),
			'type'              => $product->get_type(),
			'sku'               => $product->get_sku(),
			'name'              => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
			'permalink'         => get_permalink( $product->get_id() ),
			'image_url'         => self::image_url( $product, 'woocommerce_single' ),
			'thumbnail_url'     => self::image_url( $product, 'woocommerce_thumbnail' ),
			'price_min'         => self::price( $product, $variable ? $product->get_variation_price( 'min' ) : $product->get_price() ),
			'price_max'         => self::price( $product, $variable ? $product->get_variation_price( 'max' ) : $product->get_price() ),
			'regular_price_min' => self::price( $product, $variable ? $product->get_variation_regular_price( 'min' ) : $product->get_regular_price() ),
			'regular_price_max' => self::price( $product, $variable ? $product->get_variation_regular_price( 'max' ) : $product->get_regular_price() ),
			'on_sale'           => $product->is_on_sale(),
			'in_stock'          => $product->is_in_stock(),
			'categories'        => PayloadBuilder::product_categories( $product->get_id() ),
			'modified_at'       => $modified ? gmdate( 'c', $modified->getTimestamp() ) : null,
		];
	}

	private static function image_url( WC_Product $product, string $size ): ?string {
		$url = $product->get_image_id() ? wp_get_attachment_image_url( (int) $product->get_image_id(), $size ) : false;
		return is_string( $url ) ? $url : null;
	}

	// WordPress redirects the default /product/name/ address after a shop changes its permalink
	// settings, but url_to_postid() does not recognise it.
	private static function id_from_default_address( string $url ): int {
		$host = static fn( string $address ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $address, PHP_URL_HOST ) ) );
		if ( $host( $url ) !== $host( home_url() ) ) {
			return 0;
		}
		if ( ! preg_match( '#/product/([^/]+)/?$#', (string) wp_parse_url( $url, PHP_URL_PATH ), $match ) ) {
			return 0;
		}
		$post = get_page_by_path( $match[1], OBJECT, 'product' );
		return $post instanceof WP_Post ? $post->ID : 0;
	}

	// Without tax, like the line totals reported with an order.
	private static function price( WC_Product $product, $price ): ?string {
		return is_numeric( $price )
			? PayloadBuilder::money( wc_get_price_excluding_tax( $product, [ 'price' => $price ] ) )
			: null;
	}
}
