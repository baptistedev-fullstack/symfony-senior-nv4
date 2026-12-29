<?php

namespace App\Tests\Messaging;

use App\Domain\Order;
use App\Infrastructure\Messaging\ForgedEvent;
use App\Infrastructure\Messaging\Incoming\MissingItem;
use App\Infrastructure\Messaging\Incoming\PaymentSucceeded;
use App\Infrastructure\Messaging\RefuseForgedEvent;
use App\Tests\Support\Broker;
use App\Tests\Support\OrderState;
use App\Tests\Support\ReceivesEvents;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\TraceableMiddleware;

/**
 * RabbitMQ garantit le compte qui publie, pas le type écrit dans le message. Le service compare les deux.
 *
 * La commande attend son paiement : un faux « payé » qui passerait la confirmerait.
 */
final class ForgedEventsTest extends KernelTestCase
{
    use ReceivesEvents;

    private Order $order;

    protected function setUp(): void
    {
        $this->order = self::order();
    }

    /** Un message reçu va au bus par défaut. Un service qui aurait plusieurs bus doit y garder ce contrôle. */
    public function testTheDefaultBusStartsWithThisControl(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $middlewares = iterator_to_array((new \ReflectionProperty(MessageBus::class, 'middlewareAggregate'))->getValue($bus)->getIterator(), false);
        // Le chronomètre du mode debug, puis notre faux RabbitMQ : aucun des deux n'existe en production.
        $real = array_filter($middlewares, static fn (object $middleware): bool => !$middleware instanceof TraceableMiddleware && !$middleware instanceof Broker);

        self::assertInstanceOf(RefuseForgedEvent::class, array_first($real));
    }

    #[TestWith(['payment.succeeded.v1', 'stock'], 'type d’un autre')]
    #[TestWith(['payment.succeeded.v1', null], 'sans auteur')]
    #[TestWith(['payment.succeeded.v1', 'orders'], 'compte du service, mais pas une relance')]
    #[TestWith([PaymentSucceeded::class, 'stock'], 'nom de la classe au lieu du type')]
    public function testAForgedEventIsSetAsideAtOnceAndRefusedAgainWhenReplayed(string $type, ?string $account): void
    {
        self::queue($type, $this->paid());

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
        // Un seul essai : une relance reviendrait sous le nom du service, et serait crue.
        self::assertEquals(new OrderState(['checking'], failed: 1), self::state());
        self::assertSame([], self::getQueuedMessages('incoming'));

        self::retryFailed();

        self::assertEquals(new OrderState(['checking']), self::state());
    }

    /** Il pourrait devenir lisible après une mise à jour : son auteur compte dès maintenant. */
    #[TestWith(['payment.succeeded.v1', 'stock'])]
    #[TestWith(['payment.succeeded.v1', null])]
    #[TestWith(['autre.v1', 'payment'], 'type sans propriétaire')]
    #[TestWith(['int', 'payment', '5'], 'nombre, alors qu’un message est un objet')]
    #[TestWith([['payment.succeeded.v1'], 'payment'], 'type qui n’est pas un texte')]
    public function testAnUnreadableForgeryIsAForgery(mixed $type, ?string $account, string $body = '{"orderId"'): void
    {
        self::queue($type, $body);

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
        self::assertEquals(new OrderState(['checking'], failed: 1), self::state());
    }

    /** Le service réécrit l'en-tête mal formé en relançant : illisible au premier essai, le faux ne le serait plus au second. */
    public function testAForgeryCannotBecomeReadableWhenRetried(): void
    {
        self::queue(PaymentSucceeded::class, $this->paid(), more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => 'mal formé',
            // Gardé dans « failed », il enverrait le rejeu vers un bus inconnu, donc loin de ce contrôle.
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\BusNameStamp' => '[{"busName":"inconnu"}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('stock'));
        self::assertEquals(new OrderState(['checking'], failed: 1), self::state());

        self::retryFailed();

        self::assertEquals(new OrderState(['checking']), self::state());
    }

    /**
     * Le sérialiseur lit toute classe qu'on lui nomme, même si personne n'a à l'envoyer ici.
     *
     * @param array<string, mixed> $body
     */
    #[TestWith(['order.confirmed.v1', ['orderId' => 'x', 'totalCents' => 1600]])]
    #[TestWith([MissingItem::class, ['ref' => 'TASSE', 'wanted' => 2, 'available' => 1]])]
    public function testAReadableMessageWithoutOwnerIsRefused(string $type, array $body): void
    {
        self::queue($type, $body);

        self::assertInstanceOf(ForgedEvent::class, self::work('payment', limit: 1));
    }

    /**
     * Symfony ne note pas une erreur déjà notée. Un faux qui apporte la sienne, maquillée, cacherait donc son refus au rejeu.
     */
    public function testAForgedErrorCannotHideTheRefusal(): void
    {
        self::queue('payment.succeeded.v1', $this->paid());
        $refusal = self::work('stock');
        self::assertInstanceOf(ForgedEvent::class, $refusal);
        self::retryFailed();

        $sameError = ['message' => '', 'code' => 0, 'class' => ForgedEvent::class, 'file' => $refusal->getFile(), 'line' => $refusal->getLine(), 'headers' => [], 'previous' => null, 'status' => 500, 'status_text' => '', 'trace' => [], 'trace_as_string' => ''];
        self::queue('payment.succeeded.v1', $this->paid(), more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":0}]',
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\ErrorDetailsStamp' => json_encode([['exceptionClass' => \RuntimeException::class, 'exceptionCode' => 0, 'exceptionMessage' => 'Panne banale.', 'flattenException' => $sameError]], \JSON_THROW_ON_ERROR),
        ]);
        self::work('stock', comesBack: false);
        self::assertSame(1, self::state()->failed);

        self::retryFailed();

        self::assertEquals(new OrderState(['checking']), self::state());
    }

    public function testAForgeryCannotPretendToBeSetAsideAlready(): void
    {
        self::queue('payment.succeeded.v1', $this->paid(), more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":0}]',
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp' => '[{"originalReceiverName":"incoming"}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('stock', comesBack: false));
        self::assertEquals(new OrderState(['checking'], failed: 1), self::state());
    }

    /** Construire un objet peut déjà avoir un effet, et l'auteur n'est contrôlé qu'après. */
    public function testAClassNameBuildsNothing(): void
    {
        $read = self::getContainer()->get('messenger.transport.interop_serializer')->decode([
            'body' => '{"ref":"TASSE","wanted":2,"available":1}',
            'headers' => ['type' => MissingItem::class],
        ]);

        self::assertInstanceOf(MessageDecodingFailedException::class, $read->getMessage());
    }

    #[TestWith(['stock.refused.v1', 'stock'])]
    #[TestWith(['payment.failed.v1', 'payment'])]
    public function testTheOwnerOfATypeIsBelieved(string $type, string $account): void
    {
        self::queue($type, ['orderId' => $this->order->id, 'reason' => 'declined', 'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 1]]]);

        self::assertNull(self::work($account));

        self::assertSame(['refused'], self::state()->orders);
    }

    /**
     * Les en-têtes sont écrits par l'émetteur : il peut se dire relancé, ou déjà mis de côté.
     */
    public function testHeadersCannotPretendARetry(): void
    {
        self::queue('payment.succeeded.v1', $this->paid(), more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":1}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('stock', limit: 1, comesBack: false));

        self::assertSame(['checking'], self::state()->orders);
    }

    /** @return array<string, mixed> */
    private function paid(): array
    {
        return ['orderId' => $this->order->id, 'amountCents' => 1600];
    }
}
