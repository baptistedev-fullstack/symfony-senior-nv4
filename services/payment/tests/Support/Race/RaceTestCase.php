<?php

namespace App\Tests\Support\Race;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * De vrais processus. Ils ne voient que ce qui est vraiment enregistré : pas de transaction de test ici.
 *
 * Le test tient lui-même le verrou jusqu'à ce que tous les processus attendent : la course est réelle.
 */
abstract class RaceTestCase extends KernelTestCase
{
    protected Connection $connection;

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

    /**
     * Lance les cas d'usage l'un après l'autre, chacun une fois le précédent bloqué, puis ouvre le verrou du test.
     * PostgreSQL sert les attentes dans l'ordre : le premier lancé passe le premier.
     */
    protected function race(string $orderId, string ...$actions): void
    {
        $this->workers = [];
        foreach ($actions as $rank => $action) {
            $this->workers[] = $worker = new Worker('course-'.getmypid().'-'.$rank.'-'.$action, $action, $orderId);
            $this->waitUntilBlocked($worker);
        }
        $this->openTheLock();
        foreach ($this->workers as $worker) {
            $worker->finish();
        }
    }

    protected function openTheLock(): void
    {
        $this->connection->commit();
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

    protected function removeEverything(): void
    {
        $this->connection->executeStatement('TRUNCATE payment, messenger_messages, messenger_inbox, webhook_event');
    }
}
