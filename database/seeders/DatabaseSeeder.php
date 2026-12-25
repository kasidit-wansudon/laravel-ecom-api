<?php

namespace Database\Seeders;

use App\Models\Coupon;
use App\Models\Product;
use Illuminate\Database\Seeder;

/** A small assortment to try the API with. No users: register one, then php artisan shop:admin. */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $assortment = [
            ['Linen shirt', 'linen-shirt', 'clothing', [
                ['SHIRT-W-M', ['color' => 'white', 'size' => 'M'], 4900, 5],
                ['SHIRT-W-L', ['color' => 'white', 'size' => 'L'], 4900, 2],
                ['SHIRT-B-M', ['color' => 'blue', 'size' => 'M'], 5400, 0],
            ]],
            ['Clay cup', 'clay-cup', 'kitchen', [['CUP', [], 1250, 40]]],
            ['Desk lamp', 'desk-lamp', 'home', [['LAMP', [], 8900, 1]]],
        ];

        foreach ($assortment as [$name, $slug, $category, $variants]) {
            $product = Product::create(compact('name', 'slug', 'category'));
            foreach ($variants as [$sku, $options, $price, $stock]) {
                $product->variants()->make(['sku' => $sku, 'options' => (object) $options, 'price_cents' => $price])
                    ->forceFill(['stock_qty' => $stock])->save();
            }
        }

        Coupon::create(['code' => 'WELCOME10', 'percent' => 10, 'once_per_customer' => true]);
    }
}
