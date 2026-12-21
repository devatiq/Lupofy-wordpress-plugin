<?php
/**
 * Uninstall handler for Lupofy.
 *
 * Revokes the OAuth token, deletes plugin options and lupofy_ transients,
 * and optionally removes _lupofy_* post meta if the user opted in.
 *
 * @package Lupofy
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Revoke tokens and delete Lupofy data for the current site.
 *
 * @return void
 */
function lupofy_uninstall_site() {
	$lupofy_auth     = get_option( 'lupofy_auth', array() );
	$lupofy_settings = get_option( 'lupofy_settings', array() );

	// Revoke tokens on Lupofy before deleting local credentials.
	if ( is_array( $lupofy_auth ) && ( ! empty( $lupofy_auth['access_token'] ) || ! empty( $lupofy_auth['refresh_token'] ) ) ) {
		$lupofy_api_base = defined( 'LUPOFY_API_BASE_URL' ) ? untrailingslashit( LUPOFY_API_BASE_URL ) : 'https://lupofy.com/api/v1';
		$lupofy_version  = defined( 'LUPOFY_VERSION' ) ? LUPOFY_VERSION : '1.0.0';
		$lupofy_headers  = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
			'User-Agent'   => 'Lupofy-WordPress/' . $lupofy_version . '; ' . home_url(),
		);

		if ( ! empty( $lupofy_auth['access_token'] ) ) {
			$lupofy_headers['Authorization'] = 'Bearer ' . (string) $lupofy_auth['access_token'];
		}

		$lupofy_body = array(
			'client_id' => 'lupofy-wp',
		);
		if ( ! empty( $lupofy_auth['refresh_token'] ) ) {
			$lupofy_body['refresh_token'] = (string) $lupofy_auth['refresh_token'];
		}

		wp_remote_post(
			$lupofy_api_base . '/oauth/revoke',
			array(
				'timeout'  => 5,
				'blocking' => false,
				'headers'  => $lupofy_headers,
				'body'    => wp_json_encode( $lupofy_body ),
			)
		);
	}

	wp_clear_scheduled_hook( 'lupofy_create_post_link' );
	wp_clear_scheduled_hook( 'lupofy_update_post_destination' );
	wp_clear_scheduled_hook( 'lupofy_fetch_post_qr' );

	delete_option( 'lupofy_auth' );
	delete_option( 'lupofy_settings' );
	delete_option( 'lupofy_connection_expired' );

	delete_transient( 'lupofy_me' );
	delete_transient( 'lupofy_domains' );
	delete_transient( 'lupofy_usage' );

	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of dynamic plugin transients during uninstall.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_lupofy_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_lupofy_' ) . '%'
		)
	);

	if ( is_multisite() ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of site transients during uninstall.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s OR meta_key LIKE %s",
				$wpdb->esc_like( '_site_transient_lupofy_' ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_lupofy_' ) . '%'
			)
		);
	}

	// Stored QR images are a cache and can be fetched again, so always remove them.
	delete_post_meta_by_key( '_lupofy_qr_image' );

	if ( is_array( $lupofy_settings ) && ! empty( $lupofy_settings['delete_data_on_uninstall'] ) ) {
		$lupofy_meta_keys = array(
			'_lupofy_link_id',
			'_lupofy_short_url',
			'_lupofy_created_at',
			'_lupofy_alias',
			'_lupofy_domain',
			'_lupofy_dashboard_url',
			'_lupofy_custom_alias',
			'_lupofy_error',
			'_lupofy_last_permalink',
		);

		foreach ( $lupofy_meta_keys as $lupofy_meta_key ) {
			delete_post_meta_by_key( $lupofy_meta_key );
		}
	}
}

if ( is_multisite() ) {
	$lupofy_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $lupofy_site_ids as $lupofy_site_id ) {
		switch_to_blog( (int) $lupofy_site_id );
		lupofy_uninstall_site();
		restore_current_blog();
	}
} else {
	lupofy_uninstall_site();
}
