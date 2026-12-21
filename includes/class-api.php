<?php
/**
 * Lupofy REST API client.
 *
 * All outbound requests to lupofy.com/api/v1 live here and use wp_remote_* (5-second timeout for reads, 10 for writes).
 *
 * @package Lupofy
 */

namespace Lupofy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles all HTTP communication with the Lupofy API.
 */
class API {

	/**
	 * HTTP request timeout in seconds.
	 *
	 * @var int
	 */
	const TIMEOUT = 10;

	/**
	 * HTTP timeout in seconds for read (GET) requests.
	 *
	 * @var int
	 */
	const READ_TIMEOUT = 5;

	/**
	 * Auth service.
	 *
	 * @var Auth
	 */
	private $auth;

	/**
	 * Constructor.
	 *
	 * @param Auth $auth Authentication service.
	 */
	public function __construct( Auth $auth ) {
		$this->auth = $auth;
	}

	/**
	 * Exchange an authorization code + PKCE verifier for tokens.
	 *
	 * @param string $code          Authorization code.
	 * @param string $code_verifier PKCE verifier.
	 * @param string $redirect_uri  Redirect URI used in step 1.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function exchange_code( $code, $code_verifier, $redirect_uri ) {
		return $this->request_unauthenticated(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'authorization_code',
				'client_id'     => Auth::CLIENT_ID,
				'code'          => $code,
				'code_verifier' => $code_verifier,
				'redirect_uri'  => $redirect_uri,
			)
		);
	}

	/**
	 * Refresh an access token using a refresh token.
	 *
	 * @param string $refresh_token Stored refresh token.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function refresh_token( $refresh_token ) {
		return $this->request_unauthenticated(
			'POST',
			'/oauth/token',
			array(
				'grant_type'    => 'refresh_token',
				'client_id'     => Auth::CLIENT_ID,
				'refresh_token' => $refresh_token,
			)
		);
	}

	/**
	 * Revoke tokens on disconnect or uninstall.
	 *
	 * @param string $access_token  Current access token (optional).
	 * @param string $refresh_token Current refresh token (optional).
	 * @return array<string, mixed>|\WP_Error
	 */
	public function revoke_token( $access_token = '', $refresh_token = '' ) {
		$headers = $this->get_default_headers();
		if ( '' !== $access_token ) {
			$headers['Authorization'] = 'Bearer ' . $access_token;
		}

		$body = array(
			'client_id' => Auth::CLIENT_ID,
		);
		if ( '' !== $refresh_token ) {
			$body['refresh_token'] = $refresh_token;
		}

		$response = wp_remote_post(
			lupofy_get_api_base_url() . '/oauth/revoke',
			array(
				'timeout' => self::TIMEOUT,
				'headers' => $headers,
				'body'    => wp_json_encode( $body ),
			)
		);

		return $this->parse_json_response( $response );
	}

	/**
	 * Fetch connected account, plan, and workspace details (cached 1 hour).
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_me( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( 'lupofy_me' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$response = $this->request( 'GET', '/me' );
		if ( ! is_wp_error( $response ) ) {
			set_transient( 'lupofy_me', $response, HOUR_IN_SECONDS );
		}

		return $response;
	}

	/**
	 * Fetch domains in the connected workspace (cached 1 hour).
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function get_domains( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( 'lupofy_domains' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$response = $this->request( 'GET', '/domains' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$domains = isset( $response['domains'] ) && is_array( $response['domains'] )
			? $response['domains']
			: ( isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : ( is_array( $response ) ? $response : array() ) );

		// Filter to associative domain objects only.
		$normalized = array();
		foreach ( $domains as $domain ) {
			if ( is_array( $domain ) && ( isset( $domain['id'] ) || isset( $domain['domain'] ) || isset( $domain['name'] ) ) ) {
				$normalized[] = $domain;
			}
		}

		set_transient( 'lupofy_domains', $normalized, HOUR_IN_SECONDS );

		return $normalized;
	}

	/**
	 * Return only domains marked usable: true.
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return array<int, array<string, mixed>>|\WP_Error
	 */
	public function get_usable_domains( $force_refresh = false ) {
		$domains = $this->get_domains( $force_refresh );
		if ( is_wp_error( $domains ) ) {
			return $domains;
		}

		$usable = array();
		foreach ( $domains as $domain ) {
			if ( ! empty( $domain['usable'] ) ) {
				$usable[] = $domain;
			}
		}

		return $usable;
	}

	/**
	 * Fetch current period usage for links, edits, and QR codes (cached 1 hour).
	 *
	 * @param bool $force_refresh Bypass transient cache.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_usage( $force_refresh = false ) {
		if ( ! $force_refresh ) {
			$cached = get_transient( 'lupofy_usage' );
			if ( is_array( $cached ) && ! $this->usage_period_has_ended( $cached ) ) {
				return $cached;
			}
		}

		$response = $this->request( 'GET', '/usage' );
		if ( ! is_wp_error( $response ) ) {
			set_transient( 'lupofy_usage', $response, HOUR_IN_SECONDS );
		}

		return $response;
	}

	/**
	 * Whether a cached usage payload is past its monthly reset time.
	 *
	 * @param array<string, mixed> $usage Usage payload from GET /usage.
	 * @return bool
	 */
	private function usage_period_has_ended( array $usage ) {
		if ( empty( $usage['period'] ) || ! is_array( $usage['period'] ) || empty( $usage['period']['end'] ) ) {
			return false;
		}

		$end_ts = strtotime( (string) $usage['period']['end'] );

		return false !== $end_ts && $end_ts < time();
	}

	/**
	 * Look up an existing short link for a destination URL in the connected workspace.
	 *
	 * @param string $url Destination URL.
	 * @return array<string, mixed>|null|\WP_Error Returns link array if found, null if not found, or WP_Error.
	 */
	public function lookup_link( $url ) {
		$endpoint = '/links/lookup?url=' . rawurlencode( $url );
		$response = $this->request( 'GET', $endpoint );

		if ( is_wp_error( $response ) ) {
			$data   = $response->get_error_data();
			$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			if ( 404 === $status ) {
				return null;
			}
			return $response;
		}

		if ( isset( $response['link'] ) && is_array( $response['link'] ) && ! empty( $response['link']['id'] ) ) {
			return $response['link'];
		}

		if ( ! empty( $response['id'] ) && ! empty( $response['short_url'] ) ) {
			return $response;
		}

		return null;
	}

	/**
	 * Create a new short link via POST /links.
	 *
	 * @param array<string, mixed> $payload Link creation fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_link( array $payload ) {
		$response = $this->request( 'POST', '/links', $payload );
		if ( ! is_wp_error( $response ) ) {
			delete_transient( 'lupofy_usage' );
		}
		return $response;
	}

	/**
	 * Fetch a single link's details via GET /links/{id}.
	 *
	 * @param string $link_id Lupofy link ID.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_link( $link_id ) {
		return $this->request( 'GET', '/links/' . rawurlencode( $link_id ) );
	}

	/**
	 * Update a link's alias or destination URL via PATCH /links/{id}.
	 *
	 * @param string               $link_id Lupofy link ID.
	 * @param array<string, mixed> $payload Fields to update (alias and/or url).
	 * @return array<string, mixed>|\WP_Error
	 */
	public function update_link( $link_id, array $payload ) {
		$response = $this->request( 'PATCH', '/links/' . rawurlencode( $link_id ), $payload );
		if ( ! is_wp_error( $response ) ) {
			delete_transient( 'lupofy_usage' );
		}
		return $response;
	}

	/**
	 * Resolve metadata about the currently selected (or workspace default) domain.
	 *
	 * @return array<string, mixed> Keys: id, domain, is_custom, min_alias_length.
	 */
	public function get_active_domain_info() {
		$settings  = lupofy_get_settings();
		$domain_id = isset( $settings['domain_id'] ) ? (string) $settings['domain_id'] : '';
		$domains   = $this->get_domains();

		$matched = null;
		if ( ! is_wp_error( $domains ) && is_array( $domains ) ) {
			if ( '' !== $domain_id ) {
				foreach ( $domains as $dom ) {
					if ( isset( $dom['id'] ) && (string) $dom['id'] === $domain_id ) {
						$matched = $dom;
						break;
					}
				}
			}

			if ( null === $matched ) {
				foreach ( $domains as $dom ) {
					if ( ! empty( $dom['is_default'] ) || ! empty( $dom['default'] ) ) {
						$matched = $dom;
						break;
					}
				}
			}

			if ( null === $matched && ! empty( $domains ) ) {
				$matched = $domains[0];
			}
		}

		$host = '';
		if ( is_array( $matched ) ) {
			$host = isset( $matched['domain'] ) ? strtolower( trim( (string) $matched['domain'] ) ) : ( isset( $matched['name'] ) ? strtolower( trim( (string) $matched['name'] ) ) : '' );
		}

		$is_lupofy_host = ( '' !== $host && ( 'luf.to' === $host || 'lupofy.com' === $host || '.luf.to' === substr( $host, -7 ) || '.lupofy.com' === substr( $host, -11 ) ) );
		$is_custom      = false;
		if ( $is_lupofy_host ) {
			$is_custom = false;
		} elseif ( is_array( $matched ) ) {
			if ( array_key_exists( 'is_custom', $matched ) ) {
				$is_custom = (bool) $matched['is_custom'];
			} elseif ( isset( $matched['type'] ) ) {
				$is_custom = ( 'custom' === strtolower( (string) $matched['type'] ) );
			} elseif ( '' !== $host ) {
				$is_custom = true;
			}
		}

		$min_alias_length = 0;
		if ( is_array( $matched ) && isset( $matched['min_alias_length'] ) ) {
			$min_alias_length = absint( $matched['min_alias_length'] );
		} elseif ( is_array( $matched ) && isset( $matched['min_length'] ) ) {
			$min_alias_length = absint( $matched['min_length'] );
		}

		if ( ! $is_custom && $min_alias_length < 1 ) {
			// Default minimum length for Lupofy redirect domains (e.g. luf.to).
			$min_alias_length = 5;
		}

		return array(
			'id'               => is_array( $matched ) && isset( $matched['id'] ) ? (string) $matched['id'] : $domain_id,
			'domain'           => $host,
			'is_custom'        => $is_custom,
			'min_alias_length' => $min_alias_length,
		);
	}

	/**
	 * Clear all cached lupofy_stats_* transients.
	 *
	 * @return void
	 */
	public function clear_stats_caches() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Explicit manual stats cache flush requested by admin.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_lupofy_stats_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_lupofy_stats_' ) . '%'
			)
		);
	}

	/**
	 * Fetch click statistics for up to 100 links per call (cached 15 minutes per set).
	 *
	 * @param array<int, string> $link_ids      List of Lupofy link IDs.
	 * @param string             $period        One of '7d', '30d', 'all'.
	 * @param bool               $force_refresh Bypass transient cache.
	 * @return array<string, array<string, int>>|\WP_Error Map keyed by link ID => [clicks_total, clicks_period].
	 */
	public function get_stats( array $link_ids, $period = '7d', $force_refresh = false ) {
		$result = $this->get_stats_with_meta( $link_ids, $period, $force_refresh );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $result['stats'];
	}

	/**
	 * Fetch click statistics along with cache freshness timestamp.
	 *
	 * @param array<int, string> $link_ids      List of Lupofy link IDs.
	 * @param string             $period        One of '7d', '30d', 'all'.
	 * @param bool               $force_refresh Bypass transient cache.
	 * @return array<string, mixed>|\WP_Error Array with 'stats' map and 'fetched_at' Unix timestamp.
	 */
	public function get_stats_with_meta( array $link_ids, $period = '7d', $force_refresh = false ) {
		$allowed_periods = array( '7d', '30d', 'all' );
		if ( ! in_array( $period, $allowed_periods, true ) ) {
			$period = '7d';
		}

		$clean_ids = array();
		foreach ( $link_ids as $id ) {
			$id = sanitize_text_field( (string) $id );
			if ( '' !== $id ) {
				$clean_ids[] = $id;
			}
		}

		$clean_ids = array_values( array_unique( $clean_ids ) );
		if ( empty( $clean_ids ) ) {
			return array(
				'stats'      => array(),
				'fetched_at' => time(),
			);
		}

		// Sort for deterministic transient cache key.
		$sorted_ids = $clean_ids;
		sort( $sorted_ids );

		$cache_key = 'lupofy_stats_' . md5( implode( ',', $sorted_ids ) . '|' . $period );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				if ( isset( $cached['stats'] ) && is_array( $cached['stats'] ) ) {
					return array(
						'stats'      => $cached['stats'],
						'fetched_at' => isset( $cached['fetched_at'] ) ? absint( $cached['fetched_at'] ) : time(),
					);
				}

				// Backward compatibility with legacy flat transient arrays.
				return array(
					'stats'      => $cached,
					'fetched_at' => time(),
				);
			}
		}

		$stats_map = array();
		$chunks    = array_chunk( $sorted_ids, 100 );

		foreach ( $chunks as $chunk ) {
			$endpoint = '/links/stats?ids=' . rawurlencode( implode( ',', $chunk ) ) . '&period=' . rawurlencode( $period );
			$response = $this->request( 'GET', $endpoint );

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$items = array();
			if ( isset( $response['links'] ) && is_array( $response['links'] ) ) {
				$items = $response['links'];
			} elseif ( isset( $response['data']['links'] ) && is_array( $response['data']['links'] ) ) {
				$items = $response['data']['links'];
			} elseif ( isset( $response['data'] ) && is_array( $response['data'] ) ) {
				$items = $response['data'];
			}

			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || empty( $item['id'] ) ) {
					continue;
				}
				$id           = (string) $item['id'];
				$clicks_total = 0;
				if ( isset( $item['clicks_total'] ) ) {
					$clicks_total = absint( $item['clicks_total'] );
				} elseif ( isset( $item['total_clicks'] ) ) {
					$clicks_total = absint( $item['total_clicks'] );
				} elseif ( isset( $item['clicks'] ) ) {
					$clicks_total = absint( $item['clicks'] );
				}

				$clicks_period = 0;
				if ( isset( $item['clicks_period'] ) ) {
					$clicks_period = absint( $item['clicks_period'] );
				} elseif ( isset( $item['period_clicks'] ) ) {
					$clicks_period = absint( $item['period_clicks'] );
				} elseif ( isset( $item['clicks_7d'] ) ) {
					$clicks_period = absint( $item['clicks_7d'] );
				}

				$stats_map[ $id ] = array(
					'clicks_total'  => $clicks_total,
					'clicks_period' => $clicks_period,
				);
			}
		}

		$payload = array(
			'stats'      => $stats_map,
			'fetched_at' => time(),
		);

		set_transient( $cache_key, $payload, 15 * MINUTE_IN_SECONDS );

		return $payload;
	}

	/**
	 * Fetch a QR code image (PNG or SVG) for a link from GET /links/{id}/qr.
	 *
	 * @param string $link_id Lupofy link ID.
	 * @param string $format  'png' or 'svg'.
	 * @param int    $size    Image size in pixels (128-1024).
	 * @return array<string, string>|\WP_Error Array with body, content_type, format.
	 */
	public function get_qr( $link_id, $format = 'svg', $size = 300 ) {
		$format = ( 'png' === strtolower( $format ) ) ? 'png' : 'svg';
		$size   = max( 128, min( 1024, absint( $size ) ) );

		$endpoint = sprintf(
			'/links/%s/qr?format=%s&size=%d',
			rawurlencode( $link_id ),
			rawurlencode( $format ),
			$size
		);

		$result = $this->request_raw( 'GET', $endpoint );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$content_type = ( 'png' === $format ) ? 'image/png' : 'image/svg+xml';
		if ( ! empty( $result['content_type'] ) ) {
			$content_type = $result['content_type'];
		}

		return array(
			'body'         => $result['body'],
			'content_type' => $content_type,
			'format'       => $format,
		);
	}

	/**
	 * Execute an authenticated JSON request with automatic 401 refresh + single retry.
	 *
	 * @param string                    $method   HTTP method (GET, POST, PATCH).
	 * @param string                    $endpoint Endpoint path starting with /.
	 * @param array<string, mixed>|null $body     Optional JSON payload.
	 * @param bool                      $is_retry Internal flag preventing infinite retry loops.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request( $method, $endpoint, ?array $body = null, $is_retry = false ) {
		$token = $this->auth->get_access_token( false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = $this->send_http( $method, $endpoint, $token, $body, true );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'server_error',
				__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
				array(
					'status'  => 503,
					'code'    => 'server_error',
					'timeout' => true,
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 401 === $status ) {
			if ( ! $is_retry ) {
				$refreshed = $this->auth->refresh_tokens();
				if ( ! is_wp_error( $refreshed ) ) {
					return $this->request( $method, $endpoint, $body, true );
				}
			}

			$this->auth->handle_unauthorized();
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array(
					'status' => 401,
					'code'   => 'unauthorized',
				)
			);
		}

		return $this->parse_json_response( $response );
	}

	/**
	 * Execute an authenticated binary/raw request (used for QR code PNG/SVG).
	 *
	 * @param string $method   HTTP method.
	 * @param string $endpoint Endpoint path.
	 * @param bool   $is_retry Internal retry flag.
	 * @return array<string, string>|\WP_Error
	 */
	private function request_raw( $method, $endpoint, $is_retry = false ) {
		$token = $this->auth->get_access_token( false );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = $this->send_http( $method, $endpoint, $token, null, false );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'server_error',
				__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
				array(
					'status' => 503,
					'code'   => 'server_error',
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );

		if ( 401 === $status ) {
			if ( ! $is_retry ) {
				$refreshed = $this->auth->refresh_tokens();
				if ( ! is_wp_error( $refreshed ) ) {
					return $this->request_raw( $method, $endpoint, true );
				}
			}

			$this->auth->handle_unauthorized();
			return new \WP_Error(
				'unauthorized',
				__( 'Your Lupofy connection expired. Reconnect.', 'lupofy' ),
				array(
					'status' => 401,
					'code'   => 'unauthorized',
				)
			);
		}

		if ( $status >= 200 && $status < 300 ) {
			$content_type = wp_remote_retrieve_header( $response, 'content-type' );
			return array(
				'body'         => (string) wp_remote_retrieve_body( $response ),
				'content_type' => is_string( $content_type ) ? $content_type : '',
			);
		}

		return $this->parse_json_response( $response );
	}

	/**
	 * Execute an unauthenticated JSON request (OAuth token endpoints).
	 *
	 * @param string                    $method   HTTP method.
	 * @param string                    $endpoint Endpoint path.
	 * @param array<string, mixed>|null $body     JSON body.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function request_unauthenticated( $method, $endpoint, ?array $body = null ) {
		$response = $this->send_http( $method, $endpoint, '', $body, true );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'server_error',
				__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
				array(
					'status' => 503,
					'code'   => 'server_error',
				)
			);
		}

		return $this->parse_json_response( $response );
	}

	/**
	 * Perform the actual wp_remote_* HTTP call with a short timeout.
	 *
	 * @param string                    $method       HTTP verb.
	 * @param string                    $endpoint     Relative endpoint path.
	 * @param string                    $access_token Bearer token (optional).
	 * @param array<string, mixed>|null $body         Optional request payload.
	 * @param bool                      $expect_json  Whether to send Accept: application/json.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function send_http( $method, $endpoint, $access_token = '', ?array $body = null, $expect_json = true ) {
		$url     = lupofy_get_api_base_url() . $endpoint;
		$headers = $this->get_default_headers( $expect_json );

		if ( '' !== $access_token ) {
			$headers['Authorization'] = 'Bearer ' . $access_token;
		}

		$verb = strtoupper( $method );

		// Read requests often run while an admin screen renders, so they get a shorter timeout.
		$args = array(
			'timeout' => 'GET' === $verb ? self::READ_TIMEOUT : self::TIMEOUT,
			'headers' => $headers,
		);

		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		if ( 'GET' === $verb ) {
			return wp_remote_get( $url, $args );
		}

		if ( 'POST' === $verb ) {
			return wp_remote_post( $url, $args );
		}

		$args['method'] = $verb;
		return wp_remote_request( $url, $args );
	}

	/**
	 * Build standard headers sent on all Lupofy API calls.
	 *
	 * @param bool $expect_json Whether JSON response is expected.
	 * @return array<string, string>
	 */
	private function get_default_headers( $expect_json = true ) {
		$headers = array(
			'Content-Type' => 'application/json',
			'User-Agent'   => sprintf( 'Lupofy-WordPress/%s; %s', LUPOFY_VERSION, home_url() ),
		);

		if ( $expect_json ) {
			$headers['Accept'] = 'application/json';
		}

		return $headers;
	}

	/**
	 * Parse a wp_remote_* response into an associative array or standardized WP_Error.
	 *
	 * @param array<string, mixed>|\WP_Error $response Raw HTTP response.
	 * @return array<string, mixed>|\WP_Error
	 */
	private function parse_json_response( $response ) {
		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'server_error',
				__( "Couldn't reach Lupofy, try again.", 'lupofy' ),
				array(
					'status' => 503,
					'code'   => 'server_error',
				)
			);
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$raw_body = (string) wp_remote_retrieve_body( $response );
		$decoded  = '' !== $raw_body ? json_decode( $raw_body, true ) : array();

		if ( $status >= 200 && $status < 300 ) {
			return is_array( $decoded ) ? $decoded : array();
		}

		$error_obj  = array();
		$error_code = '';
		$error_msg  = '';

		if ( is_array( $decoded ) ) {
			if ( isset( $decoded['error'] ) && is_array( $decoded['error'] ) ) {
				$error_obj = $decoded['error'];
			}

			if ( ! empty( $error_obj['code'] ) ) {
				$error_code = sanitize_key( (string) $error_obj['code'] );
			} elseif ( ! empty( $decoded['code'] ) ) {
				$error_code = sanitize_key( (string) $decoded['code'] );
			} elseif ( ! empty( $decoded['error_code'] ) ) {
				$error_code = sanitize_key( (string) $decoded['error_code'] );
			} elseif ( isset( $decoded['error'] ) && is_string( $decoded['error'] ) && preg_match( '/^[a-z0-9_]+$/', $decoded['error'] ) ) {
				$error_code = sanitize_key( $decoded['error'] );
			}

			if ( ! empty( $error_obj['message'] ) ) {
				$error_msg = sanitize_text_field( (string) $error_obj['message'] );
			} elseif ( ! empty( $decoded['message'] ) ) {
				$error_msg = sanitize_text_field( (string) $decoded['message'] );
			} elseif ( isset( $decoded['error'] ) && is_string( $decoded['error'] ) && '' === $error_code ) {
				$error_msg = sanitize_text_field( $decoded['error'] );
			}
		}

		$explicit_code = ( '' !== $error_code );
		if ( ! $explicit_code ) {
			$error_code = $this->default_code_for_status( $status );
		}

		$upgrade_url = '';
		if ( ! empty( $error_obj['upgrade_url'] ) ) {
			$upgrade_url = esc_url_raw( (string) $error_obj['upgrade_url'] );
		} elseif ( is_array( $decoded ) && ! empty( $decoded['upgrade_url'] ) ) {
			$upgrade_url = esc_url_raw( (string) $decoded['upgrade_url'] );
		}

		$min_length = 0;
		if ( isset( $error_obj['min_length'] ) ) {
			$min_length = absint( $error_obj['min_length'] );
		} elseif ( isset( $error_obj['details']['min_length'] ) ) {
			$min_length = absint( $error_obj['details']['min_length'] );
		} elseif ( is_array( $decoded ) && isset( $decoded['min_length'] ) ) {
			$min_length = absint( $decoded['min_length'] );
		}

		$domain_type = '';
		if ( isset( $error_obj['domain_type'] ) ) {
			$domain_type = sanitize_key( (string) $error_obj['domain_type'] );
		} elseif ( isset( $error_obj['details']['domain_type'] ) ) {
			$domain_type = sanitize_key( (string) $error_obj['details']['domain_type'] );
		} elseif ( is_array( $decoded ) && isset( $decoded['domain_type'] ) ) {
			$domain_type = sanitize_key( (string) $decoded['domain_type'] );
		}

		if ( 422 === $status && 'limit_reached' === $error_code && '' === $upgrade_url ) {
			$upgrade_url = lupofy_get_app_base_url() . '/dashboard/billing';
		}

		if ( $status >= 500 ) {
			$error_code = 'server_error';
			$error_msg  = __( "Couldn't reach Lupofy, try again.", 'lupofy' );
		} elseif ( '' === $error_msg ) {
			$error_msg = $this->default_message_for_code( $error_code );
		}

		$retry_after = 0;
		if ( 429 === $status ) {
			$header_val  = wp_remote_retrieve_header( $response, 'retry-after' );
			$retry_after = is_numeric( $header_val ) ? absint( $header_val ) : 60;
			if ( $retry_after < 1 ) {
				$retry_after = 60;
			}
		}

		return new \WP_Error(
			$error_code,
			$error_msg,
			array(
				'status'        => $status,
				'code'          => $error_code,
				'explicit_code' => $explicit_code,
				'upgrade_url'   => $upgrade_url,
				'retry_after'   => $retry_after,
				'min_length'    => $min_length,
				'domain_type'   => $domain_type,
			)
		);
	}

	/**
	 * Map HTTP status code to default API error code.
	 *
	 * @param int $status HTTP status code.
	 * @return string
	 */
	private function default_code_for_status( $status ) {
		$map = array(
			400 => 'invalid_url',
			401 => 'unauthorized',
			403 => 'domain_not_allowed',
			409 => 'alias_taken',
			422 => 'limit_reached',
			429 => 'rate_limited',
		);

		if ( isset( $map[ $status ] ) ) {
			return $map[ $status ];
		}

		return $status >= 500 ? 'server_error' : 'api_error';
	}

	/**
	 * Provide a fallback user-friendly message for known Lupofy error codes.
	 *
	 * @param string $code Error code.
	 * @return string
	 */
	private function default_message_for_code( $code ) {
		switch ( $code ) {
			case 'invalid_url':
				return __( 'The destination URL is not a valid HTTP or HTTPS link.', 'lupofy' );
			case 'unauthorized':
				return __( 'Your Lupofy connection expired. Reconnect.', 'lupofy' );
			case 'domain_not_allowed':
				return __( 'The selected domain is unavailable. Please choose another domain in Lupofy settings.', 'lupofy' );
			case 'alias_taken':
				return __( 'That alias is already used on this domain. Please try a different alias.', 'lupofy' );
			case 'alias_reserved':
				return __( 'That alias is reserved. Please try a different alias.', 'lupofy' );
			case 'alias_too_short':
				return __( 'That alias is too short for this domain. Please choose a longer alias.', 'lupofy' );
			case 'invalid_alias':
				return __( 'That alias is not valid. Please choose a different alias.', 'lupofy' );
			case 'limit_reached':
				return __( 'You have reached your current Lupofy plan limit.', 'lupofy' );
			case 'rate_limited':
				return __( 'Too many requests to Lupofy. Retrying automatically.', 'lupofy' );
			default:
				return __( "Couldn't reach Lupofy, try again.", 'lupofy' );
		}
	}
}
