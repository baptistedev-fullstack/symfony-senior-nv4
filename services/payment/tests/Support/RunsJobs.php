<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Pour un KernelTestCase : fait traiter les travaux internes par la vraie commande, comme « payment-jobs ».
 */
trait RunsJobs
{
    use ReceivesEvents;

    /**
     * Traite tout ce qui est dans cette file, relances comprises et sans leur attente.
     *
     * @return int le nombre d'essais
     */
    private static function runJobs(string $queue): int
    {
        for ($attempts = 0; self::waitingIn($queue) > 0; ++$attempts) {
            self::assertLessThan(30, $attempts, 'Des relances sans fin.');
            self::runOneJob($queue);
        }

        return $attempts;
    }

    private static function runOneJob(string $queue): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE messenger_messages SET available_at = '2000-01-01' WHERE queue_name = ?", [$queue]);
        $worker = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));

        self::assertSame(0, $worker->execute(['receivers' => [$queue], '--limit' => 1, '--time-limit' => 5]), $worker->getDisplay());
    }

    private static function waitingIn(string $queue): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM messenger_messages WHERE queue_name = ?', [$queue]);
    }

    private static function bank(): SimulatedBank
    {
        return self::getContainer()->get(SimulatedBank::class);
    }

    /** Le montant et la réservation sont connus, et la demande attend dans « bank_requests ». */
    private static function askable(string $orderId): void
    {
        self::ports()->preparePayment->amount($orderId, 1600);
        self::ports()->preparePayment->reservation($orderId);
    }
}
