<?php

namespace App\Tests\Messaging;

use App\Tests\Support\Events;
use App\Tests\Support\FakeSmtp;
use App\Tests\Support\Race\Worker;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * De vrais workers, chacun dans son processus. Ils ne voient que ce qui est vraiment enregistré : pas de transaction de
 * test ici. Le test tient lui-même un verrou jusqu'à ce que les workers attendent : la course est réelle à chaque fois.
 */
#[SkipDatabaseRollback]
final class RaceTest extends KernelTestCase
{
    private const PORT = 2526;

    private Connection $connection;
    private FakeSmtp $server;

    /** @var list<Worker> */
    private array $workers = [];

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
        // Un essai tué en pleine course a pu laisser des lignes.
        $this->removeEverything();
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            $worker->process->stop(0);
        }
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->server->stop();
        $this->removeEverything();
        $this->connection->close();

        parent::tearDown();
    }

    /**
     * Les deux premiers messages d'une commande en même temps : la ligne n'existe pas encore, et chacun veut la créer.
     */
    public function testTheContactAndAFactArriveTogether(): void
    {
        $this->server = new FakeSmtp(self::PORT);
        for ($round = 1; $round <= 5; ++$round) {
            $this->removeEverything();
            // Le test crée la ligne sans l'enregistrer : les deux workers attendent de savoir si elle existera.
            $this->connection->beginTransaction();
            $this->connection->executeStatement("INSERT INTO customer (order_id, received_at, forgotten, facts) VALUES (?, '2026-12-28', false, '[]')", [Events::ORDER]);

            $this->race(Events::contact(), Events::confirmed());

            self::assertCount($round, $this->server->received(), "Tour $round");
            self::assertSame('{"confirmed":{"cents":7600,"sent":true}}', str_replace(' ', '', (string) $this->connection->fetchOne('SELECT facts FROM customer')));
        }
    }

    /** Deux faits à la fois, l'adresse connue : deux emails, ni un de plus ni un de moins. */
    public function testTwoFactsArriveTogether(): void
    {
        $this->server = new FakeSmtp(self::PORT, 'slow');
        for ($round = 1; $round <= 3; ++$round) {
            $this->removeEverything();
            $this->knownContact();
            $this->connection->beginTransaction();
            $this->connection->executeQuery('SELECT order_id FROM customer FOR UPDATE');

            $this->race(Events::confirmed(), Events::cancelled());

            $ids = \array_slice($this->server->messageIds(), -2);
            sort($ids);
            self::assertSame(['<'.Events::ORDER.'.cancelled@senior-nv4.exemple.fr>', '<'.Events::ORDER.'.confirmed@senior-nv4.exemple.fr>'], $ids);
            self::assertCount(2 * $round, $this->server->received());
        }
    }

    /**
     * Le worker meurt pendant que le serveur de mail répond. RabbitMQ redonne le message : l'inbox le reconnaît, et
     * l'email, pas encore noté, repart avec le même Message-ID.
     */
    #[TestWith(['slow'])]
    #[TestWith(['hang'])]
    public function testAWorkerKilledWhileSending(string $behaviour): void
    {
        $this->server = new FakeSmtp(self::PORT, $behaviour, 'ok');
        $this->knownContact();
        $first = $this->start(Events::confirmed(), 'message-1');
        for ($wait = 0; [] === $this->server->received(); ++$wait) {
            self::assertTrue($wait < 2000 && $first->process->isRunning(), $first->said());
            usleep(5_000);
        }
        $first->process->signal(\SIGKILL);
        $first->process->wait();

        $this->start(Events::confirmed(), 'message-1')->finish();

        self::assertSame(array_fill(0, 2, '<'.Events::ORDER.'.confirmed@senior-nv4.exemple.fr>'), $this->server->messageIds());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM messenger_inbox'));

        // Une troisième fois : noté envoyé, il ne repart plus.
        $this->start(Events::confirmed(), 'message-1')->finish();
        self::assertCount(2, $this->server->received());
    }

    /**
     * @param array{string, array<string, mixed>} ...$events
     */
    private function race(array ...$events): void
    {
        $workers = [];
        foreach ($events as $i => $event) {
            $workers[] = $this->start($event, bin2hex(random_bytes(8)), "course-$i-".getmypid());
        }
        foreach ($workers as $worker) {
            $this->waitUntilBlocked($worker);
        }
        $this->connection->rollBack();
        foreach ($workers as $worker) {
            $said = $worker->finish();
            self::assertStringContainsString('was handled successfully', $said);
        }
    }

    /** @param array{string, array<string, mixed>} $event */
    private function start(array $event, string $messageId, string $name = 'envoi'): Worker
    {
        return $this->workers[] = new Worker($name, $event, $messageId, $this->server->dsn());
    }

    /**
     * PostgreSQL dit lui-même quand la connexion d'un processus attend un verrou.
     */
    private function waitUntilBlocked(Worker $worker): void
    {
        $deadline = microtime(true) + 10;
        do {
            $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            if (false !== $this->connection->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock'", [$worker->name])) {
                return;
            }
            usleep(5_000);
        } while ($worker->process->isRunning() && microtime(true) < $deadline);

        self::fail('Le processus n’a pas attendu : la course n’a pas eu lieu. '.$worker->said());
    }

    private function knownContact(): void
    {
        $this->connection->executeStatement("INSERT INTO customer (order_id, received_at, email, reference, forgotten, facts) VALUES (?, '2026-12-28', ?, ?, false, '[]')", [Events::ORDER, Events::EMAIL, Events::REFERENCE]);
    }

    private function removeEverything(): void
    {
        $this->connection->executeStatement('TRUNCATE customer, messenger_messages, messenger_inbox');
    }
}
