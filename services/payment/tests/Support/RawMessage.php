<?php

namespace App\Tests\Support;

use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Uid\Uuid;

/**
 * Un message écrit par un autre service, lisible ou non.
 */
final class RawMessage
{
    /**
     * Le sérialiseur renvoie tel quel le texte d'un message illisible : c'est le moyen d'écrire ici un JSON choisi.
     *
     * @param mixed                       $type un texte, sauf chez un émetteur qui se trompe
     * @param array<string, mixed>|string $body un tableau, ou le texte même pour un JSON coupé
     * @param array<string, string>       $more d'autres en-têtes
     */
    public static function of(mixed $type, array|string $body, ?string $messageId = null, array $more = []): Envelope
    {
        return MessageDecodingFailedException::wrap([
            'body' => \is_string($body) ? $body : json_encode($body, \JSON_THROW_ON_ERROR),
            'headers' => ['type' => $type, 'Content-Type' => 'application/json', 'message_id' => $messageId ?? Uuid::v7()->toRfc4122(), ...$more],
        ], 'Écrit par un test.');
    }
}
