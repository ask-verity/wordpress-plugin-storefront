<?php
/**
 * The conversions module's option and its section on Settings → Verity.
 *
 * @package Verity_Storefront
 */

defined( 'ABSPATH' ) || exit;

/**
 * One option and one option group for this module
 * (`verity_storefront_conversions`), as class-settings.php sets out: its own
 * `register_setting`, its own form on the settings page (options.php saves
 * only the group a form posts), its own `option_page_capability_{group}`.
 *
 * Saving rules (the sanitize callback): an unticked checkbox is not posted,
 * so a missing switch is OFF; a posted value other than `1` or `0` keeps the
 * stored switch and adds a settings error.
 */
final class Verity_Storefront_Conversions_Settings {

	/** The option holding the module's settings. */
	const OPTION = 'verity_storefront_conversions';

	/** The option group (the `option_page` that options.php checks). */
	const GROUP = 'verity_storefront_conversions';

	/** The settings-sections page id of this module's form (on the one Settings → Verity screen). */
	const SECTIONS = 'verity-storefront-conversions';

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
	 * The stored settings when nothing is stored: off.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array( 'enabled' => false );
	}

	/**
	 * The stored settings merged over the defaults, with only the known keys.
	 *
	 * @return array
	 */
	public static function get_options(): array {
		$stored  = get_option( self::OPTION, array() );
		$options = self::defaults();
		if ( is_array( $stored ) && array_key_exists( 'enabled', $stored ) ) {
			$options['enabled'] = true === $stored['enabled'];
		}
		return $options;
	}

	/**
	 * Whether "Send orders server-side" is on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		$options = self::get_options();
		return $options['enabled'];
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
		if ( ! array_key_exists( 'enabled', $input ) ) {
			// A checkbox that is not ticked is not posted: missing means off.
			return array( 'enabled' => false );
		}
		$raw = $input['enabled'];
		if ( true === $raw || 1 === $raw || '1' === $raw ) {
			return array( 'enabled' => true );
		}
		if ( false === $raw || 0 === $raw || '0' === $raw || '' === $raw ) {
			return array( 'enabled' => false );
		}
		// add_settings_error lives in wp-admin/includes: an update_option from
		// front-end code would fatal on it. Keeping the stored value is the outcome.
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::OPTION,
				'verity_storefront_conversions_enabled',
				sprintf(
					/* translators: %s: the name of a settings field. */
					__( '%s: the value is not valid. The previous value was kept.', 'verity' ),
					__( 'Send orders server-side', 'verity' )
				)
			);
		}
		return array( 'enabled' => $old['enabled'] );
	}

	/**
	 * Registers the section and its one field.
	 *
	 * @return void
	 */
	public static function register_fields() {
		add_settings_section(
			'verity_storefront_conversions',
			esc_html__( 'Server-side conversions', 'verity' ),
			array( __CLASS__, 'render_section' ),
			self::SECTIONS
		);
		add_settings_field(
			'verity_storefront_conversions_enabled',
			esc_html__( 'Send orders server-side', 'verity' ),
			array( __CLASS__, 'render_field' ),
			self::SECTIONS,
			'verity_storefront_conversions'
		);
	}

	/**
	 * Intro of the section.
	 *
	 * @return void
	 */
	public static function render_section() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			echo '<p class="description">' . esc_html__( 'Needs WooCommerce. Without it this switch does nothing.', 'verity' ) . '</p>';
		}
	}

	/**
	 * Prints the switch and its help line.
	 *
	 * @return void
	 */
	public static function render_field() {
		$options = self::get_options();
		printf(
			'<label for="verity-storefront-conversions-enabled"><input type="checkbox" id="verity-storefront-conversions-enabled" name="%1$s" value="1" %2$s /> %3$s</label>',
			esc_attr( self::OPTION . '[enabled]' ),
			checked( true, $options['enabled'], false ),
			esc_html__( 'Enabled', 'verity' )
		);
		echo '<p class="description">' . esc_html__( 'Orders then carry the visitor\'s consent and click data, so Verity can send them to Meta, Pinterest and GA4.', 'verity' ) . '</p>';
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
		submit_button( __( 'Save server-side conversions', 'verity' ), 'primary', 'submit-conversions' );
		echo '</form>';
	}
}
