<?php
/**
 * The shop events module's option ("Send shop events", "Product ID in shop
 * events"; plan 2026-11-23 woo cart events D4a, D5; "Cart recovery link"
 * and "Identify shoppers by e-mail", plan 2026-12-07 the WordPress plugin
 * feeds the abandoned-cart journey).
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * One option and one option group for this module
 * (`verity_storefront_cart_events`), like the conversions module's: its own
 * `register_setting`, its own section and form on Settings → Verity
 * (options.php saves only the group a form posts), its own
 * `option_page_capability_{group}`.
 *
 * Saving rules: an unticked checkbox is not posted, so a missing switch is
 * OFF; a posted switch other than `1`/`0` or a product id format outside the
 * closed list keeps the stored value and adds a settings error.
 */
final class Verity_Storefront_Cart_Events_Settings {

	/** The option holding the module's settings. */
	const OPTION = 'verity_storefront_cart_events';

	/** The option group (the `option_page` that options.php checks). */
	const GROUP = 'verity_storefront_cart_events';

	/**
	 * The product id formats for the ad tags, the destination's
	 * `content_id_format` values (api/constants/conversions.py
	 * CONTENT_ID_FORMATS). The first is the default.
	 */
	const CONTENT_ID_FORMATS = array( 'item_id', 'sku', 'wc_post_id' );

	/** The settings-sections page id of this module's form (on the one Settings → Verity screen). */
	const SECTIONS = 'verity-storefront-cart-events';

	/**
	 * Hooks the setting, the section and the form.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_fields' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
		add_action( 'verity_storefront_settings_forms', array( __CLASS__, 'render_form' ) );
	}

	/**
	 * The product id choices with their labels (the destination form's,
	 * conversionCopy.ts CONTENT_ID_FORMAT_OPTIONS).
	 *
	 * @return array<string, string>
	 */
	public static function content_id_choices(): array {
		return array(
			'item_id'    => __( 'Product or variation ID (default)', 'verity' ),
			'sku'        => __( 'SKU', 'verity' ),
			'wc_post_id' => __( 'WooCommerce Facebook plugin IDs (wc_post_id_…)', 'verity' ),
		);
	}

	/**
	 * The status box line's text (after "Shop events: "): on, or off and why.
	 * Pure.
	 *
	 * @param bool $enabled        Whether "Send shop events" is on.
	 * @param bool $woocommerce    Whether WooCommerce is active.
	 * @param bool $pixel_rendered Whether the Pixel tag renders.
	 * @return string
	 */
	public static function status( bool $enabled, bool $woocommerce, bool $pixel_rendered ): string {
		if ( ! $enabled ) {
			return __( 'Off: switched off.', 'verity' );
		}
		if ( ! $woocommerce ) {
			return __( 'Off: needs WooCommerce.', 'verity' );
		}
		if ( ! $pixel_rendered ) {
			return __( 'Off: the Pixel is not rendered.', 'verity' );
		}
		return __( 'On. Product views, add to carts, checkout starts and purchases go to the Pixel.', 'verity' );
	}

	/**
	 * The settings when nothing is stored: on, with the default product id
	 * and the recovery link. On by default because the plugin was never
	 * released without it (D5); the recovery link is on by default with shop
	 * events, its own switch so a fault in it can be switched off alone.
	 * Identify is off by default: it sends a shopper's e-mail address, a
	 * choice the merchant makes (plan 2026-12-07, OQ1).
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'enabled'           => true,
			'content_id_format' => self::CONTENT_ID_FORMATS[0],
			'recovery_link'     => true,
			'identify'          => false,
		);
	}

	/**
	 * The stored settings merged over the defaults, with only the known keys
	 * and only valid values.
	 *
	 * @return array
	 */
	public static function get_options(): array {
		$stored  = get_option( self::OPTION, array() );
		$options = self::defaults();
		if ( ! is_array( $stored ) ) {
			return $options;
		}
		if ( array_key_exists( 'enabled', $stored ) && is_bool( $stored['enabled'] ) ) {
			$options['enabled'] = $stored['enabled'];
		}
		if ( isset( $stored['content_id_format'] ) && in_array( $stored['content_id_format'], self::CONTENT_ID_FORMATS, true ) ) {
			$options['content_id_format'] = $stored['content_id_format'];
		}
		if ( array_key_exists( 'recovery_link', $stored ) && is_bool( $stored['recovery_link'] ) ) {
			$options['recovery_link'] = $stored['recovery_link'];
		}
		if ( array_key_exists( 'identify', $stored ) && is_bool( $stored['identify'] ) ) {
			$options['identify'] = $stored['identify'];
		}
		return $options;
	}

	/**
	 * Whether "Send shop events" is on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$options = self::get_options();
		return $options['enabled'];
	}

	/**
	 * Whether "Cart recovery link" is on.
	 *
	 * @return bool
	 */
	public static function recovery_link(): bool {
		$options = self::get_options();
		return $options['recovery_link'];
	}

	/**
	 * Whether "Identify shoppers by e-mail" is on.
	 *
	 * @return bool
	 */
	public static function identify(): bool {
		$options = self::get_options();
		return $options['identify'];
	}

	/**
	 * The product id format for the ad tags.
	 *
	 * @return string
	 */
	public static function content_id_format(): string {
		$options = self::get_options();
		return $options['content_id_format'];
	}

	/**
	 * Registers the option. On `init`, so the sanitize callback also runs for
	 * an `update_option` outside the settings page.
	 *
	 * @return void
	 */
	public static function register_setting() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'object',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'show_in_rest'      => false,
				'default'           => array(),
			)
		);
	}

	/**
	 * Who may save this group: the same as the page (Settings → Verity).
	 *
	 * @return string
	 */
	public static function capability(): string {
		return 'manage_options';
	}

	/**
	 * The sanitize callback: posted values in, the array to store out.
	 *
	 * @param mixed $input The posted option value (already unslashed by options.php).
	 * @return array
	 */
	public static function sanitize( $input ): array {
		$old   = self::get_options();
		$input = is_array( $input ) ? $input : array();
		$out   = $old;

		$switches = array(
			'enabled'       => __( 'Send shop events', 'verity' ),
			'recovery_link' => __( 'Cart recovery link', 'verity' ),
			'identify'      => __( 'Identify shoppers by e-mail', 'verity' ),
		);
		foreach ( $switches as $key => $label ) {
			if ( ! array_key_exists( $key, $input ) ) {
				// A checkbox that is not ticked is not posted: missing means off.
				$out[ $key ] = false;
				continue;
			}
			$raw = $input[ $key ];
			if ( true === $raw || 1 === $raw || '1' === $raw ) {
				$out[ $key ] = true;
			} elseif ( false === $raw || 0 === $raw || '0' === $raw || '' === $raw ) {
				$out[ $key ] = false;
			} else {
				self::invalid( $key, $label );
			}
		}

		if ( array_key_exists( 'content_id_format', $input ) ) {
			if ( in_array( $input['content_id_format'], self::CONTENT_ID_FORMATS, true ) ) {
				$out['content_id_format'] = $input['content_id_format'];
			} else {
				self::invalid( 'content_id_format', __( 'Product ID in shop events', 'verity' ) );
			}
		}
		return $out;
	}

	/**
	 * Registers the section and its four fields.
	 *
	 * @return void
	 */
	public static function register_fields() {
		add_settings_section(
			'verity_storefront_cart_events',
			esc_html__( 'Shop events', 'verity' ),
			array( __CLASS__, 'render_section' ),
			self::SECTIONS
		);
		add_settings_field(
			'verity_storefront_cart_events_enabled',
			esc_html__( 'Send shop events', 'verity' ),
			array( __CLASS__, 'render_enabled_field' ),
			self::SECTIONS,
			'verity_storefront_cart_events'
		);
		add_settings_field(
			'verity_storefront_cart_events_content_id_format',
			esc_html__( 'Product ID in shop events', 'verity' ),
			array( __CLASS__, 'render_content_id_field' ),
			self::SECTIONS,
			'verity_storefront_cart_events',
			array( 'label_for' => 'verity-storefront-cart-events-content-id-format' )
		);
		add_settings_field(
			'verity_storefront_cart_events_recovery_link',
			esc_html__( 'Cart recovery link', 'verity' ),
			array( __CLASS__, 'render_recovery_link_field' ),
			self::SECTIONS,
			'verity_storefront_cart_events'
		);
		add_settings_field(
			'verity_storefront_cart_events_identify',
			esc_html__( 'Identify shoppers by e-mail', 'verity' ),
			array( __CLASS__, 'render_identify_field' ),
			self::SECTIONS,
			'verity_storefront_cart_events'
		);
	}

	/**
	 * Intro of the section.
	 *
	 * @return void
	 */
	public static function render_section() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<p class="description">' . esc_html__( 'Needs WooCommerce. Without it these settings do nothing.', 'verity' ) . '</p>';
			return;
		}
		echo '<p class="description">' . esc_html__( 'Product views, add to carts, removals, checkout starts and purchases from WooCommerce, sent to the Pixel. The Pixel passes them to the Meta pixel and the Pinterest Tag after marketing consent. Needs the Pixel switched on.', 'verity' ) . '</p>';
	}

	/**
	 * Prints the switch and its help line.
	 *
	 * @return void
	 */
	public static function render_enabled_field() {
		$options = self::get_options();
		printf(
			'<label for="verity-storefront-cart-events-enabled"><input type="checkbox" id="verity-storefront-cart-events-enabled" name="%1$s" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION . '[enabled]' ),
			checked( true, $options['enabled'], false ),
			esc_html__( 'Enabled', 'verity' )
		);
		echo '<p class="description">' . esc_html__( 'The plugin is then the only source of shop events on your pages: events a Google Tag Manager or Google plugin puts in the data layer are not counted a second time.', 'verity' ) . '</p>';
	}

	/**
	 * Prints the product id choice and its help line.
	 *
	 * @return void
	 */
	public static function render_content_id_field() {
		$options = self::get_options();
		printf( '<select id="verity-storefront-cart-events-content-id-format" name="%s">', esc_attr( self::OPTION . '[content_id_format]' ) );
		foreach ( self::content_id_choices() as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $options['content_id_format'], $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '<p class="description">' . esc_html__( 'The product IDs the Meta pixel and the Pinterest Tag get: send the IDs your Meta catalogue and Pinterest catalog use. A catalogue filled by the WooCommerce Facebook plugin uses its wc_post_id_ IDs; an item without a SKU is sent with its product or variation ID. Pick the same value as Product IDs on your Meta and Pinterest destinations in Verity. Verity\'s own data always keeps the product or variation ID.', 'verity' ) . '</p>';
	}

	/**
	 * Prints the recovery link switch and its help line.
	 *
	 * @return void
	 */
	public static function render_recovery_link_field() {
		$options = self::get_options();
		printf(
			'<label for="verity-storefront-cart-events-recovery-link"><input type="checkbox" id="verity-storefront-cart-events-recovery-link" name="%1$s" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION . '[recovery_link]' ),
			checked( true, $options['recovery_link'], false ),
			esc_html__( 'Enabled', 'verity' )
		);
		echo '<p class="description">' . esc_html__( 'Gives the cart sent to the Pixel a link that fills the cart again, for the abandoned-cart reminder. Opening it adds only published products that can be bought, at most what is in stock, and never lowers what is already in the cart. Switched off, a reminder links to your home page instead.', 'verity' ) . '</p>';
	}

	/**
	 * Prints the identify switch and its help line.
	 *
	 * @return void
	 */
	public static function render_identify_field() {
		$options = self::get_options();
		printf(
			'<label for="verity-storefront-cart-events-identify"><input type="checkbox" id="verity-storefront-cart-events-identify" name="%1$s" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION . '[identify]' ),
			checked( true, $options['identify'], false ),
			esc_html__( 'Enabled', 'verity' )
		);
		echo '<p class="description">' . esc_html__( 'Sends the e-mail address of a logged-in customer, and the address a shopper types in the checkout e-mail field, to the Pixel, so an abandoned-cart reminder can reach them. The address is not checked: anyone can type any address. It is sent only after consent, never to the Meta pixel or the Pinterest Tag. Mention it in your privacy policy. Needs Send shop events.', 'verity' ) . '</p>';
	}

	/**
	 * Prints this module's own form on Settings → Verity.
	 *
	 * @return void
	 */
	public static function render_form() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<form action="options.php" method="post">';
		settings_fields( self::GROUP );
		do_settings_sections( self::SECTIONS );
		submit_button( __( 'Save shop events', 'verity' ), 'primary', 'submit-cart-events' );
		echo '</form>';
	}

	/**
	 * Adds the "kept the previous value" settings error for one field.
	 *
	 * @param string $key   The field key.
	 * @param string $label The field label.
	 * @return void
	 */
	private static function invalid( string $key, string $label ) {
		// add_settings_error lives in wp-admin/includes: an update_option from
		// front-end code would fatal on it. Keeping the stored value is the outcome.
		if ( ! function_exists( 'add_settings_error' ) ) {
			return;
		}
		add_settings_error(
			self::OPTION,
			'verity_storefront_cart_events_' . $key,
			sprintf(
				/* translators: %s: the name of a settings field. */
				__( '%s: the value is not valid. The previous value was kept.', 'verity' ),
				$label
			)
		);
	}
}
