<?php

namespace App\Infrastructure\Messaging\Incoming;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Seulement ce que la Commande utilise : le montant, contrôlé par Paiement, est ignoré. */
#[AsMessage(serializedTypeName: 'payment.succeeded.v1')]
final readonly class PaymentSucceeded
{
    public function __construct(public string $orderId)
    {
    }
}
