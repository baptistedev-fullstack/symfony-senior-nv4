<?php

namespace App\Domain;

/**
 * Ce qu'on annonce au client, un email chacun. L'ordre des cas est celui de l'histoire d'une commande, et celui des envois.
 */
enum FactKind: string
{
    case Confirmed = 'confirmed';
    case Refused = 'refused';
    case Cancelled = 'cancelled';
    case Refunded = 'refunded';
}
