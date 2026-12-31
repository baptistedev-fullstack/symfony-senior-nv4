<?php

namespace App\Infrastructure\Messaging;

use App\Domain\Customer;
use App\Domain\Fact;
use App\Infrastructure\Messaging\Incoming\PaymentRefunded;
use App\Infrastructure\Persistence\DoctrineCustomers;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordRefundOnPaymentRefunded
{
    public function __construct(private DoctrineCustomers $customers)
    {
    }

    public function __invoke(PaymentRefunded $message): void
    {
        $this->customers->change($message->orderId, static fn (Customer $customer) => $customer->learnFact(Fact::refunded($message->amountCents)));
    }
}
