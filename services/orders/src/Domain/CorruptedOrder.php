<?php

namespace App\Domain;

/**
 * Des données qui ne forment pas une commande : une erreur du code, de la base ou d'un message, jamais de la personne.
 */
final class CorruptedOrder extends \DomainException
{
}
