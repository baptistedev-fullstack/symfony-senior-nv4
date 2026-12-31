<?php

namespace App\Tests\Persistence;

use App\Tests\Support\PaymentState;
use App\Tests\Support\Ports;
use App\Tests\Support\Race\RaceTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

#[SkipDatabaseRollback]
final class PaidOrExpiredRaceTest extends RaceTestCase
{
    use ClockSensitiveTrait;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    /**
     * L'argent payé à temps est annoncé à l'instant où le délai est contrôlé. Un seul décide : sans le verrou, les deux
     * liraient « ouvert », et Commande recevrait « payé » et « échoué ».
     */
    public function testPaidAndExpiredAtTheSameTime(): void
    {
        $wins = ['received' => 0, 'expired' => 0];
        for ($round = 1; $round <= 20; ++$round) {
            $this->connection->executeStatement('TRUNCATE payment, messenger_messages');
            $this->openAPayment();
            $this->connection->beginTransaction();
            $this->connection->executeQuery('SELECT order_id FROM payment WHERE order_id = ? FOR UPDATE', [self::ORDER]);

            // Chacun part le premier une fois sur deux.
            $this->race(self::ORDER, ...(0 === $round % 2 ? ['received', 'expired'] : ['expired', 'received']));

            $end = PaymentState::read($this->connection);
            $paid = 'paid' === ($end->payments[0] ?? null);
            self::assertEquals(
                $paid ? new PaymentState(['paid'], ['payment.succeeded.v1']) : new PaymentState(['failed, due'], ['payment.failed.v1'], ['job.refund_payment.v1']),
                $end,
                "Tour $round",
            );
            ++$wins[$paid ? 'received' : 'expired'];
        }

        // Une course toujours gagnée par le même ne prouverait que la moitié.
        self::assertGreaterThan(0, $wins['received']);
        self::assertGreaterThan(0, $wins['expired']);
    }

    /** Ouvert en 2020 : pour les processus lancés, qui lisent la vraie heure, la limite est passée. */
    private function openAPayment(): void
    {
        self::mockTime('2020-01-01 12:00:00 UTC');
        $ports = self::getContainer()->get(Ports::class);
        $ports->preparePayment->amount(self::ORDER, 1600);
        $ports->preparePayment->reservation(self::ORDER);
        $ports->settlePayment->opened(self::ORDER, 'banque-1', 'http://127.0.0.1:8085/payer/banque-1');
        $this->connection->executeStatement('DELETE FROM messenger_messages');
    }
}
