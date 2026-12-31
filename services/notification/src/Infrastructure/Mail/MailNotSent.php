<?php

namespace App\Infrastructure\Mail;

/**
 * Sans le texte du serveur ni l'exception d'origine : un refus cite l'adresse, parfois sans son domaine, et cette erreur
 * est écrite au journal et gardée dans « failed ».
 */
final class MailNotSent extends \RuntimeException
{
    public static function because(\Throwable $error): self
    {
        return new self(\sprintf('Le serveur de mail n\'a pas pris l\'email (%s, code SMTP %s).', $error::class, $error->getCode() ?: 'absent'));
    }
}
