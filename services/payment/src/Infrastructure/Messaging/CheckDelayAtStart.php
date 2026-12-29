<?php

namespace App\Infrastructure\Messaging;

use App\Application\PaymentDelay;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;

/**
 * Symfony ne construit un service qu'au premier usage : un mauvais PAYMENT_DELAY ne se verrait qu'à la première
 * commande, qui finirait dans « failed ». Construire le délai ici arrête le worker dès son démarrage.
 */
#[AsEventListener]
final readonly class CheckDelayAtStart
{
    public function __construct(#[Autowire(env: 'PAYMENT_DELAY')] private string $delay)
    {
    }

    public function __invoke(WorkerStartedEvent $event): void
    {
        new PaymentDelay($this->delay);
    }
}
