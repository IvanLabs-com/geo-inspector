<?php
/**
 * Settings → GEO Inspector.
 *
 * @package GeoInspector
 */

namespace GeoInspector\Admin;

use GeoInspector\Plugin;
use GeoInspector\Security\CredentialStore;

defined( 'ABSPATH' ) || exit;

final class SettingsPage {

	public const SLUG = 'geo-inspector';

	public function __construct( private Plugin $plugin ) {}

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_geo_inspector_save', array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( GEO_INSPECTOR_FILE ), array( $this, 'action_links' ) );
		add_filter( 'plugin_row_meta', array( $this, 'row_meta' ), 10, 2 );
	}

	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'geo-inspector' ) . '</a>' );
		return $links;
	}

	/**
	 * Link to ivanlabs.com tagged the same way as Role-Coster's links
	 * (utm_source / utm_medium / utm_campaign). The tags only label the visit for
	 * the site's own analytics; nothing is sent from this site and no referral code
	 * is involved. .dev/build allows utm_* on ivanlabs.com links and nowhere else.
	 *
	 * @param string $path      Path on ivanlabs.com, e.g. 'wordpress/geo-inspector/'.
	 * @param string $placement Where the link sits, used as utm_campaign.
	 */
	private function ivanlabs_url( string $path, string $placement ): string {
		return add_query_arg(
			array(
				'utm_source'   => 'geo-inspector',
				'utm_medium'   => 'plugin',
				'utm_campaign' => $placement,
			),
			'https://ivanlabs.com/' . ltrim( $path, '/' )
		);
	}

	/**
	 * "More from IvanLabs" under the plugin on the Plugins screen, as Role-Coster has.
	 *
	 * @param string[] $links Existing row links.
	 * @param string   $file  Plugin basename of the row being rendered.
	 * @return string[]
	 */
	public function row_meta( array $links, string $file ): array {
		if ( plugin_basename( GEO_INSPECTOR_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( $this->ivanlabs_url( 'wordpress/', 'plugins-screen' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'More from IvanLabs', 'geo-inspector' ) . '</a>';
		}
		return $links;
	}

	public function menu(): void {
		add_options_page( __( 'GEO Inspector', 'geo-inspector' ), __( 'GEO Inspector', 'geo-inspector' ), 'manage_options', self::SLUG, array( $this, 'render' ) );
	}

	public function assets( string $hook ): void {
		if ( 'settings_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'geo-inspector-admin', GEO_INSPECTOR_URL . 'assets/css/admin.css', array(), Plugin::asset_version( 'assets/css/admin.css' ) );
		wp_enqueue_script( 'geo-inspector-settings', GEO_INSPECTOR_URL . 'assets/js/settings.js', array( 'wp-api-fetch', 'wp-i18n' ), Plugin::asset_version( 'assets/js/settings.js' ), true );
		wp_set_script_translations( 'geo-inspector-settings', 'geo-inspector', GEO_INSPECTOR_DIR . 'languages' );
	}

	public function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'geo-inspector' ), 403 );
		}
		check_admin_referer( 'geo_inspector_save' );

		$raw = isset( $_POST['geo_inspector'] ) && is_array( $_POST['geo_inspector'] ) ? wp_unslash( $_POST['geo_inspector'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in Settings::save().

		// Checkboxes: absent means false.
		foreach ( array( 'allow_repair', 'allow_local_endpoints', 'delete_data_on_uninstall' ) as $box ) {
			$raw[ $box ] = ! empty( $raw[ $box ] );
		}
		$this->plugin->settings->save( $raw );

		$notices = array();
		$keys    = isset( $_POST['geo_inspector_key'] ) && is_array( $_POST['geo_inspector_key'] ) ? wp_unslash( $_POST['geo_inspector_key'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated in CredentialStore::set().
		foreach ( $keys as $provider => $secret ) {
			$provider = sanitize_key( (string) $provider );
			if ( is_string( $secret ) && '' !== trim( $secret ) ) {
				$res = $this->plugin->credentials->set( $provider, $secret );
				if ( is_wp_error( $res ) ) {
					$notices[] = $res->get_error_message();
				} else {
					$warn = CredentialStore::shape_warning( $provider, CredentialStore::clean( $secret ) );
					if ( $warn ) {
						$notices[] = $warn;
					}
				}
			}
		}
		$remove = isset( $_POST['geo_inspector_remove_key'] ) && is_array( $_POST['geo_inspector_remove_key'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['geo_inspector_remove_key'] ) ) : array();
		foreach ( $remove as $provider ) {
			$this->plugin->credentials->delete( $provider );
		}

		if ( 'compatible' === $this->plugin->settings->get( 'provider' ) && '' !== $this->plugin->settings->get( 'compatible_base_url' ) ) {
			$check = $this->plugin->endpoints->validate( (string) $this->plugin->settings->get( 'compatible_base_url' ) );
			if ( is_wp_error( $check ) ) {
				$notices[] = $check->get_error_message();
			}
		}

		// Warm the model catalogue for the selected provider, so the picker is
		// preloaded with models and prices on the next page view.
		$provider = $this->plugin->providers->current();
		if ( 'compatible' !== $provider->id() || '' !== (string) $this->plugin->settings->get( 'compatible_base_url' ) ) {
			$this->plugin->catalog->models( $provider, ! empty( $keys[ $provider->id() ] ) );
		}

		set_transient( 'geo_inspector_notice_' . get_current_user_id(), $notices, 60 );
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::SLUG . '&saved=1' ) );
		exit;
	}

	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s         = $this->plugin->settings->all();
		$dir       = $this->plugin->providers->directory();
		$creds     = $this->plugin->credentials;
		$notices   = array_filter( (array) ( get_transient( 'geo_inspector_notice_' . get_current_user_id() ) ?: array() ), 'is_string' );
		delete_transient( 'geo_inspector_notice_' . get_current_user_id() );

		$active_label  = $dir[ $s['provider'] ]['label'] ?? $s['provider'];
		$active_source = $creds->source( $s['provider'] );
		$key_status    = array(
			'constant' => __( 'Key in wp-config.php', 'geo-inspector' ),
			'env'      => __( 'Key in environment', 'geo-inspector' ),
			'database' => __( 'Key saved (encrypted)', 'geo-inspector' ),
			'none'     => __( 'No key yet', 'geo-inspector' ),
		);
		$tier_labels = array(
			'lite'     => __( 'Lite', 'geo-inspector' ),
			'balanced' => __( 'Balanced', 'geo-inspector' ),
			'pro'      => __( 'Pro', 'geo-inspector' ),
		);
		$tier_label = $tier_labels[ $s['model_tier'] ] ?? '';
		$sections   = array(
			'geo-sec-provider' => __( 'Provider', 'geo-inspector' ),
			'geo-sec-model'    => __( 'Model', 'geo-inspector' ),
			'geo-sec-cost'     => __( 'Cost controls', 'geo-inspector' ),
			'geo-sec-privacy'  => __( 'Privacy', 'geo-inspector' ),
			'geo-sec-advanced' => __( 'Advanced', 'geo-inspector' ),
			'geo-sec-method'   => __( 'Methodology', 'geo-inspector' ),
		);
		?>
		<div class="wrap geo-inspector-settings">
			<header class="geo-hero">
				<div class="geo-hero-main">
					<span class="geo-hero-icon" aria-hidden="true"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" focusable="false"><g transform="translate(2.6 2.6) scale(.78)"><circle cx="10" cy="10" r="6.6" fill="none" stroke="#fff" stroke-width="2.4"/><path d="M14.9 14.9 20.6 20.6" fill="none" stroke="#fff" stroke-width="3.2" stroke-linecap="round"/><circle cx="8.1" cy="9" r="1.35" fill="#F5B841"/><circle cx="11.7" cy="9" r="1.35" fill="#F5B841"/><path d="M9.4 9.1c0 1.6-.7 2.6-2 3.1M13 9.1c0 1.6-.7 2.6-2 3.1" fill="none" stroke="#F5B841" stroke-width="1.25" stroke-linecap="round"/></g></svg></span>
					<div>
						<h1 class="geo-hero-title"><?php esc_html_e( 'GEO Inspector', 'geo-inspector' ); ?></h1>
						<p class="geo-hero-lead"><?php esc_html_e( 'Audits how easy an article is to extract, attribute and cite for AI answer engines. It does not predict real citations or guarantee visibility, and it never changes your content.', 'geo-inspector' ); ?></p>
						<p class="geo-hero-links"><a href="<?php echo esc_url( $this->ivanlabs_url( 'wordpress/geo-inspector/', 'settings-header' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'How to use GEO Inspector', 'geo-inspector' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'geo-inspector' ); ?></span></a></p>
					</div>
				</div>
				<dl class="geo-status">
					<div class="geo-status-item">
						<dt><?php esc_html_e( 'Provider', 'geo-inspector' ); ?></dt>
						<dd><?php echo esc_html( $active_label ); ?></dd>
					</div>
					<div class="geo-status-item">
						<dt><?php esc_html_e( 'Model', 'geo-inspector' ); ?></dt>
						<dd>
							<?php if ( '' !== $s['model'] ) : ?>
								<code class="geo-status-model"><?php echo esc_html( $s['model'] ); ?></code>
								<?php if ( $tier_label ) : ?>
									<span class="geo-pill"><?php echo esc_html( $tier_label ); ?></span>
								<?php endif; ?>
							<?php else : ?>
								<span class="geo-dot is-warn" aria-hidden="true"></span><?php esc_html_e( 'Not selected', 'geo-inspector' ); ?>
							<?php endif; ?>
						</dd>
					</div>
					<div class="geo-status-item">
						<dt><?php esc_html_e( 'API key', 'geo-inspector' ); ?></dt>
						<dd><span class="geo-dot <?php echo esc_attr( 'none' === $active_source ? 'is-warn' : 'is-ok' ); ?>" aria-hidden="true"></span><?php echo esc_html( $key_status[ $active_source ] ?? $key_status['none'] ); ?></dd>
					</div>
				</dl>
			</header>
			<hr class="wp-header-end" />

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'geo-inspector' ); ?></p></div>
			<?php endif; ?>
			<?php foreach ( $notices as $n ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $n ); ?></p></div>
			<?php endforeach; ?>

			<nav class="geo-nav" aria-label="<?php esc_attr_e( 'Settings sections', 'geo-inspector' ); ?>">
				<?php foreach ( $sections as $anchor => $title ) : ?>
					<a href="#<?php echo esc_attr( $anchor ); ?>"><?php echo esc_html( $title ); ?></a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" autocomplete="off" class="geo-form">
				<input type="hidden" name="action" value="geo_inspector_save" />
				<?php wp_nonce_field( 'geo_inspector_save' ); ?>

				<section class="geo-card" id="geo-sec-provider" aria-labelledby="geo-h-provider">
					<header class="geo-card-head">
						<span class="geo-step" aria-hidden="true">1</span>
						<div>
							<h2 id="geo-h-provider"><?php esc_html_e( 'AI provider', 'geo-inspector' ); ?></h2>
							<p><?php esc_html_e( 'Bring your own key. AI audits are optional and billed by the provider directly to your account; the free structural checks work without any key.', 'geo-inspector' ); ?></p>
						</div>
					</header>

					<div class="geo-providers" role="radiogroup" aria-labelledby="geo-h-provider">
						<?php foreach ( $dir as $id => $p ) : ?>
							<?php $source = $creds->source( $id ); ?>
							<div class="geo-provider">
								<label class="geo-provider-head">
									<input type="radio" name="geo_inspector[provider]" value="<?php echo esc_attr( $id ); ?>" <?php checked( $s['provider'], $id ); ?> />
									<span class="geo-provider-name"><?php echo esc_html( $p['label'] ); ?></span>
									<span class="geo-provider-key <?php echo esc_attr( 'none' === $source ? 'is-none' : 'is-set' ); ?>"><?php echo esc_html( $key_status[ $source ] ?? $key_status['none'] ); ?></span>
								</label>
								<div class="geo-provider-body">
									<?php if ( $p['signup_url'] ) : ?>
										<p class="geo-links">
											<a href="<?php echo esc_url( $p['signup_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create an account', 'geo-inspector' ); ?></a>
											<a href="<?php echo esc_url( $p['keys_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Get an API key', 'geo-inspector' ); ?></a>
											<a href="<?php echo esc_url( $p['privacy_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Provider privacy policy', 'geo-inspector' ); ?></a>
										</p>
									<?php endif; ?>

									<?php if ( 'compatible' === $id ) : ?>
										<div class="geo-field-row">
											<div class="geo-field">
												<label for="geo-compat-url"><?php esc_html_e( 'Base URL (…/v1)', 'geo-inspector' ); ?></label>
												<input type="url" id="geo-compat-url" class="regular-text" name="geo_inspector[compatible_base_url]" value="<?php echo esc_attr( $s['compatible_base_url'] ); ?>" placeholder="https://llm.example.com/v1" />
											</div>
											<div class="geo-field">
												<label for="geo-compat-label"><?php esc_html_e( 'Display name', 'geo-inspector' ); ?></label>
												<input type="text" id="geo-compat-label" class="regular-text" name="geo_inspector[compatible_label]" value="<?php echo esc_attr( $s['compatible_label'] ); ?>" />
											</div>
										</div>
									<?php endif; ?>

									<div class="geo-field">
										<label for="geo-key-<?php echo esc_attr( $id ); ?>"><?php esc_html_e( 'API key', 'geo-inspector' ); ?></label>
										<?php if ( in_array( $source, array( 'constant', 'env' ), true ) ) : ?>
											<p class="geo-help">
											<?php
											/* translators: 1: masked key, 2: constant name */
											printf( esc_html__( 'Set in wp-config.php / environment (%1$s) as %2$s. Not editable here.', 'geo-inspector' ), esc_html( $creds->hint( $id ) ), '<code>GEO_INSPECTOR_' . esc_html( strtoupper( $id ) ) . '_KEY</code>' );
											?>
											</p>
										<?php else : ?>
											<div class="geo-key-input">
												<input type="password" id="geo-key-<?php echo esc_attr( $id ); ?>" class="regular-text" name="geo_inspector_key[<?php echo esc_attr( $id ); ?>]" value="" autocomplete="new-password" spellcheck="false"
													placeholder="<?php echo esc_attr( 'database' === $source ? $creds->hint( $id ) : __( 'Paste a key', 'geo-inspector' ) ); ?>" />
											</div>
											<?php if ( 'database' === $source ) : ?>
												<?php if ( $creds->is_undecryptable( $id ) ) : ?>
													<p class="geo-help geo-warn"><?php esc_html_e( 'The stored key can no longer be decrypted (wp-config secrets changed). Paste it again.', 'geo-inspector' ); ?></p>
												<?php else : ?>
													<p class="geo-help"><?php esc_html_e( 'Stored encrypted. Leave empty to keep it.', 'geo-inspector' ); ?>
														<label class="geo-remove"><input type="checkbox" name="geo_inspector_remove_key[]" value="<?php echo esc_attr( $id ); ?>" /> <?php esc_html_e( 'Remove stored key', 'geo-inspector' ); ?></label>
													</p>
												<?php endif; ?>
											<?php endif; ?>
										<?php endif; ?>
									</div>
									<p class="geo-test-row">
										<button type="button" class="button geo-test" data-provider="<?php echo esc_attr( $id ); ?>"><span class="dashicons dashicons-yes-alt" aria-hidden="true"></span><?php esc_html_e( 'Test connection', 'geo-inspector' ); ?></button>
										<span class="geo-test-result" role="status" aria-live="polite"></span>
									</p>
								</div>
							</div>
						<?php endforeach; ?>
					</div>

					<?php if ( ! $creds->can_store_in_database() ) : ?>
						<div class="geo-callout is-warn"><span class="dashicons dashicons-warning" aria-hidden="true"></span><p><?php esc_html_e( 'Keys cannot be stored in the database securely on this site (no unique wp-config secrets). Define GEO_INSPECTOR_<PROVIDER>_KEY in wp-config.php instead.', 'geo-inspector' ); ?></p></div>
					<?php endif; ?>
					<div class="geo-callout"><span class="dashicons dashicons-lock" aria-hidden="true"></span><p><?php esc_html_e( 'Tip: the safest option is a constant in wp-config.php, e.g. define( \'GEO_INSPECTOR_OPENROUTER_KEY\', \'…\' ); Keys are never sent to the browser.', 'geo-inspector' ); ?></p></div>
				</section>

				<section class="geo-card" id="geo-sec-model" aria-labelledby="geo-model-heading">
					<header class="geo-card-head">
						<span class="geo-step" aria-hidden="true">2</span>
						<div>
							<h2 id="geo-model-heading"><?php esc_html_e( 'Model', 'geo-inspector' ); ?></h2>
							<p><?php esc_html_e( 'Pick a quality level, or any model from the list. Presets are resolved from the provider\'s current catalogue when you click them and saved as a fixed model ID: the plugin never switches model on its own.', 'geo-inspector' ); ?></p>
						</div>
					</header>
					<div id="geo-model-picker" class="geo-model-picker" role="radiogroup" aria-labelledby="geo-model-heading" aria-busy="true">
						<p class="geo-muted"><?php esc_html_e( 'Loading models and prices…', 'geo-inspector' ); ?></p>
					</div>
					<input type="hidden" id="geo-model-tier" name="geo_inspector[model_tier]" value="<?php echo esc_attr( (string) $s['model_tier'] ); ?>" />
					<div class="geo-field geo-model-field">
						<label for="geo-model"><?php esc_html_e( 'Selected model ID', 'geo-inspector' ); ?></label>
						<div class="geo-inline">
							<input type="text" id="geo-model" class="regular-text code" name="geo_inspector[model]" value="<?php echo esc_attr( $s['model'] ); ?>" spellcheck="false" autocomplete="off" />
							<span id="geo-model-info" class="geo-help" aria-live="polite"></span>
						</div>
					</div>
					<details id="geo-all-models" class="geo-all-models">
						<summary><?php esc_html_e( 'All models, cheapest first', 'geo-inspector' ); ?> <span id="geo-model-count"></span></summary>
						<div class="geo-model-tools">
							<label for="geo-model-search" class="screen-reader-text"><?php esc_html_e( 'Filter models', 'geo-inspector' ); ?></label>
							<input type="search" id="geo-model-search" class="regular-text" placeholder="<?php esc_attr_e( 'Filter: claude, llama, mistral…', 'geo-inspector' ); ?>" />
							<label><input type="checkbox" id="geo-model-eligible" checked /> <?php esc_html_e( 'Only suitable models (JSON-schema output, 32k+ context, text)', 'geo-inspector' ); ?></label>
							<button type="button" class="button" id="geo-refresh-models"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Refresh list', 'geo-inspector' ); ?></button>
						</div>
						<div class="geo-model-table-wrap"><table class="widefat striped geo-model-table">
							<thead><tr>
								<th scope="col"><?php esc_html_e( 'Model', 'geo-inspector' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Input $/1M', 'geo-inspector' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Output $/1M', 'geo-inspector' ); ?></th>
								<th scope="col"><?php esc_html_e( '≈ per audit', 'geo-inspector' ); ?></th>
								<th scope="col"><?php esc_html_e( 'Context', 'geo-inspector' ); ?></th>
								<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'geo-inspector' ); ?></span></th>
							</tr></thead>
							<tbody id="geo-model-rows"></tbody>
						</table></div>
					</details>
					<p class="geo-help geo-price-note" id="geo-price-note"></p>
				</section>

				<section class="geo-card" id="geo-sec-cost" aria-labelledby="geo-h-cost">
					<header class="geo-card-head">
						<span class="geo-step" aria-hidden="true">3</span>
						<div>
							<h2 id="geo-h-cost"><?php esc_html_e( 'Cost controls', 'geo-inspector' ); ?></h2>
							<p><?php esc_html_e( 'Every AI audit spends money on your API account. These limits keep that predictable.', 'geo-inspector' ); ?></p>
						</div>
					</header>
					<table class="form-table geo-form-table" role="presentation">
						<tr>
							<th scope="row"><label for="geo-cap"><?php esc_html_e( 'Who can run AI audits', 'geo-inspector' ); ?></label></th>
							<td>
								<select id="geo-cap" name="geo_inspector[llm_capability]">
									<?php
									$caps = array(
										'manage_options'    => __( 'Administrators only', 'geo-inspector' ),
										'edit_others_posts' => __( 'Editors and administrators', 'geo-inspector' ),
										'publish_posts'     => __( 'Authors and above', 'geo-inspector' ),
										'edit_posts'        => __( 'Contributors and above', 'geo-inspector' ),
									);
									foreach ( $caps as $cap => $label ) {
										printf( '<option value="%s" %s>%s</option>', esc_attr( $cap ), selected( $s['llm_capability'], $cap, false ), esc_html( $label ) );
									}
									?>
								</select>
								<p class="description"><?php esc_html_e( 'Anyone who can edit a post can still run the free local checks.', 'geo-inspector' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="geo-limit"><?php esc_html_e( 'AI audits per user per 24h', 'geo-inspector' ); ?></label></th>
							<td><input type="number" id="geo-limit" min="0" max="1000" name="geo_inspector[daily_user_limit]" value="<?php echo esc_attr( (string) $s['daily_user_limit'] ); ?>" class="small-text" /> <span class="description"><?php esc_html_e( '0 = unlimited', 'geo-inspector' ); ?></span></td>
						</tr>
						<tr>
							<th scope="row"><label for="geo-maxout"><?php esc_html_e( 'Max output tokens', 'geo-inspector' ); ?></label></th>
							<td><input type="number" id="geo-maxout" min="500" max="32000" name="geo_inspector[max_output_tokens]" value="<?php echo esc_attr( (string) $s['max_output_tokens'] ); ?>" class="small-text" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="geo-maxin"><?php esc_html_e( 'Max article characters', 'geo-inspector' ); ?></label></th>
							<td><input type="number" id="geo-maxin" min="2000" max="400000" name="geo_inspector[max_input_chars]" value="<?php echo esc_attr( (string) $s['max_input_chars'] ); ?>" class="small-text geo-wide-number" />
							<p class="description"><?php esc_html_e( 'Longer articles are refused with a clear message, never silently truncated.', 'geo-inspector' ); ?></p></td>
						</tr>
						<tr>
							<th scope="row"><label for="geo-timeout"><?php esc_html_e( 'Request timeout (seconds)', 'geo-inspector' ); ?></label></th>
							<td><input type="number" id="geo-timeout" min="10" max="300" name="geo_inspector[timeout]" value="<?php echo esc_attr( (string) $s['timeout'] ); ?>" class="small-text" /></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Price for estimates (USD per 1M tokens)', 'geo-inspector' ); ?></th>
							<td>
								<div class="geo-inline">
									<label><?php esc_html_e( 'Input', 'geo-inspector' ); ?> <input type="text" inputmode="decimal" name="geo_inspector[price_input_per_mtok]" value="<?php echo esc_attr( (string) $s['price_input_per_mtok'] ); ?>" class="small-text" /></label>
									<label><?php esc_html_e( 'Output', 'geo-inspector' ); ?> <input type="text" inputmode="decimal" name="geo_inspector[price_output_per_mtok]" value="<?php echo esc_attr( (string) $s['price_output_per_mtok'] ); ?>" class="small-text" /></label>
								</div>
								<p class="description"><?php esc_html_e( 'Optional. Used only for the pre-run estimate. If empty, OpenRouter\'s public list price is used when available; otherwise the estimate is shown as unknown (never as free). Actual cost is shown only when the provider reports it.', 'geo-inspector' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Repair attempt', 'geo-inspector' ); ?></th>
							<td><label><input type="checkbox" name="geo_inspector[allow_repair]" value="1" <?php checked( $s['allow_repair'] ); ?> /> <?php esc_html_e( 'If the model returns malformed output, ask it once to correct it.', 'geo-inspector' ); ?></label>
							<p class="description"><?php esc_html_e( 'This makes one extra, billed request in that case. Off by default.', 'geo-inspector' ); ?></p></td>
						</tr>
					</table>
				</section>

				<section class="geo-card" id="geo-sec-privacy" aria-labelledby="geo-h-privacy">
					<header class="geo-card-head">
						<span class="geo-step" aria-hidden="true">4</span>
						<div>
							<h2 id="geo-h-privacy"><?php esc_html_e( 'Data and privacy', 'geo-inspector' ); ?></h2>
							<p><?php esc_html_e( 'What leaves your site, and how long results are kept.', 'geo-inspector' ); ?></p>
						</div>
					</header>
					<div class="geo-callout is-info"><span class="dashicons dashicons-shield" aria-hidden="true"></span><p><?php esc_html_e( 'Nothing is sent anywhere until an editor clicks “Analyze” and confirms. Then the saved article (title, excerpt, block text, headings, link URLs, post type, language, dates) and the local check results are sent to the selected provider only. No telemetry is sent to IvanLabs. Prompts, article text and keys are never written to logs.', 'geo-inspector' ); ?></p></div>
					<table class="form-table geo-form-table" role="presentation">
						<tr>
							<th scope="row"><label for="geo-retention"><?php esc_html_e( 'Keep audit results for (days)', 'geo-inspector' ); ?></label></th>
							<td><input type="number" id="geo-retention" min="1" max="3650" name="geo_inspector[retention_days]" value="<?php echo esc_attr( (string) $s['retention_days'] ); ?>" class="small-text" /></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'On uninstall', 'geo-inspector' ); ?></th>
							<td><label><input type="checkbox" name="geo_inspector[delete_data_on_uninstall]" value="1" <?php checked( $s['delete_data_on_uninstall'] ); ?> /> <?php esc_html_e( 'Delete all audits, settings and stored keys when the plugin is deleted.', 'geo-inspector' ); ?></label></td>
						</tr>
					</table>
				</section>

				<section class="geo-card" id="geo-sec-advanced" aria-labelledby="geo-h-advanced">
					<header class="geo-card-head">
						<span class="geo-step" aria-hidden="true">5</span>
						<div>
							<h2 id="geo-h-advanced"><?php esc_html_e( 'Advanced: local endpoints', 'geo-inspector' ); ?></h2>
							<p><?php esc_html_e( 'Only needed for a model server on your own network, such as a local LLM.', 'geo-inspector' ); ?></p>
						</div>
					</header>
					<div class="geo-callout is-warn"><span class="dashicons dashicons-warning" aria-hidden="true"></span><p><?php esc_html_e( 'Risk: allowing private or loopback addresses lets this site send requests inside your network. Only allowlist hosts you run yourself (e.g. a local LLM server).', 'geo-inspector' ); ?></p></div>
					<table class="form-table geo-form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Allow local endpoints', 'geo-inspector' ); ?></th>
							<td><label><input type="checkbox" name="geo_inspector[allow_local_endpoints]" value="1" <?php checked( $s['allow_local_endpoints'] ); ?> /> <?php esc_html_e( 'Enable the allowlist below', 'geo-inspector' ); ?></label></td>
						</tr>
						<tr>
							<th scope="row"><label for="geo-allowlist"><?php esc_html_e( 'Allowlist (host:port per line)', 'geo-inspector' ); ?></label></th>
							<td><textarea id="geo-allowlist" name="geo_inspector[local_endpoint_allowlist]" rows="3" class="large-text code" placeholder="localhost:11434"><?php echo esc_textarea( $s['local_endpoint_allowlist'] ); ?></textarea></td>
						</tr>
					</table>
				</section>

				<div class="geo-savebar">
					<?php submit_button( __( 'Save Changes', 'geo-inspector' ), 'primary large', 'submit', false ); ?>
					<span class="geo-savebar-note"><?php esc_html_e( 'Changes apply to new audits. Existing results are kept.', 'geo-inspector' ); ?></span>
				</div>
			</form>

			<section class="geo-card geo-methodology" id="geo-sec-method" aria-labelledby="geo-h-method">
				<header class="geo-card-head">
					<span class="geo-step is-plain dashicons dashicons-chart-bar" aria-hidden="true"></span>
					<div>
						<h2 id="geo-h-method"><?php esc_html_e( 'Methodology', 'geo-inspector' ); ?></h2>
						<p><?php esc_html_e( 'The AI model scores each category 0–100 (or “not assessable”) and must cite block IDs and exact excerpts; the plugin checks every excerpt against your text. The overall score is computed by the plugin, not the model, and is hidden when less than the threshold of weighted categories could be assessed.', 'geo-inspector' ); ?></p>
					</div>
				</header>
				<table class="widefat striped geo-rubric">
					<thead><tr><th><?php esc_html_e( 'Category', 'geo-inspector' ); ?></th><th class="geo-num"><?php esc_html_e( 'Weight', 'geo-inspector' ); ?></th><th><?php esc_html_e( 'What is evaluated', 'geo-inspector' ); ?></th></tr></thead>
					<tbody>
					<?php foreach ( $this->plugin->rubric->categories as $c ) : ?>
						<tr>
							<td class="geo-rubric-cat"><?php echo esc_html( $c['label'] ); ?></td>
							<td class="geo-num"><span class="geo-weight" style="--w: <?php echo esc_attr( (string) (int) $c['weight'] ); ?>"><?php echo esc_html( (string) $c['weight'] ); ?></span></td>
							<td><?php echo esc_html( $c['focus'] ); ?></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				<p class="geo-help">
					<?php
					/* translators: 1: rubric version, 2: coverage threshold */
					printf( esc_html__( 'Rubric v%1$s. Coverage threshold: %2$d%%. Weights and threshold are initial hypotheses, not validated ranking factors of any search or answer engine.', 'geo-inspector' ), esc_html( $this->plugin->rubric->version ), (int) $this->plugin->rubric->coverage_threshold );
					?>
				</p>
			</section>

			<p class="geo-docs-footer">
				<span class="dashicons dashicons-book-alt" aria-hidden="true"></span>
				<a href="<?php echo esc_url( $this->ivanlabs_url( 'wordpress/geo-inspector/', 'settings-footer' ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Read the full documentation', 'geo-inspector' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'geo-inspector' ); ?></span></a>
			</p>
		</div>
		<?php
	}
}
