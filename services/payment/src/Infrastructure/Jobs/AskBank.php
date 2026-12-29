<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Travail interne : demander un paiement à la banque. Il porte tout ce qui fait la demande, date limite comprise : une
 * relance envoie exactement la même.
 */
#[AsMessage(serializedTypeName: 'job.ask_bank.v1')]
final readonly class AskBank
{
    public function __construct(
        public string $orderId,
        public int $amountCents,
        public \DateTimeImmutable $deadline,
    ) {
    }
}
