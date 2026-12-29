<?php

namespace App\Domain;

enum OrderStatus: string
{
    /** Le stock n'a pas encore répondu, ou la banque n'a pas encore donné sa page de paiement. */
    case Checking = 'checking';
    case ToPay = 'to_pay';
    case Confirmed = 'confirmed';
    case Refused = 'refused';
    case Cancelled = 'cancelled';
}
