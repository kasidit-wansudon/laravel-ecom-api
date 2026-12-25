<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['options' => 'object', 'quantity' => 'integer', 'unit_price_cents' => 'integer'];
}
