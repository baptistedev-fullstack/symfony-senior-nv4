<?php

namespace App\Infrastructure\Messaging;

use App\Infrastructure\Messaging\Published\Event;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * Donne à chaque événement publié sa clé de routage, qui est son type, et son auteur.
 */
final class RoutingKeyMiddleware implements MiddlewareInterface
{
    /** Le compte RabbitMQ de ce service. RabbitMQ refuse un « user_id » différent du compte connecté. */
    private const ACCOUNT = 'payment';

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        // Le relais retrouve dans l'outbox ce qui a été posé à l'envoi.
        if ($message instanceof Event && null === $envelope->last(ReceivedStamp::class)) {
            $type = (new \ReflectionClass($message))->getAttributes(AsMessage::class)[0]->newInstance()->serializedTypeName;
            $envelope = $envelope->with(new AmqpStamp($type, \AMQP_MANDATORY, ['user_id' => self::ACCOUNT]));
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
