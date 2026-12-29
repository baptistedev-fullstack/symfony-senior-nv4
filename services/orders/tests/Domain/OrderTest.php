<?php

namespace App\Tests\Domain;

use App\Domain\ContradictoryAnswer;
use App\Domain\CorruptedOrder;
use App\Domain\Event\ContactWasGiven;
use App\Domain\Event\OrderWasCancelled;
use App\Domain\Event\OrderWasConfirmed;
use App\Domain\Event\OrderWasPlaced;
use App\Domain\Event\OrderWasRefused;
use App\Domain\Money;
use App\Domain\Order;
use App\Domain\OrderLine;
use App\Domain\OrderStatus;
use App\Domain\PaymentRequest;
use App\Domain\Product;
use App\Domain\Refund;
use App\Domain\Refusal\CancellationTooLate;
use App\Domain\Refusal\InvalidQuantity;
use App\Domain\Refusal\NotCancellable;
use App\Domain\Refusal\NothingToOrder;
use App\Domain\Refusal\UnknownProduct;
use App\Domain\RefusalReason;
use App\Domain\Shop;
use App\Domain\Shortage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OrderTest extends TestCase
{
    private const ID = '0192f000-0000-7000-8000-000000000001';
    private const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';
    private const URL = 'http://127.0.0.1:8085/payer/1';

    /** @return iterable<string, array{\Closure(): object}> */
    public static function impossibleValues(): iterable
    {
        yield 'ligne sans référence' => [static fn () => new OrderLine('', 'Tasse', Money::ofCents(800), 1)];
        yield 'ligne sans nom' => [static fn () => new OrderLine('TASSE', '', Money::ofCents(800), 1)];
        yield 'ligne gratuite' => [static fn () => new OrderLine('TASSE', 'Tasse', Money::ofCents(0), 1)];
        yield 'ligne sans exemplaire' => [static fn () => new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 0)];
        yield 'ligne de onze' => [static fn () => new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 11)];
        yield 'manque sans référence' => [static fn () => new Shortage('', 2, 1)];
        yield 'manque négatif' => [static fn () => new Shortage('TASSE', 2, -1)];
        yield 'manque de rien' => [static fn () => new Shortage('TASSE', 2, 2)];
        yield 'remboursement de rien' => [static fn () => new Refund(0, new \DateTimeImmutable())];
        yield 'commande sans identifiant' => [static fn () => new OrderWasPlaced('', [self::cup()], 800)];
        yield 'commande passée vide' => [static fn () => new OrderWasPlaced('1', [], 800)];
        yield 'commande passée gratuite' => [static fn () => new OrderWasPlaced('1', [self::cup()], 0)];
        yield 'deux lignes du même produit' => [static fn () => new OrderWasPlaced('1', [self::cup(), self::cup()], 1600)];
        yield 'contact sans identifiant' => [static fn () => new ContactWasGiven('', 'C-1', 'lea@exemple.fr')];
        yield 'contact sans référence' => [static fn () => new ContactWasGiven('1', '', 'lea@exemple.fr')];
        yield 'contact sans email' => [static fn () => new ContactWasGiven('1', 'C-1', '')];
        yield 'confirmation sans identifiant' => [static fn () => new OrderWasConfirmed('', 800)];
        yield 'confirmation gratuite' => [static fn () => new OrderWasConfirmed('1', 0)];
    }

    /** @param \Closure(): object $make */
    #[DataProvider('impossibleValues')]
    public function testAnImpossibleValueCannotBeBuilt(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }

    /** Les plus petites valeurs possibles : une garde trop stricte serait vue ici. */
    public function testTheSmallestValuesAreAccepted(): void
    {
        self::assertSame(1, (new OrderLine('TASSE', 'Tasse', Money::ofCents(1), 1))->unitPrice->cents);
        self::assertSame(0, (new Shortage('TASSE', 1, 0))->available);
        self::assertSame(1, (new Refund(1, new \DateTimeImmutable()))->cents);
        self::assertSame(1, (new OrderWasPlaced('1', [self::cup()], 1))->totalCents);
        self::assertSame(1, (new OrderWasConfirmed('1', 1))->totalCents);
    }

    public function testEveryShortageIsKept(): void
    {
        $order = Order::place(self::ID, 'C-0001', self::FORM, ['THEIERE' => 2, 'TASSE' => 2], new \DateTimeImmutable('2026-12-28 12:00 UTC'));
        $shortages = [new Shortage('THEIERE', 2, 1), new Shortage('TASSE', 2, 0)];

        $order->refuseForStock($shortages);

        self::assertEquals($shortages, $order->shortages());
    }

    private static function cup(): OrderLine
    {
        return new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 1);
    }

    public function testTheShopSellsFourProducts(): void
    {
        self::assertEquals([
            new Product('THEIERE', 'Théière', 3000),
            new Product('TASSE', 'Tasse', 800),
            new Product('BOITE', 'Boîte à thé', 1250),
            new Product('INFUSEUR', 'Infuseur', 690),
        ], Shop::products());
    }

    public function testAPlacedOrderFreezesNamesAndPrices(): void
    {
        // Saisies dans le désordre, et un produit laissé à zéro : les lignes suivent la boutique.
        $order = self::place(['INFUSEUR' => 1, 'BOITE' => 0, 'THEIERE' => 2, 'TASSE' => 10]);

        self::assertEquals([
            new OrderLine('THEIERE', 'Théière', Money::ofCents(3000), 2),
            new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 10),
            new OrderLine('INFUSEUR', 'Infuseur', Money::ofCents(690), 1),
        ], $order->lines);
        self::assertEquals(Money::ofCents(14690), $order->total());
        self::assertSame(OrderStatus::Checking, $order->status());
        self::assertSame([self::ID, 'C-0001', self::FORM], [$order->id, $order->reference, $order->formId]);
        self::assertEquals([new OrderWasPlaced(self::ID, $order->lines, 14690)], $order->pullEvents());
        self::assertSame([], $order->pullEvents());
    }

    /** @param array<string, int> $quantities */
    #[TestWith([['TASSE' => 11]], 'onze')]
    #[TestWith([['TASSE' => -1]], 'négative')]
    #[TestWith([['TASSE' => 1.5]], 'et demi')]
    #[TestWith([['TASSE' => '2']], 'texte')]
    #[TestWith([['THEIERE' => 1, 'TASSE' => 11]], 'une seule mauvaise')]
    public function testAQuantityIsFromOneToTen(array $quantities): void
    {
        $this->expectException(InvalidQuantity::class);
        self::place($quantities);
    }

    /** @param array<array-key, int> $quantities */
    #[TestWith([['LAMPE' => 1]])]
    #[TestWith([['TASSE' => 1, 'LAMPE' => 0]], 'même à zéro')]
    #[TestWith([[7 => 1]], 'un nombre')]
    public function testOnlyTheShopProductsAreSold(array $quantities): void
    {
        $this->expectException(UnknownProduct::class);
        self::place($quantities);
    }

    /** @param array<string, int> $quantities */
    #[TestWith([[]], 'rien')]
    #[TestWith([['TASSE' => 0, 'THEIERE' => 0]], 'que des zéros')]
    public function testAnOrderHasAtLeastOneArticle(array $quantities): void
    {
        $this->expectException(NothingToOrder::class);
        self::place($quantities);
    }

    /**
     * Les 25 cases : « — » ne change rien, « ! » est une réponse contraire à la précédente.
     *
     * @return iterable<string, array{OrderStatus, string, OrderStatus|string}>
     */
    public static function transitions(): iterable
    {
        $table = [
            //                       askPayment,           confirm,                  refuseForStock,        refuseForPayment,      cancel
            'checking' => [OrderStatus::ToPay, OrderStatus::Confirmed, OrderStatus::Refused, OrderStatus::Refused, NotCancellable::class],
            'to_pay' => ['—', OrderStatus::Confirmed, ContradictoryAnswer::class, OrderStatus::Refused, NotCancellable::class],
            'confirmed' => ['—', '—', ContradictoryAnswer::class, ContradictoryAnswer::class, OrderStatus::Cancelled],
            'refused' => ['—', ContradictoryAnswer::class, '—', '—', NotCancellable::class],
            'cancelled' => ['—', '—', ContradictoryAnswer::class, ContradictoryAnswer::class, '—'],
        ];
        foreach ($table as $from => $row) {
            foreach (['askPayment', 'confirm', 'refuseForStock', 'refuseForPayment', 'cancel'] as $i => $action) {
                yield "$from, $action" => [OrderStatus::from($from), $action, $row[$i]];
            }
        }
    }

    #[DataProvider('transitions')]
    public function testTransitions(OrderStatus $from, string $action, OrderStatus|string $expected): void
    {
        $order = self::orderIn($from);
        $before = self::snapshot($order);
        if ($expected instanceof OrderStatus) {
            self::act($order, $action);
            self::assertSame($expected, $order->status());
            self::assertEquals(match ($expected) {
                OrderStatus::Confirmed => [new OrderWasConfirmed(self::ID, 1600)],
                OrderStatus::Refused => [new OrderWasRefused(self::ID, 'refuseForStock' === $action ? RefusalReason::Stock : RefusalReason::Declined)],
                OrderStatus::Cancelled => [new OrderWasCancelled(self::ID)],
                default => [],
            }, $order->pullEvents());

            return;
        }
        if ('—' !== $expected) {
            try {
                self::act($order, $action);
                self::fail("$expected attendu");
            } catch (ContradictoryAnswer|NotCancellable $refusal) {
                self::assertSame($expected, $refusal::class);
            }
        } else {
            self::act($order, $action);
        }
        // Sans effet ou refusé : la commande est intacte.
        self::assertEquals($before, self::snapshot($order));
    }

    private static function act(Order $order, string $action): void
    {
        match ($action) {
            'askPayment' => $order->askPayment(self::URL, self::deadline()),
            'confirm' => $order->confirm(),
            'refuseForStock' => $order->refuseForStock([new Shortage('TASSE', 2, 1)]),
            'refuseForPayment' => $order->refuseForPayment(RefusalReason::Declined),
            default => $order->cancel(new \DateTimeImmutable('2026-12-28 13:00 UTC')),
        };
    }

    public function testThePaymentIsShownOnlyWhileItIsAwaited(): void
    {
        $order = self::orderIn(OrderStatus::ToPay);
        self::assertEquals(new PaymentRequest(self::URL, self::deadline()), $order->paymentRequest());
        // Une seconde demande, même différente, n'efface pas la première.
        $order->askPayment('http://ailleurs', self::deadline()->modify('+1 hour'));
        self::assertEquals(new PaymentRequest(self::URL, self::deadline()), $order->paymentRequest());

        $order->confirm();
        self::assertNull($order->paymentRequest());
    }

    public function testARefusalKeepsWhy(): void
    {
        $order = self::orderIn(OrderStatus::Checking);
        $order->refuseForStock([new Shortage('TASSE', 2, 1)]);

        self::assertSame(RefusalReason::Stock, $order->reason());
        self::assertEquals([new Shortage('TASSE', 2, 1)], $order->shortages());

        $paid = self::orderIn(OrderStatus::ToPay);
        $paid->refuseForPayment(RefusalReason::Expired);
        self::assertSame(RefusalReason::Expired, $paid->reason());
        self::assertSame([], $paid->shortages());
        self::assertNull($paid->paymentRequest());
    }

    /** @param list<Shortage> $shortages */
    #[DataProvider('foreignShortages')]
    public function testAShortageMatchesALine(array $shortages): void
    {
        $order = self::orderIn(OrderStatus::Checking);
        $before = self::snapshot($order);

        try {
            $order->refuseForStock($shortages);
            self::fail('Manques acceptés');
        } catch (CorruptedOrder) {
        }
        self::assertEquals($before, self::snapshot($order));
    }

    /** @return iterable<string, array{list<Shortage>}> */
    public static function foreignShortages(): iterable
    {
        yield 'aucun' => [[]];
        yield 'un article non commandé' => [[new Shortage('THEIERE', 2, 1)]];
        yield 'une autre quantité' => [[new Shortage('TASSE', 3, 1)]];
        yield 'deux fois le même' => [[new Shortage('TASSE', 2, 1), new Shortage('TASSE', 2, 1)]];
    }

    public function testStockIsNotAPaymentReason(): void
    {
        $order = self::orderIn(OrderStatus::ToPay);

        $this->expectException(\InvalidArgumentException::class);
        $order->refuseForPayment(RefusalReason::Stock);
    }

    #[DataProvider('statuses')]
    public function testARefundIsRecordedOnceInAnyState(OrderStatus $status): void
    {
        $order = self::orderIn($status);
        $at = new \DateTimeImmutable('2026-12-28 14:00 UTC');

        $order->recordRefund(1600, $at);
        $order->recordRefund(1600, $at->modify('+1 hour'));

        self::assertEquals(new Refund(1600, $at), $order->refund());
        self::assertSame($status, $order->status());
        self::assertSame([], $order->pullEvents());
    }

    /** @return iterable<string, array{OrderStatus}> */
    public static function statuses(): iterable
    {
        foreach (OrderStatus::cases() as $status) {
            yield $status->value => [$status];
        }
    }

    /** Le remboursement partiel n'existe pas : une autre somme est une anomalie, même après un premier remboursement. */
    #[TestWith([0, false])]
    #[TestWith([-1, false])]
    #[TestWith([1599, false])]
    #[TestWith([1601, false])]
    #[TestWith([999, true])]
    public function testARefundIsTheWholeTotal(int $cents, bool $alreadyRefunded): void
    {
        $order = self::orderIn(OrderStatus::Refused);
        if ($alreadyRefunded) {
            $order->recordRefund(1600, self::deadline());
        }
        $before = self::snapshot($order);

        try {
            $order->recordRefund($cents, new \DateTimeImmutable());
            self::fail('La somme a été acceptée.');
        } catch (ContradictoryAnswer) {
            self::assertEquals($before, self::snapshot($order));
        }
    }

    /** La base ne garde que la seconde : la commande aussi, sinon l'annulation fermerait avant 24 heures. */
    public function testTheTimeOfAnOrderIsKeptToTheSecond(): void
    {
        $order = Order::place(self::ID, 'C-0001', self::FORM, ['TASSE' => 2], new \DateTimeImmutable('2026-12-28 12:00:00.900000 UTC'));
        $order->confirm();

        self::assertEquals(new \DateTimeImmutable('2026-12-28 12:00:00 UTC'), $order->placedAt);
        self::assertTrue($order->canBeCancelled(new \DateTimeImmutable('2026-12-29 12:00:00 UTC')));
        self::assertFalse($order->canBeCancelled(new \DateTimeImmutable('2026-12-29 12:00:00.000001 UTC')));
    }

    #[TestWith(['+24 hours', true])]
    #[TestWith(['+24 hours +1 second', false])]
    #[TestWith(['+0 second', true])]
    public function testCancellationDelay(string $after, bool $accepted): void
    {
        $order = self::orderIn(OrderStatus::Confirmed);
        $now = self::placedAt()->modify($after);

        self::assertSame($accepted, $order->canBeCancelled($now));
        if (!$accepted) {
            $this->expectException(CancellationTooLate::class);
        }
        $order->cancel($now);
        self::assertSame(OrderStatus::Cancelled, $order->status());
    }

    public function testADayOfTimeChangeStillLasts24Hours(): void
    {
        $paris = new \DateTimeZone('Europe/Paris');
        $placedAt = new \DateTimeImmutable('2026-03-28 12:00', $paris);
        $order = Order::place(self::ID, 'C-0001', self::FORM, ['TASSE' => 1], $placedAt);
        $order->confirm();

        self::assertTrue($order->canBeCancelled(new \DateTimeImmutable('2026-03-29 13:00', $paris)));
        self::assertFalse($order->canBeCancelled(new \DateTimeImmutable('2026-03-29 13:00:01', $paris)));
    }

    #[DataProvider('statuses')]
    public function testOnlyAConfirmedOrderCanBeCancelled(OrderStatus $status): void
    {
        self::assertSame(OrderStatus::Confirmed === $status, self::orderIn($status)->canBeCancelled(self::placedAt()));
    }

    public function testACoherentOrderIsRestored(): void
    {
        $order = self::restore();

        self::assertSame(OrderStatus::Checking, $order->status());
        self::assertSame([], $order->pullEvents());
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('corruptedOrders')]
    public function testRestoreRefusesACorruptedOrder(array $changes): void
    {
        $this->expectException(CorruptedOrder::class);
        self::restore($changes);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function corruptedOrders(): iterable
    {
        $line = new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 2);
        $request = new PaymentRequest(self::URL, self::deadline());

        yield 'sans identifiant' => [['id' => '']];
        yield 'sans référence' => [['reference' => '']];
        yield 'sans formulaire' => [['formId' => '']];
        yield 'sans ligne' => [['lines' => [], 'total' => Money::ofCents(0)]];
        yield 'deux lignes du même produit' => [['lines' => [$line, $line], 'total' => Money::ofCents(3200)]];
        yield 'total faux' => [['total' => Money::ofCents(1599)]];
        yield 'à payer sans demande' => [['status' => OrderStatus::ToPay]];
        yield 'en vérification avec une demande' => [['paymentRequest' => $request]];
        yield 'confirmée avec une demande' => [['status' => OrderStatus::Confirmed, 'paymentRequest' => $request]];
        yield 'refusée sans raison' => [['status' => OrderStatus::Refused]];
        yield 'confirmée avec une raison' => [['status' => OrderStatus::Confirmed, 'reason' => RefusalReason::Declined]];
        yield 'refusée par le stock sans manque' => [['status' => OrderStatus::Refused, 'reason' => RefusalReason::Stock]];
        yield 'refusée par la banque avec un manque' => [['status' => OrderStatus::Refused, 'reason' => RefusalReason::Declined, 'shortages' => [new Shortage('TASSE', 2, 1)]]];
        yield 'remboursement partiel' => [['refund' => new Refund(1599, self::deadline())]];
        yield 'remboursement au-delà du total' => [['refund' => new Refund(1601, self::deadline())]];
        yield 'manque d’une autre quantité' => [['status' => OrderStatus::Refused, 'reason' => RefusalReason::Stock, 'shortages' => [new Shortage('TASSE', 3, 1)]]];
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function coherentOrders(): iterable
    {
        yield 'à payer' => [['status' => OrderStatus::ToPay, 'paymentRequest' => new PaymentRequest(self::URL, self::deadline())]];
        yield 'refusée par le stock' => [['status' => OrderStatus::Refused, 'reason' => RefusalReason::Stock, 'shortages' => [new Shortage('TASSE', 2, 1)]]];
        yield 'refusée par la banque' => [['status' => OrderStatus::Refused, 'reason' => RefusalReason::Unreachable]];
        yield 'annulée et remboursée' => [['status' => OrderStatus::Cancelled, 'refund' => new Refund(1600, self::deadline())]];
        // Ruling 6 : les messages peuvent se croiser.
        yield 'en vérification et remboursée' => [['refund' => new Refund(1600, self::deadline())]];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('coherentOrders')]
    public function testEveryCoherentStateIsRestored(array $changes): void
    {
        $order = self::restore($changes);

        self::assertSame($changes['status'] ?? OrderStatus::Checking, $order->status());
        self::assertEquals($changes['refund'] ?? null, $order->refund());
        self::assertSame($changes['reason'] ?? null, $order->reason());
    }

    public function testALineCannotBeChangedFromOutside(): void
    {
        $lines = [new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 2)];
        $copy = &$lines[0];
        $order = self::restore(['lines' => $lines]);

        $copy = new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 9);

        self::assertSame(2, $order->lines[0]->quantity);
    }

    /** @param array<string, int> $quantities */
    private static function place(array $quantities): Order
    {
        return Order::place(self::ID, 'C-0001', self::FORM, $quantities, self::placedAt());
    }

    private static function orderIn(OrderStatus $status): Order
    {
        $order = self::place(['TASSE' => 2]);
        match ($status) {
            OrderStatus::Checking => null,
            OrderStatus::ToPay => $order->askPayment(self::URL, self::deadline()),
            OrderStatus::Confirmed => $order->confirm(),
            OrderStatus::Refused => $order->refuseForPayment(RefusalReason::Declined),
            OrderStatus::Cancelled => self::confirmThenCancel($order),
        };
        $order->pullEvents();

        return $order;
    }

    private static function confirmThenCancel(Order $order): void
    {
        $order->confirm();
        $order->cancel(self::placedAt());
    }

    /** @param array<string, mixed> $changes */
    private static function restore(array $changes = []): Order
    {
        return Order::restore(...array_replace([
            'id' => self::ID,
            'reference' => 'C-0001',
            'formId' => self::FORM,
            'lines' => [new OrderLine('TASSE', 'Tasse', Money::ofCents(800), 2)],
            'total' => Money::ofCents(1600),
            'placedAt' => self::placedAt(),
            'status' => OrderStatus::Checking,
            'paymentRequest' => null,
            'reason' => null,
            'shortages' => [],
            'refund' => null,
        ], $changes));
    }

    /** @return list<mixed> tout ce qu'une action pourrait changer */
    private static function snapshot(Order $order): array
    {
        return [$order->status(), $order->paymentRequest(), $order->reason(), $order->shortages(), $order->refund(), (clone $order)->pullEvents()];
    }

    private static function placedAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-28 12:00 UTC');
    }

    private static function deadline(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-28 12:15 UTC');
    }
}
