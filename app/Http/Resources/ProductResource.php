<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\Variant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $admin = (bool) $request->user('sanctum')?->is_admin;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $this->category,
            'currency' => config('shop.currency'),
            'variants' => $this->variants->map(fn (Variant $variant) => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'options' => $variant->options,
                'price_cents' => $variant->price_cents,
                'compare_price_cents' => $variant->compare_price_cents,
                'in_stock' => $variant->stock_qty > 0,
            ] + ($admin ? ['stock_qty' => $variant->stock_qty] : [])),
        ] + ($admin ? ['is_active' => $this->is_active] : []);
    }
}
