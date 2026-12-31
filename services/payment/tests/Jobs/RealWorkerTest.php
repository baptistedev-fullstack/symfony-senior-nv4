<?php

namespace App\Tests\Jobs;

use App\Tests\Support\PaymentState;
use App\Tests\Support\Ports;
use App\Tests\Support\Race\RaceTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;

/**
 * Le vrai worker, dans son propre processus et sans doublure, devant une fausse banque sur un vrai port.
 */
#[SkipDatabaseRollback]
final class RealWorkerTest extends RaceTestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const PORT = 8086;

    /** @var list<Process> */
    private array $processes = [];
    private string $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'banque');
    }

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            $process->stop(0);
        }
        unlink($this->log);

        parent::tearDown();
    }

    /** Pendant un appel lent, ni transaction ni verrou : le webhook et l'annulation passent. */
    public function testNothingIsHeldDuringASlowCall(): void
    {
        $this->prepare('bank_requests');
        $this->startBank('slow');
        $worker = $this->startWorker('bank_requests');
        $this->waitForRequests(1, $worker);

        self::assertSame(['idle'], $this->connection->fetchFirstColumn("SELECT DISTINCT state FROM pg_stat_activity WHERE application_name = 'travaux'"));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM pg_locks JOIN pg_stat_activity USING (pid) WHERE application_name = 'travaux'"));
        // NOWAIT échoue si la ligne est tenue.
        self::assertSame('asked', $this->connection->fetchOne('SELECT status FROM payment WHERE order_id = ? FOR UPDATE NOWAIT', [self::ORDER]));

        self::assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
        self::assertSame(['open'], $this->end()->payments);
    }

    /**
     * Le worker meurt alors que la banque a répondu et que rien n'est enregistré. Le travail revient après une minute,
     * et la banque reçoit exactement la même demande.
     *
     * @param list<string> $outbox
     * @param list<string> $jobs
     */
    #[TestWith(['bank_requests', 'asked', 'open', ['payment.requested.v1'], ['job.check_deadline.v1']])]
    #[TestWith(['bank_refunds', 'paid, due', 'paid, done', ['payment.refunded.v1'], []])]
    public function testAWorkerKilledBeforeRecordingTheAnswer(string $queue, string $before, string $after, array $outbox, array $jobs): void
    {
        $this->prepare($queue);
        $this->startBank('ok', 'ok');
        // Le verrou du test arrête le worker entre la réponse de la banque et son enregistrement.
        $this->connection->beginTransaction();
        $this->connection->executeQuery('SELECT order_id FROM payment FOR UPDATE');
        $worker = $this->startWorker($queue);
        $this->waitForRequests(1, $worker);
        $this->waitForLock();
        $worker->signal(\SIGKILL);
        $worker->wait();
        $this->connection->rollBack();
        self::assertSame([$before], $this->end()->payments);

        // Pris il y a 50 s : un autre worker pourrait encore y travailler. Après 60 s, il est mort.
        $this->takenAgo(50);
        $this->finish($this->startWorker($queue, seconds: 1));
        self::assertCount(1, $this->requests());
        $this->takenAgo(61);
        $this->finish($this->startWorker($queue));

        self::assertEquals(new PaymentState([$after], $outbox, $jobs), $this->end());
        [$first, $second] = $this->requests();
        self::assertSame($first, $second);
    }

    /** Le même sort pour la file « jobs » : sans son délai de reprise, le travail attendrait une heure. */
    public function testAWorkerKilledBeforeDecidingGivesItsJobBack(): void
    {
        $ports = self::getContainer()->get(Ports::class);
        $ports->preparePayment->amount(self::ORDER, 1600);
        $ports->preparePayment->reservation(self::ORDER);
        $ports->settlePayment->opened(self::ORDER, 'banque-1', 'http://127.0.0.1:8085/payer/banque-1');
        // La limite est passée, et il ne reste que son contrôle à faire.
        $this->connection->executeStatement("UPDATE payment SET deadline = '2000-01-01'");
        $this->connection->executeStatement("DELETE FROM messenger_messages WHERE queue_name <> 'jobs'");
        $this->connection->executeStatement("UPDATE messenger_messages SET available_at = '2000-01-01'");
        $this->connection->beginTransaction();
        $this->connection->executeQuery('SELECT order_id FROM payment FOR UPDATE');
        $worker = $this->startWorker('jobs');
        $this->waitForLock();
        $worker->signal(\SIGKILL);
        $worker->wait();
        $this->connection->rollBack();

        $this->takenAgo(50);
        $this->finish($this->startWorker('jobs', seconds: 1));
        self::assertSame(['open'], $this->end()->payments);
        $this->takenAgo(61);
        $this->finish($this->startWorker('jobs'));

        self::assertEquals(new PaymentState(['failed'], ['payment.failed.v1']), $this->end());
    }

    /** La date limite voyage avec la demande : ni un redémarrage, ni un autre réglage ne la changent. */
    public function testTheSameRequestAfterARestartWithAnotherDelay(): void
    {
        $this->prepare('bank_requests');
        $this->startBank('cut', 'ok');
        $this->finish($this->startWorker('bank_requests'));
        self::assertSame(['asked'], $this->end()->payments);

        $this->connection->executeStatement("UPDATE messenger_messages SET available_at = '2000-01-01'");
        $this->finish($this->startWorker('bank_requests', delay: 'PT1M'));

        [$first, $second] = $this->requests();
        self::assertSame($first, $second);
        self::assertSame(['open'], $this->end()->payments);
    }

    /** Ni attente sans fin, ni jeton envoyé ailleurs : la demande revient dans la file pour sa première relance. */
    #[TestWith(['cut'])]
    #[TestWith(['hold'])]
    #[TestWith(['302'])]
    public function testABankThatDoesNotAnswerIsAskedAgainLater(string $answer): void
    {
        $this->prepare('bank_requests');
        $this->startBank($answer, 'ok');
        $start = microtime(true);
        $this->finish($this->startWorker('bank_requests'));

        self::assertLessThan(10, microtime(true) - $start);
        self::assertCount(1, $this->requests());
        self::assertSame(['asked'], $this->end()->payments);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'bank_requests' AND delivered_at IS NULL AND headers LIKE '%RedeliveryStamp%'"));
    }

    /** Deux envois du même webhook au même instant, dans deux processus : le second attend le premier, puis se sait en double. */
    public function testTwoIdenticalWebhooksAtTheSameTimeCountOnce(): void
    {
        for ($round = 1; $round <= 5; ++$round) {
            $this->removeEverything();
            // Le test tient le même identifiant sans l'enregistrer : les deux processus attendent de savoir.
            $this->connection->beginTransaction();
            $this->connection->executeStatement("INSERT INTO webhook_event (fingerprint, received_at) VALUES (?, '2026-12-28')", [hash('sha256', 'webhook-1')]);

            $this->race(self::ORDER, 'webhook', 'webhook');

            self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM webhook_event'));
            self::assertSame(['job.record_bank_answer.v1'], PaymentState::read($this->connection)->jobs, "Tour $round");
        }
    }

    protected function openTheLock(): void
    {
        $this->connection->rollBack();
    }

    /** Laisse dans la file la demande de paiement, ou celle de remboursement. */
    private function prepare(string $queue): void
    {
        $ports = self::getContainer()->get(Ports::class);
        $ports->preparePayment->amount(self::ORDER, 1600);
        $ports->preparePayment->reservation(self::ORDER);
        if ('bank_refunds' === $queue) {
            $ports->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable());
            $ports->settlePayment->cancelled(self::ORDER);
            $this->connection->executeStatement("DELETE FROM messenger_messages WHERE queue_name <> 'bank_refunds'");
        }
    }

    private function startBank(string ...$answers): void
    {
        $bank = new Process([\PHP_BINARY, \dirname(__DIR__).'/Support/fake-bank.php', (string) self::PORT, $this->log, ...$answers], timeout: 90);
        $this->processes[] = $bank;
        $bank->start();
        $bank->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'prête'));
    }

    /** L'environnement « dev » n'a aucune doublure ; seule la base est celle des tests. */
    private function startWorker(string $queue, string $delay = 'PT15M', int $seconds = 20): Process
    {
        $database = (string) $this->connection->fetchOne('SELECT current_database()');
        $worker = new Process([\PHP_BINARY, 'bin/console', 'messenger:consume', $queue, '--limit=1', '--time-limit='.$seconds, '-vv'], \dirname(__DIR__, 2), [
            'APP_ENV' => 'dev',
            'PGAPPNAME' => 'travaux',
            'DATABASE_URL' => (string) preg_replace('~/payment\?~', "/$database?", (string) $_SERVER['DATABASE_URL']),
            'PAYMENT_DELAY' => $delay,
            'BANK_INTERNAL_URL' => 'http://127.0.0.1:'.self::PORT,
        ], timeout: 60);
        $this->processes[] = $worker;
        $worker->start();

        return $worker;
    }

    private function finish(Process $worker): void
    {
        self::assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());
    }

    private function waitForRequests(int $count, Process $worker): void
    {
        for ($wait = 0; \count($this->requests()) < $count; ++$wait) {
            self::assertTrue($wait < 1000 && $worker->isRunning(), $worker->getOutput().$worker->getErrorOutput());
            usleep(10_000);
        }
    }

    private function waitForLock(): void
    {
        for ($wait = 0; $wait < 1000; ++$wait) {
            $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()');
            if (false !== $this->connection->fetchOne("SELECT 1 FROM pg_stat_activity WHERE application_name = 'travaux' AND wait_event_type = 'Lock'")) {
                return;
            }
            usleep(10_000);
        }
        self::fail('Le worker n’attend pas le verrou.');
    }

    private function takenAgo(int $seconds): void
    {
        self::assertSame(1, $this->connection->executeStatement("UPDATE messenger_messages SET delivered_at = (now() AT TIME ZONE 'UTC') - make_interval(secs => ?) WHERE delivered_at IS NOT NULL", [$seconds]));
    }

    private function end(): PaymentState
    {
        return PaymentState::read($this->connection);
    }

    /** @return list<string> chaque demande : son adresse, sa clé et son corps */
    private function requests(): array
    {
        return file($this->log) ?: [];
    }
}
