<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Payments\Payments;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

class RefundPayment implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** The last wait is longer than a day: until then Stripe repeats its first answer, even if that was an error. */
    public array $backoff = [60, 600, 3600, 21600, 90000];

    public function __construct(public int $paymentId) {}

    /** @return list<object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->paymentId))->releaseAfter(60)->expireAfter(120)];
    }

    public function handle(Payments $payments): void
    {
        $payments->refund(Payment::findOrFail($this->paymentId));
    }

    public function failed(?Throwable $e): void
    {
        Log::critical("Payment $this->paymentId has to be refunded by hand.", ['reason' => $e?->getMessage()]);
    }
}
