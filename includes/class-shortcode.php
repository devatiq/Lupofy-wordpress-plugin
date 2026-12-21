<?php
/**
 * Shortcode [lupofy_link] and lightweight frontend share buttons.
 *
 * Reads stored links only; never creates links and never loads third-party scripts.
 *
 * @package Lupofy
 */

namespace Lupofy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the [lupofy_link] shortcode and post share buttons.
 */
class Shortcode {

	/**
	 * Post meta key holding the stored QR code data URI.
	 *
	 * @var string
	 */
	const QR_META_KEY = '_lupofy_qr_image';

	/**
	 * WP-Cron hook that fetches a post's QR code in the background.
	 *
	 * @var string
	 */
	const QR_CRON_HOOK = 'lupofy_fetch_post_qr';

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

		add_shortcode( 'lupofy_link', array( $this, 'render_shortcode' ) );
		add_filter( 'the_content', array( $this, 'append_share_buttons' ), 30 );
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ) );
		add_action( self::QR_CRON_HOOK, array( $this, 'handle_scheduled_qr_fetch' ) );
	}

	/**
	 * Register lightweight frontend CSS and JS (enqueued lazily only when rendered).
	 *
	 * @return void
	 */
	public function register_frontend_assets() {
		wp_register_style(
			'lupofy-frontend',
			LUPOFY_PLUGIN_URL . 'assets/css/frontend.css',
			array(),
			LUPOFY_VERSION
		);

		wp_register_script(
			'lupofy-frontend',
			LUPOFY_PLUGIN_URL . 'assets/js/frontend.js',
			array(),
			LUPOFY_VERSION,
			true
		);

		wp_localize_script(
			'lupofy-frontend',
			'lupofyFrontend',
			array(
				'copied' => __( 'Copied!', 'lupofy' ),
			)
		);
	}

	/**
	 * Render [lupofy_link text="..." copy="yes" qr="yes"].
	 *
	 * @param array<string, string>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		$post_id = get_the_ID();
		if ( ! $post_id ) {
			return '';
		}

		$short_url = (string) get_post_meta( $post_id, '_lupofy_short_url', true );
		if ( '' === $short_url ) {
			return '';
		}

		$atts = shortcode_atts(
			array(
				'text' => '',
				'copy' => 'no',
				'qr'   => 'no',
			),
			$atts,
			'lupofy_link'
		);

		wp_enqueue_style( 'lupofy-frontend' );

		$default_label = preg_replace( '#^https?://#i', '', $short_url );
		$default_label = is_string( $default_label ) ? $default_label : $short_url;
		$custom_text   = sanitize_text_field( (string) $atts['text'] );
		$link_text     = '' !== $custom_text ? $custom_text : $default_label;
		$show_copy     = in_array( strtolower( (string) $atts['copy'] ), array( 'yes', 'true', '1' ), true );
		$show_qr       = in_array( strtolower( (string) $atts['qr'] ), array( 'yes', 'true', '1' ), true );

		if ( $show_copy ) {
			wp_enqueue_script( 'lupofy-frontend' );
		}

		$html  = '<span class="lupofy-shortcode">';
		$html .= sprintf(
			'<a class="lupofy-shortcode__link" href="%1$s" rel="noopener noreferrer">%2$s</a>',
			esc_url( $short_url ),
			esc_html( $link_text )
		);

		if ( $show_copy ) {
			$html .= sprintf(
				' <button type="button" class="lupofy-shortcode__copy" data-lupofy-copy="%1$s">%2$s</button>',
				esc_attr( $short_url ),
				esc_html__( 'Copy', 'lupofy' )
			);
		}

		if ( $show_qr ) {
			$qr_data_uri = $this->get_cached_qr_data_uri( $post_id );
			if ( '' !== $qr_data_uri ) {
				$html .= sprintf(
					// phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage -- QR codes are inline data URIs, not Media Library attachments.
					'<span class="lupofy-shortcode__qr"><img src="%1$s" alt="%2$s" width="160" height="160" loading="lazy" /></span>',
					esc_url( $qr_data_uri, array( 'data' ) ),
					esc_attr(
						sprintf(
							/* translators: %s: short URL */
							__( 'QR code for %s', 'lupofy' ),
							$short_url
						)
					)
				);
			}
		}

		$html .= '</span>';

		return $html;
	}

	/**
	 * Append lightweight share buttons after post content when enabled in settings.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function append_share_buttons( $content ) {
		if ( ! is_singular() || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$settings = lupofy_get_settings();
		if ( empty( $settings['share_buttons_enabled'] ) ) {
			return $content;
		}

		if ( 'after_content' !== $settings['share_buttons_position'] ) {
			return $content;
		}

		$networks = is_array( $settings['share_buttons_networks'] ) ? $settings['share_buttons_networks'] : array();
		if ( empty( $networks ) ) {
			return $content;
		}

		$post_id   = get_the_ID();
		$short_url = $post_id ? (string) get_post_meta( $post_id, '_lupofy_short_url', true ) : '';
		if ( '' === $short_url ) {
			return $content;
		}

		wp_enqueue_style( 'lupofy-frontend' );
		if ( in_array( 'copy', $networks, true ) ) {
			wp_enqueue_script( 'lupofy-frontend' );
		}

		$title       = html_entity_decode( get_the_title( $post_id ), ENT_QUOTES, 'UTF-8' );
		$encoded_url = rawurlencode( $short_url );
		$encoded_txt = rawurlencode( $title );

		$buttons_html = '';
		foreach ( $networks as $network ) {
			switch ( $network ) {
				case 'x':
					$share_url     = 'https://x.com/intent/tweet?url=' . $encoded_url . '&text=' . $encoded_txt;
					$buttons_html .= $this->build_share_link(
						$share_url,
						'lupofy-share-btn--x',
						__( 'Share on X', 'lupofy' ),
						__( 'X', 'lupofy' ),
						'<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z"/></svg>'
					);
					break;

				case 'facebook':
					$share_url     = 'https://www.facebook.com/sharer/sharer.php?u=' . $encoded_url;
					$buttons_html .= $this->build_share_link(
						$share_url,
						'lupofy-share-btn--facebook',
						__( 'Share on Facebook', 'lupofy' ),
						__( 'Facebook', 'lupofy' ),
						'<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M22 12c0-5.523-4.477-10-10-10S2 6.477 2 12c0 4.991 3.657 9.128 8.438 9.878v-6.987h-2.54V12h2.54V9.797c0-2.506 1.492-3.89 3.777-3.89 1.094 0 2.238.195 2.238.195v2.46h-1.26c-1.243 0-1.63.771-1.63 1.562V12h2.773l-.443 2.89h-2.33v6.988C18.343 21.128 22 16.991 22 12z"/></svg>'
					);
					break;

				case 'linkedin':
					$share_url     = 'https://www.linkedin.com/sharing/share-offsite/?url=' . $encoded_url;
					$buttons_html .= $this->build_share_link(
						$share_url,
						'lupofy-share-btn--linkedin',
						__( 'Share on LinkedIn', 'lupofy' ),
						__( 'LinkedIn', 'lupofy' ),
						'<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M19 3a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h14m-.5 15.5v-5.3a3.26 3.26 0 0 0-3.26-3.26c-.85 0-1.84.52-2.28 1.3v-1.11h-2.79v8.37h2.79v-4.93c0-.77.62-1.4 1.39-1.4a1.4 1.4 0 0 1 1.4 1.4v4.93h2.75M6.88 8.56a1.68 1.68 0 0 0 1.68-1.68c0-.93-.75-1.69-1.68-1.69a1.69 1.69 0 0 0-1.69 1.69c0 .93.76 1.68 1.69 1.68m1.39 9.94v-8.37H5.5v8.37h2.77z"/></svg>'
					);
					break;

				case 'whatsapp':
					$share_url     = 'https://api.whatsapp.com/send?text=' . rawurlencode( $title . ' ' . $short_url );
					$buttons_html .= $this->build_share_link(
						$share_url,
						'lupofy-share-btn--whatsapp',
						__( 'Share on WhatsApp', 'lupofy' ),
						__( 'WhatsApp', 'lupofy' ),
						'<svg width="14" height="14" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91 0-2.65-1.03-5.14-2.9-7.01A9.816 9.816 0 0 0 12.04 2m5.81 13.97c-.24.68-1.42 1.3-1.95 1.38-.5.08-1.13.11-1.82-.11-.42-.13-.96-.31-1.65-.61-2.9-1.25-4.79-4.18-4.94-4.37-.14-.19-1.18-1.57-1.18-3s.75-2.13 1.01-2.42c.27-.29.58-.36.77-.36.19 0 .39 0 .56.01.18.01.42-.07.66.5.24.58.82 2 .89 2.15.07.14.12.31.02.5-.1.19-.14.31-.29.48-.14.17-.3.38-.43.51-.14.14-.3.3-.13.59.17.29.75 1.24 1.61 2 1.11.99 2.04 1.3 2.33 1.44.29.14.46.12.63-.07.17-.19.72-.84.91-1.13.19-.29.39-.24.65-.14.27.1 1.69.8 1.98.94.29.14.48.22.55.34.07.12.07.7-.17 1.38z"/></svg>'
					);
					break;

				case 'copy':
					$buttons_html .= sprintf(
						'<button type="button" class="lupofy-share-btn lupofy-share-btn--copy" data-lupofy-copy="%1$s" aria-label="%2$s"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg><span>%3$s</span></button>',
						esc_attr( $short_url ),
						esc_attr__( 'Copy short link', 'lupofy' ),
						esc_html__( 'Copy link', 'lupofy' )
					);
					break;
			}
		}

		if ( '' === $buttons_html ) {
			return $content;
		}

		$bar = sprintf(
			'<div class="lupofy-share-bar" aria-label="%1$s"><span class="lupofy-share-bar__label">%2$s</span><div class="lupofy-share-bar__buttons">%3$s</div></div>',
			esc_attr__( 'Share this post', 'lupofy' ),
			esc_html__( 'Share:', 'lupofy' ),
			$buttons_html
		);

		return $content . $bar;
	}

	/**
	 * Build an accessible external share button link with inline SVG icon.
	 *
	 * @param string $url        Share intent URL.
	 * @param string $css_class  Modifier CSS class.
	 * @param string $aria_label Accessible label.
	 * @param string $label      Visible button text.
	 * @param string $svg_icon   Inline SVG markup.
	 * @return string
	 */
	private function build_share_link( $url, $css_class, $aria_label, $label, $svg_icon ) {
		return sprintf(
			'<a class="lupofy-share-btn %1$s" href="%2$s" target="_blank" rel="noopener noreferrer" aria-label="%3$s">%4$s<span>%5$s</span></a>',
			esc_attr( $css_class ),
			esc_url( $url ),
			esc_attr( $aria_label ),
			wp_kses( $svg_icon, self::get_allowed_svg_tags() ),
			esc_html( $label )
		);
	}

	/**
	 * Allowed tags and attributes for the inline share-button SVG icons.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function get_allowed_svg_tags() {
		return array(
			'svg'  => array(
				'width'       => true,
				'height'      => true,
				'viewbox'     => true,
				'fill'        => true,
				'aria-hidden' => true,
			),
			'path' => array(
				'd' => true,
			),
		);
	}

	/**
	 * Return the stored QR code data URI for a post.
	 *
	 * Visitor page views never contact Lupofy: when no QR image is stored yet, a
	 * background WP-Cron event fetches it once and saves it with the post.
	 *
	 * @param int $post_id Post ID.
	 * @return string Data URI or empty string when not available yet.
	 */
	private function get_cached_qr_data_uri( $post_id ) {
		$data_uri = (string) get_post_meta( $post_id, self::QR_META_KEY, true );
		if ( 0 === strpos( $data_uri, 'data:image/' ) ) {
			return $data_uri;
		}

		$link_id = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		if ( '' === $link_id || ! $this->auth->is_connected() ) {
			return '';
		}

		$args = array( (int) $post_id );
		if ( ! get_transient( 'lupofy_qr_retry_' . (int) $post_id ) && ! wp_next_scheduled( self::QR_CRON_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::QR_CRON_HOOK, $args );
		}

		return '';
	}

	/**
	 * Background cron handler: fetch the QR code for a post once and store it as post meta.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function handle_scheduled_qr_fetch( $post_id ) {
		$post_id = absint( $post_id );
		$link_id = (string) get_post_meta( $post_id, '_lupofy_link_id', true );
		if ( '' === $link_id || ! $this->auth->is_connected() ) {
			return;
		}

		$qr = $this->api->get_qr( $link_id, 'svg', 240 );
		if ( is_wp_error( $qr ) || empty( $qr['body'] ) ) {
			// Wait an hour before another attempt so failures do not repeat on every page view.
			set_transient( 'lupofy_qr_retry_' . $post_id, 1, HOUR_IN_SECONDS );
			return;
		}

		$mime = ( 'png' === $qr['format'] ) ? 'image/png' : 'image/svg+xml';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores the server-fetched QR image as a data URI so visitor browsers never contact Lupofy.
		$data_uri = 'data:' . $mime . ';base64,' . base64_encode( $qr['body'] );

		update_post_meta( $post_id, self::QR_META_KEY, $data_uri );
	}
}
