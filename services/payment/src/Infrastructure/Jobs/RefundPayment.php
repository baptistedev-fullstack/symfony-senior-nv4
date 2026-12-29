<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Travail interne : demander à la banque de rendre l'argent. */
#[AsMessage(serializedTypeName: 'job.refund_payment.v1')]
final readonly class RefundPayment
{
    public function __construct(
        public string $orderId,
        public string $bankId,
        public int $amountCents,
    ) {
    }
}
