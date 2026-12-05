<?php

declare( strict_types=1 );

namespace ProfitKoro\Connector;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Integrity {

	public static function answer( string $challenge ): string {
		return hash( 'sha256', $challenge . ':' . self::fingerprint( PLUGIN_PATH ) );
	}

	public static function fingerprint( string $root ): string {
		$root  = rtrim( str_replace( '\\', '/', $root ), '/' ) . '/';
		$files = [ 'profitkoro-connector.php' ];
		foreach ( [ 'includes', 'assets' ] as $dir ) {
			if ( ! is_dir( $root . $dir ) ) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$files[] = substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) );
				}
			}
		}
		sort( $files, SORT_STRING );

		$lines = [];
		foreach ( $files as $file ) {
			$lines[] = $file . ':' . ( is_readable( $root . $file ) ? hash_file( 'sha256', $root . $file ) : 'missing' );
		}
		return hash( 'sha256', implode( "\n", $lines ) );
	}
}
