<?php
/**
 * Server-side conversions: the carrier onto the order, the purchase event on
 * the order-received page, the order meta in privacy exports and erasures.
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * The module's hooks (plan 2026-11-23 woo conversions §5 and §6).
 *
 * - At order creation, in the shopper's own checkout request (classic
 *   `woocommerce_checkout_create_order`, block / Store API
 *   `woocommerce_store_api_checkout_update_order_from_request`), the carrier
 *   cookie is validated (Verity_Storefront_Conversions_Carrier) and written
 *   to order meta `_vrt_*` through the order object, so it lands in the
 *   order tables (HPOS) or post meta, whichever the store uses. WooCommerce
 *   saves the order after both hooks. Verity reads the meta from the REST
 *   order and the webhook payload.
 * - On the order-received page (`woocommerce_thankyou`) the Pixel's public
 *   `vrt('track', 'purchase', …)` is printed once per paid order, with the
 *   order id as `transaction_id`, so the browser Purchase and Verity's
 *   server-side Purchase deduplicate, the order lines as `items` (plan
 *   2026-11-23 woo cart events D4) and an event id derived from the order
 *   (purchase_event_id), so two loads that both print still end as one
 *   Pixel row. This renderer runs while "Send orders server-side" or "Send
 *   shop events" is on. The plugin owns that page on every load, printed or
 *   not, paid or not (page_owns_purchase; the Pixel's dataLayer mirror stays
 *   muted there, plan 2026-12-25 a Woo purchase counts once). The page
 *   carries one visitor's order, so it is decided uncacheable at
 *   `template_redirect`; without that decision (headers already sent, a
 *   thank-you page on another URL) the purchase prints without items, as
 *   before shop events.
 * - The `_vrt_*` order meta is personal data (click ids): it joins
 *   WordPress's personal data export and erasure.
 *
 * No outbound request, no REST route, no AJAX, no cron, no table, no secret.
 * The cookie value is never printed or logged.
 */
final class Verity_Storefront_Conversions {

	/** Order meta: the purchase event was printed on the order-received page. */
	const PURCHASE_RENDERED = '_verity_storefront_purchase_rendered';

	/**
	 * Order statuses that are never a purchase (woo_order.py NOT_PAID_STATUSES):
	 * the page shows them too (a failed payment), the event does not.
	 */
	const NOT_PAID_STATUSES = array( 'pending', 'failed', 'cancelled', 'checkout-draft', 'trash' );

	/** Orders per page of a privacy export or erasure (WooCommerce's own page size). */
	const PRIVACY_PAGE_SIZE = 10;

	/**
	 * Whether this page was decided uncacheable for the purchase (set at
	 * template_redirect): only then does the purchase carry its items.
	 *
	 * @var bool
	 */
	private static $page_no_store = false;

	/**
	 * Whether the plugin owns this page's purchase, as decided at
	 * template_redirect (null: not decided in this request). Kept so the
	 * cache decision and the Pixel tag read one answer per request.
	 *
	 * @var bool|null
	 */
	private static $page_purchase = null;

	/**
	 * Whether an error was already logged in this request.
	 *
	 * @var bool
	 */
	private static $logged = false;

	/**
	 * Hooks the checkout carrier when "Send orders server-side" is on, the
	 * purchase renderer (and its page decision) when either that switch or
	 * the shop events module runs, and the privacy part always, since order
	 * meta written while the switch was on stays personal data after it is
	 * switched off.
	 *
	 * @param bool $enabled     Whether "Send orders server-side" is on.
	 * @param bool $shop_events Whether the shop events module runs (Verity_Storefront_Cart_Events::should_run).
	 * @return void
	 */
	public static function init( bool $enabled, bool $shop_events = false ) {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		if ( $enabled ) {
			add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'copy_carrier' ), 10, 1 );
			add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'copy_carrier' ), 10, 1 );
		}
		if ( $enabled || $shop_events ) {
			add_action( 'template_redirect', array( __CLASS__, 'decide_page' ), 1000 );
			add_action( 'woocommerce_thankyou', array( __CLASS__, 'render_purchase' ), 10, 1 );
		}
	}

	/**
	 * Forgets the request state (tests; a new request starts empty anyway).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$page_no_store = false;
		self::$page_purchase = null;
		self::$logged        = false;
	}

	/**
	 * Copies the carrier onto the order (both checkout hooks). The keys this
	 * module writes are removed first, so an order re-submitted from a
	 * checkout draft carries the visitor's current state, never an older one.
	 *
	 * @param mixed $order The order (WC_Order).
	 * @return void
	 */
	public static function copy_carrier( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'update_meta_data' ) ) {
			return;
		}
		// Sanitized as it is read, then validated value by value against the
		// fixed patterns in Verity_Storefront_Conversions_Carrier::parse(). A
		// value the Pixel writes holds none of the characters
		// sanitize_text_field() removes, so it changes no accepted value.
		$raw  = isset( $_COOKIE[ Verity_Storefront_Conversions_Carrier::COOKIE ] ) && is_string( $_COOKIE[ Verity_Storefront_Conversions_Carrier::COOKIE ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ Verity_Storefront_Conversions_Carrier::COOKIE ] ) )
			: null;
		$meta = Verity_Storefront_Conversions_Carrier::parse( $raw, time() );
		foreach ( Verity_Storefront_Conversions_Carrier::meta_keys() as $key ) {
			$order->delete_meta_data( $key );
		}
		foreach ( $meta as $key => $value ) {
			$order->update_meta_data( $key, $value );
		}
	}

	/**
	 * Whether the purchase of this order is still to be printed: an order,
	 * not printed before, and a status that is a purchase. The print only:
	 * whether the page is the plugin's is received_order().
	 *
	 * @param mixed $order The order (WC_Order), or false.
	 * @return bool
	 */
	private static function will_render( $order ) {
		return is_object( $order )
			&& method_exists( $order, 'get_meta' )
			&& '' === (string) $order->get_meta( self::PURCHASE_RENDERED )
			&& ! in_array( (string) $order->get_status(), self::NOT_PAID_STATUSES, true );
	}

	/**
	 * The order of this order-received page, or null: on the order-received
	 * endpoint, the order of the `order-received` query var whose key matches
	 * the `key` query arg (WooCommerce's own check before it fires
	 * `woocommerce_thankyou`), owned by the viewer when it has a customer
	 * (WooCommerce asks anyone else to log in and prints no order). Printed
	 * before or not, paid or not: the plugin owns the purchase of this page
	 * on every load, so a reload (Mollie's return in a second session, a
	 * refresh) is never counted again by the dataLayer mirror. Whether the
	 * purchase is printed on this load is will_render(). Read from the
	 * request alone, so it answers the same at template_redirect (the cache
	 * decision) and at wp_head priority 1 (the Pixel tag's
	 * `data-commerce-events`).
	 *
	 * @return object|null
	 */
	public static function received_order() {
		try {
			if ( ! function_exists( 'is_wc_endpoint_url' ) || ! function_exists( 'wc_get_order' ) || ! is_wc_endpoint_url( 'order-received' ) ) {
				return null;
			}
			$order_id = absint( get_query_var( 'order-received' ) );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce's own order key check: compared with hash_equals, never stored or printed.
			$key = isset( $_GET['key'] ) && is_string( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
			if ( $order_id <= 0 || '' === $key ) {
				return null;
			}
			$order = wc_get_order( $order_id );
			if ( ! is_object( $order ) || ! method_exists( $order, 'get_order_key' ) || ! hash_equals( (string) $order->get_order_key(), $key ) ) {
				return null;
			}
			$customer = method_exists( $order, 'get_customer_id' ) ? (int) $order->get_customer_id() : 0;
			if ( $customer > 0 && (int) get_current_user_id() !== $customer ) {
				return null;
			}
			return method_exists( $order, 'get_meta' ) ? $order : null;
		} catch ( \Throwable $e ) {
			self::log( $e );
			return null;
		}
	}

	/**
	 * Whether the plugin owns this page's purchase (an order-received page
	 * of a valid order, received_order()): the decision made at
	 * template_redirect, or (not decided in this request) the predicate now.
	 * The Pixel tag's `data-commerce-events` reads this (Verity_Storefront_Tags::commerce_events,
	 * which also checks that the renderer runs).
	 *
	 * @return bool
	 */
	public static function page_owns_purchase(): bool {
		if ( null !== self::$page_purchase ) {
			return self::$page_purchase;
		}
		return null !== self::received_order();
	}

	/**
	 * `template_redirect` (late, after any redirect): the plugin's
	 * order-received page carries one visitor's order (its lines, and a
	 * `data-commerce-events` value of its own), so it is marked uncacheable
	 * here, before any output (the shop events module's own no-store rule),
	 * on every load. Headers already sent: the purchase prints without
	 * items.
	 *
	 * @return void
	 */
	public static function decide_page() {
		try {
			self::$page_purchase = null !== self::received_order();
			if ( self::$page_purchase && class_exists( 'Verity_Storefront_Cart_Events' ) ) {
				self::$page_no_store = Verity_Storefront_Cart_Events::send_no_store();
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Prints the purchase event once per order on the order-received page.
	 * WooCommerce fires this hook only after it checked the order key (and,
	 * on the block page, the viewer's permission).
	 *
	 * @param mixed $order_id The order id.
	 * @return void
	 */
	public static function render_purchase( $order_id ) {
		try {
			$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : false;
			if ( ! self::will_render( $order ) ) {
				return;
			}
			// Only where the Pixel tag (and its queue stub) is on the page.
			$plan = Verity_Storefront_Tags::plan( Verity_Storefront_Settings::get_options(), Verity_Storefront_Tags::context() );
			if ( ! isset( $plan['pixel']['src'] ) ) {
				return;
			}
			$props = self::purchase_props( $order, self::$page_no_store );
			if ( null === $props ) {
				return;
			}
			$order->update_meta_data( self::PURCHASE_RENDERED, '1' );
			$order->save();
			Verity_Storefront_Cart_Events::print_script(
				array(
					array(
						'name'  => 'purchase',
						'props' => $props,
						'id'    => self::purchase_event_id( $order->get_id() ),
					),
				)
			);
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * The Pixel event id of an order's purchase: sha256 of `purchase|<order
	 * id>` shaped as a UUIDv4 (the collect service accepts only that shape;
	 * the Shopify web pixel's eventIdFromHash does the same with the
	 * checkout token). Two loads that both print, before either saved
	 * PURCHASE_RENDERED, send the same id, and Pixel staging keeps one row
	 * per (site_key, verity_id, event_id). Not a secret: the order id is in
	 * `transaction_id` next to it.
	 *
	 * @param int $order_id The order id.
	 * @return string
	 */
	public static function purchase_event_id( $order_id ) {
		$h     = substr( hash( 'sha256', 'purchase|' . (string) (int) $order_id ), 0, 32 );
		$h[12] = '4';
		$h[16] = substr( '89ab', hexdec( $h[16] ) & 3, 1 );
		return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
	}

	/**
	 * The purchase props (Verity_Storefront_Cart_Events_Builder, `purchase`),
	 * or null when an input is outside its shape: the order's own currency,
	 * `transaction_id` = the order id (never the order number), `value` = the
	 * order total (the value the server-side Purchase deduplicates against),
	 * and with `$with_items` the order lines. The Pixel records it as its own `purchase` event and,
	 * after marketing consent, passes it to the ad tags it runs: Meta
	 * `Purchase` with `eventID` = `transaction_id` and Pinterest `checkout`
	 * with `event_id` = `transaction_id` (packages/pixel-sdk/src/vendortags.ts).
	 *
	 * @param object $order      The order (WC_Order).
	 * @param bool   $with_items Whether to add the order lines.
	 * @return array|null
	 */
	public static function purchase_props( $order, $with_items ) {
		$total = $order->get_total();
		return Verity_Storefront_Cart_Events_Builder::props(
			'purchase',
			$order->get_currency(),
			function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
			Verity_Storefront_Cart_Events_Settings::content_id_format(),
			$with_items ? self::order_lines( $order ) : array(),
			$order->get_id(),
			is_numeric( $total ) ? (float) $total : null
		);
	}

	/**
	 * The order's product lines as builder lines: the variation id else the
	 * product id, the SKU, the name, the unit price ex tax before discount
	 * (line subtotal / quantity, as woo_order.py sends it server-side), the
	 * quantity, the parent product's category path and, for a variation that
	 * still exists, its variant.
	 *
	 * @param object $order The order (WC_Order).
	 * @return array<int, array<string, mixed>>
	 */
	private static function order_lines( $order ) {
		if ( ! method_exists( $order, 'get_items' ) ) {
			return array();
		}
		$items = $order->get_items();
		$lines = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! is_object( $item ) || ! method_exists( $item, 'get_product_id' ) || ! method_exists( $item, 'get_quantity' ) || ! method_exists( $item, 'get_subtotal' ) ) {
				continue;
			}
			$quantity = (int) $item->get_quantity();
			$subtotal = $item->get_subtotal();
			$product  = method_exists( $item, 'get_product' ) ? $item->get_product() : null;
			$sku      = is_object( $product ) && method_exists( $product, 'get_sku' ) ? $product->get_sku() : '';
			$parent   = (int) $item->get_product_id();
			$vid      = method_exists( $item, 'get_variation_id' ) ? (int) $item->get_variation_id() : 0;
			$lines[]  = array(
				'product_id'   => $parent,
				'variation_id' => $vid,
				'sku'          => is_string( $sku ) ? $sku : '',
				'name'         => Verity_Storefront_Cart_Events::name( method_exists( $item, 'get_name' ) ? $item->get_name() : '' ),
				'price'        => ( $quantity > 0 && is_numeric( $subtotal ) ) ? (float) $subtotal / $quantity : null,
				'quantity'     => $quantity,
				'category'     => Verity_Storefront_Product_Category::of( $parent ),
				'variant'      => $vid > 0 ? Verity_Storefront_Product_Category::variant( $product ) : null,
			);
		}
		return $lines;
	}

	/**
	 * Logs an error once per request, class name only (the class-tags.php rule).
	 *
	 * @param \Throwable $e The error.
	 * @return void
	 */
	private static function log( \Throwable $e ) {
		if ( self::$logged ) {
			return;
		}
		self::$logged = true;
		Verity_Storefront_Log::error( 'verity-storefront: purchase event failed: ' . get_class( $e ) );
	}

	/**
	 * Adds the order meta exporter.
	 *
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['verity-storefront-conversions'] = array(
			'exporter_friendly_name' => __( 'Verity click and consent data on orders', 'verity' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Adds the order meta eraser.
	 *
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['verity-storefront-conversions'] = array(
			'eraser_friendly_name' => __( 'Verity click and consent data on orders', 'verity' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * One page of a person's orders, found as WooCommerce's own privacy tools
	 * find them: by billing e-mail and by the account with that e-mail.
	 *
	 * @param string $email The person's e-mail address.
	 * @param int    $page  1-based page.
	 * @return array
	 */
	private static function orders_of( $email, $page ) {
		if ( ! function_exists( 'wc_get_orders' ) || ! is_string( $email ) || '' === $email ) {
			return array();
		}
		$customer = array( $email );
		$user     = get_user_by( 'email', $email );
		if ( $user instanceof WP_User ) {
			$customer[] = (int) $user->ID;
		}
		$orders = wc_get_orders(
			array(
				'limit'    => self::PRIVACY_PAGE_SIZE,
				'page'     => max( 1, (int) $page ),
				'customer' => $customer,
			)
		);
		return is_array( $orders ) ? $orders : array();
	}

	/**
	 * The personal data exporter: per order, the `_vrt_*` meta it holds.
	 *
	 * @param string $email The person's e-mail address.
	 * @param int    $page  1-based page.
	 * @return array
	 */
	public static function export( $email, $page = 1 ) {
		$orders = self::orders_of( $email, $page );
		$items  = array();
		foreach ( $orders as $order ) {
			$data = array();
			foreach ( Verity_Storefront_Conversions_Carrier::meta_keys() as $key ) {
				$value = (string) $order->get_meta( $key );
				if ( '' !== $value ) {
					$data[] = array(
						'name'  => $key,
						'value' => $value,
					);
				}
			}
			if ( array() !== $data ) {
				$items[] = array(
					'group_id'    => 'verity-storefront-conversions',
					'group_label' => __( 'Verity click and consent data on orders', 'verity' ),
					'item_id'     => 'order-' . $order->get_id(),
					'data'        => $data,
				);
			}
		}
		return array(
			'data' => $items,
			'done' => count( $orders ) < self::PRIVACY_PAGE_SIZE,
		);
	}

	/**
	 * The personal data eraser: removes the `_vrt_*` meta from the person's
	 * orders. The orders themselves stay (WooCommerce's own eraser decides
	 * about those). This reaches only the store's copy: what Verity already
	 * received with an order has no per-person erasure for WooCommerce yet
	 * (docs/plans-pending/2026-11-14-woo-and-magento-have-no-per-person-erasure.md).
	 *
	 * @param string $email The person's e-mail address.
	 * @param int    $page  1-based page.
	 * @return array
	 */
	public static function erase( $email, $page = 1 ) {
		$orders  = self::orders_of( $email, $page );
		$removed = false;
		foreach ( $orders as $order ) {
			$found = false;
			foreach ( Verity_Storefront_Conversions_Carrier::meta_keys() as $key ) {
				if ( '' !== (string) $order->get_meta( $key ) ) {
					$order->delete_meta_data( $key );
					$found = true;
				}
			}
			if ( $found ) {
				$order->save();
				$removed = true;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => $removed
				? array( __( 'Verity click and consent data was removed from this store\'s orders. The copy Verity already received with these orders is not erased by this tool: forward the erasure request to Verity as well.', 'verity' ) )
				: array(),
			'done'           => count( $orders ) < self::PRIVACY_PAGE_SIZE,
		);
	}
}
