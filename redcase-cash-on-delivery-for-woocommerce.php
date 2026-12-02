<?php
/**
 * Plugin Name:          Redcase Cash on Delivery for WooCommerce
 * Plugin URI:           https://wordpress.org/plugins/redcase-cash-on-delivery-for-woocommerce/
 * Description:          Rules for WooCommerce's built-in cash on delivery: an extra fee, a maximum cart value, and blocks by shipping zone, country or state, postcode and shipping method. Works with the classic and the block checkout.
 * Version:              1.1.0
 * Author:               Redcase Software
 * Author URI:           https://redcase.gr/
 * Requires at least:    6.8
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 9.0
 * WC tested up to:      11.3
 * Text Domain:          redcase-cash-on-delivery-for-woocommerce
 * Domain Path:          /languages
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 *
 * The gateway stays WooCommerce's own `cod`: orders, emails and other plugins keep seeing the
 * same payment method. The settings live in the option
 * `redcase_cod_settings` and are edited in the COD gateway's settings screen.
 *
 * The bundled Greek translation in /languages is loaded by WordPress itself from the Domain Path
 * header (since WordPress 6.8), so there is no load_plugin_textdomain() call.
 *
 * @package redcase-cash-on-delivery-for-woocommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'REDCASE_COD_VERSION', '1.1.0' );
define( 'REDCASE_COD_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-rules.php';
require_once __DIR__ . '/includes/class-settings.php';
require_once __DIR__ . '/includes/class-checkout.php';

add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( $links ) {
		$url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=cod' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'redcase-cash-on-delivery-for-woocommerce' ) . '</a>' );
		return $links;
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		\Redcase\Cod\Settings::register_hooks();
		\Redcase\Cod\Checkout::register_hooks();
	}
);
