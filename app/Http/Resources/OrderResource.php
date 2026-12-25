<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Order */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status,
            'items' => $this->items->map(fn (OrderItem $item) => [
                'sku' => $item->sku,
                'name' => $item->name,
                'options' => $item->options,
                'quantity' => $item->quantity,
                'unit_price_cents' => $item->unit_price_cents,
                'subtotal_cents' => $item->quantity * $item->unit_price_cents,
            ]),
            'subtotal_cents' => (int) $this->subtotal_cents,
            'discount_cents' => (int) $this->discount_cents,
            'shipping_cents' => (int) $this->shipping_cents,
            'total_cents' => (int) $this->total_cents,
            'currency' => $this->currency,
            'coupon' => $this->coupon?->code,
            'shipping_address' => $this->shipping_address,
            'note' => $this->note,
            'payments' => $this->payments->map(fn (Payment $payment) => $payment->only('gateway', 'status', 'amount_cents', 'failure')),
            'pay_before' => $this->status === OrderStatus::Pending ? $this->expires_at : null,
            'paid_at' => $this->paid_at,
            'created_at' => $this->created_at,
        ];
    }
}
