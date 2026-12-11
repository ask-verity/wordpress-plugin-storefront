<?php
/**
 * Prints the tags in the storefront's head.
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the settings and the WordPress/WooCommerce context, decides per tag
 * what renders (`plan`, pure: the status box on Settings → Verity calls the
 * same function), and prints with core's script-tag functions, which escape
 * every attribute.
 *
 * Every attribute is identical for every visitor (no cookie or request value
 * is read), so a full-page cache is safe. The one exception is
 * `data-meta-external-id`, rendered only for a logged-in customer with
 * server-side conversions on; WordPress page caches do not serve pages to
 * logged-in users. `data-commerce-events` follows a site setting, the same
 * for every visitor, except on an order-received page (per visitor and
 * uncached) where the plugin prints the purchase.
 */
final class Verity_Storefront_Tags {

	/**
	 * Whether a render error was already logged in this request.
	 *
	 * @var bool
	 */
	private static $logged = false;

	/**
	 * Hooks the renderer. Priority 1: the tags print right after the charset
	 * or title, before every other script (measured in plan step 0), so the
	 * Pixel's stub exists before anything calls vrt().
	 */
	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'render' ), 1 );
	}

	/**
	 * The wp_head callback. A render error never breaks the page: it prints
	 * nothing and logs only the error class (never a setting value), once.
	 */
	public static function render() {
		try {
			$plan = self::plan( Verity_Storefront_Settings::get_options(), self::context() );
			foreach ( array( 'pixel', 'search', 'chat' ) as $tag ) {
				if ( isset( $plan[ $tag ]['src'] ) ) {
					self::print_tag( $tag, $plan[ $tag ] );
				}
			}
		} catch ( \Throwable $e ) {
			if ( ! self::$logged ) {
				self::$logged = true;
				Verity_Storefront_Log::error( 'verity-storefront: tag render failed: ' . get_class( $e ) );
			}
		}
	}

	/**
	 * The WordPress/WooCommerce facts `plan` needs, read once.
	 *
	 * @return array<string, mixed>
	 */
	public static function context() {
		$woo = class_exists( 'WooCommerce' );
		return array(
			'woocommerce'          => $woo,
			'allow_non_production' => defined( 'VERITY_STOREFRONT_ALLOW_STAGING' ) && true === constant( 'VERITY_STOREFRONT_ALLOW_STAGING' ),
			'rest_url'             => $woo ? rest_url() : '',
			'home_url'             => home_url( '/' ),
			'currency'             => ( $woo && function_exists( 'get_woocommerce_currency' ) ) ? get_woocommerce_currency() : '',
			'currency_switcher'    => $woo ? self::currency_switcher() : null,
			'conversions'          => $woo && class_exists( 'Verity_Storefront_Conversions_Settings' ) && Verity_Storefront_Conversions_Settings::enabled(),
			'customer_id'          => $woo ? self::customer_id() : 0,
			'commerce_events'      => $woo ? self::commerce_events() : null,
			'identify_checkout'    => $woo && class_exists( 'Verity_Storefront_Cart_Events_Settings' ) && Verity_Storefront_Cart_Events_Settings::identify(),
		);
	}

	/**
	 * The Pixel's `data-commerce-events` value while "Send shop events" is on
	 * (the plugin is then the page's only source of shop events, ADR-0641
	 * §5), else null: `woocommerce-purchase` on an order-received page where
	 * the plugin prints the purchase itself (the Pixel then also mutes a
	 * mirrored dataLayer purchase), decided once per request at
	 * template_redirect with the renderer's own predicate
	 * (Verity_Storefront_Conversions::page_prints_purchase: on a block theme
	 * the thank-you hook has already printed the purchase when wp_head
	 * runs); `woocommerce` everywhere else. That page is per visitor and
	 * decided uncacheable, so a value per page is safe there.
	 *
	 * @return string|null
	 */
	public static function commerce_events() {
		if ( ! class_exists( 'Verity_Storefront_Cart_Events_Settings' ) || ! Verity_Storefront_Cart_Events_Settings::enabled() ) {
			return null;
		}
		if ( class_exists( 'Verity_Storefront_Conversions' ) && Verity_Storefront_Conversions::page_prints_purchase() ) {
			return 'woocommerce-purchase';
		}
		return 'woocommerce';
	}

	/**
	 * The logged-in user's id (a WooCommerce order's `customer_id` is the
	 * user id), or 0 for a guest.
	 *
	 * @return int
	 */
	public static function customer_id() {
		if ( ! is_user_logged_in() ) {
			return 0;
		}
		$id = (int) get_current_user_id();
		return $id > 0 ? $id : 0;
	}

	/**
	 * Per tag: `src` + `attrs` when it renders, else `reason` (a short English
	 * sentence for the status box). Pure: options and context in.
	 *
	 * @param array<string, mixed> $o Options (Verity_Storefront_Settings::get_options()).
	 * @param array<string, mixed> $c Context (self::context()).
	 * @return array<string, array<string, mixed>>
	 */
	public static function plan( array $o, array $c ) {
		$env      = Verity_Storefront_Validation::environment( (string) $o['environment'], ! empty( $c['allow_non_production'] ) );
		$woo      = ! empty( $c['woocommerce'] );
		$has_key  = null !== Verity_Storefront_Validation::site_key( $o['site_key'] );
		$no_key   = __( 'No valid site key.', 'verity' );
		$out      = array();
		$invalid  = __( 'A setting has an invalid value; nothing is rendered.', 'verity' );
		$disabled = __( 'Switched off.', 'verity' );

		// The Pixel. On a WooCommerce store the purpose is always marketing:
		// Verity refuses Analytics there, and an analytics tag on a marketing
		// site would write the visitor id after analytics-only consent.
		if ( empty( $o['pixel_enabled'] ) ) {
			$out['pixel'] = array( 'reason' => $disabled );
		} elseif ( ! $has_key ) {
			$out['pixel'] = array( 'reason' => $no_key );
		} else {
			// The vendor ids are copies the merchant pastes from Verity, which
			// shows them only when they render there; so both flags are on here.
			$attrs        = Verity_Storefront_Tag_Attributes::pixel(
				$o['site_key'],
				$o['consent_mode'],
				$woo ? 'marketing' : $o['consent_purpose'],
				$o['onetrust_analytics'],
				$o['onetrust_marketing'],
				$o['pinterest_tag_id'],
				$o['meta_pixel_id'],
				$o['ga4_measurement_id'],
				true,
				true
			);
			$attrs        = Verity_Storefront_Tag_Attributes::pixel_woocommerce(
				$attrs,
				$woo,
				! empty( $c['conversions'] ),
				isset( $c['customer_id'] ) ? (int) $c['customer_id'] : 0,
				isset( $c['commerce_events'] ) ? $c['commerce_events'] : null,
				! empty( $c['identify_checkout'] )
			);
			$out['pixel'] = null === $attrs
				? array( 'reason' => $invalid )
				: array(
					'src'   => Verity_Storefront_Tag_Attributes::script_url( $env, 'pixel' ),
					'attrs' => $attrs,
				);
		}

		// The site-search loader.
		if ( empty( $o['search_enabled'] ) ) {
			$out['search'] = array( 'reason' => $disabled );
		} elseif ( ! $has_key ) {
			$out['search'] = array( 'reason' => $no_key );
		} elseif ( $woo && null !== $c['currency_switcher'] ) {
			// The loader hides prices and add-to-cart when the visitor's currency
			// differs from the index; with a switcher the HTML is per visitor and
			// a page cache serves it to others, so omitting the currency would be
			// the unsafe direction. Fail closed (plan step 0).
			$out['search'] = array(
				/* translators: %s: name of the currency switcher plugin or hook. */
				'reason' => sprintf( __( 'A currency switcher is active (%s); search stays off so no visitor sees prices in the wrong currency.', 'verity' ), $c['currency_switcher'] ),
			);
		} else {
			$attrs         = Verity_Storefront_Tag_Attributes::search(
				$o['site_key'],
				$woo ? 'woocommerce' : 'generic',
				$o['search_selector'],
				$woo ? self::wp_root( (string) $c['rest_url'], (string) $c['home_url'] ) : null,
				$woo ? Verity_Storefront_Validation::currency( $c['currency'] ) : null
			);
			$out['search'] = null === $attrs
				? array( 'reason' => $invalid )
				: array(
					'src'   => Verity_Storefront_Tag_Attributes::script_url( $env, 'search' ),
					'attrs' => $attrs,
				);
		}

		// The website chat loader.
		$chat_src = Verity_Storefront_Tag_Attributes::script_url( $env, 'chat' );
		if ( empty( $o['chat_enabled'] ) ) {
			$out['chat'] = array( 'reason' => $disabled );
		} elseif ( ! $has_key ) {
			$out['chat'] = array( 'reason' => $no_key );
		} elseif ( null === $chat_src ) {
			$out['chat'] = array( 'reason' => __( 'The development environment has no chat.', 'verity' ) );
		} else {
			$out['chat'] = array(
				'src'   => $chat_src,
				'attrs' => Verity_Storefront_Tag_Attributes::chat( $o['site_key'] ),
			);
		}
		return $out;
	}

	/**
	 * The loader's `data-wp-root`: the path and query of `rest_url()`, or null
	 * (the attribute is dropped, the loader stays) when REST sits on another
	 * host than the site or the path is outside the loader's shape (a `lang=`
	 * query, a percent-encoded directory: a known limit of the shared rule).
	 *
	 * @param string $rest_url Absolute REST URL.
	 * @param string $home_url Absolute home URL.
	 * @return string|null
	 */
	public static function wp_root( $rest_url, $home_url ) {
		$rest = wp_parse_url( $rest_url );
		$home = wp_parse_url( $home_url );
		if ( ! is_array( $rest ) || ! is_array( $home ) || empty( $rest['host'] ) || empty( $home['host'] ) ) {
			return null;
		}
		if ( strtolower( $rest['host'] ) !== strtolower( $home['host'] ) ) {
			return null;
		}
		$root = ( isset( $rest['path'] ) ? $rest['path'] : '/' ) . ( isset( $rest['query'] ) ? '?' . $rest['query'] : '' );
		return Verity_Storefront_Validation::wp_root( $root );
	}

	/**
	 * The name of an active currency switcher, or null. The known ones by
	 * their own markers, and anything hooked on `woocommerce_currency` as the
	 * catch-all (a switcher has to change the currency somewhere; WooPayments
	 * multi-currency is caught there, its class exists also when it is off).
	 * Reads no other plugin's options.
	 *
	 * @return string|null
	 */
	public static function currency_switcher() {
		$known = array(
			'WPML WooCommerce Multilingual' => defined( 'WCML_VERSION' ),
			'CURCY'                         => defined( 'WOOMULTI_CURRENCY_F_VERSION' ) || defined( 'WOOMULTI_CURRENCY_VERSION' ),
			'Aelia Currency Switcher'       => class_exists( 'WC_Aelia_CurrencySwitcher' ),
		);
		foreach ( $known as $name => $active ) {
			if ( $active ) {
				return $name;
			}
		}
		return has_filter( 'woocommerce_currency' ) ? 'woocommerce_currency filter' : null;
	}

	/**
	 * Prints one tag through core: the opt-outs first (Cloudflare needs
	 * data-cfasync before src; WP 7 sorts attributes by name, WP 6.5 keeps
	 * array order), then src, async, the referrer policy on the loaders, then
	 * the data attributes.
	 *
	 * @param string               $tag  pixel|search|chat.
	 * @param array<string, mixed> $plan The tag's plan entry.
	 */
	private static function print_tag( $tag, array $plan ) {
		$opt_out = self::pairs( Verity_Storefront_Tag_Attributes::OPT_OUT );
		if ( 'pixel' === $tag ) {
			wp_print_inline_script_tag( Verity_Storefront_Tag_Attributes::PIXEL_STUB, $opt_out );
		}
		$attributes = $opt_out + array(
			'src'   => $plan['src'],
			'async' => true,
		);
		if ( 'pixel' !== $tag ) {
			// The page URL may carry the visitor's search (`/?s=…`).
			$attributes['referrerpolicy'] = 'no-referrer';
		}
		wp_print_script_tag( $attributes + self::pairs( $plan['attrs'] ) );
	}

	/**
	 * A list of pairs as the associative array core's functions take.
	 *
	 * @param array<int, array{0: string, 1: mixed}> $pairs Pairs.
	 * @return array<string, mixed>
	 */
	private static function pairs( array $pairs ) {
		$out = array();
		foreach ( $pairs as $pair ) {
			$out[ $pair[0] ] = $pair[1];
		}
		return $out;
	}
}
