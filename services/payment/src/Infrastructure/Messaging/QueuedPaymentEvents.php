<?php

namespace App\Infrastructure\Messaging;

use App\Application\PaymentEvents;
use App\Domain\Event\BankMustBeAsked;
use App\Domain\Event\PaymentFailed;
use App\Domain\Event\PaymentSucceeded;
use App\Domain\Event\PaymentWasRefunded;
use App\Domain\Event\PaymentWasRequested;
use App\Domain\Event\RefundIsDue;
use App\Infrastructure\Jobs\AskBank;
use App\Infrastructure\Jobs\RefundPayment;
use App\Infrastructure\Messaging\Published\PaymentFailed as PublishedPaymentFailed;
use App\Infrastructure\Messaging\Published\PaymentRefunded;
use App\Infrastructure\Messaging\Published\PaymentRequested;
use App\Infrastructure\Messaging\Published\PaymentSucceeded as PublishedPaymentSucceeded;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Traduit chaque fait du Paiement : un événement publié, qui entre dans l'outbox, ou un travail interne, qui entre dans
 * sa propre file. Tout est écrit dans la base, dans la transaction du cas d'usage.
 */
final readonly class QueuedPaymentEvents implements PaymentEvents
{
    public function __construct(private MessageBusInterface $eventBus)
    {
    }

    public function publish(object ...$events): void
    {
        foreach ($events as $event) {
            $this->eventBus->dispatch(match ($event::class) {
                BankMustBeAsked::class => new AskBank($event->orderId, $event->cents, $event->deadline),
                RefundIsDue::class => new RefundPayment($event->orderId, $event->bankId, $event->cents),
                PaymentWasRequested::class => new PaymentRequested($event->orderId, $event->url, $event->deadline),
                PaymentSucceeded::class => new PublishedPaymentSucceeded($event->orderId, $event->cents),
                PaymentFailed::class => new PublishedPaymentFailed($event->orderId, $event->reason->value),
                PaymentWasRefunded::class => new PaymentRefunded($event->orderId, $event->cents),
                default => throw new \LogicException('Événement sans traduction : '.$event::class),
            });
        }
    }
}
