<?php

namespace App\Shop;

use App\Enums\OrderStatus;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Checkout
{
    /**
     * Turns the cart into an order, or changes nothing at all.
     *
     * @param  int  $expectedTotal  the total the customer has seen; he never owes another one
     */
    public function place(User $user, array $address, int $expectedTotal, ?string $couponCode = null, ?string $note = null): Order
    {
        return DB::transaction(function () use ($user, $address, $expectedTotal, $couponCode, $note) {
            // A double click waits here and then finds an empty cart.
            $cart = Cart::where('user_id', $user->id)->lockForUpdate()->first();
            $items = $cart?->items()->reorder('variant_id')->get() ?? collect();

            if ($items->isEmpty()) {
                throw new ShopException('cart_empty', 'The cart is empty.');
            }

            // Always in the order of the ids: two carts with the same goods cannot block each other.
            $items->each($this->reserve(...));

            // Read after the UPDATE: from here on nobody else can change these rows.
            $items->load('variant.product');
            if ($gone = $items->reject(fn (CartItem $item) => $item->variant->isForSale())->first()) {
                throw new ShopException('not_for_sale', "{$gone->variant->sku} is no longer for sale.", details: ['sku' => $gone->variant->sku]);
            }

            $coupon = $couponCode !== null ? Coupon::named($couponCode) : null;
            $quote = new Quote($items, $coupon);
            $coupon?->ensureUsable($quote->subtotal, $user);
            $coupon?->take();

            if ($quote->total !== $expectedTotal) {
                throw new ShopException('total_changed', 'The total has changed.', details: ['quote' => $quote->amounts()]);
            }

            $order = Order::create([
                'number' => 'O-'.Str::upper(Str::random(12)),
                'user_id' => $user->id,
                'status' => $quote->total === 0 ? OrderStatus::Paid : OrderStatus::Pending,
                'paid_at' => $quote->total === 0 ? now() : null,
                'expires_at' => now()->addMinutes(config('shop.reserve_minutes')),
                'coupon_id' => $coupon?->id,
                'shipping_address' => $address,
                'note' => $note,
            ] + $quote->amounts());

            $order->items()->createMany($items->map(fn (CartItem $item) => [
                'variant_id' => $item->variant_id,
                'sku' => $item->variant->sku,
                'name' => $item->variant->product->name,
                'options' => $item->variant->options,
                'quantity' => $item->quantity,
                'unit_price_cents' => $item->variant->price_cents,
            ]));
            $cart->items()->delete();

            return $order;
        }, 5);
    }

    private function reserve(CartItem $item): void
    {
        if (! Variant::moveStock($item->variant_id, -$item->quantity)) {
            $variant = $item->variant()->first();

            throw new ShopException('out_of_stock', "Not enough of $variant->sku.", details: [
                'sku' => $variant->sku, 'requested' => $item->quantity, 'available' => $variant->stock_qty,
            ]);
        }
    }
}
