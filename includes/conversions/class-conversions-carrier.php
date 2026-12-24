<?php
/**
 * The order carrier cookie `__Host-vrt_oc`: raw cookie value in, order meta out.
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions, no WordPress calls.
 *
 * The Verity Pixel (packages/pixel-sdk/src/shopcart.ts) writes the visitor's
 * consent and click data into the first-party session cookie `__Host-vrt_oc`
 * on a page whose Pixel tag says `data-platform="woocommerce"`: URL-encoded
 * `name=value` pairs of the same `_vrt_*` attributes it writes to a Shopify
 * cart, plus `_vrt_oc_ts` (issued at, Unix seconds). PHP has already
 * url-decoded the cookie value once; no value the Pixel writes holds `&`,
 * `+` or `%`, so the pairs split on `&` and the first `=` without a second
 * decode (a second decode would let `%26` smuggle in a pair).
 *
 * The cookie is set by the shopper's browser, so every value is untrusted.
 * Only known names whose values pass the SAME fullmatch patterns as Verity's
 * backend (apps/backend/services/conversions/attributes.py) are kept; the
 * shared vectors (packages/pixel-sdk/test/fixtures/woo_carrier_vectors.json)
 * run against both sides. The backend validates again: this is not the only
 * wall, it keeps what the backend would throw away out of the merchant's
 * database.
 *
 * The consent rules are applied here too, as the backend applies them: next
 * to a marketing refusal (`m0`) no click id is stored, and the GA ids are
 * stored only next to an analytics yes (`a1`). The backend repeats both
 * rules on what arrives, so the outcome is the same either way; doing it here
 * means a refusing shopper's click ids never reach the order at all.
 */
final class Verity_Storefront_Conversions_Carrier {

	/** The cookie name. `__Host-`: Secure, Path=/ and no Domain. */
	const COOKIE = '__Host-vrt_oc';

	/** The issued-at pair (Unix seconds), copied to the order with the rest. */
	const ISSUED_AT = '_vrt_oc_ts';

	/** A raw cookie value longer than this (bytes) is ignored whole. */
	const MAX_BYTES = 4096;

	/** A carrier older than this (seconds) is ignored whole (woo_order.py CARRIER_MAX_AGE). */
	const MAX_AGE = 86400;

	/** A carrier issued this far (seconds) in the future is still accepted (woo_order.py CARRIER_MAX_SKEW). */
	const MAX_SKEW = 300;

	/**
	 * The ad click ids: name => fullmatch pattern (attributes.py
	 * `_CLICK_ID_ATTRIBUTES`; `_vrt_fbc` and `_vrt_fbp` are FBC_PATTERN and
	 * FBP_PATTERN of api/constants/conversions.py). Cleared next to `m0`.
	 */
	const CLICK_IDS = array(
		'_vrt_fbc'     => '/\Afb\.1\.[0-9]{10,13}\.[A-Za-z0-9_-]{8,255}[A-Za-z0-9_-]{0,245}(\.[A-Za-z0-9_-]{1,64})?\z/',
		'_vrt_fbp'     => '/\Afb\.[0-9]\.[0-9]{10,13}\.[0-9]{5,25}(\.[A-Za-z0-9_-]{1,64})?\z/',
		'_vrt_gclid'   => '/\A[A-Za-z0-9_\-]{10,200}\z/',
		'_vrt_gbraid'  => '/\A[A-Za-z0-9_\-]{10,200}\z/',
		'_vrt_wbraid'  => '/\A[A-Za-z0-9_\-]{10,200}\z/',
		'_vrt_ttclid'  => '/\A[A-Za-z0-9_\-]{10,200}\z/',
		'_vrt_msclkid' => '/\A[A-Za-z0-9]{16,64}\z/',
		'_vrt_epik'    => '/\A[A-Za-z0-9._~=\-]{20,512}\z/',
	);

	/**
	 * The GA ids (attributes.py `_GA_ID_ATTRIBUTES`). Kept only next to `a1`.
	 * `_vrt_gasid` holds one `<stream>.<session>` pair per GA4 stream of the
	 * store, at most four, `,`-separated (backend plan 2026-11-24 step 5).
	 */
	const GA_IDS = array(
		'_vrt_gacid' => '/\A[0-9]{1,20}\.[0-9]{1,20}\z/',
		'_vrt_gasid' => '/\AG-[A-Z0-9]{4,16}\.[0-9]{1,20}(?:,G-[A-Z0-9]{4,16}\.[0-9]{1,20}){0,3}\z/',
	);

	/**
	 * What Python's `str.strip()` removes in ASCII (attributes.py strips every
	 * value); PHP's default trim() would also strip NUL, which Python keeps.
	 * Non-ASCII whitespace stays, so a value is never accepted here that the
	 * backend would refuse.
	 */
	const WHITESPACE = " \t\n\r\x0B\x0C\x1C\x1D\x1E\x1F";

	/** The Verity visitor id, lower-cased first (attributes.py `_VISITOR_ID_RE`). */
	const VISITOR_ID = '/\A[0-9a-f]{32}\z/';

	/** The consent values (attributes.py `_CONSENT_VALUES`, `_ANALYTICS_CONSENT_VALUES`). */
	const CONSENT = array(
		'_vrt_consent'   => array( 'm1', 'm0' ),
		'_vrt_consent_a' => array( 'a1', 'a0' ),
	);

	/**
	 * Every meta key this module may write to an order, the issued-at
	 * included: the keys a new carrier replaces and an erasure removes.
	 *
	 * @return string[]
	 */
	public static function meta_keys(): array {
		return array_merge(
			array_keys( self::CLICK_IDS ),
			array_keys( self::GA_IDS ),
			array( '_vrt_id' ),
			array_keys( self::CONSENT ),
			array( self::ISSUED_AT )
		);
	}

	/**
	 * The order meta to write for a raw cookie value: name => value, the
	 * issued-at included; an empty array when the carrier is absent, not a
	 * string, longer than MAX_BYTES, without a valid issued-at, older than
	 * MAX_AGE or from the future beyond MAX_SKEW, or when no known name
	 * survives validation.
	 *
	 * @param mixed $raw The cookie value as PHP decoded it (already unslashed).
	 * @param int   $now The current Unix time.
	 * @return array<string, string>
	 */
	public static function parse( $raw, int $now ): array {
		if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_BYTES ) {
			return array();
		}
		$pairs = array();
		foreach ( explode( '&', $raw ) as $pair ) {
			$at = strpos( $pair, '=' );
			if ( false === $at || 0 === $at ) {
				continue;
			}
			// The last one wins, as in woo_order.py woo_vrt_map.
			$pairs[ substr( $pair, 0, $at ) ] = substr( $pair, $at + 1 );
		}

		$issued = self::issued_at( isset( $pairs[ self::ISSUED_AT ] ) ? $pairs[ self::ISSUED_AT ] : null, $now );
		if ( null === $issued ) {
			return array();
		}

		$out = array();
		foreach ( self::CONSENT as $name => $allowed ) {
			if ( isset( $pairs[ $name ] ) && in_array( self::strip( $pairs[ $name ] ), $allowed, true ) ) {
				$out[ $name ] = self::strip( $pairs[ $name ] );
			}
		}
		if ( isset( $pairs['_vrt_id'] ) ) {
			$id = strtolower( self::strip( $pairs['_vrt_id'] ) );
			if ( 1 === preg_match( self::VISITOR_ID, $id ) ) {
				$out['_vrt_id'] = $id;
			}
		}
		$marketing_refused = isset( $out['_vrt_consent'] ) && 'm0' === $out['_vrt_consent'];
		if ( ! $marketing_refused ) {
			$out += self::matching( $pairs, self::CLICK_IDS );
		}
		$analytics_granted = isset( $out['_vrt_consent_a'] ) && 'a1' === $out['_vrt_consent_a'];
		if ( $analytics_granted ) {
			$out += self::matching( $pairs, self::GA_IDS );
		}

		if ( array() === $out ) {
			return array();
		}
		$out[ self::ISSUED_AT ] = (string) $issued;
		return $out;
	}

	/**
	 * The issued-at in seconds, or null when it is not 1 to 11 ASCII digits
	 * or falls outside [now - MAX_AGE, now + MAX_SKEW].
	 *
	 * @param mixed $value The raw value.
	 * @param int   $now   The current Unix time.
	 * @return int|null
	 */
	private static function issued_at( $value, int $now ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '/\A[0-9]{1,11}\z/', $value ) ) {
			return null;
		}
		$issued = (int) $value;
		if ( $issued < $now - self::MAX_AGE || $issued > $now + self::MAX_SKEW ) {
			return null;
		}
		return $issued;
	}

	/**
	 * A value without the surrounding whitespace Python strips.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	private static function strip( string $value ): string {
		return trim( $value, self::WHITESPACE );
	}

	/**
	 * The pairs among `$patterns` whose trimmed value fullmatches.
	 *
	 * @param array<string, string> $pairs    Raw pairs.
	 * @param array<string, string> $patterns Name => pattern.
	 * @return array<string, string>
	 */
	private static function matching( array $pairs, array $patterns ): array {
		$out = array();
		foreach ( $patterns as $name => $pattern ) {
			if ( ! isset( $pairs[ $name ] ) ) {
				continue;
			}
			$value = self::strip( $pairs[ $name ] );
			if ( 1 === preg_match( $pattern, $value ) ) {
				$out[ $name ] = $value;
			}
		}
		return $out;
	}
}
