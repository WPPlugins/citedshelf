<?php
/**
 * Plugin Name:       CitedShelf
 * Description:       See whether ChatGPT, Gemini and Perplexity recommend your products, get a free AI-shopping readiness score, and fix weak product data in one click.
 * Version:           1.0.2
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            CitedShelf
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       citedshelf
 * WC requires at least: 8.0
 * WC tested up to:   11.2
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

define( 'CITEDSHELF_VERSION', '1.0.2' );
define( 'CITEDSHELF_FILE', __FILE__ );
define( 'CITEDSHELF_DIR', plugin_dir_path( __FILE__ ) );
define( 'CITEDSHELF_URL', plugin_dir_url( __FILE__ ) );

require_once CITEDSHELF_DIR . 'includes/class-citedshelf-settings.php';
require_once CITEDSHELF_DIR . 'includes/class-citedshelf-scanner.php';
require_once CITEDSHELF_DIR . 'includes/class-citedshelf-ai.php';
require_once CITEDSHELF_DIR . 'includes/class-citedshelf-visibility.php';
require_once CITEDSHELF_DIR . 'includes/class-citedshelf-enricher.php';
require_once CITEDSHELF_DIR . 'includes/class-citedshelf-cron.php';
require_once CITEDSHELF_DIR . 'includes/class-citedshelf-admin.php';

// Declare compatibility with WooCommerce High-Performance Order Storage.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action(
				'admin_notices',
				function () {
					echo '<div class="notice notice-error"><p>' . esc_html__( 'CitedShelf needs WooCommerce to be installed and active.', 'citedshelf' ) . '</p></div>';
				}
			);
			return;
		}
		CitedShelf_Cron::init();
		if ( is_admin() ) {
			CitedShelf_Admin::init();
		}
	}
);

// Rescore a product whenever it is saved, so scores stay current.
add_action(
	'woocommerce_update_product',
	function ( $product_id ) {
		if ( '' === get_post_meta( $product_id, CitedShelf_Scanner::META_SCORE, true ) ) {
			return; // Only products already scanned.
		}
		$product = wc_get_product( $product_id );
		if ( $product ) {
			$r = CitedShelf_Scanner::score_product( $product );
			update_post_meta( $product_id, CitedShelf_Scanner::META_SCORE, $r['score'] );
			update_post_meta( $product_id, CitedShelf_Scanner::META_ISSUES, $r['issues'] );
		}
	},
	20
);

register_activation_hook( __FILE__, array( 'CitedShelf_Cron', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CitedShelf_Cron', 'deactivate' ) );
