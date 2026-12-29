<?php

namespace App\Infrastructure\Messaging;

use App\Domain\Customer;
use App\Domain\Fact;
use App\Infrastructure\Messaging\Incoming\OrderCancelled;
use App\Infrastructure\Persistence\DoctrineCustomers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordCancellationOnOrderCancelled
{
    public function __construct(private DoctrineCustomers $customers)
    {
    }

    public function __invoke(OrderCancelled $message): void
    {
        $this->customers->change($message->orderId, static fn (Customer $customer) => $customer->learnFact(Fact::cancelled()));
    }
}
