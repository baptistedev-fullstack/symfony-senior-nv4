<?php

namespace App\Infrastructure\Tracing;

use OpenTelemetry\SDK\Common\Future\CancellationInterface;
use OpenTelemetry\SDK\Common\Future\CompletedFuture;
use OpenTelemetry\SDK\Common\Future\FutureInterface;
use OpenTelemetry\SDK\Trace\SpanExporterInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Tempo en panne ne ralentit pas le service : après un échec, plus aucun envoi pendant 30 secondes. Les étapes de cette
 * période sont perdues, et une seule ligne de journal le dit.
 */
#[Exclude]
final class PausingExporter implements SpanExporterInterface
{
    private const PAUSE = 30;

    private float $pausedUntil = 0;

    public function __construct(
        private readonly SpanExporterInterface $inner,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function export(iterable $batch, ?CancellationInterface $cancellation = null): FutureInterface
    {
        // hrtime, et non l'heure : une remise à l'heure de la machine n'allonge pas la pause.
        $now = hrtime(true) / 1e9;
        if ($now < $this->pausedUntil) {
            return new CompletedFuture(false);
        }

        try {
            $sent = $this->inner->export($batch, $cancellation)->await();
        } catch (\Throwable) {
            $sent = false;
        }
        if (!$sent) {
            $this->pausedUntil = $now + self::PAUSE;
            $this->logger->warning('Traces non envoyées, nouvel essai dans {seconds} s : Tempo ne répond pas ou les refuse.', ['seconds' => self::PAUSE]);
        }

        return new CompletedFuture($sent);
    }

    public function shutdown(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->shutdown($cancellation);
    }

    public function forceFlush(?CancellationInterface $cancellation = null): bool
    {
        return $this->inner->forceFlush($cancellation);
    }
}
