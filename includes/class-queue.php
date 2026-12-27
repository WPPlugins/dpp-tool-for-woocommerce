<?php
/**
 * Background queue on top of Action Scheduler (bundled with WooCommerce).
 *
 * @package DppTool\Woo
 */

namespace DppTool\Woo;

defined( 'ABSPATH' ) || exit;

/**
 * One pending action per product at most, spaced so that a bulk run stays under
 * the hourly request budget of the merchant's DPP-Tool plan.
 */
class Queue {

	const HOOK        = 'dpptool_wc_sync_product';
	const GROUP       = 'dpp-tool';
	const SLOT_OPTION = 'dpptool_wc_next_slot';
	const PAUSE_KEY   = 'dpptool_wc_paused_until';

	/**
	 * Requests per hour the plugin allows itself.
	 *
	 * @var int
	 */
	private $per_hour;

	/**
	 * Constructor.
	 *
	 * @param int $per_hour Budget; the lowest paid DPP-Tool plan allows 120 an hour.
	 */
	public function __construct( $per_hour = 100 ) {
		$this->per_hour = max( 1, (int) $per_hour );
	}

	/**
	 * Whether Action Scheduler is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_has_scheduled_action' );
	}

	/**
	 * Queue a product sync. Does nothing when one is already pending for the product.
	 *
	 * @param int  $product_id Product id.
	 * @param int  $delay      Minimum delay in seconds.
	 * @param bool $is_retry   Called from the running action of this product, which
	 *                         Action Scheduler still counts as scheduled.
	 * @return bool Whether a new action was scheduled.
	 */
	public function enqueue( $product_id, $delay = 0, $is_retry = false ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 || ! self::available() ) {
			return false;
		}
		if ( ! $is_retry && $this->is_pending( $product_id ) ) {
			return false;
		}
		$at = $this->next_slot( time() + max( 0, (int) $delay ) );
		as_schedule_single_action( $at, self::HOOK, array( $product_id ), self::GROUP, ! $is_retry );
		return true;
	}

	/**
	 * Whether a sync is already waiting for this product.
	 *
	 * @param int $product_id Product id.
	 * @return bool
	 */
	public function is_pending( $product_id ) {
		return self::available() && as_has_scheduled_action( self::HOOK, array( (int) $product_id ), self::GROUP );
	}

	/**
	 * Reserve the next free slot at or after $earliest, one slot every
	 * 3600 / per_hour seconds.
	 *
	 * @param int $earliest Unix time.
	 * @return int Unix time.
	 */
	public function next_slot( $earliest ) {
		$paused_until = $this->paused_until();
		$slot         = max( (int) $earliest, (int) get_option( self::SLOT_OPTION, 0 ), $paused_until );
		$interval     = (int) ceil( 3600 / $this->per_hour );
		update_option( self::SLOT_OPTION, $slot + $interval, false );
		return $slot;
	}

	/**
	 * Pause every API call until a given time (after a 429).
	 *
	 * @param int $seconds Seconds from now.
	 * @return void
	 */
	public function pause( $seconds ) {
		$until = time() + max( 1, (int) $seconds );
		set_transient( self::PAUSE_KEY, $until, max( 1, (int) $seconds ) );
	}

	/**
	 * Unix time until which calls are paused, 0 when not paused.
	 *
	 * @return int
	 */
	public function paused_until() {
		$until = (int) get_transient( self::PAUSE_KEY );
		return $until > time() ? $until : 0;
	}

	/**
	 * Remove every pending action of the plugin (deactivation, uninstall).
	 *
	 * @return void
	 */
	public static function clear_all() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, null, self::GROUP );
		}
		delete_option( self::SLOT_OPTION );
		delete_transient( self::PAUSE_KEY );
	}
}
