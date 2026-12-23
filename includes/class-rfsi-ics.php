<?php
/**
 * Minimal iCalendar (.ics) reader: returns the VEVENTs in a feed.
 *
 * No WordPress dependencies so it can be tested on its own.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'RFSI_TESTING' ) ) {
	exit;
}

class RFSI_ICS {

	/**
	 * @param string       $ics        Raw .ics text.
	 * @param DateTimeZone $default_tz Used for "floating" times and unknown time zones.
	 * @return array List of events: uid, summary, description, location, url, status,
	 *               start, end (Unix timestamps), all_day (bool), start_date/end_date (Y-m-d, all-day only).
	 */
	public static function parse( $ics, DateTimeZone $default_tz ) {
		// Lines starting with a space or tab continue the previous line.
		$ics   = preg_replace( "/\r?\n[ \t]/", '', (string) $ics );
		$lines = preg_split( "/\r?\n/", $ics );

		$events = array();
		$ev     = null;
		$depth  = 0; // Ignore VALARM etc. nested inside a VEVENT.

		foreach ( $lines as $line ) {
			if ( '' === trim( $line ) ) {
				continue;
			}
			$upper = strtoupper( trim( $line ) );
			if ( 'BEGIN:VEVENT' === $upper ) {
				$ev    = array();
				$depth = 0;
				continue;
			}
			if ( null === $ev ) {
				continue;
			}
			if ( 0 === strpos( $upper, 'BEGIN:' ) ) {
				$depth++;
				continue;
			}
			if ( 'END:VEVENT' === $upper ) {
				$built = self::build( $ev, $default_tz );
				if ( $built ) {
					$events[] = $built;
				}
				$ev = null;
				continue;
			}
			if ( 0 === strpos( $upper, 'END:' ) ) {
				$depth = max( 0, $depth - 1 );
				continue;
			}
			if ( $depth > 0 ) {
				continue;
			}

			if ( ! preg_match( '/^([A-Za-z0-9-]+)((?:;[A-Za-z0-9-]+=(?:"[^"]*"|[^:;"]*))*):(.*)$/s', $line, $m ) ) {
				continue;
			}
			$name   = strtoupper( $m[1] );
			$params = array();
			if ( '' !== $m[2] && preg_match_all( '/;([A-Za-z0-9-]+)=("[^"]*"|[^:;"]*)/', $m[2], $pm, PREG_SET_ORDER ) ) {
				foreach ( $pm as $p ) {
					$params[ strtoupper( $p[1] ) ] = trim( $p[2], '"' );
				}
			}
			if ( ! isset( $ev[ $name ] ) ) {
				$ev[ $name ] = array( 'value' => $m[3], 'params' => $params );
			}
		}
		return $events;
	}

	private static function build( array $ev, DateTimeZone $tz ) {
		if ( empty( $ev['DTSTART'] ) ) {
			return null;
		}
		$start = self::date( $ev['DTSTART'], $tz );
		if ( ! $start ) {
			return null;
		}
		$end = ! empty( $ev['DTEND'] ) ? self::date( $ev['DTEND'], $tz ) : null;
		if ( ! $end && ! empty( $ev['DURATION'] ) ) {
			try {
				$end         = $start;
				$end['dt']   = $start['dt']->add( new DateInterval( ltrim( $ev['DURATION']['value'], '+' ) ) );
				$end['date'] = $end['dt']->format( 'Y-m-d' );
			} catch ( Exception $e ) {
				$end = null;
			}
		}
		if ( ! $end || $end['dt'] < $start['dt'] ) {
			$end       = $start;
			$end['dt'] = $start['all_day'] ? $start['dt']->modify( '+1 day' ) : $start['dt']->modify( '+3 hours' );
		}

		$get = function ( $key ) use ( $ev ) {
			return isset( $ev[ $key ] ) ? self::unescape( $ev[ $key ]['value'] ) : '';
		};

		$summary = trim( $get( 'SUMMARY' ) );
		$uid     = trim( $get( 'UID' ) );
		if ( '' === $uid ) {
			$uid = md5( $summary . '|' . $start['dt']->getTimestamp() );
		}

		$out = array(
			'uid'         => $uid,
			'summary'     => $summary,
			'description' => trim( $get( 'DESCRIPTION' ) ),
			'location'    => trim( $get( 'LOCATION' ) ),
			'url'         => trim( $get( 'URL' ) ),
			'status'      => strtoupper( trim( $get( 'STATUS' ) ) ),
			'all_day'     => $start['all_day'],
			'start'       => $start['dt']->getTimestamp(),
			'end'         => $end['dt']->getTimestamp(),
		);
		if ( $start['all_day'] ) {
			// iCal all-day end dates are exclusive: an event on the 14th ends on the 15th.
			$out['start_date'] = $start['dt']->format( 'Y-m-d' );
			$out['end_date']   = $end['dt']->modify( '-1 day' )->format( 'Y-m-d' );
			if ( $out['end_date'] < $out['start_date'] ) {
				$out['end_date'] = $out['start_date'];
			}
		}
		return $out;
	}

	/** @return array|null { dt: DateTimeImmutable, all_day: bool } */
	private static function date( array $prop, DateTimeZone $default_tz ) {
		$v = trim( $prop['value'] );
		try {
			if ( preg_match( '/^(\d{8})$/', $v ) || ( isset( $prop['params']['VALUE'] ) && 'DATE' === strtoupper( $prop['params']['VALUE'] ) ) ) {
				$dt = DateTimeImmutable::createFromFormat( '!Ymd', substr( $v, 0, 8 ), $default_tz );
				return $dt ? array( 'dt' => $dt, 'all_day' => true ) : null;
			}
			if ( preg_match( '/^(\d{8}T\d{4,6})Z$/i', $v, $m ) ) {
				$dt = DateTimeImmutable::createFromFormat( 'Ymd\THis', str_pad( $m[1], 15, '0' ), new DateTimeZone( 'UTC' ) );
				return $dt ? array( 'dt' => $dt, 'all_day' => false ) : null;
			}
			if ( preg_match( '/^(\d{8}T\d{4,6})$/i', $v, $m ) ) {
				$zone = $default_tz;
				if ( ! empty( $prop['params']['TZID'] ) ) {
					try {
						$zone = new DateTimeZone( $prop['params']['TZID'] );
					} catch ( Exception $e ) {
						$zone = $default_tz; // Unknown or Windows-style zone name.
					}
				}
				$dt = DateTimeImmutable::createFromFormat( 'Ymd\THis', str_pad( $m[1], 15, '0' ), $zone );
				return $dt ? array( 'dt' => $dt, 'all_day' => false ) : null;
			}
		} catch ( Exception $e ) {
			return null;
		}
		return null;
	}

	private static function unescape( $text ) {
		return strtr(
			$text,
			array(
				'\\n'  => "\n",
				'\\N'  => "\n",
				'\\,'  => ',',
				'\\;'  => ';',
				'\\\\' => '\\',
			)
		);
	}
}
