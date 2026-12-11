<?php
/**
 * The plugin's one error log.
 *
 * @package Verity_Storefront
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes a swallowed error to WooCommerce's log (WooCommerce → Status → Logs,
 * source "verity-storefront") when WooCommerce is active, where a store owner
 * looks. Without WooCommerce it goes to the PHP error log only while WP_DEBUG
 * is on. A line names the error's class, never a setting, cart, order or user
 * value.
 */
final class Verity_Storefront_Log {

	/** The WooCommerce log source. */
	const SOURCE = 'verity-storefront';

	/**
	 * Logs one line.
	 *
	 * @param string $line The line (class names only).
	 * @return void
	 */
	public static function error( string $line ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			$logger = wc_get_logger();
			if ( is_object( $logger ) && method_exists( $logger, 'error' ) ) {
				$logger->error( $line, array( 'source' => self::SOURCE ) );
				return;
			}
		}
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- only with WP_DEBUG on and no WooCommerce logger; class names only.
			error_log( $line );
		}
	}
}
