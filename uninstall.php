<?php
/**
 * Removes the plugin's options and scheduled events when it is deleted.
 *
 * @package PartnerRankCacheWarmer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'partner_rank_cw_settings' );
delete_option( 'partner_rank_cw_run' );
delete_option( 'partner_rank_cw_rerun' );
delete_option( 'partner_rank_cw_sitemap_urls' );
wp_clear_scheduled_hook( 'partner_rank_cw_run_batch' );
delete_transient( 'partner_rank_cw_batch_lock' );
delete_transient( 'partner_rank_cw_resumed' );
delete_transient( 'partner_rank_cw_sitemap_test' );
