<?php

namespace App\Infrastructure\Messaging;

use App\Application\StockEvents;
use App\Domain\Event\StockWasRefused;
use App\Domain\Event\StockWasReserved;
use App\Domain\Shortage;
use App\Infrastructure\Messaging\Published\StockRefused;
use App\Infrastructure\Messaging\Published\StockReserved;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Traduit chaque réponse du Stock en événement publié. Il entre dans l'outbox, dans la transaction du cas d'usage.
 */
final readonly class QueuedStockEvents implements StockEvents
{
    public function __construct(private MessageBusInterface $eventBus)
    {
    }

    public function publish(object ...$events): void
    {
        foreach ($events as $event) {
            $this->eventBus->dispatch(match ($event::class) {
                StockWasReserved::class => new StockReserved($event->orderId),
                StockWasRefused::class => new StockRefused($event->orderId, array_map(
                    static fn (Shortage $shortage): array => ['ref' => $shortage->ref, 'wanted' => $shortage->wanted, 'available' => $shortage->available],
                    $event->shortages,
                )),
                default => throw new \LogicException('Événement sans traduction : '.$event::class),
            });
        }
    }
}
