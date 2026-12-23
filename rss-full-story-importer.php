<?php
/**
 * Plugin Name:       RSS Full Story Importer
 * Description:       Imports full stories (and their images) from RSS feeds that only publish summaries, imports calendar (.ics) feeds into The Events Calendar, and shows NCAA.com polls with a shortcode.
 * Version:           1.6.1
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Jordan Web Solutions
 * Plugin URI:        https://github.com/darrell-cmd/rss-full-story-importer
 * Update URI:        https://github.com/darrell-cmd/rss-full-story-importer
 * License:           GPL-2.0-or-later
 * Text Domain:       rss-full-story-importer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RFSI_VERSION', '1.6.1' );
define( 'RFSI_OPTION', 'rfsi_settings' );
define( 'RFSI_LOG_OPTION', 'rfsi_log' );
define( 'RFSI_SEEN_OPTION', 'rfsi_seen' );
define( 'RFSI_FAIL_OPTION', 'rfsi_failures' );
define( 'RFSI_CRON_HOOK', 'rfsi_run_import' );

require_once __DIR__ . '/includes/class-rfsi-extractor.php';
require_once __DIR__ . '/includes/class-rfsi-ics.php';
require_once __DIR__ . '/includes/class-rfsi-calendar.php';
require_once __DIR__ . '/includes/class-rfsi-poll-parser.php';
require_once __DIR__ . '/includes/class-rfsi-poll.php';
require_once __DIR__ . '/includes/class-rfsi-updater.php';

final class RSS_Full_Story_Importer {

	private static $instance;

	public static function instance() {
		if ( ! self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) );
		RFSI_Poll::init();
		add_action( RFSI_CRON_HOOK, array( $this, 'run_import' ) );
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_post_rfsi_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_rfsi_run_now', array( $this, 'handle_run_now' ) );
		add_action( 'admin_post_rfsi_clear_log', array( $this, 'handle_clear_log' ) );
		add_filter( 'get_canonical_url', array( $this, 'canonical_url' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( $this, 'action_links' ) );
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	public static function defaults() {
		return array(
			'feeds'               => array(), // Each: array( 'url' => ..., 'categories' => term IDs; empty = default ).
			'feed_urls'           => '',      // Old one-per-line format, kept only to migrate it.
			'selector'            => '',
			'interval'            => 'hourly',
			'max_items'           => 5,
			'post_status'         => 'draft',
			'post_type'           => 'post',
			'category'            => 0,
			'author'              => 0,
			'use_feed_date'       => 1,
			'featured_image'      => 1,
			'inline_images'       => 1,
			'remove_dup_image'    => 1,
			'fallback_to_feed'    => 1,
			'attribution'         => 1,
			'attribution_text'    => 'This story originally appeared on {link}.',
			'canonical'           => 0,
			'plain_text'          => 1,
			// Event calendar (.ics) feeds for The Events Calendar.
			'calendars'           => array(), // Each: array( 'url' => ..., 'categories' => event category IDs ).
			'cal_status'          => 'publish',
			'cal_strip_result'    => 1,
			'cal_venues'          => 1,
			'cal_past_days'       => 0,
			// [fcs_poll] shortcode.
			'poll_url'            => RFSI_Poll::DEFAULT_URL,
			'poll_highlight'      => 'Eastern Kentucky, EKU, Eastern Ky.',
			'poll_color'          => '#861F41',
			'poll_refresh_hours'  => 6,
			'user_agent'          => '',
		);
	}

	public static function settings() {
		$s = wp_parse_args( get_option( RFSI_OPTION, array() ), self::defaults() );

		// Carry over feeds saved by version 1.2 and earlier (one URL per line, one category for all).
		if ( empty( $s['feeds'] ) && '' !== trim( $s['feed_urls'] ) ) {
			foreach ( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', $s['feed_urls'] ) ) ) as $url ) {
				$s['feeds'][] = array( 'url' => $url, 'categories' => array() );
			}
		}

		// Version 1.3 stored one 'category' per feed; turn it into a list.
		foreach ( $s['feeds'] as $i => $feed ) {
			if ( ! isset( $feed['categories'] ) ) {
				$s['feeds'][ $i ]['categories'] = ! empty( $feed['category'] ) ? array( (int) $feed['category'] ) : array();
			}
			$s['feeds'][ $i ]['categories'] = array_values( array_filter( array_map( 'intval', (array) $s['feeds'][ $i ]['categories'] ) ) );
		}
		$s['calendars'] = array_values( (array) $s['calendars'] );
		return $s;
	}

	public function cron_schedules( $schedules ) {
		$schedules['rfsi_15min'] = array( 'interval' => 15 * MINUTE_IN_SECONDS, 'display' => __( 'Every 15 minutes', 'rss-full-story-importer' ) );
		$schedules['rfsi_30min'] = array( 'interval' => 30 * MINUTE_IN_SECONDS, 'display' => __( 'Every 30 minutes', 'rss-full-story-importer' ) );
		return $schedules;
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( RFSI_CRON_HOOK );
		$s = self::settings();
		if ( ! empty( $s['feeds'] ) || ! empty( $s['calendars'] ) ) {
			wp_schedule_event( time() + 60, $s['interval'], RFSI_CRON_HOOK );
		}
	}

	public static function activate() {
		self::instance(); // Registers custom schedules before scheduling.
		self::reschedule();
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( RFSI_CRON_HOOK );
	}

	/* ------------------------------------------------------------------
	 * The import
	 * ---------------------------------------------------------------- */

	/**
	 * Checks every configured feed and imports entries not seen before.
	 *
	 * @return array Summary counts.
	 */
	public function run_import() {
		$summary = array( 'imported' => 0, 'skipped' => 0, 'errors' => 0, 'events_created' => 0, 'events_updated' => 0 );

		if ( get_transient( 'rfsi_lock' ) ) {
			$this->log( 'info', 'An import is already running; skipped this run.' );
			return $summary;
		}
		set_transient( 'rfsi_lock', 1, 10 * MINUTE_IN_SECONDS );

		try {
			$s     = self::settings();

			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 300 ); // phpcs:ignore
			}
			require_once ABSPATH . WPINC . '/feed.php';

			foreach ( $s['feeds'] as $feed ) {
				$this->import_feed( $feed['url'], $feed['categories'], $s, $summary );
			}

			RFSI_Poll::refresh_all();

			if ( $s['calendars'] ) {
				$logger   = function ( $level, $message ) {
					$this->log( $level, $message );
				};
				$calendar = new RFSI_Calendar( $s, $logger );
				foreach ( $s['calendars'] as $cal ) {
					$calendar->import( $cal['url'], (array) $cal['categories'], $summary );
				}
			}
		} finally {
			delete_transient( 'rfsi_lock' );
		}

		update_option( 'rfsi_last_run', time(), false );
		return $summary;
	}

	private function import_feed( $feed_url, $categories, $s, &$summary ) {
		$short_cache = function () {
			return 5 * MINUTE_IN_SECONDS;
		};
		add_filter( 'wp_feed_cache_transient_lifetime', $short_cache );
		$feed = fetch_feed( $feed_url );
		remove_filter( 'wp_feed_cache_transient_lifetime', $short_cache );

		if ( is_wp_error( $feed ) ) {
			$this->log( 'error', sprintf( 'Could not read feed %s: %s', $feed_url, $feed->get_error_message() ) );
			$summary['errors']++;
			return;
		}

		$max   = max( 1, (int) $s['max_items'] );
		$items = $feed->get_items( 0, $max );
		$seen  = get_option( RFSI_SEEN_OPTION, array() );
		$fails = get_option( RFSI_FAIL_OPTION, array() );

		// Oldest first, so posts end up in the same order as the source.
		foreach ( array_reverse( $items ) as $item ) {
			$link = esc_url_raw( $item->get_permalink() );
			$guid = (string) $item->get_id();
			$key  = md5( $guid ? $guid : $link );

			if ( ! $link ) {
				continue;
			}
			if ( isset( $seen[ $key ] ) || $this->already_imported( $guid, $link ) ) {
				$seen[ $key ] = time();
				$summary['skipped']++;
				continue;
			}
			if ( isset( $fails[ $key ] ) && $fails[ $key ] >= 3 ) {
				$summary['skipped']++;
				continue; // Gave up after three failed attempts.
			}

			$cats   = $categories ? $categories : ( $s['category'] ? array( (int) $s['category'] ) : array() );
			$result = $this->import_item( $item, $link, $guid, $feed_url, $cats, $s );

			if ( is_wp_error( $result ) ) {
				$fails[ $key ] = isset( $fails[ $key ] ) ? $fails[ $key ] + 1 : 1;
				$this->log( 'error', sprintf( '%s — %s (attempt %d of 3)', $link, $result->get_error_message(), $fails[ $key ] ) );
				$summary['errors']++;
			} else {
				unset( $fails[ $key ] );
				$seen[ $key ] = time();
				$this->log( 'success', sprintf( 'Imported "%s"', get_the_title( $result ) ), $result );
				$summary['imported']++;
			}
		}

		// Keep the "seen" list from growing forever.
		if ( count( $seen ) > 1000 ) {
			arsort( $seen );
			$seen = array_slice( $seen, 0, 1000, true );
		}
		update_option( RFSI_SEEN_OPTION, $seen, false );
		update_option( RFSI_FAIL_OPTION, array_slice( $fails, -200, null, true ), false );
	}

	private function already_imported( $guid, $link ) {
		$meta_query = array( 'relation' => 'OR', array( 'key' => '_rfsi_source_url', 'value' => $link ) );
		if ( $guid ) {
			$meta_query[] = array( 'key' => '_rfsi_source_guid', 'value' => $guid );
		}
		$found = get_posts(
			array(
				'post_type'        => 'any',
				'post_status'      => array_keys( get_post_stati() ),
				'meta_query'       => $meta_query, // phpcs:ignore
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => true,
			)
		);
		return ! empty( $found );
	}

	/**
	 * Fetches one article page and turns it into a post.
	 *
	 * @return int|WP_Error Post ID.
	 */
	private function import_item( $item, $link, $guid, $feed_url, $categories, $s ) {
		$page = $this->fetch_page( $link, $s );

		$extracted = array( 'content' => '', 'image' => '', 'title' => '', 'found_with' => '' );
		$final_url = $link;
		if ( is_wp_error( $page ) ) {
			if ( ! $s['fallback_to_feed'] ) {
				return $page;
			}
			$this->log( 'info', sprintf( 'Could not load %s (%s); using the feed text instead.', $link, $page->get_error_message() ) );
		} else {
			$final_url = $page['url'];
			$extracted = RFSI_Extractor::extract( $page['body'], $final_url, $s['selector'] );
		}

		$content = $extracted['content'];
		if ( '' === trim( wp_strip_all_tags( $content ) ) ) {
			if ( ! $s['fallback_to_feed'] ) {
				return new WP_Error( 'rfsi_no_content', 'Could not find the story on the page. Try setting a content selector.' );
			}
			$content = $item->get_content();
			$this->log( 'info', sprintf( 'Story not found on %s; used the feed text instead.', $link ) );
		}

		if ( $s['plain_text'] ) {
			$content = self::plain_text_for_post( $content );
		}

		$title = trim( html_entity_decode( (string) $item->get_title(), ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $title ) {
			$title = $extracted['title'];
		}

		$image_url = $extracted['image'];
		if ( '' === $image_url ) {
			$image_url = $this->feed_image( $item );
		}

		$postarr = array(
			'post_title'   => wp_strip_all_tags( $title ),
			'post_content' => wp_kses_post( $content ),
			'post_excerpt' => wp_trim_words( wp_strip_all_tags( (string) $item->get_description() ), 55 ),
			'post_status'  => in_array( $s['post_status'], array( 'draft', 'publish', 'pending', 'private' ), true ) ? $s['post_status'] : 'draft',
			'post_type'    => post_type_exists( $s['post_type'] ) ? $s['post_type'] : 'post',
			'post_author'  => $s['author'] ? (int) $s['author'] : $this->default_author(),
		);
		if ( $s['use_feed_date'] && $item->get_gmdate( 'U' ) ) {
			$gmt = (int) $item->get_gmdate( 'U' );
			if ( $gmt <= time() ) {
				$postarr['post_date_gmt'] = gmdate( 'Y-m-d H:i:s', $gmt );
				$postarr['post_date']     = get_date_from_gmt( $postarr['post_date_gmt'] );
			}
		}
		if ( $categories && 'post' === $postarr['post_type'] ) {
			$postarr['post_category'] = array_map( 'intval', $categories );
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		update_post_meta( $post_id, '_rfsi_source_url', $link );
		update_post_meta( $post_id, '_rfsi_source_guid', $guid );
		update_post_meta( $post_id, '_rfsi_feed', $feed_url );

		$this->load_media_functions();

		// Featured image.
		$thumb_id = 0;
		if ( $s['featured_image'] && $image_url ) {
			$thumb_id = $this->sideload_image( $image_url, $post_id, $title, $final_url );
			if ( is_wp_error( $thumb_id ) ) {
				$this->log( 'info', sprintf( 'Featured image for "%s" could not be downloaded: %s', $title, $thumb_id->get_error_message() ), $post_id );
				$thumb_id = 0;
			} else {
				set_post_thumbnail( $post_id, $thumb_id );
			}
		}

		// Images inside the story (not used in plain-text mode).
		$new_content = $content;
		if ( ! $s['plain_text'] && $s['remove_dup_image'] && $thumb_id ) {
			$new_content = $this->remove_first_image_if_same( $new_content, $image_url );
		}
		if ( ! $s['plain_text'] && $s['inline_images'] ) {
			$new_content = $this->localize_inline_images( $new_content, $post_id, $final_url, $image_url, $thumb_id );
		}

		if ( $s['attribution'] && $s['plain_text'] ) {
			$text         = str_replace( array( '{link}', '{title}' ), array( $link, $title ), wp_strip_all_tags( $s['attribution_text'] ) );
			$new_content .= "\n\n" . self::plain_text_for_post( $text );
		} elseif ( $s['attribution'] ) {
			$source_name = wp_parse_url( $final_url, PHP_URL_HOST );
			$link_html   = sprintf( '<a href="%s" rel="noopener">%s</a>', esc_url( $link ), esc_html( preg_replace( '/^www\./', '', (string) $source_name ) ) );
			$text        = str_replace( '{link}', $link_html, $s['attribution_text'] );
			$text        = str_replace( '{title}', esc_html( $title ), $text );
			$new_content .= "\n\n" . '<p class="rfsi-attribution"><em>' . $text . '</em></p>';
		}

		if ( $new_content !== $content ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => wp_kses_post( $new_content ),
					)
				)
			);
		}

		do_action( 'rfsi_imported_post', $post_id, $link, $item );

		return $post_id;
	}

	private function fetch_page( $url, $s ) {
		$ua       = '' !== trim( $s['user_agent'] ) ? $s['user_agent'] : 'Mozilla/5.0 (compatible; RSS Full Story Importer/' . RFSI_VERSION . '; +' . home_url() . ')';
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 5,
				'user-agent'  => $ua,
				'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = wp_remote_retrieve_response_code( $response );
		if ( 200 !== (int) $code ) {
			return new WP_Error( 'rfsi_http', sprintf( 'The page returned HTTP %d', $code ) );
		}

		$body = wp_remote_retrieve_body( $response );

		// Convert non-UTF-8 pages.
		$type = wp_remote_retrieve_header( $response, 'content-type' );
		if ( preg_match( '/charset=([\w-]+)/i', (string) $type, $m ) || preg_match( '/<meta[^>]+charset=["\']?([\w-]+)/i', $body, $m ) ) {
			$charset = strtoupper( $m[1] );
			if ( 'UTF-8' !== $charset && 'UTF8' !== $charset && function_exists( 'mb_convert_encoding' ) ) {
				$converted = @mb_convert_encoding( $body, 'UTF-8', $charset ); // phpcs:ignore
				if ( $converted ) {
					$body = $converted;
				}
			}
		}

		// Work out the final URL after redirects, for resolving relative links.
		$final = $url;
		if ( isset( $response['http_response'] ) && is_object( $response['http_response'] ) && method_exists( $response['http_response'], 'get_response_object' ) ) {
			$obj = $response['http_response']->get_response_object();
			if ( ! empty( $obj->url ) ) {
				$final = $obj->url;
			}
		}

		return array( 'body' => $body, 'url' => $final );
	}

	/**
	 * Plain text with paragraphs separated by blank lines. WordPress shows each block of text
	 * as a paragraph. Only < > & are encoded so that story text like "a < b" can't be read as a tag.
	 */
	private static function plain_text_for_post( $html ) {
		$text = RFSI_Extractor::html_to_text( $html );

		// Lines that were only link labels on the original page and mean nothing as plain text.
		$drop  = (array) apply_filters( 'rfsi_plain_text_drop_lines', array( 'Box Score', 'Print Friendly Version', 'Share', 'Print' ) );
		$paras = array_filter(
			explode( "\n\n", $text ),
			function ( $p ) use ( $drop ) {
				return ! in_array( trim( $p ), $drop, true );
			}
		);

		return htmlspecialchars( implode( "\n\n", $paras ), ENT_NOQUOTES, 'UTF-8', false );
	}

	private function feed_image( $item ) {
		$enclosures = $item->get_enclosures();
		if ( $enclosures ) {
			foreach ( $enclosures as $enc ) {
				$link = $enc->get_link();
				$type = (string) $enc->get_type();
				if ( $link && ( 0 === strpos( $type, 'image/' ) || preg_match( '/\.(jpe?g|png|gif|webp|avif)(\?|$)/i', $link ) ) ) {
					return $link;
				}
				$thumb = $enc->get_thumbnail();
				if ( $thumb ) {
					return $thumb;
				}
			}
		}
		if ( preg_match( '/<img[^>]+src=["\']([^"\']+)/i', (string) $item->get_content(), $m ) ) {
			return html_entity_decode( $m[1] );
		}
		return '';
	}

	private function load_media_functions() {
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/**
	 * Downloads an image into the Media Library.
	 * Works with CDN URLs that have no file extension (which media_sideload_image() rejects).
	 *
	 * @return int|WP_Error Attachment ID.
	 */
	private function sideload_image( $url, $post_id, $desc, $referer = '' ) {
		// Reuse an image already downloaded from the same URL.
		$existing = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'meta_key'       => '_rfsi_image_source', // phpcs:ignore
				'meta_value'     => $url, // phpcs:ignore
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( $existing ) {
			return (int) $existing[0];
		}

		$tmp = download_url( $url, 30 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$mime = function_exists( 'wp_get_image_mime' ) ? wp_get_image_mime( $tmp ) : false;
		$exts = array(
			'image/jpeg' => 'jpg',
			'image/png'  => 'png',
			'image/gif'  => 'gif',
			'image/webp' => 'webp',
			'image/avif' => 'avif',
		);
		if ( ! $mime || ! isset( $exts[ $mime ] ) ) {
			wp_delete_file( $tmp );
			return new WP_Error( 'rfsi_not_image', 'The file is not a supported image type.' );
		}

		$name = sanitize_file_name( pathinfo( self::real_image_path( $url ), PATHINFO_FILENAME ) );
		if ( '' === $name ) {
			$name = sanitize_title( $desc );
		}
		$name = substr( $name ? $name : 'image', 0, 80 ) . '.' . $exts[ $mime ];

		$file = array( 'name' => $name, 'tmp_name' => $tmp );
		$id   = media_handle_sideload( $file, $post_id, $desc );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}
		update_post_meta( $id, '_rfsi_image_source', $url );
		update_post_meta( $id, '_wp_attachment_image_alt', wp_strip_all_tags( $desc ) );
		return $id;
	}

	/**
	 * Image resizing services (e.g. images.sidearmdev.com/fit?url=...) hide the real image
	 * in a query parameter. Returns the path of the real image.
	 */
	private static function real_image_path( $url ) {
		$query = (string) wp_parse_url( html_entity_decode( $url ), PHP_URL_QUERY );
		if ( $query ) {
			parse_str( $query, $q );
			foreach ( array( 'url', 'image', 'src', 'u' ) as $k ) {
				if ( ! empty( $q[ $k ] ) && is_string( $q[ $k ] ) && preg_match( '#^(https?:)?//|^/#i', $q[ $k ] ) ) {
					return (string) wp_parse_url( $q[ $k ], PHP_URL_PATH );
				}
			}
		}
		return (string) wp_parse_url( $url, PHP_URL_PATH );
	}

	private static function image_key( $url ) {
		$path = self::real_image_path( $url );
		$base = strtolower( pathinfo( $path, PATHINFO_FILENAME ) );
		// Strip WordPress-style size suffixes like -1024x683 and -scaled.
		return preg_replace( '/(-\d+x\d+|-scaled|-e\d+)+$/', '', $base );
	}

	private function remove_first_image_if_same( $html, $featured_url ) {
		if ( ! preg_match( '/<img[^>]+src=["\']([^"\']+)["\'][^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		// Only treat it as the lead image if it comes before most of the text.
		if ( $m[0][1] > 0.3 * strlen( $html ) ) {
			return $html;
		}
		if ( self::image_key( html_entity_decode( $m[1][0] ) ) !== self::image_key( $featured_url ) ) {
			return $html;
		}
		$tag = preg_quote( $m[0][0], '/' );
		// Remove the whole <figure> (with its caption) if the image sits in one.
		$out = preg_replace( '/<figure\b[^>]*>(?:(?!<\/figure>).)*?' . $tag . '.*?<\/figure>/is', '', $html, 1, $count );
		if ( ! $count ) {
			$out = preg_replace( '/' . $tag . '/', '', $html, 1 );
		}
		return $out;
	}

	private function localize_inline_images( $html, $post_id, $base_url, $featured_url, $thumb_id ) {
		if ( ! preg_match_all( '/<img[^>]+src=["\']([^"\']+)["\']/i', $html, $matches ) ) {
			return $html;
		}
		$done = array();
		$max  = (int) apply_filters( 'rfsi_max_inline_images', 15 );
		foreach ( array_unique( $matches[1] ) as $src ) {
			if ( count( $done ) >= $max ) {
				break;
			}
			$abs = RFSI_Extractor::absolute_url( html_entity_decode( $src ), $base_url );
			if ( $thumb_id && self::image_key( $abs ) === self::image_key( $featured_url ) ) {
				$att_id = $thumb_id;
			} else {
				$att_id = $this->sideload_image( $abs, $post_id, get_the_title( $post_id ), $base_url );
			}
			if ( is_wp_error( $att_id ) ) {
				continue; // Leave the original URL in place.
			}
			$new_url = wp_get_attachment_image_url( $att_id, 'large' );
			if ( $new_url ) {
				$html   = str_replace( $src, esc_url( $new_url ), $html );
				$done[] = $att_id;
			}
		}
		return $html;
	}

	private function default_author() {
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 1;
	}

	public function canonical_url( $url, $post ) {
		$s = self::settings();
		if ( $s['canonical'] && $post ) {
			$source = get_post_meta( $post->ID, '_rfsi_source_url', true );
			if ( $source ) {
				return $source;
			}
		}
		return $url;
	}

	/* ------------------------------------------------------------------
	 * Log
	 * ---------------------------------------------------------------- */

	private function log( $level, $message, $post_id = 0 ) {
		$log = get_option( RFSI_LOG_OPTION, array() );
		array_unshift(
			$log,
			array(
				'time'    => time(),
				'level'   => $level,
				'message' => $message,
				'post_id' => (int) $post_id,
			)
		);
		update_option( RFSI_LOG_OPTION, array_slice( $log, 0, 100 ), false );
	}

	/* ------------------------------------------------------------------
	 * Admin screen
	 * ---------------------------------------------------------------- */

	public function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=rss-full-story-importer' ) ) . '">' . esc_html__( 'Settings', 'rss-full-story-importer' ) . '</a>' );
		return $links;
	}

	public function admin_menu() {
		add_options_page(
			__( 'RSS Full Story Importer', 'rss-full-story-importer' ),
			__( 'RSS Story Importer', 'rss-full-story-importer' ),
			'manage_options',
			'rss-full-story-importer',
			array( $this, 'render_page' )
		);
	}

	public function handle_save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'rfsi_save' );

		$in   = isset( $_POST['rfsi'] ) ? wp_unslash( (array) $_POST['rfsi'] ) : array(); // phpcs:ignore
		$def  = self::defaults();
		$rows_from = function ( $key ) use ( $in ) {
			$out = array();
			foreach ( isset( $in[ $key ] ) ? (array) $in[ $key ] : array() as $row ) {
				$u = esc_url_raw( trim( isset( $row['url'] ) ? (string) $row['url'] : '' ) );
				if ( $u ) {
					$out[] = array(
						'url'        => $u,
						'categories' => array_values( array_filter( array_map( 'absint', isset( $row['categories'] ) ? (array) $row['categories'] : array() ) ) ),
					);
				}
			}
			return $out;
		};
		$feeds     = $rows_from( 'feeds' );
		$calendars = $rows_from( 'calendars' );
		foreach ( $calendars as $i => $cal ) {
			$calendars[ $i ]['url'] = RFSI_Calendar::normalize_url( $cal['url'] );
		}
		$schedules = wp_get_schedules();

		$clean = array(
			'feeds'            => $feeds,
			'feed_urls'        => '',
			'selector'         => sanitize_text_field( isset( $in['selector'] ) ? $in['selector'] : '' ),
			'interval'         => isset( $in['interval'], $schedules[ $in['interval'] ] ) ? $in['interval'] : $def['interval'],
			'max_items'        => min( 50, max( 1, absint( isset( $in['max_items'] ) ? $in['max_items'] : 5 ) ) ),
			'post_status'      => isset( $in['post_status'] ) && in_array( $in['post_status'], array( 'draft', 'publish', 'pending', 'private' ), true ) ? $in['post_status'] : 'draft',
			'post_type'        => isset( $in['post_type'] ) && post_type_exists( $in['post_type'] ) ? $in['post_type'] : 'post',
			'category'         => absint( isset( $in['category'] ) ? $in['category'] : 0 ),
			'author'           => absint( isset( $in['author'] ) ? $in['author'] : 0 ),
			'use_feed_date'    => empty( $in['use_feed_date'] ) ? 0 : 1,
			'featured_image'   => empty( $in['featured_image'] ) ? 0 : 1,
			'inline_images'    => empty( $in['inline_images'] ) ? 0 : 1,
			'remove_dup_image' => empty( $in['remove_dup_image'] ) ? 0 : 1,
			'fallback_to_feed' => empty( $in['fallback_to_feed'] ) ? 0 : 1,
			'attribution'      => empty( $in['attribution'] ) ? 0 : 1,
			'attribution_text' => wp_kses_post( isset( $in['attribution_text'] ) ? $in['attribution_text'] : $def['attribution_text'] ),
			'canonical'        => empty( $in['canonical'] ) ? 0 : 1,
			'plain_text'       => empty( $in['plain_text'] ) ? 0 : 1,
			'calendars'        => $calendars,
			'cal_status'       => isset( $in['cal_status'] ) && in_array( $in['cal_status'], array( 'draft', 'publish', 'pending', 'private' ), true ) ? $in['cal_status'] : 'publish',
			'cal_strip_result' => empty( $in['cal_strip_result'] ) ? 0 : 1,
			'cal_venues'       => empty( $in['cal_venues'] ) ? 0 : 1,
			'cal_past_days'    => absint( isset( $in['cal_past_days'] ) ? $in['cal_past_days'] : 0 ),
			'poll_url'         => isset( $in['poll_url'] ) && RFSI_Poll::valid_url( esc_url_raw( trim( $in['poll_url'] ) ) ) ? esc_url_raw( trim( $in['poll_url'] ) ) : RFSI_Poll::DEFAULT_URL,
			'poll_highlight'   => sanitize_text_field( isset( $in['poll_highlight'] ) ? $in['poll_highlight'] : '' ),
			'poll_color'       => sanitize_hex_color( isset( $in['poll_color'] ) ? $in['poll_color'] : '' ) ? sanitize_hex_color( $in['poll_color'] ) : '#861F41',
			'poll_refresh_hours' => min( 168, max( 1, absint( isset( $in['poll_refresh_hours'] ) ? $in['poll_refresh_hours'] : 6 ) ) ),
			'user_agent'       => sanitize_text_field( isset( $in['user_agent'] ) ? $in['user_agent'] : '' ),
		);

		update_option( RFSI_OPTION, $clean );
		self::reschedule();
		RFSI_Poll::get( $clean['poll_url'], true ); // Fetch the poll now so the preview is current.

		$args = array( 'page' => 'rss-full-story-importer', 'rfsi_msg' => 'saved' );
		if ( ! empty( $_POST['rfsi_test_url'] ) ) { // phpcs:ignore
			$args['rfsi_test'] = rawurlencode( esc_url_raw( wp_unslash( $_POST['rfsi_test_url'] ) ) ); // phpcs:ignore
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'options-general.php' ) ) );
		exit;
	}

	public function handle_run_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'rfsi_run_now' );
		$r = $this->run_import();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'     => 'rss-full-story-importer',
					'rfsi_msg' => 'ran',
					'i'        => $r['imported'],
					's'        => $r['skipped'],
					'e'        => $r['errors'],
					'ec'       => $r['events_created'],
					'eu'       => $r['events_updated'],
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	public function handle_clear_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed.' );
		}
		check_admin_referer( 'rfsi_clear_log' );
		delete_option( RFSI_LOG_OPTION );
		delete_option( RFSI_FAIL_OPTION );
		wp_safe_redirect( admin_url( 'options-general.php?page=rss-full-story-importer&rfsi_msg=cleared' ) );
		exit;
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = self::settings();
		$msg  = isset( $_GET['rfsi_msg'] ) ? sanitize_key( $_GET['rfsi_msg'] ) : ''; // phpcs:ignore
		$next = wp_next_scheduled( RFSI_CRON_HOOK );
		$last = get_option( 'rfsi_last_run' );
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'RSS Full Story Importer', 'rss-full-story-importer' ); ?></h1>

			<?php if ( 'saved' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p>Settings saved.</p></div>
			<?php elseif ( 'ran' === $msg ) : ?>
				<div class="notice notice-info is-dismissible"><p>
					<?php
					printf(
						'Import finished: %d stories imported, %d already imported, %d events added, %d events updated, %d errors.',
						absint( $_GET['i'] ?? 0 ), absint( $_GET['s'] ?? 0 ), absint( $_GET['ec'] ?? 0 ), absint( $_GET['eu'] ?? 0 ), absint( $_GET['e'] ?? 0 ) // phpcs:ignore
					);
					?>
				</p></div>
			<?php elseif ( 'cleared' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p>Log cleared. Items that had failed will be retried.</p></div>
			<?php endif; ?>

			<p>
				<strong>Last check:</strong> <?php echo $last ? esc_html( wp_date( $fmt, $last ) ) : '—'; ?>
				&nbsp;|&nbsp;
				<strong>Next check:</strong> <?php echo $next ? esc_html( wp_date( $fmt, $next ) ) : 'not scheduled (add a feed or calendar URL)'; ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="rfsi_save">
				<?php wp_nonce_field( 'rfsi_save' ); ?>

				<h2>Story feeds</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Feeds</th>
						<td>
							<?php $this->render_url_table( 'feeds', $s['feeds'], 'https://example.com/feed/', '+ Add another feed' ); ?>
							<p class="description">Tick every category that feed's stories should go into. If none are ticked, the Default category set below is used.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_interval">Check every</label></th>
						<td>
							<select id="rfsi_interval" name="rfsi[interval]">
								<?php
								$opts = array( 'rfsi_15min' => '15 minutes', 'rfsi_30min' => '30 minutes', 'hourly' => 'Hour', 'twicedaily' => '12 hours', 'daily' => 'Day' );
								foreach ( $opts as $k => $label ) {
									printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['interval'], $k, false ), esc_html( $label ) );
								}
								?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_max_items">Entries to check per run</label></th>
						<td><input id="rfsi_max_items" type="number" min="1" max="50" name="rfsi[max_items]" value="<?php echo esc_attr( $s['max_items'] ); ?>" class="small-text">
							<p class="description">The newest entries in the feed. Ones already imported are skipped.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_selector">Story selector (optional)</label></th>
						<td>
							<input id="rfsi_selector" type="text" name="rfsi[selector]" value="<?php echo esc_attr( $s['selector'] ); ?>" class="regular-text code" placeholder=".entry-content">
							<p class="description">CSS selector for the element that holds the story on the source site, e.g. <code>.entry-content</code>, <code>#article-body</code>, <code>div.story p</code>. Leave blank to detect it automatically. Use the test below to check.</p>
						</td>
					</tr>
				</table>

				<h2>New posts</h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="rfsi_post_status">Status</label></th>
						<td>
							<select id="rfsi_post_status" name="rfsi[post_status]">
								<?php
								foreach ( array( 'draft' => 'Draft (review before publishing)', 'pending' => 'Pending review', 'publish' => 'Published', 'private' => 'Private' ) as $k => $label ) {
									printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['post_status'], $k, false ), esc_html( $label ) );
								}
								?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_post_type">Post type</label></th>
						<td>
							<select id="rfsi_post_type" name="rfsi[post_type]">
								<?php
								foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
									if ( 'attachment' === $pt->name ) {
										continue;
									}
									printf( '<option value="%s" %s>%s</option>', esc_attr( $pt->name ), selected( $s['post_type'], $pt->name, false ), esc_html( $pt->labels->singular_name ) );
								}
								?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_category">Default category</label></th>
						<td>
							<?php
							wp_dropdown_categories(
								array(
									'name'             => 'rfsi[category]',
									'id'               => 'rfsi_category',
									'selected'         => $s['category'],
									'show_option_none' => '— Default —',
									'option_none_value' => 0,
									'hide_empty'       => 0,
									'hierarchical'     => 1,
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_author">Author</label></th>
						<td>
							<?php
							wp_dropdown_users(
								array(
									'name'             => 'rfsi[author]',
									'id'               => 'rfsi_author',
									'selected'         => $s['author'],
									'show_option_none' => '— First administrator —',
									'option_none_value' => 0,
									'capability'       => array( 'edit_posts' ),
								)
							);
							?>
						</td>
					</tr>
					<tr>
						<th scope="row">Options</th>
						<td>
							<?php
							$checks = array(
								'plain_text'       => 'Import the story as plain text only (no HTML, links or images inside the story; the featured image is still added)',
								'use_feed_date'    => 'Use the original publish date from the feed',
								'featured_image'   => 'Download the story\'s main image and set it as the featured image',
								'inline_images'    => 'Download images inside the story to the Media Library (instead of linking to the other site)',
								'remove_dup_image' => 'Remove the lead image from the story text when it\'s the same as the featured image (avoids showing it twice)',
								'fallback_to_feed' => 'If the full story can\'t be fetched, use whatever text the feed provides',
								'canonical'        => 'Point the canonical URL at the original story (recommended for SEO with republished content)',
							);
							foreach ( $checks as $k => $label ) {
								printf(
									'<label><input type="checkbox" name="rfsi[%1$s]" value="1" %2$s> %3$s</label><br>',
									esc_attr( $k ),
									checked( $s[ $k ], 1, false ),
									esc_html( $label )
								);
							}
							?>
						</td>
					</tr>
					<tr>
						<th scope="row">Credit line</th>
						<td>
							<label><input type="checkbox" name="rfsi[attribution]" value="1" <?php checked( $s['attribution'], 1 ); ?>> Add a credit line linking to the original</label><br>
							<input type="text" name="rfsi[attribution_text]" value="<?php echo esc_attr( $s['attribution_text'] ); ?>" class="large-text">
							<p class="description"><code>{link}</code> becomes a link to the original story; <code>{title}</code> becomes its title.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_ua">User agent (advanced)</label></th>
						<td><input id="rfsi_ua" type="text" name="rfsi[user_agent]" value="<?php echo esc_attr( $s['user_agent'] ); ?>" class="large-text code" placeholder="Leave blank for the default"></td>
					</tr>
				</table>

				<h2>Event calendar feeds</h2>
				<?php if ( ! RFSI_Calendar::tec_active() ) : ?>
					<div class="notice notice-warning inline"><p>Install and activate <strong>The Events Calendar</strong> (the free version is fine) to use calendar feeds.</p></div>
				<?php endif; ?>
				<p>Adds games and other events from calendar (.ics) feeds to The Events Calendar, and keeps them updated when times, locations or results change.
					For EKU sports use <code>https://ekusports.com/calendar.ashx/calendar.ics?sport_id=2</code> &mdash; change the number for the sport (1 men's basketball, 2 baseball, 3 women's basketball, 6 football, 10 softball, 19 volleyball, 20 soccer). It follows the current season automatically.</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">Calendar feeds</th>
						<td>
							<?php $this->render_url_table( 'calendars', $s['calendars'], 'https://example.com/calendar.ics', '+ Add another calendar' ); ?>
							<p class="description">Tick the event categories for each calendar (create them under Events &rarr; Event Categories).</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_cal_status">New events are</label></th>
						<td>
							<select id="rfsi_cal_status" name="rfsi[cal_status]">
								<?php
								foreach ( array( 'publish' => 'Published', 'draft' => 'Draft (review before publishing)', 'pending' => 'Pending review', 'private' => 'Private' ) as $k => $label ) {
									printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['cal_status'], $k, false ), esc_html( $label ) );
								}
								?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_cal_past_days">Skip past events</label></th>
						<td>
							Skip events that ended more than <input id="rfsi_cal_past_days" type="number" min="0" name="rfsi[cal_past_days]" value="<?php echo esc_attr( $s['cal_past_days'] ); ?>" class="small-text"> days ago
							<p class="description">0 imports the whole season, including games already played.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Options</th>
						<td>
							<label><input type="checkbox" name="rfsi[cal_strip_result]" value="1" <?php checked( $s['cal_strip_result'], 1 ); ?>> Remove the win/loss tag from event titles (e.g. "[W] Baseball at Bellarmine" becomes "Baseball at Bellarmine"; the score still shows in the event description)</label><br>
							<label><input type="checkbox" name="rfsi[cal_venues]" value="1" <?php checked( $s['cal_venues'], 1 ); ?>> Create a venue from each event's location (e.g. "Louisville, Ky.")</label>
						</td>
					</tr>
				</table>

				<h2>Poll shortcode</h2>
				<p>Put <code>[fcs_poll]</code> on any page, post or text widget to show the poll below. It refreshes automatically.
					Options: <code>[fcs_poll title="FCS Coaches Poll" limit="10" show_others="no" show_dropped="no" show_movement="no" show_source="no"]</code>.
					For another NCAA.com poll use <code>[ncaa_poll url="https://www.ncaa.com/rankings/football/fbs/associated-press"]</code>.</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="rfsi_poll_url">Poll page</label></th>
						<td><input id="rfsi_poll_url" type="url" name="rfsi[poll_url]" value="<?php echo esc_attr( $s['poll_url'] ); ?>" class="large-text code">
							<p class="description">Any rankings page on ncaa.com.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_poll_highlight">Highlight</label></th>
						<td><input id="rfsi_poll_highlight" type="text" name="rfsi[poll_highlight]" value="<?php echo esc_attr( $s['poll_highlight'] ); ?>" class="regular-text">
							<input type="color" name="rfsi[poll_color]" value="<?php echo esc_attr( $s['poll_color'] ); ?>" title="Highlight color">
							<p class="description">School names to highlight, separated by commas, written the way NCAA.com writes them. Leave blank for no highlight.</p></td>
					</tr>
					<tr>
						<th scope="row"><label for="rfsi_poll_refresh">Check for a new poll every</label></th>
						<td><input id="rfsi_poll_refresh" type="number" min="1" max="168" name="rfsi[poll_refresh_hours]" value="<?php echo esc_attr( $s['poll_refresh_hours'] ); ?>" class="small-text"> hours</td>
					</tr>
				</table>
				<details style="max-width:700px;margin-bottom:1.5em"><summary><strong>Preview</strong> (saving the settings fetches the latest poll)</summary>
					<div style="background:#fff;border:1px solid #dcdcde;padding:1em;margin-top:.5em"><?php echo do_shortcode( '[fcs_poll]' ); // phpcs:ignore ?></div>
					<?php
					$pstore = get_option( RFSI_Poll::STORE_PREFIX . md5( $s['poll_url'] ), array() );
					if ( ! empty( $pstore['fetched'] ) ) {
						echo '<p class="description">Last fetched ' . esc_html( wp_date( $fmt, $pstore['fetched'] ) ) . ( ! empty( $pstore['error'] ) ? ' &mdash; last attempt failed: ' . esc_html( $pstore['error'] ) : '' ) . '</p>';
					}
					?>
				</details>

				<h2>Test a story</h2>
				<p>Paste the link to one story from the feed to preview what would be imported, using the settings above. Nothing is saved as a post.</p>
				<p>
					<input type="url" name="rfsi_test_url" class="large-text code" placeholder="https://example.com/some-story/" value="<?php echo isset( $_GET['rfsi_test'] ) ? esc_attr( wp_unslash( $_GET['rfsi_test'] ) ) : ''; // phpcs:ignore ?>">
				</p>

				<?php submit_button( 'Save settings (and run test if a link is entered)' ); ?>
			</form>

			<?php
			if ( ! empty( $_GET['rfsi_test'] ) ) { // phpcs:ignore
				$this->render_test( esc_url_raw( wp_unslash( $_GET['rfsi_test'] ) ), $s ); // phpcs:ignore
			}
			?>

			<h2>Import now</h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="rfsi_run_now">
				<?php wp_nonce_field( 'rfsi_run_now' ); ?>
				<?php submit_button( 'Check the feed now', 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="rfsi_clear_log">
				<?php wp_nonce_field( 'rfsi_clear_log' ); ?>
				<?php submit_button( 'Clear log and retry failed items', 'link', 'submit', false ); ?>
			</form>

			<h2>Recent activity</h2>
			<?php $this->render_log(); ?>
		</div>
		<?php
	}

	/** A table of URL + category checklist rows, with add/remove buttons. $key is 'feeds' or 'calendars'. */
	private function render_url_table( $key, $rows, $placeholder, $add_label ) {
		$rows = $rows ? array_values( $rows ) : array( array( 'url' => '', 'categories' => array() ) );
		$id   = 'rfsi-' . $key;
		?>
		<table class="widefat striped" id="<?php echo esc_attr( $id ); ?>" style="max-width:900px">
			<thead><tr><th>URL</th><th style="width:280px">Categories</th><th style="width:70px"></th></tr></thead>
			<tbody>
				<?php
				foreach ( $rows as $i => $row ) {
					$this->feed_row( $key, $i, $row['url'], $row['categories'], $placeholder );
				}
				?>
			</tbody>
		</table>
		<p><button type="button" class="button" id="<?php echo esc_attr( $id ); ?>-add"><?php echo esc_html( $add_label ); ?></button></p>
		<template id="<?php echo esc_attr( $id ); ?>-template"><?php $this->feed_row( $key, '__i__', '', array(), $placeholder ); ?></template>
		<script>
		( function () {
			var id = <?php echo wp_json_encode( $id ); ?>;
			var body = document.querySelector( '#' + id + ' tbody' );
			var next = <?php echo (int) count( $rows ); ?>;
			document.getElementById( id + '-add' ).addEventListener( 'click', function () {
				var html = document.getElementById( id + '-template' ).innerHTML.replace( /__i__/g, next++ );
				body.insertAdjacentHTML( 'beforeend', html );
			} );
			body.addEventListener( 'click', function ( e ) {
				if ( e.target.classList.contains( 'rfsi-remove-feed' ) ) {
					var row = e.target.closest( 'tr' );
					if ( body.rows.length > 1 ) {
						row.remove();
					} else {
						row.querySelector( 'input[type=url]' ).value = '';
						row.querySelectorAll( 'input[type=checkbox]' ).forEach( function ( c ) { c.checked = false; } );
					}
				}
			} );
		} )();
		</script>
		<?php
	}

	/** One row: URL plus a scrollable checklist of categories (post categories or event categories). */
	private function feed_row( $key, $index, $url, $selected, $placeholder ) {
		static $cache = array();
		$taxonomy = 'calendars' === $key ? 'tribe_events_cat' : 'category';
		if ( ! isset( $cache[ $taxonomy ] ) ) {
			$cache[ $taxonomy ] = $this->categories_in_order( $taxonomy );
		}
		$cats     = $cache[ $taxonomy ];
		$selected = array_map( 'intval', (array) $selected );
		$base     = 'rfsi[' . $key . '][' . $index . ']';

		$boxes = '';
		foreach ( $cats as $c ) {
			$boxes .= sprintf(
				'<label style="display:block;padding-left:%1$dpx"><input type="checkbox" name="%2$s[categories][]" value="%3$d" %4$s> %5$s</label>',
				4 + 16 * $c['depth'],
				esc_attr( $base ),
				$c['id'],
				in_array( $c['id'], $selected, true ) ? 'checked' : '',
				esc_html( $c['name'] )
			);
		}
		if ( '' === $boxes ) {
			$boxes = 'tribe_events_cat' === $taxonomy
				? '<em>No event categories yet. Add some under Events &rarr; Event Categories.</em>'
				: '<em>No categories yet. Add some under Posts &rarr; Categories.</em>';
		}

		printf(
			'<tr><td><input type="url" name="%1$s[url]" value="%2$s" class="large-text code" placeholder="%4$s"></td><td><div style="max-height:140px;overflow:auto;border:1px solid #dcdcde;background:#fff;padding:4px">%3$s</div></td><td><button type="button" class="button-link button-link-delete rfsi-remove-feed">Remove</button></td></tr>',
			esc_attr( $base ),
			esc_attr( $url ),
			$boxes, // phpcs:ignore -- escaped above.
			esc_attr( $placeholder )
		);
	}

	/** All categories, parents followed by their children, with nesting depth. */
	private function categories_in_order( $taxonomy = 'category' ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_terms( array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'name' ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$by_parent = array();
		foreach ( $terms as $t ) {
			$by_parent[ (int) $t->parent ][] = $t;
		}
		$out  = array();
		$walk = function ( $parent, $depth ) use ( &$walk, &$out, $by_parent ) {
			if ( empty( $by_parent[ $parent ] ) ) {
				return;
			}
			foreach ( $by_parent[ $parent ] as $t ) {
				$out[] = array( 'id' => (int) $t->term_id, 'name' => $t->name, 'depth' => $depth );
				$walk( (int) $t->term_id, $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return $out;
	}

	private function render_test( $url, $s ) {
		echo '<div class="card" style="max-width:none;margin:1em 0">';
		echo '<h2>Preview: ' . esc_html( $url ) . '</h2>';
		$page = $this->fetch_page( $url, $s );
		if ( is_wp_error( $page ) ) {
			echo '<p style="color:#b32d2e">Could not load the page: ' . esc_html( $page->get_error_message() ) . '</p></div>';
			return;
		}
		$x     = RFSI_Extractor::extract( $page['body'], $page['url'], $s['selector'] );
		$words = str_word_count( wp_strip_all_tags( $x['content'] ) );

		echo '<p><strong>Title:</strong> ' . esc_html( $x['title'] ) . '</p>';
		echo '<p><strong>Story found with:</strong> ' . ( $x['found_with'] ? '<code>' . esc_html( $x['found_with'] ) . '</code>' : '<span style="color:#b32d2e">nothing found — try a selector</span>' ) . ' &nbsp; <strong>Words:</strong> ' . (int) $words . '</p>';
		if ( $x['image'] ) {
			echo '<p><strong>Featured image:</strong><br><img src="' . esc_url( $x['image'] ) . '" style="max-width:320px;height:auto" alt=""></p>';
		} else {
			echo '<p><strong>Featured image:</strong> none found on the page (the feed\'s image will be used if it has one)</p>';
		}
		echo '<details open><summary><strong>Story text</strong></summary><div style="max-height:500px;overflow:auto;border:1px solid #dcdcde;padding:1em;background:#fff">';
		if ( $s['plain_text'] ) {
			echo '<div style="white-space:pre-wrap">' . esc_html( RFSI_Extractor::html_to_text( $x['content'] ) ) . '</div>';
		} else {
			echo wp_kses_post( $x['content'] );
		}
		echo '</div></details></div>';
	}

	private function render_log() {
		$log = get_option( RFSI_LOG_OPTION, array() );
		if ( ! $log ) {
			echo '<p>Nothing yet.</p>';
			return;
		}
		$colors = array( 'success' => '#00a32a', 'error' => '#b32d2e', 'info' => '#646970' );
		$fmt    = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		echo '<table class="widefat striped"><thead><tr><th style="width:170px">Time</th><th style="width:70px">Result</th><th>Details</th></tr></thead><tbody>';
		foreach ( array_slice( $log, 0, 50 ) as $row ) {
			$link = '';
			if ( $row['post_id'] && get_post( $row['post_id'] ) ) {
				$link = ' — <a href="' . esc_url( get_edit_post_link( $row['post_id'] ) ) . '">edit</a>';
			}
			printf(
				'<tr><td>%s</td><td style="color:%s">%s</td><td>%s%s</td></tr>',
				esc_html( wp_date( $fmt, $row['time'] ) ),
				esc_attr( isset( $colors[ $row['level'] ] ) ? $colors[ $row['level'] ] : '#000' ),
				esc_html( $row['level'] ),
				esc_html( $row['message'] ),
				$link // phpcs:ignore -- escaped above.
			);
		}
		echo '</tbody></table>';
	}
}

register_activation_hook( __FILE__, array( 'RSS_Full_Story_Importer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'RSS_Full_Story_Importer', 'deactivate' ) );
RSS_Full_Story_Importer::instance();
RFSI_Updater::init( __FILE__ );
