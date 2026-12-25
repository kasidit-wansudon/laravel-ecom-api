<?php

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\User;
use Illuminate\Support\Facades\DB;

test('a guest collects goods and changes his mind', function () {
    [$cup, $lamp] = [variant(1250), variant(8900, 1)];

    $token = $this->postJson('/api/v1/cart/items', ['variant_id' => $cup->id, 'quantity' => 2])->assertOk()->json('data.cart_token');
    expect($token)->toHaveLength(40);
    $guest = ['X-Cart-Token' => $token];

    $this->postJson('/api/v1/cart/items', ['variant_id' => $cup->id], $guest)->assertJsonPath('data.items.0.quantity', 3)
        ->assertJsonMissingPath('data.cart_token');
    $cart = $this->postJson('/api/v1/cart/items', ['variant_id' => $lamp->id, 'quantity' => 2], $guest)
        ->assertJsonPath('data.subtotal_cents', 3 * 1250 + 2 * 8900)
        ->assertJsonPath('data.shipping_cents', 500)
        ->assertJsonPath('data.items.*.available', [true, false]);

    [$first, $second] = $cart->json('data.items.*.id');
    $this->putJson("/api/v1/cart/items/$second", ['quantity' => 1], $guest)->assertJsonPath('data.items.1.available', true);
    $this->deleteJson("/api/v1/cart/items/$first", headers: $guest)->assertJsonPath('data.total_cents', 9400);
    $this->deleteJson('/api/v1/cart', headers: $guest)->assertJsonPath('data.items', [])->assertJsonPath('data.total_cents', 0);

    expect(Cart::sole()->token_hash)->not->toContain($token);
});

// Looking for a cart that is not there with FOR UPDATE makes MySQL lock a gap, and new guests end in deadlocks.
test('nobody searches for the cart of a new guest', function () {
    $cup = variant();
    DB::enableQueryLog();

    $this->postJson('/api/v1/cart/items', ['variant_id' => $cup->id])->assertOk();

    expect(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/^select.*token_hash/', $sql)))->toBe([]);
});

test('the cart of somebody else is out of reach', function () {
    $item = fillCart(User::factory()->create(), [variant()->id => 1])->items()->sole();

    customer();
    $this->putJson("/api/v1/cart/items/$item->id", ['quantity' => 5])->assertNotFound();
    $this->deleteJson("/api/v1/cart/items/$item->id")->assertNotFound();
    $this->getJson('/api/v1/cart', ['X-Cart-Token' => 'guess'])->assertJsonPath('data.items', []);

    expect($item->fresh()->quantity)->toBe(1);
});

test('after the login the cart of the guest is added, once', function () {
    [$cup, $lamp] = [variant(), variant()];
    $guest = ['X-Cart-Token' => $this->postJson('/api/v1/cart/items', ['variant_id' => $cup->id, 'quantity' => 2])->json('data.cart_token')];

    fillCart(customer(), [$cup->id => 1, $lamp->id => 1]);

    foreach ([1, 2] as $request) {
        $this->getJson('/api/v1/cart', $guest)->assertJsonPath('data.items.*.quantity', [3, 1]);
    }
    expect(Cart::count())->toBe(1);
});

test('a line ends at 999 pieces', function () {
    $cup = variant();
    fillCart(customer(), [$cup->id => 998]);

    $this->postJson('/api/v1/cart/items', ['variant_id' => $cup->id, 'quantity' => 5])->assertJsonPath('data.items.0.quantity', 999);
});

test('a guest cart ends after 30 days', function () {
    $guest = ['X-Cart-Token' => $this->postJson('/api/v1/cart/items', ['variant_id' => variant()->id])->json('data.cart_token')];

    $this->travel(31)->days();
    $this->getJson('/api/v1/cart', $guest)->assertJsonPath('data.items', []);
    $this->artisan('model:prune', ['--model' => [Cart::class]]);
    expect(Cart::count())->toBe(0);
});

test('an expired login is not taken for a guest', function () {
    $token = User::factory()->create()->createToken('shop', expiresAt: now()->subSecond())->plainTextToken;

    $this->getJson('/api/v1/cart', ['Authorization' => "Bearer $token"])->assertUnauthorized();
});

test('what is not for sale is refused', function () {
    $hidden = variant();
    $hidden->product->update(['is_active' => false]);
    $deleted = variant();
    $deleted->product->delete();

    foreach ([$hidden->id, $deleted->id, 999, [1], 'x', null] as $id) {
        $this->postJson('/api/v1/cart/items', ['variant_id' => $id])->assertUnprocessable();
    }
    foreach ([0, -1, 1000, 1.5] as $quantity) {
        $this->postJson('/api/v1/cart/items', ['variant_id' => variant()->id, 'quantity' => $quantity])->assertUnprocessable();
    }
});

test('settings as people write them', function (string $name, string $value, string $key, mixed $meant) {
    $before = $_SERVER;
    $_SERVER[$name] = $value;
    try {
        expect((require config_path('shop.php'))[$key])->toBe($meant);
    } finally {
        $_SERVER = $before;
    }
})->with([
    'a gateway answers in capitals, and another currency is not booked' => ['SHOP_CURRENCY', 'thb', 'currency', 'THB'],
    'left empty' => ['SHOP_FREE_SHIPPING_FROM_CENTS', '', 'free_shipping_from_cents', null],
    'an amount' => ['SHOP_FREE_SHIPPING_FROM_CENTS', '10000', 'free_shipping_from_cents', 10000],
]);

test('shipping is free from an amount that is counted after the discount', function () {
    config(['shop.free_shipping_from_cents' => 2000]);
    Coupon::factory()->create(['code' => 'TEN']);
    fillCart(customer(), [variant(2000)->id => 1]);

    $this->getJson('/api/v1/cart')->assertJsonPath('data.shipping_cents', 0);
    $this->getJson('/api/v1/cart?coupon=TEN')->assertJsonPath('data.shipping_cents', 500)->assertJsonPath('data.total_cents', 2300);
});
