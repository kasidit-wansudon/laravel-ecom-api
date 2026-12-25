<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/** stock_qty is not fillable: it changes through moveStock() only. */
#[Fillable(['sku', 'options', 'price_cents', 'compare_price_cents'])]
class Variant extends Model
{
    use HasFactory;

    protected $attributes = ['options' => '{}', 'stock_qty' => 0];

    protected $casts = [
        'options' => 'object',
        'price_cents' => 'integer',
        'compare_price_cents' => 'integer',
        'stock_qty' => 'integer',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * Adds or takes pieces in one statement. The condition is part of the UPDATE, so the database
     * decides who gets the last piece; nothing is read first and trusted later.
     *
     * @return bool false if there are not enough, and then nothing has changed
     */
    public static function moveStock(int $id, int $change): bool
    {
        return static::whereKey($id)
            ->when($change < 0, fn ($query) => $query->where('stock_qty', '>=', -$change))
            ->update(['stock_qty' => DB::raw('stock_qty '.($change < 0 ? '- ' : '+ ').abs($change))]) === 1;
    }

    public function isForSale(): bool
    {
        return $this->product->is_active && ! $this->product->trashed();
    }
}
