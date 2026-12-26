<?php
/**
 * Affynor Connect for WooCommerce — uninstall.
 * Removes the API key, options and Affynor webhooks.
 *
 * @package Affynor_Connect
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

// 1) Remove only this plugin's webhooks, with no API credentials or network
// request to the store itself. Support WooCommerce already being disabled.
$affynor_connect_cleanup_native = false; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
if ( class_exists( 'WC_Data_Store' ) && function_exists( 'wc_get_webhook' ) ) {
	try {
		$affynor_store = WC_Data_Store::load( 'webhook' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		foreach ( $affynor_store->get_webhooks_ids() as $affynor_id ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			$affynor_hook = wc_get_webhook( (int) $affynor_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
			if ( $affynor_hook && 'https://affynor.com/woo-webhook' === $affynor_hook->get_delivery_url()
				&& in_array( $affynor_hook->get_topic(), array( 'order.created', 'order.updated', 'product.created', 'product.updated' ), true )
				&& 0 === strpos( $affynor_hook->get_name(), 'Affynor ' ) ) {
				$affynor_hook->delete( true );
			}
		}
		$affynor_connect_cleanup_native = true;
	} catch ( Throwable $affynor_error ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
		$affynor_connect_cleanup_native = false;
	}
}
if ( ! $affynor_connect_cleanup_native ) {
	// WooCommerce has stored webhooks in wc_webhooks since 3.3. Restrict the
	// fallback to the exact destination, four topics and plugin-created names.
	$affynor_connect_hooks_table = $wpdb->prefix . 'wc_webhooks'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
	$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE delivery_url = %s AND name LIKE %s AND topic IN (%s, %s, %s, %s)', $affynor_connect_hooks_table, 'https://affynor.com/woo-webhook', 'Affynor %', 'order.created', 'order.updated', 'product.created', 'product.updated' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall fallback for this plugin's own webhooks.
}

// 2) Delete the WooCommerce API key.
$affynor_table = $wpdb->prefix . 'woocommerce_api_keys'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
$wpdb->delete( $affynor_table, array( 'description' => 'Affynor Connect' ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// 3) Delete options.
delete_option( 'affynor_connect_consumer_key' );
delete_option( 'affynor_connect_consumer_secret' );
delete_option( 'affynor_connect_pixel_secret' );
delete_option( 'affynor_connect_install_token' );
delete_option( 'affynor_connect_disconnect_lock' );
delete_option( 'affynor_connect_key_migration_013' );
