<?php
/**
 * The shape rules for the stored settings.
 *
 * @package Verity_Storefront
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pure shape rules, no WordPress calls.
 *
 * They mirror the rules Verity applies to the same values, so a value saved
 * here renders the tag Verity would render. The selector and WordPress REST
 * root rules are the loader's own (`packages/search-widget/src/tag.ts`, ported
 * to `apps/backend/services/site_search/loader_snippet.py`); the shared vectors
 * in `packages/search-widget/test/fixtures/tag_vectors.json` run against all
 * three. The vendor id rules are `apps/backend/api/constants/conversions.py`.
 *
 * Every pattern anchors its end with `\z`: a bare `$` also matches before a
 * trailing newline. Non-strings are never valid.
 *
 * No mbstring and no iconv: WordPress requires neither. UTF-8 is checked with
 * `preg_match( '//u' )` and UTF-16 units are counted from the bytes.
 */
final class Verity_Storefront_Validation {

	/** The loader's `tagSelector` limit, in UTF-16 code units (a browser's `string.length`). */
	const SELECTOR_MAX_UTF16 = 500;

	/** The loader's `wpRoot` limit, in characters. */
	const WP_ROOT_MAX = 200;

	/** The environments a tag can point at. */
	const ENVIRONMENTS = array( 'production', 'staging', 'development' );

	/**
	 * A Pixel site key: `pxs_` plus 32 lowercase hex characters.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function site_key( $v ): ?string {
		return self::match( '/^pxs_[0-9a-f]{32}\z/', $v );
	}

	/**
	 * Whether the value is a string of CSS whitespace only (space, tab, LF, CR,
	 * FF), the empty string included. Unicode blanks such as U+3000 are not CSS
	 * whitespace.
	 *
	 * @param mixed $v Candidate value.
	 * @return bool
	 */
	public static function is_blank_selector( $v ): bool {
		return is_string( $v ) && 1 === preg_match( '/^[ \t\n\r\f]*\z/', $v );
	}

	/**
	 * A search field selector (the loader's `tagSelector`): valid UTF-8, at
	 * most 500 UTF-16 code units, not CSS-blank. Surrounding spaces are kept.
	 * Whether it is valid CSS only a browser can tell.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function selector( $v ): ?string {
		if ( ! is_string( $v ) || ! self::is_utf8( $v ) ) {
			return null;
		}
		if ( self::utf16_length( $v ) > self::SELECTOR_MAX_UTF16 || self::is_blank_selector( $v ) ) {
			return null;
		}
		return $v;
	}

	/**
	 * A same-origin relative WordPress REST root in the forms `rest_url()`
	 * produces (`/shop/wp-json/`, `/shop/?rest_route=/`,
	 * `/index.php?rest_route=/`). Port of `valid_wp_root`.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function wp_root( $v ): ?string {
		if ( ! is_string( $v ) || strlen( $v ) > self::WP_ROOT_MAX ) {
			return null;
		}
		$q     = strpos( $v, '?' );
		$path  = false === $q ? $v : substr( $v, 0, $q );
		$query = false === $q ? null : substr( $v, $q );
		if ( null !== $query && '?rest_route=/' !== $query ) {
			return null;
		}
		if ( 1 !== preg_match( '#^/[A-Za-z0-9._~/-]*\z#', $path ) ) {
			return null;
		}
		if ( false !== strpos( $path, '//' ) || false !== strpos( $path, '..' ) ) {
			return null;
		}
		$ends_with_slash = '/' === substr( $path, -1 );
		$ends_with_index = '/index.php' === substr( $path, -10 );
		if ( $ends_with_slash || ( null !== $query && $ends_with_index ) ) {
			return $v;
		}
		return null;
	}

	/**
	 * An ISO 4217 currency code as the loader reads it.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function currency( $v ): ?string {
		return self::match( '/^[A-Z]{3}\z/', $v );
	}

	/**
	 * The Pixel's consent mode: `manual` only when exactly that, else the strict default `auto`.
	 *
	 * @param mixed $v Candidate value.
	 * @return string
	 */
	public static function consent_mode( $v ): string {
		return 'manual' === $v ? 'manual' : 'auto';
	}

	/**
	 * The Pixel's consent purpose: `analytics` only when exactly that, else the strict default `marketing`.
	 *
	 * @param mixed $v Candidate value.
	 * @return string
	 */
	public static function consent_purpose( $v ): string {
		return 'analytics' === $v ? 'analytics' : 'marketing';
	}

	/**
	 * A OneTrust group id exactly as stored (no stripping).
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function onetrust_group( $v ): ?string {
		return self::match( '/^[A-Za-z0-9_-]{1,32}\z/', $v );
	}

	/**
	 * A Pinterest Tag id.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function pinterest_tag_id( $v ): ?string {
		return self::match( '/^[0-9]{1,20}\z/', $v );
	}

	/**
	 * A Meta Pixel id.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function meta_pixel_id( $v ): ?string {
		return self::match( '/^[0-9]{1,32}\z/', $v );
	}

	/**
	 * A GA4 measurement id.
	 *
	 * @param mixed $v Candidate value.
	 * @return string|null
	 */
	public static function ga4_measurement_id( $v ): ?string {
		return self::match( '/^G-[A-Z0-9]{4,16}\z/', $v );
	}

	/**
	 * The environment the tags point at. `production` unless non-production is
	 * allowed (the `VERITY_STOREFRONT_ALLOW_STAGING` constant) and the value is
	 * exactly `staging` or `development`.
	 *
	 * @param mixed $v                    Candidate value.
	 * @param bool  $allow_non_production Whether staging/development may be chosen.
	 * @return string
	 */
	public static function environment( $v, bool $allow_non_production ): string {
		if ( true === $allow_non_production && ( 'staging' === $v || 'development' === $v ) ) {
			return $v;
		}
		return 'production';
	}

	/**
	 * Whether the string is valid UTF-8 (needs PCRE with UTF support; fails closed without it).
	 *
	 * @param string $v Candidate value.
	 * @return bool
	 */
	public static function is_utf8( string $v ): bool {
		return 1 === preg_match( '//u', $v );
	}

	/**
	 * The length of a valid UTF-8 string in UTF-16 code units: one per code
	 * point, two for a code point outside the BMP (a 4-byte UTF-8 sequence).
	 *
	 * @param string $v Valid UTF-8.
	 * @return int
	 */
	public static function utf16_length( string $v ): int {
		$continuation = preg_match_all( '/[\x80-\xBF]/', $v );
		$four_byte    = preg_match_all( '/[\xF0-\xF4]/', $v );
		return strlen( $v ) - $continuation + $four_byte;
	}

	/**
	 * The value when it is a string matching the pattern, else null.
	 *
	 * @param string $pattern Anchored pattern.
	 * @param mixed  $v       Candidate value.
	 * @return string|null
	 */
	private static function match( string $pattern, $v ): ?string {
		if ( ! is_string( $v ) || 1 !== preg_match( $pattern, $v ) ) {
			return null;
		}
		return $v;
	}
}
