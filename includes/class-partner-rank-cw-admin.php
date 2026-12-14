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
		add_action( 'admin_post_partner_rank_cw_suggest', array( $this, 'handle_suggest' ) );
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

		$raw   = isset( $_POST['partner_rank_cw_urls'] ) ? sanitize_textarea_field( wp_unslash( $_POST['partner_rank_cw_urls'] ) ) : '';
		$clean = Partner_Rank_CW_Warmer::clean_urls( preg_split( '/\r\n|\r|\n/', $raw ) );

		$settings          = Partner_Rank_CW_Warmer::get_settings();
		$settings['urls']  = $clean['urls'];
		$settings['auto']  = empty( $_POST['partner_rank_cw_auto'] ) ? 0 : 1;
		$settings['delay'] = isset( $_POST['partner_rank_cw_delay'] ) ? max( 0, min( 20, absint( wp_unslash( $_POST['partner_rank_cw_delay'] ) ) ) ) : 5;
		update_option( Partner_Rank_CW_Warmer::OPT_SETTINGS, $settings, false );

		$msg = 'saved';
		if ( $clean['rejected'] ) {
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

	public function handle_suggest() {
		$this->require_admin();
		check_admin_referer( 'partner_rank_cw_suggest' );
		$settings         = Partner_Rank_CW_Warmer::get_settings();
		$settings['urls'] = Partner_Rank_CW_Warmer::suggested_urls();
		update_option( Partner_Rank_CW_Warmer::OPT_SETTINGS, $settings, false );
		wp_safe_redirect( $this->page_url( 'suggested' ) );
		exit;
	}

	public function ajax_status() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}
		check_ajax_referer( 'partner_rank_cw_status' );
		$run = get_option( Partner_Rank_CW_Warmer::OPT_RUN );
		wp_send_json_success(
			array(
				'active' => Partner_Rank_CW_Warmer::is_active( $run ),
				'done'   => is_array( $run ) ? count( $run['results'] ) : 0,
			)
		);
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
				$text = sprintf( __( 'Settings saved. The list holds up to %1$d pages, so the last %2$d were left off.', 'partner-rank-cache-warmer' ), Partner_Rank_CW_Warmer::max_urls(), $n );
				break;
			case 'warming':
				$text = __( 'Warming has started. This page updates by itself when it finishes.', 'partner-rank-cache-warmer' );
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
				</div>

				<div class="prcw-card prcw-settings">
					<h2><?php esc_html_e( 'Settings', 'partner-rank-cache-warmer' ); ?></h2>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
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

						<p>
							<label for="partner_rank_cw_urls"><strong><?php esc_html_e( 'Pages to warm', 'partner-rank-cache-warmer' ); ?></strong></label>
							<span class="prcw-count" data-max="<?php echo esc_attr( Partner_Rank_CW_Warmer::max_urls() ); ?>"></span><br>
							<textarea id="partner_rank_cw_urls" name="partner_rank_cw_urls" rows="12" class="large-text code" spellcheck="false" wrap="off"><?php echo esc_textarea( implode( "\n", $settings['urls'] ) ); ?></textarea>
							<span class="description">
								<?php
								/* translators: %d: maximum number of pages */
								printf( esc_html__( 'One address per line, up to %d. Put your busiest pages first. A path such as /contact/ works too.', 'partner-rank-cache-warmer' ), (int) Partner_Rank_CW_Warmer::max_urls() );
								?>
							</span>
						</p>

						<?php submit_button( __( 'Save settings', 'partner-rank-cache-warmer' ), 'primary', 'submit', false ); ?>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="prcw-suggest">
						<input type="hidden" name="action" value="partner_rank_cw_suggest">
						<?php wp_nonce_field( 'partner_rank_cw_suggest' ); ?>
						<?php submit_button( __( 'Replace list with home page and menu links', 'partner-rank-cache-warmer' ), 'secondary', 'submit', false ); ?>
					</form>

					<?php if ( $cron_off ) : ?>
						<p class="prcw-note"><?php esc_html_e( 'DISABLE_WP_CRON is set on this site. Warming still starts straight away, because the plugin calls wp-cron.php itself.', 'partner-rank-cache-warmer' ); ?></p>
					<?php endif; ?>
				</div>
			</div>

			<?php $this->render_results( $run ); ?>
		</div>
		<?php
	}

	private function render_status( $run, $active ) {
		if ( ! is_array( $run ) ) {
			echo '<p>' . esc_html__( 'No pages warmed yet. Press the button to run it for the first time.', 'partner-rank-cache-warmer' ) . '</p>';
			return;
		}

		$done = count( $run['results'] );

		if ( $active ) {
			$pct = $run['total'] ? (int) round( $done / $run['total'] * 100 ) : 0;
			echo '<p class="prcw-big">';
			/* translators: 1: pages done, 2: total pages */
			printf( esc_html__( 'Warming now: %1$d of %2$d pages done', 'partner-rank-cache-warmer' ), (int) $done, (int) $run['total'] );
			echo '</p>';
			echo '<div class="prcw-bar"><span style="width:' . esc_attr( $pct ) . '%"></span></div>';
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
		echo '</p><p>';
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
		?>
		<div class="prcw-card prcw-results">
			<h2><?php esc_html_e( 'Pages in the last run', 'partner-rank-cache-warmer' ); ?></h2>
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
				<?php foreach ( $run['results'] as $r ) : ?>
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
			<p class="description"><?php esc_html_e( 'A "miss" here is expected: it means the page was not cached and this visit filled the cache. The next visitor gets the cached copy.', 'partner-rank-cache-warmer' ); ?></p>
		</div>
		<?php
	}
}
