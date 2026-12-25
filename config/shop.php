<?php

return [

    // One currency for the whole shop. All amounts are integers in its smallest unit: 1999 is 19.99 USD.
    'currency' => strtoupper(env('SHOP_CURRENCY', 'USD')),

    'shipping_cents' => (int) env('SHOP_SHIPPING_CENTS', 500),
    'free_shipping_from_cents' => is_numeric($from = env('SHOP_FREE_SHIPPING_FROM_CENTS')) ? (int) $from : null,

    // How long an order keeps its goods without being paid.
    'reserve_minutes' => (int) env('SHOP_RESERVE_MINUTES', 30),

    'guest_cart_days' => 30,

    'stripe' => [
        'url' => env('STRIPE_URL', 'https://api.stripe.com'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
    ],

    'omise' => [
        'url' => env('OMISE_URL', 'https://api.omise.co'),
        'secret' => env('OMISE_SECRET'),
        'webhook_secret' => env('OMISE_WEBHOOK_SECRET'),
        // Where the bank sends the customer after 3-D Secure. {order} becomes the id of the order.
        'return_uri' => env('OMISE_RETURN_URI', 'http://localhost:3000/orders/{order}'),
    ],

];
