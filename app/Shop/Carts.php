<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\CartItem;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds the cart of a request: by user, or by the secret in X-Cart-Token.
 * Every change happens under a lock on the cart, and so does the checkout.
 */
class Carts
{
    public const int MAX_QUANTITY = 999;

    public function find(Request $request): ?Cart
    {
        if (! $user = $request->user()) {
            return $this->guestCart($request)->first();
        }

        return $request->hasHeader('X-Cart-Token')
            ? $this->change($request, fn (Cart $cart) => $cart)
            : Cart::firstWhere('user_id', $user->id);
    }

    /**
     * @param  Closure(Cart): mixed  $change
     * @return Cart with plain_token set if a guest has just got a new cart
     */
    public function change(Request $request, Closure $change): Cart
    {
        // Outside of the transaction: MySQL would not show it the row that another request has just created.
        $own = $request->user() ? Cart::createOrFirst(['user_id' => $request->user()->id]) : null;

        return DB::transaction(function () use ($request, $change, $own) {
            $cart = $own
                ? $this->withGuestCart($own, $request)
                : $this->lockGuestCart($request) ?? $this->newGuestCart();
            $change($cart);

            return $cart;
        }, 5);
    }

    public function put(Cart $cart, int $variantId, int $more): void
    {
        $item = $cart->items()->firstOrNew(['variant_id' => $variantId], ['quantity' => 0]);
        $item->quantity = min(self::MAX_QUANTITY, $item->quantity + $more);
        $item->save();
    }

    /** What a visitor has collected before the login moves into the cart of the user, once. */
    private function withGuestCart(Cart $cart, Request $request): Cart
    {
        $guest = $this->lockGuestCart($request);
        Cart::whereKey($cart->id)->lockForUpdate()->sole();

        $guest?->items->each(fn (CartItem $item) => $this->put($cart, $item->variant_id, $item->quantity));
        $guest?->delete();

        return $cart;
    }

    /** Asks only if there is a token: for a missing row MySQL locks the gap, and all new guests would block each other. */
    private function lockGuestCart(Request $request): ?Cart
    {
        return $request->hasHeader('X-Cart-Token') ? $this->guestCart($request)->lockForUpdate()->first() : null;
    }

    private function guestCart(Request $request): Builder
    {
        return Cart::where('token_hash', hash('sha256', (string) $request->header('X-Cart-Token')))
            ->where('expires_at', '>', now());
    }

    private function newGuestCart(): Cart
    {
        $token = Str::random(40);
        $cart = Cart::create([
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addDays(config('shop.guest_cart_days')),
        ]);
        $cart->plain_token = $token;

        return $cart;
    }
}
