<?php
/**
 * Admin UI: Block Editor panel loader, Classic Editor meta box, Posts Clicks column, and Dashboard widget.
 *
 * @package Lupofy
 */

namespace Lupofy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Integrates Lupofy short links and analytics into WordPress admin screens.
 */
class Admin_UI {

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
	 * Publish service.
	 *
	 * @var Publish
	 */
	private $publish;

	/**
	 * Per-request memoized stats map for the Posts/Pages list table.
	 *
	 * @var array<string, array<string, int>>|null
	 */
	private $column_stats = null;

	/**
	 * Unix timestamp when column stats were last fetched from Lupofy.
	 *
	 * @var int
	 */
	private $column_stats_fetched_at = 0;

	/**
	 * Constructor.
	 *
	 * @param Auth    $auth    Authentication service.
	 * @param API     $api     API client.
	 * @param Publish $publish Publish handler.
	 */
	public function __construct( Auth $auth, API $api, Publish $publish ) {
		$this->auth    = $auth;
		$this->api     = $api;
		$this->publish = $publish;

		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_block_editor_assets' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_classic_meta_box' ) );
		add_action( 'save_post', array( $this, 'save_classic_meta_box' ), 10, 1 );
		add_action( 'admin_init', array( $this, 'register_list_columns' ) );
		add_action( 'admin_init', array( $this, 'handle_refresh_column_stats' ) );
		add_action( 'manage_posts_extra_tablenav', array( $this, 'render_column_refresh_button' ) );
		add_action( 'wp_dashboard_setup', array( $this, 'register_dashboard_widget' ) );
	}

	/**
	 * Enqueue the compiled React sidebar panel in the Block Editor for included post types.
	 *
	 * @return void
	 */
	public function enqueue_block_editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || empty( $screen->post_type ) ) {
			return;
		}

		$settings   = lupofy_get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		if ( ! in_array( $screen->post_type, $post_types, true ) ) {
			return;
		}

		$asset_file = LUPOFY_PLUGIN_DIR . 'assets/build/editor.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: array(
				'dependencies' => array(
					'wp-plugins',
					'wp-editor',
					'wp-edit-post',
					'wp-components',
					'wp-data',
					'wp-element',
					'wp-api-fetch',
					'wp-i18n',
				),
				'version'      => LUPOFY_VERSION,
			);

		wp_enqueue_style(
			'lupofy-admin',
			LUPOFY_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			LUPOFY_VERSION
		);

		wp_enqueue_script(
			'lupofy-editor',
			LUPOFY_PLUGIN_URL . 'assets/build/editor.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);

		wp_set_script_translations( 'lupofy-editor', 'lupofy', LUPOFY_PLUGIN_DIR . 'languages' );

		wp_localize_script(
			'lupofy-editor',
			'lupofyEditor',
			array(
				'connected'   => $this->auth->is_connected(),
				'autoCreate'  => ! empty( $settings['auto_create'] ),
				'settingsUrl' => esc_url_raw( admin_url( 'admin.php?page=lupofy' ) ),
			)
		);
	}

	/**
	 * Register the Classic Editor meta box (hidden in Block Editor via __back_compat_meta_box).
	 *
	 * @return void
	 */
	public function register_classic_meta_box() {
		$settings   = lupofy_get_settings();
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );

		foreach ( $post_types as $post_type ) {
			if ( ! post_type_exists( $post_type ) ) {
				continue;
			}

			add_meta_box(
				'lupofy_short_link_box',
				__( 'Lupofy Short Link', 'lupofy' ),
				array( $this, 'render_classic_meta_box' ),
				$post_type,
				'side',
				'default',
				array(
					'__back_compat_meta_box' => true,
				)
			);
		}
	}

	/**
	 * Render the Classic Editor meta box with parity to the Block Editor panel.
	 *
	 * @param \WP_Post $post Current post object.
	 * @return void
	 */
	public function render_classic_meta_box( \WP_Post $post ) {
		wp_nonce_field( 'lupofy_classic_meta_save', 'lupofy_classic_meta_nonce' );

		$is_connected  = $this->auth->is_connected();
		$settings      = lupofy_get_settings();
		$settings_url  = admin_url( 'admin.php?page=lupofy' );
		$link_id       = (string) get_post_meta( $post->ID, '_lupofy_link_id', true );
		$short_url     = (string) get_post_meta( $post->ID, '_lupofy_short_url', true );
		$alias         = (string) get_post_meta( $post->ID, '_lupofy_alias', true );
		$dashboard_url = (string) get_post_meta( $post->ID, '_lupofy_dashboard_url', true );
		$custom_alias  = (string) get_post_meta( $post->ID, '_lupofy_custom_alias', true );
		$stored_error  = get_post_meta( $post->ID, '_lupofy_error', true );

		echo '<div id="lupofy-classic-box" class="lupofy-editor-box" data-post-id="' . esc_attr( (string) $post->ID ) . '">';

		if ( ! $is_connected ) {
			echo '<div class="lupofy-editor-notice lupofy-editor-notice--info">';
			echo '<p class="lupofy-mb-8">' . esc_html__( 'Connect your Lupofy account to create branded short links and track clicks.', 'lupofy' ) . '</p>';
			echo '<a href="' . esc_url( $settings_url ) . '" class="button button-primary">' . esc_html__( 'Connect to Lupofy', 'lupofy' ) . '</a>';
			echo '</div></div>';
			return;
		}

		// Render any stored error notice with relevant Upgrade/Reconnect link.
		if ( is_array( $stored_error ) && ! empty( $stored_error['message'] ) ) {
			echo '<div class="lupofy-editor-notice lupofy-editor-notice--error">';
			echo '<span>' . esc_html( (string) $stored_error['message'] ) . '</span>';
			if ( ! empty( $stored_error['upgrade_url'] ) ) {
				echo '<br><a href="' . esc_url( (string) $stored_error['upgrade_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Upgrade plan', 'lupofy' ) . ' &rarr;</a>';
			} elseif ( isset( $stored_error['code'] ) && 'unauthorized' === $stored_error['code'] ) {
				echo '<br><a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Reconnect', 'lupofy' ) . ' &rarr;</a>';
			} elseif ( isset( $stored_error['code'] ) && 'domain_not_allowed' === $stored_error['code'] ) {
				echo '<br><a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Choose another domain', 'lupofy' ) . ' &rarr;</a>';
			}
			echo '</div>';
		}

		if ( '' !== $link_id && '' !== $short_url ) {
			if ( '' === $alias ) {
				$alias = trim( (string) wp_parse_url( $short_url, PHP_URL_PATH ), '/' );
			}
			if ( '' === $dashboard_url ) {
				$dashboard_url = lupofy_get_app_base_url() . '/links/' . rawurlencode( $link_id );
			}

			$clicks_7d        = 0;
			$clicks_total     = 0;
			$stats_updated_at = 0;
			$stats_res        = $this->api->get_stats_with_meta( array( $link_id ), '7d' );
			if ( ! is_wp_error( $stats_res ) ) {
				$stats_updated_at = isset( $stats_res['fetched_at'] ) ? absint( $stats_res['fetched_at'] ) : time();
				if ( isset( $stats_res['stats'][ $link_id ] ) ) {
					$clicks_7d    = (int) $stats_res['stats'][ $link_id ]['clicks_period'];
					$clicks_total = (int) $stats_res['stats'][ $link_id ]['clicks_total'];
				}
			}

			$display_url     = preg_replace( '#^https?://#', '', $short_url );
			$freshness_label = $this->format_updated_ago( $stats_updated_at );
			?>
			<div class="lupofy-editor-url-card">
				<a href="<?php echo esc_url( $short_url ); ?>" target="_blank" rel="noopener noreferrer" data-lupofy-short-url-display>
					<?php echo esc_html( (string) $display_url ); ?>
				</a>
				<button type="button" class="button button-small" data-lupofy-copy="<?php echo esc_attr( $short_url ); ?>">
					<?php esc_html_e( 'Copy', 'lupofy' ); ?>
				</button>
			</div>

			<div class="lupofy-editor-stats">
				<div class="lupofy-stat-box">
					<span class="lupofy-stat-box__num" data-lupofy-clicks-7d><?php echo esc_html( number_format_i18n( $clicks_7d ) ); ?></span>
					<span class="lupofy-stat-box__label"><?php esc_html_e( 'Last 7 days', 'lupofy' ); ?></span>
				</div>
				<div class="lupofy-stat-box">
					<span class="lupofy-stat-box__num" data-lupofy-clicks-total><?php echo esc_html( number_format_i18n( $clicks_total ) ); ?></span>
					<span class="lupofy-stat-box__label"><?php esc_html_e( 'Total clicks', 'lupofy' ); ?></span>
				</div>
			</div>

			<div class="lupofy-stats-freshness">
				<span data-lupofy-freshness-text><?php echo esc_html( $freshness_label ); ?></span>
				<button type="button" class="button-link lupofy-refresh-link" data-lupofy-action="refresh-stats">
					<?php esc_html_e( 'Refresh', 'lupofy' ); ?>
				</button>
			</div>

			<div class="lupofy-editor-actions">
				<button type="button" class="button button-secondary button-small" data-lupofy-action="toggle-edit-alias">
					<?php esc_html_e( 'Edit alias', 'lupofy' ); ?>
				</button>
				<button type="button" class="button button-secondary button-small" data-lupofy-action="open-qr">
					<?php esc_html_e( 'QR code', 'lupofy' ); ?>
				</button>
				<a href="<?php echo esc_url( $dashboard_url ); ?>" target="_blank" rel="noopener noreferrer" class="button button-link button-small">
					<?php echo esc_html__( 'Open in Lupofy', 'lupofy' ) . ' ↗'; ?>
				</a>
			</div>

			<div class="lupofy-editor-alias-form" hidden>
				<label for="lupofy_edit_alias_input"><strong><?php esc_html_e( 'Custom alias', 'lupofy' ); ?></strong></label>
				<input type="text" id="lupofy_edit_alias_input" data-lupofy-alias-input value="<?php echo esc_attr( $alias ); ?>" />
				<div class="lupofy-editor-actions">
					<button type="button" class="button button-primary button-small" data-lupofy-action="save-alias">
						<?php esc_html_e( 'Save', 'lupofy' ); ?>
					</button>
					<button type="button" class="button button-small" data-lupofy-action="cancel-alias">
						<?php esc_html_e( 'Cancel', 'lupofy' ); ?>
					</button>
				</div>
			</div>
			<?php
		} elseif ( 'publish' !== $post->post_status ) {
			?>
			<div class="lupofy-editor-notice lupofy-editor-notice--info">
				<?php
				if ( ! empty( $settings['auto_create'] ) ) {
					esc_html_e( 'A short link will be created when you publish.', 'lupofy' );
				} else {
					esc_html_e( 'Auto-create is off. You can create a short link after publishing.', 'lupofy' );
				}
				?>
			</div>
			<div>
				<label for="lupofy_custom_alias_input" class="lupofy-block-label">
					<?php esc_html_e( 'Custom alias (optional)', 'lupofy' ); ?>
				</label>
				<input type="text" id="lupofy_custom_alias_input" name="lupofy_custom_alias" value="<?php echo esc_attr( $custom_alias ); ?>" placeholder="<?php esc_attr_e( 'e.g. spring-guide', 'lupofy' ); ?>" class="widefat" />
			</div>
			<?php
		} else {
			$suggested_alias = $this->publish->get_suggested_alias( $post );
			$prefill_alias   = '' !== $custom_alias ? $custom_alias : $suggested_alias;
			?>
			<p class="lupofy-m-0 lupofy-muted">
				<?php esc_html_e( 'This published post does not have a Lupofy short link yet.', 'lupofy' ); ?>
			</p>
			<div>
				<label for="lupofy_custom_alias_input" class="lupofy-block-label">
					<?php esc_html_e( 'Custom alias (optional)', 'lupofy' ); ?>
				</label>
				<input type="text" id="lupofy_custom_alias_input" name="lupofy_custom_alias" value="<?php echo esc_attr( $prefill_alias ); ?>" data-suggested-alias="<?php echo esc_attr( $suggested_alias ); ?>" placeholder="<?php esc_attr_e( 'Leave blank to auto-generate', 'lupofy' ); ?>" class="widefat" />
			</div>
			<div>
				<button type="button" class="button button-primary" data-lupofy-action="create" data-default-label="<?php esc_attr_e( 'Create short link', 'lupofy' ); ?>">
					<?php esc_html_e( 'Create short link', 'lupofy' ); ?>
				</button>
			</div>
			<?php
		}

		echo '</div>';
	}

	/**
	 * Save optional pre-publish alias from Classic Editor meta box.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function save_classic_meta_box( $post_id ) {
		if ( ! isset( $_POST['lupofy_classic_meta_nonce'] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['lupofy_classic_meta_nonce'] ) ), 'lupofy_classic_meta_save' ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( '' !== (string) get_post_meta( $post_id, '_lupofy_link_id', true ) ) {
			return;
		}

		if ( isset( $_POST['lupofy_custom_alias'] ) ) {
			$raw_alias = sanitize_text_field( wp_unslash( $_POST['lupofy_custom_alias'] ) );
			$alias     = lupofy_sanitize_alias( $raw_alias );
			if ( '' !== $alias ) {
				update_post_meta( $post_id, '_lupofy_custom_alias', $alias );
			} else {
				delete_post_meta( $post_id, '_lupofy_custom_alias' );
			}
		}
	}

	/**
	 * Register the Clicks column on Posts, Pages, and other included post types (no sorting in v1).
	 *
	 * @return void
	 */
	public function register_list_columns() {
		$settings = lupofy_get_settings();
		if ( empty( $settings['show_clicks_column'] ) ) {
			return;
		}

		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		foreach ( $post_types as $post_type ) {
			add_filter( "manage_{$post_type}_posts_columns", array( $this, 'add_clicks_column' ) );
			add_action( "manage_{$post_type}_posts_custom_column", array( $this, 'render_clicks_column' ), 10, 2 );
		}
	}

	/**
	 * Add the Clicks column header to list tables.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public function add_clicks_column( $columns ) {
		$columns['lupofy_clicks'] = __( 'Clicks', 'lupofy' );
		return $columns;
	}

	/**
	 * Render a single cell of the Clicks column using ONE batched GET /links/stats call per page load.
	 *
	 * @param string $column_name Current column name.
	 * @param int    $post_id     Post ID.
	 * @return void
	 */
	public function render_clicks_column( $column_name, $post_id ) {
		if ( 'lupofy_clicks' !== $column_name ) {
			return;
		}

		$this->prime_column_stats();

		$link_id   = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		$short_url = (string) get_post_meta( $post_id, '_lupofy_short_url', true );

		echo '<div class="lupofy-col-cell">';

		if ( '' !== $link_id && '' !== $short_url ) {
			$clicks      = ( is_array( $this->column_stats ) && isset( $this->column_stats[ $link_id ]['clicks_total'] ) )
				? (int) $this->column_stats[ $link_id ]['clicks_total']
				: 0;
			$display_url = preg_replace( '#^https?://#', '', $short_url );

			echo '<div class="lupofy-col-clicks" title="' . esc_attr( $this->format_updated_ago( $this->column_stats_fetched_at ) ) . '">';
			echo '<span class="lupofy-col-clicks__badge">' . esc_html( number_format_i18n( $clicks ) ) . '</span> ';
			echo esc_html( _n( 'click', 'clicks', $clicks, 'lupofy' ) );
			echo '</div>';

			echo '<div class="lupofy-col-url-row">';
			printf(
				'<a class="lupofy-col-url" href="%1$s" target="_blank" rel="noopener noreferrer" title="%1$s">%2$s</a>',
				esc_url( $short_url ),
				esc_html( (string) $display_url )
			);
			printf(
				'<button type="button" class="lupofy-icon-btn" data-lupofy-copy="%1$s" title="%2$s" aria-label="%2$s"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg></button>',
				esc_attr( $short_url ),
				esc_attr__( 'Copy short link', 'lupofy' )
			);

			$settings = lupofy_get_settings();
			if ( ! empty( $settings['show_column_qr'] ) && $this->auth->is_connected() && current_user_can( 'edit_post', $post_id ) ) {
				printf(
					'<button type="button" class="lupofy-icon-btn" data-lupofy-col-qr="%1$d" title="%2$s" aria-label="%2$s"><svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3zM20 14h1v3h-1zM14 20h3v1h-3zM18 18h3v3h-3z"/></svg></button>',
					absint( $post_id ),
					esc_attr__( 'Show QR code', 'lupofy' )
				);
			}
			echo '</div>';
		} elseif ( 'publish' === get_post_status( $post_id ) && $this->auth->is_connected() && current_user_can( 'edit_post', $post_id ) ) {
			$row_post        = get_post( $post_id );
			$suggested_alias = $row_post instanceof \WP_Post ? $this->publish->get_suggested_alias( $row_post ) : '';
			printf(
				'<button type="button" class="lupofy-col-create-btn" data-post-id="%1$d" data-suggested-alias="%2$s">%3$s</button>',
				absint( $post_id ),
				esc_attr( $suggested_alias ),
				esc_html__( 'Create', 'lupofy' )
			);
		} else {
			echo '<span aria-hidden="true">&mdash;</span>';
		}

		echo '</div>';
	}

	/**
	 * Fetch click stats for all rows visible on the current admin list page in ONE API call.
	 *
	 * @return void
	 */
	private function prime_column_stats() {
		if ( null !== $this->column_stats ) {
			return;
		}

		$this->column_stats = array();

		if ( ! $this->auth->is_connected() ) {
			return;
		}

		global $wp_query;
		if ( ! isset( $wp_query ) || empty( $wp_query->posts ) || ! is_array( $wp_query->posts ) ) {
			return;
		}

		$link_ids = array();
		foreach ( $wp_query->posts as $row_post ) {
			$row_id = is_object( $row_post ) ? (int) $row_post->ID : (int) $row_post;
			if ( $row_id <= 0 ) {
				continue;
			}
			$lid = (string) get_post_meta( $row_id, '_lupofy_link_id', true );
			if ( '' !== $lid ) {
				$link_ids[] = $lid;
			}
		}

		if ( empty( $link_ids ) ) {
			return;
		}

		$stats_res = $this->api->get_stats_with_meta( $link_ids, 'all' );
		if ( ! is_wp_error( $stats_res ) ) {
			$this->column_stats            = isset( $stats_res['stats'] ) && is_array( $stats_res['stats'] ) ? $stats_res['stats'] : array();
			$this->column_stats_fetched_at = isset( $stats_res['fetched_at'] ) ? absint( $stats_res['fetched_at'] ) : time();
		}
	}

	/**
	 * Render a compact "Refresh clicks" button above Posts/Pages tables so users can bypass the 15-min cache.
	 *
	 * @param string $which Tablenav location ('top' or 'bottom').
	 * @return void
	 */
	public function render_column_refresh_button( $which ) {
		if ( 'top' !== $which || ! $this->auth->is_connected() || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$settings = lupofy_get_settings();
		if ( empty( $settings['show_clicks_column'] ) ) {
			return;
		}

		$screen     = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );
		if ( ! $screen || empty( $screen->post_type ) || ! in_array( $screen->post_type, $post_types, true ) ) {
			return;
		}

		$refresh_url = wp_nonce_url(
			add_query_arg( 'lupofy_refresh_clicks', '1' ),
			'lupofy_refresh_clicks_action'
		);

		printf(
			'<div class="alignleft actions"><a href="%1$s" class="button" title="%2$s">%3$s</a></div>',
			esc_url( $refresh_url ),
			esc_attr__( 'Fetch the latest Lupofy click counts now (clears 15-minute cache)', 'lupofy' ),
			esc_html__( 'Refresh Lupofy clicks', 'lupofy' )
		);
	}

	/**
	 * Handle clicking "Refresh Lupofy clicks" on Posts/Pages list tables.
	 *
	 * @return void
	 */
	public function handle_refresh_column_stats() {
		if ( ! isset( $_GET['lupofy_refresh_clicks'] ) || ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		check_admin_referer( 'lupofy_refresh_clicks_action' );

		$this->api->clear_stats_caches();

		wp_safe_redirect( remove_query_arg( array( 'lupofy_refresh_clicks', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Format a human-friendly "Updated X min ago" freshness string from a Unix timestamp.
	 *
	 * @param int $timestamp Unix timestamp when stats were cached.
	 * @return string
	 */
	private function format_updated_ago( $timestamp ) {
		$timestamp = absint( $timestamp );
		if ( $timestamp <= 0 ) {
			return __( 'Updated just now', 'lupofy' );
		}

		$diff_minutes = (int) floor( max( 0, time() - $timestamp ) / MINUTE_IN_SECONDS );
		if ( $diff_minutes < 1 ) {
			return __( 'Updated just now', 'lupofy' );
		}

		return sprintf(
			/* translators: %d: number of minutes since click stats were fetched */
			_n( 'Updated %d min ago', 'Updated %d mins ago', $diff_minutes, 'lupofy' ),
			$diff_minutes
		);
	}

	/**
	 * Register the "Lupofy: top links this week" Dashboard widget.
	 *
	 * @return void
	 */
	public function register_dashboard_widget() {
		$settings = lupofy_get_settings();
		if ( empty( $settings['show_dashboard_widget'] ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		// No widget until the site is connected, so the Dashboard never shows a connect prompt.
		if ( ! $this->auth->is_connected() ) {
			return;
		}

		wp_add_dashboard_widget(
			'lupofy_top_links_widget',
			__( 'Lupofy: top links this week', 'lupofy' ),
			array( $this, 'render_dashboard_widget' )
		);
	}

	/**
	 * Render the "Lupofy: top links this week" Dashboard widget.
	 *
	 * @return void
	 */
	public function render_dashboard_widget() {
		if ( ! $this->auth->is_connected() ) {
			?>
			<div class="lupofy-widget-empty">
				<p class="lupofy-mb-12">
					<?php esc_html_e( 'Connect your Lupofy account to see your top-performing short links each week.', 'lupofy' ); ?>
				</p>
				<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=lupofy' ) ); ?>" class="lupofy-btn lupofy-btn--primary lupofy-btn--sm">
						<?php esc_html_e( 'Connect to Lupofy', 'lupofy' ); ?>
					</a>
				<?php endif; ?>
			</div>
			<?php
			return;
		}

		$settings   = lupofy_get_settings();
		$post_types = is_array( $settings['post_types'] ) && ! empty( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );

		$query = new \WP_Query(
			array(
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'posts_per_page'         => 100,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded to 100 latest posts with a Lupofy link ID; results cached 15 minutes via stats transient.
				'meta_key'               => '_lupofy_link_id',
				'orderby'                => 'date',
				'order'                  => 'DESC',
			)
		);

		$post_ids = is_array( $query->posts ) ? $query->posts : array();
		if ( empty( $post_ids ) ) {
			?>
			<div class="lupofy-widget-empty">
				<p class="lupofy-m-0">
					<?php esc_html_e( 'No Lupofy short links yet. Publish a post to automatically create your first branded link.', 'lupofy' ); ?>
				</p>
			</div>
			<div class="lupofy-widget-footer">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=lupofy' ) ); ?>"><?php esc_html_e( 'Settings', 'lupofy' ); ?></a>
				<a href="<?php echo esc_url( lupofy_get_app_base_url() . '/dashboard/links' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View all in Lupofy', 'lupofy' ); ?> &nearr;</a>
			</div>
			<?php
			return;
		}

		$link_map = array();
		foreach ( $post_ids as $pid ) {
			$lid = (string) get_post_meta( (int) $pid, '_lupofy_link_id', true );
			$url = (string) get_post_meta( (int) $pid, '_lupofy_short_url', true );
			if ( '' !== $lid && '' !== $url ) {
				$link_map[ $lid ] = array(
					'post_id'   => (int) $pid,
					'short_url' => $url,
				);
			}
		}

		$stats = ! empty( $link_map ) ? $this->api->get_stats( array_keys( $link_map ), '7d' ) : array();
		if ( is_wp_error( $stats ) ) {
			?>
			<div class="lupofy-widget-empty">
				<p class="lupofy-m-0"><?php echo esc_html( $stats->get_error_message() ); ?></p>
			</div>
			<div class="lupofy-widget-footer">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=lupofy' ) ); ?>"><?php esc_html_e( 'Settings', 'lupofy' ); ?></a>
				<a href="<?php echo esc_url( lupofy_get_app_base_url() . '/dashboard/links' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View all in Lupofy', 'lupofy' ); ?> &nearr;</a>
			</div>
			<?php
			return;
		}

		$rows     = array();
		$total_7d = 0;
		foreach ( $link_map as $lid => $info ) {
			$clicks_7d = isset( $stats[ $lid ]['clicks_period'] ) ? (int) $stats[ $lid ]['clicks_period'] : 0;
			$total_7d += $clicks_7d;
			$rows[]    = array(
				'post_id'   => $info['post_id'],
				'short_url' => $info['short_url'],
				'clicks_7d' => $clicks_7d,
			);
		}

		usort(
			$rows,
			function ( $a, $b ) {
				return $b['clicks_7d'] <=> $a['clicks_7d'];
			}
		);

		$top_five = array_slice( $rows, 0, 5 );
		?>
		<div class="lupofy-widget-summary">
			<span class="lupofy-widget-summary__label"><?php esc_html_e( 'Total clicks this week', 'lupofy' ); ?></span>
			<span class="lupofy-widget-summary__value"><?php echo esc_html( number_format_i18n( $total_7d ) ); ?></span>
		</div>

		<ul class="lupofy-widget-list">
			<?php foreach ( $top_five as $item ) : ?>
				<?php
				$title       = get_the_title( $item['post_id'] );
				$edit_link   = get_edit_post_link( $item['post_id'] );
				$display_url = preg_replace( '#^https?://#', '', $item['short_url'] );
				?>
				<li class="lupofy-widget-item">
					<div class="lupofy-widget-item__info">
						<a class="lupofy-widget-item__title" href="<?php echo esc_url( $edit_link ? $edit_link : get_permalink( $item['post_id'] ) ); ?>">
							<?php echo esc_html( '' !== $title ? $title : __( '(no title)', 'lupofy' ) ); ?>
						</a>
						<span class="lupofy-widget-item__url"><?php echo esc_html( (string) $display_url ); ?></span>
					</div>
					<span class="lupofy-widget-item__clicks">
						<?php echo esc_html( number_format_i18n( $item['clicks_7d'] ) ); ?>
					</span>
				</li>
			<?php endforeach; ?>
		</ul>

		<div class="lupofy-widget-footer">
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=lupofy' ) ); ?>"><?php esc_html_e( 'Settings', 'lupofy' ); ?></a>
			<a href="<?php echo esc_url( lupofy_get_app_base_url() . '/dashboard/links' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View all in Lupofy', 'lupofy' ); ?> &nearr;</a>
		</div>
		<?php
	}
}
