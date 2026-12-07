<?php

declare(strict_types=1);

// Tests against the mock API (tests/mock_server.py, started automatically; needs python3).
//     php tests/run.php
// Set SMSVAR_MOCK_URL (for example http://127.0.0.1:8787/api/) to use a running mock instead.
// Every test runs twice: with the cURL transport and with the stream transport.

require __DIR__ . '/../autoload.php';

use Smsvar\Client;
use Smsvar\SmsvarException;

$base = (string) getenv('SMSVAR_MOCK_URL');
$server = null;
if ($base === '') {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $python = getenv('PYTHON') ?: 'python3';
    $server = proc_open(
        array($python, __DIR__ . '/mock_server.py', (string) $port),
        array(array('file', $null, 'r'), array('file', $null, 'w'), array('file', $null, 'w')),
        $pipes
    );
    register_shutdown_function(static function () use ($server): void {
        proc_terminate($server);
        proc_close($server);
    });
    $base = 'http://127.0.0.1:' . $port . '/api/';
    $started = false;
    for ($i = 0; $i < 100 && !$started; $i++) {
        $started = @file_get_contents($base . 'getCategories') !== false;
        if (!$started) {
            usleep(50000);
        }
    }
    if (!$started) {
        fwrite(STDERR, "mock server did not start\n");
        exit(1);
    }
}

$transport = 'curl';

/** @param array<string, mixed> $options */
function client(?string $key = 'TESTKEY', array $options = array()): Client
{
    global $base, $transport;
    return new Client($key, $options + array('base_url' => $base, 'transport' => $transport));
}

/** @return array<string, mixed> */
function lastRequest(): array
{
    global $base;
    return json_decode((string) file_get_contents(preg_replace('#api/?$#', '', $base) . '__last'), true);
}

/**
 * @param mixed $expected
 * @param mixed $actual
 */
function same($expected, $actual, string $label = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($label !== '' ? $label . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function fails(string $code, callable $fn): SmsvarException
{
    try {
        $fn();
    } catch (SmsvarException $e) {
        same($code, $e->getErrorCode(), $e->getMessage());
        return $e;
    }
    throw new RuntimeException('expected error ' . $code);
}

function invalidArgument(callable $fn): void
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException('expected InvalidArgumentException');
}

/**
 * @param list<array<string, mixed>> $rows
 * @param mixed $value
 * @return array<string, mixed>
 */
function first(array $rows, string $key, $value): array
{
    foreach ($rows as $row) {
        if ($row[$key] === $value) {
            return $row;
        }
    }
    throw new RuntimeException('no row with ' . $key . ' = ' . var_export($value, true));
}

$tests = array(
    'platforms' => static function (): void {
        same(array('id' => 3, 'name' => 'Whatsapp'), client(null)->listPlatforms()[0]);
    },
    'countries' => static function (): void {
        $offers = client(null)->listCountries(3);
        same(4, count($offers));
        $best = first($offers, 'recommended', 1);
        same(array(1146, 'ID', 1520), array($best['service_id'], $best['iso2'], $best['stock']));
        $kenya = first($offers, 'country', 'Kenya');
        same(array(20.1, 40, null), array($kenya['price'], $kenya['stock'], $kenya['recommended']));
        same(array(), client(null)->listCountries(99));
    },
    'price and options' => static function (): void {
        same(27.26, client(null)->getPrice(1146)['price']);
        fails('service_not_found', static function (): void {
            client(null)->getPrice(424242);
        });
        $options = client()->getPriceOptions(1146);
        same(27.26, $options['auto_price']);
        same(array(0.1, 0.25), array_column($options['tiers'], 'tier'));
    },
    'balance' => static function (): void {
        same(array('balance' => 250.0, 'total_spent' => 1240.5), client()->getBalance());
    },
    'invalid key' => static function (): void {
        fails('invalid_api_key', static function (): void {
            client('WRONG')->getBalance();
        });
        fails('invalid_api_key', static function (): void {
            client('WRONG')->listOrders();
        });
        fails('invalid_api_key', static function (): void {
            client(null)->getBalance();
        });
    },
    'restricted' => static function (): void {
        $e = fails('account_restricted', static function (): void {
            client('RESTRICTED')->getBalance();
        });
        same(403, $e->getHttpStatus());
        same('account_restricted', $e->getResponse()['error']);
    },
    'html response' => static function (): void {
        $e = fails('invalid_response', static function (): void {
            client('HTMLKEY', array('max_retries' => 0))->getBalance();
        });
        same(503, $e->getHttpStatus());
        same(true, strpos($e->getMessage(), 'firewall') !== false, $e->getMessage());
    },
    'busy answer' => static function (): void {
        $before = lastRequest()['count'];
        $e = fails('temporarily_unavailable', static function (): void {
            client('BUSYKEY', array('max_retries' => 1))->getBalance();
        });
        same(503, $e->getHttpStatus());
        same(2, lastRequest()['count'] - $before);
        fails('temporarily_unavailable', static function (): void {
            client('BUSYKEY', array('max_retries' => 2))->buyNumber(1146);
        });
        same(3, lastRequest()['count'] - $before);
    },
    'price changed' => static function (): void {
        $e = fails('price_changed', static function (): void {
            client()->buyNumber(1146, 10.0);
        });
        same(27.26, $e->getNewPrice());
    },
    'buy errors' => static function (): void {
        fails('no_numbers', static function (): void {
            client()->buyNumber(7001);
        });
        $e = fails('insufficient_balance', static function (): void {
            client()->buyNumber(9000);
        });
        same(array(300.0, 250.0), array($e->getPrice(), $e->getBalance()));
        fails('tier_unavailable', static function (): void {
            client()->buyNumber(1146, null, 0.3);
        });
        invalidArgument(static function (): void {
            client()->buyNumber(1146, 0.0);
        });
    },
    'buy and wait' => static function (): void {
        $c = client();
        $order = $c->buyNumber(1146, 40.0);
        same(true, $order['order_id'] > 0);
        same(array('6281234567890', 27.26, 1796413472), array($order['phone_number'], $order['price'], $order['expires_at']));
        same('40', lastRequest()['query']['max_price']);
        $sms = $c->waitForSms($order['order_id'], 10.0, 0.05);
        same('received', $sms['status']);
        same(array('482913', 1, true), array($sms['code'], count($sms['messages']), $sms['can_request_another']));
        same('Your WhatsApp code: 482-913', $sms['messages'][0]['text']);
        $c->finishOrder($order['order_id']);
    },
    'tier buy' => static function (): void {
        same(43.62, client()->buyNumber(1146, null, 0.25)['price']);
        same('0.25', lastRequest()['query']['tier']);
    },
    'cancel' => static function (): void {
        $e = fails('cancel_too_early', static function (): void {
            client()->cancelOrder(601);
        });
        same(42, $e->getRetryAfter());
        fails('already_completed', static function (): void {
            client()->cancelOrder(603);
        });
        client()->cancelOrder(602);
    },
    'cancelled and timeout' => static function (): void {
        same('cancelled', client()->getSms(777)['status']);
        fails('order_cancelled', static function (): void {
            client()->waitForSms(777, 1200.0, 0.05);
        });
        fails('timeout', static function (): void {
            client()->waitForSms(888, 0.3, 0.05);
        });
        fails('order_not_found', static function (): void {
            client()->getSms(404);
        });
    },
    'minimal sms' => static function (): void {
        same(
            array('order_id' => 555, 'status' => 'received', 'code' => '1234', 'messages' => array(), 'can_request_another' => false, 'expires_at' => null),
            client()->getSms(555)
        );
    },
    'finish and repeat' => static function (): void {
        fails('finish_not_allowed', static function (): void {
            client()->finishOrder(605);
        });
        fails('repeat_not_available', static function (): void {
            client()->requestAnotherSms(606);
        });
        client()->requestAnotherSms(607);
    },
    'orders' => static function (): void {
        $orders = client()->listOrders(2);
        same(2, count($orders));
        same(array(123457, 'received', '482913', 27.26), array($orders[1]['order_id'], $orders[1]['status'], $orders[1]['code'], $orders[1]['price']));
        same(array('waiting', null), array($orders[0]['status'], $orders[0]['code']));
        $query = lastRequest()['query'];
        ksort($query);
        same(array('lang' => 'en', 'limit' => '2', 'offset' => '0'), $query);
        $rows = client()->listOrders();
        same(array('cancelled', null, null, 'Telegram'), array($rows[2]['status'], $rows[2]['price'], $rows[2]['expires_at'], $rows[2]['platform']));
    },
    'user agent and lang' => static function (): void {
        client('TESTKEY', array('user_agent' => 'my-app/2.0', 'lang' => 'tr'))->getBalance();
        $request = lastRequest();
        same('my-app/2.0 smsvar-php/' . Client::VERSION, $request['user_agent']);
        same('tr', $request['query']['lang']);
        invalidArgument(static function (): void {
            new Client('x', array('lang' => 'de'));
        });
        invalidArgument(static function (): void {
            new Client('x', array('timout' => 5));
        });
        invalidArgument(static function (): void {
            new Client('x', array('transport' => 'socket'));
        });
    },
    'network error' => static function (): void {
        $e = fails('network_error', static function (): void {
            client('SECRETKEY', array('base_url' => 'http://127.0.0.1:9/api/', 'max_retries' => 0, 'timeout' => 2))->getBalance();
        });
        same(false, strpos($e->getMessage(), 'SECRETKEY'), 'API key in message: ' . $e->getMessage());
    },
    'sandbox client' => static function (): void {
        $c = Client::sandbox(array('base_url' => 'http://127.0.0.1:9/api/', 'max_retries' => 0, 'timeout' => 2));
        $e = fails('network_error', static function () use ($c): void {
            $c->getBalance();
        });
        same(false, strpos($e->getMessage(), 'sandbox'));
    },
);

$failed = 0;
$passed = 0;
foreach (array('curl', 'stream') as $transport) {
    foreach ($tests as $name => $test) {
        try {
            $test();
            $passed++;
            echo "ok - [$transport] $name\n";
        } catch (Throwable $e) {
            $failed++;
            echo "not ok - [$transport] $name: " . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }
}
echo "\n$passed passed, $failed failed (PHP " . PHP_VERSION . ")\n";
exit($failed > 0 ? 1 : 0);
