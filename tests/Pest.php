<?php

use App\Models\Cart;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use App\Shop\Carts;
use App\Shop\Checkout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// A file and not ":memory:", because the processes of tests/Race have to share it.
array_map(unlink(...), glob(__DIR__.'/../database/testing.sqlite*'));
touch(__DIR__.'/../database/testing.sqlite');

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

const ADDRESS = ['name' => 'Ann', 'line1' => '1 Main Street', 'city' => 'Bangkok', 'postal_code' => '10110', 'country' => 'TH'];

/** A product with one variant. */
function variant(int $price = 1000, int $stock = 10, array $more = []): Variant
{
    return Variant::factory()->create(['price_cents' => $price, 'stock_qty' => $stock] + $more);
}

function customer(): User
{
    return Sanctum::actingAs(User::factory()->create());
}

/** @param array<int, int> $goods quantity by variant id */
function fillCart(User $user, array $goods): Cart
{
    $cart = Cart::firstOrCreate(['user_id' => $user->id]);
    foreach ($goods as $id => $quantity) {
        app(Carts::class)->put($cart, $id, $quantity);
    }

    return $cart;
}

/** An unpaid order for one piece: 10.00 and 5.00 for shipping. */
function order(User $user, ?Variant $variant = null): Order
{
    $variant ??= variant();
    fillCart($user, [$variant->id => 1]);

    return app(Checkout::class)->place($user, ADDRESS, $variant->price_cents + 500);
}

function stock(Variant $variant): int
{
    return Variant::find($variant->id)->stock_qty;
}

/** A PaymentIntent as Stripe describes it, for the last payment. */
function intent(Order $order, string $status, array $more = []): array
{
    $payment = $order->payments()->reorder()->latest('id')->first();

    return $more + [
        'id' => 'pi_1',
        'object' => 'payment_intent',
        'amount' => $payment->amount_cents ?? $order->total_cents,
        'currency' => 'usd',
        'status' => $status,
        'client_secret' => 'pi_1_secret_x',
        'metadata' => ['reference' => $payment->reference ?? "$order->number-1"],
    ];
}

function stripeSays(string $type, array $object, ?int $time = null, string $key = 'whsec_fake')
{
    $body = json_encode(['id' => 'evt_1', 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
    $time ??= now()->timestamp;

    return test()->call('POST', '/api/v1/webhooks/stripe', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t=$time,v1=".hash_hmac('sha256', "$time.$body", $key).',v0=ignored',
    ], content: $body);
}

/** A charge as Omise describes it, for the last payment. */
function charge(Order $order, string $status, array $more = []): array
{
    $payment = $order->payments()->reorder()->latest('id')->first();

    return $more + [
        'object' => 'charge',
        'id' => 'chrg_1',
        'amount' => $order->total_cents,
        'currency' => 'usd',
        'status' => $status,
        'failure_message' => $status === 'failed' ? 'insufficient funds in the account' : null,
        'authorize_uri' => 'https://bank.example/3ds',
        'refunded_amount' => 0,
        'metadata' => ['reference' => $payment->reference ?? "$order->number-1"],
    ];
}

function omiseSays(string $key, array $charge, ?string $signature = null)
{
    $body = json_encode(['object' => 'event', 'key' => $key, 'data' => $charge]);
    $time = now()->timestamp;

    return test()->call('POST', '/api/v1/webhooks/omise', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_OMISE_SIGNATURE_TIMESTAMP' => (string) $time,
        'HTTP_OMISE_SIGNATURE' => $signature ?? str_repeat('0', 64).','.hash_hmac('sha256', "$time.$body", 'omise-fake'),
    ], content: $body);
}
