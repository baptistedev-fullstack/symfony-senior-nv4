<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\ForgedEvent;
use App\Infrastructure\Messaging\Incoming\OrderCancelled;
use App\Infrastructure\Messaging\RefuseForgedEvent;
use App\Tests\Support\Broker;
use App\Tests\Support\PaymentState;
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
 * La commande est payée : une fausse annulation qui passerait rendrait l'argent.
 */
final class ForgedEventsTest extends KernelTestCase
{
    use ReceivesEvents;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const CANCELLED = ['orderId' => self::ORDER];

    protected function setUp(): void
    {
        self::paid(self::ORDER);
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

    #[TestWith(['order.cancelled.v1', 'stock'], 'type d’un autre')]
    #[TestWith(['order.cancelled.v1', null], 'sans auteur')]
    #[TestWith(['order.cancelled.v1', 'payment'], 'compte du service, mais pas une relance')]
    #[TestWith([OrderCancelled::class, 'stock'], 'nom de la classe au lieu du type')]
    public function testAForgedEventIsSetAsideAtOnceAndRefusedAgainWhenReplayed(string $type, ?string $account): void
    {
        self::queue($type, self::CANCELLED);

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
        // Un seul essai : une relance reviendrait sous le nom du service, et serait crue.
        self::assertEquals(new PaymentState(['paid'], failed: 1), self::state());
        self::assertSame([], self::getQueuedMessages('incoming'));

        self::retryFailed();

        self::assertEquals(new PaymentState(['paid']), self::state());
    }

    /** Il pourrait devenir lisible après une mise à jour : son auteur compte dès maintenant. */
    #[TestWith(['order.cancelled.v1', 'stock'])]
    #[TestWith(['order.cancelled.v1', null])]
    #[TestWith(['autre.v1', 'orders'], 'type sans propriétaire')]
    #[TestWith(['int', 'orders', '5'], 'nombre, alors qu’un message est un objet')]
    #[TestWith([['order.cancelled.v1'], 'orders'], 'type qui n’est pas un texte')]
    public function testAnUnreadableForgeryIsAForgery(mixed $type, ?string $account, string $body = '{"orderId"'): void
    {
        self::queue($type, $body);

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
        self::assertEquals(new PaymentState(['paid'], failed: 1), self::state());
    }

    /** Le service réécrit l'en-tête mal formé en relançant : illisible au premier essai, le faux ne le serait plus au second. */
    public function testAForgeryCannotBecomeReadableWhenRetried(): void
    {
        self::queue(OrderCancelled::class, self::CANCELLED, more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => 'mal formé',
            // Gardé dans « failed », il enverrait le rejeu vers un bus inconnu, donc loin de ce contrôle.
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\BusNameStamp' => '[{"busName":"inconnu"}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('stock'));
        self::assertEquals(new PaymentState(['paid'], failed: 1), self::state());

        self::retryFailed();

        self::assertEquals(new PaymentState(['paid']), self::state());
    }

    /**
     * Le sérialiseur lit toute classe qu'on lui nomme, même si personne n'a à l'envoyer ici.
     *
     * @param array<string, mixed> $body
     */
    #[TestWith(['payment.succeeded.v1', ['orderId' => self::ORDER, 'amountCents' => 1600]], 'événement que ce service publie')]
    #[TestWith(['job.refund_payment.v1', ['orderId' => self::ORDER, 'bankId' => 'banque-1', 'amountCents' => 1600]], 'travail interne')]
    #[TestWith([OrderCancelled::class, self::CANCELLED], 'nom de classe')]
    public function testAReadableMessageWithoutOwnerIsRefused(string $type, array $body): void
    {
        self::queue($type, $body);

        self::assertInstanceOf(ForgedEvent::class, self::work('orders', limit: 1));
    }

    /**
     * Symfony ne note pas une erreur déjà notée. Un faux qui apporte la sienne, maquillée, cacherait donc son refus au rejeu.
     */
    public function testAForgedErrorCannotHideTheRefusal(): void
    {
        self::queue('order.cancelled.v1', self::CANCELLED);
        $refusal = self::work('stock');
        self::assertInstanceOf(ForgedEvent::class, $refusal);
        self::retryFailed();

        $sameError = ['message' => '', 'code' => 0, 'class' => ForgedEvent::class, 'file' => $refusal->getFile(), 'line' => $refusal->getLine(), 'headers' => [], 'previous' => null, 'status' => 500, 'status_text' => '', 'trace' => [], 'trace_as_string' => ''];
        self::queue('order.cancelled.v1', self::CANCELLED, more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":0}]',
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\ErrorDetailsStamp' => json_encode([['exceptionClass' => \RuntimeException::class, 'exceptionCode' => 0, 'exceptionMessage' => 'Panne banale.', 'flattenException' => $sameError]], \JSON_THROW_ON_ERROR),
        ]);
        self::work('stock', comesBack: false);
        self::assertSame(1, self::state()->failed);

        self::retryFailed();

        self::assertEquals(new PaymentState(['paid']), self::state());
    }

    public function testAForgeryCannotPretendToBeSetAsideAlready(): void
    {
        self::queue('order.cancelled.v1', self::CANCELLED, more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":0}]',
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp' => '[{"originalReceiverName":"incoming"}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('stock', comesBack: false));
        self::assertEquals(new PaymentState(['paid'], failed: 1), self::state());
    }

    /** Construire un objet peut déjà avoir un effet, et l'auteur n'est contrôlé qu'après. */
    public function testAClassNameBuildsNothing(): void
    {
        $read = self::getContainer()->get('messenger.transport.interop_serializer')->decode([
            'body' => json_encode(self::CANCELLED, \JSON_THROW_ON_ERROR),
            'headers' => ['type' => OrderCancelled::class],
        ]);

        self::assertInstanceOf(MessageDecodingFailedException::class, $read->getMessage());
    }

    public function testTheOwnerOfATypeIsBelieved(): void
    {
        self::queue('order.cancelled.v1', self::CANCELLED);
        self::assertNull(self::work('orders'));
        self::assertSame(['paid, due'], self::state()->payments);

        self::queue('stock.reserved.v1', ['orderId' => '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16']);
        self::assertNull(self::work('stock'));
        self::assertSame(['paid, due', 'waiting'], self::state()->payments);
    }

    /**
     * Les en-têtes sont écrits par l'émetteur : il peut se dire relancé, ou déjà mis de côté.
     */
    public function testHeadersCannotPretendARetry(): void
    {
        self::queue('order.cancelled.v1', self::CANCELLED, more: [
            'X-Message-Stamp-Symfony\Component\Messenger\Stamp\RedeliveryStamp' => '[{"retryCount":1}]',
        ]);

        self::assertInstanceOf(ForgedEvent::class, self::work('stock', limit: 1, comesBack: false));

        self::assertSame(['paid'], self::state()->payments);
    }
}
