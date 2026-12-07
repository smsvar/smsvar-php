<?php

declare(strict_types=1);

namespace Smsvar;

/**
 * Client for the SMSVAR SMS verification API.
 *
 *     $client = new \Smsvar\Client('YOUR_API_KEY');
 *     $order = $client->buyNumber(1146, 40.0);
 *     $sms = $client->waitForSms($order['order_id']);
 *     echo $sms['code'];
 *
 * Use Client::sandbox() to try every method for free: numbers are fictional,
 * a code arrives after about 15 seconds and nothing is charged.
 *
 * Every failure throws SmsvarException; branch on getErrorCode().
 */
class Client
{
    public const VERSION = '1.0.0';
    public const DEFAULT_BASE_URL = 'https://smsvar.com/api/';
    public const SANDBOX_KEY = 'sandbox';
    public const LANGUAGES = array('tr', 'en', 'zh', 'pt', 'es');

    private const OPTIONS = array('base_url', 'lang', 'timeout', 'user_agent', 'max_retries', 'transport');

    /** @var string|null */
    private $apiKey;
    /** @var string */
    private $baseUrl;
    /** @var string */
    private $lang;
    /** @var float */
    private $timeout;
    /** @var int */
    private $maxRetries;
    /** @var string */
    private $userAgent;
    /** @var string */
    private $transport;
    /** @var resource|\CurlHandle|null */
    private $curl;

    /**
     * @param string|null $apiKey  API key from the Profile page of the panel, or "sandbox" for test mode.
     *                             Catalog methods (listPlatforms, listCountries, getPrice) work without a key.
     * @param array{base_url?: string, lang?: string, timeout?: float|int, user_agent?: string|null, max_retries?: int, transport?: string} $options
     *        lang: language of error messages (tr, en, zh, pt, es); timeout: seconds per request;
     *        max_retries: retries of read-only calls on network errors and HTTP 5xx/429;
     *        user_agent: your app name, sent before smsvar-php/x.y.z; transport: auto, curl or stream.
     */
    public function __construct(?string $apiKey = null, array $options = array())
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, self::OPTIONS, true)) {
                throw new \InvalidArgumentException('Unknown option "' . $name . '". Available: ' . implode(', ', self::OPTIONS));
            }
        }
        $options += array(
            'base_url' => self::DEFAULT_BASE_URL,
            'lang' => 'en',
            'timeout' => 30.0,
            'user_agent' => null,
            'max_retries' => 2,
            'transport' => 'auto',
        );
        if (!in_array($options['lang'], self::LANGUAGES, true)) {
            throw new \InvalidArgumentException('lang must be one of: ' . implode(', ', self::LANGUAGES));
        }
        if (!in_array($options['transport'], array('auto', 'curl', 'stream'), true)) {
            throw new \InvalidArgumentException('transport must be one of: auto, curl, stream');
        }
        if (!is_numeric($options['timeout']) || (float) $options['timeout'] <= 0) {
            throw new \InvalidArgumentException('timeout must be a number of seconds greater than 0');
        }
        $base = (string) $options['base_url'];
        $sdk = 'smsvar-php/' . self::VERSION;
        $userAgent = trim((string) $options['user_agent']);

        $this->apiKey = $apiKey;
        $this->baseUrl = substr($base, -1) === '/' ? $base : $base . '/';
        $this->lang = $options['lang'];
        $this->timeout = (float) $options['timeout'];
        $this->maxRetries = max(0, (int) $options['max_retries']);
        $this->userAgent = $userAgent !== '' ? $userAgent . ' ' . $sdk : $sdk;
        $this->transport = $options['transport'];
    }

    /**
     * A client in test mode (API key "sandbox").
     *
     * @param array{base_url?: string, lang?: string, timeout?: float|int, user_agent?: string|null, max_retries?: int, transport?: string} $options
     */
    public static function sandbox(array $options = array()): self
    {
        return new self(self::SANDBOX_KEY, $options);
    }

    // ---------------------------------------------------------------- catalog (no key needed)

    /**
     * Platforms on sale, most used first. "id" is the platform id of listCountries.
     *
     * @return list<array{id: int, name: string}>
     */
    public function listPlatforms(): array
    {
        $rows = array();
        foreach (self::rows($this->request('getCategories')) as $r) {
            $rows[] = array('id' => (int) self::int($r, 'id', 0), 'name' => self::text($r, 'name'));
        }
        return $rows;
    }

    /**
     * Countries of a platform with live price and stock. Recommended countries have
     * "recommended" set (1 is best). Buy one with its "service_id".
     *
     * @return list<array{service_id: int, country: string, price: float, stock: int, recommended: int|null, iso2: string|null}>
     */
    public function listCountries(int $platformId): array
    {
        $rows = array();
        foreach (self::rows($this->request('getServicesLive/' . $platformId)) as $r) {
            $rows[] = array(
                'service_id' => (int) self::int($r, 'id', 0),
                'country' => self::text($r, 'name'),
                'price' => (float) self::float($r, 'price', 0.0),
                'stock' => (int) self::int($r, 'stock', 0),
                'recommended' => self::int($r, 'recommended'),
                'iso2' => self::str($r, 'iso2'),
            );
        }
        return $rows;
    }

    /**
     * Live price and stock of one country offer.
     *
     * @return array{service_id: int, price: float, stock: int}
     */
    public function getPrice(int $serviceId): array
    {
        $r = self::object($this->request('getServiceDetails/' . $serviceId));
        return array(
            'service_id' => (int) self::int($r, 'id', $serviceId),
            'price' => (float) self::float($r, 'price', 0.0),
            'stock' => (int) self::int($r, 'stock', 0),
        );
    }

    // ---------------------------------------------------------------- account

    /**
     * @return array{balance: float, total_spent: float}
     */
    public function getBalance(): array
    {
        $r = self::object($this->request($this->keyPath('getBalance')));
        return array('balance' => (float) self::float($r, 'balance', 0.0), 'total_spent' => (float) self::float($r, 'total_spent', 0.0));
    }

    /**
     * Optional price tiers. Pass a tier's "tier" to buyNumber() to pay that price.
     *
     * @return array{auto_price: float|null, tiers: list<array{tier: float, price: float, stock: int}>}
     */
    public function getPriceOptions(int $serviceId): array
    {
        $r = self::object($this->request($this->keyPath('getServiceOffers/' . $serviceId)));
        $tiers = array();
        foreach (self::rows(isset($r['tiers']) ? $r['tiers'] : array()) as $t) {
            $tiers[] = array(
                'tier' => (float) self::float($t, 'tier_key', 0.0),
                'price' => (float) self::float($t, 'price', 0.0),
                'stock' => (int) self::int($t, 'stock', 0),
            );
        }
        return array('auto_price' => self::float($r, 'auto_price'), 'tiers' => $tiers);
    }

    // ---------------------------------------------------------------- orders

    /**
     * Buys a number; the price is taken from your balance. Never retried automatically.
     *
     * @param float|null  $maxPrice Highest price you accept. If the live price is higher, nothing is charged
     *                              and SmsvarException "price_changed" is thrown with getNewPrice().
     * @param float|null  $tier     A tier from getPriceOptions() to pay that price.
     * @param string|null $scenario Test mode only: no_sms, no_numbers, no_balance or price_changed.
     *
     * @return array{order_id: int, phone_number: string, price: float|null, expires_at: int|null}
     */
    public function buyNumber(int $serviceId, ?float $maxPrice = null, ?float $tier = null, ?string $scenario = null): array
    {
        $query = array();
        if ($maxPrice !== null) {
            if (!($maxPrice > 0)) {
                throw new \InvalidArgumentException('maxPrice must be greater than 0');
            }
            $query['max_price'] = self::decimal($maxPrice);
        }
        if ($tier !== null) {
            $query['tier'] = self::decimal($tier);
        }
        if ($scenario !== null && $scenario !== '') {
            $query['scenario'] = $scenario;
        }
        $r = self::object($this->request($this->keyPath('getNumber/' . $serviceId), $query, false));
        return array(
            'order_id' => (int) self::int($r, 'number_id', 0),
            'phone_number' => self::text($r, 'number'),
            'price' => self::float($r, 'price'),
            'expires_at' => self::int($r, 'expires_at'),
        );
    }

    /**
     * Current state of an order and the code if it arrived. Poll every 5-10 seconds.
     * "status" is "waiting", "received" (code is set) or "cancelled".
     *
     * @return array{order_id: int, status: string, code: string|null, messages: list<array{code: string|null, text: string|null, date: string|null}>, can_request_another: bool, expires_at: int|null}
     */
    public function getSms(int $orderId): array
    {
        $r = self::object($this->request($this->keyPath('getMessage/' . $orderId)));
        $messages = array();
        foreach (self::rows(isset($r['messages']) ? $r['messages'] : array()) as $m) {
            $messages[] = array('code' => self::str($m, 'code'), 'text' => self::str($m, 'text'), 'date' => self::str($m, 'date'));
        }
        return array(
            'order_id' => (int) self::int($r, 'id', $orderId),
            'status' => self::status($r),
            'code' => self::str($r, 'code'),
            'messages' => $messages,
            'can_request_another' => self::int($r, 'can_repeat', 0) === 1,
            'expires_at' => self::int($r, 'expires_at'),
        );
    }

    /**
     * Polls getSms() until the code arrives.
     *
     * Throws SmsvarException "order_cancelled" if the order is cancelled or expires (its price is
     * refunded to the balance) and "timeout" after $timeout seconds.
     *
     * @return array{order_id: int, status: string, code: string|null, messages: list<array{code: string|null, text: string|null, date: string|null}>, can_request_another: bool, expires_at: int|null}
     */
    public function waitForSms(int $orderId, float $timeout = 1200.0, float $interval = 5.0): array
    {
        $deadline = hrtime(true) + (int) ($timeout * 1e9);
        while (true) {
            $sms = $this->getSms($orderId);
            if ($sms['status'] === 'received') {
                return $sms;
            }
            if ($sms['status'] === 'cancelled') {
                throw new SmsvarException('order_cancelled', 'The order was cancelled or expired; its price was refunded to the balance.');
            }
            $remaining = ($deadline - hrtime(true)) / 1e9;
            if ($remaining <= 0) {
                throw new SmsvarException('timeout', 'No SMS arrived within ' . self::decimal($timeout) . ' seconds.');
            }
            usleep((int) (min($interval, $remaining) * 1e6));
        }
    }

    /** Asks for one more SMS to the same number at no extra cost (when "can_request_another" is true). */
    public function requestAnotherSms(int $orderId): void
    {
        $this->request($this->keyPath('requestAnotherSms/' . $orderId), array(), false);
    }

    /** Closes an order after using its code. */
    public function finishOrder(int $orderId): void
    {
        $this->request($this->keyPath('finishActivation/' . $orderId), array(), false);
    }

    /**
     * Cancels an order that has no code and refunds its price to the balance.
     *
     * Allowed from 2 to 10 minutes after purchase. Before that "cancel_too_early" with
     * getRetryAfter(); an order without a code is cancelled automatically when it expires.
     */
    public function cancelOrder(int $orderId): void
    {
        $this->request($this->keyPath('cancelNumber/' . $orderId), array(), false);
    }

    /**
     * Your orders, newest first. $limit is at most 500.
     *
     * @return list<array{order_id: int, phone_number: string, service_id: int, platform: string, country: string, status: string, code: string|null, price: float|null, created_at: int|null, expires_at: int|null, can_request_another: bool}>
     */
    public function listOrders(?int $limit = null, int $offset = 0): array
    {
        $query = array();
        if ($limit !== null) {
            $query['limit'] = max(1, min(500, $limit));
            $query['offset'] = max(0, $offset);
        }
        $r = self::object($this->request($this->keyPath('getActivations'), $query));
        $rows = array();
        foreach (self::rows(isset($r['data']) ? $r['data'] : array()) as $x) {
            $rows[] = array(
                'order_id' => (int) self::int($x, 'id', 0),
                'phone_number' => self::text($x, 'number'),
                'service_id' => (int) self::int($x, 'service_id', 0),
                'platform' => self::text($x, 'category_name'),
                'country' => self::text($x, 'service_name'),
                'status' => self::status($x),
                'code' => self::str($x, 'message'),
                'price' => self::float($x, 'buy_price'),
                'created_at' => self::int($x, 'time'),
                'expires_at' => self::int($x, 'expires_at'),
                'can_request_another' => self::int($x, 'can_repeat', 0) === 1,
            );
        }
        return $rows;
    }

    // ---------------------------------------------------------------- HTTP

    private function keyPath(string $path): string
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw new SmsvarException('invalid_api_key', 'This method needs an API key. Get it on the Profile page of the panel.');
        }
        return rawurlencode($this->apiKey) . '/' . $path;
    }

    /**
     * @param array<string, string|int> $query
     * @return mixed
     */
    private function request(string $path, array $query = array(), bool $retry = true)
    {
        $query['lang'] = $this->lang;
        $url = $this->baseUrl . $path . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $useCurl = $this->useCurl();
        $attempts = 1 + ($retry ? $this->maxRetries : 0);
        for ($attempt = 0;; $attempt++) {
            try {
                list($status, $body) = $useCurl ? $this->sendCurl($url) : $this->sendStream($url);
                return self::decode($status, $body);
            } catch (SmsvarException $e) {
                $status = $e->getHttpStatus();
                $temporary = $e->getErrorCode() === 'network_error' || $status === 429 || ($status !== null && $status >= 500);
                if (!$temporary || $attempt >= $attempts - 1) {
                    throw $e;
                }
                usleep(500000 * (2 ** $attempt));
            }
        }
    }

    private function useCurl(): bool
    {
        $curl = function_exists('curl_init') && function_exists('curl_exec');
        if ($this->transport === 'curl' && !$curl) {
            throw new SmsvarException('network_error', 'The cURL extension is not available; use the "stream" transport.');
        }
        if ($this->transport === 'stream' || !$curl) {
            if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
                throw new SmsvarException('network_error', 'Enable the cURL extension or allow_url_fopen to call the SMSVAR API.');
            }
            return false;
        }
        return true;
    }

    /** @return array{0: int, 1: string} */
    private function sendCurl(string $url): array
    {
        if ($this->curl === null) {
            $this->curl = curl_init();
        }
        $ms = (int) ceil($this->timeout * 1000);
        curl_setopt_array($this->curl, array(
            CURLOPT_URL => $url,
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => false,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT_MS => $ms,
            CURLOPT_TIMEOUT_MS => $ms,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_ENCODING => '',
            CURLOPT_USERAGENT => $this->userAgent,
            CURLOPT_HTTPHEADER => array('Accept: application/json'),
        ));
        $body = curl_exec($this->curl);
        if (!is_string($body)) {
            $reason = curl_errno($this->curl) === 28 ? 'timed out' : curl_error($this->curl);
            throw new SmsvarException('network_error', 'Could not reach the SMSVAR API: ' . $reason);
        }
        return array((int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE), $body);
    }

    /** @return array{0: int, 1: string} */
    private function sendStream(string $url): array
    {
        $context = stream_context_create(array('http' => array(
            'method' => 'GET',
            'header' => "Accept: application/json\r\n",
            'user_agent' => $this->userAgent,
            'timeout' => $this->timeout,
            'ignore_errors' => true,
            'follow_location' => 1,
            'max_redirects' => 4,
        )));
        $warning = '';
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning = $message;
            return true;
        });
        try {
            $stream = fopen($url, 'rb', false, $context);
            $body = is_resource($stream) ? stream_get_contents($stream) : false;
            $meta = is_resource($stream) ? stream_get_meta_data($stream) : array();
            if (is_resource($stream)) {
                fclose($stream);
            }
        } finally {
            restore_error_handler();
        }
        if (!is_string($body) || !empty($meta['timed_out'])) {
            $pos = strrpos($warning, '): ');
            $reason = !empty($meta['timed_out']) ? 'timed out' : ($pos !== false ? substr($warning, $pos + 3) : $warning);
            throw new SmsvarException('network_error', 'Could not reach the SMSVAR API: ' . ($reason !== '' ? $reason : 'connection failed'));
        }
        $status = 0;
        foreach (isset($meta['wrapper_data']) && is_array($meta['wrapper_data']) ? $meta['wrapper_data'] : array() as $line) {
            if (is_string($line) && preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        return array($status, $body);
    }

    /** @return mixed */
    private static function decode(int $status, string $body)
    {
        $text = trim($body);
        $data = $text === '' ? null : json_decode($text, true);
        if ($data === null) {
            $hint = strpos($text, 'One moment') !== false
                ? ' The request may have been blocked by a firewall; send a descriptive User-Agent.' : '';
            $snippet = self::snippet($text);
            throw new SmsvarException(
                'invalid_response',
                'Unexpected response (HTTP ' . $status . '): ' . ($snippet !== '' ? $snippet : 'empty body') . $hint,
                $status
            );
        }
        if (is_array($data) && !self::isList($data)) {
            $failed = (array_key_exists('success', $data) && $data['success'] === false)
                || (isset($data['error']) && is_string($data['error']) && trim($data['error']) !== '');
            $code = isset($data['error_code']) && is_scalar($data['error_code']) ? (string) $data['error_code'] : '';
            if ($code !== '' || $failed || $status >= 400) {
                $message = 'Request failed (HTTP ' . $status . ').';
                foreach (array('message', 'error', 'title') as $key) {
                    if (isset($data[$key]) && is_string($data[$key]) && trim($data[$key]) !== '') {
                        $message = $data[$key];
                        break;
                    }
                }
                if ($code === '') {
                    $code = $status >= 400 ? 'http_error' : 'request_failed';
                }
                throw new SmsvarException($code, $message, $status, $data);
            }
        } elseif ($status >= 400) {
            throw new SmsvarException('http_error', 'Request failed (HTTP ' . $status . ').', $status);
        }
        return $data;
    }

    private static function snippet(string $text): string
    {
        $plain = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/<[^>]+>/', ' ', $text)));
        return preg_match('/^.{0,160}/su', $plain, $m) ? $m[0] : substr($plain, 0, 160);
    }

    /** @param array<mixed> $value */
    private static function isList(array $value): bool
    {
        return $value === array() || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    private static function object($value): array
    {
        return is_array($value) && !self::isList($value) ? $value : array();
    }

    /**
     * @param mixed $value
     * @return list<array<string, mixed>>
     */
    private static function rows($value): array
    {
        $rows = array();
        if (is_array($value) && self::isList($value)) {
            foreach ($value as $row) {
                if (is_array($row) && !self::isList($row)) {
                    $rows[] = $row;
                }
            }
        }
        return $rows;
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key, ?int $default = null): ?int
    {
        return isset($row[$key]) && is_numeric($row[$key]) ? (int) $row[$key] : $default;
    }

    /** @param array<string, mixed> $row */
    private static function float(array $row, string $key, ?float $default = null): ?float
    {
        return isset($row[$key]) && is_numeric($row[$key]) ? (float) $row[$key] : $default;
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): ?string
    {
        if (!isset($row[$key]) || !is_scalar($row[$key]) || is_bool($row[$key])) {
            return null;
        }
        $value = (string) $row[$key];
        return $value === '' ? null : $value;
    }

    /** @param array<string, mixed> $row */
    private static function text(array $row, string $key): string
    {
        return (string) self::str($row, $key);
    }

    /** @param array<string, mixed> $row */
    private static function status(array $row): string
    {
        $value = self::int($row, 'status', 0);
        return $value === 1 ? 'received' : ($value === -1 ? 'cancelled' : 'waiting');
    }

    private static function decimal(float $value): string
    {
        return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
    }
}
