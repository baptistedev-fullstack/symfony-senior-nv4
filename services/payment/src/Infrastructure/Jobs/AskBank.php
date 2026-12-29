<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Travail interne : demander un paiement à la banque. Il porte tout ce qui fait la demande, date limite comprise : une
 * relance envoie exactement la même.
 *
 * Ne pas renommer cette classe : après la dernière relance, l'abandon qui attend l'emporte dans son tampon d'échec, où
 * Symfony écrit le nom de la classe et non son nom public.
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
