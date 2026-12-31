<?php

namespace App\Tests\Application;

use App\Application\CancelOrder;
use App\Application\FollowOrder;
use App\Application\PlaceOrder;
use App\Application\Refusal\OrderNotFound;
use App\Application\ViewOrder;
use App\Domain\Event\ContactWasGiven;
use App\Domain\Event\OrderWasCancelled;
use App\Domain\Event\OrderWasConfirmed;
use App\Domain\Event\OrderWasPlaced;
use App\Domain\Event\OrderWasRefused;
use App\Domain\Order;
use App\Domain\OrderStatus;
use App\Domain\Refund;
use App\Domain\Refusal\NothingToOrder;
use App\Domain\RefusalReason;
use App\Domain\Shortage;
use App\Tests\Support\Memory\FrozenClock;
use App\Tests\Support\Memory\InMemoryOrderEvents;
use App\Tests\Support\Memory\InMemoryOrderReferences;
use App\Tests\Support\Memory\InMemoryOrders;
use App\Tests\Support\Memory\InMemoryTransaction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OrderUseCasesTest extends TestCase
{
    private const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';

    private InMemoryTransaction $transaction;
    private InMemoryOrders $orders;
    private InMemoryOrderEvents $events;
    private FrozenClock $clock;
    private PlaceOrder $place;
    private CancelOrder $cancel;
    private FollowOrder $follow;

    protected function setUp(): void
    {
        $this->transaction = new InMemoryTransaction();
        $this->orders = new InMemoryOrders($this->transaction);
        $this->events = new InMemoryOrderEvents($this->transaction);
        $this->clock = new FrozenClock();
        $this->place = new PlaceOrder($this->orders, new InMemoryOrderReferences(), $this->events, $this->transaction, $this->clock);
        $this->cancel = new CancelOrder($this->orders, $this->events, $this->transaction, $this->clock);
        $this->follow = new FollowOrder($this->orders, $this->events, $this->transaction, $this->clock);
    }

    public function testPlacingSavesTheOrderAndPublishesItsContactApart(): void
    {
        $order = $this->order();

        self::assertSame(['commande-1', 'C-1', self::FORM, OrderStatus::Checking], [$order->id, $order->reference, $order->formId, $order->status()]);
        self::assertEquals($this->clock->now(), $order->placedAt);
        self::assertEquals($order, $this->orders->byReference('C-1'));
        self::assertEquals([
            new OrderWasPlaced('commande-1', $order->lines, 1600),
            new ContactWasGiven('commande-1', 'C-1', 'lea@exemple.fr'),
        ], $this->events->published);
    }

    public function testTheSameFormGivesTheSameOrderAndNoSecondEvent(): void
    {
        $first = $this->order();

        // Même un autre contenu : le formulaire a déjà été envoyé.
        $second = ($this->place)(self::FORM, ['THEIERE' => 1], 'autre@exemple.fr');

        self::assertEquals($first, $second);
        self::assertCount(2, $this->events->published);
    }

    public function testARefusedFormPublishesNothing(): void
    {
        try {
            ($this->place)(self::FORM, [], 'lea@exemple.fr');
            self::fail('NothingToOrder attendu');
        } catch (NothingToOrder) {
        }

        self::assertSame([], $this->events->published);
    }

    public function testAnOrderIsViewedByItsReference(): void
    {
        $order = $this->order();

        self::assertEquals($order, (new ViewOrder($this->orders))('C-1'));
    }

    public function testAnUnknownReferenceIsNotFound(): void
    {
        $this->expectException(OrderNotFound::class);
        (new ViewOrder($this->orders))('C-ABSENTE');
    }

    public function testCancellingTwicePublishesOnce(): void
    {
        $this->order();
        $this->follow->paid('commande-1');
        $this->events->published = [];

        ($this->cancel)('C-1');
        ($this->cancel)('C-1');
        self::assertSame(OrderStatus::Cancelled, $this->read()->status());

        self::assertEquals([new OrderWasCancelled('commande-1')], $this->events->published);
    }

    public function testCancellingAnUnknownOrderIsNotFound(): void
    {
        $this->expectException(OrderNotFound::class);
        ($this->cancel)('C-ABSENTE');
    }

    /** La commande est verrouillée avant de décider : sans cela, deux annulations simultanées publieraient deux fois. */
    public function testCancellingLocksTheOrderBeforeDeciding(): void
    {
        $this->order();
        $this->follow->paid('commande-1');
        $this->transaction->journal = [];

        ($this->cancel)('C-1');

        self::assertSame(['lock order', 'save order', 'publish'], $this->transaction->journal);
    }

    public function testEachAnswerIsSaved(): void
    {
        $this->order();
        $deadline = new \DateTimeImmutable('2026-12-28 12:15 UTC');
        $this->events->published = [];

        $this->follow->paymentRequested('commande-1', 'http://banque/1', $deadline);
        self::assertEquals($deadline, $this->read()->paymentRequest()?->deadline);
        self::assertSame(OrderStatus::ToPay, $this->read()->status());

        $this->follow->paid('commande-1');
        self::assertSame(OrderStatus::Confirmed, $this->read()->status());
        self::assertEquals([new OrderWasConfirmed('commande-1', 1600)], $this->events->published);
    }

    public function testARefusalByTheStockKeepsWhatWasMissing(): void
    {
        $this->order();
        $this->events->published = [];

        $this->follow->stockRefused('commande-1', [new Shortage('TASSE', 2, 1)]);

        self::assertSame(RefusalReason::Stock, $this->read()->reason());
        self::assertEquals([new Shortage('TASSE', 2, 1)], $this->read()->shortages());
        self::assertEquals([new OrderWasRefused('commande-1', RefusalReason::Stock)], $this->events->published);
    }

    public function testAFailedPaymentThenItsRefundAreSaved(): void
    {
        $this->order();
        $this->events->published = [];

        $this->follow->paymentFailed('commande-1', RefusalReason::Expired);
        $this->clock->moveTo('2026-12-28 12:20:00 UTC');
        $this->follow->refunded('commande-1', 1600);

        self::assertSame(RefusalReason::Expired, $this->read()->reason());
        self::assertEquals(new Refund(1600, new \DateTimeImmutable('2026-12-28 12:20:00 UTC')), $this->read()->refund());
        self::assertEquals([new OrderWasRefused('commande-1', RefusalReason::Expired)], $this->events->published);
    }

    /** Un message pour une commande inconnue est une erreur : il n'est pas oublié. */
    #[TestWith(['paymentRequested'])]
    #[TestWith(['paid'])]
    #[TestWith(['stockRefused'])]
    #[TestWith(['paymentFailed'])]
    #[TestWith(['refunded'])]
    public function testAnAnswerForAnUnknownOrderIsAnError(string $answer): void
    {
        $this->expectException(OrderNotFound::class);
        match ($answer) {
            'paymentRequested' => $this->follow->paymentRequested('absente', 'http://banque/1', $this->clock->now()),
            'paid' => $this->follow->paid('absente'),
            'stockRefused' => $this->follow->stockRefused('absente', [new Shortage('TASSE', 2, 1)]),
            'paymentFailed' => $this->follow->paymentFailed('absente', RefusalReason::Declined),
            default => $this->follow->refunded('absente', 1600),
        };
    }

    private function order(): Order
    {
        return ($this->place)(self::FORM, ['TASSE' => 2], 'lea@exemple.fr');
    }

    private function read(): Order
    {
        return $this->orders->byReference('C-1') ?? self::fail('Commande absente');
    }
}
