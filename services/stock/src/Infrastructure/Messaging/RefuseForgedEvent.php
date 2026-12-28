<?php

namespace App\Infrastructure\Messaging;

use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Attribute\AsMessageMiddleware;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * RabbitMQ garantit le compte qui publie (« user_id »), mais ne lit pas le type écrit dans le message.
 * Sans ce contrôle, Paiement pourrait publier « order.placed.v1 » au nom de Commande.
 *
 * Il passe avant tous les autres, même celui qui rejette un message illisible : celui-ci serait relancé
 * par ce service, et son véritable auteur oublié.
 */
#[AsMessageMiddleware('event.bus', before: 'add_default_stamps_middleware')]
final class RefuseForgedEvent implements MiddlewareInterface
{
    /** Le compte RabbitMQ qui possède chaque famille d'événements écoutée ici. */
    private const OWNERS = ['order' => 'orders', 'payment' => 'payment'];

    /** Le retour de nos relances. Seul le compte de ce service peut y écrire. */
    private const RETRIES = 'retry_stock';

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        // Le transport, lui, n'est pas écrit par l'émetteur, qui peut se dire relancé ou déjà mis de côté.
        match ($envelope->last(ReceivedStamp::class)?->getTransportName()) {
            'incoming' => self::checkAuthor($envelope),
            'failed' => self::refuseAgain($envelope),
            default => null,
        };

        return $stack->next()->handle($envelope, $stack);
    }

    private static function checkAuthor(Envelope $envelope): void
    {
        $delivery = $envelope->last(AmqpReceivedStamp::class)?->getAmqpEnvelope();
        if (self::RETRIES === $delivery?->getExchangeName()) {
            return;
        }

        $author = $delivery?->getUserId();
        $message = $envelope->getMessage();
        $unreadable = $message instanceof MessageDecodingFailedException;
        $type = $unreadable ? $message->encodedEnvelope['headers']['type'] ?? '' : self::typeOf($message);
        $owner = self::OWNERS[strstr($type, '.', true)] ?? null;

        // Un type inconnu n'a pas de propriétaire. Il est illisible, donc sans effet : c'est une erreur ordinaire.
        if (null === $author || ($author !== $owner && !($unreadable && null === $owner))) {
            throw new ForgedEvent(\sprintf('Le compte « %s » ne peut pas publier « %s ».', $author ?? 'inconnu', $type));
        }
    }

    /**
     * Rejoué, un message n'a plus d'auteur : celui qui a été refusé le reste. Le rejeu le supprime.
     */
    private static function refuseAgain(Envelope $envelope): void
    {
        foreach ($envelope->all(ErrorDetailsStamp::class) as $error) {
            if (ForgedEvent::class === $error->getExceptionClass()) {
                throw new ForgedEvent($error->getExceptionMessage());
            }
        }
    }

    /**
     * Le type de la classe lue, et non celui de l'en-tête : le sérialiseur accepte aussi un nom de classe.
     */
    private static function typeOf(object $message): string
    {
        $attribute = (new \ReflectionClass($message))->getAttributes(AsMessage::class)[0] ?? null;

        return (string) $attribute?->newInstance()->serializedTypeName;
    }
}
