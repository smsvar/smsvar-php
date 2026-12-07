<?php

// Buy a WhatsApp number, wait for the code and close the order.
//
//     SMSVAR_API_KEY=sandbox php examples/quickstart.php
//
// With the key "sandbox" nothing is charged: the number is fictional and a code arrives after about 15 seconds.

require __DIR__ . '/../autoload.php';   // with Composer: require 'vendor/autoload.php';

use Smsvar\Client;
use Smsvar\SmsvarException;

$client = new Client(getenv('SMSVAR_API_KEY') ?: 'sandbox', array('user_agent' => 'quickstart/1.0'));

$whatsapp = null;
foreach ($client->listPlatforms() as $platform) {
    if (strtolower($platform['name']) === 'whatsapp') {
        $whatsapp = $platform;
    }
}
$offers = array_filter($client->listCountries($whatsapp['id']), function (array $o): bool {
    return $o['stock'] > 0;
});
usort($offers, function (array $a, array $b): int {
    return array($a['recommended'] ?? 99, $a['price']) <=> array($b['recommended'] ?? 99, $b['price']);
});
$offer = $offers[0];
printf("Buying %s for at most %.2f TRY\n", $offer['country'], $offer['price']);

try {
    $order = $client->buyNumber($offer['service_id'], $offer['price']);
} catch (SmsvarException $e) {
    if ($e->getErrorCode() === 'price_changed') {
        exit(sprintf("The price is now %.2f TRY; run again to accept it.\n", $e->getNewPrice()));
    }
    exit($e->getErrorCode() . ': ' . $e->getMessage() . "\n");
}

printf("Number: +%s (order %d)\n", $order['phone_number'], $order['order_id']);
try {
    $sms = $client->waitForSms($order['order_id'], 300);
    echo 'Code: ', $sms['code'], "\n";
    $client->finishOrder($order['order_id']);
} catch (SmsvarException $e) {
    if ($e->getErrorCode() === 'timeout') {
        $client->cancelOrder($order['order_id']);   // allowed 2-10 minutes after purchase; the price goes back to the balance
        echo "No SMS in 5 minutes, the order was cancelled.\n";
    } else {
        echo $e->getErrorCode(), ': ', $e->getMessage(), "\n";
    }
}
