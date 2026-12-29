<?php

namespace App\Tests\Persistence;

use App\Tests\Support\Ports;
use App\Tests\Support\Race\Worker;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * De vrais processus. Ils ne voient que ce qui est vraiment enregistré : pas de transaction de test ici.
 *
 * Le test tient lui-même le verrou du formulaire jusqu'à ce que les deux envois attendent : la course est réelle.
 */
#[SkipDatabaseRollback]
final class SimultaneousFormTest extends KernelTestCase
{
    private const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';

    private Connection $connection;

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
            $worker->stop();
        }
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->removeEverything();
        $this->connection->close();

        parent::tearDown();
    }

    public function testTwoSimultaneousSendsOfOneFormGiveOneOrder(): void
    {
        $this->connection->beginTransaction();
        // Le verrou d'ofForm, pris avant eux.
        self::getContainer()->get(Ports::class)->orders->ofForm(self::FORM);
        foreach ([1, 2] as $number) {
            $this->workers[] = new Worker('course-'.getmypid().'-'.$number, self::FORM);
        }
        foreach ($this->workers as $worker) {
            $this->waitUntilBlocked($worker);
        }
        $this->connection->commit();

        [$first, $second] = [$this->workers[0]->finish(), $this->workers[1]->finish()];

        self::assertSame($first, $second);
        self::assertSame([$first], $this->connection->fetchFirstColumn('SELECT reference FROM orders'));
        // Une commande passée et un contact, pas deux de chaque.
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox'"));
    }

    /**
     * PostgreSQL dit lui-même quand la connexion d'un processus attend un verrou.
     */
    private function waitUntilBlocked(Worker $worker): void
    {
        $deadline = microtime(true) + 10;
        do {
            // Dans une transaction, PostgreSQL garde sinon la première liste de connexions qu'il a lue.
            $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            $blocked = $this->connection->fetchOne(<<<'SQL'
                SELECT 1 FROM pg_stat_activity
                WHERE application_name = ? AND wait_event_type = 'Lock' AND cardinality(pg_blocking_pids(pid)) > 0
                SQL, [$worker->name]);
            if (false !== $blocked) {
                return;
            }
            usleep(5_000);
        } while ($worker->isRunning() && microtime(true) < $deadline);

        self::fail('Le processus n’a pas attendu : la course n’a pas eu lieu. '.$worker->said());
    }

    private function removeEverything(): void
    {
        $this->connection->executeStatement('TRUNCATE orders, messenger_messages, messenger_inbox');
    }
}
