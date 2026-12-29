<?php

namespace App\Infrastructure\Messaging;

use App\Application\OrderEvents;
use App\Domain\Event\ContactWasGiven;
use App\Domain\Event\OrderWasCancelled;
use App\Domain\Event\OrderWasConfirmed;
use App\Domain\Event\OrderWasPlaced;
use App\Domain\Event\OrderWasRefused;
use App\Domain\OrderLine;
use App\Infrastructure\Messaging\Published\OrderCancelled;
use App\Infrastructure\Messaging\Published\OrderConfirmed;
use App\Infrastructure\Messaging\Published\OrderContact;
use App\Infrastructure\Messaging\Published\OrderPlaced;
use App\Infrastructure\Messaging\Published\OrderRefused;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;

/**
 * Traduit chaque fait de la Commande en événement publié. Il entre dans l'outbox, dans la transaction du cas d'usage.
 *
 * L'identifiant de la commande est aussi celui de corrélation : les autres services le recopient, et l'annulation, qui
 * vient d'une autre requête, garde ainsi le même.
 */
final readonly class QueuedOrderEvents implements OrderEvents
{
    public function __construct(private MessageBusInterface $eventBus)
    {
    }

    public function publish(object ...$events): void
    {
        foreach ($events as $event) {
            $this->eventBus->dispatch(match ($event::class) {
                OrderWasPlaced::class => new OrderPlaced($event->orderId, array_map(
                    static fn (OrderLine $line): array => ['ref' => $line->ref, 'quantity' => $line->quantity],
                    $event->lines,
                ), $event->totalCents),
                ContactWasGiven::class => new OrderContact($event->orderId, $event->reference, $event->email),
                OrderWasConfirmed::class => new OrderConfirmed($event->orderId, $event->totalCents),
                OrderWasRefused::class => new OrderRefused($event->orderId, $event->reason->value),
                OrderWasCancelled::class => new OrderCancelled($event->orderId),
                default => throw new \LogicException('Événement sans traduction : '.$event::class),
            }, [new CorrelationStamp($event->orderId)]);
        }
    }
}
