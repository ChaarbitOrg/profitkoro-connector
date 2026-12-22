<?php

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

use ProfitKoro\Connector\Transmitter;

define( 'ABSPATH', __DIR__ . '/' );
const DAY_IN_SECONDS    = 86400;
const MINUTE_IN_SECONDS = 60;
$options   = [
	'cpa_connector_store_key' => 'key',
	'cpa_connector_secret'    => 'secret',
];
$requests  = 0;
$cancelled = [];
$reply     = null;
$scheduled = [];

class WP_Error {

	public function __construct( private string $code, private string $message ) {}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_code(): string {
		return $this->code;
	}
}

$wpdb = new class() {
	public string $prefix = 'wp_';

	public array $rows    = [];

	public function insert( string $table, array $row ): bool {
		$this->rows[ count( $this->rows ) + 1 ] = $row;
		return true;
	}

	public function prepare( string $sql, ...$values ): array {
		return $values;
	}

	public function get_var( array $values ): ?int {
		foreach ( array_reverse( $this->rows, true ) as $id => $row ) {
			if ( $row['event_id'] === $values[0] ) {
				return $id;
			}
		}
		return null;
	}

	public function update( string $table, array $row, array $where ): bool {
		$this->rows[ $where['id'] ] = $row;
		return true;
	}
};

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {}

function register_activation_hook( string $file, $callback ): void {}

function register_deactivation_hook( string $file, $callback ): void {}

function get_option( string $name, $default = false ) {
	global $options;
	return $options[ $name ] ?? $default;
}

function update_option( string $name, $value, $autoload = null ): bool {
	global $options;
	$options[ $name ] = $value;
	return true;
}

function delete_option( string $name ): bool {
	global $options;
	unset( $options[ $name ] );
	return true;
}

function apply_filters( string $hook, $value ) {
	return $value;
}

function __( string $message, string $domain ): string {
	return $message;
}

function wp_json_encode( $value ): string|false {
	return json_encode( $value );
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function home_url( string $path = '' ): string {
	return 'https://shop.example' . $path;
}

function current_time( string $type, bool $gmt = false ): string {
	return gmdate( "Y-m-d H:i:s" );
}

function wc_get_order( $order_id ) {
	return false;
}

function wp_remote_post( string $url, array $args ) {
	global $reply, $requests;
	++$requests;
	return $reply;
}

function wp_remote_retrieve_response_code( array $response ): int {
	return $response['code'];
}

function wp_remote_retrieve_body( array $response ): string {
	return $response['body'];
}

function wp_remote_retrieve_header( array $response, string $header ): string {
	return $response['headers'][ $header ] ?? '';
}

function as_schedule_single_action( int $timestamp, string $hook, array $args, string $group ): int {
	global $scheduled;
	$scheduled[] = [ 'delay' => $timestamp - time(), 'attempt' => $args['attempt'] ];
	return 1;
}

class ActionScheduler_Store {

	public const STATUS_PENDING = 'pending';

	public function cancel_action( int $id ): void {
		global $cancelled;
		$cancelled[] = $id;
	}
}

class ActionScheduler {

	public static function store(): ActionScheduler_Store {
		return new ActionScheduler_Store();
	}
}

function as_get_scheduled_actions( array $query ): array {
	$action = new class() {
		public function get_args(): array {
			return [ 'payload' => [], 'attempt' => 12 ];
		}
	};
	return [ 501 => $action, 502 => $action ];
}

require dirname( __DIR__ ) . '/profitkoro-connector.php';

$payload = [ 'event_id' => 'evt-1', 'event_type' => 'order.status_changed', 'merchant_order_id' => '7' ];

function send( array $response, int $attempt = 0 ): ?array {
	global $reply, $scheduled, $payload;
	$reply     = $response;
	$scheduled = [];
	Transmitter::handle( $payload, $attempt );
	return $scheduled[0] ?? null;
}

$retry = send( [ 'code' => 429, 'body' => '{}', 'headers' => [] ] );
check( null !== $retry && 1 === $retry['attempt'], 'Rate limited events must be retried.' );
check( abs( $retry['delay'] - 60 ) <= 1, 'Without Retry-After the normal delay applies.' );

$retry = send( [ 'code' => 429, 'body' => '{}', 'headers' => [ 'retry-after' => '600' ] ] );
check( null !== $retry && abs( $retry['delay'] - 600 ) <= 1, 'A longer Retry-After is honoured.' );

$retry = send( [ 'code' => 429, 'body' => '{}', 'headers' => [ 'retry-after' => '5' ] ] );
check( null !== $retry && abs( $retry['delay'] - 60 ) <= 1, 'A shorter Retry-After does not retry sooner than scheduled.' );

$retry = send( [ 'code' => 429, 'body' => '{}', 'headers' => [ 'retry-after' => gmdate( 'D, d M Y H:i:s', time() + 1200 ) . ' GMT' ] ] );
check( null !== $retry && abs( $retry['delay'] - 1200 ) <= 2, 'Retry-After as a date is honoured.' );

$retry = send( [ 'code' => 429, 'body' => '{}', 'headers' => [ 'retry-after' => '999999' ] ] );
check( null !== $retry && abs( $retry['delay'] - 3600 ) <= 1, 'Retry-After is capped at one hour.' );

$waits = [];
$next  = [ 'attempt' => 0 ];
while ( null !== ( $next = send( [ 'code' => 503, 'body' => '{}', 'headers' => [] ], $next['attempt'] ) ) ) {
	$waits[] = (int) round( $next['delay'] / 60 );
}
check( [ 1, 15, 60, 60 ] === array_slice( $waits, 0, 4 ), 'Retries start after 1 minute, then 15 minutes, then hourly.' );
check( [ 60 ] === array_values( array_unique( array_slice( $waits, 2 ) ) ), 'Later retries are hourly.' );
$hours = array_sum( $waits ) / 60;
check( $hours > 71 && $hours <= 72, 'Retries go on for three days.' );

foreach ( [ 400, 413, 422 ] as $code ) {
	check( null === send( [ 'code' => $code, 'body' => '{}', 'headers' => [] ] ), "An invalid event ($code) is not retried." );
}
foreach ( [ 401, 403, 404 ] as $code ) {
	check( null !== send( [ 'code' => $code, 'body' => '{}', 'headers' => [] ] ), "A refusal that can be fixed ($code) is retried." );
}

$retry = send( [ 'code' => 503, 'body' => '{}', 'headers' => [] ] );
check( null !== $retry && 1 === $retry['attempt'], 'Server errors are still retried.' );

check( 1 === count( $wpdb->rows ), 'Every try of one event shares one log entry.' );
send( [ 'code' => 202, 'body' => 'accepted', 'headers' => [] ], 9 );
check( [ 202, 9 ] === [ $wpdb->rows[1]['http_code'], $wpdb->rows[1]['attempt'] ], 'The log entry shows the latest try.' );

$scheduled = [];
Transmitter::send_waiting_now();
check( [ 501, 502 ] === $cancelled, 'Waiting events are moved instead of duplicated.' );
check( [ [ 'delay' => 0, 'attempt' => 12 ], [ 'delay' => 0, 'attempt' => 12 ] ] === $scheduled, 'Waiting events are sent straight away.' );

$options  = [];
$requests = 0;
check( null !== send( [ 'code' => 202, 'body' => '{}', 'headers' => [] ] ), 'An event waits while the plugin is not connected.' );
check( 0 === $requests, 'Nothing is sent while the plugin is not connected.' );

echo "Delivery retry checks passed.\n";
