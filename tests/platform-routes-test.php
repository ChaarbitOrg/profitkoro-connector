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
	use ProfitKoro\Connector\Products;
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

	class WC_Product {

		public function __construct(
			private int $id,
			private string $name,
			private string $price,
			private string $status = 'publish'
		) {}

		public function get_id(): int {
			return $this->id;
		}

		public function get_name(): string {
			return $this->name;
		}

		public function get_type(): string {
			return 'simple';
		}

		public function get_price(): string {
			return $this->price;
		}

		public function get_status(): string {
			return $this->status;
		}

		public function is_in_stock(): bool {
			return true;
		}
	}

	class WC_Product_Variable extends WC_Product {

		public function get_type(): string {
			return 'variable';
		}

		public function get_variation_price( string $end ): string {
			return 'min' === $end ? '500' : '900';
		}
	}

	const PRODUCT_LINKS = [
		'https://shop.test/product/charger/' => 1,
		'https://shop.test/product/shirt/'   => 2,
		'https://shop.test/product/draft/'   => 3,
		'https://shop.test/product/unpriced/' => 4,
		'https://shop.test/about/'           => 5,
	];

	function url_to_postid( string $url ): int {
		return PRODUCT_LINKS[ $url ] ?? 0;
	}

	const OBJECT = 'OBJECT';

	class WP_Post {

		public function __construct( public int $ID ) {}
	}

	function home_url(): string {
		return 'https://shop.test';
	}

	function wp_parse_url( string $url, int $component ) {
		return parse_url( $url, $component );
	}

	function get_page_by_path( string $path, string $output, string $type ): ?WP_Post {
		return 'old-charger' === $path && 'product' === $type ? new WP_Post( 1 ) : null;
	}

	function get_permalink( int $id ): string {
		return (string) array_search( $id, PRODUCT_LINKS, true );
	}

	function wc_get_product( int $id ) {
		return [
			1 => new WC_Product( 1, 'Fast &amp; small charger', '1150' ),
			2 => new WC_Product_Variable( 2, 'Shirt', '500' ),
			3 => new WC_Product( 3, 'Draft', '100', 'draft' ),
			4 => new WC_Product( 4, 'Unpriced', '' ),
		][ $id ] ?? false;
	}

	// The test store's prices include 15% tax.
	function wc_get_price_excluding_tax( WC_Product $product, array $args ): float {
		return (float) $args['price'] / 1.15;
	}

	function wc_format_decimal( $number, $decimals, bool $trim_zeros ): string {
		return number_format( (float) $number, $decimals, '.', '' );
	}

	function get_woocommerce_currency(): string {
		return 'BDT';
	}

	function wc_get_product_term_ids( int $product_id, string $taxonomy ): array {
		return 1 === $product_id ? [ 34 ] : [];
	}

	function get_ancestors( int $id, string $type, string $kind ): array {
		return 34 === $id ? [ 12 ] : [];
	}

	function get_term( int $id, string $taxonomy ): ?WP_Term {
		foreach ( get_terms( [] ) as $term ) {
			if ( $id === $term->term_id ) {
				return $term;
			}
		}
		return null;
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

	function signed_request( string $prefix, ?string $signature = null, string $body = '{"request_id":"r1"}' ): WP_REST_Request {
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
	require_once dirname( __DIR__ ) . '/includes/class-payload-builder.php';
	require_once dirname( __DIR__ ) . '/includes/class-products.php';

	Ping::register_route();
	Categories::register_route();
	Products::register_route();
	$expected = [
		'pk-connector/v1/ping',
		'cpa-connector/v1/ping',
		'pk-connector/v1/categories',
		'cpa-connector/v1/categories',
		'pk-connector/v1/product',
		'cpa-connector/v1/product',
	];
	check( $expected === array_keys( $routes ), 'Every route answers at the new and the old address.' );

	check( null === Ping::authenticate( signed_request( 'x_pk' ) ), 'Requests signed with the new header names are accepted.' );
	check( null === Ping::authenticate( signed_request( 'x_cpa' ) ), 'Requests signed with the old header names are accepted.' );
	check( 401 === Ping::authenticate( signed_request( 'x_pk', 'wrong' ) )->status, 'A wrong signature is refused.' );
	check( 401 === Ping::authenticate( signed_request( 'x_other' ) )->status, 'A request without signature headers is refused.' );

	$answer = Categories::handle( signed_request( 'x_pk' ) )->data;
	$links  = array_column( $answer['categories'], 'url', 'id' );
	check( 'https://shop.test/product-category/gadgets/' === $links['12'], 'A category carries its page address.' );
	check( 'https://shop.test/product-category/chargers/' === $links['34'], 'A subcategory carries its own page address.' );
	check( null === $links['56'], 'A category without a page has no address.' );

	function look_up( string $url ): WP_REST_Response {
		return Products::handle( signed_request( 'x_pk', null, (string) json_encode( [ 'url' => $url ] ) ) );
	}

	$product = look_up( 'https://shop.test/product/charger/' )->data['product'];
	check( 'Fast & small charger' === $product['name'], 'The product name is plain text.' );
	check( [ '1000.00', '1000.00' ] === [ $product['price_min'], $product['price_max'] ], 'Prices leave out tax.' );
	check(
		[ 34 => 2, 12 => 1 ] === array_column( $product['categories'], 'depth', 'id' ),
		'A product carries its category and the parent category.'
	);
	$shirt = look_up( 'https://shop.test/product/shirt/' )->data['product'];
	check( [ '434.78', '782.61' ] === [ $shirt['price_min'], $shirt['price_max'] ], 'A product with options carries its price range.' );
	check( null === look_up( 'https://shop.test/product/unpriced/' )->data['product']['price_min'], 'A product without a price has none.' );

	check( 200 === look_up( 'https://www.shop.test/product/old-charger/?ref=a' )->status, 'The default product address still finds the product.' );
	check( 404 === look_up( 'https://other.test/product/old-charger/' )->status, 'Another site\'s product is not found.' );
	foreach ( [ 'product/draft/', 'about/', 'product/missing/' ] as $path ) {
		check( 404 === look_up( 'https://shop.test/' . $path )->status, $path . ' is not a published product.' );
	}
	check( 400 === Products::handle( signed_request( 'x_pk' ) )->status, 'A request without a link is refused.' );
	check( 401 === Products::handle( signed_request( 'x_pk', 'wrong' ) )->status, 'An unsigned product request is refused.' );

	echo 'Platform route tests passed.' . PHP_EOL;
}
