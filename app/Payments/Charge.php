<?php

namespace App\Payments;

use App\Enums\PaymentStatus;

/** What a gateway says about a charge, in our words. */
final readonly class Charge
{
    public function __construct(
        public string $id,
        public ?string $reference,
        public PaymentStatus $status,
        public int $amount,
        public string $currency,
        public ?string $failure = null,
        /** What the browser needs to go on: client_secret or authorize_uri */
        public array $next = [],
    ) {}
}
