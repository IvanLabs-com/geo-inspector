<?php
/**
 * Service wiring and WordPress hooks.
 *
 * @package GeoInspector
 */

namespace GeoInspector;

use GeoInspector\Admin\ClassicMetaBox;
use GeoInspector\Admin\EditorAssets;
use GeoInspector\Admin\SettingsPage;
use GeoInspector\Analysis\LocalAnalyzer;
use GeoInspector\Analysis\Rubric;
use GeoInspector\Analysis\Scorer;
use GeoInspector\Analysis\SemanticAnalyzer;
use GeoInspector\Content\Extractor;
use GeoInspector\Jobs\Coordinator;
use GeoInspector\Jobs\Runner;
use GeoInspector\Providers\ModelCatalog;
use GeoInspector\Providers\ProviderRegistry;
use GeoInspector\Rest\AuditController;
use GeoInspector\Rest\SettingsController;
use GeoInspector\Security\CredentialStore;
use GeoInspector\Security\EndpointPolicy;
use GeoInspector\Storage\AuditRepository;
use GeoInspector\Storage\Migrations;
use GeoInspector\Storage\Settings;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** Methodology versions, versioned independently (spec §6). */
	public const VERSIONS = array(
		'rubric'    => '1',
		'prompt'    => '1',
		'schema'    => '1',
		'extractor' => '1',
	);

	public const CRON_RUN   = 'geo_inspector_run_audit';
	public const CRON_PRUNE = 'geo_inspector_prune';

	private static ?Plugin $instance = null;

	public Settings $settings;
	public CredentialStore $credentials;
	public EndpointPolicy $endpoints;
	public AuditRepository $audits;
	public Extractor $extractor;
	public LocalAnalyzer $local;
	public Rubric $rubric;
	public Scorer $scorer;
	public ProviderRegistry $providers;
	public ModelCatalog $catalog;
	public SemanticAnalyzer $semantic;
	public Coordinator $coordinator;
	public Runner $runner;

	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		$this->settings    = new Settings();
		$this->credentials = new CredentialStore();
		$this->endpoints   = new EndpointPolicy( $this->settings );
		$this->audits      = new AuditRepository();
		$this->extractor   = new Extractor();
		$this->local       = new LocalAnalyzer();
		$this->rubric      = Rubric::load( GEO_INSPECTOR_DIR . 'resources/rubrics/v1.json' );
		$this->scorer      = new Scorer( $this->rubric );
		$this->providers   = new ProviderRegistry( $this->settings, $this->credentials, $this->endpoints );
		$this->catalog     = new ModelCatalog();
		$this->semantic    = new SemanticAnalyzer( $this->rubric );
		$this->coordinator = new Coordinator( $this );
		$this->runner      = new Runner( $this );
	}

	public static function boot(): void {
		$plugin = self::instance();
		Migrations::maybe_upgrade();

		add_action( 'rest_api_init', array( new AuditController( $plugin ), 'register_routes' ) );
		add_action( 'rest_api_init', array( new SettingsController( $plugin ), 'register_routes' ) );

		add_action( self::CRON_RUN, array( $plugin->runner, 'run' ), 10, 1 );
		add_action( self::CRON_PRUNE, array( $plugin->coordinator, 'prune' ) );

		if ( is_admin() ) {
			( new SettingsPage( $plugin ) )->register();
			( new EditorAssets( $plugin ) )->register();
			( new ClassicMetaBox( $plugin ) )->register();
		}

		add_action( 'admin_init', array( self::class, 'privacy_policy_content' ) );

		// Sites created after network activation get their schedule lazily.
		if ( ! wp_next_scheduled( self::CRON_PRUNE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PRUNE );
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'geo-inspector', new Cli( $plugin ) );
		}
	}

	/** Asset version: file mtime, so browsers never run a stale script after an update. */
	public static function asset_version( string $relative ): string {
		$mtime = @filemtime( GEO_INSPECTOR_DIR . $relative ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return false === $mtime ? GEO_INSPECTOR_VERSION : GEO_INSPECTOR_VERSION . '.' . $mtime;
	}

	public static function activate( bool $network_wide = false ): void {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::activate_site();
				restore_current_blog();
			}
			return;
		}
		self::activate_site();
	}

	private static function activate_site(): void {
		Migrations::install();
		if ( ! wp_next_scheduled( self::CRON_PRUNE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PRUNE );
		}
	}

	public static function deactivate(): void {
		wp_clear_scheduled_hook( self::CRON_PRUNE );
		// Queued audits are left in place; their cron events are cleared and they
		// can be re-queued after reactivation. Nothing is deleted on deactivation.
		wp_unschedule_hook( self::CRON_RUN );
	}

	public static function privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'When an editor explicitly runs a semantic audit, GEO Inspector sends the saved article text (title, body, excerpt, headings, link URLs and basic metadata such as post type, language and dates) to the AI provider configured by the site administrator. No visitor data is sent. Audit results are stored in this site\'s database and deleted after the configured retention period.', 'geo-inspector' ) . '</p>';
		wp_add_privacy_policy_content( 'GEO Inspector', wp_kses_post( wpautop( $text, false ) ) );
	}
}
