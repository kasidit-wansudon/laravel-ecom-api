<?php

// As much of the Stripe API as purchase.php needs: php -S 127.0.0.1:8011 examples/fake-stripe.php

header('Content-Type: application/json');

echo json_encode(match ($_SERVER['REQUEST_URI']) {
    '/v1/payment_intents' => [
        'id' => $id = 'pi_'.substr(md5($_SERVER['HTTP_IDEMPOTENCY_KEY']), 0, 12),
        'object' => 'payment_intent',
        'amount' => (int) $_POST['amount'],
        'currency' => $_POST['currency'],
        'status' => 'requires_payment_method',
        'client_secret' => $id.'_secret',
        'metadata' => $_POST['metadata'],
    ],
    '/v1/refunds' => ['id' => 're_1', 'object' => 'refund', 'payment_intent' => $_POST['payment_intent']],
});
