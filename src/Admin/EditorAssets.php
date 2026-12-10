<?php
/**
 * Block editor sidebar assets. No build step: assets/js/*.js use WordPress
 * script globals directly, so the shipped file is the readable source.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Admin;

use GeoInspector\Plugin;

defined( 'ABSPATH' ) || exit;

final class EditorAssets {

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	public static function register_panel_script( Plugin $plugin ): void {
		if ( wp_script_is( 'geo-inspector-panel', 'registered' ) ) {
			return;
		}
		wp_register_script( 'geo-inspector-panel', GEO_INSPECTOR_URL . 'assets/js/panel.js', array( 'wp-api-fetch', 'wp-i18n' ), Plugin::asset_version( 'assets/js/panel.js' ), true );
		wp_set_script_translations( 'geo-inspector-panel', 'geo-inspector', GEO_INSPECTOR_DIR . 'languages' );
		wp_add_inline_script(
			'geo-inspector-panel',
			'window.geoInspectorConfig = ' . wp_json_encode(
				array(
					'settingsUrl' => current_user_can( 'manage_options' ) ? admin_url( 'options-general.php?page=' . SettingsPage::SLUG ) : null,
					'rubric'      => array(
						'version'    => $plugin->rubric->version,
						'threshold'  => $plugin->rubric->coverage_threshold,
						'categories' => array_values( $plugin->rubric->categories ),
					),
				)
			) . ';',
			'before'
		);
		wp_register_style( 'geo-inspector-panel', GEO_INSPECTOR_URL . 'assets/css/panel.css', array(), Plugin::asset_version( 'assets/css/panel.css' ) );
	}

	public function enqueue(): void {
		$screen = get_current_screen();
		$types  = (array) apply_filters( 'geo_inspector_post_types', array( 'post', 'page' ) );
		if ( ! $screen || ! in_array( $screen->post_type, $types, true ) ) {
			return;
		}
		self::register_panel_script( $this->plugin );
		wp_enqueue_script(
			'geo-inspector-editor',
			GEO_INSPECTOR_URL . 'assets/js/editor.js',
			array( 'geo-inspector-panel', 'wp-plugins', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-block-editor', 'wp-i18n' ),
			Plugin::asset_version( 'assets/js/editor.js' ),
			true
		);
		wp_set_script_translations( 'geo-inspector-editor', 'geo-inspector', GEO_INSPECTOR_DIR . 'languages' );
		wp_enqueue_style( 'geo-inspector-panel' );
	}
}
