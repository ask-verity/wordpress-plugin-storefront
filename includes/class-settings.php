<?php
/**
 * Settings → Verity.
 *
 * @package Verity_Storefront
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The settings page and the one option of the tags module.
 *
 * One option and one option group per module (`verity_storefront_tags` here),
 * so a later module can gate its own group with its own capability
 * (`option_page_capability_{group}`) without that role being able to write
 * the site key or the consent fields.
 *
 * Saving rules (the sanitize callback):
 * - an unticked checkbox is not posted, so a missing switch is OFF;
 * - an invalid text value keeps the stored value for that field and adds a
 *   settings error naming the field, so one typo never blanks a working key;
 * - an empty text field clears it;
 * - the consent purpose is `marketing` whenever WooCommerce is active;
 * - the environment is `production` unless `VERITY_STOREFRONT_ALLOW_STAGING`
 *   is defined as `true` in wp-config.php.
 */
final class Verity_Storefront_Settings {

	/** The option holding the tags module's settings. */
	const OPTION = 'verity_storefront_tags';

	/** The option group (the `option_page` that options.php checks). */
	const GROUP = 'verity_storefront_tags';

	/** The settings page slug under Settings. */
	const PAGE = 'verity-storefront';

	/** The capability that may see and save the page. */
	const CAPABILITY = 'manage_options';

	/** The on/off switches (checkboxes). */
	const SWITCHES = array( 'search_enabled', 'pixel_enabled', 'meta_isolate', 'meta_customer_id', 'chat_enabled' );

	/** Text fields that may be emptied, with the validator each value must pass. */
	const TEXT_FIELDS = array(
		'site_key'           => 'site_key',
		'search_selector'    => 'selector',
		'onetrust_analytics' => 'onetrust_group',
		'onetrust_marketing' => 'onetrust_group',
		'pinterest_tag_id'   => 'pinterest_tag_id',
		'meta_pixel_id'      => 'meta_pixel_id',
		'ga4_measurement_id' => 'ga4_measurement_id',
	);

	/**
	 * Hooks the setting and the page.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_setting' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_fields' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
	}

	/**
	 * The stored settings when nothing is stored: every switch off, the
	 * strictest consent defaults, production.
	 *
	 * @return array
	 */
	public static function defaults(): array {
		return array(
			'site_key'           => '',
			'search_enabled'     => false,
			'search_selector'    => '',
			'pixel_enabled'      => false,
			'consent_mode'       => 'auto',
			'consent_purpose'    => 'marketing',
			'onetrust_analytics' => '',
			'onetrust_marketing' => '',
			'pinterest_tag_id'   => '',
			'meta_pixel_id'      => '',
			// On: the Pixel loads its own copy of Meta's script (ADR-0790).
			'meta_isolate'       => true,
			// Off: the Meta pixel never gets the logged-in customer's id.
			'meta_customer_id'   => false,
			'ga4_measurement_id' => '',
			'chat_enabled'       => false,
			'environment'        => 'production',
		);
	}

	/**
	 * Whether wp-config.php allows a non-production environment.
	 *
	 * @return bool
	 */
	public static function non_production_allowed(): bool {
		return defined( 'VERITY_STOREFRONT_ALLOW_STAGING' ) && true === constant( 'VERITY_STOREFRONT_ALLOW_STAGING' );
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * The stored settings merged over the defaults, with only the known keys.
	 *
	 * The environment is `production` here whenever the constant is missing,
	 * whatever is stored.
	 *
	 * @return array
	 */
	public static function get_options(): array {
		$stored  = get_option( self::OPTION, array() );
		$options = self::defaults();
		if ( is_array( $stored ) ) {
			foreach ( $options as $key => $default ) {
				if ( array_key_exists( $key, $stored ) ) {
					$options[ $key ] = is_bool( $default ) ? (bool) $stored[ $key ] : $stored[ $key ];
				}
			}
		}
		if ( ! self::non_production_allowed() ) {
			$options['environment'] = 'production';
		}
		return $options;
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
	 * The sanitize callback: posted values in, the array to store out.
	 *
	 * @param mixed $input The posted option value (already unslashed by options.php).
	 * @return array
	 */
	public static function sanitize( $input ): array {
		$old   = self::get_options();
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		// A checkbox that is not ticked is not posted: missing means off.
		foreach ( self::SWITCHES as $key ) {
			$out[ $key ] = ! empty( $input[ $key ] );
		}

		foreach ( self::TEXT_FIELDS as $key => $validator ) {
			$out[ $key ] = self::sanitize_text( $key, $validator, $input, $old );
		}

		$out['consent_mode'] = Verity_Storefront_Validation::consent_mode(
			array_key_exists( 'consent_mode', $input ) ? $input['consent_mode'] : $old['consent_mode']
		);

		// On a WooCommerce store only Marketing can be right (Verity refuses
		// Analytics on an account with a WooCommerce source).
		if ( self::woocommerce_active() ) {
			$out['consent_purpose'] = 'marketing';
		} else {
			$out['consent_purpose'] = Verity_Storefront_Validation::consent_purpose(
				array_key_exists( 'consent_purpose', $input ) ? $input['consent_purpose'] : $old['consent_purpose']
			);
		}

		$allow              = self::non_production_allowed();
		$out['environment'] = Verity_Storefront_Validation::environment(
			array_key_exists( 'environment', $input ) ? $input['environment'] : $old['environment'],
			$allow
		);

		return $out;
	}

	/**
	 * One text field: empty clears, valid stores, invalid keeps the stored value
	 * and names the field in a settings error. A field that is not posted at all
	 * keeps its stored value.
	 *
	 * @param string $key       Field key.
	 * @param string $validator Method of Verity_Storefront_Validation.
	 * @param array  $input     Posted values.
	 * @param array  $old       Stored values (merged over the defaults).
	 * @return string
	 */
	private static function sanitize_text( string $key, string $validator, array $input, array $old ): string {
		$kept = call_user_func( array( 'Verity_Storefront_Validation', $validator ), $old[ $key ] );
		$kept = null === $kept ? '' : $kept;
		if ( ! array_key_exists( $key, $input ) ) {
			return $kept;
		}
		$raw = $input[ $key ];
		if ( is_string( $raw ) && 'search_selector' !== $key ) {
			// Surrounding spaces in an id are a paste artefact; a selector keeps
			// them (the loader does).
			$raw = trim( $raw, " \t\n\r\0\x0B" );
		}
		$empty = 'search_selector' === $key
			? Verity_Storefront_Validation::is_blank_selector( $raw )
			: '' === $raw;
		if ( $empty ) {
			return '';
		}
		$valid = call_user_func( array( 'Verity_Storefront_Validation', $validator ), $raw );
		// A selector is stored only without markup and control characters: a
		// CSS selector never needs `<`, and the shared loader rule (which
		// accepts them and escapes on output) stays the same in every language.
		if ( 'search_selector' === $key && null !== $valid && 1 === preg_match( '/[<\x00-\x08\x0B\x0E-\x1F\x7F]/', $valid ) ) {
			$valid = null;
		}
		if ( null !== $valid ) {
			return $valid;
		}
		// add_settings_error lives in wp-admin/includes: an update_option from
		// front-end code would fatal on it. Outside the settings screen there is
		// no one to show the error to; keeping the stored value is the outcome.
		if ( ! function_exists( 'add_settings_error' ) ) {
			return $kept;
		}
		add_settings_error(
			self::OPTION,
			'verity_storefront_' . $key,
			sprintf(
				/* translators: %s: the name of a settings field. */
				__( '%s: the value is not valid. The previous value was kept.', 'verity' ),
				self::field_label( $key )
			)
		);
		return $kept;
	}

	/**
	 * The label of a field, for its row and its error.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	public static function field_label( string $key ): string {
		$labels = array(
			'site_key'           => __( 'Site key', 'verity' ),
			'pixel_enabled'      => __( 'Pixel', 'verity' ),
			'consent_mode'       => __( 'Consent mode', 'verity' ),
			'consent_purpose'    => __( 'Consent purpose', 'verity' ),
			'onetrust_analytics' => __( 'OneTrust analytics group', 'verity' ),
			'onetrust_marketing' => __( 'OneTrust marketing group', 'verity' ),
			'pinterest_tag_id'   => __( 'Pinterest Tag ID', 'verity' ),
			'meta_pixel_id'      => __( 'Meta Pixel ID', 'verity' ),
			'meta_isolate'       => __( 'Run next to another Meta pixel', 'verity' ),
			'meta_customer_id'   => __( 'Send the customer ID to Meta', 'verity' ),
			'ga4_measurement_id' => __( 'GA4 measurement ID', 'verity' ),
			'search_enabled'     => __( 'Site search', 'verity' ),
			'search_selector'    => __( 'Search field selector', 'verity' ),
			'chat_enabled'       => __( 'Website chat', 'verity' ),
			'environment'        => __( 'Environment', 'verity' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * Adds Settings → Verity.
	 *
	 * @return void
	 */
	public static function add_page() {
		add_options_page(
			__( 'Verity', 'verity' ),
			__( 'Verity', 'verity' ),
			'manage_options', // self::CAPABILITY, literal for the capability sniff.
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Registers the sections and fields.
	 *
	 * @return void
	 */
	public static function register_fields() {
		$page = self::PAGE;

		add_settings_section(
			'verity_storefront_site_key',
			esc_html__( 'Site key', 'verity' ),
			array( __CLASS__, 'render_site_key_section' ),
			$page
		);
		self::add_field( 'site_key', 'verity_storefront_site_key', 'text' );

		add_settings_section(
			'verity_storefront_pixel',
			esc_html__( 'Pixel', 'verity' ),
			array( __CLASS__, 'render_pixel_section' ),
			$page
		);
		self::add_field( 'pixel_enabled', 'verity_storefront_pixel', 'checkbox' );
		self::add_field( 'consent_mode', 'verity_storefront_pixel', 'consent_mode' );
		if ( ! self::woocommerce_active() ) {
			self::add_field( 'consent_purpose', 'verity_storefront_pixel', 'consent_purpose' );
		}
		self::add_field( 'onetrust_analytics', 'verity_storefront_pixel', 'text' );
		self::add_field( 'onetrust_marketing', 'verity_storefront_pixel', 'text' );
		self::add_field( 'pinterest_tag_id', 'verity_storefront_pixel', 'text' );
		self::add_field( 'meta_pixel_id', 'verity_storefront_pixel', 'text' );
		self::add_field( 'meta_isolate', 'verity_storefront_pixel', 'checkbox' );
		self::add_field( 'meta_customer_id', 'verity_storefront_pixel', 'checkbox' );
		self::add_field( 'ga4_measurement_id', 'verity_storefront_pixel', 'text' );

		add_settings_section(
			'verity_storefront_search',
			esc_html__( 'Site search', 'verity' ),
			array( __CLASS__, 'render_search_section' ),
			$page
		);
		self::add_field( 'search_enabled', 'verity_storefront_search', 'checkbox' );
		self::add_field( 'search_selector', 'verity_storefront_search', 'text' );

		add_settings_section(
			'verity_storefront_chat',
			esc_html__( 'Website chat', 'verity' ),
			array( __CLASS__, 'render_chat_section' ),
			$page
		);
		self::add_field( 'chat_enabled', 'verity_storefront_chat', 'checkbox' );

		if ( self::non_production_allowed() ) {
			add_settings_section(
				'verity_storefront_environment',
				esc_html__( 'Environment', 'verity' ),
				array( __CLASS__, 'render_environment_section' ),
				$page
			);
			self::add_field( 'environment', 'verity_storefront_environment', 'environment' );
		}
	}

	/**
	 * Adds one field row.
	 *
	 * @param string $key     Field key.
	 * @param string $section Section id.
	 * @param string $kind    text|checkbox|consent_mode|consent_purpose|environment.
	 * @return void
	 */
	private static function add_field( string $key, string $section, string $kind ) {
		$args = array(
			'key'  => $key,
			'kind' => $kind,
		);
		if ( 'checkbox' !== $kind ) {
			$args['label_for'] = 'verity-storefront-' . str_replace( '_', '-', $key );
		}
		add_settings_field(
			'verity_storefront_' . $key,
			self::field_label( $key ),
			array( __CLASS__, 'render_field' ),
			self::PAGE,
			$section,
			$args
		);
	}

	/**
	 * Prints one field.
	 *
	 * @param array $args The add_settings_field args.
	 * @return void
	 */
	public static function render_field( $args ) {
		$key     = $args['key'];
		$kind    = $args['kind'];
		$options = self::get_options();
		$id      = 'verity-storefront-' . str_replace( '_', '-', $key );
		$name    = self::OPTION . '[' . $key . ']';

		switch ( $kind ) {
			case 'checkbox':
				printf(
					'<label for="%1$s"><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s /> %4$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( true, (bool) $options[ $key ], false ),
					esc_html__( 'Enabled', 'verity' )
				);
				if ( 'meta_isolate' === $key ) {
					self::render_help( __( 'Must match "Run next to another Meta pixel" on your Meta destination in Verity. On: the Pixel loads its own copy of Meta\'s script and works next to any other Meta pixel. Off: it loads Meta\'s own script; only for a site where this is the only Meta pixel.', 'verity' ) );
				} elseif ( 'meta_customer_id' === $key ) {
					self::render_help( __( 'Off by default. When on, the Meta pixel gets the ID of a logged-in customer, so Meta can match more orders. It needs "Send orders server-side" to be on. Use the same choice as for your Meta destination, under Customer data.', 'verity' ) );
				}
				break;

			case 'consent_mode':
				self::render_select(
					$id,
					$name,
					(string) $options[ $key ],
					array(
						'auto'   => __( 'Automatic (the Pixel reads your consent banner)', 'verity' ),
						'manual' => __( 'Manual (your site reports consent)', 'verity' ),
					)
				);
				self::render_help( __( 'Must equal the consent mode in your Pixel settings in Verity.', 'verity' ) );
				break;

			case 'consent_purpose':
				self::render_select(
					$id,
					$name,
					(string) $options[ $key ],
					array(
						'marketing' => __( 'Marketing', 'verity' ),
						'analytics' => __( 'Analytics', 'verity' ),
					)
				);
				self::render_help( __( 'Must equal the purpose in your Pixel settings in Verity.', 'verity' ) );
				break;

			case 'environment':
				self::render_select(
					$id,
					$name,
					(string) $options[ $key ],
					array(
						'production'  => __( 'Production', 'verity' ),
						'staging'     => __( 'Staging', 'verity' ),
						'development' => __( 'Development', 'verity' ),
					)
				);
				break;

			default:
				printf(
					'<input type="text" class="regular-text code" id="%1$s" name="%2$s" value="%3$s" autocomplete="off" spellcheck="false" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( (string) $options[ $key ] )
				);
				$help = self::text_help( $key );
				if ( '' !== $help ) {
					self::render_help( $help );
				}
		}
	}

	/**
	 * The help line under a text field.
	 *
	 * @param string $key Field key.
	 * @return string
	 */
	private static function text_help( string $key ): string {
		switch ( $key ) {
			case 'site_key':
				return __( 'Starts with pxs_. Copy it from your Pixel or site search settings in Verity.', 'verity' );
			case 'search_selector':
				return __( 'Optional. The CSS selector of your theme\'s search field, if the default does not find it.', 'verity' );
			case 'onetrust_analytics':
			case 'onetrust_marketing':
				return __( 'Optional. Only if you use OneTrust; must equal the group in your Pixel settings in Verity.', 'verity' );
			case 'pinterest_tag_id':
				return __( 'Optional. Must equal the value in your Pixel settings in Verity. The Pixel loads this tag only after marketing consent.', 'verity' );
			case 'meta_pixel_id':
				return __( 'Optional. Must equal the pixel ID of your Meta destination in Verity. The Pixel loads this tag only after marketing consent.', 'verity' );
			case 'ga4_measurement_id':
				return __( 'Optional. Must equal the value in your Pixel settings in Verity. The Pixel loads no Google script for it.', 'verity' );
			default:
				return '';
		}
	}

	/**
	 * Prints a select.
	 *
	 * @param string $id      Element id.
	 * @param string $name    Element name.
	 * @param string $current Selected value.
	 * @param array  $choices Value => label.
	 * @return void
	 */
	private static function render_select( string $id, string $name, string $current, array $choices ) {
		printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );
		foreach ( $choices as $value => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $value ),
				selected( $current, $value, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
	}

	/**
	 * Prints a help line.
	 *
	 * @param string $text Help text (escaped here).
	 * @return void
	 */
	private static function render_help( string $text ) {
		echo '<p class="description">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Intro of the Site key section.
	 *
	 * @return void
	 */
	public static function render_site_key_section() {
		self::render_help( __( 'The public key of your site in Verity. Nothing loads on your store until you enter it and switch a feature on.', 'verity' ) );
	}

	/**
	 * Intro of the Pixel section.
	 *
	 * @return void
	 */
	public static function render_pixel_section() {
		if ( self::woocommerce_active() ) {
			self::render_help( __( 'Copies of your Pixel settings in Verity. On a WooCommerce store the consent purpose is always Marketing.', 'verity' ) );
			return;
		}
		self::render_help( __( 'Copies of your Pixel settings in Verity.', 'verity' ) );
	}

	/**
	 * Intro of the Site search section.
	 *
	 * @return void
	 */
	public static function render_search_section() {
		self::render_help( __( 'Replaces your theme\'s search with Verity site search.', 'verity' ) );
	}

	/**
	 * Intro of the Website chat section.
	 *
	 * @return void
	 */
	public static function render_chat_section() {
		self::render_help( __( 'Shows the Verity chat on your store.', 'verity' ) );
	}

	/**
	 * Intro of the Environment section.
	 *
	 * @return void
	 */
	public static function render_environment_section() {
		self::render_help( __( 'For testing against a non-production Verity. Shown because VERITY_STOREFRONT_ALLOW_STAGING is set in wp-config.php.', 'verity' ) );
	}

	/**
	 * The status box: per tag what renders and, if not, why, and whether
	 * shop events are on (and why not).
	 *
	 * @return void
	 */
	public static function render_status_box() {
		// The same decision as the storefront (Verity_Storefront_Tags::plan),
		// so a tag that silently does not render is visible here.
		$context = Verity_Storefront_Tags::context();
		$plan    = Verity_Storefront_Tags::plan( self::get_options(), $context );
		$labels  = array(
			'pixel'  => __( 'Pixel', 'verity' ),
			'search' => __( 'Site search', 'verity' ),
			'chat'   => __( 'Website chat', 'verity' ),
		);
		echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'What your pages carry now', 'verity' ) . '</strong></p><ul>';
		foreach ( $labels as $tag => $label ) {
			$entry = $plan[ $tag ];
			$text  = isset( $entry['src'] )
				/* translators: %s: the script URL. */
				? sprintf( __( 'Rendered (%s).', 'verity' ), $entry['src'] )
				: $entry['reason'];
			echo '<li>' . esc_html( $label . ': ' . $text ) . '</li>';
		}
		if ( class_exists( 'Verity_Storefront_Cart_Events_Settings' ) ) {
			$shop = Verity_Storefront_Cart_Events_Settings::status(
				Verity_Storefront_Cart_Events_Settings::enabled(),
				! empty( $context['woocommerce'] ),
				isset( $plan['pixel']['src'] )
			);
			echo '<li>' . esc_html( __( 'Shop events', 'verity' ) . ': ' . $shop ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Prints the page.
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap">';
		echo '<h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		self::render_status_box();
		echo '<div class="notice notice-info inline"><p>' . esc_html__( 'If you pasted a Verity snippet into your theme or a header and footer plugin before, remove it now: this plugin adds the same tags, and a second copy can split your visits.', 'verity' ) . '</p></div>';
		echo '<form action="options.php" method="post">';
		settings_fields( self::GROUP );
		do_settings_sections( self::PAGE );
		submit_button();
		echo '</form>';
		/**
		 * Each module prints its own form here: options.php saves only the
		 * option group a form posts, so one form per group.
		 */
		do_action( 'verity_storefront_settings_forms' );
		echo '</div>';
	}
}
