<?php

namespace App\Infrastructure\Messaging;

use App\Application\PaymentEvents;
use App\Domain\Event\BankMustBeAsked;
use App\Domain\Event\PaymentFailed;
use App\Domain\Event\PaymentSucceeded;
use App\Domain\Event\PaymentWasRefunded;
use App\Domain\Event\PaymentWasRequested;
use App\Domain\Event\RefundIsDue;
use App\Infrastructure\Jobs\AbandonPayment;
use App\Infrastructure\Jobs\AskBank;
use App\Infrastructure\Jobs\CheckDeadline;
use App\Infrastructure\Jobs\RefundPayment;
use App\Infrastructure\Messaging\Published\PaymentFailed as PublishedPaymentFailed;
use App\Infrastructure\Messaging\Published\PaymentRefunded;
use App\Infrastructure\Messaging\Published\PaymentRequested;
use App\Infrastructure\Messaging\Published\PaymentSucceeded as PublishedPaymentSucceeded;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchOnFailureStamp;

/**
 * Traduit chaque fait du Paiement : un événement publié, qui entre dans l'outbox, ou un travail interne, qui entre dans
 * sa propre file. Tout est écrit dans la base, dans la transaction du cas d'usage.
 */
final readonly class QueuedPaymentEvents implements PaymentEvents
{
    public function __construct(
        private MessageBusInterface $eventBus,
        #[Target('job.bus')] private MessageBusInterface $jobBus,
        private ClockInterface $clock,
    ) {
    }

    public function publish(object ...$events): void
    {
        foreach ($events as $event) {
            match ($event::class) {
                BankMustBeAsked::class => $this->askBank($event),
                RefundIsDue::class => $this->jobBus->dispatch(new RefundPayment($event->orderId, $event->bankId, $event->cents)),
                PaymentWasRequested::class => $this->request($event),
                PaymentSucceeded::class => $this->eventBus->dispatch(new PublishedPaymentSucceeded($event->orderId, $event->cents)),
                PaymentFailed::class => $this->eventBus->dispatch(new PublishedPaymentFailed($event->orderId, $event->reason->value)),
                PaymentWasRefunded::class => $this->eventBus->dispatch(new PaymentRefunded($event->orderId, $event->cents)),
                default => throw new \LogicException('Événement sans traduction : '.$event::class),
            };
        }
    }

    public function checkDeadlineAgain(string $orderId, \DateTimeImmutable $deadline): void
    {
        // Au moins une seconde : en retard sur la limite de quelques millisecondes, le worker tournerait en rond.
        $this->checkAfter($orderId, $deadline, minimum: 1000);
    }

    /** Quand la dernière relance échoue, Messenger envoie l'abandon à la place de la demande. */
    private function askBank(BankMustBeAsked $event): void
    {
        $this->jobBus->dispatch(
            new AskBank($event->orderId, $event->cents, $event->deadline),
            [new DispatchOnFailureStamp(new AbandonPayment($event->orderId))],
        );
    }

    /** Le client peut payer : le contrôle de la date limite part avec cette annonce, même si la limite est déjà passée. */
    private function request(PaymentWasRequested $event): void
    {
        $this->eventBus->dispatch(new PaymentRequested($event->orderId, $event->url, $event->deadline));
        $this->checkAfter($event->orderId, $event->deadline, minimum: 0);
    }

    /**
     * La seconde de la limite est comprise, d'où la seconde de plus.
     *
     * @param int $minimum l'attente la plus courte, en millisecondes
     */
    private function checkAfter(string $orderId, \DateTimeImmutable $deadline, int $minimum): void
    {
        $wait = 1000 * ($deadline->getTimestamp() + 1) - (int) $this->clock->now()->format('Uv');
        $this->jobBus->dispatch(new CheckDeadline($orderId), [new DelayStamp(max($minimum, $wait))]);
    }
}
