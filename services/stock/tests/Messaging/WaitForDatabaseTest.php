<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\DatabaseUnreachable;
use App\Infrastructure\Messaging\WaitForDatabase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bridge\Doctrine\Messenger\DoctrineTransactionMiddleware;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Sender\SenderInterface;

/**
 * Base injoignable : le message attend son retour, sans user ses cinq relances. Toute autre erreur les garde.
 *
 * Les erreurs sont vraies : PostgreSQL les a données à une connexion à part.
 */
final class WaitForDatabaseTest extends KernelTestCase
{
    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function lostConnections(): iterable
    {
        yield 'serveur arrêté' => [static fn () => self::connect(['port' => 1])->executeQuery('SELECT 1')];
        yield 'nom inconnu, quand le conteneur est arrêté' => [static fn () => self::connect(['host' => 'arrete.invalid'])->executeQuery('SELECT 1')];
        // PostgreSQL ne distingue pas ces refus dans le code de l'erreur. Rien ne pourrait s'écrire dans « failed » non plus.
        yield 'mot de passe refusé' => [static fn () => self::connect(['password' => 'faux'])->executeQuery('SELECT 1')];
        yield 'coupée avant une requête' => [static fn () => self::cut(self::connect())->executeQuery('SELECT 1')];
        yield 'coupée avant la transaction' => [static fn () => self::cut(self::connect())->beginTransaction()];
        yield 'coupée avant la validation' => [static function (): void {
            $connection = self::connect();
            $connection->beginTransaction();
            self::cut($connection)->commit();
        }];
    }

    #[DataProvider('lostConnections')]
    public function testALostConnectionWaits(\Closure $work): void
    {
        $error = self::errorOf($work);

        // Telle quelle, dans un handler, ou à l'écriture de l'outbox dans un handler.
        foreach ([$error, self::inHandler($error), self::inHandler(new TransportException($error->getMessage(), 0, $error))] as $thrown) {
            $seen = self::through($thrown);
            self::assertInstanceOf(DatabaseUnreachable::class, $seen);
            self::assertSame($thrown, $seen->getPrevious());
        }
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function otherErrors(): iterable
    {
        yield 'requête fausse' => [static fn () => self::connect()->executeQuery('SELECT absente')];
        yield 'donnée refusée' => [static fn () => self::connect()->executeQuery("SELECT 'abc'::int")];
        yield 'interblocage' => [static fn () => self::connect()->executeStatement("DO $$ BEGIN RAISE EXCEPTION 'interblocage' USING ERRCODE = '40P01'; END $$")];
        yield 'requête trop longue' => [static fn () => self::connect()->executeStatement('SET statement_timeout = 10; SELECT pg_sleep(1)')];
        yield 'erreur du métier' => [static fn () => throw new \DomainException('Refusé.')];
    }

    #[DataProvider('otherErrors')]
    public function testAnotherErrorIsLeftAsItIs(\Closure $work): void
    {
        $error = self::errorOf($work);
        self::assertTrue($error instanceof DriverException || $error instanceof \DomainException, $error::class);

        self::assertSame($error, self::through($error));
        self::assertSame($handled = self::inHandler($error), self::through($handled));
    }

    /** Une page ou un webhook ne relance rien : l'erreur garde son nom. */
    public function testNothingChangesOutsideAWorker(): void
    {
        $error = self::errorOf(static fn () => self::connect(['port' => 1])->executeQuery('SELECT 1'));

        self::assertSame($error, self::through($error, new Envelope(new \stdClass())));
    }

    /** Trois cents essais, soit vingt-cinq minutes : le compte n'a pas bougé, et le message n'a pas grossi. */
    #[TestWith([0])]
    #[TestWith([3])]
    public function testWaitingUsesNoRetry(int $alreadyRetried): void
    {
        $lost = self::errorOf(static fn () => self::connect(['port' => 1])->executeQuery('SELECT 1'));
        $envelope = MessageDecodingFailedException::wrap(['body' => '{}', 'headers' => ['type' => 'essai.v1']], 'Écrit par un test.');
        if ($alreadyRetried > 0) {
            $envelope = $envelope->with(new RedeliveryStamp($alreadyRetried));
        }

        for ($attempt = 1; $attempt <= 300; ++$attempt) {
            $envelope = self::retry($envelope, $lost);
            self::assertNotNull($envelope, "Abandonné à l'essai $attempt.");
            self::assertSame(5000, $envelope->last(DelayStamp::class)?->getDelay());
            $envelope = self::overRabbitMq($envelope);
            self::assertSame($alreadyRetried, RedeliveryStamp::getRetryCountFromEnvelope($envelope));
        }

        // La base revenue, une autre erreur a encore toutes les relances qui restaient.
        $retries = 0;
        while (null !== $envelope = self::retry($envelope, new DeadlockException(\Doctrine\DBAL\Driver\PDO\Exception::new(new \PDOException('interblocage')), null))) {
            $envelope = self::overRabbitMq($envelope);
            ++$retries;
        }
        self::assertSame(5 - $alreadyRetried, $retries);
    }

    /** L'ouverture de la transaction, l'inbox, le handler et la validation passent tous par ce middleware. */
    public function testItIsJustOutsideTheTransaction(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $middlewares = array_map(get_class(...), iterator_to_array((new \ReflectionProperty(MessageBus::class, 'middlewareAggregate'))->getValue($bus)->getIterator(), false));
        $place = array_search(WaitForDatabase::class, $middlewares, true);

        self::assertIsInt($place);
        self::assertSame(DoctrineTransactionMiddleware::class, $middlewares[$place + 1]);
    }

    /** Ce que fait le worker d'un message qui échoue. Null : plus de relance. */
    private static function retry(Envelope $envelope, \Throwable $error): ?Envelope
    {
        $envelope = $envelope->with(new ReceivedStamp('incoming'));
        $seen = self::through($error, $envelope);
        $event = new WorkerMessageFailedEvent($seen instanceof DatabaseUnreachable ? $seen->getEnvelope() : $envelope, 'incoming', $seen);
        // Le transport d'essai garderait le message sans son délai : celui-ci le garde tel que RabbitMQ le reçoit.
        $rabbitMq = new class implements SenderInterface {
            public ?Envelope $sent = null;

            public function send(Envelope $envelope): Envelope
            {
                return $this->sent = $envelope;
            }
        };
        (new SendFailedMessageForRetryListener(
            new ServiceLocator(['incoming' => static fn () => $rabbitMq]),
            new ServiceLocator(['incoming' => static fn () => self::getContainer()->get('messenger.retry.multiplier_retry_strategy.incoming')]),
        ))->onMessageFailed($event);

        return $rabbitMq->sent;
    }

    private static function overRabbitMq(Envelope $envelope): Envelope
    {
        $serializer = self::getContainer()->get('messenger.transport.interop_serializer');
        $encoded = $serializer->encode($envelope->with(new ReceivedStamp('incoming')));
        self::assertLessThan(500, \strlen(($encoded['headers'] ?? [])['X-Message-Stamp-'.RedeliveryStamp::class]));

        return $serializer->decode($encoded);
    }

    private static function through(\Throwable $error, ?Envelope $envelope = null): \Throwable
    {
        $failing = new readonly class($error) implements MiddlewareInterface {
            public function __construct(private \Throwable $error)
            {
            }

            public function handle(Envelope $envelope, StackInterface $stack): Envelope
            {
                throw $this->error;
            }
        };
        $envelope ??= new Envelope(new \stdClass(), [new ReceivedStamp('incoming')]);

        return self::errorOf(static fn () => new MessageBus([new WaitForDatabase(), $failing])->dispatch($envelope));
    }

    private static function inHandler(\Throwable $error): HandlerFailedException
    {
        return new HandlerFailedException(new Envelope(new \stdClass()), [$error]);
    }

    private static function errorOf(\Closure $work): \Throwable
    {
        try {
            $work();
        } catch (\Throwable $error) {
            return $error;
        }
        self::fail('Une erreur était attendue.');
    }

    /** @param array<string, mixed> $changes */
    private static function connect(array $changes = []): Connection
    {
        $url = parse_url((string) $_SERVER['DATABASE_URL']);

        return DriverManager::getConnection($changes + ['driver' => 'pdo_pgsql', 'host' => $url['host'] ?? '', 'user' => $url['user'] ?? '', 'password' => $url['pass'] ?? '', 'dbname' => ltrim($url['path'] ?? '', '/')]);
    }

    /** Comme un serveur qui s'arrête : il ferme la connexion, et le service ne l'apprend qu'en s'en servant. */
    private static function cut(Connection $connection): Connection
    {
        $process = $connection->fetchOne('SELECT pg_backend_pid()');
        self::assertTrue(self::connect()->fetchOne('SELECT pg_terminate_backend(?)', [$process]));
        usleep(100_000);

        return $connection;
    }
}
