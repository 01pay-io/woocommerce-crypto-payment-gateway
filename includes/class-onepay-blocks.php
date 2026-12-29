<?php
if (!defined('ABSPATH')) exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** The same gateway in the block-based Cart and Checkout. */
final class OnePay_WC_Blocks extends AbstractPaymentMethodType
{
    protected $name = 'onepay';

    public function initialize() { $this->settings = get_option('woocommerce_onepay_settings', array()); }

    public function is_active()
    {
        $g = WC()->payment_gateways() ? (WC()->payment_gateways()->payment_gateways()['onepay'] ?? null) : null;
        return $g && $g->is_available();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script('onepay-blocks', plugins_url('assets/blocks.js', ONEPAY_WC_FILE), array('wc-blocks-registry', 'wp-element'), ONEPAY_WC_VERSION, true);
        return array('onepay-blocks');
    }

    public function get_payment_method_data()
    {
        return array(
            'title' => $this->settings['title'] ?? 'Crypto',
            'description' => $this->settings['description'] ?? '',
            'icon' => plugins_url('assets/crypto.svg', ONEPAY_WC_FILE),
        );
    }
}
