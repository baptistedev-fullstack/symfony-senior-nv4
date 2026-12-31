<?php

namespace App\Infrastructure\Messaging;

use App\Domain\Customer;
use App\Infrastructure\Messaging\Incoming\OrderContact;
use App\Infrastructure\Persistence\DoctrineCustomers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordContactOnOrderContact
{
    public function __construct(private DoctrineCustomers $customers)
    {
    }

    public function __invoke(OrderContact $message): void
    {
        $this->customers->change($message->orderId, static fn (Customer $customer) => $customer->learnContact($message->email, $message->reference));
    }
}
