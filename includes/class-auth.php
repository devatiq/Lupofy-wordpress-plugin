<?php
/**
 * Authentication and OAuth 2.0 PKCE token management for Lupofy.
 *
 * @package Lupofy
 */

namespace Lupofy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles connecting, token storage, refresh rotation, and disconnecting.
 */
class Auth {

	/**
	 * OAuth client identifier.
	 *
	 * @var string
	 */
	const CLIENT_ID = 'lupofy-wp';

	/**
	 * Option key for OAuth tokens (autoload off).
	 *
	 * @var string
	 */
	const AUTH_OPTION = 'lupofy_auth';

	/**
	 * Option key tracking whether the connection expired (401).
	 *
	 * @var string
	 */
	const EXPIRED_OPTION = 'lupofy_connection_expired';

	/**
	 * Seconds before access token expiry to trigger proactive refresh.
	 *
	 * @var int
	 */
	const REFRESH_BUFFER_SECONDS = 300;

	/**
	 * API client reference.
	 *
	 * @var API|null
	 */
	private $api = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'admin_post_lupofy_connect', array( $this, 'handle_connect_redirect' ) );
		add_action( 'admin_post_lupofy_disconnect', array( $this, 'handle_disconnect' ) );
		add_action( 'admin_init', array( $this, 'handle_oauth_callback' ) );
		add_action( 'admin_init', array( $this, 'handle_dismiss_expired_notice' ) );
		add_action( 'admin_notices', array( $this, 'render_expired_notice' ) );
	}

	/**
	 * Inject the API client instance.
	 *
	 * @param API $api API client.
	 * @return void
	 */
	public function set_api( API $api ) {
		$this->api = $api;
	}

	/**
	 * Check whether the site currently has stored Lupofy credentials.
	 *
	 * @return bool
	 */
	public function is_connected() {
		$auth = $this->get_auth_data();
		return ! empty( $auth['access_token'] ) && ! empty( $auth['refresh_token'] );
	}

	/**
	 * Retrieve stored auth data from option (never cached in transients).
	 *
	 * @return array<string, mixed>
	 */
	public function get_auth_data() {
		$data = get_option( self::AUTH_OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Persist OAuth tokens in lupofy_auth with autoload disabled.
	 *
	 * @param array<string, mixed> $token_response Token payload from Lupofy API.
	 * @return bool
	 */
	public function save_tokens( array $token_response ) {
		if ( empty( $token_response['access_token'] ) ) {
			return false;
		}

		$existing   = $this->get_auth_data();
		$expires_in = isset( $token_response['expires_in'] ) ? absint( $token_response['expires_in'] ) : 3600;
		if ( $expires_in < 60 ) {
			$expires_in = 3600;
		}

		$refresh_token = '';
		if ( ! empty( $token_response['refresh_token'] ) ) {
			$refresh_token = sanitize_text_field( (string) $token_response['refresh_token'] );
		} elseif ( ! empty( $existing['refresh_token'] ) ) {
			$refresh_token = (string) $existing['refresh_token'];
		}

		$data = array(
			'access_token'  => sanitize_text_field( (string) $token_response['access_token'] ),
			'refresh_token' => $refresh_token,
			'expires_at'    => time() + $expires_in,
			'connected_at'  => ! empty( $existing['connected_at'] ) ? absint( $existing['connected_at'] ) : time(),
		);

		if ( false === get_option( self::AUTH_OPTION, false ) ) {
			$saved = add_option( self::AUTH_OPTION, $data, '', false );
		} else {
			$saved = update_option( self::AUTH_OPTION, $data, false );
		}

		delete_option( self::EXPIRED_OPTION );

		return (bool) $saved;
	}

	/**
	 * Delete stored tokens and clear all cached account transients.
	 *
	 * @return void
	 */
	public function clear_tokens() {
		delete_option( self::AUTH_OPTION );
		$this->clear_account_caches();
	}

	/**
	 * Clear cached account, domain, and usage transients.
	 *
	 * @return void
	 */
	public function clear_account_caches() {
		delete_transient( 'lupofy_me' );
		delete_transient( 'lupofy_domains' );
		delete_transient( 'lupofy_usage' );
	}

	/**
	 * Get a valid access token, refreshing proactively before expiry.
	 *
	 * @param bool $force_refresh Whether to force a token refresh.
	 * @return string|\WP_Error
	 */
	public function get_access_token( $force_refresh = false ) {
		$auth = $this->get_auth_data();

		if ( empty( $auth['access_token'] ) ) {
			return new \WP_Error(
				'unauthorized',
				__( 'Not connected to Lupofy.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		$expires_at    = isset( $auth['expires_at'] ) ? absint( $auth['expires_at'] ) : 0;
		$needs_refresh = $force_refresh || ( $expires_at > 0 && time() >= ( $expires_at - self::REFRESH_BUFFER_SECONDS ) );

		if ( $needs_refresh ) {
			$refreshed = $this->refresh_tokens();
			if ( is_wp_error( $refreshed ) ) {
				return $refreshed;
			}
			$auth = $this->get_auth_data();
		}

		if ( empty( $auth['access_token'] ) ) {
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		return (string) $auth['access_token'];
	}

	/**
	 * Refresh the access and refresh token pair using grant_type=refresh_token.
	 *
	 * @return true|\WP_Error
	 */
	public function refresh_tokens() {
		$auth = $this->get_auth_data();
		if ( empty( $auth['refresh_token'] ) || null === $this->api ) {
			$this->handle_unauthorized();
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		$result = $this->api->refresh_token( (string) $auth['refresh_token'] );

		if ( is_wp_error( $result ) ) {
			$error_data = $result->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;

			if ( 401 === $status || 400 === $status ) {
				$this->handle_unauthorized();
			}

			return $result;
		}

		if ( empty( $result['access_token'] ) ) {
			$this->handle_unauthorized();
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		$this->save_tokens( $result );

		return true;
	}

	/**
	 * Handle a 401 unauthorized state: clear tokens and flag reconnect notice.
	 *
	 * @return void
	 */
	public function handle_unauthorized() {
		$was_connected = $this->is_connected();
		$this->clear_tokens();

		if ( $was_connected ) {
			update_option( self::EXPIRED_OPTION, 1, false );
		}
	}

	/**
	 * Build the admin-post URL that initiates the OAuth connect flow.
	 *
	 * @return string
	 */
	public function get_connect_action_url() {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=lupofy_connect' ),
			'lupofy_connect_action'
		);
	}

	/**
	 * Build the admin-post URL that disconnects the site from Lupofy.
	 *
	 * @return string
	 */
	public function get_disconnect_action_url() {
		return wp_nonce_url(
			admin_url( 'admin-post.php?action=lupofy_disconnect' ),
			'lupofy_disconnect_action'
		);
	}

	/**
	 * Return the OAuth redirect URI on the Lupofy settings page.
	 *
	 * @return string
	 */
	public function get_redirect_uri() {
		return admin_url( 'admin.php?page=lupofy' );
	}

	/**
	 * Start OAuth 2.0 + PKCE authorization flow and redirect to Lupofy.
	 *
	 * @return void
	 */
	public function handle_connect_redirect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to connect Lupofy.', 'lupofy' ) );
		}

		check_admin_referer( 'lupofy_connect_action' );

		$state          = $this->generate_random_token( 24 );
		$code_verifier  = $this->base64url_encode( $this->generate_random_bytes( 48 ) );
		$code_challenge = $this->base64url_encode( hash( 'sha256', $code_verifier, true ) );
		$redirect_uri   = $this->get_redirect_uri();

		$transient_key = $this->get_pkce_transient_key();
		set_transient(
			$transient_key,
			array(
				'state'         => $state,
				'code_verifier' => $code_verifier,
				'redirect_uri'  => $redirect_uri,
			),
			10 * MINUTE_IN_SECONDS
		);

		$connect_url = add_query_arg(
			array(
				'client_id'             => self::CLIENT_ID,
				'redirect_uri'          => $redirect_uri,
				'state'                 => $state,
				'code_challenge'        => $code_challenge,
				'code_challenge_method' => 'S256',
				'site_url'              => home_url(),
				'site_name'             => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			),
			lupofy_get_app_base_url() . '/connect/wordpress'
		);

		$app_host = wp_parse_url( lupofy_get_app_base_url(), PHP_URL_HOST );
		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) use ( $app_host ) {
				if ( is_string( $app_host ) && '' !== $app_host ) {
					$hosts[] = $app_host;
				}
				return $hosts;
			}
		);

		wp_safe_redirect( $connect_url );
		exit;
	}

	/**
	 * Handle the OAuth callback returning to wp-admin/admin.php?page=lupofy.
	 *
	 * @return void
	 */
	public function handle_oauth_callback() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback uses cryptographically verified PKCE state parameter.
		if ( ! isset( $_GET['page'] ) || 'lupofy' !== sanitize_key( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth callback verified via state parameter below.
		$has_code = isset( $_GET['code'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth error return handled safely.
		$has_error = isset( $_GET['error'] );

		if ( ! $has_code && ! $has_error ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$transient_key = $this->get_pkce_transient_key();
		$stored        = get_transient( $transient_key );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified against server-side PKCE state transient.
		$state       = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$state_valid = is_array( $stored ) && ! empty( $stored['state'] ) && '' !== $state && hash_equals( (string) $stored['state'], $state );

		// Ignore callbacks that do not belong to a connect flow this user started,
		// so a crafted link cannot show a message or cancel a pending connection.
		if ( ! is_array( $stored ) || ( $has_error && ! $state_valid ) ) {
			return;
		}

		if ( $state_valid ) {
			delete_transient( $transient_key );
		}

		if ( $has_error ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth error return verified via state above.
			$error_desc = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : __( 'Connection was canceled or denied.', 'lupofy' );
			set_transient(
				'lupofy_admin_flash_' . get_current_user_id(),
				array(
					'type'    => 'error',
					'message' => $error_desc,
				),
				2 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( $this->get_redirect_uri() );
			exit;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified against server-side PKCE state transient.
		$code = sanitize_text_field( wp_unslash( $_GET['code'] ) );

		if ( ! $state_valid || empty( $stored['code_verifier'] ) ) {
			set_transient(
				'lupofy_admin_flash_' . get_current_user_id(),
				array(
					'type'    => 'error',
					'message' => __( 'Connection verification failed or expired. Please click Connect to Lupofy to try again.', 'lupofy' ),
				),
				2 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( $this->get_redirect_uri() );
			exit;
		}

		if ( null === $this->api ) {
			return;
		}

		$redirect_uri = ! empty( $stored['redirect_uri'] ) ? (string) $stored['redirect_uri'] : $this->get_redirect_uri();
		$tokens       = $this->api->exchange_code( $code, (string) $stored['code_verifier'], $redirect_uri );

		if ( is_wp_error( $tokens ) ) {
			set_transient(
				'lupofy_admin_flash_' . get_current_user_id(),
				array(
					'type'    => 'error',
					'message' => $tokens->get_error_message(),
				),
				2 * MINUTE_IN_SECONDS
			);
			wp_safe_redirect( $this->get_redirect_uri() );
			exit;
		}

		$this->save_tokens( $tokens );
		$this->clear_account_caches();

		// Prime account details immediately after connecting.
		$this->api->get_me( true );

		set_transient(
			'lupofy_admin_flash_' . get_current_user_id(),
			array(
				'type'    => 'success',
				'message' => __( 'Your WordPress site is now connected to Lupofy!', 'lupofy' ),
			),
			2 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( $this->get_redirect_uri() );
		exit;
	}

	/**
	 * Handle Disconnect request: revoke token on Lupofy and clear local credentials.
	 *
	 * @return void
	 */
	public function handle_disconnect() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to disconnect Lupofy.', 'lupofy' ) );
		}

		check_admin_referer( 'lupofy_disconnect_action' );

		$auth = $this->get_auth_data();
		if ( null !== $this->api && ( ! empty( $auth['access_token'] ) || ! empty( $auth['refresh_token'] ) ) ) {
			$this->api->revoke_token(
				isset( $auth['access_token'] ) ? (string) $auth['access_token'] : '',
				isset( $auth['refresh_token'] ) ? (string) $auth['refresh_token'] : ''
			);
		}

		$this->clear_tokens();
		delete_option( self::EXPIRED_OPTION );

		set_transient(
			'lupofy_admin_flash_' . get_current_user_id(),
			array(
				'type'    => 'success',
				'message' => __( 'Disconnected from Lupofy. Your existing short links will continue working on Lupofy.', 'lupofy' ),
			),
			2 * MINUTE_IN_SECONDS
		);

		wp_safe_redirect( $this->get_redirect_uri() );
		exit;
	}

	/**
	 * Handle dismissing the expired connection notice.
	 *
	 * @return void
	 */
	public function handle_dismiss_expired_notice() {
		if ( ! isset( $_GET['lupofy_dismiss_expired'] ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( 'lupofy_dismiss_expired' );
		delete_option( self::EXPIRED_OPTION );

		wp_safe_redirect( remove_query_arg( array( 'lupofy_dismiss_expired', '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Show one admin notice when the Lupofy connection has expired (401).
	 *
	 * @return void
	 */
	public function render_expired_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! get_option( self::EXPIRED_OPTION ) ) {
			return;
		}

		// Show the notice only where it is relevant: Dashboard, Plugins, and the Lupofy screen.
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins', 'toplevel_page_lupofy' ), true ) ) {
			return;
		}

		$reconnect_url = admin_url( 'admin.php?page=lupofy' );
		$dismiss_url   = wp_nonce_url( add_query_arg( 'lupofy_dismiss_expired', '1' ), 'lupofy_dismiss_expired' );

		printf(
			'<div class="notice notice-warning lupofy-expired-notice"><p><strong>%1$s</strong> %2$s <a href="%3$s" class="button button-primary button-small lupofy-notice-reconnect">%4$s</a> <a href="%5$s" class="lupofy-notice-dismiss">%6$s</a></p></div>',
			esc_html__( 'Lupofy:', 'lupofy' ),
			esc_html__( 'Your Lupofy connection expired.', 'lupofy' ),
			esc_url( $reconnect_url ),
			esc_html__( 'Reconnect', 'lupofy' ),
			esc_url( $dismiss_url ),
			esc_html__( 'Dismiss', 'lupofy' )
		);
	}

	/**
	 * Get the per-user transient key for PKCE state storage.
	 *
	 * @return string
	 */
	private function get_pkce_transient_key() {
		return 'lupofy_oauth_pkce_' . get_current_user_id();
	}

	/**
	 * Generate cryptographically secure random bytes.
	 *
	 * @param int $length Byte count.
	 * @return string
	 */
	private function generate_random_bytes( $length ) {
		try {
			return random_bytes( $length );
		} catch ( \Exception $e ) {
			return wp_generate_password( $length, true, true );
		}
	}

	/**
	 * Generate a hex random token.
	 *
	 * @param int $bytes Number of random bytes.
	 * @return string
	 */
	private function generate_random_token( $bytes ) {
		return bin2hex( $this->generate_random_bytes( $bytes ) );
	}

	/**
	 * Encode binary data as RFC 7636 base64url.
	 *
	 * @param string $data Binary string.
	 * @return string
	 */
	private function base64url_encode( $data ) {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by RFC 7636 OAuth 2.0 PKCE.
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}
}
