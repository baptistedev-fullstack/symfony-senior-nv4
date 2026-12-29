<?php

namespace App\Infrastructure\Web;

use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\FlowContextMiddleware;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\RemoteEvent\Messenger\ConsumeRemoteEventMessage;
use Symfony\Component\Uid\Uuid;

/**
 * La banque répond par une nouvelle requête, qui ne connaît pas l'identifiant de corrélation. La commande que son
 * webhook cite est cet identifiant : elle renoue avec l'histoire commencée ailleurs.
 */
#[AsMessageMiddleware('*', before: FlowContextMiddleware::class)]
final class FollowBankAnswer implements MiddlewareInterface
{
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        if ($message instanceof ConsumeRemoteEventMessage) {
            $orderId = $message->getEvent()->getPayload()['data']['reference'] ?? null;
            if (\is_string($orderId) && Uuid::isValid($orderId)) {
                $envelope = $envelope->with(new CorrelationStamp($orderId));
            }
        }

        return $stack->next()->handle($envelope, $stack);
    }
}
