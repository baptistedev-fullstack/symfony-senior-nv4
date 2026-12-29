<?php

namespace App\Infrastructure\Messaging\Incoming;

use App\Infrastructure\Messaging\AboutAnOrder;
use Symfony\Component\Messenger\Attribute\AsMessage;

/** Le seul événement avec l'email et la référence. */
#[AsMessage(serializedTypeName: 'order.contact.v1')]
final readonly class OrderContact implements AboutAnOrder
{
    public function __construct(
        public string $orderId,
        public string $reference,
        public string $email,
    ) {
    }
}
