<?php

/*
 * A purchase from the first click to the refund, over HTTP, against a shop with a database of its own
 * and a stand-in for Stripe. Needs nothing but "composer install":
 *
 *   php examples/purchase.php
 */

$shopPort = getenv('SHOP_PORT') ?: '8010';
$stripePort = getenv('STRIPE_PORT') ?: '8011';
$database = tempnam(sys_get_temp_dir(), 'shop');
chdir(dirname(__DIR__));

$environment = [
    'APP_ENV' => 'local', 'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'CACHE_STORE' => 'database', 'QUEUE_CONNECTION' => 'database',
    'STRIPE_URL' => "http://127.0.0.1:$stripePort", 'STRIPE_SECRET' => 'sk_test_example', 'STRIPE_WEBHOOK_SECRET' => 'whsec_example',
    'SHOP_CURRENCY' => 'USD', 'SHOP_SHIPPING_CENTS' => '500',
] + getenv();

$start = fn (string ...$command) => proc_open([PHP_BINARY, ...$command], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, env_vars: $environment);
$run = fn (string ...$command) => proc_close($start(...$command)) === 0 ?: exit('Failed: '.implode(' ', $command)."\n");

$run('artisan', 'migrate', '--seed', '--force');
$servers = [$start('-S', "127.0.0.1:$shopPort", 'public/index.php'), $start('-S', "127.0.0.1:$stripePort", 'examples/fake-stripe.php')];
register_shutdown_function(function () use ($servers, $database) {
    array_map(proc_terminate(...), $servers);
    array_map(unlink(...), glob("$database*"));
});
foreach ([$shopPort, $stripePort] as $port) {
    for ($try = 0; ! @fsockopen('127.0.0.1', (int) $port); $try++) {
        $try < 100 ? usleep(100_000) : exit("Nothing answers on port $port.\n");
    }
}

/** @return array{int, array} status and body */
function shop(string $method, string $path, array|string|null $body = null, array $headers = []): array
{
    $curl = curl_init("http://127.0.0.1:{$GLOBALS['shopPort']}/api/v1$path");
    curl_setopt_array($curl, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', ...$headers],
        CURLOPT_POSTFIELDS => is_array($body) ? json_encode($body) : (string) $body,
    ]);
    $answer = json_decode((string) curl_exec($curl), true) ?? [];

    return [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer];
}

function say(string $who, string $what): void
{
    printf("%-9s %s\n", $who, $what);
}

$money = fn (int $cents) => sprintf('%d.%02d USD', intdiv($cents, 100), $cents % 100);
$address = ['name' => 'Ann', 'line1' => '1 Main Street', 'city' => 'Bangkok', 'postal_code' => '10110', 'country' => 'TH'];

[, $lamp] = shop('GET', '/products/desk-lamp');
[, $cup] = shop('GET', '/products/clay-cup');
$lamp = $lamp['data']['variants'][0]['id'];

[, $cart] = shop('POST', '/cart/items', ['variant_id' => $lamp]);
$guest = "X-Cart-Token: {$cart['data']['cart_token']}";
[, $cart] = shop('POST', '/cart/items', ['variant_id' => $cup['data']['variants'][0]['id'], 'quantity' => 2], [$guest]);
say('Guest', 'puts the last lamp and two cups into the cart, '.$money($cart['data']['total_cents']).' with shipping');

[, $account] = shop('POST', '/register', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => 'long enough']);
$ann = "Authorization: Bearer {$account['token']}";
[, $cart] = shop('GET', '/cart?coupon=WELCOME10', headers: [$ann, $guest]);
say('Ann', 'registers, her cart is still there: '.$money($cart['data']['total_cents']).' with WELCOME10');

[$status, $order] = shop('POST', '/orders', [
    'expected_total_cents' => $cart['data']['total_cents'], 'coupon' => 'WELCOME10', 'shipping_address' => $address,
], [$ann]);
$order = $order['data'];
say('Ann', "orders: $status, {$order['number']} is {$order['status']}");

[, $account] = shop('POST', '/register', ['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'long enough']);
$bob = "Authorization: Bearer {$account['token']}";
[, $cart] = shop('POST', '/cart/items', ['variant_id' => $lamp], [$bob]);
[$status, $answer] = shop('POST', '/orders', ['expected_total_cents' => $cart['data']['total_cents'], 'shipping_address' => $address], [$bob]);
say('Bob', "wants the lamp too: $status {$answer['code']}");

[$status, $payment] = shop('POST', '/payments/stripe/intent', ['order_id' => $order['id']], [$ann]);
say('Ann', "pays: $status, her browser gets {$payment['data']['client_secret']}");

// What Stripe would send when the card has been charged.
$event = json_encode(['type' => 'payment_intent.succeeded', 'data' => ['object' => [
    'id' => substr($payment['data']['client_secret'], 0, -strlen('_secret')), 'object' => 'payment_intent', 'status' => 'succeeded',
    'amount' => $order['total_cents'], 'currency' => 'usd', 'metadata' => ['reference' => $order['number'].'-1'],
]]]);
$time = time();
$sign = fn (string $key) => ["Stripe-Signature: t=$time,v1=".hash_hmac('sha256', "$time.$event", $key)];

[$status] = shop('POST', '/webhooks/stripe', $event, $sign('guessed'));
[, $now] = shop('GET', "/orders/{$order['id']}", headers: [$ann]);
say('Somebody', "forges the webhook: $status, the order is {$now['data']['status']}");
[$status] = shop('POST', '/webhooks/stripe', $event, $sign('whsec_example'));
[, $now] = shop('GET', "/orders/{$order['id']}", headers: [$ann]);
say('Stripe', "sends the webhook: $status, the order is {$now['data']['status']}");

shop('POST', "/orders/{$order['id']}/cancel", headers: [$ann]);
$run('artisan', 'queue:work', '--stop-when-empty');
[, $now] = shop('GET', "/orders/{$order['id']}", headers: [$ann]);
say('Ann', "changes her mind: the order is {$now['data']['status']}");

[$status, $answer] = shop('POST', '/orders', ['expected_total_cents' => $cart['data']['total_cents'], 'shipping_address' => $address], [$bob]);
say('Bob', "tries again: $status, {$answer['data']['number']} is {$answer['data']['status']}");
