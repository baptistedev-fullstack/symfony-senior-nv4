<?php

namespace App\Infrastructure\Jobs;

use Symfony\Component\Messenger\Attribute\AsMessage;

/** Travail interne : la date limite est passée, le paiement encore ouvert échoue. */
#[AsMessage(serializedTypeName: 'job.check_deadline.v1')]
final readonly class CheckDeadline
{
    public function __construct(public string $orderId)
    {
    }
}
