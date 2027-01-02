<?php
if (!defined('ABSPATH')) exit;

/** Small 01Pay API client on the WordPress HTTP API: HTTPS, no redirects, TLS verified, capped responses. */
final class OnePay_WC_Api
{
    private $base;
    private $key;

    public function __construct($base_url, $api_key)
    {
        $this->base = untrailingslashit((string)$base_url);
        $this->key = (string)$api_key;
    }

    public static function valid_key($key) { return (bool)preg_match('/^(?:01p|cg)_(live|test)_[A-Za-z0-9_-]{40}$/', (string)$key); }
    public static function valid_base($url)
    {
        $u = wp_parse_url((string)$url);
        if (!$u || empty($u['host']) || empty($u['scheme'])) return false;
        if (isset($u['path']) && $u['path'] !== '/' && $u['path'] !== '') return false;
        $local = in_array($u['host'], array('localhost', '127.0.0.1'), true);
        return $u['scheme'] === 'https' || ($local && $u['scheme'] === 'http');
    }

    public function create_checkout(array $body) { return $this->call('POST', '/v1/checkouts', $body); }

    public function get_checkout($id)
    {
        if (!preg_match('/^chk_[A-Za-z0-9]{20}$/', (string)$id)) throw new Exception('bad checkout id');
        return $this->call('GET', '/v1/checkouts/' . $id);
    }

    /** Dollars for one unit of a currency by 01Pay's current rate; 0 when it is not known. */
    public function usd_rate($currency)
    {
        try {
            $a = $this->call('GET', '/v1/currencies');
        } catch (Exception $e) {
            return 0.0;
        }
        foreach (isset($a['items']) && is_array($a['items']) ? $a['items'] : array() as $i) {
            if (isset($i['currency'], $i['usd']) && $i['currency'] === $currency) return (float)$i['usd'];
        }
        return 0.0;
    }

    private function call($method, $path, $body = null)
    {
        if (!self::valid_key($this->key) || !self::valid_base($this->base)) throw new Exception('01Pay is not configured.');
        $args = array(
            'method' => $method, 'timeout' => 20, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 1048576,
            'headers' => array('Authorization' => 'Bearer ' . $this->key, 'Accept' => 'application/json', 'User-Agent' => 'onepay-woocommerce/' . ONEPAY_WC_VERSION),
        );
        if ($body !== null) { $args['headers']['Content-Type'] = 'application/json'; $args['body'] = wp_json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE); }
        $res = wp_remote_request($this->base . $path, $args);
        if (is_wp_error($res)) throw new Exception('01Pay is unreachable: ' . $res->get_error_message());
        $code = (int)wp_remote_retrieve_response_code($res);
        $data = json_decode((string)wp_remote_retrieve_body($res), true);
        if ($code >= 400) throw new Exception(is_array($data) && isset($data['message']) ? (string)$data['message'] : 'HTTP ' . $code, $code);
        if ($code >= 300 || !is_array($data)) throw new Exception('Unexpected answer from 01Pay (HTTP ' . $code . ').');
        return $data;
    }

    /** Verify a webhook: HMAC-SHA256 over "timestamp.body", 5-minute window. Returns the event or null. */
    public static function verify_webhook($raw, $ts, $sig, $event_id, $secret)
    {
        if (!$secret || !preg_match('/^\d{9,12}$/', (string)$ts) || strpos((string)$sig, 'v1=') !== 0) return null;
        if (abs(time() - (int)$ts) > 300) return null;
        if (!hash_equals('v1=' . hash_hmac('sha256', $ts . '.' . $raw, $secret), (string)$sig)) return null;
        $ev = json_decode($raw, true);
        return (is_array($ev) && isset($ev['id']) && $ev['id'] === $event_id) ? $ev : null;
    }
}
