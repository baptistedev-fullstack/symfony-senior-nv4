<?php

namespace App\Tests\Messaging;

use App\Application\Transaction;
use App\Infrastructure\Persistence\DoctrineTransaction;
use App\Tests\Support\InterruptedTransaction;
use App\Tests\Support\PaymentState;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as DriverError;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * En cas de panne : tout, ou rien. Puis la reprise finit le travail, et rien n'est jamais perdu.
 */
final class FailureTest extends KernelTestCase
{
    use ReceivesEvents;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const RESERVED = ['orderId' => self::ORDER];

    private InterruptedTransaction $transaction;

    /** Le montant est déjà connu : la réservation, reçue dans ces tests, fait interroger la banque. */
    protected function setUp(): void
    {
        $this->transaction = new InterruptedTransaction(new DoctrineTransaction(self::getContainer()->get(EntityManagerInterface::class)), self::state(...));
        self::getContainer()->set(Transaction::class, $this->transaction);
        self::ports()->preparePayment->amount(self::ORDER, 1600);
    }

    #[TestWith([false], 'dans la transaction du cas d’usage')]
    #[TestWith([true], 'dans le handler, le cas d’usage fini')]
    public function testAFailureAfterTheRequestLeavesNothing(bool $afterItsEnd): void
    {
        $this->transaction->afterItsEnd = $afterItsEnd;
        $this->transaction->failuresLeft = 1;
        self::queue('stock.reserved.v1', self::RESERVED);

        self::work('stock', limit: 1);

        // Tout était écrit au moment de la panne : c'est bien la transaction qui a tout effacé.
        self::assertSame([['asked'], ['job.ask_bank.v1']], [$this->transaction->stateAtFailure?->payments, $this->transaction->stateAtFailure?->jobs]);
        self::assertEquals(new PaymentState(['waiting']), self::state());

        // Le même message revient, et l'inbox ne le prend pas pour un doublon.
        self::work('stock');
        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1'], inbox: 1), self::state());
    }

    /** L'événement publié et le travail interne partent ensemble, avec l'échec et le remboursement dû. */
    public function testAFailureWhileSettlingLeavesNeitherEventNorJob(): void
    {
        self::ports()->preparePayment->reservation(self::ORDER);
        self::emptyQueues();
        $this->transaction->failuresLeft = 1;
        $settle = fn () => self::ports()->settlePayment->received(self::ORDER, 'banque-1', 1600, new \DateTimeImmutable('2100-01-01 UTC'));

        try {
            $settle();
            self::fail('Panne attendue');
        } catch (\RuntimeException $failure) {
            self::assertSame('Panne après l’envoi.', $failure->getMessage());
        }

        $settled = new PaymentState(['failed, due'], ['payment.failed.v1'], ['job.refund_payment.v1']);
        self::assertEquals($settled, $this->transaction->stateAtFailure);
        self::assertEquals(new PaymentState(['asked']), self::state());

        $settle();
        self::assertEquals($settled, self::state());
    }

    /** L'annonce « à payer » et le contrôle de sa date limite partent ensemble, ou pas du tout. */
    public function testAFailureWhileOpeningLeavesNeitherEventNorCheck(): void
    {
        self::ports()->preparePayment->reservation(self::ORDER);
        self::emptyQueues();
        $this->transaction->failuresLeft = 1;
        $open = fn () => self::ports()->settlePayment->opened(self::ORDER, 'banque-1', 'http://127.0.0.1:8085/payer/banque-1');

        try {
            $open();
            self::fail('Panne attendue');
        } catch (\RuntimeException $failure) {
            self::assertSame('Panne après l’envoi.', $failure->getMessage());
        }

        $opened = new PaymentState(['open'], ['payment.requested.v1'], ['job.check_deadline.v1']);
        self::assertEquals($opened, $this->transaction->stateAtFailure);
        self::assertEquals(new PaymentState(['asked']), self::state());

        $open();
        self::assertEquals($opened, self::state());
    }

    /** @param array<string, mixed>|string $body */
    #[TestWith(['order.placed.v1', '{"orderId": "0197a3c2'], 'JSON coupé')]
    #[TestWith(['order.placed.v1', ['orderId' => self::ORDER]], 'propriété absente')]
    #[TestWith(['order.placed.v1', ['orderId' => self::ORDER, 'totalCents' => 16.5]], 'centimes à virgule')]
    #[TestWith(['order.placed.v1', ['orderId' => self::ORDER, 'totalCents' => 0]], 'montant nul')]
    #[TestWith(['order.placed.v1', ['orderId' => 'abc', 'totalCents' => 1600]], 'commande qui n’est pas un UUID')]
    #[TestWith(['order.placed.v1', ''], 'corps vide')]
    #[TestWith(['order.placed.v1', "\xFF\x00"], 'corps que PostgreSQL ne peut pas garder')]
    #[TestWith(['order.cancelled.v1', self::RESERVED, "\xFF"], 'identifiant que PostgreSQL ne peut pas garder')]
    #[TestWith(['order.nouveau.v2', self::RESERVED], 'type inconnu, de la famille de son auteur')]
    #[TestWith(['order.placed.v1[]', '[]'], 'liste, alors qu’un message est un objet')]
    public function testAnUnreadableMessageEndsInFailedAndTheNextIsHandled(string $type, array|string $body, ?string $messageId = null): void
    {
        self::queue($type, $body, $messageId);
        // Le même auteur : la suite vient de Commande aussi.
        self::queue('order.placed.v1', ['orderId' => '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16', 'totalCents' => 800]);

        self::assertNotNull(self::work('orders'));

        self::assertEquals(new PaymentState(['waiting', 'waiting'], inbox: 1, failed: 1), self::state());
        // Rejouer ne le rend pas valable, mais ne doit pas le perdre : quelqu'un doit pouvoir l'examiner.
        $this->assertReplayedAndKept($type);
    }

    /** Commande n'annule qu'une commande payée. L'auteur est le bon : c'est une anomalie, gardée. */
    public function testCancellingAnUnpaidOrderEndsInFailedAndStaysThere(): void
    {
        self::receive('order.cancelled.v1', ['orderId' => self::ORDER]);

        self::assertEquals(new PaymentState(['waiting'], failed: 1), self::state());
        $this->assertReplayedAndKept('order.cancelled.v1');
    }

    public function testAMessageSetAsideIsHandledWhenReplayed(): void
    {
        // Le premier essai et ses cinq relances.
        $this->transaction->failuresLeft = 6;
        self::receive('stock.reserved.v1', self::RESERVED);
        self::assertSame(0, $this->transaction->failuresLeft);
        self::assertEquals(new PaymentState(['waiting'], failed: 1), self::state());

        self::retryFailed();

        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1'], inbox: 1), self::state());
    }

    /** Bien plus que cinq relances : le message attend le retour de la base, et « failed » reste vide. */
    public function testALongDatabaseCutLosesNothing(): void
    {
        $this->transaction->failure = new ConnectionException(DriverError::new(new \PDOException('server closed the connection unexpectedly')), null);
        $this->transaction->failuresLeft = 20;
        self::queue('stock.reserved.v1', self::RESERVED);

        self::work('stock');

        self::assertSame(0, $this->transaction->failuresLeft);
        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1'], inbox: 1), self::state());
    }

    public function testRetriesWaitLongerAndLonger(): void
    {
        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.incoming');
        $afterRetries = static fn (int $count): Envelope => new Envelope(new \stdClass(), [new RedeliveryStamp($count)]);

        foreach ([500, 1000, 2000, 4000, 8000] as $retries => $delay) {
            self::assertTrue($strategy->isRetryable($afterRetries($retries)));
            // Symfony ajoute au plus 10 % de hasard, pour que des échecs simultanés ne reviennent pas ensemble.
            self::assertEqualsWithDelta($delay, $strategy->getWaitingTime($afterRetries($retries)), $delay / 10 + 1);
        }
        self::assertFalse($strategy->isRetryable($afterRetries(5)));
    }

    private function assertReplayedAndKept(string $type): void
    {
        $before = self::state();
        $failed = $this->failed();
        self::assertSame([$type], array_values($failed));

        self::retryFailed();

        self::assertEquals($before, self::state());
        self::assertSame([$type], array_values($this->failed()));
        // Un échec réécrit le message sous un nouvel identifiant : il a bien été rejoué.
        self::assertNotSame(array_keys($failed), array_keys($this->failed()));
    }

    /**
     * @return array<int, string> le type de chaque message mis de côté, par identifiant
     */
    private function failed(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllKeyValue("SELECT id, headers::json->>'type' FROM messenger_messages WHERE queue_name = 'failed'");
    }
}
