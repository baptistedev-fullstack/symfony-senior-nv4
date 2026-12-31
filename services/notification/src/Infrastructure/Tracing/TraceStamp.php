<?php

namespace App\Infrastructure\Tracing;

use Symfony\Component\Messenger\Stamp\PropagatedStampInterface;

/**
 * D'où vient le message : l'étape de la trace qui l'a publié. Il le suit dans l'outbox, dans RabbitMQ et dans ses relances.
 *
 * Ne pas renommer cette classe : l'outbox et « failed » écrivent son nom.
 */
final readonly class TraceStamp implements PropagatedStampInterface
{
    /** Le format « traceparent » du W3C : une version, une trace, une étape, une option. Rien d'autre n'y entre. */
    public const FORMAT = '/^00-(?!0{32})([0-9a-f]{32})-(?!0{16})([0-9a-f]{16})-0[01]$/D';

    public function __construct(public string $traceparent)
    {
    }
}
