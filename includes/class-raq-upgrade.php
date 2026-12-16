<?php
/**
 * Version-change housekeeping: purge the site's page cache once per new version.
 *
 * WHY. A full-page cache (WP Rocket, LiteSpeed Cache, ...) keeps serving pages
 * built by the OLD version: old markup, an old `raqData`, and script/style URLs
 * carrying the old `?ver=`, which browsers may hold for days (a 7-day
 * max-age on the site where 1.3.2's bug was found). Auto-updates arrive from
 * GitHub with nobody there to press "Purge All", so the plugin does it itself.
 *
 * WHEN. On the first web request after the code changes version - whether the
 * auto-updater, a one-click update or a zip upload put it there. The stored
 * `raq_version` option (written by the activator since 1.0) is compared with
 * RAQ_VERSION; it is autoloaded, so the check costs one string compare per
 * request. The option is written BEFORE purging, so the purge runs once per
 * version change and never on every request, even if a cache plugin throws.
 *
 * NOT under WP-CLI: LiteSpeed's purge rides the HTTP response header, which a
 * CLI run does not have, so the purge would be silently lost. The first real
 * request after a CLI update does it instead.
 *
 * @package RequestAQuoteForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class RAQ_Upgrade
 */
class RAQ_Upgrade {

	const OPTION     = 'raq_version';
	const LOG_OPTION = 'raq_last_cache_purge';

	/**
	 * Hook registration. Late on `init`, so every cache plugin has loaded its API.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade' ), 99 );
	}

	/**
	 * Run the version-change housekeeping once per version.
	 */
	public static function maybe_upgrade() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return;
		}
		$stored = (string) get_option( self::OPTION, '' );
		if ( RAQ_VERSION === $stored ) {
			return;
		}

		update_option( self::OPTION, RAQ_VERSION );

		$purged = self::purge_page_caches();
		update_option(
			self::LOG_OPTION,
			array(
				'from'   => $stored,
				'to'     => RAQ_VERSION,
				'time'   => time(),
				'purged' => $purged,
			),
			false
		);

		/**
		 * Fires once after the plugin changed version (and the page caches it
		 * knows were purged) - hook a host or CDN purge here.
		 *
		 * @param string $from   Previous version ('' if unknown).
		 * @param string $to     New version.
		 * @param array  $purged The caches purged.
		 */
		do_action( 'raq_version_changed', $stored, RAQ_VERSION, $purged );
	}

	/**
	 * Purge every page cache we know, each only when it is present. A failing
	 * purge is skipped, never fatal.
	 *
	 * @return string[] Names of the caches purged.
	 */
	public static function purge_page_caches() {
		$purgers = array(
			// LiteSpeed Cache: its documented API action.
			'litespeed'      => array(
				static function () {
					return (bool) has_action( 'litespeed_purge_all' );
				},
				static function () {
					do_action( 'litespeed_purge_all' );
				},
			),
			// WP Rocket: the HTML cache, then the minified/combined JS + CSS.
			'wp-rocket'      => array(
				static function () {
					return function_exists( 'rocket_clean_domain' );
				},
				static function () {
					rocket_clean_domain();
					if ( function_exists( 'rocket_clean_minify' ) ) {
						rocket_clean_minify();
					}
				},
			),
			'w3-total-cache' => array(
				static function () {
					return function_exists( 'w3tc_flush_all' );
				},
				static function () {
					w3tc_flush_all();
				},
			),
			'wp-super-cache' => array(
				static function () {
					return function_exists( 'wp_cache_clear_cache' );
				},
				static function () {
					wp_cache_clear_cache();
				},
			),
			'wp-fastest-cache' => array(
				static function () {
					return isset( $GLOBALS['wp_fastest_cache'] ) && is_object( $GLOBALS['wp_fastest_cache'] ) && method_exists( $GLOBALS['wp_fastest_cache'], 'deleteCache' );
				},
				static function () {
					$GLOBALS['wp_fastest_cache']->deleteCache( true );
				},
			),
			'sg-optimizer'   => array(
				static function () {
					return function_exists( 'sg_cachepress_purge_cache' );
				},
				static function () {
					sg_cachepress_purge_cache();
				},
			),
		);

		$purged = array();
		foreach ( $purgers as $name => $purger ) {
			try {
				if ( call_user_func( $purger[0] ) ) {
					call_user_func( $purger[1] );
					$purged[] = $name;
				}
			} catch ( \Throwable $e ) {
				continue;
			}
		}
		return $purged;
	}
}
