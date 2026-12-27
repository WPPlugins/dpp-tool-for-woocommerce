<?php
/**
 * Plugin bootstrap.
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the services together once WooCommerce is loaded.
 */
class Plugin {

	/**
	 * Instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Queue.
	 *
	 * @var Queue|null
	 */
	private $queue = null;

	/**
	 * Singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Start.
	 *
	 * @return void
	 */
	public function boot() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'missing_woocommerce' ) );
			return;
		}

		$settings    = Settings::get();
		$this->queue = new Queue( (int) $settings['per_hour'] );

		add_action( Queue::HOOK, array( $this, 'run_queued' ) );

		( new Frontend( $settings ) )->register();

		if ( is_admin() ) {
			( new Settings() )->register();
			( new Admin_Products( array( $this, 'sync_service' ), $this->queue ) )->register();
		} else {
			// Saves through the REST API or WP-CLI also trigger the automatic sync.
			$admin = new Admin_Products( array( $this, 'sync_service' ), $this->queue );
			add_action( 'woocommerce_update_product', array( $admin, 'maybe_auto_sync' ), 20 );
			add_action( 'woocommerce_new_product', array( $admin, 'maybe_auto_sync' ), 20 );
		}
	}

	/**
	 * Bundled French and German translations; translations from
	 * translate.wordpress.org take precedence once they exist.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'dpp-tool-for-woocommerce', false, dirname( plugin_basename( DPPTOOL_WC_FILE ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- the French and German files are bundled, not hosted on translate.wordpress.org.
	}

	/**
	 * A ready Sync service.
	 *
	 * @return Sync
	 */
	public function sync_service() {
		return new Sync( new Api_Client( Key_Store::get() ), new Field_Mapper( Settings::get() ), $this->queue );
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param int $product_id Product id.
	 * @return void
	 */
	public function run_queued( $product_id ) {
		if ( ! Key_Store::has_key() ) {
			return;
		}
		$this->sync_service()->handle_queued( (int) $product_id );
	}

	/**
	 * Notice when WooCommerce is not active: on the Plugins screen only, where it can
	 * be fixed. It goes away once WooCommerce is active.
	 *
	 * @return void
	 */
	public function missing_woocommerce() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'DPP-Tool for WooCommerce needs WooCommerce to be installed and active.', 'dpp-tool-for-woocommerce' ) . '</p></div>';
	}
}
