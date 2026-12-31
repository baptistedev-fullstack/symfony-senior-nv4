<?php

namespace App\Infrastructure\Messaging;

use Doctrine\DBAL\Exception\ConnectionException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Base coupée plus longtemps que les cinq relances, un message finirait dans « failed » dès son retour, et la commande
 * resterait bloquée jusqu'à ce que quelqu'un le rejoue. Il attend donc, aussi longtemps qu'il le faut.
 *
 * Seule la connexion est concernée : serveur arrêté, en démarrage, qui refuse d'ouvrir, ou connexion coupée. Un mot de
 * passe faux en fait partie : « failed » est dans la même base, et ne pourrait pas s'écrire non plus. Le journal répète
 * l'erreur toutes les cinq secondes, et tout reprend une fois le réglage corrigé.
 */
final readonly class WaitForDatabase implements MiddlewareInterface
{
    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        try {
            return $stack->next()->handle($envelope, $stack);
        } catch (\Throwable $error) {
            if (null === $envelope->last(ReceivedStamp::class) || !self::isLostConnection($error)) {
                throw $error;
            }

            // Symfony ajoute un au compte à chaque relance. L'attente n'en est pas une : une autre erreur, au retour de la
            // base, doit garder les siennes.
            $count = RedeliveryStamp::getRetryCountFromEnvelope($envelope);

            throw new DatabaseUnreachable($envelope->withoutAll(RedeliveryStamp::class)->with(new RedeliveryStamp($count - 1)), $error);
        }
    }

    /** L'erreur d'un handler, ou celle d'un envoi vers l'outbox, enveloppe celle de Doctrine. */
    private static function isLostConnection(\Throwable $error): bool
    {
        for ($cause = $error; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof ConnectionException) {
                return true;
            }
        }

        return false;
    }
}
