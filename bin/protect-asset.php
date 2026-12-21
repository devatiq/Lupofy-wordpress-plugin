<?php
/**
 * Add a direct-access guard to the generated editor asset file.
 *
 * @package Lupofy
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$asset_file = dirname( __DIR__ ) . '/assets/build/editor.asset.php';
if ( ! is_readable( $asset_file ) ) {
	fwrite( STDERR, "Missing assets/build/editor.asset.php\n" );
	exit( 1 );
}

$contents = file_get_contents( $asset_file );
if ( false === $contents ) {
	fwrite( STDERR, "Could not read assets/build/editor.asset.php\n" );
	exit( 1 );
}

if ( false !== strpos( $contents, "defined( 'ABSPATH' )" ) ) {
	exit( 0 );
}

$contents = preg_replace(
	'/^<\?php\s+return\s+/',
	"<?php\nif ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}\n\nreturn ",
	$contents,
	1
);

if ( ! is_string( $contents ) ) {
	fwrite( STDERR, "Could not update assets/build/editor.asset.php\n" );
	exit( 1 );
}

file_put_contents( $asset_file, $contents );
