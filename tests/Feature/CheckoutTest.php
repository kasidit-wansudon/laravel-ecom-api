<?php

use App\Enums\OrderStatus;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use App\Shop\ShopException;
use Laravel\Sanctum\Sanctum;

function checkout(int $total, array $more = [])
{
    return test()->postJson('/api/v1/orders', $more + ['expected_total_cents' => $total, 'shipping_address' => ADDRESS]);
}

test('the cart becomes an order and the goods are reserved', function () {
    [$cup, $lamp] = [variant(1250, 5), variant(8900, 1, ['options' => ['color' => 'red']])];
    fillCart(customer(), [$cup->id => 2, $lamp->id => 1]);

    $id = checkout(2 * 1250 + 8900 + 500)->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.total_cents', 11900)
        ->assertJsonPath('data.items.1.options.color', 'red')
        ->json('data.id');

    expect(stock($cup))->toBe(3)->and(stock($lamp))->toBe(0);
    $this->getJson('/api/v1/cart')->assertJsonPath('data.items', []);

    // The order remembers what was bought, whatever happens to the product.
    $lamp->update(['price_cents' => 1]);
    $lamp->product->delete();
    $this->getJson("/api/v1/orders/$id")->assertOk()->assertJsonPath('data.items.1.unit_price_cents', 8900);

    checkout(500)->assertConflict()->assertJsonPath('code', 'cart_empty');
});

test('if one thing is missing nothing is reserved', function () {
    [$cup, $lamp] = [variant(stock: 5), variant(stock: 1)];
    fillCart(customer(), [$cup->id => 2, $lamp->id => 2]);

    checkout(4500)->assertConflict()->assertJson([
        'code' => 'out_of_stock', 'sku' => $lamp->sku, 'requested' => 2, 'available' => 1,
    ]);

    expect(stock($cup))->toBe(5)->and(Order::count())->toBe(0);
    $this->getJson('/api/v1/cart')->assertJsonCount(2, 'data.items');
});

test('nobody pays a total he has not seen', function () {
    $cup = variant(1000);
    fillCart(customer(), [$cup->id => 1]);
    $cup->update(['price_cents' => 1100]);

    checkout(1500)->assertConflict()->assertJsonPath('code', 'total_changed')->assertJsonPath('quote.total_cents', 1600);
    expect(stock($cup))->toBe(10);
    checkout(1700)->assertConflict()->assertJsonPath('code', 'total_changed'); // a price that fell is news as well
    checkout(1600)->assertCreated();
});

test('a product that was taken off the shelves cannot be ordered', function () {
    $cup = variant();
    fillCart(customer(), [$cup->id => 1]);
    $cup->product->update(['is_active' => false]);

    checkout(1500)->assertConflict()->assertJsonPath('code', 'not_for_sale');
    expect(stock($cup))->toBe(10);
});

test('orders of others do not exist', function () {
    $order = order(User::factory()->create());
    customer();

    $this->getJson("/api/v1/orders/$order->id")->assertNotFound();
    $this->postJson("/api/v1/orders/$order->id/cancel")->assertNotFound();
    $this->postJson('/api/v1/payments/stripe/intent', ['order_id' => $order->id])->assertNotFound();
    $this->getJson('/api/v1/orders')->assertJsonPath('data', []);
});

test('cancelling puts everything back, once', function () {
    $user = customer();
    $cup = variant(stock: 3);
    $coupon = Coupon::factory()->create(['code' => 'TEN', 'max_uses' => 1]);
    fillCart($user, [$cup->id => 3]);
    $id = checkout(3200, ['coupon' => 'ten'])->assertCreated()->json('data.id');
    expect($coupon->fresh()->uses)->toBe(1);

    $this->postJson("/api/v1/orders/$id/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    $this->postJson("/api/v1/orders/$id/cancel")->assertConflict();

    expect(stock($cup))->toBe(3)->and($coupon->fresh()->uses)->toBe(0);
});

test('an order goes its way and no other', function () {
    $order = order(User::factory()->create());
    Sanctum::actingAs(User::factory()->admin()->create());
    $move = fn (string $status) => $this->postJson("/api/v1/admin/orders/$order->id/status", ['status' => $status]);

    $move('shipped')->assertConflict();   // not paid
    $move('paid')->assertUnprocessable(); // only a gateway can say that
    $order->update(['status' => OrderStatus::Paid]);
    $move('shipped')->assertConflict();
    $move('processing')->assertOk();
    $move('shipped')->assertOk();
    $move('cancelled')->assertConflict();
    $move('delivered')->assertOk()->assertJsonPath('data.status', 'delivered');
    $move('processing')->assertConflict();
    $this->getJson('/api/v1/admin/orders?status=delivered')->assertJsonCount(1, 'data');
});

test('a customer cannot cancel what is being packed, the shop can', function () {
    $order = order(customer());
    $order->update(['status' => OrderStatus::Processing]);

    $this->postJson("/api/v1/orders/$order->id/cancel")->assertConflict();
    Sanctum::actingAs(User::factory()->admin()->create());
    $this->postJson("/api/v1/admin/orders/$order->id/status", ['status' => 'cancelled'])->assertOk();
    expect(Variant::sole()->stock_qty)->toBe(10);
});

describe('coupons', function () {
    test('percent and amount are whole cents and never more than the goods', function (array $coupon, int $price, int $discount) {
        Coupon::factory()->create(['code' => 'X'] + $coupon);
        fillCart(customer(), [variant($price)->id => 1]);

        $this->getJson('/api/v1/cart?coupon=x')->assertOk()
            ->assertJsonPath('data.discount_cents', $discount)
            ->assertJsonPath('data.total_cents', $price - $discount + 500);
    })->with([
        '15 % of 9.99 is 1.4985' => [['percent' => 15], 999, 149],
        '33 % of 0.01' => [['percent' => 33], 1, 0],
        '29 % of 1.00, which is 28.999999999999996 as a float' => [['percent' => 29], 100, 29],
        'everything' => [['percent' => 100], 1999, 1999],
        'exactly the minimum' => [['percent' => 10, 'min_subtotal_cents' => 1000], 1000, 100],
        'an amount' => [['percent' => null, 'amount_cents' => 300], 1000, 300],
        'an amount above the price' => [['percent' => null, 'amount_cents' => 3000], 1000, 1000],
    ]);

    test('refusals', function (array $coupon, string $code) {
        Coupon::factory()->create($coupon + ['code' => 'X']);
        fillCart(customer(), [variant(1000)->id => 1]);

        $this->getJson('/api/v1/cart?coupon=X')->assertUnprocessable()->assertJsonPath('code', $code);
        checkout(1400, ['coupon' => 'X'])->assertUnprocessable()->assertJsonPath('code', $code);
        expect(Variant::sole()->stock_qty)->toBe(10);
    })->with([
        [['code' => 'OTHER'], 'coupon_unknown'],
        [['starts_at' => '2099-01-01'], 'coupon_not_yet_valid'],
        [['ends_at' => '2020-01-01'], 'coupon_expired'],
        [['min_subtotal_cents' => 1001], 'coupon_minimum'],
        [['max_uses' => 5, 'uses' => 5], 'coupon_used_up'],
    ]);

    test('the last use goes to one of two who both saw it', function () {
        $first = Coupon::factory()->create(['max_uses' => 1]);
        $second = Coupon::sole();
        $first->take();

        expect(fn () => $second->take())->toThrow(ShopException::class);
        expect($first->fresh()->uses)->toBe(1);
    });

    test('once per customer means: until the order is cancelled', function () {
        Coupon::factory()->create(['code' => 'ONE', 'once_per_customer' => true]);
        $user = customer();
        $cup = variant();
        $buy = function () use ($user, $cup) {
            CartItem::query()->delete();
            fillCart($user, [$cup->id => 1]);

            return checkout(1400, ['coupon' => 'ONE']);
        };

        $id = $buy()->assertCreated()->json('data.id');
        $buy()->assertUnprocessable()->assertJsonPath('code', 'coupon_already_used');
        $this->postJson("/api/v1/orders/$id/cancel")->assertOk();
        $buy()->assertCreated();
    });

    test('an order that costs nothing is paid', function () {
        config(['shop.shipping_cents' => 0]);
        Coupon::factory()->create(['code' => 'GIFT', 'percent' => 100]);
        fillCart(customer(), [variant()->id => 1]);

        checkout(0, ['coupon' => 'GIFT'])->assertCreated()->assertJsonPath('data.status', 'paid');
    });

    test('a date with a time zone means that moment', function () {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/v1/admin/coupons', ['code' => 'SONGKRAN', 'percent' => 5, 'starts_at' => '2027-04-13T00:00:00+07:00', 'ends_at' => '2027-04-15'])->assertCreated();

        expect(Coupon::sole())->starts_at->toIso8601ZuluString()->toBe('2027-04-12T17:00:00Z')
            ->ends_at->toIso8601ZuluString()->toBe('2027-04-15T00:00:00Z');
    });

    test('only administrators create them, with one kind of discount', function () {
        customer();
        $this->postJson('/api/v1/admin/coupons', ['code' => 'free', 'percent' => 100])->assertForbidden();

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->postJson('/api/v1/admin/coupons', ['code' => 'spring-26', 'percent' => 20, 'max_uses' => 3])->assertCreated();
        expect(Coupon::sole()->code)->toBe('SPRING-26');
        foreach ([[], ['percent' => 101], ['percent' => 5, 'amount_cents' => 5], ['amount_cents' => 0]] as $bad) {
            $this->postJson('/api/v1/admin/coupons', ['code' => 'BAD'] + $bad)->assertUnprocessable();
        }
    });
});

test('ten tries a minute to log in, and 300 requests for the rest', function () {
    $login = fn () => $this->postJson('/api/v1/login', ['email' => 'ann@example.com', 'password' => 'guess']);

    foreach (range(1, 10) as $try) {
        $login()->assertUnprocessable();
    }
    $login()->assertTooManyRequests();
    $this->getJson('/api/v1/products')->assertOk()->assertHeader('X-RateLimit-Limit', '300');

    $this->travel(61)->seconds();
    $login()->assertUnprocessable();
});

test('text that no database can keep is refused', function () {
    $this->postJson('/api/v1/register', ['name' => 'Ann', 'email' => 'ann@example.com', 'password' => "long\0enough"])->assertBadRequest();
    $this->post('/api/v1/register', ['name' => "\xff", 'email' => 'ann@example.com', 'password' => 'long enough'])->assertBadRequest();
    expect(User::count())->toBe(0);
});

test('a page beyond everything is empty or refused, not a crash', function () {
    customer();
    expect($this->getJson('/api/v1/orders?page=9223372036854775807')->status())->toBeLessThan(500);
});

test('a client that does not ask for JSON gets it all the same', function () {
    $this->get('/api/v1/orders', ['Accept' => '*/*'])->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    $this->post('/api/v1/login', [], ['Accept' => '*/*'])->assertUnprocessable()->assertJsonValidationErrorFor('email');
});

test('an account, from the first order to the logout', function () {
    $token = $this->postJson('/api/v1/register', ['name' => 'Ann', 'email' => 'Ann@example.com', 'password' => 'long enough'])->assertCreated()->json('token');
    $this->postJson('/api/v1/register', ['name' => 'Ann', 'email' => 'ANN@example.com', 'password' => 'long enough'])->assertUnprocessable();
    $this->postJson('/api/v1/login', ['email' => 'ann@example.com', 'password' => 'wrong'])->assertUnprocessable();
    $this->postJson('/api/v1/login', ['email' => 'ANN@example.com', 'password' => 'long enough'])->assertOk();

    $this->getJson('/api/v1/orders', ['Authorization' => "Bearer $token"])->assertOk();
    $this->postJson('/api/v1/logout', headers: ['Authorization' => "Bearer $token"])->assertNoContent();
    $this->app['auth']->forgetGuards();
    $this->getJson('/api/v1/orders', ['Authorization' => "Bearer $token"])->assertUnauthorized();
});
