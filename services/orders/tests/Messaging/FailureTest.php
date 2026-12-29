<?php

namespace App\Tests\Messaging;

use App\Application\Transaction;
use App\Domain\Order;
use App\Infrastructure\Persistence\DoctrineTransaction;
use App\Tests\Support\InterruptedTransaction;
use App\Tests\Support\OrderState;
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

    private const ABSENT = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16';

    private InterruptedTransaction $transaction;
    private Order $order;

    protected function setUp(): void
    {
        $this->transaction = new InterruptedTransaction(new DoctrineTransaction(self::getContainer()->get(EntityManagerInterface::class)), self::state(...));
        self::getContainer()->set(Transaction::class, $this->transaction);
        $this->order = self::order();
    }

    #[TestWith([false], 'dans la transaction du cas d’usage')]
    #[TestWith([true], 'dans le handler, le cas d’usage fini')]
    public function testAFailureAfterTheAnswerLeavesNothing(bool $afterItsEnd): void
    {
        $this->transaction->afterItsEnd = $afterItsEnd;
        $this->transaction->failuresLeft = 1;
        self::queue('payment.succeeded.v1', $this->paid());

        self::work(limit: 1);

        // Tout était écrit au moment de la panne : c'est bien la transaction qui a tout effacé.
        self::assertSame([['confirmed'], ['order.confirmed.v1']], [$this->transaction->stateAtFailure?->orders, $this->transaction->stateAtFailure?->outbox]);
        self::assertEquals(new OrderState(['checking']), self::state());

        // Le même message revient, et l'inbox ne le prend pas pour un doublon.
        self::work();
        self::assertEquals(new OrderState(['confirmed'], ['order.confirmed.v1'], inbox: 1), self::state());
    }

    /** @param array<string, mixed>|string $body */
    #[TestWith(['stock.refused.v1', '{"orderId": "0197a3c2'], 'JSON coupé')]
    #[TestWith(['stock.refused.v1', ['orderId' => self::ABSENT]], 'propriété absente')]
    #[TestWith(['stock.refused.v1', ['orderId' => self::ABSENT, 'shortages' => [['ref' => 'TASSE', 'wanted' => 2]]]], 'manque sans disponible')]
    #[TestWith(['stock.refused.v1', ''], 'corps vide')]
    #[TestWith(['stock.refused.v1', "\xFF\x00"], 'corps que PostgreSQL ne peut pas garder')]
    #[TestWith(['stock.refused.v1', ['orderId' => self::ABSENT, 'shortages' => []], "\xFF"], 'identifiant que PostgreSQL ne peut pas garder')]
    #[TestWith(['stock.nouveau.v2', ['orderId' => self::ABSENT]], 'type inconnu, de la famille de son auteur')]
    #[TestWith(['stock.refused.v1[]', '[]'], 'liste, alors qu’un message est un objet')]
    public function testAnUnreadableMessageEndsInFailedAndTheNextIsHandled(string $type, array|string $body, ?string $messageId = null): void
    {
        self::queue($type, $body, $messageId);
        self::queue('stock.refused.v1', ['orderId' => $this->order->id, 'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 0]]]);

        self::assertNotNull(self::work('stock'));

        self::assertEquals(new OrderState(['refused'], ['order.refused.v1'], inbox: 1, failed: 1), self::state());
        // Rejouer ne le rend pas lisible, mais ne doit pas le perdre : quelqu'un doit pouvoir l'examiner.
        $this->assertReplayedAndKept($type);
    }

    /** Une réponse contraire n'est pas un faux : l'auteur est le bon, le message est gardé. */
    public function testAContradictoryAnswerEndsInFailedAndStaysThere(): void
    {
        self::receive('stock.refused.v1', ['orderId' => $this->order->id, 'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 0]]]);

        self::receive('payment.succeeded.v1', $this->paid());

        self::assertEquals(new OrderState(['refused'], ['order.refused.v1'], inbox: 1, failed: 1), self::state());
        $this->assertReplayedAndKept('payment.succeeded.v1');
    }

    public function testAMessageSetAsideIsHandledWhenReplayed(): void
    {
        // Le premier essai et ses cinq relances.
        $this->transaction->failuresLeft = 6;
        self::receive('payment.succeeded.v1', $this->paid());
        self::assertSame(0, $this->transaction->failuresLeft);
        self::assertEquals(new OrderState(['checking'], failed: 1), self::state());

        self::retryFailed();

        self::assertEquals(new OrderState(['confirmed'], ['order.confirmed.v1'], inbox: 1), self::state());
    }

    /** @return array<string, mixed> */
    private function paid(): array
    {
        return ['orderId' => $this->order->id, 'amountCents' => 1600];
    }

    /** Bien plus que cinq relances : le message attend le retour de la base, et « failed » reste vide. */
    public function testALongDatabaseCutLosesNothing(): void
    {
        $this->transaction->failure = new ConnectionException(DriverError::new(new \PDOException('server closed the connection unexpectedly')), null);
        $this->transaction->failuresLeft = 20;
        self::queue('payment.succeeded.v1', $this->paid());

        self::work();

        self::assertSame(0, $this->transaction->failuresLeft);
        self::assertEquals(new OrderState(['confirmed'], ['order.confirmed.v1'], inbox: 1), self::state());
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
