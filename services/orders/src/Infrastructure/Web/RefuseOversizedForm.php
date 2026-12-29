<?php

namespace App\Infrastructure\Web;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Les formulaires de la boutique sont petits. Au-delà de ses propres limites, PHP ne lit qu'une partie de l'envoi, ou
 * rien, sans le dire à l'application : le début d'un envoi démesuré passerait pour une commande.
 */
#[AsEventListener]
final class RefuseOversizedForm
{
    private const BYTES = 16_384;

    /** Le formulaire en envoie sept. */
    private const FIELDS = 50;

    public function __invoke(RequestEvent $event): void
    {
        // La page d'erreur est une sous-requête, qui porte les mêmes champs.
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        // La taille annoncée, et la taille lue : un envoi en morceaux n'annonce rien.
        if ((int) $request->headers->get('Content-Length') > self::BYTES || \strlen($request->getContent()) > self::BYTES) {
            throw new HttpException(413);
        }
        if (\count($request->request->all(), \COUNT_RECURSIVE) > self::FIELDS) {
            throw new HttpException(400);
        }
    }
}
