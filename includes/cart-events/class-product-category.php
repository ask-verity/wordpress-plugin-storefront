<?php
/**
 * A product's category path and a variation's variant for the shop events
 * (plan 2026-12-15 every ecommerce event carries the product category).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * The WordPress half: which `product_cat` term is the product's category and
 * its names from the root down. The path rules themselves (control
 * characters, the 128-character cut at a level boundary) are the builder's
 * pure `path()`, pinned by the shared vectors.
 *
 * Every WordPress or WooCommerce function is checked before it is called: a
 * missing one means no category, never an error on a shop page.
 */
final class Verity_Storefront_Product_Category {

	/** The WooCommerce product category taxonomy. */
	const TAXONOMY = 'product_cat';

	/** Primary-category post meta of the SEO plugins, in order of preference (WooCommerce has none). */
	const PRIMARY_META = array( '_yoast_wpseo_primary_product_cat', 'rank_math_primary_product_cat' );

	/**
	 * The path per product id for this request: a page or an order asks for
	 * the same product more than once (a cart line, its snapshot, the footer).
	 *
	 * @var array<int, string|null>
	 */
	private static $cache = array();

	/**
	 * Forgets the per-request cache (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$cache = array();
	}

	/**
	 * The category path of a product ("Clothing > Shirts"), or null when the
	 * product is gone or has no category. A variation takes its parent's.
	 *
	 * @param mixed $product_id The product (or variation) id.
	 * @return string|null
	 */
	public static function of( $product_id ) {
		if ( ! is_int( $product_id ) || $product_id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $product_id, self::$cache ) ) {
			self::$cache[ $product_id ] = self::lookup( $product_id );
		}
		return self::$cache[ $product_id ];
	}

	/**
	 * A variation's attribute values ("M, Red"), or null for anything else.
	 *
	 * @param mixed $product The variation (WC_Product_Variation), or not.
	 * @return string|null
	 */
	public static function variant( $product ) {
		if ( ! is_object( $product ) || ! method_exists( $product, 'is_type' ) || ! $product->is_type( 'variation' ) || ! function_exists( 'wc_get_formatted_variation' ) ) {
			return null;
		}
		$text = wc_get_formatted_variation( $product, true, false, false );
		return is_string( $text ) ? Verity_Storefront_Cart_Events_Builder::path( array( Verity_Storefront_Cart_Events::name( $text ) ) ) : null;
	}

	/**
	 * The path, uncached.
	 *
	 * @param int $product_id Product id.
	 * @return string|null
	 */
	private static function lookup( $product_id ) {
		foreach ( array( 'wc_get_product', 'wp_get_post_terms', 'get_ancestors', 'get_term' ) as $fn ) {
			if ( ! function_exists( $fn ) ) {
				return null;
			}
		}
		$product = wc_get_product( $product_id );
		if ( ! is_object( $product ) ) {
			return null; // Deleted, or never a product.
		}
		$id = $product_id;
		if ( method_exists( $product, 'is_type' ) && $product->is_type( 'variation' ) && method_exists( $product, 'get_parent_id' ) ) {
			$parent = (int) $product->get_parent_id();
			if ( $parent > 0 ) {
				$id = $parent;
			}
		}
		$term = self::primary_term( $id );
		if ( null === $term ) {
			return null;
		}
		$term      = self::default_language( $term );
		$ancestors = get_ancestors( $term, self::TAXONOMY, 'taxonomy' );
		$ids       = array_reverse( array_map( 'intval', is_array( $ancestors ) ? $ancestors : array() ) );
		$ids[]     = $term;
		$names     = array();
		foreach ( $ids as $term_id ) {
			$found = get_term( $term_id, self::TAXONOMY );
			if ( ! is_object( $found ) || ! isset( $found->name ) || ! is_string( $found->name ) ) {
				return null; // A level that cannot be read would shift the path: no category rather than a wrong one.
			}
			$names[] = Verity_Storefront_Cart_Events::name( $found->name );
		}
		return Verity_Storefront_Cart_Events_Builder::path( $names );
	}

	/**
	 * The product's category term id: the SEO plugin's primary category when
	 * it is still assigned, else the first assigned term in the shop's own
	 * order (term_order, by name when that query fails), or null.
	 *
	 * @param int $id Product id (a parent for a variation).
	 * @return int|null
	 */
	private static function primary_term( $id ) {
		$terms = wp_get_post_terms(
			$id,
			self::TAXONOMY,
			array(
				'orderby' => 'term_order',
				'order'   => 'ASC',
			)
		);
		if ( ! is_array( $terms ) ) {
			$terms = wp_get_post_terms( $id, self::TAXONOMY, array( 'orderby' => 'name' ) );
		}
		$ids = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( is_object( $term ) && isset( $term->term_id ) && (int) $term->term_id > 0 ) {
				$ids[] = (int) $term->term_id;
			}
		}
		if ( array() === $ids ) {
			return null;
		}
		if ( function_exists( 'get_post_meta' ) ) {
			foreach ( self::PRIMARY_META as $key ) {
				$primary = get_post_meta( $id, $key, true );
				if ( is_numeric( $primary ) && in_array( (int) $primary, $ids, true ) ) {
					return (int) $primary;
				}
			}
		}
		return $ids[0];
	}

	/**
	 * The term in the site's default language under Polylang or WPML, so one
	 * product has one category value across languages; the term itself
	 * without a multilingual plugin (or without a translation).
	 *
	 * @param int $term_id Term id.
	 * @return int
	 */
	private static function default_language( $term_id ) {
		if ( function_exists( 'pll_get_term' ) && function_exists( 'pll_default_language' ) ) {
			$translated = pll_get_term( $term_id, pll_default_language() );
		} elseif ( function_exists( 'has_filter' ) && has_filter( 'wpml_object_id' ) ) {
			$lang       = apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own API filter, not a hook of this plugin.
			$translated = is_string( $lang ) && '' !== $lang ? apply_filters( 'wpml_object_id', $term_id, self::TAXONOMY, true, $lang ) : null; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own API filter, not a hook of this plugin.
		} else {
			return $term_id;
		}
		return is_numeric( $translated ) && (int) $translated > 0 ? (int) $translated : $term_id;
	}
}
