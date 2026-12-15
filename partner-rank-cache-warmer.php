<?php
/**
 * Plugin Name:       Partner Rank Cache Warmer
 * Description:       Reloads your key pages straight after the cache is purged, so the first visitor or crawler never lands on a cold cache. Works with LiteSpeed Cache, WP Rocket, 20i StackCache, W3 Total Cache, WP Super Cache and other page caches.
 * Version:           1.0.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Partner Rank Digital
 * Author URI:        https://partnerrankdigital.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       partner-rank-cache-warmer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PARTNER_RANK_CW_VERSION', '1.0.2' );
define( 'PARTNER_RANK_CW_FILE', __FILE__ );
define( 'PARTNER_RANK_CW_DIR', plugin_dir_path( __FILE__ ) );

require_once PARTNER_RANK_CW_DIR . 'includes/class-partner-rank-cw-warmer.php';
require_once PARTNER_RANK_CW_DIR . 'includes/class-partner-rank-cw-admin.php';

register_activation_hook( __FILE__, array( 'Partner_Rank_CW_Warmer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Partner_Rank_CW_Warmer', 'deactivate' ) );

add_action(
	'plugins_loaded',
	function () {
		Partner_Rank_CW_Warmer::instance();
		if ( is_admin() ) {
			Partner_Rank_CW_Admin::instance();
		}
	}
);
