<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CartItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['quantity' => 'integer'];

    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    public function subtotal(): int
    {
        return $this->quantity * $this->variant->price_cents;
    }
}
