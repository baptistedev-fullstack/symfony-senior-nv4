<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Jobs\AskBank;
use App\Tests\Support\PaymentState;
use App\Tests\Support\ReceivesEvents;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * De l'événement reçu au travail demandé à la banque, et à ce que le Paiement annonce.
 */
final class PaymentFlowTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ReceivesEvents;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const PLACED = ['order.placed.v1', ['orderId' => self::ORDER, 'items' => [['ref' => 'TASSE', 'quantity' => 2]], 'totalCents' => 1600]];
    private const RESERVED = ['stock.reserved.v1', ['orderId' => self::ORDER]];

    /**
     * @param array{string, array<string, mixed>} $first
     * @param array{string, array<string, mixed>} $second
     */
    #[TestWith([self::PLACED, self::RESERVED])]
    #[TestWith([self::RESERVED, self::PLACED])]
    public function testTheBankIsAskedOnceBothMessagesArrived(array $first, array $second): void
    {
        self::mockTime('2026-12-28 14:17:00.750000 UTC');

        self::receive(...$first);
        self::assertEquals(new PaymentState(['waiting'], inbox: 1), self::state());
        self::receive(...$second);
        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1'], inbox: 2), self::state());

        // Chaque fait revient dans un autre message, plus tard : ni seconde demande, ni autre date limite.
        self::mockTime('2026-12-28 14:20:00 UTC');
        self::receive(...$first);
        self::receive(...$second);

        $deadline = new \DateTimeImmutable('2026-12-28 14:32:00 UTC');
        self::assertEquals(new PaymentState(['asked'], jobs: ['job.ask_bank.v1'], inbox: 4), self::state());
        self::assertEquals([new AskBank(self::ORDER, 1600, $deadline)], self::bankRequests());
        self::assertEquals($deadline, self::ports()->read(self::ORDER)->deadline());
    }

    /** Stock a refusé : il n'annonce aucune réservation, et rien n'est demandé. */
    public function testAnAmountAloneAsksNothing(): void
    {
        self::receive(...self::PLACED);
        self::receive(...self::PLACED);

        self::assertEquals(new PaymentState(['waiting'], inbox: 2), self::state());
    }

    public function testAPaidOrderCancelledTwiceIsRefundedOnce(): void
    {
        self::paid(self::ORDER);

        self::receive('order.cancelled.v1', ['orderId' => self::ORDER]);
        self::receive('order.cancelled.v1', ['orderId' => self::ORDER]);

        self::assertEquals(new PaymentState(['paid, due'], jobs: ['job.refund_payment.v1'], inbox: 2), self::state());
    }

    /** RabbitMQ redonne un message dont le worker est mort : l'inbox reconnaît son identifiant. */
    public function testTheSameMessageTwiceIsHandledOnce(): void
    {
        self::receive(...self::PLACED, messageId: 'message-1');
        self::receive(...self::PLACED, messageId: 'message-1');

        self::assertEquals(new PaymentState(['waiting'], inbox: 1), self::state());
    }

    public function testTheRelaySendsWhatIsAnnounced(): void
    {
        self::asked(self::ORDER);
        self::ports()->settlePayment->opened(self::ORDER, 'banque-1', 'http://127.0.0.1:8085/payer/banque-1');
        self::assertSame(['payment.requested.v1'], self::state()->outbox);
        self::assertSame([], self::getQueuedMessages('events'));

        $relay = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));
        self::assertSame(0, $relay->execute(['receivers' => ['outbox'], '--limit' => 1, '--time-limit' => 5]), $relay->getDisplay());

        self::assertCount(1, self::getQueuedMessages('events'));
        self::assertSame([], self::state()->outbox);
    }

    /** @return list<object> */
    private static function bankRequests(): array
    {
        $transport = self::getContainer()->get('messenger.transport.bank_requests');
        self::assertInstanceOf(ListableReceiverInterface::class, $transport);

        $messages = [];
        foreach ($transport->all() as $envelope) {
            $messages[] = $envelope->getMessage();
        }

        return $messages;
    }
}
