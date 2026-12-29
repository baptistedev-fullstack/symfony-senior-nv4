<?php

namespace App\Domain;

enum RefusalReason: string
{
    case Stock = 'stock';
    case Declined = 'declined';
    case Expired = 'expired';
    case Unreachable = 'unreachable';
}
