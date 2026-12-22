<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

use WC_Order;
use WP_REST_Request;
use WP_REST_Response;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Resend {

	public const REST_ROUTE = '/resend-orders';

	private const MAX_PER_PAGE = 50;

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

		$data  = json_decode( (string) $request->get_body(), true );
		$data  = is_array( $data ) ? $data : [];
		$since = is_string( $data['changed_since'] ?? null ) ? strtotime( $data['changed_since'] ) : false;
		if ( false === $since ) {
			return new WP_REST_Response( [ 'status' => 'bad_request', 'detail' => 'changed_since is not a date.' ], 400 );
		}

		$per_page = min( self::MAX_PER_PAGE, max( 1, (int) ( $data['per_page'] ?? self::MAX_PER_PAGE ) ) );
		$after_id = (int) ( $data['after_id'] ?? 0 );
		$waiting  = array_values( array_filter( self::affiliate_order_ids( $since ), static fn( int $id ): bool => $id > $after_id ) );
		$page     = array_slice( $waiting, 0, $per_page );

		$queued = [];
		foreach ( $page as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order instanceof WC_Order && OrderEvents::resend( $order ) ) {
				$queued[] = (string) $order_id;
			}
		}

		return new WP_REST_Response(
			[
				'status'        => 'ok',
				'connector'     => VERSION,
				'queued'        => $queued,
				'next_after_id' => count( $waiting ) > $per_page ? end( $page ) : null,
			]
		);
	}

	/** @return array<int, int> */
	private static function affiliate_order_ids( int $changed_since ): array {
		$ids = wc_get_orders(
			[
				'type'          => 'shop_order',
				// WooCommerce leaves trashed orders out unless they are asked for by name.
				'status'        => [ ...array_keys( wc_get_order_statuses() ), 'trash' ],
				'date_modified' => '>=' . $changed_since,
				'meta_key'      => Settings::META_CLICK_ID,
				'meta_compare'  => 'EXISTS',
				'return'        => 'ids',
				'limit'         => -1,
			]
		);
		$ids = array_map( 'intval', $ids );
		sort( $ids );
		return $ids;
	}
}
