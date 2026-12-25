<?php

namespace App\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Jobs\RefundPayment;
use App\Models\Order;
use App\Models\Payment;
use App\Shop\ShopException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class Payments
{
    public function gateway(string $name): Gateway
    {
        $config = config("shop.$name");

        if (! $config['secret']) {
            throw new ShopException('gateway_off', "Payment with $name is not set up.", 503);
        }

        return $name === 'stripe' ? new Stripe($config) : new Omise($config);
    }

    /**
     * @param  ?string  $token  the card, for gateways that charge from here
     * @return array{Payment, array<string, string>} the payment and what the browser needs to go on
     */
    public function start(Order $order, string $name, ?string $token = null): array
    {
        $gateway = $this->gateway($name);
        $lock = Cache::lock("pay:$order->id", 60); // longer than the two calls below can take

        if (! $lock->get()) {
            throw new ShopException('payment_in_progress', 'A payment for this order is in progress.');
        }

        try {
            // Written down before the gateway hears of it: whatever happens next, we know the reference.
            $payment = $this->open($order->id, $name);
            $charge = ($payment->wasRecentlyCreated ? null : $gateway->find($payment)) ?? $gateway->start($payment, $token);
        } catch (GatewayUnavailable $e) {
            report($e);
            throw new ShopException('gateway_unavailable', 'The payment service does not answer. Trying again will not charge you twice.', 502);
        } catch (GatewayDeclined $e) {
            // The no to a second try says nothing about the first one, so that stays open.
            if ($payment->wasRecentlyCreated) {
                $payment->update(['status' => PaymentStatus::Failed, 'failure' => $e->getMessage()]);
            }
            throw new ShopException('payment_declined', $e->getMessage(), 402);
        } finally {
            $lock->release();
        }

        $payment = $this->settle($payment, $charge);
        if ($payment->status === PaymentStatus::Failed) {
            throw new ShopException('payment_declined', $payment->failure ?? 'The payment was declined.', 402);
        }

        return [$payment, $charge->next];
    }

    /**
     * Books what a gateway says. The same news may come twice, late, in the wrong order or at the same time
     * as the cancellation of the order.
     */
    public function settle(Payment $payment, Charge $charge): Payment
    {
        return DB::transaction(function () use ($payment, $charge) {
            $order = Order::locked($payment->order_id);
            $payment = $payment->fresh();

            $oldNews = $payment->status->hadMoney()
                || ($payment->status === PaymentStatus::Failed && $charge->status === PaymentStatus::Pending);
            if ($oldNews || ($payment->charge_id && $payment->charge_id !== $charge->id)) {
                return $payment;
            }
            if ($charge->amount !== $payment->amount_cents || $charge->currency !== $payment->currency) {
                Log::critical("$payment->gateway charge $charge->id does not fit payment $payment->reference.");

                return $payment;
            }

            $payment->fill(['charge_id' => $charge->id, 'status' => $charge->status, 'failure' => $charge->failure]);

            if ($charge->status === PaymentStatus::Captured) {
                $payment->captured_at = now();

                if ($order->status === OrderStatus::Pending) {
                    $order->update(['status' => OrderStatus::Paid, 'paid_at' => now()]);
                } else {
                    // Cancelled in the meantime, or already paid another way. Nothing is owed, so it goes back.
                    $payment->status = PaymentStatus::Refunding;
                    RefundPayment::dispatch($payment->id)->afterCommit();
                }
            }
            $payment->save();

            return $payment;
        }, 5);
    }

    /** Asks the gateway instead of waiting for its message, which may have been lost. */
    public function sync(Payment $payment): void
    {
        if ($charge = $this->gateway($payment->gateway)->find($payment)) {
            $this->settle($payment, $charge);
        }
    }

    public function handleWebhook(string $name, Request $request): void
    {
        $charge = $this->gateway($name)->read($request);

        // Other systems may use the same account: a charge without a payment here is not ours.
        if ($charge?->reference && $payment = Payment::firstWhere(['gateway' => $name, 'reference' => $charge->reference])) {
            $this->settle($payment, $charge);
        }
    }

    public function refund(Payment $payment): void
    {
        if ($payment->status !== PaymentStatus::Refunding) {
            return;
        }
        $this->gateway($payment->gateway)->refund($payment);

        DB::transaction(function () use ($payment) {
            $order = Order::locked($payment->order_id);
            $payment->update(['status' => PaymentStatus::Refunded, 'refunded_at' => now()]);

            // An order that was paid twice has two refunds under way.
            $waiting = $order->payments()->where('status', PaymentStatus::Refunding)->exists();
            if ($order->paid_at && ! $waiting && $order->status->canBecome(OrderStatus::Refunded)) {
                $order->update(['status' => OrderStatus::Refunded]);
            }
        }, 5);
    }

    private function open(int $orderId, string $name): Payment
    {
        return DB::transaction(function () use ($orderId, $name) {
            $order = Order::locked($orderId);
            if ($order->status !== OrderStatus::Pending || $order->expires_at->isPast()) {
                throw new ShopException('order_not_payable', 'This order cannot be paid any more.');
            }

            // Stripe has one intent for all attempts. Omise needs a new charge for every card; only a charge
            // whose answer was lost has to be cleared up first.
            $unfinished = $order->payments()->reorder()->latest('id')
                ->where(['gateway' => $name, 'status' => PaymentStatus::Pending])
                ->when($name === 'omise', fn ($query) => $query->whereNull('charge_id'))
                ->first();

            return $unfinished ?? $order->payments()->create([
                'gateway' => $name,
                'reference' => $order->number.'-'.($order->payments()->count() + 1),
                'status' => PaymentStatus::Pending,
                'amount_cents' => $order->total_cents,
                'currency' => $order->currency,
            ]);
        }, 5);
    }
}
