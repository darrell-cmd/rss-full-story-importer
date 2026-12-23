<?php
/**
 * Lets WordPress update this plugin from its GitHub releases, the same way it updates
 * plugins from wordpress.org (update notice, "Update now", auto-updates).
 *
 * A new version is published by creating a GitHub release whose tag is the version number
 * (e.g. "v1.6.1") and attaching rss-full-story-importer.zip to it.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RFSI_Updater {

	const REPO      = 'darrell-cmd/rss-full-story-importer';
	const SLUG      = 'rss-full-story-importer';
	const CACHE_KEY = 'rfsi_github_release';

	/** @var string plugin_basename(), e.g. rss-full-story-importer/rss-full-story-importer.php */
	private static $basename;

	public static function init( $plugin_file ) {
		self::$basename = plugin_basename( $plugin_file );
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'check' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'clear_cache' ), 10, 0 );
		add_action( 'load-update-core.php', array( __CLASS__, 'on_check_again' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_links' ), 10, 2 );
	}

	/**
	 * Dashboard > Updates > "Check again" (update-core.php?force-check=1): ask GitHub right away
	 * instead of using the copy saved for up to 6 hours.
	 */
	public static function on_check_again() {
		if ( ! empty( $_GET['force-check'] ) && current_user_can( 'update_plugins' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			self::clear_cache();
		}
	}

	/** Adds "Check for updates" under the plugin on the Plugins screen. */
	public static function row_links( $links, $file ) {
		if ( self::$basename === $file && current_user_can( 'update_plugins' ) ) {
			$links[] = '<a href="' . esc_url( admin_url( 'update-core.php?force-check=1' ) ) . '">' . esc_html__( 'Check for updates', 'rss-full-story-importer' ) . '</a>';
		}
		return $links;
	}

	/** Latest release from GitHub, cached for 6 hours. @return array|null */
	private static function release() {
		$cached = get_site_transient( self::CACHE_KEY );
		if ( is_array( $cached ) ) {
			return $cached ? $cached : null;
		}

		$response = wp_remote_get(
			'https://api.github.com/repos/' . self::REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
				),
			)
		);

		$release = array();
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$json = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $json ) && ! empty( $json['tag_name'] ) && empty( $json['draft'] ) && empty( $json['prerelease'] ) ) {
				$package = '';
				foreach ( isset( $json['assets'] ) ? (array) $json['assets'] : array() as $asset ) {
					if ( isset( $asset['name'], $asset['browser_download_url'] ) && preg_match( '/\.zip$/i', $asset['name'] ) ) {
						$package = $asset['browser_download_url'];
						break;
					}
				}
				$release = array(
					'version'   => ltrim( $json['tag_name'], 'vV' ),
					'package'   => $package ? $package : ( isset( $json['zipball_url'] ) ? $json['zipball_url'] : '' ),
					'url'       => isset( $json['html_url'] ) ? $json['html_url'] : 'https://github.com/' . self::REPO,
					'notes'     => isset( $json['body'] ) ? (string) $json['body'] : '',
					'published' => isset( $json['published_at'] ) ? $json['published_at'] : '',
				);
			}
		}

		// Cache failures too (as an empty array) so a GitHub outage doesn't slow every admin page.
		set_site_transient( self::CACHE_KEY, $release, $release ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $release ? $release : null;
	}

	public static function check( $transient ) {
		if ( ! is_object( $transient ) || empty( $transient->checked ) ) {
			return $transient;
		}
		$release = self::release();
		if ( ! $release || empty( $release['package'] ) ) {
			return $transient;
		}

		$item = (object) array(
			'id'           => 'github.com/' . self::REPO,
			'slug'         => self::SLUG,
			'plugin'       => self::$basename,
			'new_version'  => $release['version'],
			'url'          => $release['url'],
			'package'      => $release['package'],
			'requires_php' => '7.4',
		);

		if ( version_compare( $release['version'], RFSI_VERSION, '>' ) ) {
			$transient->response[ self::$basename ] = $item;
			unset( $transient->no_update[ self::$basename ] );
		} else {
			// Listing it as up to date lets WordPress offer the "Enable auto-updates" link.
			$transient->no_update[ self::$basename ] = $item;
		}
		return $transient;
	}

	/** The "View details" popup on the Plugins screen. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = self::release();
		$notes   = $release && '' !== trim( $release['notes'] ) ? nl2br( esc_html( $release['notes'] ) ) : 'See the release page on GitHub for details.';

		return (object) array(
			'name'          => 'RSS Full Story Importer',
			'slug'          => self::SLUG,
			'version'       => $release ? $release['version'] : RFSI_VERSION,
			'author'        => 'Jordan Web Solutions',
			'homepage'      => 'https://github.com/' . self::REPO,
			'requires'      => '5.8',
			'requires_php'  => '7.4',
			'last_updated'  => $release ? $release['published'] : '',
			'download_link' => $release ? $release['package'] : '',
			'sections'      => array(
				'description' => 'Imports full stories and images from RSS feeds that only publish summaries, imports calendar (.ics) feeds into The Events Calendar, and shows NCAA.com polls with the [fcs_poll] shortcode.',
				'changelog'   => $notes,
			),
		);
	}

	/**
	 * GitHub's automatic source zips unpack to a folder like "darrell-cmd-rss-full-story-importer-1a2b3c".
	 * Rename it so WordPress replaces the existing plugin instead of installing a second copy.
	 */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || self::$basename !== $hook_extra['plugin'] ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
			return $wanted;
		}
		return new WP_Error( 'rfsi_rename', 'Could not prepare the plugin update folder.' );
	}

	public static function clear_cache() {
		delete_site_transient( self::CACHE_KEY );
	}
}
