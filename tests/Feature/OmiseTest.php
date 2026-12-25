<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function payWithOmise($order, string $token = 'tokn_1')
{
    return test()->postJson('/api/v1/payments/omise/charge', ['order_id' => $order->id, 'token' => $token]);
}

test('a card without 3-D Secure pays at once', function () {
    $order = order(customer());
    Http::fake(['https://api.omise.co/charges' => Http::response(charge($order, 'successful'))]);

    payWithOmise($order)->assertOk()->assertExactJson(['data' => ['status' => 'captured', 'amount_cents' => 1500, 'currency' => 'USD']]);

    Http::assertSent(fn (Request $request) => $request['amount'] === 1500
        && $request['card'] === 'tokn_1'
        && $request['ref_id'] === "$order->number-1"
        && $request['return_uri'] === "http://localhost:3000/orders/$order->id"
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('skey_test_fake:')));
    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

test('with 3-D Secure the bank comes first and the webhook decides', function () {
    $order = order(customer());
    Http::fake(['*/charges' => Http::response(charge($order, 'pending'))]);

    payWithOmise($order)->assertOk()->assertJsonPath('data.status', 'pending')->assertJsonPath('data.authorize_uri', 'https://bank.example/3ds');
    expect($order->fresh()->status)->toBe(OrderStatus::Pending);

    omiseSays('charge.complete', charge($order, 'successful'), 'forged')->assertBadRequest();
    expect($order->fresh()->status)->toBe(OrderStatus::Pending);

    omiseSays('charge.complete', charge($order, 'successful'))->assertOk();
    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
    omiseSays('refund.create', ['object' => 'refund'])->assertOk();
});

test('who leaves the page of the bank can use another card, and pays once', function () {
    $order = order(customer());
    Http::fake([
        '*/charges/chrg_1' => Http::response(charge($order, 'successful')),
        '*/charges/chrg_1/refunds' => Http::response(['object' => 'refund']),
        '*/charges' => Http::sequence()
            ->push(charge($order, 'pending'))
            ->push(charge($order, 'successful', ['id' => 'chrg_2', 'metadata' => ['reference' => "$order->number-2"]])),
    ]);
    payWithOmise($order)->assertJsonPath('data.status', 'pending');
    payWithOmise($order, 'tokn_2')->assertJsonPath('data.status', 'captured');

    // The forgotten tab with the first card.
    omiseSays('charge.complete', charge($order, 'successful', ['metadata' => ['reference' => "$order->number-1"]]))->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Payment::orderBy('id')->pluck('status')->all())->toBe([PaymentStatus::Refunded, PaymentStatus::Captured]);
});

test('after a declined card the next one is a new charge', function () {
    $order = order(customer());
    Http::fakeSequence()
        ->push(charge($order, 'failed'))
        ->push(['code' => 'used_token', 'message' => 'token was already used'], 400)
        ->push(charge($order, 'successful', ['id' => 'chrg_3', 'metadata' => ['reference' => "$order->number-3"]]));

    payWithOmise($order)->assertStatus(402)->assertJsonPath('message', 'insufficient funds in the account');
    payWithOmise($order)->assertStatus(402)->assertJsonPath('message', 'token was already used');
    payWithOmise($order, 'tokn_2')->assertOk();

    expect(Payment::orderBy('id')->pluck('status')->all())->toBe([PaymentStatus::Failed, PaymentStatus::Failed, PaymentStatus::Captured]);

    // "created" arrives after "failed"
    omiseSays('charge.create', charge($order, 'pending', ['metadata' => ['reference' => "$order->number-1"]]))->assertOk();
    expect(Payment::first()->status)->toBe(PaymentStatus::Failed);
});

test('if the answer is lost, the charge is searched before the card is charged again', function () {
    $order = order(customer());
    Http::fake(['*/charges' => fn () => throw new ConnectionException('timeout')]);
    payWithOmise($order)->assertStatus(502);

    Http::swap(new Factory);
    Http::fake(['*/charges?*' => Http::response(['data' => [
        charge($order, 'successful', ['id' => 'chrg_x', 'metadata' => []]),
        charge($order, 'successful'),
    ]])]);
    payWithOmise($order)->assertOk()->assertJsonPath('data.status', 'captured');

    Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    // The clocks of two companies differ, so the search begins a little earlier.
    Http::assertSent(fn (Request $request) => $request['from'] === Payment::sole()->created_at->subMinute()->format('Y-m-d\TH:i:s\Z'));
    expect(Payment::sole()->charge_id)->toBe('chrg_1');
});

test('a second try keeps the reference, and its refusal does not close the first', function () {
    $order = order(customer());
    Http::fake(['*/charges' => fn () => throw new ConnectionException('timeout')]);
    payWithOmise($order)->assertStatus(502);

    Http::swap(new Factory);
    Http::fake([
        '*/charges?*' => Http::response(['data' => []]),
        '*/charges' => Http::response(['message' => 'token was already used'], 400),
    ]);
    payWithOmise($order)->assertStatus(402);
    Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['ref_id'] === "$order->number-1");
    expect(Payment::sole()->status)->toBe(PaymentStatus::Pending);

    omiseSays('charge.create', charge($order, 'successful'))->assertOk();
    expect($order->fresh()->status)->toBe(OrderStatus::Paid);
});

test('an order paid with both gateways is paid once', function () {
    $order = order(customer());
    Http::fake([
        '*/payment_intents' => Http::response(intent($order, 'requires_payment_method')),
        '*/charges' => Http::response(charge($order, 'successful', ['metadata' => ['reference' => "$order->number-2"]])),
        '*/refunds' => Http::response(['id' => 're_1']),
    ]);
    $this->postJson('/api/v1/payments/stripe/intent', ['order_id' => $order->id])->assertOk();
    $intent = intent($order, 'succeeded');
    payWithOmise($order)->assertOk();

    stripeSays('payment_intent.succeeded', $intent)->assertOk();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and(Payment::where('gateway', 'stripe')->sole()->status)->toBe(PaymentStatus::Refunded)
        ->and(Payment::where('gateway', 'omise')->sole()->status)->toBe(PaymentStatus::Captured);
});

test('a refund that has been made is not made twice', function (int $refunded, int $requests) {
    $order = order(customer());
    Http::fake([
        '*/charges' => Http::response(charge($order, 'successful')),
        '*/charges/chrg_1' => Http::response(charge($order, 'successful', ['refunded_amount' => $refunded])),
        '*/charges/chrg_1/refunds' => Http::response(['object' => 'refund']),
    ]);
    payWithOmise($order)->assertOk();
    $this->postJson("/api/v1/orders/$order->id/cancel")->assertOk();

    expect(Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/refunds')))->toHaveCount($requests);
    expect($order->fresh()->status)->toBe(OrderStatus::Refunded);
})->with([[0, 1], [1500, 0]]);
