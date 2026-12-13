<?php
/**
 * Plugin Name:       GEO Inspector
 * Plugin URI:        https://ivanlabs.com/wordpress/geo-inspector/
 * Description:       Evidence-based audits of how extractable and citable an article is for AI answer engines. Local structural checks are free; the optional semantic audit uses your own API key. Does not modify content.
 * Version:           0.1.0
 * Requires at least: 6.6
 * Requires PHP:      8.2
 * Author:            Ivan Popov
 * Author URI:        https://ivanlabs.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       geo-inspector
 * Domain Path:       /languages
 *
 * @package GeoInspector
 */

defined( 'ABSPATH' ) || exit;

define( 'GEO_INSPECTOR_VERSION', '0.1.0' );
define( 'GEO_INSPECTOR_FILE', __FILE__ );
define( 'GEO_INSPECTOR_DIR', plugin_dir_path( __FILE__ ) );
define( 'GEO_INSPECTOR_URL', plugin_dir_url( __FILE__ ) );

// Composer autoloader when present (dev), otherwise a minimal PSR-4 loader so the
// release zip needs no vendor directory.
if ( is_readable( GEO_INSPECTOR_DIR . 'vendor/autoload.php' ) ) {
	require_once GEO_INSPECTOR_DIR . 'vendor/autoload.php';
} else {
	spl_autoload_register(
		static function ( string $class ): void {
			$prefix = 'GeoInspector\\';
			if ( ! str_starts_with( $class, $prefix ) ) {
				return;
			}
			$file = GEO_INSPECTOR_DIR . 'src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_readable( $file ) ) {
				require_once $file;
			}
		}
	);
}

register_activation_hook( __FILE__, array( \GeoInspector\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \GeoInspector\Plugin::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \GeoInspector\Plugin::class, 'boot' ) );
