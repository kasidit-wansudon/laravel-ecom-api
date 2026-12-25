<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Payments\InvalidSignature;
use App\Payments\Payments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PaymentController
{
    public function __construct(private Payments $payments) {}

    public function stripe(Request $request): JsonResponse
    {
        $request->validate(['order_id' => ['required', 'integer']]);

        return $this->answer(...$this->payments->start($request->user()->orders()->findOrFail($request->input('order_id')), 'stripe'));
    }

    public function omise(Request $request): JsonResponse
    {
        $request->validate(['order_id' => ['required', 'integer'], 'token' => ['required', 'string', 'max:100']]);

        return $this->answer(...$this->payments->start($request->user()->orders()->findOrFail($request->input('order_id')), 'omise', $request->input('token')));
    }

    /** Anything but a 2xx makes Stripe try again later, and that is right for every error here. */
    public function webhook(Request $request, string $gateway): JsonResponse
    {
        try {
            $this->payments->handleWebhook($gateway, $request);
        } catch (InvalidSignature) {
            return new JsonResponse(['message' => 'Invalid signature.'], 400);
        }

        return new JsonResponse(['received' => true]);
    }

    /** @param array<string, string> $next */
    private function answer(Payment $payment, array $next): JsonResponse
    {
        return new JsonResponse(['data' => ['status' => $payment->status, 'amount_cents' => $payment->amount_cents, 'currency' => $payment->currency] + $next]);
    }
}
