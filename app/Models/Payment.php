<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** reference is our name for the payment at the gateway. It exists before the charge does. */
class Payment extends Model
{
    protected $guarded = [];

    protected $casts = [
        'status' => PaymentStatus::class,
        'amount_cents' => 'integer',
        'captured_at' => 'datetime',
        'refunded_at' => 'datetime',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
