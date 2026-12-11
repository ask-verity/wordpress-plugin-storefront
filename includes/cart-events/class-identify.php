<?php
/**
 * Identify a logged-in shopper by e-mail (plan 2026-12-07 the WordPress
 * plugin feeds the abandoned-cart journey, part 6).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints `vrt('identify', {email})` once per WooCommerce session for a
 * logged-in shopper, behind "Identify shoppers by e-mail" (off by default).
 *
 * - When: the first full page of a session without an earlier identify of
 *   this user (the session key holds the identified user id), and the first
 *   page after a login on this browser (`wp_login` sets the cookie
 *   LOGIN_COOKIE: a logged-in WooCommerce session is shared by every device
 *   of that user, so the session key alone would skip a second device).
 * - Where: only inline, in the footer of a page Verity_Storefront_Cart_Events
 *   decided no-store at `template_redirect`. Never in a fragment or a Store
 *   API answer (WooCommerce keeps fragments in `sessionStorage`), never
 *   through the event queue (it takes only the two cart deltas).
 * - Done: the key is written and the cookie expired only by the footer that
 *   printed it; a page whose headers were already sent leaves both for the
 *   next page.
 *
 * The identify is unverified: anyone may type any address. The Pixel records
 * it as an `identify` event with the address outside `props`, so it never
 * reaches the Meta pixel or the Pinterest Tag. The site-signed plan
 * (2026-12-07-a-site-signed-identify-from-a-logged-in-wordpress-account.md)
 * replaces this renderer and owns the switch.
 *
 * The checkout e-mail field is identified by `wc1.js`, behind the Pixel tag
 * attribute `data-identify-checkout` (Verity_Storefront_Tag_Attributes).
 */
final class Verity_Storefront_Identify {

	/** The WooCommerce session key: the user id last identified in this session. */
	const SESSION_KEY = 'verity_storefront_identified';

	/** The cookie a login sets so the next page identifies on this browser. */
	const LOGIN_COOKIE = 'verity_identify';

	/** How long the login cookie lives, in seconds. */
	const MAX_AGE = 300;

	/** The longest address printed (RFC 5321 path limit). */
	const MAX_EMAIL = 254;

	/**
	 * Whether the switch is on and shop events run (init()).
	 *
	 * @var bool
	 */
	private static $on = false;

	/**
	 * Hooks the login cookie and turns the page decision on, when the module
	 * runs; nothing otherwise.
	 *
	 * @param bool $run Shop events run (Verity_Storefront_Cart_Events::should_run) and the switch is on.
	 * @return void
	 */
	public static function init( bool $run ) {
		self::$on = $run;
		if ( $run ) {
			add_action( 'wp_login', array( __CLASS__, 'on_login' ), 10, 0 );
		}
	}

	/**
	 * Forgets the request state (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$on = false;
	}

	/**
	 * `wp_login`: the next page on this browser identifies. The cookie
	 * carries no personal data. Catches everything: a login must never break
	 * over an identify.
	 *
	 * @param callable|null $setcookie wc_setcookie's signature (name, value, expire, secure, httponly).
	 * @return void
	 */
	public static function on_login( $setcookie = null ) {
		try {
			$setcookie = self::setcookie( $setcookie );
			if ( null !== $setcookie ) {
				call_user_func( $setcookie, self::LOGIN_COOKIE, '1', time() + self::MAX_AGE, function_exists( 'is_ssl' ) && is_ssl(), true );
			}
		} catch ( \Throwable $e ) {
			Verity_Storefront_Log::error( 'verity-storefront: identify failed: ' . get_class( $e ) );
		}
	}

	/**
	 * The address to identify on this page, or null. Writes nothing.
	 *
	 * @return array{0: int, 1: string}|null The user id and the address.
	 */
	public static function due() {
		if ( ! self::$on || ! function_exists( 'is_user_logged_in' ) || ! is_user_logged_in() ) {
			return null;
		}
		$user = wp_get_current_user();
		$id   = is_object( $user ) && isset( $user->ID ) ? (int) $user->ID : 0;
		if ( $id <= 0 ) {
			return null;
		}
		$email = self::email( isset( $user->user_email ) ? $user->user_email : null );
		if ( null === $email ) {
			return null;
		}
		$session = self::session();
		if ( null === $session ) {
			return null;
		}
		if ( ! self::login_requested() && $id === $session->get( self::SESSION_KEY, null ) ) {
			return null;
		}
		return array( $id, $email );
	}

	/**
	 * Records that this page printed the identify of `$user_id`: the session
	 * key, and the login cookie expired.
	 *
	 * @param int           $user_id   The identified user.
	 * @param callable|null $setcookie wc_setcookie's signature.
	 * @return void
	 */
	public static function done( $user_id, $setcookie = null ) {
		$session = self::session();
		if ( null !== $session ) {
			$session->set( self::SESSION_KEY, (int) $user_id );
		}
		if ( self::login_requested() ) {
			$setcookie = self::setcookie( $setcookie );
			if ( null !== $setcookie ) {
				call_user_func( $setcookie, self::LOGIN_COOKIE, '', time() - 86400, function_exists( 'is_ssl' ) && is_ssl(), true );
			}
			unset( $_COOKIE[ self::LOGIN_COOKIE ] );
		}
	}

	/**
	 * The inline script for one address, or null. Pure.
	 *
	 * @param mixed $email The address.
	 * @return string|null
	 */
	public static function script( $email ) {
		$email = self::email( $email );
		if ( null === $email ) {
			return null;
		}
		$json = wp_json_encode( array( 'email' => $email ), Verity_Storefront_Cart_Events_Builder::JSON_FLAGS );
		return is_string( $json ) ? "window.vrt&&vrt('identify'," . $json . ');' : null;
	}

	/**
	 * A trimmed address of a valid shape, or null. Pure.
	 *
	 * @param mixed $email The stored address.
	 * @return string|null
	 */
	public static function email( $email ) {
		if ( ! is_string( $email ) ) {
			return null;
		}
		$email = trim( $email );
		if ( '' === $email || strlen( $email ) > self::MAX_EMAIL || ! is_email( $email ) ) {
			return null;
		}
		return $email;
	}

	/**
	 * Whether this request carries a login to identify.
	 *
	 * @return bool
	 */
	private static function login_requested() {
		return isset( $_COOKIE[ self::LOGIN_COOKIE ] ) && is_string( $_COOKIE[ self::LOGIN_COOKIE ] )
			&& '1' === sanitize_key( wp_unslash( $_COOKIE[ self::LOGIN_COOKIE ] ) );
	}

	/**
	 * The given setcookie, or WooCommerce's, or null.
	 *
	 * @param callable|null $setcookie A stand-in (tests) or null.
	 * @return callable|null
	 */
	private static function setcookie( $setcookie ) {
		if ( is_callable( $setcookie ) ) {
			return $setcookie;
		}
		return function_exists( 'wc_setcookie' ) ? 'wc_setcookie' : null;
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
