<?php

namespace App\Infrastructure\Messaging;

use App\Infrastructure\Tracing\TraceStamp;
use App\Infrastructure\Tracing\TraceStampHeaderMapper;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Ce qui entre de RabbitMQ, ou y part, a une taille bornée et des en-têtes connus.
 *
 * Sans cela, un message trop gros épuise la mémoire, sa relance dépasse la limite d'AMQP, ou PostgreSQL le refuse.
 * Chaque fois, le worker s'arrête, RabbitMQ redonne le message, et la file n'avance plus.
 */
#[AsDecorator('messenger.transport.interop_serializer')]
final readonly class BoundedSerializer implements SerializerInterface
{
    /**
     * Les seuls en-têtes gardés, et leur taille en octets.
     *
     * Un émetteur peut écrire tous les tampons de Messenger. Seul le compte des relances est cru : le forger ne fait
     * que renoncer à ses propres relances. L'erreur (ErrorDetailsStamp) ou la mise de côté (SentToFailureTransportStamp),
     * forgées, cacheraient un faux : le service ne les lit que dans « failed », où il les a lui-même écrites.
     */
    public const HEADERS = [
        'type' => 100,
        'Content-Type' => 100,
        // La largeur de la colonne « message_id » de l'inbox.
        'message_id' => 190,
        'correlation_id' => 255,
        'causation_id' => 255,
        TraceStampHeaderMapper::HEADER => 55,
        'X-Message-Stamp-'.RedeliveryStamp::class => 1000,
    ];

    private const BODY = 65_536;

    /** Ce qu'on garde d'un corps refusé : en base64, il reste sous la borne, et n'est donc pas coupé à chaque relance. */
    private const EXCERPT = 45_000;

    public function __construct(#[AutowireDecorated] private SerializerInterface $inner)
    {
    }

    public function decode(array $encodedEnvelope): Envelope
    {
        $body = $encodedEnvelope['body'];
        $refused = \strlen($body) > self::BODY || self::text($body) !== $body;

        $headers = [];
        foreach (self::known($encodedEnvelope['headers'] ?? []) as $name => $value) {
            $headers[$name] = mb_strcut(self::text($value), 0, self::HEADERS[$name]);
            $refused = $refused || $headers[$name] !== $value;
        }

        if ($refused) {
            // Ce n'est plus du JSON : le message suit le chemin d'un message illisible.
            $body = \sprintf('Message de %d octets, refusé. En base64 : %s', \strlen($body), base64_encode(substr($body, 0, self::EXCERPT)));
        }

        // Sans ce tampon, Symfony recopierait dans la relance tous les en-têtes reçus.
        return $this->inner->decode(['body' => $body, 'headers' => $headers])->with(new AmqpStamp(attributes: ['headers' => []]));
    }

    public function encode(Envelope $envelope): array
    {
        $encoded = $this->inner->encode($envelope);

        return ['headers' => self::known($encoded['headers'] ?? [])] + $encoded;
    }

    /**
     * @param array<string, mixed> $headers
     *
     * @return array<string, string>
     */
    private static function known(array $headers): array
    {
        // Un en-tête AMQP peut aussi être un nombre, une date ou une liste. Aucun des nôtres ne l'est.
        $known = array_filter(array_intersect_key($headers, self::HEADERS), \is_string(...));
        // La trace ne sert qu'à suivre la commande : mal écrite, elle est ôtée, et le message reste lisible.
        if (1 !== preg_match(TraceStamp::FORMAT, $known[TraceStampHeaderMapper::HEADER] ?? '')) {
            unset($known[TraceStampHeaderMapper::HEADER]);
        }

        return $known;
    }

    /**
     * PostgreSQL ne garde ni un octet nul, ni ce qui n'est pas de l'UTF-8.
     */
    private static function text(string $value): string
    {
        return str_replace("\0", '', mb_scrub($value));
    }
}
