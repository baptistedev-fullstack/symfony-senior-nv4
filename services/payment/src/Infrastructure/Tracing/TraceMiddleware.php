<?php

namespace App\Infrastructure\Tracing;

use OpenTelemetry\API\Trace\SpanKind;
use OpenTelemetry\API\Trace\StatusCode;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Une étape de trace par message publié, relayé ou traité. Coupées, les traces ne coûtent ici qu'une comparaison.
 *
 * Une étape ne dit que des noms à nous : le type du message, la file et la classe de l'erreur. Jamais le contenu du
 * message ni le texte d'une erreur, qui pourraient citer une adresse.
 */
#[AsMessageMiddleware('*', after: FlowContextMiddleware::class)]
final readonly class TraceMiddleware implements MiddlewareInterface
{
    public function __construct(private Traces $traces)
    {
    }

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $type = $this->traces->enabled ? self::publicName($envelope->getMessage()) : null;
        if (null === $type) {
            return $stack->next()->handle($envelope, $stack);
        }

        $queue = $envelope->last(ReceivedStamp::class)?->getTransportName();
        [$action, $kind] = match ($queue) {
            null => ['publie', SpanKind::KIND_PRODUCER],
            'outbox' => ['relaie', SpanKind::KIND_PRODUCER],
            default => ['traite', SpanKind::KIND_CONSUMER],
        };
        $correlation = (string) $envelope->last(CorrelationStamp::class)?->getId();
        $span = $this->traces->start("$action $type", $kind, $correlation, $envelope->last(TraceStamp::class));
        $span->setAttribute('messaging.message.type', $type);
        if (null !== $queue) {
            $span->setAttribute('messaging.destination.name', $queue);
        }
        if (null === $queue && null !== $stamp = Traces::stamp($span)) {
            $envelope = $envelope->withoutAll(TraceStamp::class)->with($stamp);
        }

        $scope = $span->activate();
        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $error) {
            $cause = $error instanceof HandlerFailedException ? $error->getPrevious() ?? $error : $error;
            $span->setStatus(StatusCode::STATUS_ERROR, $cause::class);

            throw $error;
        } finally {
            $scope->detach();
            $span->end();
        }
    }

    private static function publicName(object $message): ?string
    {
        $attribute = (new \ReflectionClass($message))->getAttributes(AsMessage::class)[0] ?? null;

        return $attribute?->newInstance()->serializedTypeName;
    }
}
