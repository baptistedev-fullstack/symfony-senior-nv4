<?php

namespace App\Tests\Support\Memory;

use App\Application\OrderEvents;

final class InMemoryOrderEvents implements OrderEvents
{
    /** @var list<object> */
    public array $published = [];

    public function __construct(private readonly InMemoryTransaction $transaction)
    {
    }

    public function publish(object ...$events): void
    {
        // Le message doit partir dans la transaction qui enregistre le changement.
        $this->transaction->requireOpen('publish');
        array_push($this->published, ...array_values($events));
    }
}
