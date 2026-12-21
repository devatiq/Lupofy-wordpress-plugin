<?php
/**
 * Admin menu, connect screen, and settings dashboard for Lupofy.
 *
 * @package Lupofy
 */

namespace Lupofy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and persists the Lupofy top-level wp-admin dashboard & settings page.
 */
class Settings {

	/**
	 * Option name for plugin settings.
	 *
	 * @var string
	 */
	const OPTION_NAME = 'lupofy_settings';

	/**
	 * Auth service.
	 *
	 * @var Auth
	 */
	private $auth;

	/**
	 * API client.
	 *
	 * @var API
	 */
	private $api;

	/**
	 * Constructor.
	 *
	 * @param Auth $auth Authentication service.
	 * @param API  $api  API client.
	 */
	public function __construct( Auth $auth, API $api ) {
		$this->auth = $auth;
		$this->api  = $api;

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_lupofy_refresh_cache', array( $this, 'handle_refresh_cache' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Register the top-level Lupofy admin menu.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Lupofy', 'lupofy' ),
			__( 'Lupofy', 'lupofy' ),
			'manage_options',
			'lupofy',
			array( $this, 'render_page' ),
			LUPOFY_PLUGIN_URL . 'assets/icons/lupofy-icon.svg',
			58
		);
	}

	/**
	 * Register the lupofy_settings option with strict sanitization.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			'lupofy_settings_group',
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => lupofy_get_default_settings(),
			)
		);
	}

	/**
	 * Handle manual "Refresh account data" action.
	 *
	 * @return void
	 */
	public function handle_refresh_cache() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'lupofy' ) );
		}

		check_admin_referer( 'lupofy_refresh_cache_action' );

		$this->auth->clear_account_caches();
		$this->api->clear_stats_caches();
		if ( $this->auth->is_connected() ) {
			$this->api->get_me( true );
			$this->api->get_domains( true );
			$this->api->get_usage( true );
		}

		set_transient(
			'lupofy_admin_flash_' . get_current_user_id(),
			array(
				'type'    => 'success',
				'message' => __( 'Account, domains, and usage data synced from Lupofy.', 'lupofy' ),
			),
			2 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( admin_url( 'admin.php?page=lupofy' ) );
		exit;
	}

	/**
	 * Enqueue admin CSS and JS on Lupofy settings page, post lists, dashboard, and classic editor.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		wp_add_inline_style(
			'admin-menu',
			'#adminmenu .toplevel_page_lupofy .wp-menu-image img { padding-top: 5px !important; }'
		);

		if ( ! $this->screen_needs_assets( $hook_suffix ) ) {
			return;
		}

		wp_enqueue_style(
			'lupofy-admin',
			LUPOFY_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			LUPOFY_VERSION
		);

		wp_enqueue_script(
			'lupofy-admin',
			LUPOFY_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			LUPOFY_VERSION,
			true
		);

		$settings = lupofy_get_settings();

		wp_localize_script(
			'lupofy-admin',
			'lupofyAdmin',
			array(
				'restUrl'      => esc_url_raw( rest_url( 'lupofy/v1/' ) ),
				'nonce'        => wp_create_nonce( 'wp_rest' ),
				'settingsUrl'  => esc_url_raw( admin_url( 'admin.php?page=lupofy' ) ),
				'showColumnQr' => ! empty( $settings['show_column_qr'] ),
				'i18n'         => array(
					'copied'            => __( 'Copied!', 'lupofy' ),
					'copy'              => __( 'Copy', 'lupofy' ),
					'showQr'            => __( 'Show QR code', 'lupofy' ),
					'creating'          => __( 'Creating...', 'lupofy' ),
					'create'            => __( 'Create', 'lupofy' ),
					'createError'       => __( "Couldn't reach Lupofy, try again.", 'lupofy' ),
					'disconnectConfirm' => __( 'Disconnect this site from Lupofy? Your existing short links will keep working on Lupofy.', 'lupofy' ),
					'clicksLabel'       => __( 'clicks', 'lupofy' ),
					'editAlias'         => __( 'Edit alias', 'lupofy' ),
					'save'              => __( 'Save', 'lupofy' ),
					'cancel'            => __( 'Cancel', 'lupofy' ),
					'saving'            => __( 'Saving...', 'lupofy' ),
					'loadingQr'         => __( 'Generating QR code...', 'lupofy' ),
					'qrTitle'           => __( 'Short Link QR Code', 'lupofy' ),
					'downloadPng'       => __( 'Download PNG', 'lupofy' ),
					'downloadSvg'       => __( 'Download SVG', 'lupofy' ),
					'upgrade'           => __( 'Upgrade plan', 'lupofy' ),
					'reconnect'         => __( 'Reconnect', 'lupofy' ),
					'aliasPlaceholder'  => __( 'Alias (optional)', 'lupofy' ),
					'refresh'           => __( 'Refresh', 'lupofy' ),
					'refreshing'        => __( 'Refreshing...', 'lupofy' ),
					'updatedJustNow'    => __( 'Updated just now', 'lupofy' ),
					'close'             => __( 'Close', 'lupofy' ),
					'qrAlt'             => __( 'QR code for this short link', 'lupofy' ),
				),
			)
		);
	}

	/**
	 * Whether the current admin screen shows a Lupofy UI that needs admin.css and admin.js.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return bool
	 */
	private function screen_needs_assets( $hook_suffix ) {
		if ( 'toplevel_page_lupofy' === $hook_suffix ) {
			return true;
		}

		$settings = lupofy_get_settings();

		if ( 'index.php' === $hook_suffix ) {
			return ! empty( $settings['show_dashboard_widget'] ) && current_user_can( 'edit_posts' ) && $this->auth->is_connected();
		}

		if ( ! in_array( $hook_suffix, array( 'edit.php', 'post.php', 'post-new.php' ), true ) ) {
			return false;
		}

		$screen     = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, $post_types, true ) ) {
			return false;
		}

		if ( 'edit.php' === $hook_suffix ) {
			return ! empty( $settings['show_clicks_column'] );
		}

		return true;
	}

	/**
	 * Sanitize settings on save and clear cached account/domain/usage transients.
	 *
	 * @param mixed $input Raw POST input.
	 * @return array<string, mixed>
	 */
	public function sanitize_settings( $input ) {
		$defaults = lupofy_get_default_settings();
		if ( ! is_array( $input ) ) {
			$input = array();
		}

		$public_post_types = array_keys( $this->get_selectable_post_types() );
		$selected_types    = array();
		if ( ! empty( $input['post_types'] ) && is_array( $input['post_types'] ) ) {
			foreach ( $input['post_types'] as $pt ) {
				$pt = sanitize_key( (string) $pt );
				if ( in_array( $pt, $public_post_types, true ) ) {
					$selected_types[] = $pt;
				}
			}
		}

		$allowed_networks  = array( 'x', 'facebook', 'linkedin', 'whatsapp', 'copy' );
		$selected_networks = array();
		if ( ! empty( $input['share_buttons_networks'] ) && is_array( $input['share_buttons_networks'] ) ) {
			foreach ( $input['share_buttons_networks'] as $network ) {
				$network = sanitize_key( (string) $network );
				if ( in_array( $network, $allowed_networks, true ) ) {
					$selected_networks[] = $network;
				}
			}
		}

		$alias_style = isset( $input['alias_style'] ) ? sanitize_key( (string) $input['alias_style'] ) : $defaults['alias_style'];
		if ( ! in_array( $alias_style, array( 'post_slug', 'generated' ), true ) ) {
			$alias_style = 'post_slug';
		}

		$position = isset( $input['share_buttons_position'] ) ? sanitize_key( (string) $input['share_buttons_position'] ) : $defaults['share_buttons_position'];
		if ( ! in_array( $position, array( 'after_content', 'none' ), true ) ) {
			$position = 'after_content';
		}

		$domain_id = isset( $input['domain_id'] ) ? sanitize_text_field( (string) $input['domain_id'] ) : '';
		if ( '' !== $domain_id && $this->auth->is_connected() ) {
			$usable = $this->api->get_usable_domains();
			if ( ! is_wp_error( $usable ) ) {
				$usable_ids = array();
				foreach ( $usable as $domain ) {
					if ( isset( $domain['id'] ) ) {
						$usable_ids[] = (string) $domain['id'];
					}
				}
				// Fall back to the workspace default when the domain is not usable in this workspace.
				if ( ! in_array( $domain_id, $usable_ids, true ) ) {
					$domain_id = '';
				}
			}
		}

		$sanitized = array(
			'domain_id'                  => $domain_id,
			'auto_create'                => ! empty( $input['auto_create'] ),
			'post_types'                 => $selected_types,
			'alias_style'                => $alias_style,
			'update_on_permalink_change' => ! empty( $input['update_on_permalink_change'] ),
			'show_clicks_column'         => ! empty( $input['show_clicks_column'] ),
			'show_column_qr'             => ! empty( $input['show_column_qr'] ),
			'show_dashboard_widget'      => ! empty( $input['show_dashboard_widget'] ),
			'share_buttons_enabled'      => ! empty( $input['share_buttons_enabled'] ),
			'share_buttons_networks'     => $selected_networks,
			'share_buttons_position'     => $position,
			'delete_data_on_uninstall'   => ! empty( $input['delete_data_on_uninstall'] ),
		);

		// Per spec: clear GET /me, GET /domains, and GET /usage caches whenever settings are saved.
		$this->auth->clear_account_caches();

		return $sanitized;
	}

	/**
	 * Render the Lupofy admin dashboard (Not connected OR Connected).
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$flash_key = 'lupofy_admin_flash_' . get_current_user_id();
		$flash     = get_transient( $flash_key );
		if ( false !== $flash ) {
			delete_transient( $flash_key );
		}

		$is_connected = $this->auth->is_connected();
		$me           = null;
		$domains      = array();
		$usage        = null;
		$api_error    = null;

		if ( $is_connected ) {
			$me_res = $this->api->get_me();
			if ( is_wp_error( $me_res ) ) {
				if ( 'unauthorized' === $me_res->get_error_code() ) {
					$is_connected = false;
				} else {
					$api_error = $me_res;
				}
			} else {
				$me = $me_res;
			}
		}

		if ( $is_connected ) {
			$domains_res = $this->api->get_usable_domains();
			if ( ! is_wp_error( $domains_res ) ) {
				$domains = $domains_res;
			}

			$usage_res = $this->api->get_usage();
			if ( ! is_wp_error( $usage_res ) ) {
				$usage = $usage_res;
			}
		}

		echo '<div class="wrap lupofy-wrap">';
		$this->render_header( $is_connected, $me );

		if ( is_array( $flash ) && ! empty( $flash['message'] ) ) {
			$notice_class = ( isset( $flash['type'] ) && 'error' === $flash['type'] ) ? 'lupofy-alert--error' : 'lupofy-alert--success';
			printf(
				'<div class="lupofy-alert %1$s" role="status"><span class="lupofy-alert__dot"></span><p>%2$s</p></div>',
				esc_attr( $notice_class ),
				esc_html( (string) $flash['message'] )
			);
		}

		// Show settings saved confirmation when WordPress Settings API redirects back.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Standard WP settings-updated flag.
		if ( isset( $_GET['settings-updated'] ) && 'true' === sanitize_text_field( wp_unslash( $_GET['settings-updated'] ) ) ) {
			printf(
				'<div class="lupofy-alert lupofy-alert--success" role="status"><span class="lupofy-alert__dot"></span><p>%s</p></div>',
				esc_html__( 'Settings saved successfully.', 'lupofy' )
			);
		}

		if ( is_wp_error( $api_error ) ) {
			printf(
				'<div class="lupofy-alert lupofy-alert--warning" role="alert"><span class="lupofy-alert__dot"></span><p>%s</p></div>',
				esc_html( $api_error->get_error_message() )
			);
		}

		if ( ! $is_connected ) {
			$this->render_connect_screen();
		} else {
			$this->render_connected_dashboard( $me, $domains, $usage );
		}

		echo '</div>';
	}

	/**
	 * Render the sleek top brand header bar.
	 *
	 * @param bool                      $is_connected Connection state.
	 * @param array<string, mixed>|null $me           Account details from GET /me.
	 * @return void
	 */
	private function render_header( $is_connected, ?array $me = null ) {
		$workspace_name = $this->extract_workspace_name( $me );
		$plan_label     = $this->extract_plan_name( $me );
		$is_free_plan   = ( '' === $plan_label || 'free' === strtolower( trim( $plan_label ) ) );
		$billing_url    = lupofy_get_app_base_url() . '/dashboard/billing';
		$refresh_url    = wp_nonce_url( admin_url( 'admin-post.php?action=lupofy_refresh_cache' ), 'lupofy_refresh_cache_action' );
		?>
		<header class="lupofy-topbar">
			<div class="lupofy-topbar__brand">
				<span class="lupofy-logo-mark" aria-hidden="true">
					<svg xmlns="http://www.w3.org/2000/svg" version="1.1" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 512 512">
						<defs>
							<linearGradient id="lupofy-logo-gradient" x1="178.68" y1="72.5" x2="411.62" y2="454.72" gradientUnits="userSpaceOnUse">
								<stop offset="0" stop-color="#559fff"/>
								<stop offset=".41" stop-color="#3b7ff4"/>
								<stop offset=".76" stop-color="#2a6bed"/>
								<stop offset="1" stop-color="#2564eb"/>
							</linearGradient>
							<filter id="lupofy-logo-shadow" x="56.58" y="1.57" width="398.85" height="508.86" filterUnits="userSpaceOnUse">
								<feOffset dx="0" dy="0"/>
								<feGaussianBlur result="blur" stdDeviation="5"/>
								<feFlood flood-color="#05f" flood-opacity=".25"/>
								<feComposite in2="blur" operator="in"/>
								<feComposite in="SourceGraphic"/>
							</filter>
						</defs>
						<path fill="url(#lupofy-logo-gradient)" filter="url(#lupofy-logo-shadow)" d="M455.42,112.51c0-28.39-10.83-56.79-32.53-78.45-43.33-43.33-113.61-43.33-156.93,0l-66.56,66.56-39.77,39.8-71.98,71.94c-1.44,1.44-2.82,2.88-4.13,4.39-.51.58-1.02,1.15-1.51,1.73-.74.83-1.44,1.7-2.12,2.53-.42.51-.83,1.06-1.22,1.57-.67.83-1.28,1.67-1.89,2.5-.83,1.12-1.63,2.27-2.43,3.46-1.42,2.09-2.74,4.26-3.97,6.47-.33.6-.67,1.2-1,1.8-.03.1-.1.16-.13.26-.1.19-.22.38-.32.61-.03.06-.06.1-.1.16-.03.1-.1.22-.16.32-.03.1-.1.22-.16.32-.61,1.15-1.19,2.31-1.73,3.49-.26.51-.51,1.06-.74,1.57-.26.61-.54,1.22-.8,1.83-.03.03-.03.1-.06.13-.19.42-.35.83-.51,1.25-.51,1.25-.96,2.44-1.44,3.69-.03.1-.1.22-.13.32l-.19.58c-.29.77-.54,1.51-.8,2.28-.26.77-.51,1.54-.74,2.28-.32,1.06-.64,2.15-.93,3.2-9.9,35.67-.8,75.5,27.21,103.51l81.82,81.82,34.1,34.07c42.59,42.59,111.62,42.59,154.24,0l32.59-32.59c42.59-42.59,42.59-111.65,0-154.24l-34.07-34.1,66.56-66.56c21.7-21.66,32.53-50.06,32.53-78.48ZM383.13,152.44l-65.95,65.95-39.8,39.77-12.88,12.88c-3.3,3.3-8.62,3.78-12.31.83-3.65-2.88-7.24-7.47-7.15-14.16.19-9.68,6.63-18.43,15.77-21.54,2.28-.78,4.88-1.3,7.85-1.35,4.63-.08,9.24-.86,13.37-2.95,6.62-3.35,14.73-9.73,15.82-21.28.7-7.15-1.86-14.32-6.73-19.58-3.69-3.94-9.33-8.14-17.5-9.97-9.42-2.11-19.26,0-27.56,4.97-7.44,4.45-18.04,12.05-28.17,23.65-18.97,21.76-25.06,52.43-13.56,78.9,6.25,14.29,17.69,28.27,38.39,35.57,0,0,35.41,13.49,73.84-26.79l32.21,32.21c22.84,22.84,22.84,59.87,0,82.71l-26.21,26.21c-22.84,22.84-59.87,22.84-82.71,0l-32.21-32.21-39.19-39.19-41.18-41.18c-20.35-21.02-20.13-54.58.64-75.34l70.95-70.92,39.77-39.8,65.95-65.95c21.69-21.7,56.85-21.7,78.55,0,10.83,10.86,16.25,25.06,16.25,39.26s-5.42,28.46-16.25,39.29Z"/>
					</svg>
				</span>
				<div class="lupofy-topbar__titles">
					<h1 class="lupofy-topbar__name"><?php esc_html_e( 'Lupofy', 'lupofy' ); ?></h1>
					<span class="lupofy-topbar__tagline"><?php esc_html_e( 'Branded Short Links & Analytics', 'lupofy' ); ?></span>
				</div>
				<?php if ( $is_connected ) : ?>
					<span class="lupofy-pill lupofy-pill--connected">
						<span class="lupofy-pill__dot"></span>
						<?php esc_html_e( 'Connected', 'lupofy' ); ?>
					</span>
					<?php if ( '' !== $workspace_name ) : ?>
						<span class="lupofy-pill lupofy-pill--neutral"><?php echo esc_html( $workspace_name ); ?></span>
					<?php endif; ?>
					<?php if ( '' !== $plan_label ) : ?>
						<span class="lupofy-pill lupofy-pill--brand"><?php echo esc_html( $plan_label ); ?></span>
						<?php if ( $is_free_plan ) : ?>
							<a href="<?php echo esc_url( $billing_url ); ?>" target="_blank" rel="noopener noreferrer" class="lupofy-btn lupofy-btn--primary lupofy-btn--xs">
								<?php esc_html_e( 'Upgrade', 'lupofy' ); ?>
							</a>
						<?php endif; ?>
					<?php endif; ?>
				<?php endif; ?>
			</div>
			<div class="lupofy-topbar__actions">
				<?php if ( $is_connected ) : ?>
					<a href="<?php echo esc_url( $refresh_url ); ?>" class="lupofy-btn lupofy-btn--ghost">
						<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
						<?php esc_html_e( 'Sync data', 'lupofy' ); ?>
					</a>
					<a href="<?php echo esc_url( lupofy_get_app_base_url() . '/dashboard/links' ); ?>" target="_blank" rel="noopener noreferrer" class="lupofy-btn lupofy-btn--outline">
						<?php esc_html_e( 'Open Lupofy', 'lupofy' ); ?>
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
					</a>
				<?php else : ?>
					<a href="https://docs.lupofy.com" target="_blank" rel="noopener noreferrer" class="lupofy-btn lupofy-btn--ghost">
						<?php esc_html_e( 'Documentation', 'lupofy' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</header>
		<?php
	}

	/**
	 * Render the Not Connected onboarding card matching the spec copy.
	 *
	 * @return void
	 */
	private function render_connect_screen() {
		$connect_url = $this->auth->get_connect_action_url();
		?>
		<div class="lupofy-hero">
			<div class="lupofy-hero__card">
				<div class="lupofy-hero__badge">
					<?php esc_html_e( 'One-click OAuth connection, no API keys needed', 'lupofy' ); ?>
				</div>

				<h2 class="lupofy-hero__title">
					<?php esc_html_e( 'Branded short links for every post', 'lupofy' ); ?>
				</h2>

				<p class="lupofy-hero__subtitle">
					<?php esc_html_e( 'Connect your Lupofy account to create short links on your own domain and see clicks right in WordPress.', 'lupofy' ); ?>
				</p>

				<div class="lupofy-hero__cta">
					<a href="<?php echo esc_url( $connect_url ); ?>" class="lupofy-btn lupofy-btn--primary lupofy-btn--lg">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>
						<?php esc_html_e( 'Connect to Lupofy', 'lupofy' ); ?>
					</a>
					<a href="<?php echo esc_url( lupofy_get_app_base_url() . '/register' ); ?>" target="_blank" rel="noopener noreferrer" class="lupofy-hero__secondary-link">
						<?php esc_html_e( 'No account? Create one free', 'lupofy' ); ?> &rarr;
					</a>
				</div>

				<div class="lupofy-hero__features">
					<div class="lupofy-feature-item">
						<div class="lupofy-feature-item__icon" aria-hidden="true">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
						</div>
						<div>
							<h3><?php esc_html_e( 'Auto-created on publish', 'lupofy' ); ?></h3>
							<p><?php esc_html_e( 'Generate clean branded links on your custom domain automatically in the background.', 'lupofy' ); ?></p>
						</div>
					</div>
					<div class="lupofy-feature-item">
						<div class="lupofy-feature-item__icon" aria-hidden="true">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
						</div>
						<div>
							<h3><?php esc_html_e( 'Clicks inside wp-admin', 'lupofy' ); ?></h3>
							<p><?php esc_html_e( 'Track total and 7-day click counts in the editor, Posts list, and Dashboard widget.', 'lupofy' ); ?></p>
						</div>
					</div>
					<div class="lupofy-feature-item">
						<div class="lupofy-feature-item__icon" aria-hidden="true">
							<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
						</div>
						<div>
							<h3><?php esc_html_e( 'QR codes & share tools', 'lupofy' ); ?></h3>
							<p><?php esc_html_e( 'Download PNG/SVG QR codes from the editor, plus lightweight shortcodes and share buttons.', 'lupofy' ); ?></p>
						</div>
					</div>
				</div>

				<p class="lupofy-hero__privacy">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
					<?php esc_html_e( 'The plugin sends Lupofy your site URL and name, and each post\'s URL, title, ID, and alias. It never sends data about your visitors.', 'lupofy' ); ?>
				</p>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Connected settings dashboard.
	 *
	 * @param array<string, mixed>|null        $me      Account info from GET /me.
	 * @param array<int, array<string, mixed>> $domains Usable domains from GET /domains.
	 * @param array<string, mixed>|null        $usage   Usage metrics from GET /usage.
	 * @return void
	 */
	private function render_connected_dashboard( ?array $me, array $domains, ?array $usage ) {
		$settings       = lupofy_get_settings();
		$post_types     = $this->get_selectable_post_types();
		$disconnect_url = $this->auth->get_disconnect_action_url();

		$account_name   = $this->extract_account_name( $me );
		$account_email  = $this->extract_account_email( $me );
		$plan_name      = $this->extract_plan_name( $me );
		$workspace_name = $this->extract_workspace_name( $me );

		$links_usage = $this->extract_usage_pair( $usage, 'links' );
		$edits_usage = $this->extract_usage_pair( $usage, 'edits' );
		$qr_usage    = $this->extract_usage_pair( $usage, 'qr' );
		$reset_label = $this->get_usage_reset_label( $usage );

		$links_pct  = ( $links_usage['limit'] > 0 ) ? min( 100, (int) round( ( $links_usage['used'] / $links_usage['limit'] ) * 100 ) ) : 0;
		$near_limit = ( $links_usage['limit'] > 0 && $links_pct >= 80 );
		$at_limit   = ( $links_usage['limit'] > 0 && $links_usage['used'] >= $links_usage['limit'] );

		$billing_url  = lupofy_get_app_base_url() . '/dashboard/billing';
		$is_free_plan = ( '' === $plan_name || 'free' === strtolower( trim( $plan_name ) ) );
		?>
		<div class="lupofy-overview-grid">
			<!-- Account Card -->
			<section class="lupofy-card lupofy-card--account">
				<div class="lupofy-card__header">
					<div>
						<h2 class="lupofy-card__title"><?php esc_html_e( 'Connected Account', 'lupofy' ); ?></h2>
						<p class="lupofy-card__desc"><?php esc_html_e( 'One WordPress site linked to one Lupofy workspace.', 'lupofy' ); ?></p>
					</div>
					<a href="<?php echo esc_url( $disconnect_url ); ?>" class="lupofy-btn lupofy-btn--danger-ghost lupofy-disconnect-btn">
						<?php esc_html_e( 'Disconnect', 'lupofy' ); ?>
					</a>
				</div>
				<div class="lupofy-account-meta">
					<div class="lupofy-meta-cell">
						<span class="lupofy-meta-cell__label"><?php esc_html_e( 'Account', 'lupofy' ); ?></span>
						<strong class="lupofy-meta-cell__value"><?php echo esc_html( '' !== $account_name ? $account_name : __( 'Connected User', 'lupofy' ) ); ?></strong>
						<?php if ( '' !== $account_email ) : ?>
							<span class="lupofy-meta-cell__sub"><?php echo esc_html( $account_email ); ?></span>
						<?php endif; ?>
					</div>
					<div class="lupofy-meta-cell">
						<span class="lupofy-meta-cell__label"><?php esc_html_e( 'Workspace', 'lupofy' ); ?></span>
						<strong class="lupofy-meta-cell__value"><?php echo esc_html( '' !== $workspace_name ? $workspace_name : __( 'Default Workspace', 'lupofy' ) ); ?></strong>
					</div>
					<div class="lupofy-meta-cell">
						<span class="lupofy-meta-cell__label"><?php esc_html_e( 'Plan', 'lupofy' ); ?></span>
						<strong class="lupofy-meta-cell__value lupofy-plan-row">
							<span class="lupofy-pill lupofy-pill--brand"><?php echo esc_html( '' !== $plan_name ? $plan_name : __( 'Free', 'lupofy' ) ); ?></span>
							
						</strong>
						<span class="lupofy-meta-cell__sub"><?php esc_html_e( 'To switch workspaces, disconnect and reconnect.', 'lupofy' ); ?></span>
					</div>
				</div>
			</section>

			<!-- Usage Card -->
			<section class="lupofy-card lupofy-card--usage">
				<div class="lupofy-card__header">
					<div>
						<h2 class="lupofy-card__title"><?php esc_html_e( 'Plan Usage', 'lupofy' ); ?></h2>
						<p class="lupofy-card__desc"><?php esc_html_e( 'WordPress links share your workspace allowance.', 'lupofy' ); ?></p>
					</div>
					<?php if ( $near_limit || $at_limit ) : ?>
						<a href="<?php echo esc_url( $billing_url ); ?>" target="_blank" rel="noopener noreferrer" class="lupofy-btn lupofy-btn--primary lupofy-btn--sm">
							<?php esc_html_e( 'Upgrade', 'lupofy' ); ?>
						</a>
					<?php endif; ?>
				</div>

				<?php if ( $at_limit ) : ?>
					<div class="lupofy-inline-banner lupofy-inline-banner--danger">
						<?php
						printf(
							/* translators: %d: plan link limit */
							esc_html__( "You've reached your plan limit of %d links this period.", 'lupofy' ),
							(int) $links_usage['limit']
						);
						?>
						<a href="<?php echo esc_url( $billing_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade plan', 'lupofy' ); ?> &rarr;</a>
					</div>
				<?php elseif ( $near_limit ) : ?>
					<div class="lupofy-inline-banner lupofy-inline-banner--warning">
						<?php esc_html_e( "You're approaching your plan link limit.", 'lupofy' ); ?>
						<a href="<?php echo esc_url( $billing_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Upgrade plan', 'lupofy' ); ?> &rarr;</a>
					</div>
				<?php endif; ?>

				<div class="lupofy-usage-bars">
					<?php
					$this->render_usage_row(
						__( 'Short Links', 'lupofy' ),
						$links_usage['used'],
						$links_usage['limit'],
						true
					);

					if ( $edits_usage['limit'] > 0 || $edits_usage['used'] > 0 ) {
						$this->render_usage_row(
							__( 'Link Edits', 'lupofy' ),
							$edits_usage['used'],
							$edits_usage['limit'],
							false
						);
					}

					if ( $qr_usage['limit'] > 0 || $qr_usage['used'] > 0 ) {
						$this->render_usage_row(
							__( 'QR Codes', 'lupofy' ),
							$qr_usage['used'],
							$qr_usage['limit'],
							false
						);
					}
					?>
				</div>
				<?php if ( '' !== $reset_label ) : ?>
					<p class="lupofy-card__desc"><?php echo esc_html( $reset_label ); ?></p>
				<?php endif; ?>
			</section>
		</div>

		<form method="post" action="options.php" class="lupofy-settings-form">
			<?php settings_fields( 'lupofy_settings_group' ); ?>

			<div class="lupofy-settings-layout">
				<div class="lupofy-settings-main">
					<!-- Link Creation & Domain Card -->
					<section class="lupofy-card">
						<div class="lupofy-card__header">
							<div>
								<h2 class="lupofy-card__title"><?php esc_html_e( 'Link Creation & Branded Domain', 'lupofy' ); ?></h2>
								<p class="lupofy-card__desc"><?php esc_html_e( 'Choose which domain and alias format to use when short links are created.', 'lupofy' ); ?></p>
							</div>
						</div>

						<div class="lupofy-field-group">
							<div class="lupofy-field">
								<label for="lupofy_domain_id" class="lupofy-field__label">
									<?php esc_html_e( 'Domain', 'lupofy' ); ?>
								</label>
								<div class="lupofy-field__control">
									<select id="lupofy_domain_id" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[domain_id]" class="lupofy-select">
										<option value="" <?php selected( $settings['domain_id'], '' ); ?>>
											<?php esc_html_e( 'Workspace default', 'lupofy' ); ?>
										</option>
										<?php foreach ( $domains as $domain ) : ?>
											<?php
											$dom_id    = isset( $domain['id'] ) ? (string) $domain['id'] : '';
											$dom_label = isset( $domain['domain'] ) ? (string) $domain['domain'] : ( isset( $domain['name'] ) ? (string) $domain['name'] : $dom_id );
											if ( '' === $dom_id ) {
												continue;
											}
											?>
											<option value="<?php echo esc_attr( $dom_id ); ?>" <?php selected( $settings['domain_id'], $dom_id ); ?>>
												<?php echo esc_html( $dom_label ); ?>
											</option>
										<?php endforeach; ?>
									</select>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Only active, usable domains in your connected workspace are listed.', 'lupofy' ); ?>
									</p>
								</div>
							</div>

							<div class="lupofy-field lupofy-field--toggle">
								<div class="lupofy-field__text">
									<label for="lupofy_auto_create" class="lupofy-field__label">
										<?php esc_html_e( 'Auto-create on publish', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Automatically create a branded short link in the background when a post is first published.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_auto_create" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[auto_create]" value="1" <?php checked( ! empty( $settings['auto_create'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>

							<div class="lupofy-field lupofy-field--nested" data-lupofy-depends="lupofy_auto_create">
								<span class="lupofy-field__label"><?php esc_html_e( 'Post types to include', 'lupofy' ); ?></span>
								<div class="lupofy-checkbox-pills">
									<?php
									$selected_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
									foreach ( $post_types as $pt_slug => $pt_obj ) :
										$is_checked = in_array( $pt_slug, $selected_types, true );
										?>
										<label class="lupofy-check-pill <?php echo esc_attr( $is_checked ? 'is-checked' : '' ); ?>">
											<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[post_types][]" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( $is_checked ); ?> />
											<span><?php echo esc_html( $pt_obj->labels->name ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
								<p class="lupofy-field__help">
									<?php esc_html_e( 'Selected post types get auto-creation, the editor short link box, and the Clicks column.', 'lupofy' ); ?>
								</p>
							</div>

							<div class="lupofy-field">
								<span class="lupofy-field__label"><?php esc_html_e( 'Alias style', 'lupofy' ); ?></span>
								<div class="lupofy-radio-cards">
									<label class="lupofy-radio-card <?php echo esc_attr( ( 'post_slug' === $settings['alias_style'] ) ? 'is-selected' : '' ); ?>">
										<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[alias_style]" value="post_slug" <?php checked( $settings['alias_style'], 'post_slug' ); ?> />
										<span class="lupofy-radio-card__body">
											<strong><?php esc_html_e( 'Post slug', 'lupofy' ); ?></strong>
											<span><?php esc_html_e( 'e.g. go.domain.com/spring-guide (falls back automatically if taken)', 'lupofy' ); ?></span>
										</span>
									</label>

									<label class="lupofy-radio-card <?php echo esc_attr( ( 'generated' === $settings['alias_style'] ) ? 'is-selected' : '' ); ?>">
										<input type="radio" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[alias_style]" value="generated" <?php checked( $settings['alias_style'], 'generated' ); ?> />
										<span class="lupofy-radio-card__body">
											<strong><?php esc_html_e( 'Let Lupofy generate one', 'lupofy' ); ?></strong>
											<span><?php esc_html_e( 'e.g. go.domain.com/k9x2p (compact generated short code)', 'lupofy' ); ?></span>
										</span>
									</label>
									
								</div>
							</div>

							<div class="lupofy-field lupofy-field--toggle">
								<div class="lupofy-field__text">
									<label for="lupofy_update_permalink" class="lupofy-field__label">
										<?php esc_html_e( 'Update destination when the permalink changes', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Each destination update counts as an edit toward your plan limit. WordPress already redirects old slugs when this is off.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_update_permalink" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[update_on_permalink_change]" value="1" <?php checked( ! empty( $settings['update_on_permalink_change'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>
						</div>
					</section>

					<!-- Admin UI Card -->
					<section class="lupofy-card">
						<div class="lupofy-card__header">
							<div>
								<h2 class="lupofy-card__title"><?php esc_html_e( 'WordPress Admin & Analytics', 'lupofy' ); ?></h2>
								<p class="lupofy-card__desc"><?php esc_html_e( 'Control where Lupofy click stats appear in your WordPress dashboard.', 'lupofy' ); ?></p>
							</div>
						</div>

						<div class="lupofy-field-group">
							<div class="lupofy-field lupofy-field--toggle">
								<div class="lupofy-field__text">
									<label for="lupofy_show_clicks_column" class="lupofy-field__label">
										<?php esc_html_e( 'Show Clicks column', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Display total clicks and a one-click copy link in your Posts and Pages list tables.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_show_clicks_column" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[show_clicks_column]" value="1" <?php checked( ! empty( $settings['show_clicks_column'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>

							<div class="lupofy-field lupofy-field--toggle lupofy-field--nested" data-lupofy-depends="lupofy_show_clicks_column">
								<div class="lupofy-field__text">
									<label for="lupofy_show_column_qr" class="lupofy-field__label">
										<?php esc_html_e( 'Show QR button in Clicks column', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Add a quick QR code button next to each short link in the Posts and Pages lists to preview and download PNG or SVG QR codes.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_show_column_qr" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[show_column_qr]" value="1" <?php checked( ! empty( $settings['show_column_qr'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>

							<div class="lupofy-field lupofy-field--toggle">
								<div class="lupofy-field__text">
									<label for="lupofy_show_dashboard_widget" class="lupofy-field__label">
										<?php esc_html_e( 'Dashboard widget', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Show "Lupofy: top links this week" on the main WordPress Dashboard screen.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_show_dashboard_widget" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[show_dashboard_widget]" value="1" <?php checked( ! empty( $settings['show_dashboard_widget'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>
						</div>
					</section>

					<!-- Share Buttons Card -->
					<section class="lupofy-card">
						<div class="lupofy-card__header">
							<div>
								<h2 class="lupofy-card__title"><?php esc_html_e( 'Share Buttons', 'lupofy' ); ?></h2>
								<p class="lupofy-card__desc"><?php esc_html_e( 'Lightweight buttons that share your Lupofy short link with zero third-party scripts.', 'lupofy' ); ?></p>
							</div>
						</div>

						<div class="lupofy-field-group">
							<div class="lupofy-field lupofy-field--toggle">
								<div class="lupofy-field__text">
									<label for="lupofy_share_buttons_enabled" class="lupofy-field__label">
										<?php esc_html_e( 'Enable share buttons', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Shares use your post short link so every click from social networks is tracked in Lupofy.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_share_buttons_enabled" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[share_buttons_enabled]" value="1" <?php checked( ! empty( $settings['share_buttons_enabled'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>

							<div class="lupofy-field lupofy-field--nested" data-lupofy-depends="lupofy_share_buttons_enabled">
								<span class="lupofy-field__label"><?php esc_html_e( 'Networks', 'lupofy' ); ?></span>
								<div class="lupofy-checkbox-pills">
									<?php
									$available_networks = array(
										'x'        => __( 'X', 'lupofy' ),
										'facebook' => __( 'Facebook', 'lupofy' ),
										'linkedin' => __( 'LinkedIn', 'lupofy' ),
										'whatsapp' => __( 'WhatsApp', 'lupofy' ),
										'copy'     => __( 'Copy link', 'lupofy' ),
									);
									$active_networks    = is_array( $settings['share_buttons_networks'] ) ? $settings['share_buttons_networks'] : array();
									foreach ( $available_networks as $net_key => $net_label ) :
										$is_checked = in_array( $net_key, $active_networks, true );
										?>
										<label class="lupofy-check-pill <?php echo esc_attr( $is_checked ? 'is-checked' : '' ); ?>">
											<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[share_buttons_networks][]" value="<?php echo esc_attr( $net_key ); ?>" <?php checked( $is_checked ); ?> />
											<span><?php echo esc_html( $net_label ); ?></span>
										</label>
									<?php endforeach; ?>
								</div>
							</div>

							<div class="lupofy-field lupofy-field--nested" data-lupofy-depends="lupofy_share_buttons_enabled">
								<label for="lupofy_share_position" class="lupofy-field__label">
									<?php esc_html_e( 'Position', 'lupofy' ); ?>
								</label>
								<div class="lupofy-field__control">
									<select id="lupofy_share_position" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[share_buttons_position]" class="lupofy-select">
										<option value="after_content" <?php selected( $settings['share_buttons_position'], 'after_content' ); ?>>
											<?php esc_html_e( 'After content', 'lupofy' ); ?>
										</option>
										<option value="none" <?php selected( $settings['share_buttons_position'], 'none' ); ?>>
											<?php esc_html_e( 'None (manual via shortcode only)', 'lupofy' ); ?>
										</option>
									</select>
								</div>
							</div>
						</div>
					</section>

					<!-- Data & Uninstall Card -->
					<section class="lupofy-card">
						<div class="lupofy-card__header">
							<div>
								<h2 class="lupofy-card__title"><?php esc_html_e( 'Data & Uninstall', 'lupofy' ); ?></h2>
								<p class="lupofy-card__desc"><?php esc_html_e( 'Manage what happens to stored post link metadata if you uninstall Lupofy.', 'lupofy' ); ?></p>
							</div>
						</div>

						<div class="lupofy-field-group">
							<div class="lupofy-field lupofy-field--toggle">
								<div class="lupofy-field__text">
									<label for="lupofy_delete_data" class="lupofy-field__label">
										<?php esc_html_e( 'Delete all Lupofy data on uninstall', 'lupofy' ); ?>
									</label>
									<p class="lupofy-field__help">
										<?php esc_html_e( 'Off by default so your post short links automatically come back if you reinstall. Enable to also remove _lupofy_* post meta on uninstall.', 'lupofy' ); ?>
									</p>
								</div>
								<label class="lupofy-switch">
									<input type="checkbox" id="lupofy_delete_data" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?> />
									<span class="lupofy-switch__slider"></span>
								</label>
							</div>

							<div class="lupofy-info-callout">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
								<span><?php esc_html_e( 'Your short links keep working on Lupofy even if you disconnect or uninstall this plugin.', 'lupofy' ); ?></span>
							</div>
						</div>
					</section>

					<div class="lupofy-save-bar">
						<button type="submit" class="lupofy-btn lupofy-btn--primary lupofy-btn--lg">
							<?php esc_html_e( 'Save Changes', 'lupofy' ); ?>
						</button>
					</div>
				</div>

				<aside class="lupofy-settings-sidebar">
					<section class="lupofy-card lupofy-card--sticky">
						<h3 class="lupofy-card__title"><?php esc_html_e( 'Shortcode Quick Reference', 'lupofy' ); ?></h3>
						<p class="lupofy-card__desc"><?php esc_html_e( 'Embed the current post short link anywhere in your content or templates.', 'lupofy' ); ?></p>

						<div class="lupofy-shortcode-list">
							<div class="lupofy-shortcode-item">
								<span class="lupofy-shortcode-item__label"><?php esc_html_e( 'Basic short link', 'lupofy' ); ?></span>
								<div class="lupofy-code-copy">
									<code>[lupofy_link]</code>
									<button type="button" class="lupofy-copy-trigger" data-lupofy-copy="[lupofy_link]" title="<?php esc_attr_e( 'Copy shortcode', 'lupofy' ); ?>">
										<?php esc_html_e( 'Copy', 'lupofy' ); ?>
									</button>
								</div>
							</div>
							<div class="lupofy-shortcode-item">
								<span class="lupofy-shortcode-item__label"><?php esc_html_e( 'Custom text + Copy button', 'lupofy' ); ?></span>
								<div class="lupofy-code-copy">
									<code>[lupofy_link text="Share link" copy="yes"]</code>
									<button type="button" class="lupofy-copy-trigger" data-lupofy-copy='[lupofy_link text="Share link" copy="yes"]' title="<?php esc_attr_e( 'Copy shortcode', 'lupofy' ); ?>">
										<?php esc_html_e( 'Copy', 'lupofy' ); ?>
									</button>
								</div>
							</div>
							<div class="lupofy-shortcode-item">
								<span class="lupofy-shortcode-item__label"><?php esc_html_e( 'With QR code image', 'lupofy' ); ?></span>
								<div class="lupofy-code-copy">
									<code>[lupofy_link copy="yes" qr="yes"]</code>
									<button type="button" class="lupofy-copy-trigger" data-lupofy-copy='[lupofy_link copy="yes" qr="yes"]' title="<?php esc_attr_e( 'Copy shortcode', 'lupofy' ); ?>">
										<?php esc_html_e( 'Copy', 'lupofy' ); ?>
									</button>
								</div>
							</div>
						</div>

						<hr class="lupofy-divider" />

						<h3 class="lupofy-card__title"><?php esc_html_e( 'Helpful Links', 'lupofy' ); ?></h3>
						<ul class="lupofy-help-links">
							<li><a href="<?php echo esc_url( lupofy_get_app_base_url() . '/dashboard/links' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Lupofy Dashboard', 'lupofy' ); ?> &nearr;</a></li>
							<li><a href="https://docs.lupofy.com" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Lupofy Help Center', 'lupofy' ); ?> &nearr;</a></li>
							<li><a href="https://lupofy.com/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy Policy', 'lupofy' ); ?> &nearr;</a></li>
							<li><a href="https://lupofy.com/terms" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Terms of Service', 'lupofy' ); ?> &nearr;</a></li>
							<li><a href="https://lupofy.com/dashboard/support/tickets" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Contact Support', 'lupofy' ); ?> &nearr;</a></li>
						</ul>
					</section>
				</aside>
			</div>
		</form>
		<?php
	}

	/**
	 * Render a single usage progress bar row.
	 *
	 * @param string $label      Metric label.
	 * @param int    $used       Used count.
	 * @param int    $limit      Allowed limit.
	 * @param bool   $is_primary Emphasize primary links metric.
	 * @return void
	 */
	private function render_usage_row( $label, $used, $limit, $is_primary = false ) {
		$percent   = ( $limit > 0 ) ? min( 100, (int) round( ( $used / $limit ) * 100 ) ) : 0;
		$bar_class = 'lupofy-progress__fill';
		if ( $limit > 0 && $used >= $limit ) {
			$bar_class .= ' is-danger';
		} elseif ( $limit > 0 && $percent >= 80 ) {
			$bar_class .= ' is-warning';
		}
		?>
		<div class="lupofy-usage-row <?php echo esc_attr( $is_primary ? 'lupofy-usage-row--primary' : '' ); ?>">
			<div class="lupofy-usage-row__head">
				<span class="lupofy-usage-row__label"><?php echo esc_html( $label ); ?></span>
				<span class="lupofy-usage-row__nums">
					<strong><?php echo esc_html( number_format_i18n( $used ) ); ?></strong>
					<?php if ( $limit > 0 ) : ?>
						<span>/ <?php echo esc_html( number_format_i18n( $limit ) ); ?></span>
					<?php else : ?>
						<span>/ <?php esc_html_e( 'Unlimited', 'lupofy' ); ?></span>
					<?php endif; ?>
				</span>
			</div>
			<div class="lupofy-progress" role="progressbar" aria-valuenow="<?php echo esc_attr( (string) $percent ); ?>" aria-valuemin="0" aria-valuemax="100">
				<div class="<?php echo esc_attr( $bar_class ); ?>" style="width: <?php echo esc_attr( (string) $percent ); ?>%;"></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Return public post types with an admin UI, excluding attachments and Elementor templates.
	 *
	 * @return array<string, \WP_Post_Type>
	 */
	private function get_selectable_post_types() {
		$types = get_post_types(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'objects'
		);

		$filtered = array();
		foreach ( $types as $slug => $pt_obj ) {
			if ( in_array( $slug, array( 'attachment', 'elementor_library' ), true ) ) {
				continue;
			}

			$filtered[ $slug ] = $pt_obj;
		}

		/**
		 * Filters the post types selectable on the Lupofy settings page.
		 *
		 * @param array<string, \WP_Post_Type> $filtered Filtered public post type objects.
		 */
		return (array) apply_filters( 'lupofy_selectable_post_types', $filtered );
	}

	/**
	 * Extract account name safely from GET /me payload.
	 *
	 * @param array<string, mixed>|null $me Response from GET /me.
	 * @return string
	 */
	private function extract_account_name( ?array $me ) {
		if ( ! is_array( $me ) ) {
			return '';
		}
		if ( ! empty( $me['name'] ) ) {
			return (string) $me['name'];
		}
		if ( isset( $me['user']['name'] ) ) {
			return (string) $me['user']['name'];
		}
		return '';
	}

	/**
	 * Extract account email safely from GET /me payload.
	 *
	 * @param array<string, mixed>|null $me Response from GET /me.
	 * @return string
	 */
	private function extract_account_email( ?array $me ) {
		if ( ! is_array( $me ) ) {
			return '';
		}
		if ( ! empty( $me['email'] ) ) {
			return (string) $me['email'];
		}
		if ( isset( $me['user']['email'] ) ) {
			return (string) $me['user']['email'];
		}
		return '';
	}

	/**
	 * Extract plan name safely from GET /me payload.
	 *
	 * @param array<string, mixed>|null $me Response from GET /me.
	 * @return string
	 */
	private function extract_plan_name( ?array $me ) {
		if ( ! is_array( $me ) ) {
			return '';
		}
		if ( isset( $me['plan'] ) && is_string( $me['plan'] ) ) {
			return ucfirst( $me['plan'] );
		}
		if ( isset( $me['plan']['name'] ) ) {
			return ucfirst( (string) $me['plan']['name'] );
		}
		return '';
	}

	/**
	 * Extract workspace name safely from GET /me payload.
	 *
	 * @param array<string, mixed>|null $me Response from GET /me.
	 * @return string
	 */
	private function extract_workspace_name( ?array $me ) {
		if ( ! is_array( $me ) ) {
			return '';
		}
		if ( isset( $me['workspace']['name'] ) ) {
			return (string) $me['workspace']['name'];
		}
		if ( ! empty( $me['workspace_name'] ) ) {
			return (string) $me['workspace_name'];
		}
		return '';
	}

	/**
	 * Build the Plan Usage reset line from GET /usage period.end.
	 *
	 * @param array<string, mixed>|null $usage Usage payload.
	 * @return string Formatted reset text, or empty string when the period is missing.
	 */
	private function get_usage_reset_label( ?array $usage ) {
		if ( ! is_array( $usage ) || empty( $usage['period'] ) || ! is_array( $usage['period'] ) || empty( $usage['period']['end'] ) ) {
			return '';
		}

		$end_ts = strtotime( (string) $usage['period']['end'] );
		if ( false === $end_ts ) {
			return '';
		}

		$formatted = wp_date( get_option( 'date_format' ), $end_ts );
		if ( ! is_string( $formatted ) || '' === $formatted ) {
			return '';
		}

		return sprintf(
			/* translators: %s: plan reset date */
			__( 'Resets on %s', 'lupofy' ),
			$formatted
		);
	}

	/**
	 * Normalize a usage pair (used/limit) from GET /usage.
	 *
	 * @param array<string, mixed>|null $usage Usage payload.
	 * @param string                    $key   Metric key ('links', 'edits', 'qr').
	 * @return array<string, int>
	 */
	private function extract_usage_pair( ?array $usage, $key ) {
		if ( ! is_array( $usage ) ) {
			return array(
				'used'  => 0,
				'limit' => 0,
			);
		}

		$candidates = array( $key );
		if ( 'qr' === $key ) {
			$candidates[] = 'qr_codes';
		}

		foreach ( $candidates as $candidate ) {
			if ( isset( $usage[ $candidate ] ) && is_array( $usage[ $candidate ] ) ) {
				$bucket = $usage[ $candidate ];
				$used   = isset( $bucket['used'] ) ? absint( $bucket['used'] ) : 0;
				$limit  = isset( $bucket['limit'] ) ? absint( $bucket['limit'] ) : ( isset( $bucket['allowed'] ) ? absint( $bucket['allowed'] ) : 0 );
				return array(
					'used'  => $used,
					'limit' => $limit,
				);
			}

			if ( isset( $usage[ $candidate . '_used' ] ) ) {
				$used  = absint( $usage[ $candidate . '_used' ] );
				$limit = isset( $usage[ $candidate . '_limit' ] ) ? absint( $usage[ $candidate . '_limit' ] ) : ( isset( $usage[ $candidate . '_allowed' ] ) ? absint( $usage[ $candidate . '_allowed' ] ) : 0 );
				return array(
					'used'  => $used,
					'limit' => $limit,
				);
			}
		}

		return array(
			'used'  => 0,
			'limit' => 0,
		);
	}
}
