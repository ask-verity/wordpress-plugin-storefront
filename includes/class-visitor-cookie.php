<?php
/**
 * The shop sets the Pixel's visitor id cookie (plan 2026-12-12 the shop sets
 * the visitor id as a server cookie, D2/D4).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * The sync endpoint `POST /?wc-ajax=vrt_visitor`: the Pixel calls it after
 * consent with `{"id", "domain"}`, and the answer sets the readable `_vrt_id`
 * cookie from this server. Safari deletes a cookie written by a script after
 * 7 or 30 days without a visit and caps one written on an ad-click landing at
 * 24 hours; a cookie set in an HTTP answer escapes both.
 *
 * - Consent is decided in the browser: the server cannot see it, so the Pixel
 *   only calls after consent, and deletes the cookie again on a withdrawal.
 * - The cookie rides only on this POST answer, never on a page a cache can
 *   store (it would hand one visitor's id to everyone).
 * - The Origin's host must equal the request's Host: a cross-site page cannot
 *   make them agree, and a translated host (WPML, Weglot) or a www/apex mix
 *   still passes, which a comparison with home_url() would refuse.
 * - The cookie is built here rather than with setcookie(): the header line is
 *   then one pure function the shared vectors pin byte for byte
 *   (packages/pixel-sdk/test/fixtures/server_cookie_vectors.json), and
 *   wc_setcookie() has no SameSite or Domain.
 * - A refusal is logged by its reason only, never the id, the Origin or the
 *   body. No database write, no outbound request.
 */
final class Verity_Storefront_Visitor_Cookie {

	/** The wc-ajax action. */
	const ACTION = 'vrt_visitor';

	/** The cookie the Pixel reads (storage.ts ID_KEY). */
	const COOKIE = '_vrt_id';

	/** 400 days, Chrome's ceiling (storage.ts MAX_AGE_SECONDS). */
	const MAX_AGE = 34560000;

	/** The body is `{"id": 32 hex, "domain": <= 253}`; more is not ours. */
	const BODY_MAX_BYTES = 512;

	/** The refusals and their status codes. */
	const STATUS = array(
		'method' => 405,
		'origin' => 403,
		'body'   => 400,
		'id'     => 400,
		'domain' => 400,
	);

	/**
	 * Hooks the endpoint while the Pixel can render (the same condition as
	 * the tag that names it).
	 *
	 * @param bool $run Pixel on with a valid site key.
	 * @return void
	 */
	public static function init( bool $run ) {
		if ( $run ) {
			add_action( 'wc_ajax_' . self::ACTION, array( __CLASS__, 'handle' ), 10, 0 );
		}
	}

	/**
	 * The path the Pixel posts to, relative to the site (WooCommerce's own
	 * wc-ajax endpoint, so a WordPress in a subdirectory or a language prefix
	 * keeps it), or null when it does not pass the Pixel's rule.
	 *
	 * @return string|null
	 */
	public static function endpoint() {
		if ( ! class_exists( 'WC_AJAX' ) || ! method_exists( 'WC_AJAX', 'get_endpoint' ) ) {
			return null;
		}
		return Verity_Storefront_Tag_Attributes::server_cookie_path( call_user_func( array( 'WC_AJAX', 'get_endpoint' ), self::ACTION ) );
	}

	/**
	 * The wc-ajax callback: decides, answers, ends the request.
	 *
	 * @return void
	 */
	public static function handle() {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput -- validated by decide(), byte for byte against the shared vectors; sanitising first would change what is checked.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) wp_unslash( $_SERVER['REQUEST_METHOD'] ) : '';
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? (string) wp_unslash( $_SERVER['HTTP_ORIGIN'] ) : null;
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? (string) wp_unslash( $_SERVER['HTTP_HOST'] ) : null;
		// phpcs:enable
		$body   = 'POST' === $method ? (string) file_get_contents( 'php://input', false, null, 0, self::BODY_MAX_BYTES + 1 ) : '';
		$answer = self::decide( $method, $origin, $host, $body );

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the page caches' shared constant, as WooCommerce sets it.
			define( 'DONOTCACHEPAGE', true );
		}
		if ( ! headers_sent() ) {
			nocache_headers();
			// Our own header after it: wp_get_nocache_headers() is filterable.
			header( 'Cache-Control: no-store, private' );
			status_header( $answer['status'] );
			foreach ( $answer['cookies'] as $cookie ) {
				header( 'Set-Cookie: ' . self::header_line( $cookie ), false );
			}
		}
		// A GET is a crawler following the attribute, not a failing Pixel.
		if ( null !== $answer['reason'] && 'method' !== $answer['reason'] ) {
			Verity_Storefront_Log::error( 'verity-storefront: visitor sync refused: ' . $answer['reason'] );
		}
		exit;
	}

	/**
	 * The answer to one sync call (pure; the shared vectors' `requests`).
	 *
	 * @param string      $method The request method.
	 * @param string|null $origin The Origin header, null when absent.
	 * @param string|null $host   The Host header, null when absent.
	 * @param string      $body   The raw body (at most BODY_MAX_BYTES + 1 read).
	 * @return array{status: int, reason: string|null, cookies: array<int, array{value: string, max_age: int, domain: string|null, secure: bool}>}
	 */
	public static function decide( $method, $origin, $host, $body ) {
		if ( 'POST' !== $method ) {
			return self::refuse( 'method' );
		}
		$from = self::origin( $origin );
		$own  = self::host( $host );
		if ( null === $from || null === $own || $from['host'] !== $own ) {
			return self::refuse( 'origin' );
		}
		$data = strlen( $body ) <= self::BODY_MAX_BYTES ? json_decode( $body, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['id'], $data['domain'] ) || ! is_string( $data['id'] ) || ! is_string( $data['domain'] ) ) {
			return self::refuse( 'body' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{32}\z/', $data['id'] ) ) {
			return self::refuse( 'id' );
		}
		$domain = $data['domain'];
		if ( '' !== $domain && ! self::domain_ok( $domain, $own ) ) {
			return self::refuse( 'domain' );
		}
		$secure  = 'https' === $from['scheme'];
		$cookies = array(
			array(
				'value'   => $data['id'],
				'max_age' => self::MAX_AGE,
				'domain'  => '' === $domain ? null : $domain,
				'secure'  => $secure,
			),
		);
		if ( '' !== $domain ) {
			// A host-only twin from an earlier write would make the Pixel read two.
			$cookies[] = array(
				'value'   => '',
				'max_age' => 0,
				'domain'  => null,
				'secure'  => $secure,
			);
		}
		return array(
			'status'  => 204,
			'reason'  => null,
			'cookies' => $cookies,
		);
	}

	/**
	 * One Set-Cookie value. Never HttpOnly: the Pixel reads and deletes it.
	 *
	 * @param array{value: string, max_age: int, domain: string|null, secure: bool} $cookie A cookie from decide().
	 * @return string
	 */
	public static function header_line( array $cookie ) {
		return self::COOKIE . '=' . $cookie['value']
			. '; Max-Age=' . (int) $cookie['max_age']
			. '; Path=/'
			. ( null === $cookie['domain'] ? '' : '; Domain=' . $cookie['domain'] )
			. '; SameSite=Lax'
			. ( $cookie['secure'] ? '; Secure' : '' );
	}

	/**
	 * A refusal.
	 *
	 * @param string $reason A key of STATUS.
	 * @return array{status: int, reason: string, cookies: array<int, mixed>}
	 */
	private static function refuse( $reason ) {
		return array(
			'status'  => self::STATUS[ $reason ],
			'reason'  => $reason,
			'cookies' => array(),
		);
	}

	/**
	 * The Origin's scheme and lower-case host without port, or null when it
	 * is absent, `null`, or not a bare http(s) origin.
	 *
	 * @param string|null $origin The Origin header.
	 * @return array{scheme: string, host: string}|null
	 */
	private static function origin( $origin ) {
		if ( ! is_string( $origin ) || 1 !== preg_match( '#^(https?)://(.+)\z#i', $origin, $m ) ) {
			return null;
		}
		$host = self::host( $m[2] );
		return null === $host ? null : array(
			'scheme' => strtolower( $m[1] ),
			'host'   => $host,
		);
	}

	/**
	 * A host[:port] in lower case without the port, or null when it is not
	 * one (a path, userinfo or any other character).
	 *
	 * @param string|null $value A Host header or the authority of an Origin.
	 * @return string|null
	 */
	private static function host( $value ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/^([a-z0-9.-]+|\[[0-9a-f:.]+\])(?::[0-9]{1,5})?\z/i', $value, $m ) ) {
			return null;
		}
		return strtolower( $m[1] );
	}

	/**
	 * Whether the probed domain may carry the cookie for this host: lower-case
	 * labels with at least one dot, the host itself or a parent of it, never
	 * on an IP address. The browser refuses a public suffix on its own.
	 *
	 * @param string $domain The probed domain, not empty.
	 * @param string $host   The request's normalised host.
	 * @return bool
	 */
	private static function domain_ok( $domain, $host ) {
		if ( strlen( $domain ) > 253 || 1 !== preg_match( '/^[a-z0-9-]+(?:\.[a-z0-9-]+)+\z/', $domain ) ) {
			return false;
		}
		if ( 1 === preg_match( '/^[0-9.]+\z/', $host ) || '[' === $host[0] ) {
			return false;
		}
		return $host === $domain || substr( $host, -strlen( $domain ) - 1 ) === '.' . $domain;
	}
}
