<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector {

	class Settings {

		public const COOKIE_NAME        = 'pk_click';
		public const LEGACY_COOKIE_NAME = 'cpa_click';

		public static function cookie_days(): int {
			return 90;
		}
	}

	class ClickLog {

		public static array $recorded = [];

		public static function record( string $token, string $path ): void {
			self::$recorded[] = [ $token, $path ];
		}
	}

	function headers_sent(): bool {
		return false;
	}

	function setcookie( string $name, string $value, array $options ): bool {
		$GLOBALS['cookies_set'][ $name ] = $value;
		return true;
	}
}

namespace {

	use ProfitKoro\Connector\ClickCapture;
	use ProfitKoro\Connector\ClickLog;

	if ( PHP_SAPI !== 'cli' ) {
		exit;
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'COOKIEPATH', '/' );
	define( 'COOKIE_DOMAIN', '' );

	const NEW_CLICK = '11111111-1111-4111-8111-111111111111';
	const OLD_CLICK = '22222222-2222-4222-8222-222222222222';

	function is_admin(): bool {
		return false;
	}

	function wp_doing_cron(): bool {
		return false;
	}

	function is_ssl(): bool {
		return true;
	}

	function sanitize_text_field( $value ): string {
		return trim( (string) $value );
	}

	function wp_unslash( $value ) {
		return $value;
	}

	function wp_parse_url( string $url, int $component ) {
		return parse_url( $url, $component );
	}

	function check( bool $condition, string $message ): void {
		if ( ! $condition ) {
			fwrite( STDERR, 'FAIL: ' . $message . PHP_EOL );
			exit( 1 );
		}
	}

	function visit( array $query, array $cookies = [] ): void {
		$_GET                   = $query;
		$_COOKIE                = $cookies;
		$_SERVER['REQUEST_URI'] = '/shop/?x=1';
		$GLOBALS['cookies_set'] = [];
		ClickLog::$recorded     = [];
		ClickCapture::capture();
	}

	require_once dirname( __DIR__ ) . '/includes/class-click-capture.php';

	visit( [ 'pk_click' => NEW_CLICK, 'cpa_click' => NEW_CLICK ] );
	check( [ 'pk_click' => NEW_CLICK ] === $cookies_set, 'A click is saved under the new cookie name only.' );
	check( [ [ NEW_CLICK, '/shop/' ] ] === ClickLog::$recorded, 'A link carrying both names is one click.' );

	visit( [ 'cpa_click' => OLD_CLICK ] );
	check( [ 'pk_click' => OLD_CLICK ] === $cookies_set, 'A link with only the old name is still captured.' );

	visit( [], [ 'cpa_click' => OLD_CLICK ] );
	check( [] === $cookies_set, 'A visit without a click saves nothing.' );
	check( OLD_CLICK === ClickCapture::current_token(), 'A cookie saved before the update still attributes the order.' );
	check( '' === ClickCapture::current_missing_reason(), 'A cookie saved before the update is not reported as missing.' );

	visit( [ 'pk_click' => NEW_CLICK ], [ 'cpa_click' => OLD_CLICK ] );
	check( NEW_CLICK === ClickCapture::current_token(), 'A newer click wins over the old cookie.' );

	visit( [ 'pk_click' => 'nonsense' ], [ 'cpa_click' => OLD_CLICK ] );
	check( '' === ClickCapture::current_token(), 'A malformed newer click is not replaced by the old cookie.' );
	check( 'malformed_token' === ClickCapture::current_missing_reason(), 'A malformed click keeps its reason.' );

	visit( [] );
	check( 'no_cookie' === ClickCapture::current_missing_reason(), 'No cookie is reported as such.' );

	echo 'Click capture tests passed.' . PHP_EOL;
}
