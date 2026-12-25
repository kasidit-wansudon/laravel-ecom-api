<?php

namespace App\Http\Controllers\Admin;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\Variant;
use App\Shop\ShopException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController
{
    public function store(Request $request): JsonResponse
    {
        $input = $this->validated($request);
        $product = DB::transaction(fn () => $this->saveVariants(Product::create($input), $input['variants']));

        return (new ProductResource($product))->response()->setStatusCode(201);
    }

    /** Variants are matched by SKU. New ones are added, those that are not mentioned stay as they are. */
    public function update(Request $request, int $product): ProductResource
    {
        $product = Product::findOrFail($product);
        $input = $this->validated($request, $product);

        return new ProductResource(DB::transaction(function () use ($product, $input) {
            $product->update($input);

            return $this->saveVariants($product, $input['variants'] ?? []);
        }));
    }

    public function destroy(int $product): Response
    {
        Product::findOrFail($product)->delete(); // kept for the orders that contain it

        return response()->noContent();
    }

    /** A change such as +20 or -1. A new total would wipe out what is sold while somebody counts. */
    public function stock(Request $request, int $variant): JsonResponse
    {
        $input = $request->validate(['change' => ['required', 'integer', 'min:-1000000', 'max:1000000', 'not_in:0']]);
        Variant::findOrFail($variant);

        if (! Variant::moveStock($variant, (int) $input['change'])) {
            throw new ShopException('out_of_stock', 'There are not that many.', details: ['available' => Variant::find($variant)->stock_qty]);
        }

        return new JsonResponse(['data' => ['variant_id' => $variant, 'stock_qty' => Variant::find($variant)->stock_qty]]);
    }

    private function validated(Request $request, ?Product $product = null): array
    {
        $needed = $product ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$needed, 'filled', 'string', 'max:255'],
            'slug' => [$needed, 'filled', 'string', 'max:255', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('products')->ignore($product)],
            'description' => ['nullable', 'string', 'max:20000'],
            'category' => ['nullable', 'string', 'max:100'],
            'is_active' => ['boolean'],
            'variants' => [$needed, 'array', 'min:1', 'max:100'],
            'variants.*' => ['array:sku,options,price_cents,compare_price_cents,stock_qty'],
            'variants.*.sku' => ['required', 'string', 'max:100', 'distinct'],
            'variants.*.options' => ['array'],
            'variants.*.options.*' => ['string', 'max:100'],
            'variants.*.price_cents' => ['required', 'integer', 'min:0', 'max:9999999999'],
            'variants.*.compare_price_cents' => ['nullable', 'integer', 'min:0', 'max:9999999999'],
            'variants.*.stock_qty' => ['integer', 'min:0', 'max:1000000'],
        ]);
    }

    private function saveVariants(Product $product, array $variants): Product
    {
        foreach ($variants as $i => $input) {
            $variant = Variant::firstOrNew(['sku' => $input['sku']]);

            if ($variant->exists && $variant->product_id !== $product->id) {
                throw ValidationException::withMessages(["variants.$i.sku" => 'This SKU belongs to another product.']);
            }
            if ($variant->exists && isset($input['stock_qty'])) {
                throw ValidationException::withMessages(["variants.$i.stock_qty" => "Use POST /admin/variants/$variant->id/stock."]);
            }

            $variant->fill(Arr::except($input, 'stock_qty'));
            $variant->options = (object) ($input['options'] ?? $variant->options);
            $variant->product_id = $product->id;
            if (! $variant->exists) {
                $variant->stock_qty = $input['stock_qty'] ?? 0;
            }
            $variant->save();
        }

        return $product->load('variants');
    }
}
