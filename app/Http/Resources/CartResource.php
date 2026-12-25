<?php

namespace App\Http\Resources;

use App\Models\CartItem;
use App\Shop\Quote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Quote */
class CartResource extends JsonResource
{
    public function __construct(Quote $quote, private ?string $token = null)
    {
        parent::__construct($quote);
    }

    public function toArray(Request $request): array
    {
        return [
            'items' => $this->items->map(fn (CartItem $item) => [
                'id' => $item->id,
                'variant_id' => $item->variant_id,
                'sku' => $item->variant->sku,
                'name' => $item->variant->product->name,
                'options' => $item->variant->options,
                'quantity' => $item->quantity,
                'unit_price_cents' => $item->variant->price_cents,
                'subtotal_cents' => $item->subtotal(),
                'available' => $item->variant->isForSale() && $item->variant->stock_qty >= $item->quantity,
            ])->values(),
            'coupon' => $this->coupon?->code,
            ...$this->amounts(),
            // Shown once, to be sent back as X-Cart-Token.
            ...($this->token ? ['cart_token' => $this->token] : []),
        ];
    }

    public function toResponse($request)
    {
        return parent::toResponse($request)->setStatusCode(200);
    }
}
