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

		public const META_CLICK_ID = '_cpa_click_id';
	}

	class OrderEvents {

		public static function resend( \WC_Order $order ): bool {
			return 3 !== $order->id;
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
	use ProfitKoro\Connector\Resend;
	use ProfitKoro\Connector\Transmitter;

	if ( PHP_SAPI !== 'cli' ) {
		exit;
	}

	define( 'ABSPATH', __DIR__ . '/' );

	class WP_Error {}

	class WC_Order {

		public function __construct( public int $id ) {}
	}

	function wc_get_order( int $id ): WC_Order {
		return new WC_Order( $id );
	}

	function wc_get_order_statuses(): array {
		return [ 'wc-processing' => 'Processing' ];
	}

	function wc_get_orders( array $args ): array {
		global $order_query;
		$order_query = $args;
		return [ 9, 2, 3, 5 ];
	}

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

		public function is_on_sale(): bool {
			return 1 === $this->id;
		}

		public function get_sku(): string {
			return 'SKU-' . $this->id;
		}

		public function get_regular_price(): string {
			return '' === $this->price ? '' : (string) ( (float) $this->price * 2 );
		}

		public function get_image_id(): int {
			return 1 === $this->id ? 77 : 0;
		}

		public function get_date_modified(): DateTime {
			return new DateTime( '2026-01-02T03:04:05+06:00' );
		}
	}

	class WC_Product_Variable extends WC_Product {

		public function get_type(): string {
			return 'variable';
		}

		public function get_variation_price( string $end ): string {
			return 'min' === $end ? '500' : '900';
		}

		public function get_variation_regular_price( string $end ): string {
			return 'min' === $end ? '600' : '1000';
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

	function wp_get_attachment_image_url( int $id, string $size ): string {
		return "https://shop.test/$id-$size.jpg";
	}

	function add_filter( string $hook, callable $callback, int $priority, int $args ): void {
		global $filters;
		$filters[ $hook ] = $callback;
	}

	function remove_filter( string $hook, callable $callback, int $priority ): void {
		global $filters;
		unset( $filters[ $hook ] );
	}

	class TestDatabase {

		public string $posts = 'wp_posts';

		public function prepare( string $sql, int $value ): string {
			return str_replace( '%d', (string) $value, $sql );
		}
	}

	$wpdb    = new TestDatabase();
	$filters = [];

	class WP_Query {

		public static array $args  = [];
		public static string $where = '';
		public array $posts;

		public function __construct( array $args ) {
			global $filters;
			self::$args  = $args;
			self::$where = $filters['posts_where']( '', $this );
			$after       = preg_match( '/ID > (\d+)/', self::$where, $match ) ? (int) $match[1] : 0;
			$ids         = array_filter( [ 1, 2, 4 ], static fn( int $id ): bool => $id > $after );
			$this->posts = array_map( static fn( int $id ): WP_Post => new WP_Post( $id ), array_slice( array_values( $ids ), 0, $args['posts_per_page'] ) );
		}

		public function get( string $name ) {
			return self::$args[ $name ] ?? '';
		}
	}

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
	require_once dirname( __DIR__ ) . '/includes/class-resend.php';

	Ping::register_route();
	Categories::register_route();
	Products::register_route();
	Resend::register_route();
	$expected = [
		'pk-connector/v1/ping',
		'cpa-connector/v1/ping',
		'pk-connector/v1/categories',
		'cpa-connector/v1/categories',
		'pk-connector/v1/product',
		'pk-connector/v1/products',
		'cpa-connector/v1/product',
		'cpa-connector/v1/products',
		'pk-connector/v1/resend-orders',
		'cpa-connector/v1/resend-orders',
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
	check( [ '2000.00', true ] === [ $product['regular_price_min'], $product['on_sale'] ], 'A product on sale carries its regular price.' );
	check( 'https://shop.test/77-woocommerce_single.jpg' === $product['image_url'], 'A product carries its image.' );
	check( '2026-01-01T21:04:05+00:00' === $product['modified_at'], 'The last change is reported in UTC.' );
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

	function list_products( array $filters ): WP_REST_Response {
		return Products::handle_list( signed_request( 'x_pk', null, (string) json_encode( $filters ) ) );
	}

	$first = list_products( [ 'per_page' => 2 ] )->data;
	check( [ '1', '2' ] === array_column( $first['products'], 'product_id' ), 'A page holds the requested number of products.' );
	check( 2 === $first['next_after_id'], 'A page says where the next one starts.' );
	$second = list_products( [ 'per_page' => 2, 'after_id' => $first['next_after_id'] ] )->data;
	check( [ '4' ] === array_column( $second['products'], 'product_id' ), 'The next page continues after the last product.' );
	check( null === $second['next_after_id'], 'The last page has no next page.' );
	check( null === $second['products'][0]['image_url'], 'A product without an image has none.' );
	check( [] === $filters, 'The paging filter does not stay active.' );

	list_products( [ 'per_page' => 5000, 'category_id' => 12, 'modified_after' => '2026-01-01T06:00:00+06:00' ] );
	check( 101 === WP_Query::$args['posts_per_page'], 'A page is limited to 100 products.' );
	check( [ 12 ] === WP_Query::$args['tax_query'][1]['terms'], 'Products can be limited to a category.' );
	check( '2026-01-01 00:00:00' === WP_Query::$args['date_query'][0]['after'], 'Products can be limited to recent changes.' );
	check( 400 === list_products( [ 'modified_after' => 'not a date' ] )->status, 'An unreadable date is refused.' );
	check( 401 === Products::handle_list( signed_request( 'x_pk', 'wrong' ) )->status, 'An unsigned list request is refused.' );

	function resend( array $filters ): WP_REST_Response {
		return Resend::handle( signed_request( 'x_pk', null, (string) json_encode( $filters ) ) );
	}

	$first = resend( [ 'changed_since' => '2026-01-01T06:00:00+06:00', 'per_page' => 2 ] )->data;
	check( [ [ '2' ], 3 ] === [ $first['queued'], $first['next_after_id'] ], 'Orders are resent oldest first, without those that cannot be sent.' );
	$second = resend( [ 'changed_since' => '2026-01-01T06:00:00+06:00', 'after_id' => 3 ] )->data;
	check( [ [ '5', '9' ], null ] === [ $second['queued'], $second['next_after_id'] ], 'The next page continues after the last order.' );
	check( '>=' . gmmktime( 0, 0, 0, 1, 1, 2026 ) === $order_query['date_modified'], 'Only orders changed since the date are resent.' );
	check( in_array( 'trash', $order_query['status'], true ), 'Trashed orders are included.' );
	check( 400 === resend( [] )->status, 'A resend request without a date is refused.' );
	check( 401 === Resend::handle( signed_request( 'x_pk', 'wrong' ) )->status, 'An unsigned resend request is refused.' );

	echo 'Platform route tests passed.' . PHP_EOL;
}
