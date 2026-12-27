<?php
/**
 * Plugin Name:       DPP-Tool for WooCommerce
 * Plugin URI:        https://dpp-tool.com/en/api-docs/
 * Description:       Create and update digital product passports for your WooCommerce products through your DPP-Tool account, and show the passport link and QR code on the product page.
 * Version:           0.1.3
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            DPP-Tool
 * Author URI:        https://dpp-tool.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dpp-tool-for-woocommerce
 * Domain Path:       /languages
 * WC requires at least: 9.2
 * WC tested up to:   11.4
 *
 * @package DppTool\Woo
 */

defined( 'ABSPATH' ) || exit;

define( 'DPPTOOL_WC_VERSION', '0.1.3' );
define( 'DPPTOOL_WC_FILE', __FILE__ );
define( 'DPPTOOL_WC_DIR', plugin_dir_path( __FILE__ ) );
define( 'DPPTOOL_WC_URL', plugin_dir_url( __FILE__ ) );

require_once DPPTOOL_WC_DIR . 'includes/autoload.php';

/*
 * Declare compatibility with WooCommerce features the plugin does not touch:
 * it never reads or writes orders (HPOS) and never changes cart or checkout (blocks).
 */
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', DPPTOOL_WC_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', DPPTOOL_WC_FILE, true );
		}
	}
);

// Pending syncs are dropped on deactivation; nothing is changed in DPP-Tool.
register_deactivation_hook( __FILE__, array( '\DppTool\Woo\Queue', 'clear_all' ) );

add_action(
	'plugins_loaded',
	static function () {
		\DppTool\Woo\Plugin::instance()->boot();
	}
);
