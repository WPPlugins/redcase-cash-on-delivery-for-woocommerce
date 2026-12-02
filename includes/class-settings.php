<?php
/**
 * Settings: a «Redcase Cash on Delivery» section in WooCommerce → Settings → Payments → Cash on delivery.
 *
 * @package redcase-cash-on-delivery-for-woocommerce
 */

namespace Redcase\Cod;

defined( 'ABSPATH' ) || exit;

/**
 * The fields are added to the COD gateway form, but their values are taken out of
 * `woocommerce_cod_settings` on save and kept in their own option.
 */
final class Settings {

	const OPTION = 'redcase_cod_settings';
	const PREFIX = 'redcase_cod_';
	const METHOD = '/^[a-z0-9_-]+:\d+$/'; // A shipping method entry of a zone, «flat_rate:12».
	const SLUG   = 'redcase-cash-on-delivery-for-woocommerce';

	/**
	 * Hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'woocommerce_settings_api_form_fields_cod', array( self::class, 'form_fields' ) );
		add_filter( 'woocommerce_settings_api_sanitized_fields_cod', array( self::class, 'save' ) );
		add_action( 'admin_post_redcase_cod_export', array( self::class, 'export' ) );
		// The React COD screen shows only WooCommerce's own fields.
		add_filter(
			'experimental_woocommerce_admin_payment_reactify_render_sections',
			static fn( $sections ) => array_values( array_diff( (array) $sections, array( 'cod' ) ) )
		);
	}

	/**
	 * Defaults.
	 */
	public static function defaults(): array {
		return array(
			'fee'            => '',
			'fee_label'      => __( 'Cash on delivery fee', 'redcase-cash-on-delivery-for-woocommerce' ),
			'fee_tax'        => 'none',
			'method_fees'    => array(),
			'pickup_fee'     => '',
			'max_total'      => '',
			'zones'          => array(),
			'locations'      => array(),
			'postcodes'      => '',
			'methods'        => array(),
			'pickup_disable' => 'no',
		);
	}

	/**
	 * Saved settings over the defaults.
	 */
	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? array_intersect_key( $saved, self::defaults() ) : array() );
	}

	/**
	 * Whether a fee can apply at all, so the checkout scripts that follow the payment choice are needed.
	 */
	public static function has_fee(): bool {
		$s = self::get();
		return max( array_map( 'floatval', array_merge( array( $s['fee'], $s['pickup_fee'] ), array_values( (array) $s['method_fees'] ) ) ) ) > 0
			|| has_filter( 'redcase_cod_fee' );
	}

	/**
	 * Cleans a settings array (the form's values or a backup file's).
	 *
	 * @param array $v Raw values by setting key.
	 */
	public static function sanitize( array $v ): array {
		$s     = self::defaults();
		$text  = static fn( $x ) => is_scalar( $x ) ? (string) $x : '';
		$money = static fn( $x ) => ( '' === trim( $text( $x ) ) || ! is_numeric( wc_format_decimal( $text( $x ) ) ) ) ? '' : (string) max( 0, (float) wc_format_decimal( $text( $x ) ) );
		$list  = static fn( $x, $pattern ) => array_values( array_unique( array_filter( array_map( $text, (array) $x ), static fn( $i ) => (bool) preg_match( $pattern, $i ) ) ) );

		$s['fee']       = $money( $v['fee'] ?? '' );
		$s['fee_label'] = sanitize_text_field( $text( $v['fee_label'] ?? '' ) ) ?: $s['fee_label']; // phpcs:ignore Universal.Operators.DisallowShortTernary
		$tax            = $text( $v['fee_tax'] ?? 'none' );
		$s['fee_tax']   = array_key_exists( $tax, self::tax_options() ) ? $tax : 'none';
		foreach ( (array) ( $v['method_fees'] ?? array() ) as $method => $amount ) {
			if ( preg_match( self::METHOD, (string) $method ) && '' !== $money( $amount ) ) {
				$s['method_fees'][ (string) $method ] = $money( $amount ); // 0 is kept: no fee for that method.
			}
		}
		$s['pickup_fee']     = $money( $v['pickup_fee'] ?? '' );
		$s['max_total']      = $money( $v['max_total'] ?? '' );
		$s['zones']          = $list( $v['zones'] ?? array(), '/^\d+$/' );
		$s['locations']      = $list( $v['locations'] ?? array(), '/^[A-Z]{2}(:[A-Za-z0-9-]+)?$/' );
		$s['postcodes']      = sanitize_textarea_field( $text( $v['postcodes'] ?? '' ) );
		$s['methods']        = $list( $v['methods'] ?? array(), self::METHOD );
		$s['pickup_disable'] = 'yes' === ( $v['pickup_disable'] ?? 'no' ) ? 'yes' : 'no';
		return $s;
	}

	/**
	 * Moves the Redcase values out of the gateway settings into their own option. A backup file
	 * sent with the form replaces the form's values.
	 *
	 * @param mixed $settings Gateway settings about to be saved.
	 * @return mixed
	 */
	public static function save( $settings ) {
		if ( ! is_array( $settings ) || ! array_key_exists( self::PREFIX . 'fee', $settings ) ) {
			return $settings; // A save that did not go through the form (the enable toggle).
		}
		$values = array();
		foreach ( array_keys( self::defaults() ) as $key ) {
			$values[ $key ] = $settings[ self::PREFIX . $key ] ?? null;
		}
		$values['method_fees'] = array();
		foreach ( array_keys( self::method_options() ) as $method ) {
			$values['method_fees'][ $method ] = $settings[ self::method_field( $method ) ] ?? '';
		}
		foreach ( array_keys( $settings ) as $key ) {
			if ( str_starts_with( (string) $key, self::PREFIX ) ) {
				unset( $settings[ $key ] );
			}
		}

		$notices = class_exists( 'WC_Admin_Settings' );
		$backup  = self::uploaded_backup();
		if ( is_wp_error( $backup ) ) {
			if ( $notices ) {
				\WC_Admin_Settings::add_error( $backup->get_error_message() );
			}
			return $settings; // Nothing of this section changes when the file is refused.
		}
		if ( $backup ) {
			$values = $backup['settings'];
			if ( $notices ) {
				\WC_Admin_Settings::add_message( __( 'Redcase Cash on Delivery: the settings were loaded from the backup file.', 'redcase-cash-on-delivery-for-woocommerce' ) );
				if ( $backup['foreign'] ) {
					\WC_Admin_Settings::add_message( __( 'The backup comes from another shop, so shipping zones, shipping methods and the fees per shipping method were not loaded. Set them here.', 'redcase-cash-on-delivery-for-woocommerce' ) );
				}
			}
		}
		$values = self::sanitize( $values );
		update_option( self::OPTION, $values, false );

		$invalid = Rules::parse_postcodes( $values['postcodes'] )['invalid'];
		if ( $invalid && $notices ) {
			/* translators: %s: the postcode lines that could not be read. */
			\WC_Admin_Settings::add_error( sprintf( __( 'Redcase Cash on Delivery: these postcode lines are ignored: %s', 'redcase-cash-on-delivery-for-woocommerce' ), implode( ' | ', $invalid ) ) );
		}
		return $settings;
	}

	/**
	 * Sends the saved settings as a JSON file.
	 */
	public static function export(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to download these settings.', 'redcase-cash-on-delivery-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'redcase_cod_export' );
		nocache_headers();
		header( 'Content-Disposition: attachment; filename="redcase-cod-settings-' . gmdate( 'Y-m-d' ) . '.json"' );
		wp_send_json(
			array(
				'plugin'   => self::SLUG,
				'version'  => REDCASE_COD_VERSION,
				'site'     => home_url(),
				'exported' => gmdate( 'c' ),
				'settings' => self::get(),
			),
			null,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
	}

	/**
	 * The backup file sent with the settings form, if any.
	 *
	 * @return array{settings: array, foreign: bool}|\WP_Error|null Null when no file was sent.
	 */
	private static function uploaded_backup() {
		$field = 'woocommerce_cod_' . self::PREFIX . 'import';
		// WooCommerce has verified this nonce before the gateway saves; a save from anywhere else brings no file.
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_REQUEST['_wpnonce'] ?? '' ) ), 'woocommerce-settings' )
			|| ! current_user_can( 'manage_woocommerce' ) || empty( $_FILES[ $field ]['tmp_name'] ) ) {
			return null;
		}
		$path = (string) $_FILES[ $field ]['tmp_name']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- a temporary path, checked with is_uploaded_file().
		$size = isset( $_FILES[ $field ]['size'] ) ? (int) $_FILES[ $field ]['size'] : 0;
		if ( ! is_uploaded_file( $path ) || $size <= 0 || $size > 200 * KB_IN_BYTES ) {
			return new \WP_Error( 'redcase_cod_backup', __( 'Redcase Cash on Delivery: the backup file could not be read. Nothing was changed.', 'redcase-cash-on-delivery-for-woocommerce' ) );
		}
		return self::read_backup( json_decode( (string) file_get_contents( $path ), true ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded temporary file.
	}

	/**
	 * Settings from a decoded backup. Zones and shipping method entries are IDs of the shop that
	 * made the file, so a backup of another shop comes in without them.
	 *
	 * @param mixed $data Decoded JSON.
	 * @return array{settings: array, foreign: bool}|\WP_Error
	 */
	public static function read_backup( $data ) {
		if ( ! is_array( $data ) || self::SLUG !== ( $data['plugin'] ?? '' ) || ! is_array( $data['settings'] ?? null ) ) {
			return new \WP_Error( 'redcase_cod_backup', __( 'Redcase Cash on Delivery: this file is not a settings backup of this plugin. Nothing was changed.', 'redcase-cash-on-delivery-for-woocommerce' ) );
		}
		$site    = $data['site'] ?? '';
		$foreign = ! is_string( $site ) || untrailingslashit( $site ) !== untrailingslashit( home_url() );
		$values  = $data['settings'];
		if ( $foreign ) {
			unset( $values['zones'], $values['methods'], $values['method_fees'] );
		}
		return array(
			'settings' => self::sanitize( $values ),
			'foreign'  => $foreign,
		);
	}

	/**
	 * Adds the section to the COD gateway form. The stored values are the fields' defaults, since
	 * the gateway's own option never holds them.
	 *
	 * @param array $fields Gateway form fields.
	 */
	public static function form_fields( $fields ) {
		if ( ! is_admin() || ! is_array( $fields ) ) {
			return $fields;
		}
		$s       = self::get();
		$p       = self::PREFIX;
		$methods = self::method_options();
		// WooCommerce shows an empty field for a default of '0', and the next save would then drop the zero.
		$price = static fn( $amount ) => ( '' !== (string) $amount && 0.0 === (float) $amount ) ? '0.00' : $amount;
		$multi = static fn( $placeholder ) => array(
			'type'              => 'multiselect',
			'class'             => 'wc-enhanced-select',
			'desc_tip'          => false,
			'custom_attributes' => array( 'data-placeholder' => $placeholder ),
		);

		$fields[ $p . 'section' ]        = array(
			'title'       => __( 'Redcase Cash on Delivery', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'title',
			'description' => __( 'One matching rule is enough to hide cash on delivery. The shipping methods allowed above still apply.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		$fields[ $p . 'fee' ]            = array(
			'title'       => __( 'Extra fee', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'price',
			'default'     => $price( $s['fee'] ),
			'placeholder' => wc_format_localized_price( 0 ),
			'description' => __( 'A fixed amount, shown as its own line when cash on delivery is chosen. Empty or 0: no fee. When taxed, the amount is before tax.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		$fields[ $p . 'fee_label' ]      = array(
			'title'   => __( 'Fee label', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'    => 'text',
			'default' => $s['fee_label'],
		);
		$fields[ $p . 'fee_tax' ]        = array(
			'title'   => __( 'Fee tax', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'    => 'select',
			'class'   => 'wc-enhanced-select',
			'default' => $s['fee_tax'],
			'options' => self::tax_options(),
		);
		$fields[ $p . 'max_total' ]      = array(
			'title'       => __( 'Maximum cart value', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'price',
			'default'     => $price( $s['max_total'] ),
			'description' => __( 'Products after coupons, including tax, without shipping and fees. A cart equal to the limit is allowed. Empty: no limit.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		$fields[ $p . 'zones' ]          = array(
			'title'   => __( 'Disable for shipping zones', 'redcase-cash-on-delivery-for-woocommerce' ),
			'default' => $s['zones'],
			'options' => self::zone_options(),
		) + $multi( _x( 'None', 'no shipping zone, country or state selected', 'redcase-cash-on-delivery-for-woocommerce' ) );
		$fields[ $p . 'locations' ]      = array(
			'title'       => __( 'Disable for countries and states', 'redcase-cash-on-delivery-for-woocommerce' ),
			'default'     => $s['locations'],
			'options'     => self::location_options(),
			'description' => __( 'Based on the shipping address.', 'redcase-cash-on-delivery-for-woocommerce' ),
		) + $multi( _x( 'None', 'no shipping zone, country or state selected', 'redcase-cash-on-delivery-for-woocommerce' ) );
		$fields[ $p . 'postcodes' ]      = array(
			'title'       => __( 'Disable for postcodes', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'textarea',
			'default'     => $s['postcodes'],
			'placeholder' => "GR: 10000...19999, 84001\nCY: 1010",
			'description' => __( 'One line per country: the country code, a colon, then codes or ranges (from...to) separated by commas. Spaces and letter case are ignored.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		$fields[ $p . 'methods' ]        = array(
			'title'       => __( 'Disable for shipping methods', 'redcase-cash-on-delivery-for-woocommerce' ),
			'default'     => $s['methods'],
			'options'     => $methods,
			'description' => __( 'If any package ships with one of these methods, cash on delivery is not offered.', 'redcase-cash-on-delivery-for-woocommerce' ),
		) + $multi( _x( 'None', 'no shipping method selected', 'redcase-cash-on-delivery-for-woocommerce' ) );
		$fields[ $p . 'pickup_disable' ] = array(
			'title'       => __( 'Local pickup', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'checkbox',
			'label'       => __( 'Disable cash on delivery for local pickup', 'redcase-cash-on-delivery-for-woocommerce' ),
			'default'     => $s['pickup_disable'],
			'description' => __( 'Every local pickup: the shipping method of the zones and the pickup locations of the Checkout block.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);

		$fields[ $p . 'fees_section' ] = array(
			'title'       => __( 'Fee per shipping method', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'title',
			'description' => __( 'Leave a field empty to charge the extra fee above. 0 means no fee for that method. When an order ships in several packages, the highest fee applies.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		foreach ( $methods as $method => $label ) {
			$fields[ self::method_field( $method ) ] = array(
				'title'   => $label,
				'type'    => 'price',
				'default' => $price( $s['method_fees'][ $method ] ?? '' ),
			);
		}
		$fields[ $p . 'pickup_fee' ] = array(
			'title'       => __( 'Local pickup', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'price',
			'default'     => $price( $s['pickup_fee'] ),
			'description' => __( 'For a local pickup that has no fee of its own above, such as the pickup locations of the Checkout block.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);

		$fields[ $p . 'backup_section' ] = array(
			'title'       => __( 'Settings backup', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'        => 'title',
			'description' => sprintf(
				'%s <a class="button" href="%s">%s</a>',
				esc_html__( 'Download the saved settings of this plugin as a JSON file, to keep them or to load them into another shop.', 'redcase-cash-on-delivery-for-woocommerce' ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=redcase_cod_export' ), 'redcase_cod_export' ) ),
				esc_html__( 'Download settings', 'redcase-cash-on-delivery-for-woocommerce' )
			),
		);
		$fields[ $p . 'import' ]         = array(
			'title'             => __( 'Load a backup', 'redcase-cash-on-delivery-for-woocommerce' ),
			'type'              => 'file',
			'custom_attributes' => array( 'accept' => '.json,application/json' ),
			'description'       => __( 'Choose a JSON file and save. It replaces the settings of this plugin. From another shop, shipping zones, shipping methods and the fees per shipping method are left out, because their IDs differ from shop to shop.', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		return $fields;
	}

	/**
	 * Form field name of a shipping method entry's fee, «flat_rate:12» to «redcase_cod_method_fee_flat_rate_12».
	 *
	 * @param string $method Method entry.
	 */
	private static function method_field( string $method ): string {
		return self::PREFIX . 'method_fee_' . str_replace( ':', '_', $method );
	}

	/**
	 * Tax choices: none, or a WooCommerce tax class ('' is the standard rate).
	 */
	public static function tax_options(): array {
		$options = array(
			'none' => __( 'Not taxable', 'redcase-cash-on-delivery-for-woocommerce' ),
			''     => __( 'Standard rate', 'redcase-cash-on-delivery-for-woocommerce' ),
		);
		foreach ( \WC_Tax::get_tax_classes() as $name ) {
			$options[ sanitize_title( $name ) ] = $name;
		}
		return $options;
	}

	/**
	 * Shipping zones by ID, with «Rest of the world» as 0.
	 */
	private static function zone_options(): array {
		$options = array();
		foreach ( \WC_Shipping_Zones::get_zones() as $zone ) {
			$options[ (string) $zone['id'] ] = $zone['zone_name'];
		}
		$options['0'] = __( 'Rest of the world', 'redcase-cash-on-delivery-for-woocommerce' );
		return $options;
	}

	/**
	 * Shipping countries (GR) and their states (GR:I).
	 */
	private static function location_options(): array {
		$options = array();
		foreach ( WC()->countries->get_shipping_countries() as $code => $name ) {
			$options[ $code ] = $name;
			foreach ( (array) WC()->countries->get_states( $code ) as $state => $state_name ) {
				$options[ $code . ':' . $state ] = $name . ' — ' . $state_name;
			}
		}
		return $options;
	}

	/**
	 * Every shipping method entry of every zone, as method_id:instance_id.
	 */
	private static function method_options(): array {
		$options = array();
		$zones   = array_map( static fn( $z ) => new \WC_Shipping_Zone( $z['id'] ), \WC_Shipping_Zones::get_zones() );
		$zones[] = new \WC_Shipping_Zone( 0 );
		foreach ( $zones as $zone ) {
			foreach ( $zone->get_shipping_methods() as $instance_id => $method ) {
				$options[ $method->id . ':' . $instance_id ] = sprintf( '%s — %s (%s:%d)', $zone->get_zone_name(), $method->get_title(), $method->id, $instance_id );
			}
		}
		return $options;
	}
}
