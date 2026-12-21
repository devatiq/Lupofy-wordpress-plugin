<?php
/**
 * Auto-creation on publish, permalink sync, and lupofy/v1 REST endpoints.
 *
 * @package Lupofy
 */

namespace Lupofy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages link creation lifecycle, background WP-Cron jobs, and editor REST routes.
 */
class Publish {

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

		add_action( 'transition_post_status', array( $this, 'on_transition_post_status' ), 20, 3 );
		add_action( 'post_updated', array( $this, 'on_post_updated' ), 20, 3 );
		add_action( 'lupofy_create_post_link', array( $this, 'handle_scheduled_create' ), 10, 2 );
		add_action( 'lupofy_update_post_destination', array( $this, 'handle_scheduled_destination_update' ), 10, 3 );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Schedule background link creation when an included post first becomes published.
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Previous post status.
	 * @param \WP_Post $post       Post object.
	 * @return void
	 */
	public function on_transition_post_status( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'publish' === $old_status ) {
			return;
		}

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if ( wp_is_post_revision( $post->ID ) || wp_is_post_autosave( $post->ID ) ) {
			return;
		}

		if ( ! $this->auth->is_connected() ) {
			return;
		}

		$settings = lupofy_get_settings();
		if ( empty( $settings['auto_create'] ) ) {
			return;
		}

		$included_types = is_array( $settings['post_types'] ) ? $settings['post_types'] : array();
		if ( ! in_array( $post->post_type, $included_types, true ) ) {
			return;
		}

		if ( '' !== (string) get_post_meta( $post->ID, '_lupofy_link_id', true ) ) {
			return;
		}

		$args = array( (int) $post->ID, 0 );
		if ( ! wp_next_scheduled( 'lupofy_create_post_link', $args ) ) {
			wp_schedule_single_event( time(), 'lupofy_create_post_link', $args );
		}
	}

	/**
	 * Background cron handler: look up or create a short link for a published post.
	 *
	 * @param int $post_id     Post ID.
	 * @param int $retry_count Current retry attempt number.
	 * @return void
	 */
	public function handle_scheduled_create( $post_id, $retry_count = 0 ) {
		$post_id     = absint( $post_id );
		$retry_count = absint( $retry_count );
		$post        = get_post( $post_id );

		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return;
		}

		if ( ! $this->auth->is_connected() ) {
			return;
		}

		if ( '' !== (string) get_post_meta( $post_id, '_lupofy_link_id', true ) ) {
			return;
		}

		$custom_alias = (string) get_post_meta( $post_id, '_lupofy_custom_alias', true );
		$result       = $this->create_or_attach_link( $post, $custom_alias, true );

		if ( ! is_wp_error( $result ) ) {
			return;
		}

		$code       = $result->get_error_code();
		$error_data = $result->get_error_data();
		$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;

		// 429 rate_limited: wait for Retry-After, retry in background, no notice.
		if ( 'rate_limited' === $code || 429 === $status ) {
			if ( $retry_count < 3 ) {
				$retry_after = is_array( $error_data ) && ! empty( $error_data['retry_after'] ) ? absint( $error_data['retry_after'] ) : 60;
				$retry_after = max( 5, min( 600, $retry_after ) );
				wp_schedule_single_event( time() + $retry_after, 'lupofy_create_post_link', array( $post_id, $retry_count + 1 ) );
			}
			return;
		}

		// Save error meta so the editor box shows the API message + Upgrade/Reconnect action.
		$this->save_post_error( $post_id, $result );

		// Timeouts and 5xx: keep post as is, show error in editor box, retry once after 5 minutes.
		if ( ( 'server_error' === $code || $status >= 500 || 0 === $status ) && 0 === $retry_count ) {
			wp_schedule_single_event( time() + ( 5 * MINUTE_IN_SECONDS ), 'lupofy_create_post_link', array( $post_id, 1 ) );
		}
	}

	/**
	 * Detect permalink changes on published posts and schedule destination update if enabled.
	 *
	 * @param int      $post_id     Post ID.
	 * @param \WP_Post $post_after  Updated post object.
	 * @param \WP_Post $post_before Previous post object.
	 * @return void
	 */
	public function on_post_updated( $post_id, $post_after, $post_before ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		if ( 'publish' !== $post_after->post_status || 'publish' !== $post_before->post_status ) {
			return;
		}

		$settings = lupofy_get_settings();
		if ( empty( $settings['update_on_permalink_change'] ) ) {
			return;
		}

		if ( ! $this->auth->is_connected() ) {
			return;
		}

		$link_id = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		if ( '' === $link_id ) {
			return;
		}

		$new_permalink  = get_permalink( $post_id );
		$last_permalink = (string) get_post_meta( $post_id, '_lupofy_last_permalink', true );

		if ( ! is_string( $new_permalink ) || '' === $new_permalink ) {
			return;
		}

		if ( '' !== $last_permalink && $last_permalink === $new_permalink ) {
			return;
		}

		if ( '' === $last_permalink && $post_after->post_name === $post_before->post_name ) {
			return;
		}

		$args = array( (int) $post_id, $new_permalink, 0 );
		if ( ! wp_next_scheduled( 'lupofy_update_post_destination', $args ) ) {
			wp_schedule_single_event( time(), 'lupofy_update_post_destination', $args );
		}
	}

	/**
	 * Background cron handler: update destination URL on Lupofy via PATCH /links/{id}.
	 *
	 * @param int    $post_id       Post ID.
	 * @param string $new_permalink Updated post permalink.
	 * @param int    $retry_count   Current retry count.
	 * @return void
	 */
	public function handle_scheduled_destination_update( $post_id, $new_permalink, $retry_count = 0 ) {
		$post_id       = absint( $post_id );
		$new_permalink = esc_url_raw( (string) $new_permalink );
		$retry_count   = absint( $retry_count );

		if ( '' === $new_permalink || ! $this->auth->is_connected() ) {
			return;
		}

		$link_id = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		if ( '' === $link_id ) {
			return;
		}

		$result = $this->api->update_link(
			$link_id,
			array(
				'url' => $new_permalink,
			)
		);

		if ( is_wp_error( $result ) ) {
			$code       = $result->get_error_code();
			$error_data = $result->get_error_data();
			$status     = is_array( $error_data ) && isset( $error_data['status'] ) ? (int) $error_data['status'] : 0;

			if ( ( 'rate_limited' === $code || 429 === $status ) && $retry_count < 3 ) {
				$retry_after = is_array( $error_data ) && ! empty( $error_data['retry_after'] ) ? absint( $error_data['retry_after'] ) : 60;
				$retry_after = max( 5, min( 600, $retry_after ) );
				wp_schedule_single_event( time() + $retry_after, 'lupofy_update_post_destination', array( $post_id, $new_permalink, $retry_count + 1 ) );
				return;
			}

			$this->save_post_error( $post_id, $result );
			return;
		}

		update_post_meta( $post_id, '_lupofy_last_permalink', $new_permalink );
		delete_post_meta( $post_id, '_lupofy_error' );
	}

	/**
	 * Compute the suggested alias for a post based on alias_style and active domain rules.
	 *
	 * Custom domains keep short slugs unchanged; Lupofy redirect domains (e.g. luf.to)
	 * lengthen slugs below the domain's minimum alias length using the short site name.
	 *
	 * @param \WP_Post $post Post object.
	 * @return string Suggested alias (empty string when Lupofy should generate one).
	 */
	public function get_suggested_alias( \WP_Post $post ) {
		$custom_alias = lupofy_sanitize_alias( (string) get_post_meta( $post->ID, '_lupofy_custom_alias', true ) );
		if ( '' !== $custom_alias ) {
			return $custom_alias;
		}

		$settings = lupofy_get_settings();
		if ( 'post_slug' !== $settings['alias_style'] ) {
			return '';
		}

		$slug = lupofy_sanitize_alias( ! empty( $post->post_name ) ? (string) $post->post_name : sanitize_title( (string) $post->post_title ) );
		if ( '' === $slug ) {
			return '';
		}

		$domain_info = $this->api->get_active_domain_info();
		$min_length  = isset( $domain_info['min_alias_length'] ) ? absint( $domain_info['min_alias_length'] ) : 0;

		if ( empty( $domain_info['is_custom'] ) && $min_length > 0 && strlen( $slug ) < $min_length ) {
			return $this->lengthen_short_alias( $slug, $min_length );
		}

		return $slug;
	}

	/**
	 * Lengthen a short slug by appending a short, slugified site name (e.g. "blog-yoursite").
	 *
	 * @param string $slug       Original short slug.
	 * @param int    $min_length Minimum required alias length.
	 * @return string Lengthened alias within max alias length, or empty string if still too short.
	 */
	public function lengthen_short_alias( $slug, $min_length = 0 ) {
		$slug      = lupofy_sanitize_alias( $slug );
		$site_slug = $this->get_short_site_slug();

		if ( '' === $slug || '' === $site_slug ) {
			return '';
		}

		$max_len  = 64;
		$combined = $slug . '-' . $site_slug;

		if ( strlen( $combined ) > $max_len ) {
			$allowed_site = max( 1, $max_len - strlen( $slug ) - 1 );
			$combined     = rtrim( $slug . '-' . substr( $site_slug, 0, $allowed_site ), '-' );
		}

		if ( $min_length > 0 && strlen( $combined ) < $min_length ) {
			return '';
		}

		return $combined;
	}

	/**
	 * Derive a short, slugified site identifier from the site title or home URL domain.
	 *
	 * @return string
	 */
	private function get_short_site_slug() {
		$title_raw  = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$title_slug = lupofy_sanitize_alias( sanitize_title( $title_raw ) );
		$title_slug = trim( $title_slug, '-_' );

		if ( '' !== $title_slug && strlen( $title_slug ) <= 20 ) {
			return strtolower( $title_slug );
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = strtolower( trim( $host ) );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		$parts     = explode( '.', $host );
		$host_slug = lupofy_sanitize_alias( sanitize_title( (string) $parts[0] ) );
		$host_slug = trim( $host_slug, '-_' );

		if ( '' !== $host_slug ) {
			return strtolower( substr( $host_slug, 0, 20 ) );
		}

		if ( '' !== $title_slug ) {
			return strtolower( rtrim( substr( $title_slug, 0, 20 ), '-_' ) );
		}

		return 'site';
	}

	/**
	 * Determine whether a WP_Error represents an alias validation/availability error by API error code.
	 *
	 * @param \WP_Error $error API error.
	 * @return bool
	 */
	private function is_alias_error( \WP_Error $error ) {
		$code        = $error->get_error_code();
		$alias_codes = array( 'alias_too_short', 'alias_reserved', 'alias_taken', 'invalid_alias' );
		if ( in_array( $code, $alias_codes, true ) ) {
			return true;
		}

		$data          = $error->get_error_data();
		$status        = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
		$explicit_code = is_array( $data ) && ! empty( $data['explicit_code'] );

		if ( $explicit_code ) {
			return false;
		}

		// Fall back to HTTP status when the API omitted a machine-readable code.
		return in_array( $status, array( 400, 409, 422 ), true );
	}

	/**
	 * Look up an existing link for a post or create a new one, saving post meta.
	 *
	 * Alias order on Lupofy redirect domains (e.g. luf.to):
	 *   post slug -> slug-sitename (if below min length) -> Lupofy-generated alias.
	 * Alias order on custom domains:
	 *   post slug -> Lupofy-generated alias (only if taken/reserved/invalid).
	 *
	 * @param \WP_Post $post                   Post object.
	 * @param string   $explicit_alias         Optional user-supplied alias.
	 * @param bool     $fallback_on_alias_used Whether to automatically lengthen / fall back to a generated alias on alias errors.
	 * @return array<string, mixed>|\WP_Error Saved link data or error.
	 */
	public function create_or_attach_link( \WP_Post $post, $explicit_alias = '', $fallback_on_alias_used = false ) {
		$permalink = get_permalink( $post->ID );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return new \WP_Error(
				'invalid_url',
				__( 'Could not determine a valid URL for this post.', 'lupofy' ),
				array( 'status' => 400 )
			);
		}

		// Step 1: Lookup existing link for this permalink to avoid duplicates.
		$existing = $this->api->lookup_link( $permalink );
		if ( is_wp_error( $existing ) ) {
			// If auth expired or rate limited, abort immediately; otherwise continue cautiously only on non-fatal lookup miss.
			$lookup_code = $existing->get_error_code();
			if ( in_array( $lookup_code, array( 'unauthorized', 'rate_limited', 'server_error' ), true ) ) {
				return $existing;
			}
		} elseif ( is_array( $existing ) && ! empty( $existing['id'] ) && ! empty( $existing['short_url'] ) ) {
			return $this->save_link_meta( $post->ID, $existing, $permalink );
		}

		// Step 2: Build create payload.
		$settings    = lupofy_get_settings();
		$domain_info = $this->api->get_active_domain_info();
		$payload     = array(
			'url'        => $permalink,
			'title'      => html_entity_decode( get_the_title( $post->ID ), ENT_QUOTES, 'UTF-8' ),
			'source'     => 'wordpress',
			'source_ref' => array(
				'site_url' => home_url(),
				'post_id'  => (int) $post->ID,
			),
		);

		if ( ! empty( $settings['domain_id'] ) ) {
			$payload['domain_id'] = (string) $settings['domain_id'];
		}

		$alias              = lupofy_sanitize_alias( $explicit_alias );
		$already_lengthened = false;
		$min_alias_length   = isset( $domain_info['min_alias_length'] ) ? absint( $domain_info['min_alias_length'] ) : 0;

		if ( '' === $alias && 'post_slug' === $settings['alias_style'] && ! empty( $post->post_name ) ) {
			$raw_slug = lupofy_sanitize_alias( (string) $post->post_name );
			if ( empty( $domain_info['is_custom'] ) && $min_alias_length > 0 && strlen( $raw_slug ) < $min_alias_length ) {
				$alias              = $this->lengthen_short_alias( $raw_slug, $min_alias_length );
				$already_lengthened = true;
			} else {
				$alias = $raw_slug;
			}
		} elseif ( '' !== $alias && $fallback_on_alias_used && empty( $domain_info['is_custom'] ) && $min_alias_length > 0 && strlen( $alias ) < $min_alias_length ) {
			$alias              = $this->lengthen_short_alias( $alias, $min_alias_length );
			$already_lengthened = true;
		}

		if ( '' !== $alias ) {
			$payload['alias'] = $alias;
		}

		$created = $this->api->create_link( $payload );

		// Step 3: React to API error codes (alias_too_short, alias_reserved, alias_taken, invalid_alias)
		// without matching error message text or hard-coding length rules.
		if ( is_wp_error( $created ) && $fallback_on_alias_used && isset( $payload['alias'] ) ) {
			$err_code = $created->get_error_code();
			$err_data = $created->get_error_data();
			$err_min  = ( is_array( $err_data ) && ! empty( $err_data['min_length'] ) ) ? absint( $err_data['min_length'] ) : 0;

			// If API reports alias_too_short on a Lupofy redirect domain and we have not lengthened yet, try slug-sitename first.
			$is_too_short = ( 'alias_too_short' === $err_code );
			if ( ! $is_too_short && is_wp_error( $created ) ) {
				$err_status    = is_array( $err_data ) && isset( $err_data['status'] ) ? (int) $err_data['status'] : 0;
				$explicit_code = is_array( $err_data ) && ! empty( $err_data['explicit_code'] );
				$is_too_short  = ( ! $explicit_code && $err_min > 0 && in_array( $err_status, array( 400, 422 ), true ) );
			}

			if ( $is_too_short && ! $already_lengthened && empty( $domain_info['is_custom'] ) ) {
				$lengthened = $this->lengthen_short_alias( (string) $payload['alias'], $err_min );
				if ( '' !== $lengthened && $lengthened !== $payload['alias'] ) {
					$payload['alias'] = $lengthened;
					$created          = $this->api->create_link( $payload );
				}
			}

			// If still an alias error (taken, reserved, too short, invalid), retry once without an alias so Lupofy generates a working link.
			if ( is_wp_error( $created ) && $this->is_alias_error( $created ) ) {
				unset( $payload['alias'] );
				$created = $this->api->create_link( $payload );
			}
		}

		if ( is_wp_error( $created ) ) {
			return $created;
		}

		if ( empty( $created['id'] ) || empty( $created['short_url'] ) ) {
			return new \WP_Error(
				'server_error',
				__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
				array( 'status' => 502 )
			);
		}

		return $this->save_link_meta( $post->ID, $created, $permalink );
	}

	/**
	 * Persist Lupofy link metadata onto a WordPress post.
	 *
	 * @param int                  $post_id   Post ID.
	 * @param array<string, mixed> $link      API link response.
	 * @param string               $permalink Destination permalink.
	 * @return array<string, mixed> Normalized link data.
	 */
	public function save_link_meta( $post_id, array $link, $permalink = '' ) {
		$link_id       = sanitize_text_field( (string) $link['id'] );
		$short_url     = esc_url_raw( (string) $link['short_url'] );
		$created_at    = ! empty( $link['created_at'] ) ? sanitize_text_field( (string) $link['created_at'] ) : gmdate( 'c' );
		$alias         = ! empty( $link['alias'] ) ? sanitize_text_field( (string) $link['alias'] ) : '';
		$domain        = ! empty( $link['domain'] ) ? sanitize_text_field( (string) $link['domain'] ) : '';
		$dashboard_url = ! empty( $link['dashboard_url'] )
			? esc_url_raw( (string) $link['dashboard_url'] )
			: esc_url_raw( lupofy_get_app_base_url() . '/links/' . rawurlencode( $link_id ) );

		update_post_meta( $post_id, '_lupofy_link_id', $link_id );
		update_post_meta( $post_id, '_lupofy_short_url', $short_url );
		update_post_meta( $post_id, '_lupofy_created_at', $created_at );
		update_post_meta( $post_id, '_lupofy_alias', $alias );
		update_post_meta( $post_id, '_lupofy_domain', $domain );
		update_post_meta( $post_id, '_lupofy_dashboard_url', $dashboard_url );

		if ( '' !== $permalink ) {
			update_post_meta( $post_id, '_lupofy_last_permalink', esc_url_raw( $permalink ) );
		}

		delete_post_meta( $post_id, '_lupofy_error' );
		delete_post_meta( $post_id, '_lupofy_custom_alias' );
		delete_post_meta( $post_id, Shortcode::QR_META_KEY );

		return array(
			'id'            => $link_id,
			'short_url'     => $short_url,
			'alias'         => $alias,
			'domain'        => $domain,
			'dashboard_url' => $dashboard_url,
			'created_at'    => $created_at,
		);
	}

	/**
	 * Save a structured error on a post so the editor box can render it cleanly.
	 *
	 * @param int       $post_id Post ID.
	 * @param \WP_Error $error   API error.
	 * @return void
	 */
	public function save_post_error( $post_id, \WP_Error $error ) {
		$data = $error->get_error_data();
		update_post_meta(
			$post_id,
			'_lupofy_error',
			array(
				'code'        => sanitize_key( (string) $error->get_error_code() ),
				'message'     => sanitize_text_field( (string) $error->get_error_message() ),
				'upgrade_url' => ( is_array( $data ) && ! empty( $data['upgrade_url'] ) ) ? esc_url_raw( (string) $data['upgrade_url'] ) : '',
				'status'      => ( is_array( $data ) && isset( $data['status'] ) ) ? (int) $data['status'] : 0,
			)
		);
	}

	/**
	 * Register plugin REST API routes under lupofy/v1 for the editor panel and Posts column.
	 *
	 * @return void
	 */
	public function register_rest_routes() {
		register_rest_route(
			'lupofy/v1',
			'/post/(?P<id>\d+)/link',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'rest_get_post_link' ),
					'permission_callback' => array( $this, 'rest_check_post_permission' ),
					'args'                => array(
						'id'      => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'refresh' => array(
							'type'              => 'boolean',
							'default'           => false,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'rest_create_post_link' ),
					'permission_callback' => array( $this, 'rest_check_post_permission' ),
					'args'                => array(
						'id'            => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'alias'         => array(
							'type'              => 'string',
							'required'          => false,
							'sanitize_callback' => 'lupofy_sanitize_alias',
						),
						'auto_fallback' => array(
							'type'              => 'boolean',
							'default'           => true,
							'sanitize_callback' => 'rest_sanitize_boolean',
						),
					),
				),
				array(
					'methods'             => 'PATCH',
					'callback'            => array( $this, 'rest_update_post_alias' ),
					'permission_callback' => array( $this, 'rest_check_post_permission' ),
					'args'                => array(
						'id'    => array(
							'type'              => 'integer',
							'required'          => true,
							'sanitize_callback' => 'absint',
						),
						'alias' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'lupofy_sanitize_alias',
						),
					),
				),
			)
		);

		register_rest_route(
			'lupofy/v1',
			'/post/(?P<id>\d+)/qr',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_get_post_qr' ),
				'permission_callback' => array( $this, 'rest_check_post_permission' ),
				'args'                => array(
					'id'     => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'format' => array(
						'type'              => 'string',
						'default'           => 'svg',
						'enum'              => array( 'svg', 'png' ),
						'sanitize_callback' => 'sanitize_key',
					),
					'size'   => array(
						'type'              => 'integer',
						'default'           => 300,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Permission callback enforcing edit_post capability on the target post.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return bool|\WP_Error
	 */
	public function rest_check_post_permission( \WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'id' ) );
		if ( ! $post_id || ! get_post( $post_id ) ) {
			return new \WP_Error(
				'not_found',
				__( 'Post not found.', 'lupofy' ),
				array( 'status' => 404 )
			);
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error(
				'forbidden',
				__( 'You do not have permission to manage the short link for this post.', 'lupofy' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * GET /lupofy/v1/post/{id}/link
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response
	 */
	public function rest_get_post_link( \WP_REST_Request $request ) {
		$post_id      = absint( $request->get_param( 'id' ) );
		$post         = get_post( $post_id );
		$settings     = lupofy_get_settings();
		$is_connected = $this->auth->is_connected();

		$link_id       = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		$short_url     = (string) get_post_meta( $post_id, '_lupofy_short_url', true );
		$alias         = (string) get_post_meta( $post_id, '_lupofy_alias', true );
		$domain        = (string) get_post_meta( $post_id, '_lupofy_domain', true );
		$dashboard_url = (string) get_post_meta( $post_id, '_lupofy_dashboard_url', true );
		$created_at    = (string) get_post_meta( $post_id, '_lupofy_created_at', true );
		$custom_alias  = (string) get_post_meta( $post_id, '_lupofy_custom_alias', true );
		$stored_error  = get_post_meta( $post_id, '_lupofy_error', true );

		$link_payload = null;
		if ( '' !== $link_id && '' !== $short_url ) {
			if ( '' === $alias ) {
				$path  = (string) wp_parse_url( $short_url, PHP_URL_PATH );
				$alias = trim( $path, '/' );
			}
			if ( '' === $dashboard_url ) {
				$dashboard_url = lupofy_get_app_base_url() . '/links/' . rawurlencode( $link_id );
			}

			$clicks_7d        = 0;
			$clicks_total     = 0;
			$stats_updated_at = 0;
			$force_refresh    = (bool) $request->get_param( 'refresh' );

			if ( $is_connected ) {
				$stats_res = $this->api->get_stats_with_meta( array( $link_id ), '7d', $force_refresh );
				if ( ! is_wp_error( $stats_res ) ) {
					$stats_updated_at = isset( $stats_res['fetched_at'] ) ? absint( $stats_res['fetched_at'] ) : time();
					if ( isset( $stats_res['stats'][ $link_id ] ) ) {
						$clicks_7d    = (int) $stats_res['stats'][ $link_id ]['clicks_period'];
						$clicks_total = (int) $stats_res['stats'][ $link_id ]['clicks_total'];
					}
				}
			}

			$link_payload = array(
				'id'               => $link_id,
				'short_url'        => $short_url,
				'alias'            => $alias,
				'domain'           => $domain,
				'dashboard_url'    => $dashboard_url,
				'created_at'       => $created_at,
				'clicks_7d'        => $clicks_7d,
				'clicks_total'     => $clicks_total,
				'stats_updated_at' => $stats_updated_at,
			);
		}

		$suggested_alias = ( null === $link_payload && $post instanceof \WP_Post && $is_connected )
			? $this->get_suggested_alias( $post )
			: '';

		return rest_ensure_response(
			array(
				'connected'       => $this->auth->is_connected(),
				'post_status'     => $post ? $post->post_status : 'draft',
				'auto_create'     => ! empty( $settings['auto_create'] ),
				'custom_alias'    => $custom_alias,
				'suggested_alias' => $suggested_alias,
				'settings_url'    => admin_url( 'admin.php?page=lupofy' ),
				'link'            => $link_payload,
				'error'           => is_array( $stored_error ) ? $stored_error : null,
			)
		);
	}

	/**
	 * POST /lupofy/v1/post/{id}/link: manually create a short link for a published post.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_create_post_link( \WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'id' ) );
		$post    = get_post( $post_id );

		if ( ! $this->auth->is_connected() ) {
			return new \WP_Error(
				'unauthorized',
				__( 'Connect your site to Lupofy first.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'post_not_published',
				__( 'Publish this post before creating a short link.', 'lupofy' ),
				array( 'status' => 400 )
			);
		}

		$existing_id  = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		$existing_url = (string) get_post_meta( $post_id, '_lupofy_short_url', true );
		if ( '' !== $existing_id && '' !== $existing_url ) {
			return $this->rest_get_post_link( $request );
		}

		$alias         = (string) $request->get_param( 'alias' );
		$auto_fallback = (bool) $request->get_param( 'auto_fallback' );
		if ( '' === $alias ) {
			$alias         = (string) get_post_meta( $post_id, '_lupofy_custom_alias', true );
			$auto_fallback = true;
		}

		$result = $this->create_or_attach_link( $post, $alias, $auto_fallback );
		if ( is_wp_error( $result ) ) {
			$this->save_post_error( $post_id, $result );
			return $this->format_rest_error( $result );
		}

		return $this->rest_get_post_link( $request );
	}

	/**
	 * PATCH /lupofy/v1/post/{id}/link: update the alias of an existing short link.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_update_post_alias( \WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'id' ) );
		$alias   = lupofy_sanitize_alias( $request->get_param( 'alias' ) );

		if ( ! $this->auth->is_connected() ) {
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		$link_id = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		if ( '' === $link_id ) {
			return new \WP_Error(
				'not_found',
				__( 'No short link exists for this post yet.', 'lupofy' ),
				array( 'status' => 404 )
			);
		}

		if ( '' === $alias ) {
			return new \WP_Error(
				'invalid_alias',
				__( 'Please enter a valid alias using letters, numbers, hyphens, or underscores.', 'lupofy' ),
				array( 'status' => 400 )
			);
		}

		$updated = $this->api->update_link(
			$link_id,
			array(
				'alias' => $alias,
			)
		);

		if ( is_wp_error( $updated ) ) {
			return $this->format_rest_error( $updated );
		}

		if ( ! empty( $updated['short_url'] ) ) {
			update_post_meta( $post_id, '_lupofy_short_url', esc_url_raw( (string) $updated['short_url'] ) );
		}
		update_post_meta( $post_id, '_lupofy_alias', ! empty( $updated['alias'] ) ? sanitize_text_field( (string) $updated['alias'] ) : $alias );
		delete_post_meta( $post_id, '_lupofy_error' );
		// The short URL changed, so the stored QR code is stale.
		delete_post_meta( $post_id, Shortcode::QR_META_KEY );

		return $this->rest_get_post_link( $request );
	}

	/**
	 * GET /lupofy/v1/post/{id}/qr: fetch QR code image server-side and return a safe data URI.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rest_get_post_qr( \WP_REST_Request $request ) {
		$post_id = absint( $request->get_param( 'id' ) );
		$format  = sanitize_key( (string) $request->get_param( 'format' ) );
		$size    = absint( $request->get_param( 'size' ) );

		if ( ! $this->auth->is_connected() ) {
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array( 'status' => 401 )
			);
		}

		$link_id = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		if ( '' === $link_id ) {
			return new \WP_Error(
				'not_found',
				__( 'No short link exists for this post yet.', 'lupofy' ),
				array( 'status' => 404 )
			);
		}

		$qr = $this->api->get_qr( $link_id, $format, $size );
		if ( is_wp_error( $qr ) ) {
			return $this->format_rest_error( $qr );
		}

		$mime = ( 'png' === $qr['format'] ) ? 'image/png' : 'image/svg+xml';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for safe data URI QR preview/download without exposing OAuth tokens.
		$data_uri = 'data:' . $mime . ';base64,' . base64_encode( $qr['body'] );
		$alias    = (string) get_post_meta( $post_id, '_lupofy_alias', true );
		$slug     = '' !== $alias ? sanitize_file_name( $alias ) : 'post-' . $post_id;

		return rest_ensure_response(
			array(
				'format'   => $qr['format'],
				'data_uri' => $data_uri,
				'filename' => sprintf( 'lupofy-%s.%s', $slug, $qr['format'] ),
			)
		);
	}

	/**
	 * Convert a Lupofy API WP_Error into a clean WP_REST error response with HTTP status and metadata.
	 *
	 * @param \WP_Error $error Original error.
	 * @return \WP_Error
	 */
	private function format_rest_error( \WP_Error $error ) {
		$data   = $error->get_error_data();
		$status = ( is_array( $data ) && ! empty( $data['status'] ) ) ? (int) $data['status'] : 500;
		if ( $status < 400 || $status > 599 ) {
			$status = 500;
		}

		$payload = array(
			'status'        => $status,
			'upgrade_url'   => ( is_array( $data ) && ! empty( $data['upgrade_url'] ) ) ? (string) $data['upgrade_url'] : '',
			'min_length'    => ( is_array( $data ) && ! empty( $data['min_length'] ) ) ? absint( $data['min_length'] ) : 0,
			'domain_type'   => ( is_array( $data ) && ! empty( $data['domain_type'] ) ) ? (string) $data['domain_type'] : '',
			'explicit_code' => is_array( $data ) && ! empty( $data['explicit_code'] ),
		);

		return new \WP_Error( $error->get_error_code(), $error->get_error_message(), $payload );
	}
}
