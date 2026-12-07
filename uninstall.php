<?php
/**
 * Removes the plugin's options, and the conversions module's order meta, when
 * the plugin is deleted.
 *
 * @package Verity_Storefront
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * The options this plugin stores, per site.
 *
 * @return string[]
 */
function verity_storefront_uninstall_options() {
	return array( 'verity_storefront_tags', 'verity_storefront_conversions', 'verity_storefront_cart_events' );
}

require_once __DIR__ . '/includes/conversions/class-conversions-carrier.php';

/**
 * The order meta keys the conversions module writes: the carrier's own list
 * (one list, shared with the eraser) and the purchase-rendered marker
 * (Verity_Storefront_Conversions::PURCHASE_RENDERED).
 *
 * @return string[]
 */
function verity_storefront_uninstall_order_meta_keys() {
	return array_merge(
		Verity_Storefront_Conversions_Carrier::meta_keys(),
		array( '_verity_storefront_purchase_rendered' )
	);
}

/**
 * Deletes the conversions module's order meta on the current site. Once the
 * plugin is gone its privacy eraser is gone too, so click ids left on orders
 * could no longer be erased per person. Both order stores are cleared: post
 * meta (legacy storage, and HPOS compatibility sync writes it too) and the
 * HPOS meta table when it exists. WooCommerce may not be loaded at uninstall,
 * so this goes through $wpdb, not the order API.
 *
 * @return void
 */
function verity_storefront_uninstall_order_meta() {
	global $wpdb;
	$keys         = verity_storefront_uninstall_order_meta_keys();
	$placeholders = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
	$tables       = array( $wpdb->postmeta );
	$hpos_meta    = $wpdb->prefix . 'wc_orders_meta';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one-time uninstall check whether the HPOS meta table exists; nothing to cache.
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hpos_meta ) ) ) === $hpos_meta ) {
		$tables[] = $hpos_meta;
	}
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one-time uninstall bulk delete; WooCommerce may not be loaded; the table is a bound %i identifier (WP 6.2+), every key a bound placeholder.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key IN ({$placeholders})", array_merge( array( $table ), $keys ) ) );
	}
}

/**
 * Deletes the plugin's options and order meta on the current site.
 *
 * @return void
 */
function verity_storefront_uninstall_site() {
	foreach ( verity_storefront_uninstall_options() as $verity_storefront_option ) {
		delete_option( $verity_storefront_option );
	}
	verity_storefront_uninstall_order_meta();
}

if ( is_multisite() ) {
	$verity_storefront_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $verity_storefront_site_ids as $verity_storefront_site_id ) {
		switch_to_blog( (int) $verity_storefront_site_id );
		verity_storefront_uninstall_site();
		restore_current_blog();
	}
} else {
	verity_storefront_uninstall_site();
}
