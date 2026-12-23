<?php
/**
 * Imports iCalendar (.ics) feeds into The Events Calendar (free version) using its ORM API.
 * Events are matched by the feed's UID, so later runs update times, results and
 * locations instead of creating duplicates.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFSI_Calendar {

	const META_UID  = '_rfsi_ical_uid';
	const META_HASH = '_rfsi_ical_hash';
	const META_FEED = '_rfsi_ical_feed';

	/** @var callable */
	private $log;

	/** @var array */
	private $s;

	public function __construct( array $settings, callable $log ) {
		$this->s   = $settings;
		$this->log = $log;
	}

	/**
	 * Sidearm sites (ekusports.com and most college athletics sites) also offer schedules as a
	 * plain-text printout: /services/schedule_txt.ashx?schedule=351. Turn that, or a calendar
	 * link with extra parameters, into the matching calendar feed address.
	 */
	public static function normalize_url( $url ) {
		$parts = wp_parse_url( trim( $url ) );
		if ( empty( $parts['host'] ) || empty( $parts['path'] ) ) {
			return $url;
		}
		parse_str( isset( $parts['query'] ) ? $parts['query'] : '', $q );
		$scheme = isset( $parts['scheme'] ) ? $parts['scheme'] : 'https';
		if ( preg_match( '#/services/schedule_(txt|xml|xml_2|ics)\.as[hp]x$#i', $parts['path'] ) && ! empty( $q['schedule'] ) ) {
			return $scheme . '://' . $parts['host'] . '/calendar.ashx/calendar.ics?schedule_id=' . absint( $q['schedule'] );
		}
		return $url;
	}

	/** Plain one-line text from a feed field that may contain HTML (e.g. "<strong>EXHIBITION</strong>"). */
	private static function clean_text( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/[ \t]+/', ' ', $text ) );
	}

	public static function tec_active() {
		return function_exists( 'tribe_events' ) && post_type_exists( 'tribe_events' );
	}

	/**
	 * @param string $url        .ics feed URL.
	 * @param int[]  $categories Event category term IDs.
	 * @param array  $summary    Counts, updated by reference.
	 */
	public function import( $url, array $categories, array &$summary ) {
		$url = self::normalize_url( $url );
		if ( ! self::tec_active() ) {
			$this->log( 'error', 'The Events Calendar plugin is not active, so calendar feeds were skipped.' );
			$summary['errors']++;
			return;
		}

		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'    => 30,
				'user-agent' => 'Mozilla/5.0 (compatible; RSS Full Story Importer/' . RFSI_VERSION . ')',
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$why = is_wp_error( $response ) ? $response->get_error_message() : 'HTTP ' . wp_remote_retrieve_response_code( $response );
			$this->log( 'error', sprintf( 'Could not read calendar %s: %s', $url, $why ) );
			$summary['errors']++;
			return;
		}
		$body = wp_remote_retrieve_body( $response );
		if ( false === strpos( $body, 'BEGIN:VCALENDAR' ) ) {
			$this->log( 'error', sprintf( '%s is not a calendar (.ics) feed.', $url ) );
			$summary['errors']++;
			return;
		}

		$tz     = wp_timezone();
		$events = RFSI_ICS::parse( $body, $tz );
		$cutoff = (int) $this->s['cal_past_days'] > 0 ? time() - (int) $this->s['cal_past_days'] * DAY_IN_SECONDS : 0;

		$created = 0;
		$updated = 0;
		foreach ( $events as $ev ) {
			if ( $cutoff && $ev['end'] < $cutoff ) {
				continue;
			}
			$result = $this->save_event( $ev, $categories, $url, $tz );
			if ( is_wp_error( $result ) ) {
				$this->log( 'error', sprintf( 'Event "%s": %s', $ev['summary'], $result->get_error_message() ) );
				$summary['errors']++;
			} elseif ( 'created' === $result ) {
				$created++;
			} elseif ( 'updated' === $result ) {
				$updated++;
			}
		}

		$summary['events_created'] += $created;
		$summary['events_updated'] += $updated;
		if ( $created || $updated ) {
			$this->log( 'success', sprintf( 'Calendar %s: %d events added, %d updated.', $url, $created, $updated ) );
		}
	}

	/** @return string|WP_Error 'created', 'updated' or 'unchanged'. */
	private function save_event( array $ev, array $categories, $feed_url, DateTimeZone $tz ) {
		$ev['summary'] = self::clean_text( $ev['summary'] );
		$ev['location'] = self::clean_text( $ev['location'] );
		$title          = $ev['summary'];
		if ( $this->s['cal_strip_result'] ) {
			// Sidearm puts the result first, e.g. "[W] Baseball at Bellarmine".
			$title = preg_replace( '/^\s*\[[A-Za-z]{1,3}\]\s*/', '', $title );
		}
		if ( 'CANCELLED' === $ev['status'] ) {
			$title = 'Canceled: ' . $title;
		}
		if ( '' === $title ) {
			$title = 'Event';
		}

		$args = array(
			'title'    => $title,
			'content'  => $this->description_html( $ev ),
			'timezone' => wp_timezone_string(),
			'all_day'  => (bool) $ev['all_day'],
			'url'      => $ev['url'],
		);
		if ( $ev['all_day'] ) {
			$args['start_date'] = $ev['start_date'] . ' 00:00:00';
			$args['end_date']   = $ev['end_date'] . ' 23:59:59';
		} else {
			$args['start_date'] = wp_date( 'Y-m-d H:i:s', $ev['start'], $tz );
			$args['end_date']   = wp_date( 'Y-m-d H:i:s', $ev['end'], $tz );
		}

		$hash = md5( wp_json_encode( array( $args, $ev['location'], $categories, (bool) $this->s['cal_venues'] ) ) );

		$existing = get_posts(
			array(
				'post_type'        => 'tribe_events',
				'post_status'      => array_keys( get_post_stati() ),
				'meta_key'         => self::META_UID, // phpcs:ignore
				'meta_value'       => $ev['uid'], // phpcs:ignore
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'suppress_filters' => true,
				'tribe_suppress_query_filters' => true,
			)
		);

		if ( $existing ) {
			$id = (int) $existing[0];
			if ( 'trash' === get_post_status( $id ) ) {
				return 'unchanged'; // You deleted it; don't bring it back.
			}
			if ( get_post_meta( $id, self::META_HASH, true ) === $hash ) {
				return 'unchanged';
			}
			if ( $this->s['cal_venues'] && '' !== $ev['location'] ) {
				$venue = $this->venue_id( $ev['location'] );
				if ( $venue ) {
					$args['venue'] = $venue;
				}
			}
			$ok = tribe_events()->where( 'id', $id )->set_args( $args )->save();
			if ( false === $ok ) {
				return new WP_Error( 'rfsi_event_update', 'The Events Calendar could not update the event.' );
			}
			$this->set_categories( $id, $categories );
			update_post_meta( $id, self::META_HASH, $hash );
			return 'updated';
		}

		$args['status'] = in_array( $this->s['cal_status'], array( 'publish', 'draft', 'pending', 'private' ), true ) ? $this->s['cal_status'] : 'publish';
		if ( $this->s['cal_venues'] && '' !== $ev['location'] ) {
			$venue = $this->venue_id( $ev['location'] );
			if ( $venue ) {
				$args['venue'] = $venue;
			}
		}

		$post = tribe_events()->set_args( $args )->create();
		if ( ! $post || empty( $post->ID ) ) {
			return new WP_Error( 'rfsi_event_create', 'The Events Calendar could not create the event.' );
		}
		$this->set_categories( $post->ID, $categories );
		update_post_meta( $post->ID, self::META_UID, $ev['uid'] );
		update_post_meta( $post->ID, self::META_FEED, $feed_url );
		update_post_meta( $post->ID, self::META_HASH, $hash );
		return 'created';
	}

	private function set_categories( $id, array $categories ) {
		if ( $categories && taxonomy_exists( 'tribe_events_cat' ) ) {
			wp_set_object_terms( $id, array_map( 'intval', $categories ), 'tribe_events_cat', false );
		}
	}

	/** Event text: the feed's description, minus a repeated title, with links made clickable. */
	private function description_html( array $ev ) {
		$lines = array_values( array_filter( array_map( array( __CLASS__, 'clean_text' ), explode( "\n", $ev['description'] ) ), 'strlen' ) );
		if ( $lines && $lines[0] === $ev['summary'] ) {
			array_shift( $lines );
		}
		$html = array();
		foreach ( $lines as $line ) {
			// A bare score line like "W 9-4" reads better labelled.
			if ( preg_match( '/^[WLT] \d+-\d+/', $line ) ) {
				$line = 'Result: ' . $line;
			}
			$html[] = '<p>' . make_clickable( esc_html( $line ) ) . '</p>';
		}
		return implode( "\n", $html );
	}

	/** Finds or creates a venue named after the event's location, e.g. "Louisville, Ky.". */
	private function venue_id( $location ) {
		static $cache = array();
		if ( isset( $cache[ $location ] ) ) {
			return $cache[ $location ];
		}
		$found = get_posts(
			array(
				'post_type'      => 'tribe_venue',
				'post_status'    => 'publish',
				'title'          => $location,
				'fields'         => 'ids',
				'posts_per_page' => 1,
			)
		);
		if ( $found ) {
			return $cache[ $location ] = (int) $found[0];
		}

		$parts = array_map( 'trim', explode( ',', $location ) );
		$vargs = array(
			'venue'  => $location,
			'status' => 'publish',
		);
		if ( 2 === count( $parts ) ) {
			$vargs['city']     = $parts[0];
			$vargs['province'] = $parts[1];
		}
		$id = 0;
		if ( function_exists( 'tribe_venues' ) ) {
			$venue = tribe_venues()->set_args( $vargs )->create();
			$id    = $venue && ! empty( $venue->ID ) ? (int) $venue->ID : 0;
		}
		if ( ! $id && function_exists( 'tribe_create_venue' ) ) {
			$id = (int) tribe_create_venue( array( 'Venue' => $location, 'post_status' => 'publish' ) );
		}
		return $cache[ $location ] = $id;
	}

	private function log( $level, $message ) {
		call_user_func( $this->log, $level, $message );
	}
}
