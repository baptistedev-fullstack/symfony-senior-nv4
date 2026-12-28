<?php

namespace App\Infrastructure\Messaging\Incoming;

/** Une ligne de OrderPlaced. Une classe, et non un tableau : le sérialiseur refuse alors une ligne incomplète. */
final readonly class OrderedItem
{
    public function __construct(
        public string $ref,
        public int $quantity,
    ) {
    }
}
