<?php

namespace App\Infrastructure\Messaging;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Quoi qu'un autre service envoie, le lire ne doit pas arrêter le worker : RabbitMQ redonnerait le même message
 * sans fin, et la file n'avancerait plus. Un message illisible reste un message : il est compté, puis mis de côté.
 *
 * Les deux sérialiseurs sont décorés : l'un lit RabbitMQ, l'autre l'outbox et « failed ».
 */
#[AsDecorator('messenger.transport.interop_serializer')]
#[AsDecorator('messenger.transport.symfony_serializer')]
final readonly class SafeSerializer implements SerializerInterface
{
    /** Un nom public, comme « order.placed.v1 ». Symfony accepte aussi un nom de classe, et la construirait. */
    private const PUBLIC_NAME = '/^[a-z_]+(\.[a-z0-9_]+)+$/D';

    public function __construct(#[AutowireDecorated] private SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $encodedEnvelope = self::storable($encodedEnvelope);
        $type = $encodedEnvelope['headers']['type'] ?? null;
        $error = null;

        if (\is_string($type) && preg_match(self::PUBLIC_NAME, $type)) {
            try {
                return $this->inner->decode($encodedEnvelope);
            } catch (\Throwable $error) {
            }
        }

        // Sans type, Symfony ne lit que les tampons, et ôte ceux qu'un émetteur n'a pas à écrire. Il faut garder les autres :
        // ils comptent les relances, qui sinon ne finiraient jamais.
        unset($encodedEnvelope['headers']['type']);
        $unreadable = $this->inner->decode($encodedEnvelope);
        $message = $unreadable->getMessage();
        if ($message instanceof MessageDecodingFailedException) {
            $encodedEnvelope = $message->encodedEnvelope;
        }
        if (null !== $type) {
            $encodedEnvelope['headers']['type'] = $type;
        }

        return MessageDecodingFailedException::wrap($encodedEnvelope, $error?->getMessage() ?? 'Le type du message n’est pas un nom public.', previous: $error)
            ->with(...array_merge(...array_values($unreadable->all())));
    }

    public function encode(Envelope $envelope): array
    {
        return $this->inner->encode($envelope);
    }

    /**
     * PostgreSQL ne garde que du texte : avec d'autres octets, l'écriture dans « failed » échouerait et arrêterait
     * le worker. Un tel message est donc rendu illisible. Son corps reste entier, en base64, pour qui l'examinera.
     *
     * @param array{body: string, headers?: array<string, string>, extra?: array<string, mixed>} $encodedEnvelope
     *
     * @return array{body: string, headers?: array<string, string>, extra?: array<string, mixed>}
     */
    private static function storable(array $encodedEnvelope): array
    {
        $body = $encodedEnvelope['body'];
        $headers = $encodedEnvelope['headers'] ?? [];
        if (mb_check_encoding($body, 'UTF-8') && !str_contains($body, "\0") && false !== json_encode($headers)) {
            return $encodedEnvelope;
        }

        return [
            'body' => 'base64:'.base64_encode($body),
            'headers' => json_decode((string) json_encode($headers, \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR), true),
        ] + $encodedEnvelope;
    }
}
