<?php
/**
 * Classic editor meta box. Uses the same panel renderer as the block editor.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Admin;

use GeoInspector\Plugin;

defined( 'ABSPATH' ) || exit;

final class ClassicMetaBox {

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 10, 2 );
	}

	public function add( string $post_type, $post ): void {
		$types = (array) apply_filters( 'geo_inspector_post_types', array( 'post', 'page' ) );
		if ( ! in_array( $post_type, $types, true ) ) {
			return;
		}
		// In the block editor the sidebar is used instead.
		if ( function_exists( 'use_block_editor_for_post' ) && $post instanceof \WP_Post && use_block_editor_for_post( $post ) ) {
			return;
		}
		add_meta_box( 'geo-inspector', __( 'GEO Inspector', 'geo-inspector' ), array( $this, 'render' ), $post_type, 'side', 'default' );
		EditorAssets::register_panel_script( $this->plugin );
		wp_enqueue_script( 'geo-inspector-classic', GEO_INSPECTOR_URL . 'assets/js/classic.js', array( 'geo-inspector-panel' ), Plugin::asset_version( 'assets/js/classic.js' ), true );
		wp_enqueue_style( 'geo-inspector-panel' );
	}

	public function render( \WP_Post $post ): void {
		if ( 'auto-draft' === $post->post_status ) {
			echo '<p>' . esc_html__( 'Save the post once to enable analysis.', 'geo-inspector' ) . '</p>';
			return;
		}
		printf( '<div class="geo-inspector-mount" data-post-id="%d"></div>', (int) $post->ID );
	}
}
