<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Shop\ShopException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable(['code', 'percent', 'amount_cents', 'min_subtotal_cents', 'max_uses', 'once_per_customer', 'starts_at', 'ends_at'])]
class Coupon extends Model
{
    use HasFactory;

    protected $attributes = ['min_subtotal_cents' => 0, 'uses' => 0, 'once_per_customer' => false];

    protected $casts = [
        'percent' => 'integer',
        'amount_cents' => 'integer',
        'min_subtotal_cents' => 'integer',
        'max_uses' => 'integer',
        'uses' => 'integer',
        'once_per_customer' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public static function named(string $code): self
    {
        return static::firstWhere('code', Str::upper($code))
            ?? throw new ShopException('coupon_unknown', 'This code does not exist.', 422);
    }

    /** Integer arithmetic, a fraction of a cent goes to the shop. Never more than the goods cost. */
    public function discountFor(int $subtotal): int
    {
        return min($subtotal, $this->percent !== null ? intdiv($subtotal * $this->percent, 100) : $this->amount_cents);
    }

    public function ensureUsable(int $subtotal, ?User $user): void
    {
        [$code, $message] = match (true) {
            $this->starts_at?->isFuture() ?? false => ['coupon_not_yet_valid', 'This code is not valid yet.'],
            $this->ends_at?->isPast() ?? false => ['coupon_expired', 'This code has expired.'],
            $subtotal < $this->min_subtotal_cents => ['coupon_minimum', "This code needs goods for at least $this->min_subtotal_cents cents."],
            $this->max_uses !== null && $this->uses >= $this->max_uses => ['coupon_used_up', 'This code has been used up.'],
            $this->once_per_customer && $user && $this->usedBy($user) => ['coupon_already_used', 'You have used this code before.'],
            default => [null, null],
        };

        if ($code) {
            throw new ShopException($code, $message, 422);
        }
    }

    /** Counts one use. As with the stock, the limit is part of the UPDATE. */
    public function take(): void
    {
        $taken = static::whereKey($this->id)
            ->where(fn ($query) => $query->whereNull('max_uses')->orWhereColumn('uses', '<', 'max_uses'))
            ->increment('uses');

        if (! $taken) {
            throw new ShopException('coupon_used_up', 'This code has been used up.', 422);
        }
    }

    private function usedBy(User $user): bool
    {
        return $user->orders()->where('coupon_id', $this->id)
            ->whereNotIn('status', [OrderStatus::Cancelled, OrderStatus::Refunded])->exists();
    }
}
