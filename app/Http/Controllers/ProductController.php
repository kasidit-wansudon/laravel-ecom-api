<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Support\Str;

class ProductController
{
    public function index(Request $request): ResourceCollection
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'string', 'max:100'],
            'min_price' => ['nullable', 'integer', 'min:0', 'max:9999999999'],
            'max_price' => ['nullable', 'integer', 'min:0', 'max:9999999999'],
            'in_stock' => ['boolean'],
            'sort' => ['nullable', 'in:newest,name,price,-price'],
            'page' => ['integer', 'min:1', 'max:100000'],
            'per_page' => ['integer', 'min:1', 'max:100'],
        ]);

        // One and the same variant has to fit the price and be in stock.
        $variant = fn ($query) => $query
            ->when(isset($input['min_price']), fn ($query) => $query->where('price_cents', '>=', $input['min_price']))
            ->when(isset($input['max_price']), fn ($query) => $query->where('price_cents', '<=', $input['max_price']))
            ->when($request->boolean('in_stock'), fn ($query) => $query->where('stock_qty', '>', 0));

        $products = Product::with('variants')->where('is_active', true)->whereHas('variants', $variant)
            ->when($input['category'] ?? null, fn ($query, $category) => $query->where('category', $category))
            ->when($input['q'] ?? null, fn ($query, $q) => $query->whereRaw(
                "lower(name) like ? escape '!'", ['%'.Str::lower(str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $q)).'%'],
            ));

        $cheapest = Variant::selectRaw('min(price_cents)')->whereColumn('product_id', 'products.id');
        match ($input['sort'] ?? 'newest') {
            'newest' => $products->latest('id'),
            'name' => $products->orderBy('name')->orderBy('id'),
            'price' => $products->orderBy($cheapest)->orderBy('id'),
            '-price' => $products->orderByDesc($cheapest)->orderBy('id'),
        };

        return ProductResource::collection($products->paginate($input['per_page'] ?? 20)->withQueryString());
    }

    public function show(string $slug): ProductResource
    {
        return new ProductResource(Product::with('variants')->where(['slug' => $slug, 'is_active' => true])->firstOrFail());
    }
}
