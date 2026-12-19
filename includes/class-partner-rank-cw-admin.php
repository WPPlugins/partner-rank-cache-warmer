<?php
/**
 * Settings page: Settings > Cache Warmer.
 *
 * @package PartnerRankCacheWarmer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Partner_Rank_CW_Admin {

	const SLUG = 'partner-rank-cache-warmer';

	/** @var string Screen hook of the settings page. */
	private $hook = '';

	/** @var Partner_Rank_CW_Admin|null */
	private static $instance = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_partner_rank_cw_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_partner_rank_cw_warm', array( $this, 'handle_warm' ) );
		add_action( 'admin_post_partner_rank_cw_stop', array( $this, 'handle_stop' ) );
		add_action( 'admin_post_partner_rank_cw_suggest', array( $this, 'handle_suggest' ) );
		add_action( 'admin_post_partner_rank_cw_test_sitemap', array( $this, 'handle_test_sitemap' ) );
		add_action( 'wp_ajax_partner_rank_cw_status', array( $this, 'ajax_status' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( PARTNER_RANK_CW_FILE ), array( $this, 'action_links' ) );
	}

	public function menu() {
		$this->hook = add_options_page(
			__( 'Cache Warmer', 'partner-rank-cache-warmer' ),
			__( 'Cache Warmer', 'partner-rank-cache-warmer' ),
			'manage_options',
			self::SLUG,
			array( $this, 'render' )
		);
	}

	public function assets( $hook ) {
		if ( $hook !== $this->hook ) {
			return;
		}
		$base = plugin_dir_url( PARTNER_RANK_CW_FILE ) . 'assets/';
		wp_enqueue_style( 'partner-rank-cw-admin', $base . 'admin.css', array(), PARTNER_RANK_CW_VERSION );
		wp_enqueue_script( 'partner-rank-cw-admin', $base . 'admin.js', array(), PARTNER_RANK_CW_VERSION, true );
		wp_localize_script(
			'partner-rank-cw-admin',
			'partnerRankCW',
			array(
				'active'  => Partner_Rank_CW_Warmer::is_active( get_option( Partner_Rank_CW_Warmer::OPT_RUN ) ) ? 'yes' : 'no',
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'partner_rank_cw_status' ),
				'pageUrl' => admin_url( 'options-general.php?page=' . self::SLUG ),
				/* translators: %d: number of minutes */
				'minutes' => __( 'A full pass takes about %d minutes.', 'partner-rank-cache-warmer' ),
				'busy'    => __( 'That is a long time for shared hosting. Consider fewer pages or a longer pause.', 'partner-rank-cache-warmer' ),
				/* translators: 1: pages done, 2: total pages */
				'smText'  => __( 'Sitemap: %1$d of %2$d pages', 'partner-rank-cache-warmer' ),
			)
		);
	}

	public function action_links( $links ) {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'partner-rank-cache-warmer' ) . '</a>' );
		return $links;
	}

	private function page_url( $msg = '' ) {
		$url = admin_url( 'options-general.php?page=' . self::SLUG );
		return $msg ? add_query_arg( 'partner_rank_cw_msg', rawurlencode( $msg ), $url ) : $url;
	}

	private function require_admin() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'partner-rank-cache-warmer' ) );
		}
	}

	/* ------------------------------------------------------------------
	 * Form handlers
	 * ---------------------------------------------------------------- */

	public function handle_save() {
		$this->require_admin();
		check_admin_referer( 'partner_rank_cw_save' );

		$settings = Partner_Rank_CW_Warmer::get_settings();

		// The list size first, because it decides how many lines are kept.
		$settings['list_limit'] = isset( $_POST['partner_rank_cw_list_limit'] ) ? max( 1, min( Partner_Rank_CW_Warmer::list_cap(), absint( wp_unslash( $_POST['partner_rank_cw_list_limit'] ) ) ) ) : Partner_Rank_CW_Warmer::LIST_DEFAULT;
		update_option( Partner_Rank_CW_Warmer::OPT_SETTINGS, $settings, false );

		$raw   = isset( $_POST['partner_rank_cw_urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['partner_rank_cw_urls'] ) ) : '';
		$clean = Partner_Rank_CW_Warmer::clean_urls( preg_split( '/\r\n|\r|\n/', $raw ) );

		$settings['urls']          = $clean['urls'];
		$settings['auto']          = empty( $_POST['partner_rank_cw_auto'] ) ? 0 : 1;
		$settings['delay']         = isset( $_POST['partner_rank_cw_delay'] ) ? max( 0, min( 20, absint( wp_unslash( $_POST['partner_rank_cw_delay'] ) ) ) ) : 5;
		$settings['sitemap']       = empty( $_POST['partner_rank_cw_sitemap'] ) ? 0 : 1;
		$settings['sitemap_limit'] = isset( $_POST['partner_rank_cw_sitemap_limit'] ) ? max( 10, min( Partner_Rank_CW_Warmer::sitemap_cap(), absint( wp_unslash( $_POST['partner_rank_cw_sitemap_limit'] ) ) ) ) : 500;
		$settings['sitemap_pause'] = isset( $_POST['partner_rank_cw_sitemap_pause'] ) ? max( 1, min( 10, absint( wp_unslash( $_POST['partner_rank_cw_sitemap_pause'] ) ) ) ) : 3;

		$sitemap_url = isset( $_POST['partner_rank_cw_sitemap_url'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['partner_rank_cw_sitemap_url'] ) ) ) : '';
		if ( '' !== $sitemap_url && 0 === strpos( $sitemap_url, '/' ) && 0 !== strpos( $sitemap_url, '//' ) ) {
			$sitemap_url = home_url( $sitemap_url );
		}
		$sitemap_url             = esc_url_raw( $sitemap_url, array( 'http', 'https' ) );
		$bad_sitemap             = '' !== $sitemap_url && ! Partner_Rank_CW_Warmer::is_own_url( $sitemap_url );
		$settings['sitemap_url'] = $bad_sitemap ? '' : $sitemap_url;

		update_option( Partner_Rank_CW_Warmer::OPT_SETTINGS, $settings, false );

		$msg = 'saved';
		if ( $bad_sitemap ) {
			$msg = 'bad_sitemap';
		} elseif ( $clean['rejected'] ) {
			$msg = 'saved_rejected:' . count( $clean['rejected'] );
		} elseif ( $clean['dropped'] ) {
			$msg = 'saved_dropped:' . $clean['dropped'];
		}
		wp_safe_redirect( $this->page_url( $msg ) );
		exit;
	}

	public function handle_warm() {
		$this->require_admin();
		check_admin_referer( 'partner_rank_cw_warm' );
		$settings = Partner_Rank_CW_Warmer::get_settings();
		if ( empty( $settings['urls'] ) ) {
			wp_safe_redirect( $this->page_url( 'no_urls' ) );
			exit;
		}
		Partner_Rank_CW_Warmer::instance()->queue( 'started by hand', true );
		wp_safe_redirect( $this->page_url( 'warming' ) );
		exit;
	}

	public function handle_stop() {
		$this->require_admin();
		check_admin_referer( 'partner_rank_cw_stop' );
		Partner_Rank_CW_Warmer::stop();
		wp_safe_redirect( $this->page_url( 'stopped' ) );
		exit;
	}

	public function handle_suggest() {
		$this->require_admin();
		check_admin_referer( 'partner_rank_cw_suggest' );
		$settings         = Partner_Rank_CW_Warmer::get_settings();
		$settings['urls'] = Partner_Rank_CW_Warmer::suggested_urls();
		update_option( Partner_Rank_CW_Warmer::OPT_SETTINGS, $settings, false );
		wp_safe_redirect( $this->page_url( 'suggested' ) );
		exit;
	}

	/**
	 * Reads the sitemap without warming anything, so the owner can see what would be warmed.
	 */
	public function handle_test_sitemap() {
		$this->require_admin();
		check_admin_referer( 'partner_rank_cw_test_sitemap' );
		$found = Partner_Rank_CW_Warmer::sitemap_pages( Partner_Rank_CW_Warmer::get_settings() );
		if ( is_wp_error( $found ) ) {
			set_transient( 'partner_rank_cw_sitemap_test', array( 'error' => $found->get_error_message() ), 10 * MINUTE_IN_SECONDS );
		} else {
			set_transient(
				'partner_rank_cw_sitemap_test',
				array(
					'source' => $found['source'],
					'count'  => count( $found['urls'] ),
					'sample' => array_slice( $found['urls'], 0, 5 ),
				),
				10 * MINUTE_IN_SECONDS
			);
		}
		wp_safe_redirect( $this->page_url( 'sitemap_tested' ) . '#prcw-sitemap' );
		exit;
	}

	public function ajax_status() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		check_ajax_referer( 'partner_rank_cw_status' );
		Partner_Rank_CW_Warmer::resume_if_stalled();
		wp_send_json_success( Partner_Rank_CW_Warmer::progress( get_option( Partner_Rank_CW_Warmer::OPT_RUN ) ) );
	}

	/* ------------------------------------------------------------------
	 * Page
	 * ---------------------------------------------------------------- */

	private function notice() {
		if ( empty( $_GET['partner_rank_cw_msg'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		$msg   = sanitize_text_field( wp_unslash( $_GET['partner_rank_cw_msg'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$parts = explode( ':', $msg );
		$n     = isset( $parts[1] ) ? absint( $parts[1] ) : 0;
		$type  = 'success';

		switch ( $parts[0] ) {
			case 'saved':
				$text = __( 'Settings saved.', 'partner-rank-cache-warmer' );
				break;
			case 'saved_rejected':
				$type = 'warning';
				/* translators: %d: number of lines removed */
				$text = sprintf( _n( 'Settings saved. %d line was removed because it is not a page on this site.', 'Settings saved. %d lines were removed because they are not pages on this site.', $n, 'partner-rank-cache-warmer' ), $n );
				break;
			case 'saved_dropped':
				$type = 'warning';
				/* translators: 1: maximum number of pages, 2: number of lines removed */
				$text = sprintf( __( 'Settings saved. Your list holds up to %1$d pages, so the last %2$d were left off. Raise the limit or let the sitemap cover them.', 'partner-rank-cache-warmer' ), Partner_Rank_CW_Warmer::max_urls(), $n );
				break;
			case 'bad_sitemap':
				$type = 'warning';
				$text = __( 'Settings saved, but the sitemap address was cleared because it is not on this site. The plugin will look for the sitemap itself.', 'partner-rank-cache-warmer' );
				break;
			case 'warming':
				$text = __( 'Warming has started. This page updates as it goes.', 'partner-rank-cache-warmer' );
				break;
			case 'stopped':
				$text = __( 'Warming stopped.', 'partner-rank-cache-warmer' );
				break;
			case 'suggested':
				$text = __( 'The list now holds your home page and menu links. Check it, then save.', 'partner-rank-cache-warmer' );
				break;
			case 'no_urls':
				$type = 'error';
				$text = __( 'Add at least one page to the list first.', 'partner-rank-cache-warmer' );
				break;
			default:
				return;
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		Partner_Rank_CW_Warmer::resume_if_stalled();
		$settings = Partner_Rank_CW_Warmer::get_settings();
		$run      = get_option( Partner_Rank_CW_Warmer::OPT_RUN );
		$active   = Partner_Rank_CW_Warmer::is_active( $run );
		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		?>
		<div class="wrap prcw">
			<h1><?php esc_html_e( 'Cache Warmer', 'partner-rank-cache-warmer' ); ?></h1>
			<p class="prcw-lead"><?php esc_html_e( 'When your cache is purged, this plugin reloads the pages below so the next visitor gets a cached copy instead of waiting for the server to build one.', 'partner-rank-cache-warmer' ); ?></p>
			<?php $this->notice(); ?>

			<div class="prcw-grid">
				<div class="prcw-card prcw-status">
					<h2><?php esc_html_e( 'Last run', 'partner-rank-cache-warmer' ); ?></h2>
					<?php $this->render_status( $run, $active ); ?>
					<div class="prcw-actions">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="partner_rank_cw_warm">
							<?php wp_nonce_field( 'partner_rank_cw_warm' ); ?>
							<?php
							submit_button(
								$active ? __( 'Warming…', 'partner-rank-cache-warmer' ) : __( 'Warm pages now', 'partner-rank-cache-warmer' ),
								'primary',
								'submit',
								false,
								$active ? array( 'disabled' => 'disabled' ) : array()
							);
							?>
						</form>
						<?php if ( $active ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="partner_rank_cw_stop">
								<?php wp_nonce_field( 'partner_rank_cw_stop' ); ?>
								<?php submit_button( __( 'Stop', 'partner-rank-cache-warmer' ), 'secondary', 'submit', false ); ?>
							</form>
						<?php endif; ?>
					</div>
				</div>

				<div class="prcw-card prcw-settings">
					<h2><?php esc_html_e( 'Settings', 'partner-rank-cache-warmer' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="prcw-settings-form">
						<input type="hidden" name="action" value="partner_rank_cw_save">
						<?php wp_nonce_field( 'partner_rank_cw_save' ); ?>

						<p>
							<label>
								<input type="checkbox" name="partner_rank_cw_auto" value="1" <?php checked( $settings['auto'], 1 ); ?>>
								<?php esc_html_e( 'Warm pages automatically after a purge or content update', 'partner-rank-cache-warmer' ); ?>
							</label>
						</p>

						<p>
							<label for="partner_rank_cw_delay"><strong><?php esc_html_e( 'Wait before starting', 'partner-rank-cache-warmer' ); ?></strong></label><br>
							<input type="number" id="partner_rank_cw_delay" name="partner_rank_cw_delay" min="0" max="20" step="1" value="<?php echo esc_attr( $settings['delay'] ); ?>" class="small-text">
							<?php esc_html_e( 'seconds', 'partner-rank-cache-warmer' ); ?><br>
							<span class="description"><?php esc_html_e( 'Gives the cache plugin time to finish purging. 5 suits most sites.', 'partner-rank-cache-warmer' ); ?></span>
						</p>

						<h3 class="prcw-h3"><?php esc_html_e( 'Your page list', 'partner-rank-cache-warmer' ); ?></h3>
						<p class="description"><?php esc_html_e( 'These pages are warmed first, straight after a purge, one after another.', 'partner-rank-cache-warmer' ); ?></p>

						<p>
							<label for="partner_rank_cw_list_limit"><strong><?php esc_html_e( 'Most pages in the list', 'partner-rank-cache-warmer' ); ?></strong></label><br>
							<input type="number" id="partner_rank_cw_list_limit" name="partner_rank_cw_list_limit" min="1" max="<?php echo esc_attr( Partner_Rank_CW_Warmer::list_cap() ); ?>" step="1" value="<?php echo esc_attr( Partner_Rank_CW_Warmer::max_urls() ); ?>" class="small-text">
							<span class="prcw-list-warn description" hidden><?php esc_html_e( 'Over 100 pages keeps a small server busy for several minutes after every purge. The sitemap option below is gentler for the rest of the site.', 'partner-rank-cache-warmer' ); ?></span>
						</p>

						<p>
							<label for="partner_rank_cw_urls"><strong><?php esc_html_e( 'Pages to warm', 'partner-rank-cache-warmer' ); ?></strong></label>
							<span class="prcw-count" data-max="<?php echo esc_attr( Partner_Rank_CW_Warmer::max_urls() ); ?>"></span><br>
							<textarea id="partner_rank_cw_urls" name="partner_rank_cw_urls" rows="10" class="large-text code" spellcheck="false" wrap="off"><?php echo esc_textarea( implode( "\n", $settings['urls'] ) ); ?></textarea>
							<span class="description"><?php esc_html_e( 'One address per line. Put your busiest pages first. A path such as /contact/ works too.', 'partner-rank-cache-warmer' ); ?></span>
						</p>

						<h3 class="prcw-h3" id="prcw-sitemap"><?php esc_html_e( 'The rest of the site', 'partner-rank-cache-warmer' ); ?></h3>
						<p>
							<label>
								<input type="checkbox" name="partner_rank_cw_sitemap" value="1" <?php checked( $settings['sitemap'], 1 ); ?>>
								<?php esc_html_e( 'After the list, warm the other pages in your sitemap slowly in the background', 'partner-rank-cache-warmer' ); ?>
							</label>
						</p>

						<div class="prcw-sitemap-fields">
							<p>
								<label for="partner_rank_cw_sitemap_url"><strong><?php esc_html_e( 'Sitemap address', 'partner-rank-cache-warmer' ); ?></strong></label><br>
								<input type="text" id="partner_rank_cw_sitemap_url" name="partner_rank_cw_sitemap_url" value="<?php echo esc_attr( $settings['sitemap_url'] ); ?>" class="regular-text code" placeholder="<?php esc_attr_e( 'Found automatically', 'partner-rank-cache-warmer' ); ?>"><br>
								<span class="description"><?php esc_html_e( 'Leave empty and the plugin checks robots.txt, then the usual addresses used by Yoast, Rank Math, All in One SEO and WordPress.', 'partner-rank-cache-warmer' ); ?></span>
							</p>
							<p class="prcw-inline">
								<span>
									<label for="partner_rank_cw_sitemap_limit"><strong><?php esc_html_e( 'Most sitemap pages', 'partner-rank-cache-warmer' ); ?></strong></label><br>
									<input type="number" id="partner_rank_cw_sitemap_limit" name="partner_rank_cw_sitemap_limit" min="10" max="<?php echo esc_attr( Partner_Rank_CW_Warmer::sitemap_cap() ); ?>" step="10" value="<?php echo esc_attr( $settings['sitemap_limit'] ); ?>" class="small-text">
								</span>
								<span>
									<label for="partner_rank_cw_sitemap_pause"><strong><?php esc_html_e( 'Pause between pages', 'partner-rank-cache-warmer' ); ?></strong></label><br>
									<input type="number" id="partner_rank_cw_sitemap_pause" name="partner_rank_cw_sitemap_pause" min="1" max="10" step="1" value="<?php echo esc_attr( $settings['sitemap_pause'] ); ?>" class="small-text">
									<?php esc_html_e( 'seconds', 'partner-rank-cache-warmer' ); ?>
								</span>
							</p>
							<p class="description prcw-estimate"></p>
							<?php $this->render_sitemap_test(); ?>
						</div>

						<?php submit_button( __( 'Save settings', 'partner-rank-cache-warmer' ), 'primary', 'submit', false ); ?>
					</form>

					<div class="prcw-secondary">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="partner_rank_cw_suggest">
							<?php wp_nonce_field( 'partner_rank_cw_suggest' ); ?>
							<?php submit_button( __( 'Replace list with home page and menu links', 'partner-rank-cache-warmer' ), 'secondary', 'submit', false ); ?>
						</form>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="partner_rank_cw_test_sitemap">
							<?php wp_nonce_field( 'partner_rank_cw_test_sitemap' ); ?>
							<?php submit_button( __( 'Check the sitemap', 'partner-rank-cache-warmer' ), 'secondary', 'submit', false ); ?>
						</form>
					</div>

					<?php if ( $cron_off ) : ?>
						<p class="prcw-note"><?php esc_html_e( 'DISABLE_WP_CRON is set on this site. Warming still starts straight away, because the plugin calls wp-cron.php itself.', 'partner-rank-cache-warmer' ); ?></p>
					<?php endif; ?>
				</div>
			</div>

			<?php $this->render_results( $run ); ?>
		</div>
		<?php
	}

	private function render_sitemap_test() {
		$test = get_transient( 'partner_rank_cw_sitemap_test' );
		if ( ! is_array( $test ) ) {
			return;
		}
		echo '<div class="prcw-note">';
		if ( ! empty( $test['error'] ) ) {
			echo '<strong>' . esc_html__( 'Sitemap check:', 'partner-rank-cache-warmer' ) . '</strong> ' . esc_html( $test['error'] );
		} else {
			echo '<strong>' . esc_html__( 'Sitemap check:', 'partner-rank-cache-warmer' ) . '</strong> ';
			printf(
				/* translators: 1: number of pages, 2: sitemap address */
				esc_html__( '%1$d pages to warm from %2$s', 'partner-rank-cache-warmer' ),
				(int) $test['count'],
				'<code>' . esc_html( $test['source'] ) . '</code>'
			);
			echo '<br><span class="description">' . esc_html__( 'First few:', 'partner-rank-cache-warmer' ) . ' ';
			$paths = array();
			foreach ( $test['sample'] as $url ) {
				$paths[] = (string) wp_parse_url( $url, PHP_URL_PATH );
			}
			echo esc_html( implode( ', ', $paths ) ) . '</span>';
		}
		echo '</div>';
	}

	private function render_status( $run, $active ) {
		if ( ! is_array( $run ) ) {
			echo '<p>' . esc_html__( 'No pages warmed yet. Press the button to run it for the first time.', 'partner-rank-cache-warmer' ) . '</p>';
			return;
		}

		$p  = Partner_Rank_CW_Warmer::progress( $run );
		$sm = ! empty( $run['sitemap'] ) ? $run['sitemap'] : null;

		if ( $active ) {
			$pct = $p['total'] ? (int) round( $p['done'] / $p['total'] * 100 ) : 0;
			echo '<p class="prcw-big" data-prcw="list-text">';
			/* translators: 1: pages done, 2: total pages */
			printf( esc_html__( 'Your list: %1$d of %2$d pages', 'partner-rank-cache-warmer' ), (int) $p['done'], (int) $p['total'] );
			echo '</p>';
			echo '<div class="prcw-bar"><span data-prcw="list-bar" style="width:' . esc_attr( $pct ) . '%"></span></div>';

			if ( 'sitemap' === $p['phase'] ) {
				$spct = $p['sm_total'] ? (int) round( $p['sm_done'] / $p['sm_total'] * 100 ) : 0;
				echo '<p class="prcw-mid" data-prcw="sm-text">';
				if ( 'reading' === $p['sm_state'] ) {
					esc_html_e( 'Sitemap: reading it now', 'partner-rank-cache-warmer' );
				} else {
					/* translators: 1: pages done, 2: total pages */
					printf( esc_html__( 'Sitemap: %1$d of %2$d pages', 'partner-rank-cache-warmer' ), (int) $p['sm_done'], (int) $p['sm_total'] );
				}
				echo '</p>';
				echo '<div class="prcw-bar prcw-bar-sm"><span data-prcw="sm-bar" style="width:' . esc_attr( $spct ) . '%"></span></div>';
			}
			echo '<p class="description">' . esc_html( ucfirst( $run['reason'] ) ) . '</p>';
			return;
		}

		$ok = 0;
		foreach ( $run['results'] as $r ) {
			if ( $r['code'] >= 200 && $r['code'] < 400 ) {
				++$ok;
			}
		}
		$when = $run['finished'] ? $run['finished'] : $run['touched'];

		echo '<p class="prcw-big">';
		/* translators: 1: pages loaded, 2: total pages */
		printf( esc_html__( '%1$d of %2$d pages loaded', 'partner-rank-cache-warmer' ), (int) $ok, (int) $run['total'] );
		echo '</p>';

		if ( $sm ) {
			echo '<p class="prcw-mid">';
			if ( 'failed' === $sm['state'] ) {
				echo esc_html__( 'Sitemap:', 'partner-rank-cache-warmer' ) . ' ' . esc_html( $sm['error'] );
			} else {
				/* translators: 1: sitemap pages loaded, 2: sitemap pages in total */
				printf( esc_html__( 'Plus %1$d of %2$d sitemap pages', 'partner-rank-cache-warmer' ), (int) $sm['ok'], (int) $sm['total'] );
			}
			echo '</p>';
		}

		echo '<p>';
		printf(
			/* translators: 1: time ago, 2: reason */
			esc_html__( '%1$s ago, %2$s.', 'partner-rank-cache-warmer' ),
			esc_html( human_time_diff( $when ) ),
			esc_html( $run['reason'] )
		);
		if ( 'stopped' === $run['status'] ) {
			echo ' ' . esc_html__( 'Stopped early.', 'partner-rank-cache-warmer' );
		} elseif ( 'running' === $run['status'] ) {
			echo ' ' . esc_html__( 'It stalled and will restart at the next purge.', 'partner-rank-cache-warmer' );
		}
		echo '</p>';
	}

	private function render_results( $run ) {
		if ( ! is_array( $run ) || empty( $run['results'] ) ) {
			return;
		}
		$sm = ! empty( $run['sitemap'] ) ? $run['sitemap'] : null;
		?>
		<div class="prcw-card prcw-results">
			<h2><?php esc_html_e( 'Your list in the last run', 'partner-rank-cache-warmer' ); ?></h2>
			<?php $this->results_table( $run['results'] ); ?>
			<p class="description"><?php esc_html_e( 'A "miss" here is expected: it means the page was not cached and this visit filled the cache. The next visitor gets the cached copy.', 'partner-rank-cache-warmer' ); ?></p>
		</div>

		<?php if ( $sm && 'failed' !== $sm['state'] && $sm['total'] ) : ?>
			<div class="prcw-card prcw-results">
				<h2><?php esc_html_e( 'Sitemap pages in the last run', 'partner-rank-cache-warmer' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: 1: pages loaded, 2: pages tried, 3: total pages, 4: sitemap address */
						esc_html__( '%1$d loaded and %2$d failed, out of %3$d pages from %4$s.', 'partner-rank-cache-warmer' ),
						(int) $sm['ok'],
						(int) $sm['fails'],
						(int) $sm['total'],
						'<code>' . esc_html( $sm['source'] ) . '</code>'
					);
					?>
				</p>
				<?php if ( ! empty( $sm['failed'] ) ) : ?>
					<h3 class="prcw-h3"><?php esc_html_e( 'Pages that failed', 'partner-rank-cache-warmer' ); ?></h3>
					<?php $this->results_table( $sm['failed'] ); ?>
					<?php if ( $sm['fails'] > count( $sm['failed'] ) ) : ?>
						<p class="description"><?php esc_html_e( 'Only the first 25 failures are listed.', 'partner-rank-cache-warmer' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
			</div>
		<?php endif; ?>
		<?php
	}

	private function results_table( $rows ) {
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Page', 'partner-rank-cache-warmer' ); ?></th>
					<th><?php esc_html_e( 'Response', 'partner-rank-cache-warmer' ); ?></th>
					<th><?php esc_html_e( 'Load time', 'partner-rank-cache-warmer' ); ?></th>
					<th><?php esc_html_e( 'Cache header', 'partner-rank-cache-warmer' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php foreach ( $rows as $r ) : ?>
				<?php
				$good  = $r['code'] >= 200 && $r['code'] < 400;
				$label = $r['code'] ? (string) $r['code'] : __( 'Failed', 'partner-rank-cache-warmer' );
				$path  = (string) wp_parse_url( $r['url'], PHP_URL_PATH );
				$query = (string) wp_parse_url( $r['url'], PHP_URL_QUERY );
				$shown = ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
				?>
				<tr>
					<td class="prcw-url" data-label="<?php esc_attr_e( 'Page', 'partner-rank-cache-warmer' ); ?>"><a href="<?php echo esc_url( $r['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $shown ); ?></a></td>
					<td data-label="<?php esc_attr_e( 'Response', 'partner-rank-cache-warmer' ); ?>">
						<span class="prcw-pill <?php echo $good ? 'is-ok' : 'is-bad'; ?>"><?php echo esc_html( $label ); ?></span>
						<?php if ( $r['error'] ) : ?>
							<br><span class="description"><?php echo esc_html( $r['error'] ); ?></span>
						<?php endif; ?>
					</td>
					<td data-label="<?php esc_attr_e( 'Load time', 'partner-rank-cache-warmer' ); ?>"><?php echo esc_html( number_format_i18n( $r['ms'] / 1000, 2 ) . ' s' ); ?></td>
					<td data-label="<?php esc_attr_e( 'Cache header', 'partner-rank-cache-warmer' ); ?>"><code><?php echo esc_html( $r['cache'] ? $r['cache'] : '-' ); ?></code></td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
