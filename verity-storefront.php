<?php
/**
 * Plugin Name:          Verity
 * Plugin URI:           https://ask-verity.com/integrations/woocommerce
 * Description:          Adds the Verity Pixel, site search and website chat tags to your store. Nothing loads until you enter a site key and switch a feature on.
 * Version:              0.5.1
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * WC requires at least: 9.0
 * WC tested up to:      11.3
 * Author:               Verity
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          verity
 *
 * @package Verity_Storefront
 */

/*
 * This file must stay parse-safe on old PHP (5.6) up to the version guard: no
 * scalar type hints, no `??`, no short closures, no `::class`. A too-old host
 * then gets an admin notice instead of a fatal error. Real code lives in
 * includes/ and is loaded only after the guard.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VERITY_STOREFRONT_VERSION', '0.5.1' );
define( 'VERITY_STOREFRONT_FILE', __FILE__ );
define( 'VERITY_STOREFRONT_DIR', plugin_dir_path( __FILE__ ) );
define( 'VERITY_STOREFRONT_MIN_PHP', '7.4' );
define( 'VERITY_STOREFRONT_MIN_WP', '6.5' );

/**
 * Whether this host meets the minimum PHP and WordPress versions.
 *
 * @return bool
 */
function verity_storefront_requirements_met() {
	if ( version_compare( PHP_VERSION, VERITY_STOREFRONT_MIN_PHP, '<' ) ) {
		return false;
	}
	return version_compare( get_bloginfo( 'version' ), VERITY_STOREFRONT_MIN_WP, '<' ) === false;
}

/**
 * Admin notice shown when the host is too old; the plugin then loads nothing else.
 *
 * @return void
 */
function verity_storefront_requirements_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$message = sprintf(
		/* translators: 1: required PHP version, 2: required WordPress version, 3: current PHP version, 4: current WordPress version. */
		__( 'Verity needs PHP %1$s and WordPress %2$s or newer (this site runs PHP %3$s and WordPress %4$s). The plugin is inactive until the site is updated.', 'verity' ),
		VERITY_STOREFRONT_MIN_PHP,
		VERITY_STOREFRONT_MIN_WP,
		PHP_VERSION,
		get_bloginfo( 'version' )
	);
	echo '<div class="notice notice-error"><p>' . esc_html( $message ) . '</p></div>';
}

if ( ! verity_storefront_requirements_met() ) {
	add_action( 'admin_notices', 'verity_storefront_requirements_notice' );
	return;
}

/**
 * Declares compatibility with WooCommerce's order tables (HPOS) and the
 * cart/checkout blocks. Both are true: the conversions module writes order
 * meta only through the order object (never post meta) and hooks the block
 * checkout through the Store API's own action.
 *
 * @return void
 */
function verity_storefront_declare_wc_compatibility() {
	$features_util = 'Automattic\WooCommerce\Utilities\FeaturesUtil';
	if ( ! class_exists( $features_util ) ) {
		return;
	}
	call_user_func( array( $features_util, 'declare_compatibility' ), 'custom_order_tables', VERITY_STOREFRONT_FILE, true );
	call_user_func( array( $features_util, 'declare_compatibility' ), 'cart_checkout_blocks', VERITY_STOREFRONT_FILE, true );
}
add_action( 'before_woocommerce_init', 'verity_storefront_declare_wc_compatibility' );

require_once VERITY_STOREFRONT_DIR . 'includes/class-log.php';
require_once VERITY_STOREFRONT_DIR . 'includes/class-validation.php';
require_once VERITY_STOREFRONT_DIR . 'includes/class-settings.php';

require_once VERITY_STOREFRONT_DIR . 'includes/class-tag-attributes.php';
require_once VERITY_STOREFRONT_DIR . 'includes/class-tags.php';

require_once VERITY_STOREFRONT_DIR . 'includes/conversions/class-conversions-settings.php';

Verity_Storefront_Settings::init();
Verity_Storefront_Tags::init();
Verity_Storefront_Conversions_Settings::init();

// Shop events (a WooCommerce module, ADR-0641): product views, checkout
// starts and purchases printed at render, cart changes captured on the server
// and delivered to the Pixel in the visitor's next response. Its hooks are
// added only while "Send shop events" is on and the Pixel tag can render.
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-cart-events-settings.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-cart-events-builder.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-product-category.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-cart-events-queue.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-cart-snapshot.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-cart-recovery.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-cart-events.php';
require_once VERITY_STOREFRONT_DIR . 'includes/cart-events/class-identify.php';
Verity_Storefront_Cart_Events_Settings::init();
// The recovery link is opened only on a store with a valid site key: a
// store that never set the plugin up handles no ?vrt_cart= at all.
Verity_Storefront_Cart_Recovery::init(
	Verity_Storefront_Cart_Events_Settings::recovery_link()
	&& null !== Verity_Storefront_Validation::site_key( Verity_Storefront_Settings::get_options()['site_key'] ?? null )
);
Verity_Storefront_Cart_Events::init(
	Verity_Storefront_Cart_Events::should_run( Verity_Storefront_Settings::get_options(), Verity_Storefront_Cart_Events_Settings::enabled() )
);
// Identify shoppers by e-mail (off by default): a logged-in shopper's address
// printed on a no-store page; the checkout field is read by wc1.js.
Verity_Storefront_Identify::init(
	Verity_Storefront_Cart_Events::should_run( Verity_Storefront_Settings::get_options(), Verity_Storefront_Cart_Events_Settings::enabled() )
	&& Verity_Storefront_Cart_Events_Settings::identify()
);

// The visitor id cookie (plan 2026-12-12): the Pixel asks this store to set
// `_vrt_id` from the server after consent, through one wc-ajax POST. Hooked
// under the same condition the Pixel tag renders under; without WooCommerce
// the action never fires and the tag names no endpoint.
require_once VERITY_STOREFRONT_DIR . 'includes/class-visitor-cookie.php';
Verity_Storefront_Visitor_Cookie::init(
	Verity_Storefront_Cart_Events::should_run( Verity_Storefront_Settings::get_options(), true )
);

// Server-side conversions (a WooCommerce module): its checkout hooks are
// added only while "Send orders server-side" is on; the purchase on the
// order-received page while that switch or shop events is on.
// WooCommerce loads after this plugin (alphabetical order), so its presence
// is not tested here; without it those hooks never fire.
require_once VERITY_STOREFRONT_DIR . 'includes/conversions/class-conversions-carrier.php';
require_once VERITY_STOREFRONT_DIR . 'includes/conversions/class-conversions.php';
Verity_Storefront_Conversions::init(
	Verity_Storefront_Conversions_Settings::enabled(),
	Verity_Storefront_Cart_Events::should_run( Verity_Storefront_Settings::get_options(), Verity_Storefront_Cart_Events_Settings::enabled() )
);

/**
 * Adds a Settings link to the plugin's row on the Plugins screen.
 *
 * @param array $links The row's action links.
 * @return array
 */
function verity_storefront_action_links( $links ) {
	$url = admin_url( 'options-general.php?page=' . Verity_Storefront_Settings::PAGE );
	array_unshift(
		$links,
		'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'verity' ) . '</a>'
	);
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'verity_storefront_action_links' );
