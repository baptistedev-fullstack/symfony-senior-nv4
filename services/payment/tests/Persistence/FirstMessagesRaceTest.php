<?php

namespace App\Tests\Persistence;

use App\Tests\Support\PaymentState;
use App\Tests\Support\Ports;
use App\Tests\Support\Race\RaceTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use PHPUnit\Framework\Attributes\TestWith;

#[SkipDatabaseRollback]
final class FirstMessagesRaceTest extends RaceTestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    private bool $keepsItsRow = false;

    /**
     * Aucune ligne n'existe encore. Le test en ajoute une sans la garder : les deux processus attendent de savoir s'ils
     * peuvent créer la leur, et repartent ensemble quand elle disparaît.
     */
    #[TestWith(['amount', 'reservation'])]
    #[TestWith(['reservation', 'amount'])]
    public function testFirstTwoMessagesInParallelKeepBothFacts(string $first, string $second): void
    {
        $this->connection->beginTransaction();
        $this->connection->executeStatement("INSERT INTO payment (order_id, status, reserved, refund) VALUES (?, 'waiting', false, 'none')", [self::ORDER]);

        $this->race(self::ORDER, $first, $second);

        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1']), PaymentState::read($this->connection));
        self::assertSame(1600, self::getContainer()->get(Ports::class)->read(self::ORDER)->cents());
    }

    /** La ligne existe déjà, sans aucun des deux faits : seul le verrou de ligne empêche d'en perdre un. */
    public function testBothFactsAreKeptOnAnExistingRow(): void
    {
        $this->connection->executeStatement("INSERT INTO payment (order_id, status, reserved, refund) VALUES (?, 'waiting', false, 'none')", [self::ORDER]);
        $this->connection->beginTransaction();
        $this->connection->executeQuery('SELECT order_id FROM payment FOR UPDATE');
        $this->keepsItsRow = true;

        $this->race(self::ORDER, 'amount', 'reservation');

        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1']), PaymentState::read($this->connection));
    }

    protected function openTheLock(): void
    {
        $this->keepsItsRow ? parent::openTheLock() : $this->connection->rollBack();
    }
}
