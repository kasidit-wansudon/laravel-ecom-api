<?php

namespace App\Payments;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * All methods throw GatewayUnavailable when the outcome is unknown (no answer, a crash on the other side)
 * and GatewayDeclined when the answer was a clear no.
 */
interface Gateway
{
    /** May be repeated for the same payment and must not charge twice. */
    public function start(Payment $payment, ?string $token): Charge;

    /** The present state at the gateway, null if it does not know the payment. */
    public function find(Payment $payment): ?Charge;

    /** Gives everything back. May be repeated. */
    public function refund(Payment $payment): void;

    /** The news in a webhook, null if it is not about a charge. Throws InvalidSignature. */
    public function read(Request $webhook): ?Charge;
}
