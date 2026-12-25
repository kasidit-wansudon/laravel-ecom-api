<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\RefundPayment;
use App\Models\Payment;
use App\Models\User;
use App\Models\Variant;
use App\Payments\GatewayUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Stripe\Webhook;

function payWithStripe($order)
{
    return test()->postJson('/api/v1/payments/stripe/intent', ['order_id' => $order->id]);
}

/** An unpaid order with an intent that waits for the customer. */
function orderWithIntent()
{
    $order = order(customer());
    Http::fake(['*/payment_intents' => Http::response(intent($order, 'requires_payment_method')), '*/refunds' => Http::response(['id' => 're_1'])]);
    payWithStripe($order)->assertOk();

    return $order;
}

test('the browser gets a secret and the webhook makes the order paid', function () {
    $order = order(customer());
    Http::fake(['https://api.stripe.com/v1/payment_intents' => Http::response(intent($order, 'requires_payment_method'))]);

    payWithStripe($order)->assertOk()->assertExactJson(['data' => [
        'status' => 'pending', 'amount_cents' => 1500, 'currency' => 'USD', 'client_secret' => 'pi_1_secret_x',
    ]]);
    Http::assertSent(fn (Request $request) => $request['amount'] == 1500
        && $request['currency'] === 'usd'
        && $request->hasHeader('Idempotency-Key', "$order->number-1")
        && $request->hasHeader('Authorization', 'Bearer sk_test_fake'));

    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'))->assertOk();
    $this->getJson("/api/v1/orders/$order->id")
        ->assertJsonPath('data.status', 'paid')
        ->assertJsonPath('data.payments.0.status', 'captured');

    payWithStripe($order)->assertConflict()->assertJsonPath('code', 'order_not_payable');
});

test('asking twice gives the same intent', function () {
    $order = orderWithIntent();
    Http::fake(['*/payment_intents/pi_1' => Http::response(intent($order, 'requires_payment_method'))]);

    payWithStripe($order)->assertOk()->assertJsonPath('data.client_secret', 'pi_1_secret_x');
    expect(Payment::count())->toBe(1);
});

test('a lost answer is asked for again under the same key', function () {
    $order = order(customer());
    $keys = [];
    Http::fake(function (Request $request) use (&$keys, $order) {
        $keys[] = $request->header('Idempotency-Key')[0];

        return count($keys) === 1 ? throw new ConnectionException('timeout') : Http::response(intent($order, 'requires_payment_method'));
    });

    payWithStripe($order)->assertStatus(502)->assertJsonPath('code', 'gateway_unavailable');
    payWithStripe($order)->assertOk();

    expect($keys)->toBe(["$order->number-1", "$order->number-1"])->and(Payment::count())->toBe(1);
});

test('one payment of an order at a time', function () {
    $order = order(customer());
    Cache::lock("pay:$order->id", 60)->get();

    payWithStripe($order)->assertConflict()->assertJsonPath('code', 'payment_in_progress');
});

test('a declined card leaves the intent open for another one', function () {
    $order = orderWithIntent();

    stripeSays('payment_intent.payment_failed', intent($order, 'requires_payment_method', ['last_payment_error' => ['message' => 'Your card was declined.']]))->assertOk();
    expect(Payment::sole())->status->toBe(PaymentStatus::Pending)->failure->toBe('Your card was declined.');

    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'));
    expect($order->fresh()->status)->toBe(OrderStatus::Paid)->and(Payment::sole()->failure)->toBeNull();
});

test('repeated and late news change nothing', function () {
    $order = orderWithIntent();
    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'))->assertOk();
    $order->fresh()->update(['status' => OrderStatus::Shipped]);

    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'))->assertOk();
    stripeSays('payment_intent.processing', intent($order, 'processing'))->assertOk();
    stripeSays('payment_intent.canceled', intent($order, 'canceled'))->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Shipped)->and(Payment::sole()->status)->toBe(PaymentStatus::Captured);
});

test('a charge that does not fit is not booked', function (array $wrong) {
    $order = orderWithIntent();

    stripeSays('payment_intent.succeeded', intent($order, 'succeeded', $wrong))->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
})->with([
    'amount' => [['amount' => 15]],
    'currency' => [['currency' => 'thb']],
    'another intent' => [['id' => 'pi_2']],
    'unknown reference' => [['metadata' => ['reference' => 'O-OTHER-1']]],
    'no reference' => [['metadata' => []]],
]);

test('events about other things are accepted and ignored', function () {
    stripeSays('charge.updated', ['id' => 'ch_1'])->assertOk();
});

test('only Stripe can say that an order is paid', function () {
    $order = orderWithIntent();
    $paid = intent($order, 'succeeded');

    stripeSays('payment_intent.succeeded', $paid, key: 'whsec_other')->assertBadRequest();
    stripeSays('payment_intent.succeeded', $paid, now()->timestamp - 301)->assertBadRequest();
    stripeSays('payment_intent.succeeded', $paid, now()->timestamp + 301)->assertBadRequest();
    $this->postJson('/api/v1/webhooks/stripe', ['type' => 'payment_intent.succeeded', 'data' => ['object' => $paid]])->assertBadRequest();

    config(['shop.stripe.webhook_secret' => null]); // a forgotten setting must not open the door
    stripeSays('payment_intent.succeeded', $paid, key: '')->assertBadRequest();

    expect($order->fresh()->status)->toBe(OrderStatus::Pending);
});

test('our reading of the signature is the one of the official library', function () {
    $body = '{"type":"x"}';
    $time = time();
    $header = "t=$time,v1=".str_repeat('0', 64).',v1='.hash_hmac('sha256', "$time.$body", 'whsec_fake').',v0=1';

    expect(Webhook::constructEvent($body, $header, 'whsec_fake')->type)->toBe('x');
    $this->call('POST', '/api/v1/webhooks/stripe', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => $header], content: $body)->assertOk();
});

test('cancelling a paid order returns the money and the goods', function () {
    $order = orderWithIntent();
    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'));

    $this->postJson("/api/v1/orders/$order->id/cancel")->assertOk();

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/v1/refunds')
        && $request['payment_intent'] === 'pi_1' && $request->hasHeader('Idempotency-Key', "refund-$order->number-1"));
    expect($order->fresh()->status)->toBe(OrderStatus::Refunded)
        ->and(Payment::sole()->status)->toBe(PaymentStatus::Refunded)
        ->and(Variant::sole()->stock_qty)->toBe(10);
});

test('money that arrives after the cancellation goes back', function () {
    $order = orderWithIntent();
    $this->postJson("/api/v1/orders/$order->id/cancel")->assertOk();

    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'))->assertOk();

    expect(Payment::sole()->status)->toBe(PaymentStatus::Refunded)
        ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled)
        ->and(Variant::sole()->stock_qty)->toBe(10);
});

test('a refund that fails is tried again, and one that was made already is fine', function () {
    Queue::fake();
    $order = orderWithIntent();
    stripeSays('payment_intent.succeeded', intent($order, 'succeeded'));
    $this->postJson("/api/v1/orders/$order->id/cancel")->assertOk();
    $job = Queue::pushed(RefundPayment::class)->sole();

    Http::swap(new Factory);
    Http::fakeSequence()->push([], 500)->push(['error' => ['code' => 'charge_already_refunded']], 400);
    expect(fn () => app()->call([$job, 'handle']))->toThrow(GatewayUnavailable::class);
    expect(Payment::sole()->status)->toBe(PaymentStatus::Refunding);

    app()->call([$job, 'handle']);
    expect(Payment::sole()->status)->toBe(PaymentStatus::Refunded);
    app()->call([$job, 'handle']);
    Http::assertSentCount(2);
});

test('a gateway without a key is switched off', function () {
    config(['shop.stripe.secret' => null]);

    payWithStripe(order(customer()))->assertStatus(503)->assertJsonPath('code', 'gateway_off');
    expect(User::count())->toBe(1);
});

describe('orders that nobody pays', function () {
    test('expire and put their goods back', function () {
        $order = order(customer());
        $this->travel(29)->minutes();
        $this->artisan('orders:expire')->expectsOutputToContain('0 unpaid');
        $this->travel(2)->minutes();
        payWithStripe($order)->assertConflict();
        $this->artisan('orders:expire')->expectsOutputToContain('1 unpaid');

        expect($order->fresh()->status)->toBe(OrderStatus::Cancelled)->and(Variant::sole()->stock_qty)->toBe(10);
    });

    test('are looked up at the gateway first, because a webhook can get lost', function () {
        $order = orderWithIntent();
        Http::fake(['*/payment_intents/pi_1' => Http::response(intent($order, 'succeeded'))]);
        $this->travel(31)->minutes();

        $this->artisan('orders:expire')->expectsOutputToContain('0 unpaid');

        expect($order->fresh()->status)->toBe(OrderStatus::Paid);
    });

    test('stay reserved while the gateway does not answer', function () {
        $order = orderWithIntent();
        Http::fake(['*/payment_intents/pi_1' => Http::response(status: 500)]);
        $this->travel(31)->minutes();

        $this->artisan('orders:expire')->expectsOutputToContain('0 unpaid');

        expect($order->fresh()->status)->toBe(OrderStatus::Pending)->and(Variant::sole()->stock_qty)->toBe(9);
    });

    test('money for a cancelled order is found without a webhook', function () {
        $order = orderWithIntent();
        $this->postJson("/api/v1/orders/$order->id/cancel")->assertOk();
        Http::fake(['*/payment_intents/pi_1' => Http::response(intent($order, 'succeeded'))]);
        $this->travel(2)->hours();

        $this->artisan('payments:sync');

        expect(Payment::sole()->status)->toBe(PaymentStatus::Refunded);
    });
});
