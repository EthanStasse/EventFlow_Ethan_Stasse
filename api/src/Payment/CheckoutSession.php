<?php

namespace App\Payment;

final readonly class CheckoutSession
{
    public function __construct(
        public string $id,
        public string $url,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
