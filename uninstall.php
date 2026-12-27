<?php
/**
 * Uninstall: remove everything the plugin stored in WordPress.
 *
 * Passports already published in DPP-Tool are not touched: they belong to the
 * merchant's DPP-Tool account and printed QR codes keep working.
 *
 * @package DppTool\Woo
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/autoload.php';

delete_option( \DppTool\Woo\Settings::OPTION );
delete_option( \DppTool\Woo\Key_Store::OPTION );
delete_option( \DppTool\Woo\Sync::AUTH_FAILED_OPTION );
delete_option( \DppTool\Woo\Queue::SLOT_OPTION );
delete_transient( \DppTool\Woo\Queue::PAUSE_KEY );

// Connection test messages, one short-lived transient per user.
global $wpdb;
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-off cleanup on uninstall.
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_dpptool_wc_test_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_dpptool_wc_test_' ) . '%'
	)
);

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( \DppTool\Woo\Queue::HOOK, null, \DppTool\Woo\Queue::GROUP );
}

foreach ( \DppTool\Woo\Sync::meta_keys() as $dpptool_wc_meta_key ) {
	delete_post_meta_by_key( $dpptool_wc_meta_key );
}
