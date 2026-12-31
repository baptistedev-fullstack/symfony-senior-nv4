<?php

namespace App\Tests\Support;

use App\Infrastructure\Messaging\RefuseForgedEvent;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Le transport en mémoire ne dit pas qui a publié. Ceci l'ajoute, comme RabbitMQ :
 * le compte de l'émetteur, puis celui du service lui-même quand le message revient d'une relance.
 */
#[AsMessageMiddleware('event.bus', before: RefuseForgedEvent::class)]
final class Broker implements MiddlewareInterface
{
    public ?string $account = 'orders';
    public bool $seesRetries = true;

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        if ('incoming' === $envelope->last(ReceivedStamp::class)?->getTransportName()) {
            $retried = $this->seesRetries && null !== $envelope->last(RedeliveryStamp::class);
            $delivery = new class($retried ? 'payment' : $this->account, $retried ? 'retry_payment' : 'events_'.$this->account) extends \AMQPEnvelope {
                public function __construct(private readonly ?string $account, private readonly string $exchange)
                {
                    parent::__construct();
                }

                public function getUserId(): ?string
                {
                    return $this->account;
                }

                public function getExchangeName(): string
                {
                    return $this->exchange;
                }
            };
            $envelope = $envelope->with(new AmqpReceivedStamp($delivery, 'payment'));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
