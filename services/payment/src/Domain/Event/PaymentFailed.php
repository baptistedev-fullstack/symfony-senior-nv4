<?php

namespace App\Domain\Event;

use App\Domain\FailureReason;

final readonly class PaymentFailed
{
    public function __construct(
        public string $orderId,
        public FailureReason $reason,
    ) {
        if ('' === $orderId) {
            throw new \InvalidArgumentException('Un échec désigne une commande.');
        }
    }
}
