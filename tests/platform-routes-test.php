<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector {

	const VERSION = '0.0.0';

	class Settings {

		public static function is_configured(): bool {
			return true;
		}

		public static function store_key(): string {
			return 'test-store-key';
		}
	}

	class Transmitter {

		public static function sign( string $timestamp, string $body ): string {
			return hash_hmac( 'sha256', $timestamp . '.' . $body, 'test-secret' );
		}
	}
}

namespace {

	use ProfitKoro\Connector\Categories;
	use ProfitKoro\Connector\Ping;
	use ProfitKoro\Connector\Transmitter;

	if ( PHP_SAPI !== 'cli' ) {
		exit;
	}

	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {}

	class WP_Term {

		public function __construct(
			public int $term_id,
			public string $name,
			public string $slug,
			public int $parent,
			public int $count
		) {}
	}

	class WP_REST_Request {

		public function __construct( private array $headers, private string $body ) {}

		public function get_header( string $name ): ?string {
			return $this->headers[ $name ] ?? null;
		}

		public function get_body(): string {
			return $this->body;
		}
	}

	class WP_REST_Response {

		public function __construct( public $data, public int $status = 200 ) {}
	}

	$routes = [];

	function register_rest_route( string $namespace, string $route, array $args ): void {
		global $routes;
		$routes[ $namespace . $route ] = $args;
	}

	function get_terms( array $args ): array {
		return [
			new WP_Term( 12, 'Gadgets', 'gadgets', 0, 9 ),
			new WP_Term( 34, 'Chargers &amp; cables', 'chargers', 12, 3 ),
			new WP_Term( 56, 'Broken', 'broken', 0, 0 ),
		];
	}

	function get_term_link( WP_Term $term ) {
		return 56 === $term->term_id ? new WP_Error() : 'https://shop.test/product-category/' . $term->slug . '/';
	}

	function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
			exit( 1 );
		}
	}

	function signed_request( string $prefix, ?string $signature = null ): WP_REST_Request {
		$body      = '{"request_id":"r1"}';
		$timestamp = (string) time();
		return new WP_REST_Request(
			[
				$prefix . '_store_key' => 'test-store-key',
				$prefix . '_timestamp' => $timestamp,
				$prefix . '_signature' => $signature ?? Transmitter::sign( $timestamp, $body ),
			],
			$body
		);
	}

	require_once dirname( __DIR__ ) . '/includes/class-ping.php';
	require_once dirname( __DIR__ ) . '/includes/class-categories.php';

	Ping::register_route();
	Categories::register_route();
	$expected = [ 'pk-connector/v1/ping', 'cpa-connector/v1/ping', 'pk-connector/v1/categories', 'cpa-connector/v1/categories' ];
	check( $expected === array_keys( $routes ), 'Both routes answer at the new and the old address.' );

	check( null === Ping::authenticate( signed_request( 'x_pk' ) ), 'Requests signed with the new header names are accepted.' );
	check( null === Ping::authenticate( signed_request( 'x_cpa' ) ), 'Requests signed with the old header names are accepted.' );
	check( 401 === Ping::authenticate( signed_request( 'x_pk', 'wrong' ) )->status, 'A wrong signature is refused.' );
	check( 401 === Ping::authenticate( signed_request( 'x_other' ) )->status, 'A request without signature headers is refused.' );

	$answer = Categories::handle( signed_request( 'x_pk' ) )->data;
	$links  = array_column( $answer['categories'], 'url', 'id' );
	check( 'https://shop.test/product-category/gadgets/' === $links['12'], 'A category carries its page address.' );
	check( 'https://shop.test/product-category/chargers/' === $links['34'], 'A subcategory carries its own page address.' );
	check( null === $links['56'], 'A category without a page has no address.' );

	echo 'Platform route tests passed.' . PHP_EOL;
}
