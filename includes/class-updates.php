<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Updates {

	private const SLUG       = 'profitkoro-connector';
	private const REPOSITORY = 'https://github.com/ChaarbitOrg/profitkoro-connector';
	private const RAW_FILES  = 'https://raw.githubusercontent.com/ChaarbitOrg/profitkoro-connector';

	public static function init(): void {
		// WordPress names this filter after the host in the plugin's Update URI header.
		add_filter( 'update_plugins_github.com', [ __CLASS__, 'offer' ], 10, 3 );
		add_filter( 'plugins_api', [ __CLASS__, 'details' ], 10, 3 );
	}

	public static function offer( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( PLUGIN_FILE ) !== $plugin_file ) {
			return $update;
		}

		// WordPress hides the auto-update switch of a plugin that gives no answer, so a failed check
		// answers with the installed version.
		$release = self::latest_release() ?? [ 'version' => VERSION ];

		return [
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => self::REPOSITORY,
			'package'      => self::package_url( $release['version'] ),
			'requires'     => $release['requires'] ?? '',
			'requires_php' => $release['requires_php'] ?? '',
		];
	}

	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}

		$release = self::latest_release();
		if ( null === $release ) {
			return new \WP_Error( 'profitkoro_connector_details', __( 'GitHub could not be reached. Please try again later.', 'profitkoro-connector' ) );
		}

		return (object) [
			'name'          => 'ProfitKoro Connector',
			'slug'          => self::SLUG,
			'version'       => $release['version'],
			'author'        => 'Chaarbit',
			'homepage'      => self::REPOSITORY,
			'requires'      => $release['requires'],
			'requires_php'  => $release['requires_php'],
			'download_link' => self::package_url( $release['version'] ),
			'sections'      => [
				'changelog' => sprintf(
					'<p><a href="%s" target="_blank">%s</a></p>',
					esc_url( self::REPOSITORY . '/releases/tag/v' . $release['version'] ),
					esc_html__( 'See what changed in this version', 'profitkoro-connector' )
				),
			],
		];
	}

	private static function latest_release(): ?array {
		// GitHub's API allows 60 requests an hour per server address, which stores on shared hosting
		// would use up together. The redirect to the latest release has no such limit.
		$response = wp_remote_head( self::REPOSITORY . '/releases/latest', [ 'timeout' => 10, 'redirection' => 0 ] );
		$location = is_wp_error( $response ) ? '' : (string) wp_remote_retrieve_header( $response, 'location' );
		if ( 1 !== preg_match( '#/releases/tag/v(\d+\.\d+\.\d+)$#', $location, $match ) ) {
			return null;
		}
		$version = $match[1];

		$response = wp_remote_get( self::RAW_FILES . "/v{$version}/profitkoro-connector.php", [ 'timeout' => 10 ] );
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$source = (string) wp_remote_retrieve_body( $response );

		return [
			'version'      => $version,
			'requires'     => self::header( $source, 'Requires at least' ),
			'requires_php' => self::header( $source, 'Requires PHP' ),
		];
	}

	private static function header( string $source, string $name ): string {
		return 1 === preg_match( '/^[ \t*]*' . preg_quote( $name, '/' ) . ':\s*([\d.]+)/mi', $source, $match ) ? $match[1] : '';
	}

	private static function package_url( string $version ): string {
		return self::REPOSITORY . "/releases/download/v{$version}/profitkoro-connector.zip";
	}
}
