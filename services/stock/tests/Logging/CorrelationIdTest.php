<?php

namespace App\Tests\Logging;

use App\Infrastructure\Logging\CorrelationId;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Worker;

/**
 * Le même fichier dans les quatre services, comme le code qu'il contrôle.
 */
final class CorrelationIdTest extends TestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const OTHER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16';

    private CorrelationId $correlation;
    private TestHandler $journal;
    private Logger $logger;

    protected function setUp(): void
    {
        $this->correlation = new CorrelationId();
        $this->journal = new TestHandler();
        $this->logger = new Logger('essai', [$this->journal], [$this->correlation]);
    }

    /** Le worker écrit avant le bus, puis après lui : la réception, l'échec, la relance. */
    public function testEveryLineOfAReceivedMessageCarriesIt(): void
    {
        $envelope = new Envelope(new \stdClass(), [new CorrelationStamp(self::ORDER)]);
        $bus = $this->bus(fn () => $this->logger->info('pendant'));

        $this->logger->info('avant');
        $this->correlation->onReceived(new WorkerMessageReceivedEvent($envelope, 'incoming'));
        $this->logger->info('reçu');
        $bus->dispatch($envelope);
        $this->logger->info('acquitté');
        $this->correlation->onDone(new WorkerRunningEvent(new Worker([], $bus), false));
        $this->logger->info('après');

        self::assertSame([null, self::ORDER, self::ORDER, self::ORDER, null], $this->written());
    }

    /** Une page publie sans worker, et un handler publie pendant qu'il traite. */
    public function testANestedMessageDoesNotHideTheOther(): void
    {
        $inner = $this->bus(fn () => $this->logger->info('dedans'));
        $outer = $this->bus(function () use ($inner): void {
            $inner->dispatch(new \stdClass(), [new CorrelationStamp(self::OTHER)]);
            $this->logger->info('de retour');
        });

        $outer->dispatch(new \stdClass(), [new CorrelationStamp(self::ORDER)]);
        $this->logger->info('fini');

        self::assertSame([self::OTHER, self::ORDER, null], $this->written());
    }

    /** Un échec ne laisse pas son identifiant aux lignes suivantes. */
    public function testAFailureForgetsItToo(): void
    {
        try {
            $this->bus(static fn () => throw new \RuntimeException())->dispatch(new \stdClass(), [new CorrelationStamp(self::ORDER)]);
            self::fail('Le handler devait échouer.');
        } catch (\RuntimeException) {
        }
        $this->logger->info('après');

        self::assertSame([null], $this->written());
    }

    #[TestWith(['camille.secret@exemple.fr'])]
    #[TestWith(['C-23456789ABCDEFGH'])]
    #[TestWith([self::ORDER."\n"])]
    #[TestWith([''])]
    public function testAnUnknownFormIsNotWritten(string $id): void
    {
        $this->bus(fn () => $this->logger->info('pendant'))->dispatch(new \stdClass(), [new CorrelationStamp($id)]);

        self::assertSame([null], $this->written());
    }

    private function bus(\Closure $handler): MessageBus
    {
        return new MessageBus([
            new FlowContextMiddleware(true),
            $this->correlation,
            new HandleMessageMiddleware(new HandlersLocator([\stdClass::class => [$handler]])),
        ]);
    }

    /** @return list<?string> */
    private function written(): array
    {
        return array_map(static fn ($record): ?string => $record->extra['correlation_id'] ?? null, array_values($this->journal->getRecords()));
    }
}
