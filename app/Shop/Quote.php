<?php

namespace App\Shop;

use App\Models\CartItem;
use App\Models\Coupon;
use Illuminate\Support\Collection;

/** The only place that adds up money. The cart shows a quote and the checkout charges one. */
final readonly class Quote
{
    public int $subtotal;

    public int $discount;

    public int $shipping;

    public int $total;

    /** @param Collection<int, CartItem> $items with variants */
    public function __construct(public Collection $items, public ?Coupon $coupon = null)
    {
        $this->subtotal = $items->sum(fn (CartItem $item) => $item->subtotal());
        $this->discount = $coupon?->discountFor($this->subtotal) ?? 0;

        $goods = $this->subtotal - $this->discount;
        $freeFrom = config('shop.free_shipping_from_cents');
        $free = $items->isEmpty() || ($freeFrom !== null && $goods >= (int) $freeFrom);

        $this->shipping = $free ? 0 : config('shop.shipping_cents');
        $this->total = $goods + $this->shipping;
    }

    /** @return array<string, int|string> */
    public function amounts(): array
    {
        return [
            'subtotal_cents' => $this->subtotal,
            'discount_cents' => $this->discount,
            'shipping_cents' => $this->shipping,
            'total_cents' => $this->total,
            'currency' => config('shop.currency'),
        ];
    }
}
