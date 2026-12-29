<?php

namespace App\Tests\Support\Memory;

use App\Application\PaymentEvents;

final class InMemoryPaymentEvents implements PaymentEvents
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
