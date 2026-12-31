<?php

namespace App\Infrastructure\Messaging\Published;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Le seul événement avec l'email et la référence : seule Notification le reçoit. */
#[AsMessage(serializedTypeName: 'order.contact.v1')]
final readonly class OrderContact implements Event
{
    public function __construct(
        public string $orderId,
        public string $reference,
        public string $email,
    ) {
    }
}
