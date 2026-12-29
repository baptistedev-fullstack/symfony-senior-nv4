<?php

namespace App\Infrastructure\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

/**
 * Ajoute à chaque ligne de journal écrite pour un message son identifiant de corrélation : celui de la commande, le même
 * dans les quatre services.
 *
 * Il écoute aussi le worker, car celui-ci écrit avant et après le bus : la réception, l'échec, la relance.
 */
#[AsMonologProcessor]
#[AsMessageMiddleware('*', after: FlowContextMiddleware::class)]
final class CorrelationId implements MiddlewareInterface
{
    /** @var list<?string> le message en cours, et ceux qu'il fait publier */
    private array $current = [];

    /**
     * Un UUID, ou l'identifiant que Messenger tire au hasard. Tout autre texte vient d'ailleurs : il pourrait citer une
     * adresse ou une référence, et n'est donc recopié ni dans un journal, ni dans une trace.
     */
    public static function known(string $correlation): ?string
    {
        return 1 === preg_match('/^([0-9a-f]{32}|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D', $correlation) ? $correlation : null;
    }

    public function __invoke(LogRecord $record): LogRecord
    {
        $id = [] === $this->current ? null : $this->current[array_key_last($this->current)];
        if (null !== $id) {
            $record->extra['correlation_id'] = $id;
        }

        return $record;
    }

    #[AsEventListener]
    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->current = [self::of($event->getEnvelope())];
    }

    #[AsEventListener]
    public function onDone(WorkerRunningEvent $event): void
    {
        $this->current = [];
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $this->current[] = self::of($envelope);
        try {
            return $stack->next()->handle($envelope, $stack);
        } finally {
            array_pop($this->current);
        }
    }

    private static function of(Envelope $envelope): ?string
    {
        return self::known((string) $envelope->last(CorrelationStamp::class)?->getId());
    }
}
