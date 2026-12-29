<?php
if (!defined('ABSPATH')) exit;

/**
 * 01Pay gateway: the buyer is sent to the 01Pay page, picks a coin and pays.
 *
 * The order is marked paid only after 01Pay itself says so: a signed webhook
 * triggers a fresh GET of the checkout, and the amount is checked against the
 * order. The buyer returning to the shop proves nothing and changes nothing
 * except that we ask the API once more.
 */
class OnePay_WC_Gateway extends WC_Payment_Gateway
{
    const PAID = array('paid', 'overpaid');
    const META_CHECKOUT = '_onepay_checkout_id';
    const META_ATTEMPT = '_onepay_attempt';

    public function __construct()
    {
        $this->id = 'onepay';
        $this->method_title = '01Pay — crypto';
        $this->method_description = __('Crypto payments through your 01Pay account: USDT, USDC, BTC, ETH, TON, SOL and more. The buyer picks the coin on the 01Pay page.', 'onepay-woocommerce');
        $this->has_fields = false;
        $this->supports = array('products');
        $this->icon = plugins_url('assets/crypto.svg', ONEPAY_WC_FILE);
        $this->init_form_fields();
        $this->init_settings();
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->enabled = $this->get_option('enabled');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_api_onepay', array($this, 'webhook'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'on_return'));
    }

    public function init_form_fields()
    {
        $hook = add_query_arg('wc-api', 'onepay', home_url('/'));
        $this->form_fields = array(
            'enabled' => array('title' => __('Enable', 'onepay-woocommerce'), 'type' => 'checkbox', 'label' => __('Accept crypto with 01Pay', 'onepay-woocommerce'), 'default' => 'no'),
            'title' => array('title' => __('Title', 'onepay-woocommerce'), 'type' => 'text', 'default' => __('Crypto (USDT, BTC, ETH and more)', 'onepay-woocommerce')),
            'description' => array('title' => __('Description', 'onepay-woocommerce'), 'type' => 'textarea', 'default' => __('Pay with USDT, USDC, BTC, ETH, TON, SOL and other coins from any wallet or exchange.', 'onepay-woocommerce')),
            'base_url' => array('title' => __('01Pay address', 'onepay-woocommerce'), 'type' => 'text', 'description' => __('The 01Pay address: https://app.01pay.io', 'onepay-woocommerce'), 'default' => ''),
            'api_key' => array('title' => __('API key', 'onepay-woocommerce'), 'type' => 'password', 'description' => __('Dashboard → API keys. Scopes: "Create invoices" and "Read invoices" only.', 'onepay-woocommerce'), 'default' => ''),
            'webhook_secret' => array('title' => __('Webhook secret', 'onepay-woocommerce'), 'type' => 'password', 'description' => sprintf(__('Dashboard → Webhooks: set the endpoint to %s and paste the signing secret here.', 'onepay-woocommerce'), '<code>' . esc_html($hook) . '</code>'), 'default' => ''),
            'usd_rate' => array('title' => __('USD per 1 unit of store currency', 'onepay-woocommerce'), 'type' => 'text', 'description' => __('Only if your store currency is not USD, e.g. 1.08 for EUR. Empty = the method is hidden for non-USD stores.', 'onepay-woocommerce'), 'default' => ''),
            'order_prefix' => array('title' => __('Order id prefix', 'onepay-woocommerce'), 'type' => 'text', 'description' => __('Keeps ids unique if several shops share one 01Pay account.', 'onepay-woocommerce'), 'default' => 'wc-'),
        );
    }

    private function api() { return new OnePay_WC_Api($this->get_option('base_url'), $this->get_option('api_key')); }

    /** USD amount for an order, or null when it cannot be priced. */
    private function usd_amount($order)
    {
        $total = (float)$order->get_total();
        if (strtoupper($order->get_currency()) === 'USD') return round($total, 2);
        $rate = (float)str_replace(',', '.', (string)$this->get_option('usd_rate'));
        return $rate > 0 ? round($total * $rate, 2) : null;
    }

    public function is_available()
    {
        if (!parent::is_available()) return false;
        if (!OnePay_WC_Api::valid_key($this->get_option('api_key')) || !OnePay_WC_Api::valid_base($this->get_option('base_url'))) return false;
        if (strtoupper(get_woocommerce_currency()) !== 'USD' && (float)str_replace(',', '.', (string)$this->get_option('usd_rate')) <= 0) return false;
        return true;
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) return array('result' => 'failure');
        $usd = $this->usd_amount($order);
        if (!$usd || $usd <= 0) { wc_add_notice(__('This order cannot be paid in crypto.', 'onepay-woocommerce'), 'error'); return array('result' => 'failure'); }

        try {
            $api = $this->api();
            // Reuse a checkout that can still be paid; open a new one after it expired.
            $existing = $order->get_meta(self::META_CHECKOUT);
            if ($existing) {
                $c = $api->get_checkout($existing);
                if (in_array($c['status'], self::PAID, true)) { $this->settle($order, $c); return array('result' => 'success', 'redirect' => $this->get_return_url($order)); }
                if (!in_array($c['status'], array('expired', 'underpaid_closed', 'late'), true) && abs((float)$c['amount_usd'] - $usd) < 0.005) {
                    return array('result' => 'success', 'redirect' => $c['pay_url']);
                }
            }
            $attempt = (int)$order->get_meta(self::META_ATTEMPT) + 1;
            $c = $api->create_checkout(array(
                'order_id' => substr(preg_replace('/[^\w.:\-#\/]/', '', $this->get_option('order_prefix')) . $order->get_id() . ($attempt > 1 ? '-' . $attempt : ''), 0, 100),
                'amount_usd' => $usd,
                'description' => substr(sprintf(__('Order #%s', 'onepay-woocommerce'), $order->get_order_number()) . ' · ' . get_bloginfo('name'), 0, 200),
                'success_url' => $this->get_return_url($order),
                'cancel_url' => wc_get_checkout_url(),
                'callback_url' => add_query_arg('wc-api', 'onepay', home_url('/')),
            ));
            $order->update_meta_data(self::META_CHECKOUT, $c['id']);
            $order->update_meta_data(self::META_ATTEMPT, $attempt);
            $order->update_status('pending', sprintf(__('01Pay checkout %s opened for $%s.', 'onepay-woocommerce'), $c['id'], number_format($usd, 2, '.', '')));
            $order->save();
            return array('result' => 'success', 'redirect' => $c['pay_url']);
        } catch (Exception $e) {
            wc_get_logger()->warning('01Pay: ' . $e->getMessage(), array('source' => 'onepay'));
            wc_add_notice(__('Crypto payments are unavailable right now. Please try again in a minute.', 'onepay-woocommerce'), 'error');
            return array('result' => 'failure');
        }
    }

    /** Signed webhook from 01Pay. */
    public function webhook()
    {
        $raw = file_get_contents('php://input');
        if (strlen((string)$raw) > 65536) { status_header(413); exit; }
        $ev = OnePay_WC_Api::verify_webhook($raw, $_SERVER['HTTP_X_01PAY_TIMESTAMP'] ?? '', $_SERVER['HTTP_X_01PAY_SIGNATURE'] ?? '', $_SERVER['HTTP_X_01PAY_EVENT_ID'] ?? '', $this->get_option('webhook_secret'));
        if (!$ev) { status_header(401); exit('bad signature'); }
        $checkout_id = isset($ev['data']['checkout_id']) ? (string)$ev['data']['checkout_id'] : '';
        if ($checkout_id) {
            $orders = wc_get_orders(array('limit' => 1, 'meta_key' => self::META_CHECKOUT, 'meta_value' => $checkout_id, 'payment_method' => $this->id));
            if ($orders) $this->refresh($orders[0]);
        }
        status_header(200); exit('ok');
    }

    /** The buyer came back: ask the API (never trust the return itself). */
    public function on_return($order_id)
    {
        $order = wc_get_order($order_id);
        if ($order && !$order->is_paid()) $this->refresh($order);
    }

    private function refresh($order)
    {
        $id = $order->get_meta(self::META_CHECKOUT);
        if (!$id || $order->is_paid()) return;
        try { $c = $this->api()->get_checkout($id); } catch (Exception $e) { wc_get_logger()->warning('01Pay: ' . $e->getMessage(), array('source' => 'onepay')); return; }
        if (in_array($c['status'], self::PAID, true)) $this->settle($order, $c);
        elseif ($c['status'] === 'late' && $order->get_meta('_onepay_late') !== $id) {
            $order->update_meta_data('_onepay_late', $id);
            $order->add_order_note(__('01Pay: the payment came after the time to pay ran out. The order stays unpaid; the money is on your 01Pay balance. Ship the order or refund the buyer.', 'onepay-woocommerce'));
            $order->save();
        }
        elseif ($c['status'] === 'partial' && !$order->has_status('on-hold')) $order->update_status('on-hold', __('01Pay: part of the amount has arrived; waiting for the rest.', 'onepay-woocommerce'));
    }

    private function settle($order, array $c)
    {
        if ($order->is_paid() || $c['id'] !== $order->get_meta(self::META_CHECKOUT)) return;
        $usd = $this->usd_amount($order);
        if ($usd === null || (float)$c['amount_usd'] + 0.005 < $usd) {
            $order->update_status('on-hold', sprintf(__('01Pay: checkout amount $%s does not match the order; check by hand.', 'onepay-woocommerce'), $c['amount_usd']));
            return;
        }
        $inv = isset($c['invoice']) && is_array($c['invoice']) ? $c['invoice'] : array();
        $order->add_order_note(sprintf(__('01Pay: paid %s %s on %s (invoice %s).', 'onepay-woocommerce'), $inv['received'] ?? '', $inv['coin'] ?? '', $inv['network_name'] ?? '', $inv['id'] ?? ''));
        $order->payment_complete(isset($inv['id']) ? $inv['id'] : $c['id']);
    }
}
