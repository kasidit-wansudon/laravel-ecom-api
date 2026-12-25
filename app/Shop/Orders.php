<?php

namespace App\Shop;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\RefundPayment;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Variant;
use App\Payments\Payments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class Orders
{
    /**
     * Puts the goods back and returns the money, if there is any.
     *
     * @param  list<OrderStatus>  $from  the states in which the caller may cancel
     */
    public function cancel(int $orderId, array $from): Order
    {
        return DB::transaction(function () use ($orderId, $from) {
            $order = Order::locked($orderId);
            if (! in_array($order->status, $from, true)) {
                throw new ShopException('order_not_cancellable', "An order that is {$order->status->value} cannot be cancelled.");
            }

            $order->update(['status' => OrderStatus::Cancelled]);
            $order->items->sortBy('variant_id')->each(fn (OrderItem $item) => Variant::moveStock($item->variant_id, $item->quantity));
            if ($order->coupon_id) {
                Coupon::whereKey($order->coupon_id)->where('uses', '>', 0)->decrement('uses');
            }
            $order->payments->where('status', PaymentStatus::Captured)->each(function (Payment $payment) {
                $payment->update(['status' => PaymentStatus::Refunding]);
                RefundPayment::dispatch($payment->id)->afterCommit();
            });

            return $order;
        }, 5);
    }

    /** The way of a paid order through the warehouse. */
    public function advance(int $orderId, OrderStatus $next): Order
    {
        return DB::transaction(function () use ($orderId, $next) {
            $order = Order::locked($orderId);
            if (! $order->status->canBecome($next)) {
                throw new ShopException('order_status', "An order that is {$order->status->value} cannot become $next->value.");
            }
            $order->update(['status' => $next]);

            return $order;
        });
    }

    /**
     * Cancels what nobody has paid in time. Asks the gateways first: the message about a payment may have been lost.
     *
     * @return int number of cancelled orders
     */
    public function expire(Payments $payments): int
    {
        $cancelled = 0;

        foreach (Order::where('status', OrderStatus::Pending)->where('expires_at', '<=', now())->orderBy('id')->pluck('id') as $id) {
            try {
                Payment::where(['order_id' => $id, 'status' => PaymentStatus::Pending])->get()->each($payments->sync(...));
                $this->cancel($id, [OrderStatus::Pending]);
                $cancelled++;
            } catch (ShopException $e) {
                if ($e->reason !== 'order_not_cancellable') { // that one has been paid in the meantime
                    Log::error("Order $id cannot expire: {$e->getMessage()}");
                }
            } catch (Throwable $e) {
                report($e); // unknown, so these goods stay reserved until the next run, and the other orders go on
            }
        }

        return $cancelled;
    }
}
