<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Travail interne : la banque n'a jamais répondu, le paiement échoue.
 *
 * Ne pas renommer cette classe : chaque AskBank qui attend l'emporte dans son tampon d'échec, où Symfony écrit le nom de
 * la classe et non son nom public.
 */
#[AsMessage(serializedTypeName: 'job.abandon_payment.v1')]
final readonly class AbandonPayment
{
    public function __construct(public string $orderId)
    {
    }
}
