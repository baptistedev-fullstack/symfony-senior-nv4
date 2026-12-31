<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\ForgedEvent;
use App\Infrastructure\Messaging\RefuseForgedEvent;
use App\Tests\Support\Broker;
use App\Tests\Support\Events;
use App\Tests\Support\ReceivesEvents;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\TraceableMiddleware;

/**
 * RabbitMQ garantit le compte qui publie, pas le type écrit dans le message. Le service compare les deux.
 */
final class ForgedEventsTest extends KernelTestCase
{
    use ReceivesEvents;

    public function testTheDefaultBusStartsWithThisControl(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $middlewares = iterator_to_array((new \ReflectionProperty(MessageBus::class, 'middlewareAggregate'))->getValue($bus)->getIterator(), false);
        // Le chronomètre du mode debug, puis notre faux RabbitMQ : aucun des deux n'existe en production.
        $real = array_filter($middlewares, static fn (object $middleware): bool => !$middleware instanceof TraceableMiddleware && !$middleware instanceof Broker);

        self::assertInstanceOf(RefuseForgedEvent::class, array_first($real));
    }

    /**
     * Paiement ne peut ni donner une adresse, ni confirmer ; Commande ne peut pas annoncer un remboursement.
     */
    #[TestWith(['order.contact.v1', 'payment'])]
    #[TestWith(['order.confirmed.v1', 'payment'])]
    #[TestWith(['payment.refunded.v1', 'orders'])]
    #[TestWith(['order.contact.v1', null], 'sans auteur')]
    #[TestWith(['order.contact.v1', 'notification'], 'compte du service, mais pas une relance')]
    public function testAForgedEventIsSetAsideAtOnceAndRefusedAgainWhenReplayed(string $type, ?string $account): void
    {
        self::receive(...Events::confirmed());
        [, $body] = 'payment.refunded.v1' === $type ? Events::refunded() : Events::contact('pirate@exemple.fr');
        self::queue($type, $body + ['totalCents' => 1]);

        self::assertInstanceOf(ForgedEvent::class, self::work($account, limit: 1));
        self::assertSame([[], 1], [self::mail()->sent, self::failedCount()]);
        self::assertSame([], self::getQueuedMessages('incoming'));

        self::retryFailed();

        self::assertSame([[], 0], [self::mail()->sent, self::failedCount()]);
        // L'adresse du propriétaire reste la bonne.
        self::receive(...Events::contact());
        self::assertSame(Events::EMAIL, self::mail()->sent[0]->getTo()[0]->getAddress());
    }
}
