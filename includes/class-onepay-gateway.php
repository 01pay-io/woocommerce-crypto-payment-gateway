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
    const DEAD = array('expired', 'underpaid_closed', 'late');
    const META_CHECKOUT = '_onepay_checkout_id';
    const META_ATTEMPT = '_onepay_attempt';
    /** checkout id => the order's total when it was opened */
    const META_TOTALS = '_onepay_totals';
    const META_NOTED = '_onepay_noted';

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
            'usd_rate' => array('title' => __('USD per 1 unit of store currency', 'onepay-woocommerce'), 'type' => 'text', 'description' => __('Leave empty: 01Pay converts your prices itself at the current rate. Enter a number only to use your own rate, for example 1.08 for EUR.', 'onepay-woocommerce'), 'default' => ''),
            'order_prefix' => array('title' => __('Order id prefix', 'onepay-woocommerce'), 'type' => 'text', 'description' => __('Keeps ids unique if several shops share one 01Pay account.', 'onepay-woocommerce'), 'default' => 'wc-'),
        );
    }

    private function api() { return new OnePay_WC_Api($this->get_option('base_url'), $this->get_option('api_key')); }

    /** The shop's own rate belongs to its main currency; the others are always converted by 01Pay. */
    private function rate($currency) { return strtoupper($currency) === strtoupper((string)get_option('woocommerce_currency')) ? $this->get_option('usd_rate') : ''; }

    /** What to ask 01Pay for, or null when the order cannot be priced. */
    private function price($order) { return OnePay_WC_Order::price($order->get_total(), $order->get_currency(), $this->rate($order->get_currency())); }

    /** Is this checkout still for the price of today? */
    private function same_price(array $c, array $price)
    {
        if (isset($price['amount_usd'])) return empty($c['price_currency']) && abs((float)$c['amount_usd'] - $price['amount_usd']) < 0.005;
        return ($c['price_currency'] ?? '') === $price['price_currency'] && abs((float)$c['price_amount'] - (float)$price['price_amount']) < 0.0005;
    }

    public function is_available()
    {
        if (!parent::is_available()) return false;
        if (!OnePay_WC_Api::valid_key($this->get_option('api_key')) || !OnePay_WC_Api::valid_base($this->get_option('base_url'))) return false;
        return OnePay_WC_Order::price(1000, get_woocommerce_currency(), $this->rate(get_woocommerce_currency())) !== null;
    }

    public function process_payment($order_id)
    {
        $order = wc_get_order($order_id);
        if (!$order) return array('result' => 'failure');
        $price = $this->price($order);
        if (!$price) { wc_add_notice(__('This order cannot be paid in crypto.', 'onepay-woocommerce'), 'error'); return array('result' => 'failure'); }

        try {
            $api = $this->api();
            // Reuse a checkout that can still be paid; open a new one after it expired.
            $existing = $order->get_meta(self::META_CHECKOUT);
            if ($existing) {
                try { $c = $api->get_checkout($existing); } catch (Exception $e) {
                    if ($e->getCode() !== 404) throw $e;
                    $c = null; // opened with another 01Pay account
                }
                if ($c && in_array($c['status'], self::PAID, true)) { $this->apply($order, $c); return array('result' => 'success', 'redirect' => $this->get_return_url($order)); }
                if ($c && !in_array($c['status'], self::DEAD, true) && $this->same_price($c, $price)) {
                    return array('result' => 'success', 'redirect' => $c['pay_url']);
                }
            }
            $attempt = (int)$order->get_meta(self::META_ATTEMPT);
            for ($i = 0, $c = null; $i < 8 && !$c; $i++) {
                $attempt++;
                try {
                    $c = $api->create_checkout($price + array(
                        'order_id' => $this->prefix() . $order->get_id() . $this->mark($order) . ($attempt > 1 ? '-' . $attempt : ''),
                        'description' => mb_substr(sprintf(__('Order #%s', 'onepay-woocommerce'), $order->get_order_number()) . ' · ' . get_bloginfo('name'), 0, 200, 'UTF-8'),
                        'success_url' => $this->get_return_url($order),
                        'cancel_url' => wc_get_checkout_url(),
                        'callback_url' => add_query_arg('wc-api', 'onepay', home_url('/')),
                    ));
                } catch (Exception $e) {
                    if ($e->getCode() !== 409) throw $e; // 409: this number was used for another amount, take the next one
                }
                if ($c && in_array($c['status'], self::DEAD, true)) $c = null;
            }
            $order->update_meta_data(self::META_ATTEMPT, $attempt);
            if (!$c) { $order->save(); throw new Exception('no free number for order ' . $order->get_id()); }
            $open = $order->get_meta(self::META_TOTALS);
            $order->update_meta_data(self::META_TOTALS, array($c['id'] => $order->get_total()) + (is_array($open) ? $open : array()));
            $order->update_meta_data(self::META_CHECKOUT, $c['id']);
            $order->save();
            if (in_array($c['status'], self::PAID, true)) { $this->apply($order, $c); return array('result' => 'success', 'redirect' => $this->get_return_url($order)); }
            if (!$order->has_status('pending')) $order->update_status('pending');
            $order->add_order_note(sprintf(__('01Pay checkout %1$s opened for %2$s.', 'onepay-woocommerce'), $c['id'], OnePay_WC_Order::money($c)));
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
        $id = isset($ev['data']['checkout_id']) ? (string)$ev['data']['checkout_id'] : '';
        if (!$id) { status_header(200); exit('ignored'); }
        try { $c = $this->api()->get_checkout($id); } catch (Exception $e) {
            wc_get_logger()->warning('01Pay: ' . $e->getMessage(), array('source' => 'onepay'));
            status_header(502); exit('retry'); // 01Pay sends the webhook again later
        }
        $order = $this->order_of($c);
        $done = !$order || $this->apply($order, $c);
        status_header($done ? 200 : 503); exit($done ? 'ok' : 'retry');
    }

    /** The buyer came back: ask the API (never trust the return itself). */
    public function on_return($order_id)
    {
        $order = wc_get_order($order_id);
        $id = $order ? $order->get_meta(self::META_CHECKOUT) : '';
        if (!$id || $order->is_paid()) return;
        try { $this->apply($order, $this->api()->get_checkout($id)); } catch (Exception $e) { wc_get_logger()->warning('01Pay: ' . $e->getMessage(), array('source' => 'onepay')); }
    }

    private function prefix() { return substr(preg_replace('/[^\w.:\-#\/]/', '', (string)$this->get_option('order_prefix')), 0, 50); }

    /** This order's own mark: a reinstalled shop, or another one on the same account, repeats the numbers. */
    private function mark($order) { return 'x' . substr(hash('sha256', 'onepay:' . $order->get_order_key()), 0, 10); }

    /** The order a checkout was opened for: the latest one is saved with the order, an earlier one is known by its number and mark. */
    private function order_of(array $c)
    {
        $orders = wc_get_orders(array('limit' => 1, 'meta_key' => self::META_CHECKOUT, 'meta_value' => $c['id']));
        if ($orders) return $orders[0];
        if (!preg_match('/^' . preg_quote($this->prefix(), '/') . '(\d+)(x[0-9a-f]{10})(?:-\d+)?$/', (string)$c['order_id'], $m)) return null;
        $order = wc_get_order((int)$m[1]);
        return $order instanceof WC_Order && hash_equals($this->mark($order), $m[2]) ? $order : null;
    }

    /** The status as it is in the database now: the webhook and the buyer's return come together, and WooCommerce answers from memory. */
    private function status_now($id)
    {
        global $wpdb;
        $util = \Automattic\WooCommerce\Utilities\OrderUtil::class;
        return (string)(class_exists($util) && method_exists($util, 'custom_orders_table_usage_is_enabled') && $util::custom_orders_table_usage_is_enabled()
            ? $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d", $id))
            : $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id)));
    }

    /** Bring the order in line with what 01Pay says. False when another request is busy with it. */
    private function apply($order, array $c)
    {
        global $wpdb;
        $lock = 'onepay_' . md5(DB_NAME . $wpdb->prefix . $order->get_id());
        if (!$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock))) return false;
        try {
            $this->change($order, $c);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        return true;
    }

    private function change($order, array $c)
    {
        $inv = isset($c['invoice']) && is_array($c['invoice']) ? $c['invoice'] : array();
        $tx = isset($inv['id']) ? $inv['id'] : $c['id'];
        $paid = in_array($c['status'], self::PAID, true);
        if (!in_array($this->status_now($order->get_id()), array('wc-pending', 'wc-on-hold', 'wc-failed', 'wc-cancelled', 'wc-checkout-draft'), true)) {
            $order = wc_get_order($order->get_id());
            if ($paid && $order->get_transaction_id() !== $tx) {
                $this->once($order, $c, sprintf(__('01Pay: one more payment came for this order (%s). The money is on your 01Pay balance: refund the buyer.', 'onepay-woocommerce'), $tx));
            }
            return;
        }
        if ($paid) {
            if (!$this->enough($order, $c)) {
                $text = sprintf(__('01Pay: the checkout is for %s, which does not match the order; check by hand.', 'onepay-woocommerce'), OnePay_WC_Order::money($c));
                $this->once($order, $c, $text);
                if (!$order->has_status('on-hold')) $order->update_status('on-hold');
                return;
            }
            $order->add_order_note(sprintf(__('01Pay: paid %s %s on %s (invoice %s).', 'onepay-woocommerce'), $inv['received'] ?? '', $inv['coin'] ?? '', $inv['network_name'] ?? '', $inv['id'] ?? ''));
            $order->payment_complete($tx);
        } elseif ($c['status'] === 'late') {
            $this->once($order, $c, __('01Pay: the payment came after the time to pay ran out. The order stays unpaid; the money is on your 01Pay balance. Ship the order or refund the buyer.', 'onepay-woocommerce'));
        } elseif ($c['status'] === 'partial' && $order->has_status(array('pending', 'failed'))) {
            $order->update_status('on-hold', __('01Pay: part of the amount has arrived; waiting for the rest.', 'onepay-woocommerce'));
        }
    }

    /** One note per checkout and state, however many times the webhook comes. */
    private function once($order, array $c, $text)
    {
        $key = $c['id'] . ':' . $c['status'];
        $said = $order->get_meta(self::META_NOTED);
        $said = is_array($said) ? $said : array();
        if (in_array($key, $said, true)) return;
        $said[] = $key;
        $order->update_meta_data(self::META_NOTED, $said);
        $order->add_order_note($text);
        $order->save();
    }

    private function enough($order, array $c)
    {
        if (!empty($c['price_currency'])) return OnePay_WC_Order::enough($c, $order->get_total(), $order->get_currency());
        $price = $this->price($order);
        // Opened at a rate the shop has removed since: 01Pay's own rate is the measure.
        $usd = isset($price['amount_usd']) ? $price['amount_usd'] : (float)$order->get_total() * $this->api()->usd_rate(strtoupper($order->get_currency()));
        if ($usd <= 0) return false;
        $open = $order->get_meta(self::META_TOTALS);
        // At the shop's own rate: it may have been edited since the checkout was opened. The order's own total must be the same.
        $same = strtoupper($order->get_currency()) !== 'USD' && is_array($open) && isset($open[$c['id']]) && abs((float)$open[$c['id']] - (float)$order->get_total()) < 0.005;
        return (float)$c['amount_usd'] >= ($same ? $usd * 0.8 : $usd - 0.005);
    }
}
