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
	const OPT_SITEMAP  = 'partner_rank_cw_sitemap_urls'; // Sitemap pages for the current run, written once per run.
	const HOOK_RUN     = 'partner_rank_cw_run_batch';
	const LIST_DEFAULT = 50;   // Pages in the main list unless the owner changes it.
	const LIST_MAX     = 500;  // Highest list size the setting allows. Filterable.
	const SITEMAP_MAX  = 5000; // Highest number of sitemap pages the setting allows. Filterable.
	const SITEMAP_FILES = 100; // Sitemap files read per run, so a huge index cannot stall a batch.
	const TIME_BUDGET  = 20;  // Seconds of fetching per cron request.
	const GAP_MS       = 800; // Pause between requests, so a small server is not flooded.
	const STALE_AFTER  = 600; // A run that has not moved for 10 minutes is treated as dead.
	const STALL_AFTER  = 90;  // No batch working and no progress for this long: start the next batch again.
	const LOCK         = 'partner_rank_cw_batch_lock';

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

	/** Highest value the list-size setting accepts. */
	public static function list_cap() {
		return max( 1, (int) apply_filters( 'partner_rank_cw_max_urls', self::LIST_MAX ) );
	}

	/** Highest value the sitemap-size setting accepts. */
	public static function sitemap_cap() {
		return max( 10, (int) apply_filters( 'partner_rank_cw_max_sitemap_urls', self::SITEMAP_MAX ) );
	}

	/** How many pages the main list may hold, from the settings. */
	public static function max_urls() {
		$settings = self::get_settings();
		return max( 1, min( self::list_cap(), (int) $settings['list_limit'] ) );
	}

	public static function defaults() {
		return array(
			'urls'          => array(),
			'auto'          => 1,
			'delay'         => 5,
			'list_limit'    => self::LIST_DEFAULT,
			'sitemap'       => 0,
			'sitemap_url'   => '',
			'sitemap_limit' => 500,
			'sitemap_pause' => 3,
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
		delete_option( self::OPT_SITEMAP );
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
		self::resume_if_stalled( $run );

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
			'phase'    => 'list',
			'sitemap'  => null,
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

	/**
	 * Stops the current run, for the Stop button on the settings page.
	 */
	public static function stop() {
		$run = get_option( self::OPT_RUN );
		wp_clear_scheduled_hook( self::HOOK_RUN );
		delete_option( self::OPT_RERUN );
		if ( is_array( $run ) && 'running' === $run['status'] ) {
			$run['status']   = 'stopped';
			$run['finished'] = time();
			update_option( self::OPT_RUN, $run, false );
		}
		delete_option( self::OPT_SITEMAP );
	}

	/**
	 * Where a run has got to, for the progress display.
	 *
	 * @return array
	 */
	public static function progress( $run ) {
		$sm = ( is_array( $run ) && ! empty( $run['sitemap'] ) ) ? $run['sitemap'] : null;
		return array(
			'active'     => self::is_active( $run ),
			'phase'      => is_array( $run ) && isset( $run['phase'] ) ? $run['phase'] : 'list',
			'done'       => is_array( $run ) ? count( $run['results'] ) : 0,
			'total'      => is_array( $run ) ? (int) $run['total'] : 0,
			'sm_state'   => $sm ? $sm['state'] : '',
			'sm_done'    => $sm ? (int) $sm['pos'] : 0,
			'sm_total'   => $sm ? (int) $sm['total'] : 0,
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
		// Another batch is still working: leave it alone.
		if ( get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, time(), self::STALL_AFTER );
		$this->do_batch( $run );
		delete_transient( self::LOCK );
	}

	/**
	 * Starts the next batch again when the last one died part-way, for example when the
	 * host killed the PHP process or the plugin files were replaced during a run.
	 *
	 * @param mixed $run The stored run.
	 * @return bool Whether the run was started again.
	 */
	public static function resume_if_stalled( $run = null ) {
		if ( null === $run ) {
			$run = get_option( self::OPT_RUN );
		}
		if ( ! is_array( $run ) || 'running' !== $run['status'] ) {
			return false;
		}
		if ( ( time() - (int) $run['touched'] ) < self::STALL_AFTER ) {
			return false;
		}
		if ( get_transient( self::LOCK ) || get_transient( 'partner_rank_cw_resumed' ) ) {
			return false;
		}
		set_transient( 'partner_rank_cw_resumed', 1, 60 );
		$run['touched'] = time();
		update_option( self::OPT_RUN, $run, false );
		wp_clear_scheduled_hook( self::HOOK_RUN );
		wp_schedule_single_event( time(), self::HOOK_RUN );
		add_action( 'shutdown', array( __CLASS__, 'kick_cron_after_unlock' ), 100 );
		return true;
	}

	private function do_batch( $run ) {

		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( ! defined( 'PARTNER_RANK_CW_FETCHING' ) ) {
			define( 'PARTNER_RANK_CW_FETCHING', true );
		}

		if ( isset( $run['phase'] ) && 'sitemap' === $run['phase'] ) {
			$this->run_sitemap_batch( $run );
			return;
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
			if ( ! self::still_current( $run ) ) {
				return;
			}
			$url              = array_shift( $run['pending'] );
			$run['results'][] = self::fetch( $url );
			$run['touched']   = time();
			set_transient( self::LOCK, time(), self::STALL_AFTER );
			if ( ! self::still_current( $run ) ) {
				return;
			}
			update_option( self::OPT_RUN, $run, false );

			if ( empty( $run['pending'] ) || ( microtime( true ) - $begin ) > self::TIME_BUDGET ) {
				break;
			}
			usleep( self::GAP_MS * 1000 );
		}

		if ( ! empty( $run['pending'] ) ) {
			self::continue_later( $run );
			return;
		}

		// A purge arrived while we were fetching: go round once more.
		if ( self::restart_if_purged( $run ) ) {
			return;
		}

		// Main list done. Carry on through the sitemap in the background if that is switched on.
		$settings = self::get_settings();
		if ( ! empty( $settings['sitemap'] ) ) {
			$run['phase']   = 'sitemap';
			$run['sitemap'] = array(
				'state'  => 'reading',
				'source' => '',
				'total'  => 0,
				'pos'    => 0,
				'ok'     => 0,
				'failed' => array(),
				'fails'  => 0,
				'error'  => '',
			);
			self::continue_later( $run );
			return;
		}

		self::finish( $run );
	}

	/**
	 * False once the run has been stopped or replaced by another request, so a batch
	 * that is part-way through never writes over the Stop button or a newer run.
	 */
	private static function still_current( $run ) {
		$latest = self::fresh_option( self::OPT_RUN );
		return is_array( $latest )
			&& 'running' === $latest['status']
			&& (int) $latest['queued'] === (int) $run['queued'];
	}

	/**
	 * Saves the run and starts the next batch as soon as wp-cron.php is free.
	 */
	private static function continue_later( $run ) {
		update_option( self::OPT_RUN, $run, false );
		wp_schedule_single_event( time(), self::HOOK_RUN );
		add_action( 'shutdown', array( __CLASS__, 'kick_cron_after_unlock' ), 100 );
	}

	private static function finish( $run ) {
		$run['status']   = 'done';
		$run['finished'] = time();
		update_option( self::OPT_RUN, $run, false );
		delete_option( self::OPT_SITEMAP );
	}

	/**
	 * If a purge came in during this run, start a fresh one from the main list.
	 *
	 * @return bool Whether a new run was started.
	 */
	private static function restart_if_purged( $run ) {
		$rerun = self::fresh_option( self::OPT_RERUN );
		if ( ! $rerun ) {
			return false;
		}
		delete_option( self::OPT_RERUN );
		delete_option( self::OPT_SITEMAP );
		$run['status']    = 'done';
		$run['finished']  = time();
		$settings         = self::get_settings();
		$next             = self::new_run( $settings['urls'], $rerun . ' during the last run' );
		$next['previous'] = self::summary( $run );
		self::continue_later( $next );
		return true;
	}

	/**
	 * Second phase: works slowly through the sitemap pages that are not in the main list.
	 */
	private function run_sitemap_batch( $run ) {
		// A new purge makes the cache cold again, so the main list comes first.
		if ( self::restart_if_purged( $run ) ) {
			return;
		}

		$settings = self::get_settings();
		$sm       = $run['sitemap'];

		if ( 'reading' === $sm['state'] ) {
			$found = self::sitemap_pages( $settings, $run['results'] );
			if ( is_wp_error( $found ) ) {
				$sm['state'] = 'failed';
				$sm['error'] = $found->get_error_message();
				$run['sitemap'] = $sm;
				self::finish( $run );
				return;
			}
			update_option( self::OPT_SITEMAP, $found['urls'], false );
			$sm['state']    = 'warming';
			$sm['source']   = $found['source'];
			$sm['total']    = count( $found['urls'] );
			$run['sitemap'] = $sm;
			$run['touched'] = time();
			update_option( self::OPT_RUN, $run, false );
		}

		$urls  = get_option( self::OPT_SITEMAP, array() );
		$pause = max( 1, min( 10, (int) $settings['sitemap_pause'] ) );
		$begin = microtime( true );

		while ( $sm['pos'] < $sm['total'] && isset( $urls[ $sm['pos'] ] ) ) {
			if ( ! self::still_current( $run ) ) {
				return;
			}
			$result = self::fetch( $urls[ $sm['pos'] ] );
			++$sm['pos'];
			if ( $result['code'] >= 200 && $result['code'] < 400 ) {
				++$sm['ok'];
			} else {
				++$sm['fails'];
				if ( count( $sm['failed'] ) < 25 ) {
					$sm['failed'][] = $result;
				}
			}
			$run['sitemap'] = $sm;
			$run['touched'] = time();
			set_transient( self::LOCK, time(), self::STALL_AFTER );
			if ( ! self::still_current( $run ) ) {
				return;
			}
			update_option( self::OPT_RUN, $run, false );

			if ( $sm['pos'] >= $sm['total'] || ( microtime( true ) - $begin ) + $pause > self::TIME_BUDGET ) {
				break;
			}
			sleep( $pause );
			if ( self::fresh_option( self::OPT_RERUN ) ) {
				break;
			}
		}

		if ( $sm['pos'] < $sm['total'] ) {
			self::continue_later( $run );
			return;
		}

		$sm['state']    = 'done';
		$run['sitemap'] = $sm;
		if ( ! self::restart_if_purged( $run ) ) {
			self::finish( $run );
		}
	}

	/* ------------------------------------------------------------------
	 * Sitemap
	 * ---------------------------------------------------------------- */

	/**
	 * Finds the sitemap: the address in the settings, then robots.txt, then the
	 * usual addresses used by Yoast, Rank Math, All in One SEO and WordPress itself.
	 *
	 * @param array $settings Plugin settings.
	 * @return string|WP_Error
	 */
	public static function find_sitemap( $settings ) {
		$candidates = array();
		if ( ! empty( $settings['sitemap_url'] ) ) {
			$candidates[] = $settings['sitemap_url'];
		} else {
			$robots = self::get_body( home_url( '/robots.txt' ) );
			if ( is_string( $robots ) && preg_match_all( '/^\s*sitemap:\s*(\S+)/im', $robots, $m ) ) {
				foreach ( $m[1] as $found ) {
					if ( self::is_own_url( $found ) ) {
						$candidates[] = $found;
					}
				}
			}
			$candidates[] = home_url( '/sitemap_index.xml' );
			$candidates[] = home_url( '/sitemap.xml' );
			$candidates[] = home_url( '/wp-sitemap.xml' );
		}

		foreach ( array_unique( $candidates ) as $url ) {
			$body = self::get_body( $url );
			if ( is_string( $body ) && ( false !== stripos( $body, '<urlset' ) || false !== stripos( $body, '<sitemapindex' ) ) ) {
				return $url;
			}
		}

		return new WP_Error(
			'partner_rank_cw_no_sitemap',
			empty( $settings['sitemap_url'] )
				? __( 'No sitemap was found. Enter its address in the settings.', 'partner-rank-cache-warmer' )
				: __( 'The sitemap address in the settings did not return a sitemap.', 'partner-rank-cache-warmer' )
		);
	}

	/**
	 * Page addresses from the sitemap, leaving out pages already warmed from the main list.
	 *
	 * @param array $settings Plugin settings.
	 * @param array $done     Results from the main list.
	 * @return array{source: string, urls: string[]}|WP_Error
	 */
	public static function sitemap_pages( $settings, $done = array() ) {
		$source = self::find_sitemap( $settings );
		if ( is_wp_error( $source ) ) {
			return $source;
		}

		$limit = max( 1, min( self::sitemap_cap(), (int) $settings['sitemap_limit'] ) );
		$seen  = array();
		foreach ( (array) $settings['urls'] as $url ) {
			$seen[ untrailingslashit( $url ) ] = true;
		}
		foreach ( $done as $result ) {
			$seen[ untrailingslashit( $result['url'] ) ] = true;
		}

		$files = array( $source );
		$read  = array();
		$urls  = array();

		while ( $files && count( $read ) < self::SITEMAP_FILES && count( $urls ) < $limit ) {
			$file = array_shift( $files );
			if ( isset( $read[ $file ] ) ) {
				continue;
			}
			$read[ $file ] = true;
			$body          = self::get_body( $file );
			if ( ! is_string( $body ) ) {
				continue;
			}
			$is_index = false !== stripos( $body, '<sitemapindex' );
			foreach ( self::locs( $body ) as $loc ) {
				if ( ! self::is_own_url( $loc ) ) {
					continue;
				}
				if ( $is_index ) {
					$files[] = $loc;
					continue;
				}
				$key = untrailingslashit( $loc );
				if ( isset( $seen[ $key ] ) || preg_match( '/\.(jpe?g|png|gif|webp|svg|pdf|zip|xml|mp4|mp3)$/i', wp_parse_url( $loc, PHP_URL_PATH ) ?? '' ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$urls[]       = $loc;
				if ( count( $urls ) >= $limit ) {
					break;
				}
			}
		}

		if ( ! $urls ) {
			return new WP_Error( 'partner_rank_cw_empty_sitemap', __( 'The sitemap had no pages that are not already in your list.', 'partner-rank-cache-warmer' ) );
		}

		return array(
			'source' => $source,
			'urls'   => $urls,
		);
	}

	/**
	 * The <loc> addresses in a sitemap file. Image and video tags (image:loc) are not matched.
	 */
	private static function locs( $xml ) {
		$out = array();
		if ( preg_match_all( '#<loc>\s*(?:<!\[CDATA\[)?\s*(.*?)\s*(?:\]\]>)?\s*</loc>#is', $xml, $m ) ) {
			foreach ( $m[1] as $loc ) {
				$loc = esc_url_raw( html_entity_decode( trim( $loc ), ENT_QUOTES | ENT_XML1, 'UTF-8' ), array( 'http', 'https' ) );
				if ( '' !== $loc ) {
					$out[] = $loc;
				}
			}
		}
		return $out;
	}

	/**
	 * Body of a page on this site, or null if it could not be loaded.
	 */
	private static function get_body( $url ) {
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 20,
				'redirection' => 3,
				'user-agent'  => 'PartnerRankCacheWarmer/' . PARTNER_RANK_CW_VERSION,
				'sslverify'   => apply_filters( 'partner_rank_cw_sslverify', true ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		return (string) wp_remote_retrieve_body( $response );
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
