<?php

namespace App\Tests\Support\Race;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * De vrais processus. Ils ne voient que ce qui est vraiment enregistré : pas de transaction de test ici.
 *
 * Le test tient lui-même le verrou jusqu'à ce que les deux processus attendent : la course est réelle.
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
     * Lance deux fois le même envoi, et n'ouvre le verrou du test qu'une fois les deux bloqués.
     *
     * @return array{string, string} ce que chacun a obtenu
     */
    protected function race(string $action, string $argument): array
    {
        foreach ([1, 2] as $number) {
            $this->workers[] = new Worker('course-'.getmypid().'-'.$number, $action, $argument);
        }
        foreach ($this->workers as $worker) {
            $this->waitUntilBlocked($worker);
        }
        $this->connection->commit();

        return [$this->workers[0]->finish(), $this->workers[1]->finish()];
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
