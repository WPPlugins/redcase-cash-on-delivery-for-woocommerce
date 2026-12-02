<?php
/**
 * Removes the plugin's settings when it is deleted. WooCommerce's own cash on delivery settings
 * and existing orders (with their fee lines) are left as they are.
 *
 * @package redcase-cash-on-delivery-for-woocommerce
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'redcase_cod_settings' );
