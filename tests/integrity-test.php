<?php

declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

use ProfitKoro\Connector\Integrity;

define( 'ABSPATH', __DIR__ . '/' );
require dirname( __DIR__ ) . '/includes/class-integrity.php';

function check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$root = sys_get_temp_dir() . '/profitkoro-integrity-' . bin2hex( random_bytes( 4 ) );
mkdir( $root . '/includes', 0777, true );
mkdir( $root . '/assets', 0777, true );
file_put_contents( $root . '/profitkoro-connector.php', '<?php // main' );
file_put_contents( $root . '/includes/class-a.php', '<?php // a' );
file_put_contents( $root . '/assets/admin.js', '// js' );
file_put_contents( $root . '/README.md', 'docs' );

$original = Integrity::fingerprint( $root );
check( 1 === preg_match( '/^[0-9a-f]{64}$/', $original ), 'The fingerprint must be a SHA-256 hex digest.' );
check( $original === Integrity::fingerprint( $root . '/' ), 'A trailing slash must not change the fingerprint.' );

file_put_contents( $root . '/README.md', 'edited docs' );
check( $original === Integrity::fingerprint( $root ), 'Documentation must not affect the fingerprint.' );

file_put_contents( $root . '/includes/class-a.php', '<?php // edited' );
check( $original !== Integrity::fingerprint( $root ), 'Editing code must change the fingerprint.' );
file_put_contents( $root . '/includes/class-a.php', '<?php // a' );
check( $original === Integrity::fingerprint( $root ), 'Restoring the code must restore the fingerprint.' );

file_put_contents( $root . '/includes/class-extra.php', '<?php // added' );
check( $original !== Integrity::fingerprint( $root ), 'Adding a code file must change the fingerprint.' );

array_map( 'unlink', array_merge( glob( $root . '/*.*' ), glob( $root . '/*/*' ) ) );
rmdir( $root . '/includes' );
rmdir( $root . '/assets' );
rmdir( $root );

echo "Integrity checks passed.\n";
