<?php

namespace App\Tests\Tracing;

use App\Infrastructure\Tracing\TraceMiddleware;
use App\Infrastructure\Tracing\Traces;
use App\Infrastructure\Tracing\TraceStamp;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Le même fichier dans les quatre services, comme le code qu'il contrôle.
 */
final class TracesTest extends KernelTestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const TRACE = '0197a3c25d4e7b1f8a603c9d2e7f4b15';
    private const HEADER = '00-'.self::TRACE.'-00f067aa0ba902b7-01';

    /** L'outbox, RabbitMQ et une relance : trois écritures, la même trace. */
    public function testTheTraceSurvivesEachTransport(): void
    {
        $received = self::read(self::HEADER);
        self::assertSame(self::HEADER, $received->last(TraceStamp::class)?->traceparent);

        $outbox = self::getContainer()->get('messenger.transport.symfony_serializer');
        $kept = $outbox->decode($outbox->encode($received));
        self::assertSame(self::HEADER, $kept->last(TraceStamp::class)?->traceparent);

        $retried = self::getContainer()->get('messenger.transport.interop_serializer')->encode($kept->with(new ReceivedStamp('incoming'), new RedeliveryStamp(1)));
        self::assertSame(self::HEADER, $retried['headers']['traceparent'] ?? null);
    }

    /** Suivre la commande n'est pas indispensable : la valeur disparaît, le message reste tel quel. */
    #[TestWith(['camille.secret@exemple.fr'])]
    #[TestWith(['C-23456789ABCDEFGH'])]
    #[TestWith([''])]
    #[TestWith(["00-0197a3c25d4e7b1f8a603c9d2e7f4b15-00f067aa0ba902b7-01\n"])]
    #[TestWith(['00-0197a3c25d4e7b1f8a603c9d2e7f4b15-00f067aa0ba902b7-01-camille'])]
    #[TestWith(['00-00000000000000000000000000000000-00f067aa0ba902b7-01'])]
    #[TestWith(['00-0197a3c25d4e7b1f8a603c9d2e7f4b15-0000000000000000-01'])]
    #[TestWith(["\xFF\0"])]
    #[TestWith([12])]
    #[TestWith([['00-0197a3c25d4e7b1f8a603c9d2e7f4b15-00f067aa0ba902b7-01']])]
    public function testAMalformedTraceIsIgnored(mixed $value): void
    {
        $envelope = self::read($value);

        self::assertNull($envelope->last(TraceStamp::class));
        self::assertSame(self::ORDER, $envelope->last(CorrelationStamp::class)?->getId());
        $message = $envelope->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $message);
        self::assertSame('{}', $message->encodedEnvelope['body']);
    }

    public function testAnOversizedTraceIsIgnored(): void
    {
        $this->testAMalformedTraceIsIgnored(str_repeat('0', 500_000));
    }

    /** Publié, relayé, traité, puis publié encore : une seule trace, qui porte l'identifiant de la commande. */
    public function testEachStepFollowsTheOneThatPublished(): void
    {
        $exporter = new InMemoryExporter();
        $traces = self::traces($exporter);
        $next = null;
        $inner = self::bus($traces, static fn () => null);
        $bus = self::bus($traces, static function (Tried $message) use ($inner, &$next): void {
            $next = $message->again ? $inner->dispatch(new Tried(false)) : null;
        });

        $published = $bus->dispatch(new Tried(false), [new CorrelationStamp(self::ORDER)]);
        $stamp = $published->last(TraceStamp::class);
        self::assertNotNull($stamp);
        // Une autre requête, comme le webhook de la banque, ne connaît pas la trace mais connaît la commande.
        $bus->dispatch(new Tried(false), [new CorrelationStamp(self::ORDER)]);
        $relayed = $bus->dispatch(new Tried(false), [new CorrelationStamp(self::ORDER), $stamp, new ReceivedStamp('outbox')]);
        self::assertSame($stamp, $relayed->last(TraceStamp::class));
        $bus->dispatch(new Tried(true), [new CorrelationStamp(self::ORDER), $stamp, new ReceivedStamp('incoming')]);
        $traces->flush();

        [$first, $second, $relay, $nested, $handled] = $exporter->getSpans();
        self::assertSame(
            ['publie essai.trace.v1', 'publie essai.trace.v1', 'relaie essai.trace.v1', 'publie essai.trace.v1', 'traite essai.trace.v1'],
            array_map(static fn (SpanDataInterface $span): string => $span->getName(), $exporter->getSpans()),
        );
        self::assertSame([self::TRACE], array_values(array_unique(array_map(static fn (SpanDataInterface $span): string => $span->getTraceId(), $exporter->getSpans()))));
        self::assertSame('0000000000000000', $first->getParentSpanId());
        self::assertSame('0000000000000000', $second->getParentSpanId());
        self::assertSame($first->getSpanId(), $relay->getParentSpanId());
        self::assertSame($first->getSpanId(), $handled->getParentSpanId());
        self::assertSame($handled->getSpanId(), $nested->getParentSpanId());
        self::assertSame("00-{$nested->getTraceId()}-{$nested->getSpanId()}-01", $next?->last(TraceStamp::class)?->traceparent);
    }

    /** Ni le texte d'une erreur, ni un identifiant venu d'ailleurs : l'un comme l'autre pourraient citer quelqu'un. */
    public function testAStepNamesNobody(): void
    {
        $exporter = new InMemoryExporter();
        $bus = self::bus($traces = self::traces($exporter), static fn () => throw new \RuntimeException('camille.secret@exemple.fr'));

        foreach (['C-23456789ABCDEFGH', 'camille.secret@exemple.fr'] as $correlation) {
            try {
                $bus->dispatch(new Tried(false), [new CorrelationStamp($correlation), new ReceivedStamp('incoming')]);
                self::fail('Le handler devait échouer.');
            } catch (\Throwable) {
            }
        }
        $traces->flush();

        self::assertCount(2, $exporter->getSpans());
        foreach ($exporter->getSpans() as $span) {
            self::assertSame(['Error', \RuntimeException::class], [$span->getStatus()->getCode(), $span->getStatus()->getDescription()]);
            self::assertSame([], $span->getEvents());
            self::assertSame(['messaging.message.type' => 'essai.trace.v1', 'messaging.destination.name' => 'incoming'], $span->getAttributes()->toArray());
        }
    }

    /** Tempo arrêté, muet ou mal nommé : le message est traité, l'attente est courte, et une seule ligne le dit. */
    #[TestWith(['http://127.0.0.1:9'])]
    #[TestWith(['http://tempo.invalid:4318'])]
    #[TestWith(['muet'])]
    #[TestWith(['pas une adresse'])]
    public function testTempoIsNeverNeeded(string $endpoint): void
    {
        $silent = null;
        if ('muet' === $endpoint) {
            $silent = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($silent);
            $endpoint = 'http://'.stream_socket_get_name($silent, false);
        }
        $handled = 0;
        $journal = new TestHandler();
        $traces = new Traces(true, $endpoint, 'essai', new Logger('essai', [$journal]));
        $bus = self::bus($traces, static function () use (&$handled): void { ++$handled; });

        $start = hrtime(true);
        for ($i = 0; $i < 20; ++$i) {
            $bus->dispatch(new Tried(false), [new ReceivedStamp('incoming')]);
            $traces->flush();
        }

        self::assertSame(20, $handled);
        self::assertLessThan(1.0, (hrtime(true) - $start) / 1e9);
        self::assertCount(1, $journal->getRecords());
    }

    public function testDisabledNothingIsAdded(): void
    {
        $envelope = self::bus(new Traces(false, '', '', new Logger('essai')), static fn () => null)->dispatch(new Tried(false));

        self::assertNull($envelope->last(TraceStamp::class));
    }

    /** Chaque bus du service, tel que l'application le construit. */
    public function testEveryBusIsTraced(): void
    {
        $exporter = new InMemoryExporter();
        self::getContainer()->set(Traces::class, $traces = self::traces($exporter));

        $buses = 0;
        foreach (['event.bus', 'job.bus'] as $name) {
            $bus = self::getContainer()->has($name) ? self::getContainer()->get($name) : null;
            if ($bus instanceof MessageBusInterface) {
                ++$buses;
                try {
                    $bus->dispatch(new Tried(false));
                } catch (\Throwable) {
                    // Aucun handler : ce n'est pas ce qu'on regarde.
                }
            }
        }
        $traces->flush();

        self::assertGreaterThan(0, $buses);
        self::assertCount($buses, $exporter->getSpans());
    }

    private static function read(mixed $traceparent): Envelope
    {
        return self::getContainer()->get('messenger.transport.interop_serializer')->decode([
            'body' => '{}',
            'headers' => ['type' => 'order.nouveau.v2', 'correlation_id' => self::ORDER, 'traceparent' => $traceparent],
        ]);
    }

    private static function traces(InMemoryExporter $exporter): Traces
    {
        return new Traces(true, '', 'essai', new Logger('essai'), $exporter);
    }

    private static function bus(Traces $traces, \Closure $handler): MessageBus
    {
        return new MessageBus([
            new FlowContextMiddleware(true),
            new TraceMiddleware($traces),
            new HandleMessageMiddleware(new HandlersLocator([Tried::class => [$handler]])),
        ]);
    }
}

#[AsMessage(serializedTypeName: 'essai.trace.v1')]
final readonly class Tried
{
    public function __construct(public bool $again)
    {
    }
}
