<?php

namespace App\Infrastructure\Messaging;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Lire un message ne doit jamais arrêter le worker : RabbitMQ redonnerait le même sans fin.
 * Un message illisible reste un message, dont les essais sont comptés avant qu'il soit mis de côté.
 *
 * Ce sérialiseur lit l'outbox et « failed ». Celui de RabbitMQ s'appuie sur lui, après BoundedSerializer.
 */
#[AsDecorator('messenger.transport.symfony_serializer')]
final readonly class SafeSerializer implements SerializerInterface
{
    /** Un nom public, comme « order.placed.v1 ». Symfony accepte aussi un nom de classe, et la construirait. */
    public const PUBLIC_NAME = '/^[a-z_]+(\.[a-z0-9_]+)+$/D';

    public function __construct(#[AutowireDecorated] private SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $error = null;
        if (preg_match(self::PUBLIC_NAME, $encodedEnvelope['headers']['type'] ?? '')) {
            try {
                return $this->inner->decode($encodedEnvelope);
            } catch (\Throwable $error) {
            }
        }

        // Sans type, Symfony ne lit que les tampons. Ils comptent les relances, qui sinon ne finiraient jamais.
        $withoutType = $encodedEnvelope;
        unset($withoutType['headers']['type']);
        $stamps = array_merge(...array_values($this->inner->decode($withoutType)->all()));

        return MessageDecodingFailedException::wrap($encodedEnvelope, $error?->getMessage() ?? 'Le type du message n’est pas un nom public.', previous: $error)->with(...$stamps);
    }

    public function encode(Envelope $envelope): array
    {
        // L'identifiant donné par RabbitMQ peut contenir des octets que le JSON refuse. Symfony l'ôte à la lecture.
        return $this->inner->encode($envelope->withoutAll(TransportMessageIdStamp::class));
    }
}
