<?php
/**
 * Detects cache purges and reloads the chosen pages in small, paced batches.
 *
 * @package PartnerRankCacheWarmer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Partner_Rank_CW_Warmer {

	const OPT_SETTINGS = 'partner_rank_cw_settings';
	const OPT_RUN      = 'partner_rank_cw_run';
	const OPT_RERUN    = 'partner_rank_cw_rerun'; // Kept apart from the run, which the batch rewrites after every page.
	const HOOK_RUN     = 'partner_rank_cw_run_batch';
	const MAX_URLS     = 50;  // Keeps a run to a few minutes on shared hosting. Filterable.
	const TIME_BUDGET  = 20;  // Seconds of fetching per cron request.
	const GAP_MS       = 800; // Pause between requests, so a small server is not flooded.
	const STALE_AFTER  = 600; // A run that has not moved for 10 minutes is treated as dead.

	/** @var Partner_Rank_CW_Warmer|null */
	private static $instance = null;

	/** @var bool Set once per request, so several purge hooks in one save only queue one run. */
	private $queued_this_request = false;

	/** @var bool */
	private $loopback_pending = false;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( self::HOOK_RUN, array( $this, 'run_batch' ) );
		add_action( 'shutdown', array( $this, 'maybe_loopback' ) );

		// Purges that caching plugins announce themselves.
		foreach ( self::purge_actions() as $action ) {
			add_action( $action, array( $this, 'on_purge_all' ), 99 );
		}
		add_action( 'after_rocket_clean_post', array( $this, 'on_content_change' ) );

		// 20i StackCache announces nothing, so catch its two purge buttons directly.
		add_action( 'wp_ajax_purge-all-cache', array( $this, 'on_stackcache_button' ), 1 );
		add_action( 'admin_init', array( $this, 'on_stackcache_form' ), 1 );
		add_action( 'activated_plugin', array( $this, 'on_plugin_toggle' ), 99 );
		add_action( 'deactivated_plugin', array( $this, 'on_plugin_toggle' ), 99 );

		// WordPress events that make LiteSpeed and WP Rocket purge pages.
		add_action( 'transition_post_status', array( $this, 'on_post_status' ), 99, 3 );
		add_action( 'wp_update_nav_menu', array( $this, 'on_content_change' ), 99 );
		add_action( 'customize_save_after', array( $this, 'on_purge_all' ), 99 );
		add_action( 'switch_theme', array( $this, 'on_purge_all' ), 99 );
		add_action( 'upgrader_process_complete', array( $this, 'on_purge_all' ), 99 );
		add_action( 'elementor/editor/after_save', array( $this, 'on_content_change' ), 99 );
	}

	/* ------------------------------------------------------------------
	 * Settings
	 * ---------------------------------------------------------------- */

	public static function max_urls() {
		return max( 1, (int) apply_filters( 'partner_rank_cw_max_urls', self::MAX_URLS ) );
	}

	public static function defaults() {
		return array(
			'urls'  => array(),
			'auto'  => 1,
			'delay' => 5,
		);
	}

	public static function get_settings() {
		$saved = get_option( self::OPT_SETTINGS, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * Cleans a list of URLs: same site only, no duplicates, capped at MAX_URLS.
	 *
	 * @param string[] $lines Raw lines.
	 * @return array{urls: string[], rejected: string[], dropped: int}
	 */
	public static function clean_urls( $lines ) {
		$urls     = array();
		$rejected = array();
		$dropped  = 0;

		foreach ( (array) $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			// Allow paths such as /services/ as shorthand for this site.
			if ( 0 === strpos( $line, '/' ) && 0 !== strpos( $line, '//' ) ) {
				$line = home_url( $line );
			}
			$url = esc_url_raw( $line, array( 'http', 'https' ) );
			if ( '' === $url || ! self::is_own_url( $url ) ) {
				$rejected[] = $line;
				continue;
			}
			if ( in_array( $url, $urls, true ) ) {
				continue;
			}
			if ( count( $urls ) >= self::max_urls() ) {
				++$dropped;
				continue;
			}
			$urls[] = $url;
		}

		return array(
			'urls'     => $urls,
			'rejected' => $rejected,
			'dropped'  => $dropped,
		);
	}

	public static function is_own_url( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! $host || ! $home ) {
			return false;
		}
		$strip = function ( $h ) {
			return preg_replace( '/^www\./i', '', strtolower( $h ) );
		};
		return $strip( $host ) === $strip( $home );
	}

	/**
	 * Home page plus the live pages linked from the site's menus, as a starting list.
	 * Menus assigned to a theme location are used first, so unused menus left over
	 * from a demo import are ignored. Links to missing or unpublished content are skipped.
	 *
	 * @return string[]
	 */
	public static function suggested_urls() {
		$menu_ids = array_filter( array_map( 'absint', (array) get_nav_menu_locations() ) );
		if ( empty( $menu_ids ) ) {
			$menu_ids = wp_list_pluck( wp_get_nav_menus(), 'term_id' );
		}

		$skip  = self::no_cache_page_ids();
		$lines = array( home_url( '/' ) );
		foreach ( array_unique( $menu_ids ) as $menu_id ) {
			$items = wp_get_nav_menu_items( $menu_id );
			if ( ! $items ) {
				continue;
			}
			foreach ( $items as $item ) {
				$url = self::menu_item_url( $item, $skip );
				if ( $url ) {
					$lines[] = $url;
				}
			}
		}

		// A site with no usable menu still gets its published pages.
		if ( count( $lines ) < 3 ) {
			$pages = get_posts(
				array(
					'post_type'      => 'page',
					'post_status'    => 'publish',
					'posts_per_page' => 25,
					'orderby'        => 'menu_order',
					'order'          => 'ASC',
					'fields'         => 'ids',
				)
			);
			foreach ( $pages as $page_id ) {
				if ( ! in_array( (int) $page_id, $skip, true ) ) {
					$lines[] = get_permalink( $page_id );
				}
			}
		}

		$clean = self::clean_urls( $lines );
		return $clean['urls'];
	}

	/**
	 * The address of one menu item, or '' when it points nowhere useful.
	 *
	 * @param WP_Post $item Menu item.
	 * @param int[]   $skip Page IDs that should never be cached.
	 * @return string
	 */
	private static function menu_item_url( $item, $skip ) {
		if ( ! empty( $item->_invalid ) ) {
			return '';
		}

		if ( 'post_type' === $item->type ) {
			$post_id = (int) $item->object_id;
			if ( in_array( $post_id, $skip, true ) || 'publish' !== get_post_status( $post_id ) ) {
				return '';
			}
			return (string) get_permalink( $post_id );
		}

		$url = strtok( (string) $item->url, '#' );
		if ( ! $url || ! self::is_own_url( $url ) ) {
			return '';
		}

		// Custom links such as /?page_id=123 must point at live content.
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' !== $query ) {
			$post_id = url_to_postid( $url );
			if ( ! $post_id || in_array( $post_id, $skip, true ) || 'publish' !== get_post_status( $post_id ) ) {
				return '';
			}
			return (string) get_permalink( $post_id );
		}

		return $url;
	}

	/**
	 * Basket, checkout and account pages are never cached, so warming them is wasted effort.
	 *
	 * @return int[]
	 */
	private static function no_cache_page_ids() {
		$ids = array();
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $page ) {
				$ids[] = (int) wc_get_page_id( $page );
			}
		}
		return array_values( array_filter( $ids, function ( $id ) {
			return $id > 0;
		} ) );
	}

	public static function activate() {
		if ( false === get_option( self::OPT_SETTINGS, false ) ) {
			$settings         = self::defaults();
			$settings['urls'] = self::suggested_urls();
			add_option( self::OPT_SETTINGS, $settings, '', false );
		}
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK_RUN );
		delete_option( self::OPT_RERUN );
		$run = get_option( self::OPT_RUN );
		if ( is_array( $run ) && 'running' === $run['status'] ) {
			$run['status']   = 'stopped';
			$run['finished'] = time();
			update_option( self::OPT_RUN, $run, false );
		}
	}

	/* ------------------------------------------------------------------
	 * Purge detection
	 * ---------------------------------------------------------------- */

	/**
	 * Actions fired by caching plugins after a full purge. Each was checked in that
	 * plugin's own code. Add a host's or plugin's own action with the filter.
	 *
	 * @return string[]
	 */
	public static function purge_actions() {
		$actions = array(
			'litespeed_purged_all',                 // LiteSpeed Cache.
			'after_rocket_clean_domain',            // WP Rocket.
			'w3tc_flush_all',                       // W3 Total Cache.
			'wp_cache_cleared',                     // WP Super Cache.
			'wpfc_delete_cache',                    // WP Fastest Cache.
			'siteground_optimizer_flush_cache',     // SiteGround Speed Optimizer.
			'wpo_cache_flush',                      // WP-Optimize.
			'wphb_clear_page_cache',                // Hummingbird.
			'breeze_clear_all_cache',               // Breeze.
			'cache_enabler_complete_cache_cleared', // Cache Enabler.
			'autoptimize_action_cachepurged',       // Autoptimize.
		);
		return array_unique( array_filter( (array) apply_filters( 'partner_rank_cw_purge_actions', $actions ), 'is_string' ) );
	}

	/**
	 * StackCache's admin bar link: admin-ajax.php?action=purge-all-cache.
	 * Runs before StackCache's own handler, which purges and then exits.
	 */
	public function on_stackcache_button() {
		if ( class_exists( 'WPStackCache' ) && current_user_can( 'edit_posts' ) ) {
			$this->queue( 'cache purged' );
		}
	}

	/**
	 * StackCache's "Purge all" button on its settings screen posts stack-cache-purge-all.
	 * Only its presence is checked; no value is read or stored.
	 */
	public function on_stackcache_form() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- StackCache's own form; we only schedule a warm-up.
		if ( isset( $_POST['stack-cache-purge-all'] ) && class_exists( 'WPStackCache' ) && current_user_can( 'edit_posts' ) ) {
			$this->queue( 'cache purged' );
		}
	}

	/**
	 * Most page caches, StackCache included, purge everything when a plugin is switched on or off.
	 *
	 * @param string $plugin Plugin basename.
	 */
	public function on_plugin_toggle( $plugin ) {
		if ( plugin_basename( PARTNER_RANK_CW_FILE ) !== $plugin ) {
			$this->queue( 'cache purged' );
		}
	}

	public function on_purge_all() {
		$this->queue( 'cache purged' );
	}

	public function on_content_change() {
		$this->queue( 'content updated' );
	}

	/**
	 * Only published content changes the cached front end.
	 */
	public function on_post_status( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		if ( ! $post instanceof WP_Post || wp_is_post_revision( $post ) || wp_is_post_autosave( $post ) ) {
			return;
		}
		if ( 'nav_menu_item' === $post->post_type || ! is_post_type_viewable( $post->post_type ) ) {
			return;
		}
		$this->queue( 'content updated' );
	}

	/**
	 * Queues a warm-up. Automatic triggers respect the on/off setting; manual runs always go.
	 *
	 * @param string $reason Why the run started, shown in the log.
	 * @param bool   $manual True when started from the settings page.
	 * @return bool Whether a run was queued.
	 */
	public function queue( $reason, $manual = false ) {
		// Our own fetches must never start another run.
		if ( defined( 'PARTNER_RANK_CW_FETCHING' ) || $this->queued_this_request ) {
			return false;
		}

		$settings = self::get_settings();
		if ( ! $manual && empty( $settings['auto'] ) ) {
			return false;
		}
		if ( empty( $settings['urls'] ) ) {
			return false;
		}

		$this->queued_this_request = true;
		$run                       = get_option( self::OPT_RUN );

		// A purge during a run: finish this one, then go round once more.
		if ( self::is_active( $run ) ) {
			if ( ! get_option( self::OPT_RERUN ) ) {
				update_option( self::OPT_RERUN, $reason, false );
			}
			return true;
		}

		delete_option( self::OPT_RERUN );
		update_option( self::OPT_RUN, self::new_run( $settings['urls'], $reason ), false );
		wp_clear_scheduled_hook( self::HOOK_RUN );
		wp_schedule_single_event( time(), self::HOOK_RUN );
		$this->loopback_pending = true;
		return true;
	}

	private static function new_run( $urls, $reason ) {
		return array(
			'status'   => 'running',
			'reason'   => $reason,
			'queued'   => time(),
			'started'  => 0,
			'finished' => 0,
			'touched'  => time(),
			'pending'  => array_values( $urls ),
			'total'    => count( $urls ),
			'results'  => array(),
		);
	}

	public static function is_active( $run ) {
		return is_array( $run )
			&& 'running' === $run['status']
			&& ( time() - (int) $run['touched'] ) < self::STALE_AFTER;
	}

	/**
	 * Kicks wp-cron with a non-blocking request once this request has finished,
	 * so the run starts without waiting for the next visitor.
	 */
	public function maybe_loopback() {
		if ( ! $this->loopback_pending ) {
			return;
		}
		$this->loopback_pending = false;
		spawn_cron();
	}

	/**
	 * spawn_cron() does nothing while wp-cron.php is running, so the next batch is started
	 * the same way spawn_cron() would start it, once wp-cron.php has released its lock.
	 */
	private static function kick_cron() {
		// wp-cron.php only runs when the lock it is given matches the stored one.
		$lock = sprintf( '%.22F', microtime( true ) );
		set_transient( 'doing_cron', $lock );
		$url = add_query_arg( 'doing_wp_cron', $lock, site_url( 'wp-cron.php' ) );
		wp_remote_post(
			$url,
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				// Core filter, applied the same way spawn_cron() applies it.
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			)
		);
	}

	/* ------------------------------------------------------------------
	 * The run itself
	 * ---------------------------------------------------------------- */

	public function run_batch() {
		$run = get_option( self::OPT_RUN );
		if ( ! is_array( $run ) || 'running' !== $run['status'] ) {
			return;
		}

		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( ! defined( 'PARTNER_RANK_CW_FETCHING' ) ) {
			define( 'PARTNER_RANK_CW_FETCHING', true );
		}

		// First batch: give the server a moment to finish the purge we are reacting to.
		if ( empty( $run['started'] ) ) {
			$settings = self::get_settings();
			$delay    = max( 0, min( 20, (int) $settings['delay'] ) );
			if ( $delay > 0 ) {
				sleep( $delay );
			}
			$run['started'] = time();
		}

		$begin = microtime( true );
		while ( ! empty( $run['pending'] ) ) {
			$url              = array_shift( $run['pending'] );
			$run['results'][] = self::fetch( $url );
			$run['touched']   = time();
			update_option( self::OPT_RUN, $run, false );

			if ( empty( $run['pending'] ) || ( microtime( true ) - $begin ) > self::TIME_BUDGET ) {
				break;
			}
			usleep( self::GAP_MS * 1000 );
		}

		if ( ! empty( $run['pending'] ) ) {
			update_option( self::OPT_RUN, $run, false );
			wp_schedule_single_event( time(), self::HOOK_RUN );
			add_action( 'shutdown', array( __CLASS__, 'kick_cron_after_unlock' ), 100 );
			return;
		}

		$run['status']   = 'done';
		$run['finished'] = time();

		// A purge arrived while we were fetching: go round once more.
		$rerun = self::fresh_option( self::OPT_RERUN );
		if ( $rerun ) {
			delete_option( self::OPT_RERUN );
			$settings = self::get_settings();
			$next     = self::new_run( $settings['urls'], $rerun . ' during the last run' );
			$next['previous'] = self::summary( $run );
			update_option( self::OPT_RUN, $next, false );
			wp_schedule_single_event( time(), self::HOOK_RUN );
			add_action( 'shutdown', array( __CLASS__, 'kick_cron_after_unlock' ), 100 );
			return;
		}

		update_option( self::OPT_RUN, $run, false );
	}

	/**
	 * Reads an option set by another request while this one was running,
	 * skipping the copy WordPress keeps in memory.
	 */
	private static function fresh_option( $name ) {
		wp_cache_delete( $name, 'options' );
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && isset( $notoptions[ $name ] ) ) {
			unset( $notoptions[ $name ] );
			wp_cache_set( 'notoptions', $notoptions, 'options' );
		}
		return get_option( $name );
	}

	/**
	 * wp-cron.php clears its lock before shutdown runs, so the next batch can start straight away.
	 */
	public static function kick_cron_after_unlock() {
		self::kick_cron();
	}

	/**
	 * Loads one URL the way a logged-out visitor would.
	 *
	 * @param string $url Page address.
	 * @return array
	 */
	public static function fetch( $url ) {
		$start    = microtime( true );
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36 PartnerRankCacheWarmer/' . PARTNER_RANK_CW_VERSION,
				'headers'     => array(
					'Accept'          => 'text/html,application/xhtml+xml',
					'Accept-Encoding' => 'gzip, deflate',
				),
				'cookies'     => array(),
				'sslverify'   => apply_filters( 'partner_rank_cw_sslverify', true ),
			)
		);
		$ms = (int) round( ( microtime( true ) - $start ) * 1000 );

		if ( is_wp_error( $response ) ) {
			return array(
				'url'   => $url,
				'code'  => 0,
				'ms'    => $ms,
				'cache' => '',
				'error' => $response->get_error_message(),
				'time'  => time(),
			);
		}

		return array(
			'url'   => $url,
			'code'  => (int) wp_remote_retrieve_response_code( $response ),
			'ms'    => $ms,
			'cache' => self::cache_header( $response ),
			'error' => '',
			'time'  => time(),
		);
	}

	/**
	 * Picks out whichever cache header the host or plugin sends.
	 */
	private static function cache_header( $response ) {
		$names = array( 'x-litespeed-cache', 'x-qc-cache', 'x-origin-cache-status', 'x-hcdn-cache-status', 'x-cdn-cache-status', 'cf-cache-status', 'x-proxy-cache', 'x-cache', 'x-rocket-nginx-serving-static' );
		foreach ( $names as $name ) {
			$value = wp_remote_retrieve_header( $response, $name );
			if ( is_array( $value ) ) {
				$value = implode( ', ', $value );
			}
			if ( '' !== (string) $value ) {
				return $name . ': ' . $value;
			}
		}
		return '';
	}

	public static function summary( $run ) {
		$ok = 0;
		foreach ( $run['results'] as $r ) {
			if ( $r['code'] >= 200 && $r['code'] < 400 ) {
				++$ok;
			}
		}
		return array(
			'reason'   => $run['reason'],
			'finished' => $run['finished'],
			'ok'       => $ok,
			'total'    => $run['total'],
		);
	}
}
