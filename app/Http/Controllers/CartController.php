<?php

namespace App\Http\Controllers;

use App\Http\Resources\CartResource;
use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Variant;
use App\Shop\Carts;
use App\Shop\Quote;
use Closure;
use Illuminate\Http\Request;

class CartController
{
    public function __construct(private Carts $carts) {}

    public function show(Request $request): CartResource
    {
        $request->validate(['coupon' => ['string', 'max:50']]);

        return $this->quoted($request, $this->carts->find($request));
    }

    public function add(Request $request): CartResource
    {
        $input = $request->validate([
            'variant_id' => ['bail', 'required', 'integer', function (string $key, mixed $id, Closure $fail) {
                if (! Variant::with('product')->find($id)?->isForSale()) {
                    $fail('This is not for sale.');
                }
            }],
            'quantity' => ['integer', 'min:1', 'max:'.Carts::MAX_QUANTITY],
        ]);

        return $this->quoted($request, $this->carts->change($request, fn (Cart $cart) => $this->carts->put($cart, $input['variant_id'], $input['quantity'] ?? 1)));
    }

    public function update(Request $request, int $item): CartResource
    {
        $input = $request->validate(['quantity' => ['required', 'integer', 'min:1', 'max:'.Carts::MAX_QUANTITY]]);

        return $this->quoted($request, $this->carts->change($request, fn (Cart $cart) => $cart->items()->findOrFail($item)->update($input)));
    }

    public function remove(Request $request, int $item): CartResource
    {
        return $this->quoted($request, $this->carts->change($request, fn (Cart $cart) => $cart->items()->findOrFail($item)->delete()));
    }

    public function clear(Request $request): CartResource
    {
        return $this->quoted($request, $this->carts->change($request, fn (Cart $cart) => $cart->items()->delete()));
    }

    private function quoted(Request $request, ?Cart $cart): CartResource
    {
        $items = $cart?->items()->with('variant.product')->get() ?? collect();
        $coupon = $request->isMethod('GET') && $request->filled('coupon') ? Coupon::named($request->input('coupon')) : null;
        $quote = new Quote($items, $coupon);
        $coupon?->ensureUsable($quote->subtotal, $request->user());

        return new CartResource($quote, $cart?->plain_token);
    }
}
