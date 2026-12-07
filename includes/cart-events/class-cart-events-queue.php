<?php
/**
 * The visitor's queue of cart events, kept in their WooCommerce session
 * (plan 2026-11-23 woo cart events D1, D2).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loaded from the session once per request and held in memory, so a capture
 * and a drain in the same request see each other.
 *
 * - At most MAX_EVENTS: a push past it drops the oldest.
 * - Every event gets a random 16-hex id (the Pixel records an id once per
 *   page) and its capture time; an event older than MAX_AGE seconds is
 *   dropped when the queue is read for a drain.
 * - A drain is take-and-clear: it returns the events and empties the queue,
 *   so a second cart serialisation in the same request gets none.
 * - The session is written only when the queue changed. WooCommerce itself
 *   saves the session row at shutdown only when the visitor has a session,
 *   so a drain on a page of a visitor without a cart writes nothing.
 *
 * The guarantee is at most once per page, not exactly once: WooCommerce's
 * session row has no lock and the last request to save it wins.
 */
final class Verity_Storefront_Cart_Events_Queue {

	/** The session key. */
	const SESSION_KEY = 'verity_storefront_cart_events';

	/** Events kept at most; a push past it drops the oldest. */
	const MAX_EVENTS = 50;

	/** Seconds an event may wait; older events are dropped at a drain. */
	const MAX_AGE = 300;

	/**
	 * The queue in this request, or null before it was read.
	 *
	 * @var array<int, array<string, mixed>>|null
	 */
	private static $events = null;

	/**
	 * Appends an event and returns its id, or null when it could not be
	 * queued (no session object, no random source).
	 *
	 * @param string $name  Event name (one of the queued names).
	 * @param array  $props Its props (Verity_Storefront_Cart_Events_Builder::props).
	 * @param int    $now   Unix time.
	 * @return string|null
	 */
	public static function push( $name, array $props, $now ) {
		if ( ! in_array( $name, Verity_Storefront_Cart_Events_Builder::QUEUED, true ) || ! self::load() ) {
			return null;
		}
		try {
			$id = bin2hex( random_bytes( 8 ) );
		} catch ( \Exception $e ) {
			return null;
		}
		self::$events[] = array(
			'id'    => $id,
			'name'  => $name,
			'props' => $props,
			't'     => (int) $now,
		);
		if ( count( self::$events ) > self::MAX_EVENTS ) {
			self::$events = array_slice( self::$events, -self::MAX_EVENTS );
		}
		self::store();
		return $id;
	}

	/**
	 * Removes one event by id (an add replaces the quantity event it caused).
	 *
	 * @param string $id Event id.
	 * @return void
	 */
	public static function remove( $id ) {
		if ( ! self::load() ) {
			return;
		}
		$kept = array();
		foreach ( self::$events as $event ) {
			if ( $event['id'] !== $id ) {
				$kept[] = $event;
			}
		}
		if ( count( $kept ) !== count( self::$events ) ) {
			self::$events = $kept;
			self::store();
		}
	}

	/**
	 * How many events a drain at `$now` would return. Writes nothing.
	 *
	 * @param int $now Unix time.
	 * @return int
	 */
	public static function count( $now ) {
		if ( ! self::load() ) {
			return 0;
		}
		return count( self::fresh( $now ) );
	}

	/**
	 * Takes every event not older than MAX_AGE and empties the queue.
	 *
	 * @param int $now Unix time.
	 * @return array<int, array{id: string, name: string, props: array}>
	 */
	public static function take( $now ) {
		if ( ! self::load() || array() === self::$events ) {
			return array();
		}
		$out = array();
		foreach ( self::fresh( $now ) as $event ) {
			$out[] = array(
				'id'    => $event['id'],
				'name'  => $event['name'],
				'props' => $event['props'],
			);
		}
		self::$events = array();
		self::store();
		return $out;
	}

	/**
	 * The payload the Pixel reads (the `wire` shape of the vector file).
	 *
	 * @param array $events Taken events.
	 * @return array{events: array}
	 */
	public static function payload( array $events ) {
		return array( 'events' => array_values( $events ) );
	}

	/**
	 * Forgets the in-memory queue (tests; a new request starts empty anyway).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$events = null;
	}

	/**
	 * The events not older than MAX_AGE, oldest first.
	 *
	 * @param int $now Unix time.
	 * @return array<int, array<string, mixed>>
	 */
	private static function fresh( $now ) {
		$out = array();
		foreach ( self::$events as $event ) {
			if ( $event['t'] >= $now - self::MAX_AGE && $event['t'] <= $now + self::MAX_AGE ) {
				$out[] = $event;
			}
		}
		return $out;
	}

	/**
	 * Reads the queue from the session once; false without a session object.
	 * Entries of another shape (an older plugin, a tampered row) are dropped.
	 *
	 * @return bool
	 */
	private static function load() {
		if ( null !== self::$events ) {
			return true;
		}
		$session = self::session();
		if ( null === $session ) {
			return false;
		}
		$stored       = $session->get( self::SESSION_KEY, array() );
		self::$events = array();
		if ( ! is_array( $stored ) ) {
			return true;
		}
		foreach ( $stored as $event ) {
			if ( is_array( $event )
				&& isset( $event['id'], $event['name'], $event['props'], $event['t'] )
				&& is_string( $event['id'] ) && 1 === preg_match( '/\A[0-9a-f]{16}\z/', $event['id'] )
				&& in_array( $event['name'], Verity_Storefront_Cart_Events_Builder::QUEUED, true )
				&& is_array( $event['props'] ) && is_int( $event['t'] ) ) {
				self::$events[] = $event;
			}
		}
		self::$events = array_slice( self::$events, -self::MAX_EVENTS );
		return true;
	}

	/**
	 * Writes the queue to the session (WooCommerce saves it at shutdown).
	 *
	 * @return void
	 */
	private static function store() {
		$session = self::session();
		if ( null !== $session ) {
			$session->set( self::SESSION_KEY, array() === self::$events ? null : self::$events );
		}
	}

	/**
	 * WooCommerce's session object, or null (WooCommerce off, an admin or
	 * cron request where WooCommerce loads no session).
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
