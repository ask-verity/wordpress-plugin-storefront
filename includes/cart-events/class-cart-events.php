<?php
/**
 * Shop events: cart changes captured on the server and delivered in the
 * visitor's next response (plan 2026-11-23 woo cart events, ADR-0641).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * The module's hooks.
 *
 * Capture (WooCommerce's own cart actions, so every add-to-cart path counts
 * once): `woocommerce_add_to_cart`, `woocommerce_after_cart_item_quantity_update`
 * (the delta; zero is ignored), `woocommerce_remove_cart_item` (the whole line)
 * and `woocommerce_restore_cart_item` (the cart page's Undo, an add). The
 * classic `WC_Cart::add_to_cart` on a line already in the cart first sets the
 * quantity and then fires the add with the same delta: the add replaces that
 * quantity event, so one change is one event.
 *
 * Page events, printed at render (no queue):
 * - `view_item` on a product page, in `wp_head` right after the Pixel tag:
 *   the same for every visitor (id, name, price, currency), so the page stays
 *   cacheable;
 * - `begin_checkout` on the checkout form, in `wp_footer` after the queue:
 *   one visitor's cart, so the page is decided uncacheable at
 *   `template_redirect` like a page with a queue, and skipped when headers
 *   were already sent.
 *
 * The cart snapshot (`vrt('cart', …)`, Verity_Storefront_Cart_Snapshot):
 * the cart hooks set a dirty flag; the next answer carries the live cart
 * beside the queue (`cart` in the same payload), and the footer prints it as
 * `vrt('cart', …)`. Cart and checkout pages print the current cart always; a
 * logout prints `lines: []` on the next page.
 *
 * Identify (Verity_Storefront_Identify, behind its own switch): a logged-in
 * shopper's `vrt('identify', {email})` once per session and after a login,
 * printed first in the footer of a page decided no-store here, never in a
 * fragment or a Store API answer.
 *
 * The cart recovery link (Verity_Storefront_Cart_Recovery): a query-var
 * handler on `?vrt_cart=` that rebuilds the cart and redirects to the cart
 * page. It adds no table, route or AJAX action, and has its own switch.
 *
 * Delivery, take-and-clear, through the channel the next response has:
 * - a full page: decided at `template_redirect` (no-store header and
 *   DONOTCACHEPAGE before any output), printed in `wp_footer`;
 * - `wc-ajax` add_to_cart / remove_from_cart / get_refreshed_fragments: one
 *   fragment under FRAGMENT_KEY, a JSON string;
 * - the Store API cart routes: cart extension data under EXTENSION_NAMESPACE,
 *   only inside a REST request (WooCommerce also serialises the cart into the
 *   cart, checkout and mini cart page HTML, where the Pixel never reads it).
 *
 * Every callback catches everything: WooCommerce rethrows a Store API callback
 * error in debug mode, and a cart must never break over an event. An error is
 * logged once per request, class name only.
 *
 * No outbound request, no REST route, no AJAX action, no table, no cron.
 * (The plugin's one AJAX action, `wc-ajax=vrt_visitor`, is the visitor
 * cookie's, Verity_Storefront_Visitor_Cookie, not this module's.)
 */
final class Verity_Storefront_Cart_Events {

	/** The fragment key: a valid selector that matches no element. */
	const FRAGMENT_KEY = '#vrt-commerce-events';

	/** The Store API cart extension namespace. */
	const EXTENSION_NAMESPACE = 'verity-storefront';

	/** The `wc-ajax` actions whose answer the Pixel reads. */
	const WC_AJAX_ACTIONS = array( 'add_to_cart', 'remove_from_cart', 'get_refreshed_fragments' );

	/** The Cache-Control a page carrying one visitor's events gets (WooCommerce's own, with no-store). */
	const NO_STORE = 'no-cache, no-store, must-revalidate, max-age=0, private';

	/**
	 * Quantity increases captured in this request, by cart item key:
	 * [event id, delta]. An add with the same delta replaces that event.
	 *
	 * @var array<string, array{0: string, 1: int}>
	 */
	private static $increases = array();

	/**
	 * Whether this page was decided to carry the queue (template_redirect).
	 *
	 * @var bool
	 */
	private static $page_drain = false;

	/**
	 * Whether this page was decided to carry begin_checkout (template_redirect).
	 *
	 * @var bool
	 */
	private static $page_checkout = false;

	/**
	 * Whether this page was decided to carry the live cart (template_redirect).
	 *
	 * @var bool
	 */
	private static $page_cart = false;

	/**
	 * Whether this page was decided to carry a logout's `lines: []`.
	 *
	 * @var bool
	 */
	private static $page_reset = false;

	/**
	 * The identify this page was decided to carry (template_redirect): the
	 * user id and the address, or null (Verity_Storefront_Identify).
	 *
	 * @var array{0: int, 1: string}|null
	 */
	private static $page_identify = null;

	/**
	 * Whether an error was already logged in this request.
	 *
	 * @var bool
	 */
	private static $logged = false;

	/**
	 * `headers_sent`, `header` and a setcookie (wc_setcookie's signature;
	 * null: WooCommerce's own), as callables. PHP's own functions cannot
	 * be stubbed in the unit tests, so the tests pass stand-ins through
	 * use_http(); production never calls it.
	 *
	 * @var array{0: callable, 1: callable, 2: callable|null}
	 */
	private static $http = array( 'headers_sent', 'header', null );

	/**
	 * Whether the module runs: "Send shop events" on and a Pixel tag that can
	 * render (switched on, a valid site key). Pure.
	 *
	 * @param array $tag_options Verity_Storefront_Settings::get_options().
	 * @param bool  $enabled     Verity_Storefront_Cart_Events_Settings::enabled().
	 * @return bool
	 */
	public static function should_run( array $tag_options, bool $enabled ): bool {
		return $enabled
			&& ! empty( $tag_options['pixel_enabled'] )
			&& isset( $tag_options['site_key'] )
			&& null !== Verity_Storefront_Validation::site_key( $tag_options['site_key'] );
	}

	/**
	 * Hooks capture and delivery when the module runs; nothing otherwise.
	 *
	 * @param bool $run Verity_Storefront_Cart_Events::should_run().
	 * @return void
	 */
	public static function init( bool $run ) {
		if ( ! $run ) {
			return;
		}
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'on_add' ), 10, 3 );
		add_action( 'woocommerce_after_cart_item_quantity_update', array( __CLASS__, 'on_quantity' ), 10, 4 );
		add_action( 'woocommerce_remove_cart_item', array( __CLASS__, 'on_remove' ), 10, 2 );
		add_action( 'woocommerce_restore_cart_item', array( __CLASS__, 'on_restore' ), 10, 2 );
		foreach ( Verity_Storefront_Cart_Snapshot::DIRTY_HOOKS as $hook ) {
			add_action( $hook, array( __CLASS__, 'on_dirty' ), 10, 0 );
		}
		add_action( 'wp_logout', array( __CLASS__, 'on_logout' ), 10, 0 );
		add_filter( 'woocommerce_add_to_cart_fragments', array( __CLASS__, 'fragments' ), 10, 1 );
		add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_store_api' ) );
		add_action( 'template_redirect', array( __CLASS__, 'decide_page' ), 1000 );
		add_action( 'wp_head', array( __CLASS__, 'view_item' ), 2 );
		add_action( 'wp_footer', array( __CLASS__, 'footer' ), 20 );
	}

	/**
	 * Forgets the request state (tests; a new request starts empty anyway).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$increases     = array();
		self::$page_drain    = false;
		self::$page_checkout = false;
		self::$page_cart     = false;
		self::$page_reset    = false;
		self::$page_identify = null;
		self::$logged        = false;
		self::$http          = array( 'headers_sent', 'header', null );
		Verity_Storefront_Cart_Events_Queue::reset();
		Verity_Storefront_Product_Category::reset();
	}

	/**
	 * Replaces `headers_sent`, `header` and setcookie (unit tests only).
	 *
	 * @param callable      $headers_sent Returns whether headers were sent.
	 * @param callable      $header       Sends one header line.
	 * @param callable|null $setcookie    Sets a cookie (wc_setcookie's signature).
	 * @return void
	 */
	public static function use_http( callable $headers_sent, callable $header, $setcookie = null ) {
		self::$http = array( $headers_sent, $header, is_callable( $setcookie ) ? $setcookie : null );
	}

	// ---- capture ------------------------------------------------------------

	/**
	 * `woocommerce_add_to_cart`: an add of the requested quantity.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 * @param mixed $product_id    Product id (unused: the line has it).
	 * @param mixed $quantity      The quantity added.
	 * @return void
	 */
	public static function on_add( $cart_item_key, $product_id = 0, $quantity = 0 ) {
		try {
			$key   = (string) $cart_item_key;
			$delta = is_numeric( $quantity ) ? (int) $quantity : 0;
			if ( isset( self::$increases[ $key ] ) ) {
				list( $id, $increase ) = self::$increases[ $key ];
				unset( self::$increases[ $key ] );
				if ( $increase === $delta ) {
					Verity_Storefront_Cart_Events_Queue::remove( $id );
				}
			}
			self::capture( 'add_to_cart', self::cart_line( null, $key ), $delta );
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * `woocommerce_after_cart_item_quantity_update`: the delta as an add or a
	 * remove. The Store API's only signal for an add of a line already in
	 * the cart, and the cart block's and cart page's quantity change.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 * @param mixed $quantity      New quantity.
	 * @param mixed $old_quantity  Old quantity.
	 * @param mixed $cart          The cart (WC_Cart).
	 * @return void
	 */
	public static function on_quantity( $cart_item_key, $quantity = 0, $old_quantity = 0, $cart = null ) {
		try {
			if ( ! is_numeric( $quantity ) || ! is_numeric( $old_quantity ) ) {
				return;
			}
			$delta = (int) $quantity - (int) $old_quantity;
			if ( 0 === $delta ) {
				return;
			}
			$key = (string) $cart_item_key;
			$id  = self::capture( $delta > 0 ? 'add_to_cart' : 'remove_from_cart', self::cart_line( $cart, $key ), abs( $delta ) );
			if ( null !== $id && $delta > 0 ) {
				self::$increases[ $key ] = array( $id, $delta );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * `woocommerce_remove_cart_item`: fired before the line goes, so its
	 * product and quantity are still readable. A remove of the whole line.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 * @param mixed $cart          The cart (WC_Cart).
	 * @return void
	 */
	public static function on_remove( $cart_item_key, $cart = null ) {
		try {
			$item = self::cart_item( $cart, (string) $cart_item_key );
			if ( null !== $item && isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ) {
				self::capture( 'remove_from_cart', self::line( $item ), (int) $item['quantity'] );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * `woocommerce_restore_cart_item` (the cart page's Undo): the line is back
	 * in the cart at this point; an add of its quantity, so a remove and its
	 * undo net to zero.
	 *
	 * @param mixed $cart_item_key Cart item key.
	 * @param mixed $cart          The cart (WC_Cart).
	 * @return void
	 */
	public static function on_restore( $cart_item_key, $cart = null ) {
		try {
			$item = self::cart_item( $cart, (string) $cart_item_key );
			if ( null !== $item && isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ) {
				self::capture( 'add_to_cart', self::line( $item ), (int) $item['quantity'] );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * A cart hook of Verity_Storefront_Cart_Snapshot::DIRTY_HOOKS: the cart
	 * changed, the next answer carries the snapshot.
	 *
	 * @return void
	 */
	public static function on_dirty() {
		try {
			Verity_Storefront_Cart_Snapshot::mark();
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * `wp_logout`: the next page prints `lines: []`.
	 *
	 * @return void
	 */
	public static function on_logout() {
		try {
			Verity_Storefront_Cart_Snapshot::on_logout( self::$http[2] );
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Builds one queued event and pushes it; its id, or null for no event.
	 *
	 * @param string     $name     add_to_cart|remove_from_cart.
	 * @param array|null $line     The line without quantity.
	 * @param int        $quantity The change.
	 * @return string|null
	 */
	private static function capture( $name, $line, $quantity ) {
		if ( null === $line || $quantity <= 0 ) {
			return null;
		}
		$line['quantity'] = $quantity;
		$props            = self::event_props( $name, array( $line ) );
		return null === $props ? null : Verity_Storefront_Cart_Events_Queue::push( $name, $props, time() );
	}

	/**
	 * The cart line of a key as a builder line (without quantity), or null.
	 *
	 * @param mixed  $cart The cart passed to the hook, or null for WC()->cart.
	 * @param string $key  Cart item key.
	 * @return array|null
	 */
	private static function cart_line( $cart, $key ) {
		$item = self::cart_item( $cart, $key );
		return null === $item ? null : self::line( $item );
	}

	/**
	 * A cart item by key from the given cart or WC()->cart, or null.
	 *
	 * @param mixed  $cart The cart, or null.
	 * @param string $key  Cart item key.
	 * @return array|null
	 */
	private static function cart_item( $cart, $key ) {
		if ( ! is_object( $cart ) && function_exists( 'WC' ) ) {
			$wc   = WC();
			$cart = is_object( $wc ) && isset( $wc->cart ) ? $wc->cart : null;
		}
		if ( ! is_object( $cart ) || ! isset( $cart->cart_contents ) || ! is_array( $cart->cart_contents ) ) {
			return null;
		}
		return isset( $cart->cart_contents[ $key ] ) && is_array( $cart->cart_contents[ $key ] ) ? $cart->cart_contents[ $key ] : null;
	}

	/**
	 * A builder line from a cart item: ids, SKU, name (tags stripped,
	 * entities decoded), the unit price ex tax at capture
	 * (`wc_get_price_excluding_tax`, ADR-0641 §7), the parent product's
	 * category path and, for a variation, its variant.
	 *
	 * @param array $item A cart item (product_id, variation_id, data).
	 * @return array|null
	 */
	public static function line( array $item ) {
		$product = isset( $item['data'] ) ? $item['data'] : null;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_name' ) || ! method_exists( $product, 'get_sku' ) ) {
			return null;
		}
		$price     = function_exists( 'wc_get_price_excluding_tax' ) ? wc_get_price_excluding_tax( $product ) : null;
		$sku       = $product->get_sku();
		$parent    = isset( $item['product_id'] ) && is_numeric( $item['product_id'] ) ? (int) $item['product_id'] : 0;
		$variation = isset( $item['variation_id'] ) && is_numeric( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
		return array(
			'product_id'   => $parent,
			'variation_id' => $variation,
			'sku'          => is_string( $sku ) ? $sku : '',
			'name'         => self::name( $product->get_name() ),
			'price'        => is_numeric( $price ) ? (float) $price : null,
			'category'     => Verity_Storefront_Product_Category::of( $parent ),
			'variant'      => $variation > 0 ? Verity_Storefront_Product_Category::variant( $product ) : null,
		);
	}

	/**
	 * A product or order line name as the events carry it: tags stripped,
	 * entities decoded (WooCommerce keeps `&amp;` and markup in names).
	 *
	 * @param mixed $name The name.
	 * @return string
	 */
	public static function name( $name ) {
		return is_string( $name ) ? html_entity_decode( wp_strip_all_tags( $name ), ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * The props of one event over builder lines, or null: the store's
	 * currency, price decimals and the product id setting.
	 *
	 * @param string $name  view_item|add_to_cart|remove_from_cart|begin_checkout.
	 * @param array  $lines Builder lines.
	 * @return array|null
	 */
	private static function event_props( $name, array $lines ) {
		return Verity_Storefront_Cart_Events_Builder::props(
			$name,
			function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
			function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2,
			Verity_Storefront_Cart_Events_Settings::content_id_format(),
			$lines
		);
	}

	// ---- page events --------------------------------------------------------

	/**
	 * `wp_head` (priority 2, right after the Pixel tag and its stub at 1):
	 * `view_item` on a single product page. In the head rather than the
	 * footer, so a visitor who leaves before the page finished loading is
	 * still counted and a theme without `wp_footer` loses nothing. The event
	 * is the same for every visitor: no no-store, the page stays cacheable.
	 *
	 * @return void
	 */
	public static function view_item() {
		try {
			if ( ! function_exists( 'is_product' ) || ! is_product() || ! function_exists( 'wc_get_product' ) ) {
				return;
			}
			// A currency switcher makes price and currency per visitor on a
			// page a cache serves to others: fail closed, as the search
			// loader does (Verity_Storefront_Tags::plan).
			if ( null !== Verity_Storefront_Tags::currency_switcher() ) {
				return;
			}
			$line = self::product_line( wc_get_product( get_queried_object_id() ) );
			if ( null === $line ) {
				return;
			}
			$props = self::event_props( 'view_item', array( $line ) );
			if ( null !== $props ) {
				self::print_script(
					array(
						array(
							'name'  => 'view_item',
							'props' => $props,
						),
					)
				);
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * The builder line of a viewed product, or null. A simple product: its
	 * id and its price ex tax. A variable product: the parent id and its
	 * lowest variation price ex tax, since the variation is not known at page
	 * load (plan D4).
	 *
	 * @param mixed $product The product (WC_Product), or false.
	 * @return array|null
	 */
	private static function product_line( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) || ! method_exists( $product, 'get_name' ) || ! function_exists( 'wc_get_price_excluding_tax' ) ) {
			return null;
		}
		if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variable' ) ) {
			$lowest = method_exists( $product, 'get_variation_price' ) ? $product->get_variation_price( 'min' ) : null;
			if ( ! is_numeric( $lowest ) ) {
				return null;
			}
			$price = wc_get_price_excluding_tax( $product, array( 'price' => $lowest ) );
		} else {
			$price = wc_get_price_excluding_tax( $product );
		}
		$sku = method_exists( $product, 'get_sku' ) ? $product->get_sku() : '';
		return array(
			'product_id'   => (int) $product->get_id(),
			'variation_id' => 0,
			'sku'          => is_string( $sku ) ? $sku : '',
			'name'         => self::name( $product->get_name() ),
			'price'        => is_numeric( $price ) ? (float) $price : null,
			'quantity'     => 1,
			'category'     => Verity_Storefront_Product_Category::of( (int) $product->get_id() ),
		);
	}

	/**
	 * Whether this is the cart page (classic or block).
	 *
	 * @return bool
	 */
	private static function is_cart_page() {
		return function_exists( 'is_cart' ) && is_cart();
	}

	/**
	 * Whether this is the checkout form itself: `is_checkout()` is also true
	 * on the order-pay and order-received endpoints, which are not a
	 * checkout start.
	 *
	 * @return bool
	 */
	private static function is_checkout_form() {
		return function_exists( 'is_checkout' ) && is_checkout()
			&& function_exists( 'is_wc_endpoint_url' )
			&& ! is_wc_endpoint_url( 'order-pay' )
			&& ! is_wc_endpoint_url( 'order-received' );
	}

	/**
	 * The cart's lines with their quantities, as builder lines.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function checkout_lines() {
		if ( ! function_exists( 'WC' ) ) {
			return array();
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->cart ) || ! is_object( $wc->cart ) || ! method_exists( $wc->cart, 'get_cart' ) ) {
			return array();
		}
		$items = $wc->cart->get_cart();
		$lines = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['quantity'] ) || ! is_numeric( $item['quantity'] ) ) {
				continue;
			}
			$line = self::line( $item );
			if ( null !== $line ) {
				$line['quantity'] = (int) $item['quantity'];
				$lines[]          = $line;
			}
		}
		return $lines;
	}

	// ---- delivery -----------------------------------------------------------

	/**
	 * `woocommerce_add_to_cart_fragments`: the queue and a pending cart
	 * snapshot as one fragment, on the
	 * `wc-ajax` answers the Pixel reads only. The value is a string (side
	 * cart plugins iterate fragments too) under a key that matches no
	 * element, so WooCommerce's cart-fragments script inserts nothing.
	 *
	 * @param mixed $fragments The fragments.
	 * @return mixed
	 */
	public static function fragments( $fragments ) {
		try {
			if ( ! is_array( $fragments ) || ! self::is_read_wc_ajax() ) {
				return $fragments;
			}
			$payload = self::take_payload();
			if ( null === $payload ) {
				return $fragments;
			}
			$json = wp_json_encode( $payload, Verity_Storefront_Cart_Events_Builder::JSON_FLAGS );
			if ( is_string( $json ) ) {
				$fragments[ self::FRAGMENT_KEY ] = $json;
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
		return $fragments;
	}

	/**
	 * Whether this is a `wc-ajax` request whose answer the Pixel reads.
	 *
	 * @return bool
	 */
	private static function is_read_wc_ajax() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- compared against a fixed list, never stored or printed.
		$action = isset( $_GET['wc-ajax'] ) && is_string( $_GET['wc-ajax'] ) ? sanitize_key( wp_unslash( $_GET['wc-ajax'] ) ) : '';
		return defined( 'WC_DOING_AJAX' ) && in_array( $action, self::WC_AJAX_ACTIONS, true );
	}

	/**
	 * `woocommerce_blocks_loaded`: registers the cart extension data.
	 *
	 * @return void
	 */
	public static function register_store_api() {
		try {
			if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
				return;
			}
			woocommerce_store_api_register_endpoint_data(
				array(
					'endpoint'        => 'cart',
					'namespace'       => self::EXTENSION_NAMESPACE,
					'data_callback'   => array( __CLASS__, 'store_api_data' ),
					'schema_callback' => array( __CLASS__, 'store_api_schema' ),
					'schema_type'     => ARRAY_A,
				)
			);
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * The cart extension data: the queue and a pending snapshot as the
	 * payload, only inside a REST
	 * request (step 0: the callback also runs while the cart, checkout and
	 * mini cart render into page HTML, which the Pixel never reads; there it
	 * returns nothing and the queue and the flag wait for the page footer).
	 *
	 * @return array
	 */
	public static function store_api_data() {
		try {
			if ( ! function_exists( 'wp_is_serving_rest_request' ) || ! wp_is_serving_rest_request() ) {
				return array();
			}
			$payload = self::take_payload();
			return null === $payload ? array() : $payload;
		} catch ( \Throwable $e ) {
			self::log( $e );
			return array();
		}
	}

	/**
	 * The cart extension schema.
	 *
	 * @return array
	 */
	public static function store_api_schema() {
		return array(
			'events' => array(
				'description' => __( 'Cart events for the Verity Pixel, delivered once.', 'verity' ),
				'type'        => 'array',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
			'cart'   => array(
				'description' => __( 'The cart for the Verity Pixel after a change, delivered once.', 'verity' ),
				'type'        => 'object',
				'context'     => array( 'view', 'edit' ),
				'readonly'    => true,
			),
		);
	}

	/**
	 * The payload for a fragment or the Store API: the queue (take-and-clear)
	 * and, when the flag is set, the live cart under `cart`; null when there
	 * is neither. `events` is always present: an older `wc1.js` skips a
	 * payload without it.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function take_payload() {
		$now    = time();
		$events = Verity_Storefront_Cart_Events_Queue::take( $now );
		$cart   = Verity_Storefront_Cart_Snapshot::take( $now );
		if ( array() === $events && null === $cart ) {
			return null;
		}
		$payload = Verity_Storefront_Cart_Events_Queue::payload( $events );
		if ( null !== $cart ) {
			$payload['cart'] = $cart;
		}
		return $payload;
	}

	/**
	 * `template_redirect` (late, after any redirect): a page that will carry
	 * one visitor's events (the queue, begin_checkout on the checkout form
	 * with a non-empty cart, a pending cart snapshot, the current cart on a
	 * cart or checkout page with lines, a logout's `lines: []`, or a
	 * logged-in shopper's identify) is marked
	 * uncacheable here, before any output. Since WooCommerce 10.1 cart and
	 * checkout lose `no-store` for guests, so ours replaces theirs. With
	 * headers already sent nothing per visitor is printed: the queue, the
	 * flag and the logout cookie wait, begin_checkout is skipped.
	 *
	 * @return void
	 */
	public static function decide_page() {
		try {
			$now      = time();
			$queue    = 0 < Verity_Storefront_Cart_Events_Queue::count( $now );
			$checkout = self::is_checkout_form() && array() !== self::checkout_lines();
			$cart     = Verity_Storefront_Cart_Snapshot::pending( $now )
				|| ( ( self::is_cart_page() || self::is_checkout_form() ) && Verity_Storefront_Cart_Snapshot::has_lines() );
			$reset    = Verity_Storefront_Cart_Snapshot::reset_requested();
			$identify = Verity_Storefront_Identify::due();
			if ( ( $queue || $checkout || $cart || $reset || null !== $identify ) && self::send_no_store() ) {
				self::$page_drain    = $queue;
				self::$page_checkout = $checkout;
				self::$page_cart     = $cart;
				self::$page_reset    = $reset;
				self::$page_identify = $identify;
				if ( $reset ) {
					Verity_Storefront_Cart_Snapshot::end_reset( self::$http[2] );
				}
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Marks this page uncacheable for one visitor's events: sends the
	 * no-store header and sets DONOTCACHEPAGE, or returns false when headers
	 * were already sent (the caller then prints nothing per visitor). Our own
	 * header, not nocache_headers(): wp_get_nocache_headers() is filterable
	 * and may drop no-store, without which the Back button replays the
	 * inline event. Also used by the purchase renderer's page decision.
	 *
	 * @return bool
	 */
	public static function send_no_store() {
		if ( call_user_func( self::$http[0] ) ) {
			return false;
		}
		call_user_func( self::$http[1], 'Cache-Control: ' . self::NO_STORE );
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' shared constant, as WooCommerce sets it.
			define( 'DONOTCACHEPAGE', true );
		}
		return true;
	}

	/**
	 * `wp_footer`: on a page decided at template_redirect, prints the
	 * identify (so the events after it belong to the person), the queue,
	 * then begin_checkout (the adds happened before the checkout start), then
	 * a logout's `lines: []` and the live cart, in one script. One snapshot
	 * per page: the current cart, never a pending one as well. The identify
	 * is recorded as done only once it was printed.
	 *
	 * @return void
	 */
	public static function footer() {
		try {
			$drain               = self::$page_drain;
			$checkout            = self::$page_checkout;
			$cart                = self::$page_cart;
			$reset               = self::$page_reset;
			$identify            = self::$page_identify;
			self::$page_drain    = false;
			self::$page_checkout = false;
			self::$page_cart     = false;
			self::$page_reset    = false;
			self::$page_identify = null;
			$events              = $drain ? Verity_Storefront_Cart_Events_Queue::take( time() ) : array();
			if ( $checkout ) {
				$props = self::event_props( 'begin_checkout', self::checkout_lines() );
				if ( null !== $props ) {
					$events[] = array(
						'name'  => 'begin_checkout',
						'props' => $props,
					);
				}
			}
			$snapshots = $reset ? array( array( 'lines' => array() ) ) : array();
			if ( $cart ) {
				$wire = Verity_Storefront_Cart_Snapshot::current();
				if ( null !== $wire ) {
					Verity_Storefront_Cart_Snapshot::clear();
					if ( ! $reset || array() !== $wire['lines'] ) {
						$snapshots[] = $wire;
					}
				}
			}
			$identify_script = null === $identify ? null : Verity_Storefront_Identify::script( $identify[1] );
			if ( self::print_script( $events, $snapshots, $identify_script ) && null !== $identify_script ) {
				Verity_Storefront_Identify::done( $identify[0], self::$http[2] );
			}
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Prints an identify, events and cart snapshots as one inline script
	 * with the opt-outs (the Pixel stub's and the purchase script's), or
	 * nothing when there is none of them; whether it printed.
	 *
	 * @param array       $events    Events: name, props.
	 * @param array       $snapshots Cart snapshots (Verity_Storefront_Cart_Snapshot::wire).
	 * @param string|null $identify  Verity_Storefront_Identify::script(), or null.
	 * @return bool
	 */
	public static function print_script( array $events, array $snapshots = array(), $identify = null ) {
		$script = (string) $identify
			. (string) Verity_Storefront_Cart_Events_Builder::script( $events )
			. (string) Verity_Storefront_Cart_Snapshot::script( $snapshots );
		if ( '' === $script ) {
			return false;
		}
		$opt_out = array();
		foreach ( Verity_Storefront_Tag_Attributes::OPT_OUT as $pair ) {
			$opt_out[ $pair[0] ] = $pair[1];
		}
		wp_print_inline_script_tag( $script, $opt_out );
		return true;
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
		Verity_Storefront_Log::error( 'verity-storefront: shop events failed: ' . get_class( $e ) );
	}
}
