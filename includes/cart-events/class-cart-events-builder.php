<?php
/**
 * The shop events' props, built from plain lines (plan 2026-11-23 woo cart
 * events D4, D4a).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions, no WordPress or WooCommerce call: the rules are pinned by
 * `packages/pixel-sdk/test/fixtures/commerce_event_vectors.json` (`builders`),
 * which this plugin's PHPUnit runs and the backend checks against
 * `services/conversions/content_ids.py`.
 */
final class Verity_Storefront_Cart_Events_Builder {

	/** The events the plugin sends. */
	const EVENTS = array( 'view_item', 'add_to_cart', 'remove_from_cart', 'begin_checkout', 'purchase' );

	/** The collect service's EVENT_ID_RE: a lowercase UUIDv4 (apps/collect/collect/validation.py). */
	const EVENT_ID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

	/** The events that wait in the session queue; the rest are printed at render. */
	const QUEUED = array( 'add_to_cart', 'remove_from_cart' );

	/** Items per event (collect's and the Pixel's cap). */
	const MAX_ITEMS = 20;

	/** The WooCommerce Facebook plugin's catalogue id prefix (content_ids.py). */
	const WC_POST_ID_PREFIX = 'wc_post_id_';

	/** An item's category path and variant: at most this many characters (collect's cap). */
	const MAX_LABEL = 128;

	/** Between the levels of a category path ("Clothing > Shirts"). */
	const PATH_SEPARATOR = ' > ';

	/** JSON flags for anything printed into a script or a fragment. */
	const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

	/**
	 * The props of one event, or null when there is no event.
	 *
	 * @param mixed $event          Event name.
	 * @param mixed $currency       ISO 4217 code (three capitals).
	 * @param mixed $decimals       wc_get_price_decimals().
	 * @param mixed $format         Product id format for `content_id`.
	 * @param array $lines          Lines: product_id, variation_id, sku, name, price, quantity, and optional category, variant.
	 * @param mixed $transaction_id Purchase only: the order id.
	 * @param mixed $value          Purchase only: the order total.
	 * @return array<string, mixed>|null
	 */
	public static function props( $event, $currency, $decimals, $format, array $lines, $transaction_id = null, $value = null ) {
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return null;
		}
		if ( ! is_string( $currency ) || 1 !== preg_match( '/\A[A-Z]{3}\z/', $currency ) ) {
			return null;
		}
		$decimals = ( is_int( $decimals ) && $decimals >= 0 && $decimals <= 6 ) ? $decimals : 2;
		$items    = array();
		$total    = 0.0;
		foreach ( $lines as $line ) {
			$item = self::item( $line, $decimals, $format );
			if ( null === $item ) {
				continue;
			}
			$total  += $item['price'] * $item['quantity'];
			$items[] = $item;
		}
		$props = array( 'currency' => $currency );
		if ( 'purchase' === $event ) {
			if ( ! is_int( $transaction_id ) || $transaction_id <= 0 || ! self::amount_ok( $value ) ) {
				return null;
			}
			$props['value']          = (float) $value;
			$props['transaction_id'] = (string) $transaction_id;
			if ( array() !== $items ) {
				$props['items'] = array_slice( $items, 0, self::MAX_ITEMS );
			}
			return $props;
		}
		if ( array() === $items ) {
			return null;
		}
		$props['value'] = round( $total, $decimals );
		$props['items'] = array_slice( $items, 0, self::MAX_ITEMS );
		return $props;
	}

	/**
	 * One item, or null when the line is left out.
	 *
	 * @param mixed $line     A line.
	 * @param int   $decimals Price decimals.
	 * @param mixed $format   Product id format.
	 * @return array<string, mixed>|null
	 */
	private static function item( $line, $decimals, $format ) {
		if ( ! is_array( $line ) ) {
			return null;
		}
		$quantity = isset( $line['quantity'] ) ? $line['quantity'] : null;
		$price    = isset( $line['price'] ) ? $line['price'] : null;
		if ( ! is_int( $quantity ) || $quantity <= 0 || ! self::amount_ok( $price ) ) {
			return null;
		}
		$variation = isset( $line['variation_id'] ) && is_int( $line['variation_id'] ) ? $line['variation_id'] : 0;
		$product   = isset( $line['product_id'] ) && is_int( $line['product_id'] ) ? $line['product_id'] : 0;
		$id        = $variation > 0 ? $variation : $product;
		if ( $id <= 0 ) {
			return null;
		}
		$item_id = (string) $id;
		$item    = array( 'item_id' => $item_id );
		if ( isset( $line['name'] ) && is_string( $line['name'] ) && '' !== $line['name'] ) {
			$item['item_name'] = $line['name'];
		}
		foreach ( array(
			'category' => 'item_category',
			'variant'  => 'item_variant',
		) as $from => $to ) {
			if ( isset( $line[ $from ] ) && is_string( $line[ $from ] ) && '' !== $line[ $from ] ) {
				$item[ $to ] = $line[ $from ];
			}
		}
		$item['price']    = round( (float) $price, $decimals );
		$item['quantity'] = $quantity;
		$content_id       = self::content_id( $item_id, isset( $line['sku'] ) ? $line['sku'] : null, $format );
		if ( $content_id !== $item_id ) {
			$item['content_id'] = $content_id;
		}
		return $item;
	}

	/**
	 * A category path from its levels, root first: each level without
	 * control characters and trimmed (an empty level is skipped), joined
	 * with " > ". Over 128 characters, levels are dropped from the leaf end
	 * until it fits, so a `prefix` filter on the root still matches; a root
	 * alone over 128 is cut at 128. Null when nothing is left. Characters,
	 * not bytes, and no mbstring (the plugin runs without it).
	 *
	 * @param array $levels Level names, root first.
	 * @return string|null
	 */
	public static function path( array $levels ) {
		$kept = array();
		foreach ( $levels as $level ) {
			if ( ! is_string( $level ) ) {
				return null;
			}
			$level = preg_replace( '/[\x{0}-\x{1F}\x{7F}-\x{9F}]/u', '', $level );
			if ( ! is_string( $level ) ) {
				return null; // Not UTF-8.
			}
			$level = trim( $level );
			if ( '' !== $level ) {
				$kept[] = $level;
			}
		}
		$depth  = count( $kept );
		$path   = implode( self::PATH_SEPARATOR, $kept );
		$length = self::length( $path );
		while ( $depth > 1 && $length > self::MAX_LABEL ) {
			array_pop( $kept );
			--$depth;
			$path   = implode( self::PATH_SEPARATOR, $kept );
			$length = self::length( $path );
		}
		if ( 0 === $depth ) {
			return null;
		}
		if ( $length > self::MAX_LABEL && 1 === preg_match( '/\A.{0,' . self::MAX_LABEL . '}/su', $path, $cut ) ) {
			$path = rtrim( $cut[0] );
		}
		return '' === $path ? null : $path;
	}

	/**
	 * The number of characters of a UTF-8 string.
	 *
	 * @param string $text The text.
	 * @return int
	 */
	private static function length( $text ) {
		$count = preg_match_all( '/./su', $text );
		return is_int( $count ) ? $count : strlen( $text );
	}

	/**
	 * A line's id for Meta and Pinterest in the chosen format: a port of
	 * `services/conversions/content_ids.py` `content_id` for a WooCommerce
	 * line (`sku` falls back to the item id, `wc_post_id` prefixes it).
	 *
	 * @param string $item_id The variation-or-product id.
	 * @param mixed  $sku     The product's SKU.
	 * @param mixed  $format  item_id|sku|wc_post_id; anything else is the default.
	 * @return string
	 */
	public static function content_id( $item_id, $sku, $format ) {
		if ( 'sku' === $format ) {
			return ( is_string( $sku ) && '' !== $sku ) ? $sku : $item_id;
		}
		if ( 'wc_post_id' === $format ) {
			return self::WC_POST_ID_PREFIX . $item_id;
		}
		return $item_id;
	}

	/**
	 * The inline script for page or footer events: one `vrt('track', …)` per
	 * event, or null when there is none. Names come from the closed list and
	 * props are hex-escaped JSON, so nothing a shop owner typed (a product
	 * name) can close the script tag. `window.vrt&&`: a page without the
	 * Pixel's stub gets no error. A `purchase` with an `id` in the UUIDv4
	 * shape (Verity_Storefront_Conversions::purchase_event_id) passes it as
	 * the fourth argument, the Pixel's event id for that purchase (an older
	 * Pixel ignores it); any other id is dropped.
	 *
	 * @param array $events Events: name, props, and for `purchase` optionally id.
	 * @return string|null
	 */
	public static function script( array $events ) {
		$out = '';
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) || ! isset( $event['name'], $event['props'] ) || ! in_array( $event['name'], self::EVENTS, true ) || ! is_array( $event['props'] ) ) {
				continue;
			}
			$json = wp_json_encode( $event['props'], self::JSON_FLAGS );
			if ( ! is_string( $json ) ) {
				continue;
			}
			$id   = ( 'purchase' === $event['name'] && isset( $event['id'] ) && is_string( $event['id'] ) && 1 === preg_match( self::EVENT_ID_RE, $event['id'] ) )
				? ",'" . $event['id'] . "'"
				: '';
			$out .= "window.vrt&&vrt('track','" . $event['name'] . "'," . $json . $id . ');';
		}
		return '' === $out ? null : $out;
	}

	/**
	 * Whether a value is an amount: a finite int or float, not negative
	 * (a numeric string is not: the callers cast what WooCommerce returns).
	 *
	 * @param mixed $value The value.
	 * @return bool
	 */
	private static function amount_ok( $value ) {
		return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && $value >= 0;
	}
}
