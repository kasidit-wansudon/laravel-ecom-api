<?php

use App\Models\Product;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

function product(string $name, array $variants, array $more = []): Product
{
    $product = Product::factory()->create(['name' => $name] + $more);
    foreach ($variants as [$price, $stock]) {
        variant($price, $stock, ['product_id' => $product->id]);
    }

    return $product;
}

test('filters and sorting', function (string $query, array $names) {
    product('Shirt', [[4900, 0], [5400, 3]], ['category' => 'clothing']);
    product('Cup 100%', [[1250, 40]], ['category' => 'kitchen']);
    product('Lamp', [[8900, 0]]);
    product('Hidden', [[1, 1]], ['is_active' => false]);
    product('No variant', []);
    product('Deleted', [[1, 1]])->delete();

    $this->getJson("/api/v1/products?$query")->assertOk()->assertJsonPath('data.*.name', $names);
})->with([
    ['', ['Lamp', 'Cup 100%', 'Shirt']],
    ['sort=price', ['Cup 100%', 'Shirt', 'Lamp']],
    ['sort=-price', ['Lamp', 'Shirt', 'Cup 100%']],
    ['q=SHI', ['Shirt']],
    ['q=%25', ['Cup 100%']],
    ['category=kitchen', ['Cup 100%']],
    ['in_stock=1&sort=name', ['Cup 100%', 'Shirt']],
    // The shirt for 49 is sold out, and the one in stock costs more.
    ['in_stock=1&max_price=5000', ['Cup 100%']],
    ['per_page=1&page=2', ['Cup 100%']],
    // An empty search form
    ['q=&category=&min_price=&max_price=&sort=', ['Lamp', 'Cup 100%', 'Shirt']],
]);

test('a product by slug, with options as an object even when there are none', function () {
    product('Cup', [[1250, 1]], ['slug' => 'cup']);

    expect($this->getJson('/api/v1/products/cup')->assertOk()->assertJsonMissingPath('data.variants.0.stock_qty')->getContent())
        ->toContain('"options":{}')->toContain('"in_stock":true');
    $this->getJson('/api/v1/products/nothing')->assertNotFound();
});

test('customers cannot run the shop', function () {
    $this->postJson('/api/v1/admin/products')->assertUnauthorized();
    customer();
    $this->postJson('/api/v1/admin/products')->assertForbidden();
    $this->getJson('/api/v1/admin/orders')->assertForbidden();
});

describe('as administrator', function () {
    beforeEach(fn () => Sanctum::actingAs(User::factory()->admin()->create()));

    test('a product is created, changed and deleted', function () {
        $id = $this->postJson('/api/v1/admin/products', [
            'name' => 'Shirt', 'slug' => 'shirt', 'variants' => [
                ['sku' => 'S-M', 'options' => ['size' => 'M'], 'price_cents' => 4900, 'stock_qty' => 5],
            ],
        ])->assertCreated()->assertJsonPath('data.variants.0.stock_qty', 5)->json('data.id');

        $this->putJson("/api/v1/admin/products/$id", ['variants' => [
            ['sku' => 'S-M', 'price_cents' => 4500],
            ['sku' => 'S-L', 'options' => ['size' => 'L'], 'price_cents' => 4900],
        ]])->assertOk()
            ->assertJsonPath('data.name', 'Shirt')
            ->assertJsonPath('data.variants.*.price_cents', [4500, 4900])
            ->assertJsonPath('data.variants.0.options.size', 'M')
            ->assertJsonPath('data.variants.*.stock_qty', [5, 0]);

        $this->deleteJson("/api/v1/admin/products/$id")->assertNoContent();
        $this->getJson('/api/v1/products/shirt')->assertNotFound();
    });

    test('a SKU cannot be taken from another product, and then nothing is saved', function () {
        variant(more: ['sku' => 'TAKEN']);

        $this->postJson('/api/v1/admin/products', ['name' => 'New', 'slug' => 'new', 'variants' => [
            ['sku' => 'FREE', 'price_cents' => 1], ['sku' => 'TAKEN', 'price_cents' => 1],
        ]])->assertUnprocessable()->assertJsonValidationErrorFor('variants.1.sku');

        expect(Product::where('slug', 'new')->exists())->toBeFalse();
    });

    test('stock changes by a difference and never below zero', function () {
        $variant = variant(stock: 3);
        $change = fn (int $by) => $this->postJson("/api/v1/admin/variants/$variant->id/stock", ['change' => $by]);

        $change(2)->assertOk()->assertJsonPath('data.stock_qty', 5);
        $change(-6)->assertConflict()->assertJsonPath('available', 5);
        $change(-5)->assertOk()->assertJsonPath('data.stock_qty', 0);
        $this->putJson("/api/v1/admin/products/$variant->product_id", ['variants' => [
            ['sku' => $variant->sku, 'price_cents' => 1, 'stock_qty' => 99],
        ]])->assertUnprocessable();
        expect(stock($variant))->toBe(0);
    });
});
