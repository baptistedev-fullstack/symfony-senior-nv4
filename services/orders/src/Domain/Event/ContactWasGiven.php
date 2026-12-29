<?php

namespace App\Domain\Event;

/**
 * Comment joindre le client. La commande ne garde pas l'email : cet événement est sa seule trace, et seule
 * Notification le reçoit, avec la référence.
 */
final readonly class ContactWasGiven
{
    public function __construct(
        public string $orderId,
        public string $reference,
        public string $email,
    ) {
        if ('' === $orderId || '' === $reference || '' === $email) {
            throw new \InvalidArgumentException('Un contact désigne une commande, sa référence et un email.');
        }
    }
}
