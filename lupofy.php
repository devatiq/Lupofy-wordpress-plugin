<?php
/**
 * Plugin Name:       Lupofy: Branded Short Links and QR Codes
 * Plugin URI:        https://github.com/devatiq/Lupofy-wordpress-plugin
 * Description:       Create branded short links on your own domain for every post, track clicks in WordPress, and share with QR codes.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Nexiby LLC
 * Author URI:        https://nexiby.com/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lupofy
 * Domain Path:       /languages
 *
 * @package Lupofy
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LUPOFY_VERSION', '1.0.0' );
define( 'LUPOFY_PLUGIN_FILE', __FILE__ );
define( 'LUPOFY_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'LUPOFY_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'LUPOFY_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

if ( ! defined( 'LUPOFY_APP_BASE_URL' ) ) {
	define( 'LUPOFY_APP_BASE_URL', 'https://lupofy.com' );
}

if ( ! defined( 'LUPOFY_API_BASE_URL' ) ) {
	define( 'LUPOFY_API_BASE_URL', 'https://lupofy.com/api/v1' );
}

require_once LUPOFY_PLUGIN_DIR . 'includes/class-auth.php';
require_once LUPOFY_PLUGIN_DIR . 'includes/class-api.php';
require_once LUPOFY_PLUGIN_DIR . 'includes/class-settings.php';
require_once LUPOFY_PLUGIN_DIR . 'includes/class-publish.php';
require_once LUPOFY_PLUGIN_DIR . 'includes/class-admin-ui.php';
require_once LUPOFY_PLUGIN_DIR . 'includes/class-shortcode.php';

/**
 * Return the default plugin settings.
 *
 * @return array<string, mixed>
 */
function lupofy_get_default_settings() {
	return array(
		'domain_id'                  => '',
		'auto_create'                => true,
		'post_types'                 => array( 'post', 'page' ),
		'alias_style'                => 'post_slug',
		'update_on_permalink_change' => false,
		'show_clicks_column'         => true,
		'show_column_qr'             => true,
		'show_dashboard_widget'      => true,
		'share_buttons_enabled'      => false,
		'share_buttons_networks'     => array( 'x', 'facebook', 'linkedin', 'whatsapp', 'copy' ),
		'share_buttons_position'     => 'after_content',
		'delete_data_on_uninstall'   => false,
	);
}

/**
 * Retrieve merged plugin settings with defaults.
 *
 * @return array<string, mixed>
 */
function lupofy_get_settings() {
	$saved = get_option( 'lupofy_settings', array() );
	if ( ! is_array( $saved ) ) {
		$saved = array();
	}

	return wp_parse_args( $saved, lupofy_get_default_settings() );
}

/**
 * Return the Lupofy API base URL (filterable for staging environments).
 *
 * @return string
 */
function lupofy_get_api_base_url() {
	/**
	 * Filters the Lupofy API base URL.
	 *
	 * @param string $url Base API URL without trailing slash.
	 */
	return untrailingslashit( (string) apply_filters( 'lupofy_api_base_url', LUPOFY_API_BASE_URL ) );
}

/**
 * Return the Lupofy web app base URL (filterable for staging environments).
 *
 * @return string
 */
function lupofy_get_app_base_url() {
	/**
	 * Filters the Lupofy web app base URL.
	 *
	 * @param string $url Base app URL without trailing slash.
	 */
	return untrailingslashit( (string) apply_filters( 'lupofy_app_base_url', LUPOFY_APP_BASE_URL ) );
}

/**
 * Sanitize a custom short link alias.
 *
 * @param mixed $value Raw alias value.
 * @return string
 */
function lupofy_sanitize_alias( $value ) {
	$alias = sanitize_text_field( (string) $value );
	$alias = trim( $alias, "/ \t\n\r\0\x0B" );
	$alias = preg_replace( '/[^a-zA-Z0-9\-_]/', '', $alias );
	return is_string( $alias ) ? substr( $alias, 0, 128 ) : '';
}

/**
 * Register post meta keys for REST / Block Editor access.
 *
 * @return void
 */
function lupofy_register_post_meta() {
	$settings   = lupofy_get_settings();
	$post_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array( 'post', 'page' );

	foreach ( $post_types as $post_type ) {
		if ( ! post_type_exists( $post_type ) ) {
			continue;
		}

		register_post_meta(
			$post_type,
			'_lupofy_custom_alias',
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => true,
				'sanitize_callback' => 'lupofy_sanitize_alias',
				'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
			)
		);
	}
}

/**
 * Add quick Settings link on the Plugins screen.
 *
 * @param array<int, string> $links Existing plugin action links.
 * @return array<int, string>
 */
function lupofy_plugin_action_links( $links ) {
	$settings_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'admin.php?page=lupofy' ) ),
		esc_html__( 'Settings', 'lupofy' )
	);

	array_unshift( $links, $settings_link );
	return $links;
}

/**
 * Activation callback: initialize default settings.
 *
 * @return void
 */
function lupofy_activate() {
	if ( false === get_option( 'lupofy_settings', false ) ) {
		add_option( 'lupofy_settings', lupofy_get_default_settings(), '', 'yes' );
	}
}
register_activation_hook( __FILE__, 'lupofy_activate' );

/**
 * Deactivation callback: clear scheduled cron events.
 *
 * @return void
 */
function lupofy_deactivate() {
	wp_clear_scheduled_hook( 'lupofy_create_post_link' );
	wp_clear_scheduled_hook( 'lupofy_update_post_destination' );
	wp_clear_scheduled_hook( 'lupofy_fetch_post_qr' );
}
register_deactivation_hook( __FILE__, 'lupofy_deactivate' );

/**
 * Bootstrap Lupofy services and return the service container.
 *
 * @return array<string, object>
 */
function lupofy() {
	static $services = null;

	if ( null === $services ) {
		$auth = new \Lupofy\Auth();
		$api  = new \Lupofy\API( $auth );
		$auth->set_api( $api );

		$settings  = new \Lupofy\Settings( $auth, $api );
		$publish   = new \Lupofy\Publish( $auth, $api );
		$admin_ui  = new \Lupofy\Admin_UI( $auth, $api, $publish );
		$shortcode = new \Lupofy\Shortcode( $auth, $api );

		$services = array(
			'auth'      => $auth,
			'api'       => $api,
			'settings'  => $settings,
			'publish'   => $publish,
			'admin_ui'  => $admin_ui,
			'shortcode' => $shortcode,
		);

		add_action( 'init', 'lupofy_register_post_meta' );
		add_filter( 'plugin_action_links_' . LUPOFY_PLUGIN_BASENAME, 'lupofy_plugin_action_links' );
	}

	return $services;
}
add_action( 'plugins_loaded', 'lupofy' );
