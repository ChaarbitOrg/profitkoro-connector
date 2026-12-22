<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

use WC_Product;
use WC_Product_Variable;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Products {

	public const REST_ROUTE = '/product';

	public static function init(): void {
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
	}

	public static function register_route(): void {
		foreach ( Ping::REST_NAMESPACES as $namespace ) {
			register_rest_route(
				$namespace,
				self::REST_ROUTE,
				[
					'methods'             => 'POST',
					'callback'            => [ __CLASS__, 'handle' ],
					// Signed by the platform and checked in handle(), like the ping route.
					'permission_callback' => '__return_true',
				]
			);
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

		$prices = self::prices( $product );
		return new WP_REST_Response(
			[
				'status'    => 'ok',
				'connector' => VERSION,
				'product'   => [
					'product_id' => (string) $product->get_id(),
					'type'       => $product->get_type(),
					'name'       => html_entity_decode( $product->get_name(), ENT_QUOTES, 'UTF-8' ),
					'permalink'  => get_permalink( $product->get_id() ),
					'currency'   => get_woocommerce_currency(),
					'price_min'  => $prices[0],
					'price_max'  => $prices[1],
					'in_stock'   => $product->is_in_stock(),
					'categories' => PayloadBuilder::product_categories( $product->get_id() ),
				],
			]
		);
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
	private static function prices( WC_Product $product ): array {
		$raw = $product instanceof WC_Product_Variable
			? [ $product->get_variation_price( 'min' ), $product->get_variation_price( 'max' ) ]
			: [ $product->get_price(), $product->get_price() ];

		return array_map(
			static fn( $price ) => is_numeric( $price )
				? PayloadBuilder::money( wc_get_price_excluding_tax( $product, [ 'price' => $price ] ) )
				: null,
			$raw
		);
	}
}
