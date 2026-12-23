<?php
/**
 * [fcs_poll] / [ncaa_poll] shortcode: shows a poll from NCAA.com, refreshed automatically,
 * with chosen teams highlighted.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFSI_Poll {

	const DEFAULT_URL  = 'https://www.ncaa.com/rankings/football/fcs/afca-fcs-coaches-poll';
	const URLS_OPTION  = 'rfsi_poll_urls';
	const STORE_PREFIX = 'rfsi_poll_';

	public static function init() {
		add_shortcode( 'fcs_poll', array( __CLASS__, 'shortcode' ) );
		add_shortcode( 'ncaa_poll', array( __CLASS__, 'shortcode' ) );
	}

	/* ------------------------------------------------------------------
	 * Data
	 * ---------------------------------------------------------------- */

	/** Allowed sources: NCAA.com rankings pages only. */
	public static function valid_url( $url ) {
		$p = wp_parse_url( $url );
		return ! empty( $p['host'] ) && preg_match( '/(^|\.)ncaa\.com$/i', $p['host'] ) && ! empty( $p['path'] ) && 0 === strpos( $p['path'], '/rankings/' );
	}

	/**
	 * Returns the stored poll for a URL, refreshing it first when it's older than the refresh interval.
	 * If NCAA.com can't be reached, the last good copy is kept.
	 */
	public static function get( $url, $force = false ) {
		$key   = self::STORE_PREFIX . md5( $url );
		$store = get_option( $key, array() );
		$s     = RSS_Full_Story_Importer::settings();
		$every = max( 1, (int) $s['poll_refresh_hours'] ) * HOUR_IN_SECONDS;
		$stale = empty( $store['fetched'] ) || ( time() - $store['fetched'] ) > $every;
		// After a failed attempt, wait 30 minutes before trying again.
		$cooling = ! empty( $store['attempted'] ) && ( time() - $store['attempted'] ) < 30 * MINUTE_IN_SECONDS;

		if ( $force || ( $stale && ! $cooling ) ) {
			if ( ! get_transient( 'rfsi_poll_lock_' . md5( $url ) ) ) {
				set_transient( 'rfsi_poll_lock_' . md5( $url ), 1, MINUTE_IN_SECONDS );
				$fresh = self::fetch( $url );
				if ( is_array( $fresh ) ) {
					$store = array(
						'data'      => $fresh,
						'fetched'   => time(),
						'attempted' => time(),
						'error'     => '',
					);
				} else {
					$store['attempted'] = time();
					$store['error']     = is_wp_error( $fresh ) ? $fresh->get_error_message() : 'Unknown error';
				}
				update_option( $key, $store, false );
				delete_transient( 'rfsi_poll_lock_' . md5( $url ) );
			}
		}

		// Remember which polls are in use so the scheduled check keeps them fresh.
		$urls = get_option( self::URLS_OPTION, array() );
		if ( ! in_array( $url, $urls, true ) ) {
			$urls[] = $url;
			update_option( self::URLS_OPTION, array_slice( $urls, -10 ), false );
		}

		return $store;
	}

	/** Called from the plugin's scheduled run. */
	public static function refresh_all() {
		foreach ( get_option( self::URLS_OPTION, array() ) as $url ) {
			self::get( $url );
		}
	}

	/** @return array|WP_Error */
	private static function fetch( $url ) {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'    => 15,
				'user-agent' => 'Mozilla/5.0 (compatible; RSS Full Story Importer/' . RFSI_VERSION . '; +' . home_url() . ')',
			)
		);
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error( 'rfsi_poll_http', 'NCAA.com returned HTTP ' . $code );
		}
		$data = RFSI_Poll_Parser::parse( wp_remote_retrieve_body( $response ) );
		if ( ! $data ) {
			return new WP_Error( 'rfsi_poll_parse', 'No rankings table was found on the page. NCAA.com may have changed its layout.' );
		}
		return $data;
	}

	/* ------------------------------------------------------------------
	 * Highlighting
	 * ---------------------------------------------------------------- */

	private static function aliases( $list ) {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $list ) ), 'strlen' ) );
	}

	/** True when one of the aliases appears in the school name as whole words. */
	private static function matches( $school, array $aliases ) {
		foreach ( $aliases as $a ) {
			if ( preg_match( '/(^|[^\pL])' . preg_quote( $a, '/' ) . '($|[^\pL])/iu', $school ) ) {
				return true;
			}
		}
		return false;
	}

	/** Wraps highlighted teams in "Others Receiving Votes" / "Dropped Out" lines. */
	private static function highlight_list( $text, array $aliases ) {
		$parts = array_map( 'trim', explode( ';', $text ) );
		foreach ( $parts as $i => $part ) {
			$name        = trim( preg_replace( '/[,(]\s*\d+\)?\s*$/', '', $part ) );
			$parts[ $i ] = $aliases && self::matches( $name, $aliases )
				? '<strong class="rfsi-poll-hl-text">' . esc_html( $part ) . '</strong>'
				: esc_html( $part );
		}
		return implode( '; ', $parts );
	}

	/* ------------------------------------------------------------------
	 * Shortcode
	 * ---------------------------------------------------------------- */

	public static function shortcode( $atts, $content = '', $tag = 'fcs_poll' ) {
		$s    = RSS_Full_Story_Importer::settings();
		$atts = shortcode_atts(
			array(
				'url'             => $s['poll_url'] ? $s['poll_url'] : self::DEFAULT_URL,
				'highlight'       => $s['poll_highlight'],
				'highlight_color' => $s['poll_color'],
				'title'           => '',
				'limit'           => 25,
				'show_others'     => 'yes',
				'show_dropped'    => 'yes',
				'show_movement'   => 'yes',
				'show_source'     => 'yes',
			),
			$atts,
			$tag
		);

		$url = esc_url_raw( $atts['url'] );
		if ( ! self::valid_url( $url ) ) {
			return current_user_can( 'edit_posts' ) ? '<p><em>Poll: the url must be a rankings page on ncaa.com.</em></p>' : '';
		}

		$store = self::get( $url );
		if ( empty( $store['data'] ) ) {
			$msg = '<p class="rfsi-poll-empty">The poll is not available right now.</p>';
			if ( current_user_can( 'edit_posts' ) && ! empty( $store['error'] ) ) {
				$msg .= '<p><em>(Visible to editors only) ' . esc_html( $store['error'] ) . '</em></p>';
			}
			return $msg;
		}

		$d       = $store['data'];
		$yes     = function ( $v ) {
			return in_array( strtolower( (string) $v ), array( 'yes', '1', 'true', 'on' ), true );
		};
		$aliases = self::aliases( $atts['highlight'] );
		$color   = sanitize_hex_color( $atts['highlight_color'] );
		$color   = $color ? $color : '#861F41';
		$title   = '' !== $atts['title'] ? $atts['title'] : $d['title'];
		$limit   = max( 1, (int) $atts['limit'] );
		$movers  = $yes( $atts['show_movement'] );

		ob_start();
		self::styles();
		?>
		<div class="rfsi-poll" style="--rfsi-hl: <?php echo esc_attr( $color ); ?>">
			<?php if ( $title || $d['updated'] ) : ?>
				<div class="rfsi-poll-head">
					<?php if ( $title ) : ?><div class="rfsi-poll-title"><?php echo esc_html( $title ); ?></div><?php endif; ?>
					<?php if ( $d['updated'] ) : ?><div class="rfsi-poll-date"><?php echo esc_html( ucwords( strtolower( $d['updated'] ) ) ); ?></div><?php endif; ?>
				</div>
			<?php endif; ?>
			<table class="rfsi-poll-table">
				<thead>
					<tr>
						<th class="rfsi-poll-rank" scope="col">Rank</th>
						<th scope="col">School</th>
						<th class="rfsi-poll-num" scope="col">Record</th>
						<th class="rfsi-poll-num" scope="col">Points</th>
						<th class="rfsi-poll-num" scope="col">Prev</th>
					</tr>
				</thead>
				<tbody>
					<?php
					foreach ( array_slice( $d['rows'], 0, $limit ) as $row ) :
						$hl   = $aliases && self::matches( $row['school'], $aliases );
						$move = '';
						if ( $movers ) {
							$now  = (int) preg_replace( '/\D/', '', $row['rank'] );
							$prev = preg_replace( '/\D/', '', $row['previous'] );
							if ( '' === $prev ) {
								$move = '<span class="rfsi-poll-move rfsi-poll-new" title="New to the poll">NEW</span>';
							} elseif ( (int) $prev > $now ) {
								$move = '<span class="rfsi-poll-move rfsi-poll-up" title="Up ' . ( (int) $prev - $now ) . '">&#9650;' . ( (int) $prev - $now ) . '</span>';
							} elseif ( (int) $prev < $now ) {
								$move = '<span class="rfsi-poll-move rfsi-poll-down" title="Down ' . ( $now - (int) $prev ) . '">&#9660;' . ( $now - (int) $prev ) . '</span>';
							}
						}
						?>
						<tr<?php echo $hl ? ' class="rfsi-poll-hl"' : ''; ?>>
							<td class="rfsi-poll-rank"><?php echo esc_html( $row['rank'] ); ?></td>
							<td class="rfsi-poll-school">
								<?php echo esc_html( $row['school'] ); ?>
								<?php if ( $row['first_place'] ) : ?><span class="rfsi-poll-fpv" title="First-place votes">(<?php echo (int) $row['first_place']; ?>)</span><?php endif; ?>
								<?php echo $move; // phpcs:ignore -- built above from integers. ?>
							</td>
							<td class="rfsi-poll-num"><?php echo esc_html( $row['record'] ); ?></td>
							<td class="rfsi-poll-num"><?php echo esc_html( $row['points'] ); ?></td>
							<td class="rfsi-poll-num"><?php echo esc_html( $row['previous'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( $yes( $atts['show_others'] ) && $d['others'] ) : ?>
				<p class="rfsi-poll-note"><strong>Others receiving votes:</strong> <?php echo self::highlight_list( $d['others'], $aliases ); // phpcs:ignore -- escaped inside. ?></p>
			<?php endif; ?>
			<?php if ( $yes( $atts['show_dropped'] ) && $d['dropped'] ) : ?>
				<p class="rfsi-poll-note"><strong>Dropped out:</strong> <?php echo self::highlight_list( $d['dropped'], $aliases ); // phpcs:ignore -- escaped inside. ?></p>
			<?php endif; ?>
			<?php if ( $yes( $atts['show_source'] ) ) : ?>
				<p class="rfsi-poll-source">Source: <a href="<?php echo esc_url( $url ); ?>" rel="noopener" target="_blank">NCAA.com</a></p>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/** Minimal styling that inherits the theme's fonts and colors. Printed once per page. */
	private static function styles() {
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		?>
		<style>
			.rfsi-poll{margin:1.5em 0;max-width:100%;overflow-x:auto}
			.rfsi-poll-head{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:baseline;gap:.25em 1em;margin-bottom:.5em}
			.rfsi-poll-title{font-weight:700;font-size:1.15em}
			.rfsi-poll-date{font-size:.85em;opacity:.75}
			.rfsi-poll-table{width:100%;border-collapse:collapse;font-size:.95em}
			.rfsi-poll-table th{text-align:left;font-size:.8em;text-transform:uppercase;letter-spacing:.04em;border-bottom:2px solid currentColor;padding:.45em .6em}
			.rfsi-poll-table td{padding:.45em .6em;border-bottom:1px solid rgba(128,128,128,.25)}
			.rfsi-poll-table .rfsi-poll-num{text-align:right;white-space:nowrap}
			.rfsi-poll-table .rfsi-poll-rank{width:3em;font-weight:700}
			.rfsi-poll-fpv{opacity:.65;font-size:.85em;margin-left:.25em}
			.rfsi-poll-move{font-size:.72em;margin-left:.5em;white-space:nowrap}
			.rfsi-poll-up{color:#1a7f37}.rfsi-poll-down{color:#b42318}.rfsi-poll-new{opacity:.7;letter-spacing:.05em}
			.rfsi-poll-table tr.rfsi-poll-hl td{background:rgba(134,31,65,.12);background:color-mix(in srgb,var(--rfsi-hl) 12%,transparent);font-weight:700}
			.rfsi-poll-table tr.rfsi-poll-hl td:first-child{box-shadow:inset 4px 0 0 var(--rfsi-hl)}
			.rfsi-poll-hl-text{color:var(--rfsi-hl)}
			.rfsi-poll-note{font-size:.9em;margin:.75em 0 0}
			.rfsi-poll-source{font-size:.8em;opacity:.7;margin:.5em 0 0}
		</style>
		<?php
	}
}
