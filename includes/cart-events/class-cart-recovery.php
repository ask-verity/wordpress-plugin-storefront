<?php
/**
 * The cart recovery link: `?vrt_cart=<payload>` rebuilds a visitor's cart
 * (plan 2026-12-07 the WordPress plugin feeds the abandoned-cart journey,
 * part 2).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * The link is unsigned on purpose. Every visitor can read the `cart_url` of
 * their own snapshot, so a signature would not stop anyone from minting a
 * link for any purchasable contents, and ADR-0621 rule 4 forbids a symmetric
 * secret in the plugin. What protects the store is the check when the link
 * is opened, which is the same with or without a signature.
 *
 * The payload: `base64url(JSON)`, unpadded, `{"v":1,"l":[line, …]}`. A line
 * is `[product_id, quantity]`, `[product_id, quantity, variation_id]` or,
 * for a variation with an "any" attribute, `[product_id, quantity,
 * variation_id, {"pa_size":"m"}]` (the attribute keys without `attribute_`).
 * No prices, no names, no personal data. The whole URL stays within
 * MAX_URL characters: collect refuses a longer URL rather than cutting it,
 * so lines are dropped from the end until it fits.
 *
 * Opening it (at `template_redirect`, a query arg: no REST route, no AJAX
 * action, ADR-0621): a payload over MAX_PAYLOAD bytes, not strict base64url,
 * not JSON or of an unknown version changes nothing. Each line is checked
 * first by us (published, purchasable, the variation belongs to the product,
 * every "any" attribute is a valid value of the product, the quantity capped
 * at stock and at MAX_QUANTITY) and then by `WC_Cart::add_to_cart`, which
 * repeats the checks and throws instead of capping; a line that fails is
 * skipped. Merge, never replace: a missing line is added, a line below the
 * link's quantity is raised, nothing is lowered. Then the answer is marked
 * no-store and redirects (302) to the cart, carrying only the Pixel's
 * QUERY_KEEP keys. The target never comes from the request, so there is no
 * open redirect. The payload is never logged.
 */
final class Verity_Storefront_Cart_Recovery {

	/** The query arg. Never like a marketing parameter: hosts cache those (step 0). */
	const QUERY_ARG = 'vrt_cart';

	/** The payload version. */
	const VERSION = 1;

	/** The longest URL the builder makes (collect refuses over 2,048). */
	const MAX_URL = 1900;

	/** The longest payload the handler decodes, in bytes. */
	const MAX_PAYLOAD = 2048;

	/** Lines per link (the snapshot's MAX_LINES). */
	const MAX_LINES = 20;

	/** Units per line (collect's MAX_LINE_QUANTITY). */
	const MAX_QUANTITY = 999;

	/** "Any" attributes per line. */
	const MAX_ATTRIBUTES = 10;

	/** The longest attribute key or value. */
	const MAX_ATTRIBUTE_LENGTH = 200;

	/** The query keys copied onto the cart URL: the Pixel's QUERY_KEEP (pixel.ts). */
	const QUERY_KEEP = '/\A(utm_[a-z_]+|gclid|gbraid|wbraid|fbclid|ttclid|msclkid|epik|vid)\z/i';

	/** The longest kept query value. */
	const MAX_KEEP_VALUE = 500;

	/**
	 * What a kept click id or visitor id may hold: the URL-safe characters
	 * those ids use (Google, Meta, Microsoft, TikTok, Pinterest, Verity).
	 */
	const KEEP_ID_VALUE = '/\A[A-Za-z0-9._~=-]{1,500}\z/';

	/**
	 * What a kept `utm_*` value may hold: letters, digits and the punctuation
	 * campaign names use, a space included. Anything else drops the key.
	 */
	const KEEP_UTM_VALUE = '/\A[\p{L}\p{M}\p{N} ._~+:\/@,|()-]{1,500}\z/u';

	/**
	 * Whether the "Cart recovery link" switch is on.
	 *
	 * @var bool
	 */
	private static $on = false;

	/**
	 * Whether an error was already logged in this request.
	 *
	 * @var bool
	 */
	private static $logged = false;

	/**
	 * The redirect (url) and the logger (message), as callables. The unit
	 * tests pass stand-ins through use_io(): `wp_safe_redirect` + `exit` and
	 * the log cannot run there. Null: production's own.
	 *
	 * @var array{0: callable|null, 1: callable|null}
	 */
	private static $io = array( null, null );

	/**
	 * Hooks the handler when the switch is on; nothing otherwise. The handler
	 * needs only WooCommerce: a link sent while shop events were on keeps
	 * working after they are switched off. The builder needs the snapshot,
	 * so shop events.
	 *
	 * @param bool $on Verity_Storefront_Cart_Events_Settings::recovery_link().
	 * @return void
	 */
	public static function init( bool $on ) {
		self::$on = $on;
		if ( $on ) {
			add_action( 'template_redirect', array( __CLASS__, 'handle' ), 1 );
		}
	}

	/**
	 * Whether the switch is on (the snapshot then carries `cart_url`).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::$on;
	}

	/**
	 * Forgets the request state (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$on     = false;
		self::$logged = false;
		self::$io     = array( null, null );
	}

	/**
	 * Replaces the redirect and the logger (unit tests only).
	 *
	 * @param callable $redirect Takes the target URL.
	 * @param callable $log      Takes one log line.
	 * @return void
	 */
	public static function use_io( callable $redirect, callable $log ) {
		self::$io = array( $redirect, $log );
	}

	// ---- the payload (pure) ---------------------------------------------------

	/**
	 * The payload for lines, unpadded base64url.
	 *
	 * @param array $lines Lines: product_id, quantity, variation_id, attributes (key without `attribute_` => value).
	 * @return string
	 */
	public static function encode( array $lines ) {
		$out = array();
		foreach ( $lines as $line ) {
			$item = array( (int) $line['product_id'], min( (int) $line['quantity'], self::MAX_QUANTITY ) );
			$v    = isset( $line['variation_id'] ) ? (int) $line['variation_id'] : 0;
			$attr = isset( $line['attributes'] ) && is_array( $line['attributes'] ) ? $line['attributes'] : array();
			if ( $v > 0 || array() !== $attr ) {
				$item[] = $v;
			}
			if ( array() !== $attr ) {
				$item[] = (object) $attr;
			}
			$out[] = $item;
		}
		$json = wp_json_encode(
			array(
				'v' => self::VERSION,
				'l' => $out,
			),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
		return rtrim( strtr( base64_encode( (string) $json ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the link's transport encoding, not obfuscation.
	}

	/**
	 * The lines of a payload, or null when it is too long, not strict
	 * base64url, not JSON, of an unknown version or not a list of at most
	 * MAX_LINES. A malformed line is dropped; the rest stays.
	 *
	 * @param mixed $raw The query value.
	 * @return array<int, array{product_id: int, quantity: int, variation_id: int, attributes: array<string, string>}>|null
	 */
	public static function decode( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_PAYLOAD ) {
			return null;
		}
		// The alphabet check already refuses everything strict decoding would;
		// strict stays as the second line.
		if ( 1 !== preg_match( '/\A[A-Za-z0-9_-]+\z/', $raw ) || 1 === strlen( $raw ) % 4 ) {
			return null;
		}
		$json = base64_decode( strtr( $raw, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the link's transport encoding, strict.
		if ( ! is_string( $json ) ) {
			return null;
		}
		$data = json_decode( $json, true, 5 );
		if ( ! is_array( $data ) || ! isset( $data['v'], $data['l'] ) || self::VERSION !== $data['v'] || ! is_array( $data['l'] ) ) {
			return null;
		}
		if ( ! self::is_list( $data['l'] ) || count( $data['l'] ) > self::MAX_LINES ) {
			return null;
		}
		$lines = array();
		foreach ( $data['l'] as $item ) {
			$line = self::decode_line( $item );
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		return $lines;
	}

	/**
	 * One decoded line, or null.
	 *
	 * @param mixed $item The JSON line.
	 * @return array{product_id: int, quantity: int, variation_id: int, attributes: array<string, string>}|null
	 */
	private static function decode_line( $item ) {
		if ( ! is_array( $item ) || ! self::is_list( $item ) || count( $item ) < 2 || count( $item ) > 4 ) {
			return null;
		}
		if ( ! is_int( $item[0] ) || $item[0] <= 0 || ! is_int( $item[1] ) || $item[1] <= 0 ) {
			return null;
		}
		$v = isset( $item[2] ) ? $item[2] : 0;
		if ( ! is_int( $v ) || $v < 0 ) {
			return null;
		}
		$attributes = array();
		if ( isset( $item[3] ) ) {
			if ( ! is_array( $item[3] ) || count( $item[3] ) > self::MAX_ATTRIBUTES ) {
				return null;
			}
			foreach ( $item[3] as $key => $value ) {
				if ( ! is_string( $key ) || ! is_string( $value ) || 1 !== preg_match( '/\A[a-z0-9_%-]{1,' . self::MAX_ATTRIBUTE_LENGTH . '}\z/', $key ) || strlen( $value ) > self::MAX_ATTRIBUTE_LENGTH ) {
					return null;
				}
				$attributes[ 'attribute_' . $key ] = $value;
			}
		}
		return array(
			'product_id'   => $item[0],
			'quantity'     => min( $item[1], self::MAX_QUANTITY ),
			'variation_id' => $v,
			'attributes'   => $attributes,
		);
	}

	/**
	 * The link for lines on `$base` (the home URL), at most MAX_URL
	 * characters: lines are dropped from the end until it fits; null when
	 * no line fits or there is none.
	 *
	 * @param string $base  The home URL.
	 * @param array  $lines Lines (encode()).
	 * @return string|null
	 */
	public static function url( $base, array $lines ) {
		$lines = array_slice( array_values( $lines ), 0, self::MAX_LINES );
		$glue  = false === strpos( $base, '?' ) ? '?' : '&';
		while ( array() !== $lines ) {
			$url = $base . $glue . self::QUERY_ARG . '=' . self::encode( $lines );
			if ( strlen( $url ) <= self::MAX_URL ) {
				return $url;
			}
			array_pop( $lines );
		}
		return null;
	}

	/**
	 * The redirect target: the cart URL with only the QUERY_KEEP keys of the
	 * request (already sanitized by request_query()). A value is kept only
	 * when it matches the allowlist for its key: KEEP_UTM_VALUE for `utm_*`,
	 * KEEP_ID_VALUE for the click ids and `vid`, at most MAX_KEEP_VALUE
	 * bytes. A value that does not match is dropped, never repaired.
	 *
	 * @param string $cart_url wc_get_cart_url().
	 * @param array  $query    The request's query (request_query()).
	 * @return string
	 */
	public static function target( $cart_url, array $query ) {
		$keep = array();
		foreach ( $query as $key => $value ) {
			if ( is_string( $key ) && is_string( $value ) && 1 === preg_match( self::QUERY_KEEP, $key ) && strlen( $value ) <= self::MAX_KEEP_VALUE && self::keep_value( $key, $value ) ) {
				$keep[] = rawurlencode( $key ) . '=' . rawurlencode( $value );
			}
		}
		if ( array() === $keep ) {
			return $cart_url;
		}
		return $cart_url . ( false === strpos( $cart_url, '?' ) ? '?' : '&' ) . implode( '&', $keep );
	}

	/**
	 * Whether a kept key's value matches its allowlist.
	 *
	 * @param string $key   A QUERY_KEEP key.
	 * @param string $value Its value.
	 * @return bool
	 */
	private static function keep_value( $key, $value ) {
		$pattern = 0 === stripos( $key, 'utm_' ) ? self::KEEP_UTM_VALUE : self::KEEP_ID_VALUE;
		return 1 === preg_match( $pattern, $value );
	}

	// ---- the builder ----------------------------------------------------------

	/**
	 * The live cart's link, or null (switch off, no line, nothing fits).
	 *
	 * @param array $items WC()->cart->get_cart().
	 * @return string|null
	 */
	public static function cart_url( array $items ) {
		if ( ! self::$on || ! function_exists( 'home_url' ) ) {
			return null;
		}
		$lines = array();
		foreach ( $items as $item ) {
			$line = is_array( $item ) ? self::item_line( $item ) : null;
			if ( null !== $line ) {
				$lines[] = $line;
			}
		}
		return self::url( home_url( '/' ), $lines );
	}

	/**
	 * One cart item as a link line, or null. Attributes only for the
	 * variation's "any" attributes; the fixed ones follow from the variation.
	 *
	 * @param array $item A cart item.
	 * @return array|null
	 */
	private static function item_line( array $item ) {
		$p = isset( $item['product_id'] ) && is_numeric( $item['product_id'] ) ? (int) $item['product_id'] : 0;
		$q = isset( $item['quantity'] ) && is_numeric( $item['quantity'] ) ? (int) $item['quantity'] : 0;
		$v = isset( $item['variation_id'] ) && is_numeric( $item['variation_id'] ) ? (int) $item['variation_id'] : 0;
		if ( $p <= 0 || $q <= 0 || $v < 0 ) {
			return null;
		}
		$attributes = array();
		$product    = isset( $item['data'] ) ? $item['data'] : null;
		$chosen     = isset( $item['variation'] ) && is_array( $item['variation'] ) ? $item['variation'] : array();
		if ( $v > 0 && is_object( $product ) && method_exists( $product, 'get_variation_attributes' ) ) {
			foreach ( (array) $product->get_variation_attributes() as $key => $own ) {
				if ( '' === $own && is_string( $key ) && 0 === strpos( $key, 'attribute_' ) && isset( $chosen[ $key ] ) && is_string( $chosen[ $key ] ) && '' !== $chosen[ $key ] ) {
					$attributes[ substr( $key, strlen( 'attribute_' ) ) ] = $chosen[ $key ];
				}
			}
		}
		return array(
			'product_id'   => $p,
			'quantity'     => $q,
			'variation_id' => $v,
			'attributes'   => $attributes,
		);
	}

	// ---- the handler ----------------------------------------------------------

	/**
	 * `template_redirect` (priority 1, before the canonical redirect): opens
	 * a link. Any `vrt_cart` request ends in the redirect to the cart; only a
	 * valid payload changes the cart. Nothing happens when headers were
	 * already sent (no redirect is possible then).
	 *
	 * @return void
	 */
	public static function handle() {
		// A link from a reminder e-mail cannot carry a nonce: every line is
		// re-checked (part 2), and a payload only adds published, purchasable
		// products to the visitor's own cart.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- an e-mailed link, like WooCommerce's own ?add-to-cart=; every line is re-checked.
		if ( ! isset( $_GET[ self::QUERY_ARG ] ) ) {
			return;
		}
		$query = self::request_query();
		try {
			if ( ! function_exists( 'WC' ) || ! function_exists( 'wc_get_cart_url' ) || ! Verity_Storefront_Cart_Events::send_no_store() ) {
				return;
			}
			$lines = self::decode( isset( $query[ self::QUERY_ARG ] ) ? $query[ self::QUERY_ARG ] : null );
			$cart  = self::cart();
			if ( null !== $lines && null !== $cart ) {
				foreach ( $lines as $line ) {
					self::apply( $cart, $line );
				}
			}
			self::redirect( self::target( wc_get_cart_url(), $query ) );
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * The request values this handler uses, sanitized as they are read: the
	 * payload (QUERY_ARG) and the QUERY_KEEP keys, each a string through
	 * sanitize_text_field(). Every other key, and every non-string value, is
	 * never read. decode() then validates the payload and target() each kept
	 * value against its allowlist.
	 *
	 * @return array<string, string>
	 */
	private static function request_query() {
		$query = array();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see handle(); only the keys are read here.
		foreach ( array_keys( $_GET ) as $key ) {
			if ( ! is_string( $key ) || ( self::QUERY_ARG !== $key && 1 !== preg_match( self::QUERY_KEEP, $key ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see handle().
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see handle().
				$query[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		return $query;
	}

	/**
	 * Adds one line to the cart when every check passes (merge: raises the
	 * line to the link's quantity, never lowers it). The quantity is already
	 * at most MAX_QUANTITY (decode()); here it is capped at what may be
	 * bought (sold individually, stock) and at the stock left after what the
	 * cart already holds of the same stock, on any line. An error skips the
	 * line.
	 *
	 * @param object $cart The cart (WC_Cart).
	 * @param array  $line A decoded line.
	 * @return void
	 */
	private static function apply( $cart, array $line ) {
		try {
			$checked = self::check( $line );
			if ( null === $checked ) {
				return;
			}
			list( $target, $attributes ) = $checked;

			$p        = $line['product_id'];
			$v        = $line['variation_id'];
			$max      = (int) $target->get_max_purchase_quantity();
			$desired  = $max > 0 ? min( $line['quantity'], $max ) : $line['quantity'];
			$existing = self::quantity_in_cart( $cart, $cart->generate_cart_id( $p, $v, $attributes ) );
			$delta    = $desired - $existing;
			if ( $target->managing_stock() && ! $target->backorders_allowed() ) {
				$held  = $cart->get_cart_item_quantities();
				$id    = $target->get_stock_managed_by_id();
				$held  = is_array( $held ) && isset( $held[ $id ] ) ? (int) $held[ $id ] : 0;
				$delta = min( $delta, (int) $target->get_stock_quantity() - $held );
			}
			if ( $delta <= 0 ) {
				return;
			}
			$cart->add_to_cart( $p, $delta, $v, $attributes );
		} catch ( \Throwable $e ) {
			self::log( $e );
		}
	}

	/**
	 * Our checks on one line: the product (or variation) that would go into
	 * the cart and the full attribute set, or null to skip. Published means
	 * `status == publish` (and the parent's for a variation), never
	 * `is_purchasable()` alone: on WooCommerce 9.0 that is true for a draft
	 * when the user may edit it (step 0).
	 *
	 * @param array $line A decoded line.
	 * @return array{0: object, 1: array<string, string>}|null
	 */
	private static function check( array $line ) {
		$product = wc_get_product( $line['product_id'] );
		if ( ! self::sellable( $product ) || $product->is_type( 'variation' ) ) {
			return null;
		}
		if ( ! $product->is_type( 'variable' ) ) {
			return 0 === $line['variation_id'] && array() === $line['attributes'] ? array( $product, array() ) : null;
		}
		if ( $line['variation_id'] <= 0 ) {
			return null;
		}
		$variation = wc_get_product( $line['variation_id'] );
		if ( ! self::sellable( $variation ) || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $line['product_id'] ) {
			return null;
		}
		$own        = (array) $variation->get_variation_attributes();
		$attributes = array();
		foreach ( (array) $product->get_attributes() as $attribute ) {
			if ( ! is_object( $attribute ) || ! $attribute->get_variation() ) {
				continue;
			}
			$key   = 'attribute_' . sanitize_title( $attribute->get_name() );
			$fixed = isset( $own[ $key ] ) ? (string) $own[ $key ] : '';
			if ( '' !== $fixed ) {
				$attributes[ $key ] = $fixed;
				continue;
			}
			$value = isset( $line['attributes'][ $key ] ) ? $line['attributes'][ $key ] : null;
			if ( null === $value || ! in_array( $value, (array) $attribute->get_slugs(), true ) ) {
				return null;
			}
			$attributes[ $key ] = $value;
		}
		return array( $variation, $attributes );
	}

	/**
	 * Whether a product exists, is published, purchasable and in stock.
	 *
	 * @param mixed $product wc_get_product()'s answer.
	 * @return bool
	 */
	private static function sellable( $product ) {
		return is_object( $product )
			&& 'publish' === $product->get_status()
			&& $product->is_purchasable()
			&& $product->is_in_stock();
	}

	/**
	 * The quantity of a cart line, 0 when it is not in the cart.
	 *
	 * @param object $cart    The cart.
	 * @param string $cart_id The line's cart id.
	 * @return int
	 */
	private static function quantity_in_cart( $cart, $cart_id ) {
		$key = $cart->find_product_in_cart( $cart_id );
		if ( '' === $key || ! is_string( $key ) ) {
			return 0;
		}
		$items = $cart->get_cart();
		return isset( $items[ $key ]['quantity'] ) && is_numeric( $items[ $key ]['quantity'] ) ? (int) $items[ $key ]['quantity'] : 0;
	}

	/**
	 * The live cart, or null.
	 *
	 * @return object|null
	 */
	private static function cart() {
		$wc = WC();
		if ( ! is_object( $wc ) || ! isset( $wc->cart ) || ! is_object( $wc->cart ) || ! method_exists( $wc->cart, 'add_to_cart' ) ) {
			return null;
		}
		return $wc->cart;
	}

	/**
	 * Sends the 302 and ends the request.
	 *
	 * @param string $url The target (the cart).
	 * @return void
	 */
	private static function redirect( $url ) {
		if ( null !== self::$io[0] ) {
			call_user_func( self::$io[0], $url );
			return;
		}
		wp_safe_redirect( $url, 302, 'Verity Storefront' );
		exit;
	}

	/**
	 * Logs an error once per request, class name only: never the payload or
	 * the error message (WooCommerce's names a product the link claimed).
	 *
	 * @param \Throwable $e The error.
	 * @return void
	 */
	private static function log( \Throwable $e ) {
		if ( self::$logged ) {
			return;
		}
		self::$logged = true;
		$line         = 'verity-storefront: cart recovery link failed: ' . get_class( $e );
		if ( null !== self::$io[1] ) {
			call_user_func( self::$io[1], $line );
			return;
		}
		Verity_Storefront_Log::error( $line );
	}

	/**
	 * Whether an array is a list (array_is_list needs PHP 8.1).
	 *
	 * @param array $a The array.
	 * @return bool
	 */
	private static function is_list( array $a ) {
		return array() === $a || array_keys( $a ) === range( 0, count( $a ) - 1 );
	}
}
