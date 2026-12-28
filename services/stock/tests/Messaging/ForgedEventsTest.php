<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\ForgedEvent;
use App\Infrastructure\Messaging\Incoming\OrderedItem;
use App\Infrastructure\Messaging\Incoming\OrderPlaced;
use App\Tests\Support\ReceivesEvents;
use App\Tests\Support\StockState;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * RabbitMQ garantit le compte qui publie, pas le type écrit dans le message. Le service compare les deux.
 */
final class ForgedEventsTest extends KernelTestCase
{
    use ReceivesEvents;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    protected function setUp(): void
    {
        self::openStock(['TASSE' => 5]);
    }

    #[TestWith(['order.placed.v1', 'payment'], 'type d’un autre')]
    #[TestWith(['order.placed.v1', null], 'sans auteur')]
    #[TestWith(['order.placed.v1', 'stock'], 'compte du service, mais pas une relance')]
    #[TestWith([OrderPlaced::class, 'payment'], 'nom de la classe au lieu du type')]
    public function testAForgedEventIsSetAsideAtOnceAndRefusedAgainWhenReplayed(string $type, ?string $account): void
    {
        self::queue($type, self::orderPlaced(self::ORDER, ['TASSE' => 2]));

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
        // Un seul essai : une relance reviendrait sous le nom du service, et serait crue.
        self::assertEquals(new StockState(['TASSE' => 5], failed: 1), self::state());
        self::assertSame([], self::getQueuedMessages('incoming'));

        self::retryFailed();

        self::assertEquals(new StockState(['TASSE' => 5]), self::state());
    }

    /** Il pourrait devenir lisible après une mise à jour : son auteur compte dès maintenant. */
    #[TestWith(['order.placed.v1', 'payment'])]
    #[TestWith(['order.placed.v1', null])]
    #[TestWith(['autre.v1', null])]
    public function testAnUnreadableForgeryIsAForgery(string $type, ?string $account): void
    {
        self::queue($type, '{"orderId"');

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
    }

    /**
     * Le sérialiseur lit toute classe qu'on lui nomme, même si personne n'a à l'envoyer ici.
     *
     * @param array<string, mixed> $body
     */
    #[TestWith(['stock.reserved.v1', ['orderId' => self::ORDER]])]
    #[TestWith([OrderedItem::class, ['ref' => 'TASSE', 'quantity' => 1]])]
    public function testAReadableMessageWithoutOwnerIsRefused(string $type, array $body): void
    {
        self::queue($type, $body);

        self::assertInstanceOf(ForgedEvent::class, self::work('orders', limit: 1));
    }

    #[TestWith(['order.cancelled.v1', 'orders'])]
    #[TestWith(['payment.failed.v1', 'payment'])]
    public function testTheOwnerOfATypeIsBelieved(string $type, string $account): void
    {
        self::receive('order.placed.v1', self::orderPlaced(self::ORDER, ['TASSE' => 2]));

        self::queue($type, ['orderId' => self::ORDER, 'reason' => 'expired']);
        self::assertNull(self::work($account));

        self::assertSame(['released'], self::state()->reservations);
    }

    /**
     * Les en-têtes sont écrits par l'émetteur : il peut se dire relancé, ou déjà mis de côté.
     */
    public function testHeadersCannotPretendARetry(): void
    {
        self::queue('order.placed.v1', self::orderPlaced(self::ORDER, ['TASSE' => 2]), more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":1}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('payment', limit: 1, comesBack: false));

        self::assertSame(['TASSE' => 5], self::state()->stock);
    }
}
