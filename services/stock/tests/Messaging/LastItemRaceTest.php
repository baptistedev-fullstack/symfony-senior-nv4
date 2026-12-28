<?php

namespace App\Tests\Messaging;

use App\Tests\Support\Race\Worker;
use App\Tests\Support\ReceivesEvents;
use App\Tests\Support\StockState;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * De vrais workers, chacun dans son processus. Ils ne voient que ce qui est vraiment enregistré :
 * pas de transaction de test ici, donc un nettoyage à la main.
 *
 * Le test tient lui-même un verrou jusqu'à ce que les workers attendent : la course est réelle à chaque fois.
 */
#[SkipDatabaseRollback]
final class LastItemRaceTest extends KernelTestCase
{
    use ReceivesEvents;

    private const FIRST = '0192f000-0000-7000-8000-000000000001';
    private const SECOND = '0192f000-0000-7000-8000-000000000002';
    private const THIRD = '0192f000-0000-7000-8000-000000000003';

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

    public function testTwoWorkersOnTheLastItem(): void
    {
        self::openStock(['TASSE' => 1]);

        $this->connection->beginTransaction();
        $this->lockItem('TASSE');
        $this->startAWorker(self::orderPlaced(self::FIRST, ['TASSE' => 1]));
        $this->startAWorker(self::orderPlaced(self::SECOND, ['TASSE' => 1]));
        $this->letThemGoTogether();

        $state = self::state();
        self::assertSame(['TASSE' => 0], $state->stock);
        self::assertEqualsCanonicalizing(['accepted', 'refused'], $state->reservations);
        self::assertEqualsCanonicalizing(['stock.reserved.v1', 'stock.refused.v1'], $state->outbox);
    }

    /**
     * Le premier worker attend l'assiette en tête de file. Sans tri, le second prendrait la tasse et attendrait
     * l'assiette derrière lui : le premier, une fois servi, voudrait la tasse, et chacun tiendrait ce que l'autre attend.
     */
    public function testOppositeOrdersDoNotDeadlock(): void
    {
        self::openStock(['ASSIETTE' => 5, 'TASSE' => 5]);

        $this->connection->beginTransaction();
        $this->lockItem('ASSIETTE');
        $this->startAWorker(self::orderPlaced(self::FIRST, ['ASSIETTE' => 1, 'TASSE' => 1]));
        $this->waitUntilBlocked();
        $this->startAWorker(self::orderPlaced(self::SECOND, ['TASSE' => 1, 'ASSIETTE' => 1]));
        $said = implode("\n", $this->letThemGoTogether());

        self::assertStringNotContainsString('deadlock detected', $said);
        self::assertEquals(new StockState(['ASSIETTE' => 3, 'TASSE' => 3], ['accepted', 'accepted'], ['stock.reserved.v1', 'stock.reserved.v1'], inbox: 2), self::state());
    }

    /**
     * La même commande dans deux messages, sans aucun article à verrouiller : la clé unique refuse le second.
     * Doctrine ferme alors son EntityManager, et le worker concerné doit encore savoir enregistrer.
     */
    public function testAWorkerStillWorksAfterASqlError(): void
    {
        self::openStock(['TASSE' => 5]);
        $twice = self::orderPlaced(self::FIRST, ['BOL' => 1]);

        $this->connection->beginTransaction();
        // Laisse chercher la réservation, mais pas l'ajouter.
        $this->connection->executeStatement('LOCK TABLE reservation IN SHARE MODE');
        $this->startAWorker($twice, self::orderPlaced(self::SECOND, ['TASSE' => 1]));
        $this->startAWorker($twice, self::orderPlaced(self::THIRD, ['TASSE' => 1]));
        $said = $this->letThemGoTogether();

        // Un seul a échoué, et c'est lui qui a ensuite réussi : l'autre a réussi deux fois.
        $outcomes = array_map(static fn (string $output): string => \sprintf(
            '%d échec, %d réussite',
            substr_count($output, 'Error thrown while handling message'),
            substr_count($output, 'was handled successfully'),
        ), $said);
        self::assertEqualsCanonicalizing(['1 échec, 1 réussite', '0 échec, 2 réussite'], $outcomes, implode("\n", $said));
        self::assertStringContainsString('Unique violation', implode("\n", $said));
        self::assertEquals(new StockState(['TASSE' => 3], ['refused', 'accepted', 'accepted'], ['stock.refused.v1', 'stock.reserved.v1', 'stock.reserved.v1'], inbox: 3), self::state());
    }

    /**
     * @param array<string, mixed> ...$orders
     */
    private function startAWorker(array ...$orders): void
    {
        $this->workers[] = new Worker('course-'.getmypid().'-'.\count($this->workers), array_values($orders));
    }

    /**
     * @return list<string> ce que chaque worker a dit
     */
    private function letThemGoTogether(): array
    {
        $this->waitUntilBlocked();
        $this->connection->commit();

        return array_map(static fn (Worker $worker): string => $worker->finish(), $this->workers);
    }

    /**
     * PostgreSQL dit lui-même quand la connexion d'un worker attend un verrou.
     */
    private function waitUntilBlocked(): void
    {
        foreach ($this->workers as $worker) {
            $deadline = microtime(true) + 10;
            while (!$this->isBlocked($worker)) {
                if (!$worker->isRunning() || microtime(true) > $deadline) {
                    self::fail('Le worker n’a pas attendu : la course n’a pas eu lieu. '.$worker->said());
                }
                usleep(5_000);
            }
        }
    }

    private function isBlocked(Worker $worker): bool
    {
        // Dans une transaction, PostgreSQL garde sinon la première liste de connexions qu'il a lue.
        $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()');

        return false !== $this->connection->fetchOne(<<<'SQL'
            SELECT 1 FROM pg_stat_activity
            WHERE application_name = ? AND wait_event_type = 'Lock' AND cardinality(pg_blocking_pids(pid)) > 0
            SQL, [$worker->name]);
    }

    private function lockItem(string $ref): void
    {
        $this->connection->executeStatement('SELECT ref FROM stock_item WHERE ref = ? FOR UPDATE', [$ref]);
    }

    private function removeEverything(): void
    {
        $this->connection->executeStatement('TRUNCATE stock_item, reservation, messenger_messages, messenger_inbox');
    }
}
