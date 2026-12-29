<?php

namespace App\Infrastructure\Messaging\Incoming;

/** Une ligne de StockRefused. Une classe, et non un tableau : le sérialiseur refuse alors une ligne incomplète. */
final readonly class MissingItem
{
    public function __construct(
        public string $ref,
        public int $wanted,
        public int $available,
    ) {
    }
}
