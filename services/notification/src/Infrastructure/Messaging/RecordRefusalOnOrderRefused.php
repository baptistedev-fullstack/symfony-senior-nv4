<?php

namespace App\Infrastructure\Messaging;

use App\Domain\Customer;
use App\Domain\Fact;
use App\Domain\RefusalReason;
use App\Infrastructure\Messaging\Incoming\OrderRefused;
use App\Infrastructure\Persistence\DoctrineCustomers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordRefusalOnOrderRefused
{
    public function __construct(private DoctrineCustomers $customers)
    {
    }

    public function __invoke(OrderRefused $message): void
    {
        $this->customers->change($message->orderId, static fn (Customer $customer) => $customer->learnFact(Fact::refused(RefusalReason::from($message->reason))));
    }
}
