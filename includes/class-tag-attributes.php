<?php
/**
 * The three tags' attributes: values in, an ordered attribute list out.
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions, no WordPress calls.
 *
 * The same rules as Verity's own renderers: the Pixel's `snippet_attributes`
 * (apps/backend/services/verity_pixel/sites.py), the loader's
 * `loader_attributes` (apps/backend/services/site_search/loader_snippet.py)
 * and the chat loader's one attribute (packages/chat-widget/src/loader.ts).
 * The shared vector files in the Verity monorepo run against both sides
 * (tests/TagAttributesTest.php), so the order and the refusals cannot drift.
 *
 * A value outside its shape returns null: render NO tag rather than a tag that
 * quietly does less than it says. The output lands in a merchant's HTML.
 *
 * Every attribute name comes from a closed list held here, never from a
 * setting. Lists are `array( array( name, value ), ... )` so the order is the
 * contract (an associative array would hide a reorder from the vectors).
 */
final class Verity_Storefront_Tag_Attributes {

	/**
	 * The Pixel's one-line queue stub, printed inline before the Pixel tag.
	 */
	const PIXEL_STUB = 'window.vrt=window.vrt||function(){(vrt.q=vrt.q||[]).push(arguments)};';

	/**
	 * The Pixel tag's attributes, in render order (sites.py SNIPPET_ATTRIBUTE_NAMES).
	 */
	const PIXEL_ATTRIBUTE_NAMES = array(
		'data-site',
		'data-consent-mode',
		'data-consent-purpose',
		'data-onetrust-analytics',
		'data-onetrust-marketing',
		'data-pinterest-tag',
		'data-meta-pixel',
		'data-ga4-measurement-id',
	);

	/**
	 * The Pixel attributes only this plugin renders, after the builder's
	 * list and in this order (sites.py WOOCOMMERCE_PLUGIN_ATTRIBUTE_NAMES; the
	 * `woocommerce` rows of snippet_vectors.json): `data-platform` makes the
	 * Pixel write the order carrier cookie, `data-meta-external-id` is the
	 * logged-in customer's bare id for Meta's `external_id`, and
	 * `data-commerce-events` makes this plugin the page's one commerce source
	 * (ADR-0641), and `data-identify-checkout` makes wc1.js identify the
	 * address typed in the checkout e-mail field (plan 2026-12-07 the
	 * WordPress plugin feeds the abandoned-cart journey, part 6). No Verity
	 * backend knows the visitor or the store's checkout, so the builder never
	 * emits them and no setting can name them.
	 */
	const PIXEL_WOOCOMMERCE_ATTRIBUTE_NAMES = array(
		'data-platform',
		'data-meta-external-id',
		'data-commerce-events',
		'data-identify-checkout',
	);

	/**
	 * The one value of `data-identify-checkout` (sites.py
	 * WOOCOMMERCE_IDENTIFY_CHECKOUT_VALUE), the value the SDK gates on.
	 */
	const PIXEL_IDENTIFY_CHECKOUT_VALUE = '1';

	/**
	 * The closed values of `data-commerce-events` (sites.py
	 * WOOCOMMERCE_COMMERCE_EVENTS_VALUES): `woocommerce` with "Send shop
	 * events" on, `woocommerce-purchase` on an order-received page where the
	 * plugin prints the purchase itself.
	 */
	const PIXEL_COMMERCE_EVENTS_VALUES = array(
		'woocommerce',
		'woocommerce-purchase',
	);

	/** The `data-platform` value the Pixel switches the carrier on for. */
	const PIXEL_PLATFORM = 'woocommerce';

	/**
	 * The loader tag's attributes, in render order (loader_snippet.py ATTRIBUTE_NAMES).
	 */
	const SEARCH_ATTRIBUTE_NAMES = array(
		'data-site',
		'data-platform',
		'data-presentment-currency',
		'data-selector',
		'data-wp-root',
	);

	/**
	 * The chat loader reads nothing but its key.
	 */
	const CHAT_ATTRIBUTE_NAMES = array( 'data-site' );

	/**
	 * The platforms the loader accepts (loader_snippet.py PLATFORMS). A
	 * WordPress site is never Shopify; it stays so the shared vectors run as is.
	 */
	const PLATFORMS = array( 'woocommerce', 'shopify', 'generic' );

	/**
	 * The REST root the loader assumes when the tag names none.
	 */
	const DEFAULT_WP_ROOT = '/wp-json/';

	/**
	 * Attributes that keep JS-optimisation plugins off our tags (measured in
	 * plan step 0): Cloudflare Rocket Loader (data-cfasync, before src),
	 * LiteSpeed (data-no-optimize: without it, it inlines v1.js into a local
	 * file and the tag's data-site is gone), Autoptimize (data-noptimize, for the
	 * inline stub), LiteSpeed delay (data-no-defer), WP Rocket minify/combine
	 * (data-no-minify) and Delay JS (nowprocket, a boolean attribute). A closed
	 * list, first on every tag and on the stub.
	 */
	const OPT_OUT = array(
		array( 'data-cfasync', 'false' ),
		array( 'data-no-optimize', '1' ),
		array( 'data-noptimize', '1' ),
		array( 'data-no-defer', '1' ),
		array( 'data-no-minify', '1' ),
		array( 'nowprocket', true ),
	);

	/**
	 * Fixed hosts per environment; never a free host. Development is a
	 * developer's local stack behind a tunnel and has no chat host.
	 */
	const HOSTS = array(
		'production'  => array(
			'pixel'  => 'px.vrtdg.com',
			'search' => 'search.vrtdg.com',
			'chat'   => 'chat.vrtdg.com',
		),
		'staging'     => array(
			'pixel'  => 'px-staging.vrtdg.com',
			'search' => 'search-staging.vrtdg.com',
			'chat'   => 'chat-staging.vrtdg.com',
		),
		'development' => array(
			'pixel'  => 'px-dev.vrtdg.com',
			'search' => 'search-dev.vrtdg.com',
			'chat'   => null,
		),
	);

	/**
	 * The script file per service.
	 */
	const FILES = array(
		'pixel'  => 'v1.js',
		'search' => 's1.js',
		'chat'   => 'c1.js',
	);

	/**
	 * The script URL of a service in an environment, or null when that
	 * environment has none (chat on development) or either name is unknown.
	 *
	 * @param string $environment production|staging|development.
	 * @param string $service     pixel|search|chat.
	 * @return string|null
	 */
	public static function script_url( $environment, $service ) {
		if ( ! isset( self::HOSTS[ $environment ][ $service ] ) ) {
			return null;
		}
		return 'https://' . self::HOSTS[ $environment ][ $service ] . '/' . self::FILES[ $service ];
	}

	/**
	 * The Pixel tag's attributes in order, or null to render nothing.
	 *
	 * Mode and purpose render only their non-default value (an unknown one is
	 * the default, as in Verity). An empty OneTrust group is unset (the SDK
	 * default). The ad tags render only with `$vendor_tags` (the account's flag
	 * in Verity) and Meta only with `$meta_pixel` as well (a Meta destination
	 * uses the pixel); an id is shape-checked only when it would render, as in
	 * sites.py. The GA4 measurement id renders whenever it is set.
	 *
	 * @param string $site_key      Pixel site key.
	 * @param string $consent_mode  auto|manual.
	 * @param string $purpose       marketing|analytics.
	 * @param string $ot_analytics  OneTrust analytics group or ''.
	 * @param string $ot_marketing  OneTrust marketing group or ''.
	 * @param string $pinterest_tag Pinterest Tag id or ''.
	 * @param string $meta_pixel_id Meta Pixel id or ''.
	 * @param string $ga4_id        GA4 measurement id or ''.
	 * @param bool   $vendor_tags   Whether the ad tags render at all.
	 * @param bool   $meta_pixel    Whether the Meta Pixel renders.
	 * @return array<int, array{0: string, 1: string}>|null
	 */
	public static function pixel( $site_key, $consent_mode, $purpose, $ot_analytics, $ot_marketing, $pinterest_tag, $meta_pixel_id, $ga4_id, $vendor_tags, $meta_pixel ) {
		if ( null === Verity_Storefront_Validation::site_key( $site_key ) ) {
			return null;
		}
		$attrs = array( array( 'data-site', $site_key ) );
		if ( 'manual' === $consent_mode ) {
			$attrs[] = array( 'data-consent-mode', 'manual' );
		}
		if ( 'analytics' === $purpose ) {
			$attrs[] = array( 'data-consent-purpose', 'analytics' );
		}
		// sites.py sorts the groups by purpose: analytics before marketing.
		$groups = array(
			'analytics' => $ot_analytics,
			'marketing' => $ot_marketing,
		);
		foreach ( $groups as $group_purpose => $group ) {
			if ( '' === $group || null === $group ) {
				continue;
			}
			if ( null === Verity_Storefront_Validation::onetrust_group( $group ) ) {
				return null;
			}
			$attrs[] = array( 'data-onetrust-' . $group_purpose, $group );
		}
		if ( true === $vendor_tags && '' !== (string) $pinterest_tag ) {
			if ( null === Verity_Storefront_Validation::pinterest_tag_id( $pinterest_tag ) ) {
				return null;
			}
			$attrs[] = array( 'data-pinterest-tag', $pinterest_tag );
		}
		if ( true === $vendor_tags && true === $meta_pixel && '' !== (string) $meta_pixel_id ) {
			if ( null === Verity_Storefront_Validation::meta_pixel_id( $meta_pixel_id ) ) {
				return null;
			}
			$attrs[] = array( 'data-meta-pixel', $meta_pixel_id );
		}
		if ( '' !== (string) $ga4_id ) {
			if ( null === Verity_Storefront_Validation::ga4_measurement_id( $ga4_id ) ) {
				return null;
			}
			$attrs[] = array( 'data-ga4-measurement-id', $ga4_id );
		}
		return self::closed( $attrs, self::PIXEL_ATTRIBUTE_NAMES );
	}

	/**
	 * The Pixel attributes with the plugin-only attributes appended, or the
	 * list unchanged.
	 *
	 * With "Send orders server-side" on, on a WooCommerce store:
	 * `data-platform="woocommerce"` always, and `data-meta-external-id` only
	 * for a logged-in customer (`$customer_id` > 0) on a tag that carries
	 * `data-meta-pixel` (our Meta tag fires), as the Shopify theme embed
	 * renders it. The value is the bare customer id as a decimal string: the
	 * Pixel accepts only digits there and Meta's fbevents sends sha256 of the
	 * string, which is the digest Verity's server-side leg sends for the
	 * order's `customer_id` (meta_external_id_vectors.json). A guest has none.
	 *
	 * Independently of that switch, `data-commerce-events` when
	 * `$commerce_events` is one of PIXEL_COMMERCE_EVENTS_VALUES (null with
	 * "Send shop events" off; any other value renders no attribute), and
	 * last `data-identify-checkout="1"` with "Identify shoppers by e-mail"
	 * on (`$identify_checkout` true), only next to `data-commerce-events`:
	 * wc1.js, which reads the field, loads only on such a page. The same on
	 * every page, so a cached page stays the same for every visitor.
	 *
	 * @param array<int, array{0: string, 1: string}>|null $attrs           The Pixel list (pixel()), or null.
	 * @param bool                                         $woocommerce     Whether WooCommerce is active.
	 * @param bool                                         $conversions     Whether "Send orders server-side" is on.
	 * @param int                                          $customer_id     The logged-in user id, 0 for a guest.
	 * @param string|null                                  $commerce_events The `data-commerce-events` value, or null.
	 * @param bool                                         $identify_checkout Whether "Identify shoppers by e-mail" is on.
	 * @return array<int, array{0: string, 1: string}>|null
	 */
	public static function pixel_woocommerce( $attrs, $woocommerce, $conversions, $customer_id, $commerce_events = null, $identify_checkout = false ) {
		if ( null === $attrs || true !== $woocommerce ) {
			return $attrs;
		}
		$events = in_array( $commerce_events, self::PIXEL_COMMERCE_EVENTS_VALUES, true );
		if ( true !== $conversions && ! $events ) {
			return $attrs;
		}
		if ( true === $conversions ) {
			$meta = false;
			foreach ( $attrs as $pair ) {
				if ( 'data-meta-pixel' === $pair[0] ) {
					$meta = true;
				}
			}
			$attrs[] = array( 'data-platform', self::PIXEL_PLATFORM );
			if ( $meta && is_int( $customer_id ) && $customer_id > 0 ) {
				$attrs[] = array( 'data-meta-external-id', (string) $customer_id );
			}
		}
		if ( $events ) {
			$attrs[] = array( 'data-commerce-events', $commerce_events );
			if ( true === $identify_checkout ) {
				$attrs[] = array( 'data-identify-checkout', self::PIXEL_IDENTIFY_CHECKOUT_VALUE );
			}
		}
		return self::closed( $attrs, array_merge( self::PIXEL_ATTRIBUTE_NAMES, self::PIXEL_WOOCOMMERCE_ATTRIBUTE_NAMES ) );
	}

	/**
	 * The loader tag's attributes in order, or null to render nothing: a port
	 * of `loader_attributes`, where every ValueError is null.
	 *
	 * A null or CSS-blank selector is the widget default (no attribute). The
	 * REST root is WooCommerce only and left out when it is the default; a root
	 * off WooCommerce refuses the tag, as in Verity (the caller never passes
	 * one there). A null currency is no attribute.
	 *
	 * @param string      $site_key Pixel site key.
	 * @param string      $platform woocommerce|generic (shopify: vectors only).
	 * @param string|null $selector The search field selector.
	 * @param string|null $wp_root  The relative REST root.
	 * @param string|null $currency ISO 4217 code.
	 * @return array<int, array{0: string, 1: string}>|null
	 */
	public static function search( $site_key, $platform, $selector, $wp_root, $currency ) {
		if ( null === Verity_Storefront_Validation::site_key( $site_key ) ) {
			return null;
		}
		if ( ! in_array( $platform, self::PLATFORMS, true ) ) {
			return null;
		}
		$attrs = array( array( 'data-site', $site_key ), array( 'data-platform', $platform ) );
		if ( null !== $currency ) {
			if ( null === Verity_Storefront_Validation::currency( $currency ) ) {
				return null;
			}
			$attrs[] = array( 'data-presentment-currency', $currency );
		}
		if ( null !== $selector && ! Verity_Storefront_Validation::is_blank_selector( $selector ) ) {
			if ( null === Verity_Storefront_Validation::selector( $selector ) ) {
				return null;
			}
			$attrs[] = array( 'data-selector', $selector );
		}
		if ( null !== $wp_root ) {
			if ( 'woocommerce' !== $platform || null === Verity_Storefront_Validation::wp_root( $wp_root ) ) {
				return null;
			}
			if ( self::DEFAULT_WP_ROOT !== $wp_root ) {
				$attrs[] = array( 'data-wp-root', $wp_root );
			}
		}
		return self::closed( $attrs, self::SEARCH_ATTRIBUTE_NAMES );
	}

	/**
	 * The chat loader's attributes, or null to render nothing.
	 *
	 * @param string $site_key Pixel site key.
	 * @return array<int, array{0: string, 1: string}>|null
	 */
	public static function chat( $site_key ) {
		if ( null === Verity_Storefront_Validation::site_key( $site_key ) ) {
			return null;
		}
		return self::closed( array( array( 'data-site', $site_key ) ), self::CHAT_ATTRIBUTE_NAMES );
	}

	/**
	 * The list itself, or null when a name is outside its closed set or a value
	 * is not a string (a last wall; the builders above only add listed names).
	 *
	 * @param array<int, array{0: string, 1: mixed}> $attrs List of pairs.
	 * @param string[]                               $names The closed set.
	 * @return array<int, array{0: string, 1: string}>|null
	 */
	private static function closed( array $attrs, array $names ) {
		foreach ( $attrs as $pair ) {
			if ( ! in_array( $pair[0], $names, true ) || ! is_string( $pair[1] ) ) {
				return null;
			}
		}
		return $attrs;
	}
}
