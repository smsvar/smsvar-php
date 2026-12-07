# SMSVAR PHP SDK

Official PHP client for the [SMSVAR](https://smsvar.com) SMS verification API. Buy a one-time virtual number for WhatsApp, Telegram, Google and many other apps, read the SMS code and cancel or close the order from your code.

- No dependencies, PHP 7.4 to 8.x; uses cURL when available, otherwise `allow_url_fopen`
- Results are plain arrays with documented shapes (PhpStorm, PHPStan and Psalm read them)
- One exception type with stable error codes
- Test mode: try every call for free with the key `sandbox`

## Install

With Composer, add this repository and require the package:

```bash
composer config repositories.smsvar vcs https://github.com/smsvar/smsvar-php
composer require smsvar/smsvar-php:^1.0
```

Without Composer, download this repository and `require 'smsvar-php/autoload.php';`.

## Quick start

```php
<?php
require 'vendor/autoload.php';

use Smsvar\Client;
use Smsvar\SmsvarException;

$client = new Client(getenv('SMSVAR_API_KEY'));   // Profile page of the panel

// 1. Find the platform and a country
foreach ($client->listPlatforms() as $p) {
    if (strtolower($p['name']) === 'whatsapp') { $whatsapp = $p; }
}
foreach ($client->listCountries($whatsapp['id']) as $o) {
    if ($o['recommended'] === 1) { $offer = $o; }
}

// 2. Buy the number; nothing is charged if the live price is above the max price
$order = $client->buyNumber($offer['service_id'], $offer['price']);
echo 'Number: ', $order['phone_number'], PHP_EOL;

// 3. Wait for the code, then close the order
$sms = $client->waitForSms($order['order_id']);
echo 'Code: ', $sms['code'], PHP_EOL;
$client->finishOrder($order['order_id']);
```

## Test mode

```php
$client = Client::sandbox();                       // same as new Client('sandbox')
$order = $client->buyNumber(1146);                 // fictional number, no charge
$sms = $client->waitForSms($order['order_id']);    // code arrives after about 15 seconds
```

Test mode uses the real catalog and the same rules and response shapes as live orders, but no account, balance or real number. `listOrders` returns sample orders; orders bought in test mode are not listed. Pass `scenario` to `buyNumber` for the other outcomes:

| `scenario` | Result |
| --- | --- |
| `no_sms` | No code arrives; the order can be cancelled 2 to 10 minutes after purchase and expires at 20 minutes. |
| `no_numbers` | `no_numbers` error |
| `no_balance` | `insufficient_balance` error |
| `price_changed` | `price_changed` error with `getNewPrice()` |

```php
$client->buyNumber(1146, null, null, 'no_sms');
$client->buyNumber(1146, scenario: 'no_sms');      // PHP 8 named argument
```

## Methods

| Method | API endpoint | Returns (array keys) |
| --- | --- | --- |
| `listPlatforms()` | `getCategories` | list of `id`, `name` |
| `listCountries($platformId)` | `getServicesLive/{id}` | list of `service_id`, `country`, `price`, `stock`, `recommended`, `iso2` |
| `getPrice($serviceId)` | `getServiceDetails/{id}` | `service_id`, `price`, `stock` |
| `getPriceOptions($serviceId)` | `getServiceOffers/{id}` | `auto_price`, `tiers` (`tier`, `price`, `stock`) |
| `getBalance()` | `getBalance` | `balance`, `total_spent` |
| `buyNumber($serviceId, $maxPrice, $tier)` | `getNumber/{id}` | `order_id`, `phone_number`, `price`, `expires_at` |
| `getSms($orderId)` | `getMessage/{id}` | `order_id`, `status`, `code`, `messages`, `can_request_another`, `expires_at` |
| `waitForSms($orderId, $timeout = 1200, $interval = 5)` | polls `getMessage` | same as `getSms` |
| `requestAnotherSms($orderId)` | `requestAnotherSms/{id}` | `void` |
| `finishOrder($orderId)` | `finishActivation/{id}` | `void` |
| `cancelOrder($orderId)` | `cancelNumber/{id}` | `void` |
| `listOrders($limit = null, $offset = 0)` | `getActivations` | list of `order_id`, `phone_number`, `service_id`, `platform`, `country`, `status`, `code`, `price`, `created_at`, `expires_at`, `can_request_another` |

`status` is `waiting`, `received` or `cancelled`. Catalog methods work without an API key. Prices are in Turkish lira (TRY). Phone numbers include the country code without `+`. Times are Unix timestamps. `waitForSms` takes seconds.

## Errors

Every failure throws `Smsvar\SmsvarException`. Branch on `getErrorCode()`; `getMessage()` is human-readable and follows `lang`.

```php
try {
    $order = $client->buyNumber(1146, 30.0);
} catch (SmsvarException $e) {
    if ($e->getErrorCode() === 'price_changed') {
        echo 'New price: ', $e->getNewPrice();          // buy again with it as max price to accept it
    } elseif ($e->getErrorCode() === 'insufficient_balance') {
        echo 'Price ', $e->getPrice(), ' balance ', $e->getBalance();
    } else {
        echo $e->getErrorCode(), ': ', $e->getMessage();
    }
}
```

`getHttpStatus()` and `getResponse()` give the HTTP status and the raw JSON body.

| Code | Meaning |
| --- | --- |
| `invalid_api_key` | Wrong or reset API key |
| `account_restricted` | The account is restricted (HTTP 403); contact support |
| `service_not_found` | Unknown `service_id` |
| `no_numbers` | No numbers in stock for this offer right now |
| `price_changed` | Live price is above the max price; nothing was charged (`getNewPrice()`) |
| `tier_unavailable` | The price tier is no longer available |
| `insufficient_balance` | Balance is lower than the price (`getPrice()`, `getBalance()`) |
| `order_not_found` | No such order in this account |
| `cancel_too_early` | Cancelling opens 2 minutes after purchase (`getRetryAfter()` seconds) |
| `cancel_window_closed` | 10 minutes have passed; an order without a code is refunded when it expires |
| `already_completed` | The code has arrived; the order cannot be cancelled |
| `already_cancelled` | The order is already cancelled |
| `finish_not_allowed` | Only orders with a code can be finished |
| `repeat_not_available` | Another SMS cannot be requested for this order |
| `order_expired` | The order has expired |
| `temporarily_unavailable`, `internal_error` | Try again in a few minutes |
| `timeout`, `order_cancelled` | Thrown by `waitForSms` |
| `network_error`, `invalid_response` | The API could not be reached or did not answer with JSON |

Invalid arguments (for example a max price of 0 or an unknown option) throw `InvalidArgumentException`.

## Order rules

- An order lasts 20 minutes. If no code arrives, it is cancelled automatically and the price is refunded to your SMSVAR balance.
- An order without a code can be cancelled from 2 to 10 minutes after purchase.
- An order that has received a code cannot be cancelled. While it is active you can request one more SMS for free.
- Refunds go to the SMSVAR balance only.
- `getSms` asks the provider at most every 5 seconds; poll every 5 to 10 seconds.
- `buyNumber`, `cancelOrder`, `finishOrder` and `requestAnotherSms` are never retried automatically. If `buyNumber` times out, check `listOrders()` before buying again.

## Options

```php
new Client('YOUR_API_KEY', [
    'lang' => 'en',                 // message language: tr, en, zh, pt, es
    'timeout' => 30,                // seconds per request
    'max_retries' => 2,             // for read-only calls on network errors, HTTP 429 and 5xx
    'user_agent' => 'my-app/1.0',   // sent before smsvar-php/x.y.z
    'transport' => 'auto',          // auto (cURL if available), curl or stream
]);
```

Keep the API key on the server; anyone who sees it can spend your balance.

## Development

```bash
php tests/run.php   # starts tests/mock_server.py automatically (needs python3)
```

## Links

- API documentation: https://smsvar.com/en/sms-verification-api
- MCP server for AI assistants: https://smsvar.com/mcp
- OpenAPI: https://smsvar.com/openapi.json
- Support: https://smsvar.com/en/contact

## Türkçe

SMSVAR SMS onay API'sinin resmi PHP kütüphanesi. Kurulum için yukarıdaki Install bölümüne bakın, belge: https://smsvar.com/sms-onay-api. Ücretsiz denemek için anahtar yerine `sandbox` yazın.

## License

MIT © IRODEV LTD
