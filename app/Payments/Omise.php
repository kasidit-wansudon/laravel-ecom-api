<?php

namespace App\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** Charges a card token from Omise.js. The answer is final, or it names the page of the bank for 3-D Secure. */
class Omise implements Gateway
{
    use CallsGateway;

    public function __construct(private array $config) {}

    public function start(Payment $payment, ?string $token): Charge
    {
        $response = $this->call(fn () => $this->http()->post('/charges', [
            'amount' => $payment->amount_cents,
            'currency' => strtolower($payment->currency),
            'card' => $token,
            'ref_id' => $payment->reference, // Omise creates one charge per ref_id
            'metadata' => ['reference' => $payment->reference],
            'return_uri' => str_replace('{order}', (string) $payment->order_id, $this->config['return_uri']),
        ]));

        return $response->successful()
            ? $this->charge($response->json())
            : throw new GatewayDeclined($response->json('message', 'Omise refused the payment.'));
    }

    public function find(Payment $payment): ?Charge
    {
        if ($payment->charge_id) {
            $response = $this->call(fn () => $this->http()->get("/charges/$payment->charge_id"));

            return $response->successful() ? $this->charge($response->json()) : null;
        }

        // The answer to our request was lost. If there is a charge, it is among the first since then.
        $list = $this->call(fn () => $this->http()->get('/charges', [
            'from' => $payment->created_at->copy()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z'),
            'order' => 'chronological',
            'limit' => 100,
        ]));
        if ($list->failed()) {
            throw new GatewayUnavailable("Omise answered {$list->status()} to a search.");
        }
        $found = collect($list->json('data'))->firstWhere('metadata.reference', $payment->reference);

        return $found ? $this->charge($found) : null;
    }

    public function refund(Payment $payment): void
    {
        // Refunds have no idempotency key, so look first.
        $charge = $this->call(fn () => $this->http()->get("/charges/$payment->charge_id"));
        if ($charge->successful() && $charge->json('refunded_amount', 0) >= $payment->amount_cents) {
            return;
        }

        $response = $this->call(fn () => $this->http()->post("/charges/$payment->charge_id/refunds", ['amount' => $payment->amount_cents]));
        if ($response->failed()) {
            throw new GatewayDeclined($response->json('message', 'Omise refused the refund.'));
        }
    }

    public function read(Request $webhook): ?Charge
    {
        $this->verify(
            $webhook->getContent(),
            (string) $webhook->header('Omise-Signature-Timestamp'),
            explode(',', (string) $webhook->header('Omise-Signature')),
            (string) base64_decode((string) $this->config['webhook_secret'], true),
        );

        return $webhook->json('data.object') === 'charge' ? $this->charge($webhook->json('data')) : null;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl($this->config['url'])->asJson()->withBasicAuth($this->config['secret'], '')
            ->connectTimeout(5)->timeout(20)->withHeaders(['Omise-Version' => '2019-05-29']);
    }

    private function charge(array $charge): Charge
    {
        return new Charge(
            id: $charge['id'],
            reference: $charge['metadata']['reference'] ?? null,
            status: match ($charge['status']) {
                'successful' => PaymentStatus::Captured,
                'pending' => PaymentStatus::Pending,
                default => PaymentStatus::Failed, // failed, expired, reversed
            },
            amount: $charge['amount'],
            currency: strtoupper($charge['currency']),
            failure: $charge['failure_message'] ?? null,
            next: $charge['status'] === 'pending' ? array_filter(['authorize_uri' => $charge['authorize_uri'] ?? null]) : [],
        );
    }
}
