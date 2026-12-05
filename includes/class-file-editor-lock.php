<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FileEditorLock {

	public static function init(): void {
		add_action( 'load-plugin-editor.php', [ __CLASS__, 'guard_editor_page' ] );
		// Runs before WordPress's own handler, which is registered at priority 1.
		add_action( 'wp_ajax_edit-theme-plugin-file', [ __CLASS__, 'guard_save' ], 0 );
	}

	public static function guard_editor_page(): void {
		$plugin = self::request_value( 'plugin' );
		$file   = self::request_value( 'file' );

		if ( '' === $plugin && '' === $file ) {
			// With nothing chosen, WordPress opens the first plugin by name.
			$plugins = array_keys( get_plugins() );
			if ( ( $plugins[0] ?? '' ) !== plugin_basename( PLUGIN_FILE ) ) {
				return;
			}
			$next = $plugins[1] ?? '';
			if ( '' !== $next ) {
				wp_safe_redirect( admin_url( 'plugin-editor.php?plugin=' . rawurlencode( $next ) ) );
				exit;
			}
			self::refuse_page();
		}

		if ( self::is_own_path( $plugin ) || self::is_own_path( $file ) ) {
			self::refuse_page();
		}
	}

	public static function guard_save(): void {
		if ( self::is_own_path( self::request_value( 'plugin' ) ) || self::is_own_path( self::request_value( 'file' ) ) ) {
			wp_send_json_error(
				[
					'code'    => 'profitkoro_connector_locked',
					'message' => __( 'ProfitKoro Connector files cannot be edited.', 'profitkoro-connector' ),
				],
				403
			);
		}
	}

	private static function refuse_page(): void {
		wp_die(
			esc_html__( 'ProfitKoro Connector files cannot be edited.', 'profitkoro-connector' ),
			'',
			[
				'response'  => 403,
				'back_link' => true,
			]
		);
	}

	private static function is_own_path( string $path ): bool {
		return str_starts_with( ltrim( str_replace( '\\', '/', $path ), '/' ), dirname( plugin_basename( PLUGIN_FILE ) ) . '/' );
	}

	private static function request_value( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification -- Only read to refuse the request.
		$value = $_REQUEST[ $key ] ?? '';
		return is_string( $value ) ? wp_unslash( $value ) : '';
	}
}
