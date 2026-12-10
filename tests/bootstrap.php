<?php
/**
 * Tests run inside the dev container against the real WordPress install
 * (see .dev/test). Provider HTTP is faked with the pre_http_request filter.
 */
$wp_load = getenv( 'WP_LOAD' ) ?: '/var/www/geoinspector/wp-load.php';
if ( ! is_readable( $wp_load ) ) {
	fwrite( STDERR, "WordPress not found at {$wp_load}. Run via .dev/test.\n" );
	exit( 1 );
}
if ( ! getenv( 'GEO_INSPECTOR_TESTS' ) ) {
	fwrite( STDERR, "Refusing to run without GEO_INSPECTOR_TESTS=1 (would use the dev site's tables). Use .dev/test.\n" );
	exit( 1 );
}
$_SERVER['HTTP_HOST'] = 'geoinspector.test';
define( 'WP_USE_THEMES', false );
require $wp_load;
if ( 'wptest_' !== $GLOBALS['table_prefix'] ) {
	fwrite( STDERR, "Test install not selected (table prefix is {$GLOBALS['table_prefix']}).\n" );
	exit( 1 );
}
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/FakeHttp.php';
