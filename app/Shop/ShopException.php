<?php

namespace App\Shop;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Something the customer has to know about. The code is for programs and does not change. */
class ShopException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly int $status = 409,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public function report(): bool
    {
        return true; // nothing for the log, the request is answered
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'code' => $this->reason] + $this->details, $this->status);
    }
}
