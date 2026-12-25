<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseMigrations::class);

/**
 * Starts one process per actor, lets all of them get ready and sends them off together.
 *
 * @param  list<list<string|int>>  $actors  arguments of actor.php
 * @return array<string, int> how often each answer was given
 */
function race(array $actors): array
{
    $processes = array_map(function (array $arguments) {
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/actor.php', ...array_map(strval(...), $arguments)],
            [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            env_vars: ['QUEUE_CONNECTION' => 'database'] + getenv(), // refunds are only written down
        );

        return [$process, ...$pipes];
    }, $actors);

    foreach ($processes as [, , $out]) {
        if (fgets($out) !== "ready\n") {
            throw new RuntimeException('An actor did not start: '.stream_get_contents($out));
        }
    }
    foreach ($processes as [, $in]) {
        fwrite($in, "go\n");
    }

    $answers = array_map(function (array $process) {
        $answer = stream_get_contents($process[2]);
        proc_close($process[0]);

        return $answer;
    }, $processes);
    $count = array_count_values($answers);
    ksort($count);

    return $count;
}

test('ten customers, four pieces', function () {
    $lamp = variant(stock: 4);
    $buyers = User::factory(10)->create()->each(fn (User $user) => fillCart($user, [$lamp->id => 1]));

    expect(race($buyers->map(fn (User $user) => ['buy', $user->id, 1500])->all()))->toBe(['ok' => 4, 'out_of_stock' => 6]);
    expect(stock($lamp))->toBe(0)->and(Order::count())->toBe(4);
});

test('two goods in opposite order block nobody', function () {
    [$cup, $lamp] = [variant(stock: 5), variant(stock: 5)];
    $buyers = User::factory(8)->create()->each(fn (User $user, int $i) => $i % 2
        ? fillCart($user, [$cup->id => 1, $lamp->id => 1])
        : fillCart($user, [$lamp->id => 1, $cup->id => 1]));

    expect(race($buyers->map(fn (User $user) => ['buy', $user->id, 2500])->all()))->toBe(['ok' => 5, 'out_of_stock' => 3]);
    expect([stock($cup), stock($lamp)])->toBe([0, 0]);
});

test('a double click buys once', function () {
    $user = User::factory()->create();
    fillCart($user, [variant()->id => 1]);

    expect(race(array_fill(0, 4, ['buy', $user->id, 1500])))->toBe(['cart_empty' => 3, 'ok' => 1]);
    expect(Order::count())->toBe(1);
});

test('the last use of a coupon', function () {
    Coupon::factory()->create(['code' => 'TEN', 'max_uses' => 2]);
    // Everybody wants something else, so only the coupon is contested.
    $buyers = User::factory(6)->create()->each(fn (User $user) => fillCart($user, [variant()->id => 1]));

    expect(race($buyers->map(fn (User $user) => ['buy', $user->id, 1400, 'TEN'])->all()))->toBe(['coupon_used_up' => 4, 'ok' => 2]);
    expect(Coupon::sole()->uses)->toBe(2)->and((int) Variant::sum('stock_qty'))->toBe(58);
});

test('cancelled and paid at the same moment, whoever is first', function () {
    foreach (range(1, 3) as $round) {
        $cup = variant(stock: 1);
        $order = order(User::factory()->create(), $cup);
        $payment = $order->payments()->create([
            'gateway' => 'stripe', 'reference' => "$order->number-1", 'status' => PaymentStatus::Pending,
            'amount_cents' => 1500, 'currency' => 'USD',
        ]);

        expect(race([['cancel', $order->id], ['captured', $payment->id], ['captured', $payment->id], ['cancel', $order->id]]))
            ->toBe(['ok' => 3, 'order_not_cancellable' => 1]);

        // The goods are back exactly once and the money is on its way back exactly once.
        expect(stock($cup))->toBe(1)
            ->and($order->fresh()->status)->toBe(OrderStatus::Cancelled)
            ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunding)
            ->and(DB::table('jobs')->count())->toBe($round);
    }
});

test('no click on "add" gets lost', function () {
    $user = User::factory()->create();
    $cup = variant();

    expect(race(array_fill(0, 6, ['add', $user->id, $cup->id])))->toBe(['ok' => 6]);
    expect(Cart::sole()->items()->sole()->quantity)->toBe(6);
});

test('a crowd of new guests, everybody gets a cart', function () {
    $cup = variant();

    expect(race(array_fill(0, 10, ['guests', 20, $cup->id])))->toBe(['ok' => 10]);
    expect(Cart::count())->toBe(200);
});

test('one address is registered once, and the others get an answer', function () {
    $answers = race(array_fill(0, 6, ['register', 0, 'ann@example.com']));

    expect($answers[201])->toBe(1)->and(array_diff(array_keys($answers), [201, 409, 422]))->toBe([]);
    expect(User::count())->toBe(1);
});

test('two tabs bring the cart of the guest along once', function () {
    $user = User::factory()->create();
    $cup = variant();
    $token = $this->postJson('/api/v1/cart/items', ['variant_id' => $cup->id, 'quantity' => 2])->json('data.cart_token');

    expect(race(array_fill(0, 4, ['merge', $user->id, $token])))->toBe(['ok' => 4]);
    expect(Cart::sole()->items()->sole()->quantity)->toBe(2);
});
