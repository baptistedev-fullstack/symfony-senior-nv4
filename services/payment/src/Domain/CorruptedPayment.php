<?php

namespace App\Domain;

/**
 * Des données qui ne forment pas un paiement : une erreur du code ou de la base.
 */
final class CorruptedPayment extends \DomainException
{
}
