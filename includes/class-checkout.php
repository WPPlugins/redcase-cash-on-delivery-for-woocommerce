<?php
/**
 * Checkout: hides cash on delivery when a rule rules it out, and adds its fee while it is chosen.
 *
 * @package redcase-cash-on-delivery-for-woocommerce
 */

namespace Redcase\Cod;

defined( 'ABSPATH' ) || exit;

/**
 * The gateway list, the fee and the order placement all ask Rules, on the classic checkout and on
 * the Checkout block (Store API). At placement WooCommerce itself refuses a `cod` that is no longer
 * available (an older choice posted after the address changed), and the fee is recalculated from
 * the posted choice.
 */
final class Checkout {

	const NAMESPACE = 'redcase-cod';

	/**
	 * Hooks.
	 */
	public static function register_hooks(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( self::class, 'filter_gateways' ), 50 );
		add_action( 'woocommerce_cart_calculate_fees', array( self::class, 'add_fee' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'refresh_on_payment_change' ), 20 );

		// Checkout block: the block tells the cart which method is chosen; placement uses the posted one.
		add_action( 'woocommerce_blocks_loaded', array( self::class, 'register_store_api' ) );
		add_action( 'woocommerce_store_api_checkout_update_customer_from_request', array( self::class, 'use_posted_payment_method' ), 10, 2 );
		add_action( 'woocommerce_blocks_checkout_block_registration', array( self::class, 'register_block_script' ) );
	}

	/**
	 * The classic checkout and its AJAX requests (order review, placement), or a Store API request
	 * (Checkout block), but not the order-pay page.
	 */
	private static function in_checkout(): bool {
		if ( ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		if ( method_exists( WC(), 'is_store_api_request' ) && WC()->is_store_api_request() ) {
			return true;
		}
		return function_exists( 'is_checkout' ) && is_checkout() && ! is_wc_endpoint_url( 'order-pay' )
			&& ! ( is_admin() && ! wp_doing_ajax() );
	}

	/**
	 * Reasons that rule out cash on delivery for the current cart; empty means allowed.
	 *
	 * @return string[]
	 */
	public static function block_reasons(): array {
		$settings = Settings::get();
		$context  = Rules::cart_context();
		/**
		 * Filters the reasons that hide cash on delivery at checkout.
		 *
		 * Return an empty array to offer it, or add a reason of your own to hide it.
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $reasons  Reason codes: max_total, zone, location, postcode, method, pickup.
		 * @param array    $context  Cart context: total, zone, country, state, postcode, methods, pickup_methods.
		 * @param array    $settings The plugin's settings.
		 */
		return array_filter( (array) apply_filters( 'redcase_cod_block_reasons', Rules::reasons( $settings, $context ), $context, $settings ) );
	}

	/**
	 * Removes cod when a rule rules it out.
	 *
	 * @param mixed $gateways Available gateways by ID.
	 * @return mixed
	 */
	public static function filter_gateways( $gateways ) {
		if ( is_array( $gateways ) && isset( $gateways['cod'] ) && self::in_checkout() && self::block_reasons() ) {
			unset( $gateways['cod'] );
		}
		return $gateways;
	}

	/**
	 * Adds the fee while cod is chosen and still offered (every rule, WooCommerce's own method list
	 * and the blacklist all apply through the available gateways).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function add_fee( $cart ): void {
		if ( ! self::in_checkout() || ! WC()->session || 'cod' !== WC()->session->get( 'chosen_payment_method' ) ) {
			return;
		}
		$settings = Settings::get();
		$context  = Rules::cart_context();
		/**
		 * Filters the cash on delivery fee of the current cart, before tax.
		 *
		 * @since 1.1.0
		 *
		 * @param float $fee      The fee from the settings (standard, per shipping method or local pickup).
		 * @param array $context  Cart context: total, zone, country, state, postcode, methods, pickup_methods.
		 * @param array $settings The plugin's settings.
		 */
		$fee = (float) apply_filters( 'redcase_cod_fee', Rules::fee( $settings, $context ), $context, $settings );
		if ( $fee <= 0 || ! isset( WC()->payment_gateways()->get_available_payment_gateways()['cod'] ) ) {
			return;
		}
		/**
		 * Filters the name of the fee line, for example to translate it per language.
		 *
		 * @since 1.1.0
		 *
		 * @param string $label    The label from the settings.
		 * @param array  $context  Cart context.
		 * @param array  $settings The plugin's settings.
		 */
		$label   = (string) apply_filters( 'redcase_cod_fee_label', $settings['fee_label'], $context, $settings );
		$taxable = 'none' !== $settings['fee_tax'];
		$cart->add_fee( '' !== $label ? $label : $settings['fee_label'], $fee, $taxable, $taxable ? $settings['fee_tax'] : '' );
	}

	/**
	 * The classic checkout does not refresh the totals on a payment change by itself.
	 */
	public static function refresh_on_payment_change(): void {
		if ( ! self::in_checkout() || ! Settings::has_fee() || ! wp_script_is( 'wc-checkout', 'enqueued' ) ) {
			return;
		}
		wp_add_inline_script( 'wc-checkout', "jQuery(function($){ $(document.body).on('payment_method_selected', function(){ $(document.body).trigger('update_checkout'); }); });" );
	}

	/**
	 * Store API update callback: `extensionCartUpdate( { namespace: 'redcase-cod', data: { payment_method } } )`
	 * stores the chosen method, then the Store API recalculates and returns the cart.
	 */
	public static function register_store_api(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			return;
		}
		woocommerce_store_api_register_update_callback(
			array(
				'namespace' => self::NAMESPACE,
				'callback'  => static function ( $data ) {
					$method = is_array( $data ) && isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? sanitize_key( $data['payment_method'] ) : '';
					if ( WC()->session ) {
						WC()->session->set( 'chosen_payment_method', $method );
					}
				},
			)
		);
	}

	/**
	 * Store API placement recalculates the cart before it stores the posted payment method, so the
	 * fee would follow the last synced choice. Store the posted one first.
	 *
	 * @param \WC_Customer     $customer Customer.
	 * @param \WP_REST_Request $request  Checkout request.
	 */
	public static function use_posted_payment_method( $customer, $request ): void {
		$method = $request instanceof \WP_REST_Request ? $request->get_param( 'payment_method' ) : null;
		if ( is_string( $method ) && '' !== $method && WC()->session ) {
			WC()->session->set( 'chosen_payment_method', sanitize_key( $method ) );
		}
	}

	/**
	 * Loads assets/blocks.js with the Checkout block, which sends each payment method change.
	 *
	 * @param object $registry Integration registry.
	 */
	public static function register_block_script( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) || ! Settings::has_fee() ) {
			return;
		}
		$registry->register(
			new class() implements \Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface {
				/** Name. */
				public function get_name() {
					return Checkout::NAMESPACE;
				}
				/** Registers the script. */
				public function initialize() {
					wp_register_script(
						'redcase-cod-blocks',
						plugins_url( 'assets/blocks.js', REDCASE_COD_FILE ),
						array( 'wp-data', 'wc-blocks-checkout', 'wc-blocks-data-store' ),
						REDCASE_COD_VERSION,
						true
					);
				}
				/** Front-end scripts. */
				public function get_script_handles() {
					return array( 'redcase-cod-blocks' );
				}
				/** Editor scripts. */
				public function get_editor_script_handles() {
					return array();
				}
				/** Script data. */
				public function get_script_data() {
					return array();
				}
			}
		);
	}
}
