<?php

namespace App\Domain;

/**
 * L'argent à rendre. Ce n'est pas un état du paiement : un paiement réussi puis annulé reste réussi.
 */
enum RefundStatus: string
{
    case None = 'none';
    case Due = 'due';
    case Done = 'done';
}
