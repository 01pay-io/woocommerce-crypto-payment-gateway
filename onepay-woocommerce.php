<?php
/**
 * Plugin Name: 01Pay — Crypto Payments for WooCommerce
 * Description: Accept USDT, USDC, BTC, ETH, TON, SOL and more on 18 networks. The buyer picks a coin on the 01Pay page; the order is marked paid once the payment is confirmed on chain.
 * Version: 1.1.0
 * Requires Plugins: woocommerce
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 6.0
 * WC tested up to: 10.0
 * Author: 01Pay
 * License: GPL-3.0-or-later
 * Text Domain: onepay-woocommerce
 */
if (!defined('ABSPATH')) exit;

define('ONEPAY_WC_VERSION', '1.1.0');
define('ONEPAY_WC_FILE', __FILE__);

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) return;
    require_once __DIR__ . '/includes/class-onepay-api.php';
    require_once __DIR__ . '/includes/OnePayOrder.php';
    require_once __DIR__ . '/includes/class-onepay-gateway.php';
    add_filter('woocommerce_payment_gateways', function ($g) { $g[] = 'OnePay_WC_Gateway'; return $g; });
});

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists(\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType::class)) return;
    require_once __DIR__ . '/includes/class-onepay-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
        $registry->register(new OnePay_WC_Blocks());
    });
});

add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=onepay')) . '">' . esc_html__('Settings', 'onepay-woocommerce') . '</a>');
    return $links;
});
