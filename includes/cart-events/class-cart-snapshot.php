<?php
/**
 * The visitor's whole cart as `vrt('cart', …)`, for the abandoned-cart
 * journey (plan 2026-12-07 the WordPress plugin feeds the abandoned-cart
 * journey, part 1).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Built at delivery, never in the hook: `woocommerce_remove_cart_item` fires
 * before the line is gone and the totals of an add are not yet recalculated.
 * The cart hooks only set a dirty flag (the time of the change) in the WC
 * session; the channel that answers next builds the snapshot from the live
 * `WC()->cart` and clears the flag. Each answer describes its own final cart,
 * so parallel requests on WooCommerce's unlocked session are harmless: the
 * Pixel drops an unchanged cart.
 *
 * The wire shape is the SDK's `vrt('cart')` argument without an id (the SDK
 * mints and keeps it): `lines` (at most 20: variant_id as a string, quantity
 * 1-999, name, price, url, image_url), `item_count` (every unit), `total`,
 * `currency` and `cart_url` (the recovery link, when its switch is on). Money is in ISO
 * 4217 minor units, the unit collect and the journeys backend read
 * (`currency_exponent`), never the store's display decimals.
 *
 * Tax: the price as the merchant entered it (`woocommerce_prices_include_tax`),
 * the one rule the backend's `wc/v3` lookup can reproduce (step 0). `total`
 * is the contents after coupons, without shipping and fees.
 *
 * Logout: WooCommerce destroys the session at `wp_logout`, so the flag cannot
 * carry it. A short-lived cookie does: the next page prints `lines: []`, which
 * ends the SDK's minted cart id before a later guest cart could reuse it.
 */
final class Verity_Storefront_Cart_Snapshot {

	/** The session key of the dirty flag (the Unix time of the change). */
	const SESSION_KEY = 'verity_storefront_cart_dirty';

	/** Seconds a flag stays pending, the queue's MAX_AGE. */
	const MAX_AGE = 300;

	/** The cookie that carries a logout to the next page. */
	const RESET_COOKIE = 'verity_cart_reset';

	/** Lines per snapshot (collect's MAX_CART_LINES). */
	const MAX_LINES = 20;

	/** Units per line (collect's MAX_LINE_QUANTITY). */
	const MAX_QUANTITY = 999;

	/** The SDK's cap on `item_count`. */
	const MAX_ITEM_COUNT = 10000;

	/**
	 * ISO 4217 exponents that are not 2: a copy of the backend's
	 * `NON_TWO_DECIMAL_EXPONENTS` (api/constants/currency.py), pinned by a
	 * backend test against this file.
	 */
	const NON_TWO_DECIMAL_EXPONENTS = array(
		'BIF' => 0,
		'CLP' => 0,
		'DJF' => 0,
		'GNF' => 0,
		'ISK' => 0,
		'JPY' => 0,
		'KMF' => 0,
		'KRW' => 0,
		'PYG' => 0,
		'RWF' => 0,
		'UGX' => 0,
		'UYI' => 0,
		'VND' => 0,
		'VUV' => 0,
		'XAF' => 0,
		'XOF' => 0,
		'XPF' => 0,
		'BHD' => 3,
		'IQD' => 3,
		'JOD' => 3,
		'KWD' => 3,
		'LYD' => 3,
		'OMR' => 3,
		'TND' => 3,
	);

	/** The cart hooks that set the flag (step 0: every path that changes the lines or the total). */
	const DIRTY_HOOKS = array(
		'woocommerce_add_to_cart',
		'woocommerce_after_cart_item_quantity_update',
		'woocommerce_remove_cart_item',
		'woocommerce_restore_cart_item',
		'woocommerce_cart_emptied',
		'woocommerce_applied_coupon',
		'woocommerce_removed_coupon',
		'woocommerce_remove_cart_item_from_session',
	);

	// ---- pure -----------------------------------------------------------------

	/**
	 * The ISO 4217 exponent of a currency; 2 by default.
	 *
	 * @param string $currency Three capitals.
	 * @return int
	 */
	public static function exponent( $currency ) {
		return isset( self::NON_TWO_DECIMAL_EXPONENTS[ $currency ] ) ? self::NON_TWO_DECIMAL_EXPONENTS[ $currency ] : 2;
	}

	/**
	 * An amount in minor units, or null when it is not a finite, non-negative
	 * number. WooCommerce returns prices and totals as strings or floats.
	 *
	 * @param mixed $amount   The amount in major units.
	 * @param int   $exponent The currency's exponent.
	 * @return int|null
	 */
	public static function minor( $amount, $exponent ) {
		if ( ! is_int( $amount ) && ! is_float( $amount ) && ! ( is_string( $amount ) && is_numeric( $amount ) ) ) {
			return null;
		}
		$value = (float) $amount;
		if ( ! is_finite( $value ) || $value < 0 ) {
			return null;
		}
		$minor = round( $value * ( 10 ** $exponent ) );
		return $minor <= PHP_INT_MAX ? (int) $minor : null;
	}

	/**
	 * The snapshot over plain lines, or null when the currency is not valid.
	 * An empty cart is `lines: []` alone.
	 *
	 * @param array  $lines    Lines: variant_id (int), quantity (int), name, price (major), url, image_url.
	 * @param mixed  $currency ISO 4217 code.
	 * @param mixed  $total    The contents total in major units, or null.
	 * @param string $cart_url The recovery link, or null.
	 * @return array<string, mixed>|null
	 */
	public static function wire( array $lines, $currency, $total, $cart_url = null ) {
		if ( ! is_string( $currency ) || 1 !== preg_match( '/\A[A-Z]{3}\z/', $currency ) ) {
			return null;
		}
		$exponent = self::exponent( $currency );
		$out      = array();
		$count    = 0;
		foreach ( $lines as $line ) {
			if ( ! is_array( $line ) || ! isset( $line['variant_id'], $line['quantity'] ) || ! is_int( $line['variant_id'] ) || ! is_int( $line['quantity'] ) ) {
				continue;
			}
			if ( $line['variant_id'] <= 0 || $line['quantity'] <= 0 ) {
				continue;
			}
			$count += $line['quantity'];
			if ( count( $out ) >= self::MAX_LINES ) {
				continue;
			}
			$item = array(
				'variant_id' => (string) $line['variant_id'],
				'quantity'   => min( $line['quantity'], self::MAX_QUANTITY ),
			);
			if ( isset( $line['name'] ) && is_string( $line['name'] ) && '' !== $line['name'] ) {
				$item['name'] = $line['name'];
			}
			$price = self::minor( isset( $line['price'] ) ? $line['price'] : null, $exponent );
			if ( null !== $price ) {
				$item['price'] = $price;
			}
			foreach ( array( 'url', 'image_url' ) as $key ) {
				if ( isset( $line[ $key ] ) && is_string( $line[ $key ] ) && '' !== $line[ $key ] ) {
					$item[ $key ] = $line[ $key ];
				}
			}
			$out[] = $item;
		}
		if ( array() === $out ) {
			return array( 'lines' => array() );
		}
		$wire  = array(
			'lines'      => $out,
			'item_count' => min( $count, self::MAX_ITEM_COUNT ),
			'currency'   => $currency,
		);
		$minor = self::minor( $total, $exponent );
		if ( null !== $minor ) {
			$wire['total'] = $minor;
		}
		if ( is_string( $cart_url ) && '' !== $cart_url ) {
			$wire['cart_url'] = $cart_url;
		}
		return $wire;
	}

	/**
	 * The inline script for snapshots: one `vrt('cart', …)` each, in order,
	 * or null. Hex-escaped JSON, like Builder::script, so a product name can
	 * never close the script tag.
	 *
	 * @param array $snapshots Wire snapshots.
	 * @return string|null
	 */
	public static function script( array $snapshots ) {
		$out = '';
		foreach ( $snapshots as $wire ) {
			if ( ! is_array( $wire ) || ! isset( $wire['lines'] ) || ! is_array( $wire['lines'] ) ) {
				continue;
			}
			$json = wp_json_encode( $wire, Verity_Storefront_Cart_Events_Builder::JSON_FLAGS );
			if ( is_string( $json ) ) {
				$out .= "window.vrt&&vrt('cart'," . $json . ');';
			}
		}
		return '' === $out ? null : $out;
	}

	// ---- the flag -------------------------------------------------------------

	/**
	 * A cart hook: marks the cart changed (the caller catches).
	 *
	 * @return void
	 */
	public static function mark() {
		$session = self::session();
		if ( null !== $session ) {
			$session->set( self::SESSION_KEY, time() );
		}
	}

	/**
	 * Whether a change waits for delivery at `$now`. Writes nothing.
	 *
	 * @param int $now Unix time.
	 * @return bool
	 */
	public static function pending( $now ) {
		$session = self::session();
		if ( null === $session ) {
			return false;
		}
		$t = $session->get( self::SESSION_KEY, null );
		return is_int( $t ) && $t >= $now - self::MAX_AGE && $t <= $now + self::MAX_AGE;
	}

	/**
	 * Clears the flag (a delivery built the snapshot). Writes only when set,
	 * so a page of a visitor without a change keeps the session untouched.
	 *
	 * @return void
	 */
	public static function clear() {
		$session = self::session();
		if ( null !== $session && null !== $session->get( self::SESSION_KEY, null ) ) {
			$session->set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Takes the pending snapshot: the live cart when the flag is set, then
	 * clears it; null when nothing waits or the cart cannot be read (the flag
	 * then stays for the next answer).
	 *
	 * @param int $now Unix time.
	 * @return array<string, mixed>|null
	 */
	public static function take( $now ) {
		if ( ! self::pending( $now ) ) {
			return null;
		}
		$wire = self::current();
		if ( null !== $wire ) {
			self::clear();
		}
		return $wire;
	}

	// ---- the live cart --------------------------------------------------------

	/**
	 * The live cart as a snapshot, or null without a cart or a currency.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current() {
		$cart = self::cart();
		if ( null === $cart ) {
			return null;
		}
		$lines = array();
		$items = $cart->get_cart();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			$line = is_array( $item ) ? self::line( $item ) : null;
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		return self::wire(
			$lines,
			function_exists( 'get_woocommerce_currency' ) ? get_woocommerce_currency() : null,
			array() === $lines ? null : self::total( $cart ),
			array() === $lines ? null : Verity_Storefront_Cart_Recovery::cart_url( is_array( $items ) ? $items : array() )
		);
	}

	/**
	 * One cart item as a plain line, or null. The price is the product's own
	 * (`get_price()`, as entered), the url its permalink, the image its
	 * thumbnail (a variation without one falls back to its parent's).
	 *
	 * @param array $item A cart item.
	 * @return array<string, mixed>|null
	 */
	public static function line( array $item ) {
		$product = isset( $item['data'] ) ? $item['data'] : null;
		if ( ! is_object( $product ) || ! method_exists( $product, 'get_name' ) || ! isset( $item['quantity'] ) || ! is_numeric( $item['quantity'] ) ) {
			return null;
		}
		$variation = isset( $item['variation_id'] ) && is_numeric( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
		$parent    = isset( $item['product_id'] ) && is_numeric( $item['product_id'] ) ? (int) $item['product_id'] : 0;
		$url       = method_exists( $product, 'get_permalink' ) ? $product->get_permalink() : '';
		$image     = '';
		if ( method_exists( $product, 'get_image_id' ) && function_exists( 'wp_get_attachment_image_url' ) ) {
			$image_id = $product->get_image_id();
			$image    = $image_id ? wp_get_attachment_image_url( (int) $image_id, 'woocommerce_thumbnail' ) : '';
		}
		return array(
			'variant_id' => $variation > 0 ? $variation : $parent,
			'quantity'   => (int) $item['quantity'],
			'name'       => Verity_Storefront_Cart_Events::name( $product->get_name() ),
			'price'      => method_exists( $product, 'get_price' ) ? $product->get_price() : null,
			'url'        => is_string( $url ) ? $url : '',
			'image_url'  => is_string( $image ) ? $image : '',
		);
	}

	/**
	 * The contents total after coupons, without shipping and fees, on the
	 * entered-price basis: with the contents tax when prices are entered
	 * with tax.
	 *
	 * @param object $cart The cart (WC_Cart).
	 * @return float|null
	 */
	private static function total( $cart ) {
		if ( ! method_exists( $cart, 'get_cart_contents_total' ) ) {
			return null;
		}
		$total = $cart->get_cart_contents_total();
		if ( ! is_numeric( $total ) ) {
			return null;
		}
		$total = (float) $total;
		if ( function_exists( 'wc_prices_include_tax' ) && wc_prices_include_tax() && method_exists( $cart, 'get_cart_contents_tax' ) ) {
			$tax    = $cart->get_cart_contents_tax();
			$total += is_numeric( $tax ) ? (float) $tax : 0.0;
		}
		return $total;
	}

	/**
	 * Whether the live cart has a line.
	 *
	 * @return bool
	 */
	public static function has_lines() {
		$cart = self::cart();
		if ( null === $cart ) {
			return false;
		}
		$items = $cart->get_cart();
		return is_array( $items ) && array() !== $items;
	}

	// ---- logout ---------------------------------------------------------------

	/**
	 * `wp_logout`: the next page prints `lines: []`. Headers are still open
	 * here (WordPress redirects after the action). The caller catches.
	 *
	 * @param callable $setcookie wc_setcookie's signature (name, value, expire, secure, httponly).
	 * @return void
	 */
	public static function on_logout( $setcookie = null ) {
		$setcookie = is_callable( $setcookie ) ? $setcookie : ( function_exists( 'wc_setcookie' ) ? 'wc_setcookie' : null );
		if ( null !== $setcookie ) {
			call_user_func( $setcookie, self::RESET_COOKIE, '1', time() + self::MAX_AGE, function_exists( 'is_ssl' ) && is_ssl(), true );
		}
	}

	/**
	 * Whether this request carries a logout to print.
	 *
	 * @return bool
	 */
	public static function reset_requested() {
		return isset( $_COOKIE[ self::RESET_COOKIE ] ) && is_string( $_COOKIE[ self::RESET_COOKIE ] )
			&& '1' === sanitize_key( wp_unslash( $_COOKIE[ self::RESET_COOKIE ] ) );
	}

	/**
	 * Expires the logout cookie (the page that prints it).
	 *
	 * @param callable $setcookie wc_setcookie's signature.
	 * @return void
	 */
	public static function end_reset( $setcookie = null ) {
		$setcookie = is_callable( $setcookie ) ? $setcookie : ( function_exists( 'wc_setcookie' ) ? 'wc_setcookie' : null );
		if ( null !== $setcookie ) {
			call_user_func( $setcookie, self::RESET_COOKIE, '', time() - 86400, function_exists( 'is_ssl' ) && is_ssl(), true );
		}
		unset( $_COOKIE[ self::RESET_COOKIE ] );
	}

	// ---- WooCommerce ----------------------------------------------------------

	/**
	 * The live cart, or null.
	 *
	 * @return object|null
	 */
	private static function cart() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->cart ) || ! is_object( $wc->cart ) || ! method_exists( $wc->cart, 'get_cart' ) ) {
			return null;
		}
		return $wc->cart;
	}

	/**
	 * WooCommerce's session object, or null.
	 *
	 * @return object|null
	 */
	private static function session() {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->session ) || ! is_object( $wc->session ) ) {
			return null;
		}
		return method_exists( $wc->session, 'get' ) && method_exists( $wc->session, 'set' ) ? $wc->session : null;
	}
}
