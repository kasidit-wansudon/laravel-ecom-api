<?php

namespace App\Payments;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/** The browser confirms a PaymentIntent with the client_secret, the result arrives as a webhook. */
class Stripe implements Gateway
{
    use CallsGateway;

    public function __construct(private array $config) {}

    public function start(Payment $payment, ?string $token): Charge
    {
        // Stripe answers a repeated key with the first result, so this is also the way to find a lost intent.
        $response = $this->call(fn () => $this->http($payment->reference)->post('/v1/payment_intents', [
            'amount' => $payment->amount_cents,
            'currency' => strtolower($payment->currency),
            'automatic_payment_methods' => ['enabled' => 'true'],
            'metadata' => ['reference' => $payment->reference],
        ]));

        return $response->successful()
            ? $this->charge($response->json())
            : throw new GatewayDeclined($response->json('error.message', 'Stripe refused the payment.'));
    }

    public function find(Payment $payment): ?Charge
    {
        if (! $payment->charge_id) {
            try {
                return $this->start($payment, null);
            } catch (GatewayDeclined) {
                return null; // a clear no: there is no intent under this key
            }
        }
        $response = $this->call(fn () => $this->http()->get("/v1/payment_intents/$payment->charge_id"));

        return $response->successful() ? $this->charge($response->json()) : null;
    }

    public function refund(Payment $payment): void
    {
        $response = $this->call(fn () => $this->http("refund-$payment->reference")
            ->post('/v1/refunds', ['payment_intent' => $payment->charge_id]));

        if ($response->failed() && $response->json('error.code') !== 'charge_already_refunded') {
            throw new GatewayDeclined($response->json('error.message', 'Stripe refused the refund.'));
        }
    }

    public function read(Request $webhook): ?Charge
    {
        $parts = ['t' => [], 'v1' => []];
        foreach (explode(',', (string) $webhook->header('Stripe-Signature')) as $part) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $parts[trim($name)][] = $value;
        }
        $this->verify($webhook->getContent(), $parts['t'][0] ?? '', $parts['v1'], (string) $this->config['webhook_secret']);

        return str_starts_with((string) $webhook->json('type'), 'payment_intent.')
            ? $this->charge($webhook->json('data.object'))
            : null;
    }

    private function http(?string $idempotencyKey = null): PendingRequest
    {
        return Http::baseUrl($this->config['url'])->asForm()->withToken($this->config['secret'])
            ->connectTimeout(5)->timeout(20)
            ->withHeaders(array_filter(['Idempotency-Key' => $idempotencyKey]));
    }

    private function charge(array $intent): Charge
    {
        return new Charge(
            id: $intent['id'],
            reference: $intent['metadata']['reference'] ?? null,
            // After a declined card the intent waits for another one, so that is not a failure yet.
            status: match ($intent['status']) {
                'succeeded' => PaymentStatus::Captured,
                'canceled' => PaymentStatus::Failed,
                default => PaymentStatus::Pending,
            },
            amount: $intent['amount'],
            currency: strtoupper($intent['currency']),
            failure: $intent['last_payment_error']['message'] ?? null,
            next: array_filter(['client_secret' => $intent['client_secret'] ?? null]),
        );
    }
}
