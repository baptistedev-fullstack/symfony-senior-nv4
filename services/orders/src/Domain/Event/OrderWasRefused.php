<?php

namespace App\Domain\Event;

use App\Domain\RefusalReason;

final readonly class OrderWasRefused
{
    public function __construct(
        public string $orderId,
        public RefusalReason $reason,
    ) {
        if ('' === $orderId) {
            throw new \InvalidArgumentException('Un refus désigne une commande.');
        }
    }
}
