<?php

namespace App\Tests\Jobs;

use App\Domain\FailureReason;
use App\Domain\PaymentStatus;
use App\Infrastructure\Jobs\AskBank;
use App\Tests\Support\PaymentState;
use App\Tests\Support\RunsJobs;
use App\Tests\Support\SimulatedBank;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Retry\RetryStrategyInterface;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Les travaux internes, de la file jusqu'à la base, avec la vraie commande du worker et une banque simulée.
 */
final class BankJobsTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use RunsJobs;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    protected function setUp(): void
    {
        self::mockTime('2026-12-28 12:00:00 UTC');
        // Un worker vide le journal entre deux messages : ici, on le relit après.
        self::getContainer()->get(TestHandler::class)->setSkipReset(true);
    }

    public function testTheBankOpensThePayment(): void
    {
        self::askable(self::ORDER);

        self::assertSame(1, self::runJobs('bank_requests'));

        self::assertEquals(new PaymentState(['open'], ['payment.requested.v1'], ['job.check_deadline.v1']), self::state());
        self::assertSame('banque-1', self::ports()->read(self::ORDER)->bankId());
    }

    /** Un essai et six relances, puis un seul échec annoncé. La demande abandonnée n'encombre pas « failed ». */
    #[TestWith([null], 'banque arrêtée')]
    #[TestWith([503], 'banque en erreur')]
    #[TestWith([422], 'demande refusée')]
    #[TestWith([401], 'jeton refusé')]
    public function testAnUnreachableBankEndsInOneFailure(?int $status): void
    {
        self::askable(self::ORDER);
        self::bank()->isDown = null === $status;
        self::bank()->answers = null === $status ? [] : array_fill(0, 7, new MockResponse('', ['http_code' => $status]));

        self::assertSame(7, self::runJobs('bank_requests'));
        self::assertCount(7, self::bank()->requests);
        self::assertEquals(new PaymentState(['asked'], jobs: ['job.abandon_payment.v1']), self::state());

        // Après la dernière relance, l'abandon qui attend porte le nom de la classe AskBank : la renommer le perdrait.
        preg_match_all('/App(?:\\\\+\w+)+/', (string) self::getContainer()->get(Connection::class)->fetchOne("SELECT headers FROM messenger_messages WHERE queue_name = 'jobs'"), $classes);
        self::assertContains(AskBank::class, array_map(static fn (string $name): string => (string) preg_replace('/\\\\+/', '\\', $name), $classes[0]));

        self::assertSame(1, self::runJobs('jobs'));
        self::assertEquals(new PaymentState(['failed'], ['payment.failed.v1']), self::state());
        self::assertSame(FailureReason::Unreachable, self::ports()->read(self::ORDER)->reason());
        // L'erreur est au journal, sans le jeton.
        self::assertTrue(self::getContainer()->get(TestHandler::class)->hasCriticalRecords());
        self::assertStringContainsString('POST /api/payments', self::log());
        self::assertStringNotContainsString('jeton-des-essais', self::log());
    }

    /** La réponse s'est perdue, mais le client a trouvé la page et payé : son argent lui revient. */
    public function testMoneyAcceptedByABankThoughtUnreachableIsRefunded(): void
    {
        self::askable(self::ORDER);
        self::bank()->isDown = true;
        self::runJobs('bank_requests');
        self::runJobs('jobs');
        self::bank()->isDown = false;
        self::bank()->requests = [];

        self::ports()->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable('2026-12-28 12:03:00 UTC'));
        self::runJobs('bank_refunds');

        self::assertSame(['refund-'.self::ORDER], array_column(self::bank()->requests, 'key'));
        self::assertEquals(new PaymentState(['failed, done'], ['payment.failed.v1', 'payment.refunded.v1']), self::state());
    }

    /** Le contrôle attend la seconde qui suit la limite. Arrivé trop tôt, il ne ferme rien. */
    public function testTheDeadlineClosesThePayment(): void
    {
        self::mockTime('2026-12-28 12:00:00.250000 UTC');
        self::askable(self::ORDER);
        $before = microtime(true);
        self::runJobs('bank_requests');
        // De 12:00:00,25 à 12:15:01, en millisecondes : à la limite même, le contrôle ne fermerait rien, et n'a lieu qu'une fois.
        self::assertStringContainsString('{"delay":900750}', (string) self::getContainer()->get(Connection::class)->fetchOne("SELECT replace(headers, chr(92), '') FROM messenger_messages WHERE queue_name = 'jobs'"));
        // La file attend vraiment ce temps, compté depuis l'enregistrement.
        self::assertEqualsWithDelta($before + 900.75, self::dueAt('job.check_deadline.v1'), 5);

        self::mockTime('2026-12-28 12:15:01 UTC');
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['failed'], ['payment.requested.v1', 'payment.failed.v1']), self::state());
        self::assertSame(FailureReason::Expired, self::ports()->read(self::ORDER)->reason());
    }

    /** La banque revient après la limite : le paiement s'ouvre, puis se ferme aussitôt et le stock est rendu. */
    public function testAPaymentOpenedTooLateIsClosedAtOnce(): void
    {
        self::askable(self::ORDER);
        self::mockTime('2026-12-28 13:00:00 UTC');
        self::runJobs('bank_requests');

        self::assertLessThanOrEqual(microtime(true) + 1, self::dueAt('job.check_deadline.v1'));
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['failed'], ['payment.requested.v1', 'payment.failed.v1']), self::state());
    }

    /**
     * Une horloge qui recule, ou une seconde machine en retard : le contrôle trouve la limite pas encore passée. Il se
     * reprogramme au lieu de se perdre, et attend au moins une seconde pour ne pas tourner en rond.
     */
    #[TestWith(['12:14:00', 61000], 'une minute trop tôt')]
    #[TestWith(['12:15:00.999', 1000], 'pendant la seconde de la limite')]
    public function testACheckThatComesTooEarlyIsScheduledAgain(string $early, int $delay): void
    {
        self::askable(self::ORDER);
        self::runJobs('bank_requests');
        self::mockTime("2026-12-28 $early UTC");

        self::runOneJob('jobs');

        self::assertEquals(new PaymentState(['open'], ['payment.requested.v1'], ['job.check_deadline.v1']), self::state());
        self::assertStringContainsString("{\"delay\":$delay}", (string) self::getContainer()->get(Connection::class)->fetchOne("SELECT replace(headers, chr(92), '') FROM messenger_messages WHERE queue_name = 'jobs'"));

        self::mockTime('2026-12-28 12:15:01 UTC');
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['failed'], ['payment.requested.v1', 'payment.failed.v1']), self::state());
    }

    /** Un paiement déjà décidé ne demande plus de contrôle. */
    public function testACheckOfADecidedPaymentIsNotScheduledAgain(): void
    {
        self::askable(self::ORDER);
        self::runJobs('bank_requests');
        self::ports()->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable('2026-12-28 12:01:00 UTC'));

        self::assertSame(1, self::runJobs('jobs'));

        self::assertSame([], self::state()->jobs);
    }

    #[TestWith([null], 'banque arrêtée')]
    #[TestWith([409], 'demande refusée')]
    public function testARefundIsRetriedThenKeptInFailed(?int $status): void
    {
        self::paid(self::ORDER);
        self::ports()->settlePayment->cancelled(self::ORDER);
        self::bank()->isDown = null === $status;
        self::bank()->answers = null === $status ? [] : array_fill(0, 14, new MockResponse('', ['http_code' => $status]));

        self::assertSame(14, self::runJobs('bank_refunds'));
        self::assertEquals(new PaymentState(['paid, due'], failed: 1), self::state());
        self::assertCount(1, array_unique(array_column(self::bank()->requests, 'body')));

        // La panne finie, quelqu'un rejoue ce qui a été mis de côté.
        self::bank()->isDown = false;
        self::retryFailed();
        self::assertEquals(new PaymentState(['paid, done'], ['payment.refunded.v1']), self::state());
    }

    /**
     * Le calcul des attentes, sans attendre.
     *
     * @param list<int> $seconds
     */
    #[TestWith(['bank_requests', [2, 4, 8, 16, 32, 60], 122])]
    #[TestWith(['bank_refunds', [2, 4, 8, 16, 32, 64, 128, 256, 512, 600, 600, 600, 600], 3422])]
    #[TestWith(['jobs', [1, 2, 4, 8, 16], 31])]
    public function testRetriesWaitLongerAndLonger(string $queue, array $seconds, int $total): void
    {
        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.'.$queue);
        self::assertInstanceOf(RetryStrategyInterface::class, $strategy);
        $afterRetries = static fn (int $count): Envelope => new Envelope(new \stdClass(), [new RedeliveryStamp($count)]);

        self::assertSame($total, array_sum($seconds));
        foreach ($seconds as $retries => $wait) {
            self::assertTrue($strategy->isRetryable($afterRetries($retries)));
            // Symfony ajoute au plus 10 % de hasard.
            self::assertEqualsWithDelta(1000 * $wait, $strategy->getWaitingTime($afterRetries($retries)), 100 * $wait + 1);
        }
        self::assertFalse($strategy->isRetryable($afterRetries(\count($seconds))));
    }

    /** Redistribué après l'abandon, car son worker était mort : la banque répond, mais tout est déjà décidé. */
    public function testAReplayedAskAfterAbandonDoesNothing(): void
    {
        self::askable(self::ORDER);
        $deadline = self::ports()->read(self::ORDER)->deadline() ?? throw new \LogicException();
        self::bank()->isDown = true;
        self::runJobs('bank_requests');
        self::runJobs('jobs');
        self::bank()->isDown = false;
        $end = self::state();

        self::getContainer()->get('job.bus')->dispatch(new AskBank(self::ORDER, 1600, $deadline));
        self::runJobs('bank_requests');

        self::assertEquals($end, self::state());
        // Le paiement ouvert à la banque est noté : si le client le règle, il sera remboursé.
        self::assertSame('banque-1', self::ports()->read(self::ORDER)->bankId());
    }

    /** La réponse à une vieille demande arrive après l'abandon, décidé pendant l'appel. */
    public function testTheBankAnswersAfterTheAbandon(): void
    {
        self::askable(self::ORDER);
        self::bank()->meanwhile = static fn () => self::ports()->settlePayment->abandoned(self::ORDER);

        self::runJobs('bank_requests');

        self::assertEquals(new PaymentState(['failed'], ['payment.failed.v1']), self::state());
        self::assertSame('banque-1', self::ports()->read(self::ORDER)->bankId());
    }

    /** Le client est plus rapide que la réponse de l'API. */
    public function testThePaidWebhookArrivesBeforeTheAnswer(): void
    {
        self::askable(self::ORDER);
        self::bank()->meanwhile = static fn () => self::ports()->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable('2026-12-28 12:00:01 UTC'));

        self::runJobs('bank_requests');

        self::assertEquals(new PaymentState(['paid'], ['payment.succeeded.v1']), self::state());
    }

    /** Payé puis annulé alors que la demande est encore relancée : un remboursement, et la relance n'y change rien. */
    public function testTheOrderIsCancelledDuringARetry(): void
    {
        self::askable(self::ORDER);
        self::bank()->answers = [SimulatedBank::cut()];
        self::runOneJob('bank_requests');
        self::bank()->meanwhile = static function (): void {
            self::ports()->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable('2026-12-28 12:00:01 UTC'));
            self::ports()->settlePayment->cancelled(self::ORDER);
        };

        self::runJobs('bank_requests');
        self::assertEquals(new PaymentState(['paid, due'], ['payment.succeeded.v1'], ['job.refund_payment.v1']), self::state());

        self::runJobs('bank_refunds');
        self::assertEquals(new PaymentState(['paid, done'], ['payment.succeeded.v1', 'payment.refunded.v1']), self::state());
    }

    /** La banque ouvre un second paiement pour la même commande : rien ne change, l'erreur va au journal. */
    public function testAnotherBankPaymentChangesNothing(): void
    {
        self::askable(self::ORDER);
        self::bank()->answers = [SimulatedBank::cut()];
        self::runOneJob('bank_requests');
        self::ports()->settlePayment->opened(self::ORDER, 'banque-1', 'http://127.0.0.1:8085/payer/banque-1');
        self::emptyQueue('jobs');
        self::bank()->answers = array_map(static fn () => new JsonMockResponse(['id' => 'banque-2', 'url' => 'http://127.0.0.1:8085/payer/banque-2']), range(1, 6));

        self::runJobs('bank_requests');
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['open'], ['payment.requested.v1']), self::state());
        self::assertStringContainsString('ContradictoryAnswer', self::log());
    }

    public function testCancellingTwiceRefundsOnce(): void
    {
        self::paid(self::ORDER);

        self::receive('order.cancelled.v1', ['orderId' => self::ORDER]);
        self::runJobs('bank_refunds');
        self::receive('order.cancelled.v1', ['orderId' => self::ORDER]);
        self::runJobs('bank_refunds');

        self::assertCount(1, self::bank()->requests);
        self::assertEquals(new PaymentState(['paid, done'], ['payment.refunded.v1'], inbox: 2), self::state());
    }

    /** PostgreSQL redonne le travail d'un worker mort : chacun, fait deux fois, n'a qu'un effet. */
    #[TestWith(['bank_requests', 'open'])]
    #[TestWith(['bank_refunds', 'paid, done'])]
    public function testAJobDoneTwiceHasOneEffect(string $queue, string $end): void
    {
        if ('bank_requests' === $queue) {
            self::askable(self::ORDER);
        } else {
            self::paid(self::ORDER);
            self::ports()->settlePayment->cancelled(self::ORDER);
        }
        self::getContainer()->get(Connection::class)->executeStatement(<<<'SQL'
            INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at)
            SELECT body, headers, queue_name, created_at, available_at FROM messenger_messages
            SQL);

        self::assertSame(2, self::runJobs($queue));

        self::assertCount(2, self::bank()->requests);
        self::assertSame([$end], self::state()->payments);
        self::assertCount(1, self::state()->outbox);
        self::assertCount('bank_requests' === $queue ? 1 : 0, self::state()->jobs);
    }

    /** Un appel peut durer cinq secondes. */
    public function testNoTransactionIsOpenDuringTheCall(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $outside = $connection->getTransactionNestingLevel();
        $during = [];
        foreach (['bank_requests', 'bank_refunds'] as $queue) {
            self::bank()->meanwhile = static function () use (&$during, $connection): void {
                $during[] = $connection->getTransactionNestingLevel();
            };
            if ('bank_requests' === $queue) {
                self::askable(self::ORDER);
            } else {
                self::ports()->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable('2026-12-28 12:01:00 UTC'));
                self::ports()->settlePayment->cancelled(self::ORDER);
            }
            self::runJobs($queue);
        }

        self::assertSame([$outside, $outside], $during);
        self::assertSame(PaymentStatus::Paid, self::ports()->read(self::ORDER)->status());
    }

    private static function emptyQueue(string $queue): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM messenger_messages WHERE queue_name = ?', [$queue]);
    }

    /** L'heure, en secondes, où la file donnera ce travail. */
    private static function dueAt(string $type): float
    {
        $at = self::getContainer()->get(Connection::class)->fetchOne("SELECT available_at FROM messenger_messages WHERE headers::json->>'type' = ?", [$type]);

        return (float) (new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')))->format('U.u');
    }

    private static function log(): string
    {
        return implode("\n", array_map(static fn ($record): string => $record->message.' '.print_r(array_map(static fn (mixed $value): string => $value instanceof \Throwable ? (string) $value : (string) json_encode($value), $record->context), true), self::getContainer()->get(TestHandler::class)->getRecords()));
    }
}
