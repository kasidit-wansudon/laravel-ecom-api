<?php

namespace App\Payments;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Date;

trait CallsGateway
{
    /** @param Closure(): Response $call */
    private function call(Closure $call): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $e) {
            throw new GatewayUnavailable(class_basename($this).' does not answer.', previous: $e);
        }

        // 401 and 403 are our keys and 409 is a request in progress: none of them is the fault of the card.
        if ($response->serverError() || in_array($response->status(), [401, 403, 408, 409, 429], true)) {
            throw new GatewayUnavailable(class_basename($this)." answered {$response->status()}.");
        }

        return $response;
    }

    /**
     * Both gateways sign "timestamp.body" with HMAC-SHA256, and send several signatures while a key is being changed.
     *
     * @param  list<string>  $signatures
     */
    private function verify(string $body, string $timestamp, array $signatures, string $key): void
    {
        $expected = hash_hmac('sha256', "$timestamp.$body", $key);
        $valid = $key !== ''
            && ctype_digit($timestamp)
            && abs(Date::now()->timestamp - (int) $timestamp) <= 300
            && array_filter($signatures, fn (string $signature) => hash_equals($expected, trim($signature)));

        if (! $valid) {
            throw new InvalidSignature;
        }
    }
}
