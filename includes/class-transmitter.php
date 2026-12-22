<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Transmitter {

	public const ACTION_HOOK = 'profitkoro_connector_send_event';
	public const GROUP       = 'profitkoro-connector';

	private const FIRST_RETRY_DELAYS = [ 60, 900 ];
	private const HOURLY_DELAY       = 3600;
	// One minute, 15 minutes, then hourly: together just under three days.
	private const MAX_RETRIES        = 73;

	// Sending the same bytes again cannot fix these. Any other refusal can pass later, such as
	// after the merchant corrects the keys or a firewall stops blocking the store.
	private const INVALID_EVENT_CODES = [ 400, 413, 422 ];

	private const MAX_RESENT_AT_ONCE = 200;

	public static function init(): void {
		add_action( self::ACTION_HOOK, [ __CLASS__, 'handle' ], 10, 2 );
		// Process events queued before the hook was renamed so upgrades do not lose pending deliveries.
		add_action( 'cpa_connector_send_event', [ __CLASS__, 'handle' ], 10, 2 );
	}

	// Queue the event snapshot so later order edits cannot change the facts being reported.
	public static function enqueue( array $payload, int $attempt = 0 ): void {
		if ( ! Settings::is_enabled() ) {
			Logger::record( $payload['event_id'] ?? '', $payload['event_type'] ?? '', 0, 'connector disabled or unconfigured', $attempt, (int) ( $payload['merchant_order_id'] ?? 0 ) );
			return;
		}

		// Schedule delivery so platform latency does not block checkout.
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time(),
				self::ACTION_HOOK,
				[ 'payload' => $payload, 'attempt' => $attempt ],
				self::GROUP
			);
			return;
		}

		// Deliver directly if Action Scheduler is unavailable to avoid silently dropping the event.
		self::handle( $payload, $attempt );
	}

	// Waiting updates would otherwise sit for up to an hour after the merchant fixes the connection.
	public static function send_waiting_now(): void {
		if ( ! function_exists( 'as_get_scheduled_actions' ) ) {
			return;
		}
		$waiting = as_get_scheduled_actions(
			[
				'hook'         => self::ACTION_HOOK,
				'group'        => self::GROUP,
				'status'       => \ActionScheduler_Store::STATUS_PENDING,
				'date'         => time() + MINUTE_IN_SECONDS,
				'date_compare' => '>',
				'per_page'     => self::MAX_RESENT_AT_ONCE,
			]
		);
		foreach ( $waiting as $action_id => $action ) {
			// Queued before the old one is cancelled, so an interruption repeats an update instead of losing it.
			as_schedule_single_action( time(), self::ACTION_HOOK, $action->get_args(), self::GROUP );
			\ActionScheduler::store()->cancel_action( $action_id );
		}
	}

	public static function handle( array $payload, int $attempt = 0 ): void {
		if ( ! Settings::is_enabled() ) {
			self::retry_later( $payload, $attempt, 0, 'The plugin is not connected to ProfitKoro.' );
			return;
		}

		$body      = wp_json_encode( $payload );
		$timestamp = (string) time();

		if ( false === $body ) {
			Logger::record( $payload['event_id'] ?? '', $payload['event_type'] ?? '', 0, 'payload could not be encoded', $attempt, (int) ( $payload['merchant_order_id'] ?? 0 ) );
			return;
		}

		// Send the exact encoded bytes used for HMAC verification.
		$response = wp_remote_post(
			Settings::events_endpoint(),
			[
				'timeout'     => 15,
				'redirection' => 0,
				'headers'     => [
					'Content-Type'           => 'application/json',
					'X-PK-Store-Key'         => Settings::store_key(),
					'X-PK-Timestamp'         => $timestamp,
					'X-PK-Signature'         => self::sign( $timestamp, $body ),
					'X-PK-Connector-Version' => VERSION,
				],
				'body'        => $body,
			]
		);

		if ( is_wp_error( $response ) ) {
			self::on_failure( $payload, $attempt, 0, $response->get_error_message() );
			return;
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$message = (string) wp_remote_retrieve_body( $response );

		if ( $code >= 200 && $code < 300 ) {
			Logger::record( $payload['event_id'] ?? '', $payload['event_type'] ?? '', $code, $message, $attempt, (int) ( $payload['merchant_order_id'] ?? 0 ) );
			self::mark_order_synced( $payload, 'sent' );
			Health::record_success();
			return;
		}

		if ( 401 === $code ) {
			Health::record_failure( new \WP_Error( ConnectionTest::REJECTED, __( 'ProfitKoro rejected this store key or signing secret.', 'profitkoro-connector' ) ) );
			self::retry_later( $payload, $attempt, $code, $message );
			return;
		}

		if ( 429 === $code ) {
			self::on_failure( $payload, $attempt, $code, $message, self::retry_after( $response ) );
			return;
		}

		if ( in_array( $code, self::INVALID_EVENT_CODES, true ) ) {
			Logger::record( $payload['event_id'] ?? '', $payload['event_type'] ?? '', $code, 'permanent failure: ' . $message, $attempt, (int) ( $payload['merchant_order_id'] ?? 0 ) );
			self::mark_order_synced( $payload, 'failed' );
			return;
		}

		self::on_failure( $payload, $attempt, $code, $message );
	}

	private static function on_failure( array $payload, int $attempt, int $code, string $message, int $retry_after = 0 ): void {
		Health::record_failure( new \WP_Error( 'unreachable', 0 === $code ? $message : sprintf( 'HTTP %d', $code ) ) );
		self::retry_later( $payload, $attempt, $code, $message, $retry_after );
	}

	private static function retry_later( array $payload, int $attempt, int $code, string $message, int $retry_after = 0 ): void {
		Logger::record( $payload['event_id'] ?? '', $payload['event_type'] ?? '', $code, $message, $attempt, (int) ( $payload['merchant_order_id'] ?? 0 ) );

		if ( $attempt >= self::MAX_RETRIES ) {
			self::mark_order_synced( $payload, 'abandoned' );
			return;
		}

		// Waiting as long as the server asks, but never past the hourly delay.
		$delay = min( max( self::FIRST_RETRY_DELAYS[ $attempt ] ?? self::HOURLY_DELAY, $retry_after ), self::HOURLY_DELAY );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + $delay,
				self::ACTION_HOOK,
				[ 'payload' => $payload, 'attempt' => $attempt + 1 ],
				self::GROUP
			);
		}
		self::mark_order_synced( $payload, 'retrying' );
	}

	// The separator prevents ambiguous timestamp and body concatenations from sharing a signature.
	public static function sign( string $timestamp, string $body, ?string $secret = null ): string {
		return hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ?? Settings::secret() );
	}

	private static function retry_after( $response ): int {
		$value = trim( (string) wp_remote_retrieve_header( $response, 'retry-after' ) );
		if ( '' === $value ) {
			return 0;
		}
		if ( ctype_digit( $value ) ) {
			return (int) $value;
		}
		$at = strtotime( $value );
		return false === $at ? 0 : max( 0, $at - time() );
	}

	private static function mark_order_synced( array $payload, string $status ): void {
		$order_id = isset( $payload['merchant_order_id'] ) ? (int) $payload['merchant_order_id'] : 0;
		if ( $order_id <= 0 ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$order->update_meta_data( Settings::META_LAST_STATUS, $status );
		$order->update_meta_data( Settings::META_LAST_EVENT, (string) ( $payload['event_id'] ?? '' ) );
		$order->save();
	}
}
