<?php

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

use ProfitKoro\Connector\Updates;

define( 'ABSPATH', __DIR__ . '/' );
$location = '';
$source   = [ 'code' => 200, 'body' => '' ];
$fetched  = [];

class WP_Error {}

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function add_action( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): void {}

function register_activation_hook( string $file, $callback ): void {}

function register_deactivation_hook( string $file, $callback ): void {}

function plugin_basename( string $file ): string {
	return 'profitkoro-connector/profitkoro-connector.php';
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function __( string $message, string $domain ): string {
	return $message;
}

function esc_html__( string $message, string $domain ): string {
	return $message;
}

function esc_url( string $url ): string {
	return $url;
}

function wp_remote_head( string $url, array $args ) {
	global $location;
	return null === $location ? new WP_Error() : [ 'location' => $location ];
}

function wp_remote_get( string $url, array $args ) {
	global $source, $fetched;
	$fetched[] = $url;
	return $source;
}

function wp_remote_retrieve_header( array $response, string $header ): string {
	return $response[ $header ] ?? '';
}

function wp_remote_retrieve_response_code( array $response ): int {
	return $response['code'];
}

function wp_remote_retrieve_body( array $response ): string {
	return $response['body'];
}

require dirname( __DIR__ ) . '/profitkoro-connector.php';

const FILE       = 'profitkoro-connector/profitkoro-connector.php';
const REPOSITORY = 'https://github.com/ChaarbitOrg/profitkoro-connector';
$installed       = ProfitKoro\Connector\VERSION;

$source['body'] = "<?php\n/**\n * Plugin Name: Example\n * Version: 9.1.0\n * Requires at least: 7.0\n * Requires PHP:      8.2\n */";
$location       = REPOSITORY . '/releases/tag/v9.1.0';

$offer = Updates::offer( false, [], FILE );
check( '9.1.0' === $offer['version'], 'The latest release is offered.' );
check( REPOSITORY . '/releases/download/v9.1.0/profitkoro-connector.zip' === $offer['package'], 'The release file is downloaded.' );
check( [ '7.0', '8.2' ] === [ $offer['requires'], $offer['requires_php'] ], 'Requirements come from the new version.' );
check( str_ends_with( $fetched[0], '/v9.1.0/profitkoro-connector.php' ), 'Requirements are read at the release tag.' );

check( false === Updates::offer( false, [], 'another/another.php' ), 'Other plugins hosted on GitHub are left alone.' );

foreach ( [ null, '', 'https://github.com/login', REPOSITORY . '/releases/tag/v9.1.0-beta', REPOSITORY . '/releases/tag/v9.1.0/../../x' ] as $location ) {
	check( $installed === Updates::offer( false, [], FILE )['version'], 'A failed or unexpected check offers nothing new.' );
}

$location = REPOSITORY . '/releases/tag/v9.1.0';
$source   = [ 'code' => 404, 'body' => '' ];
check( $installed === Updates::offer( false, [], FILE )['version'], 'A release that cannot be read is not offered.' );
check( Updates::details( false, 'plugin_information', (object) [ 'slug' => 'profitkoro-connector' ] ) instanceof WP_Error, 'Missing details are reported.' );

$source = [ 'code' => 200, 'body' => ' * Requires PHP: 8.2' ];
$info   = Updates::details( false, 'plugin_information', (object) [ 'slug' => 'profitkoro-connector' ] );
check( '9.1.0' === $info->version && str_contains( $info->sections['changelog'], '/releases/tag/v9.1.0' ), 'Details link to the release notes.' );
check( false === Updates::details( false, 'plugin_information', (object) [ 'slug' => 'woocommerce' ] ), 'Details of other plugins are left alone.' );
check( false === Updates::details( false, 'query_plugins', (object) [] ), 'Plugin searches are left alone.' );

echo "Update checks passed.\n";
