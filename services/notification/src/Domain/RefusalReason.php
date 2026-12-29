<?php

namespace App\Domain;

/** Les raisons de refus qu'annonce « order.refused.v1 ». */
enum RefusalReason: string
{
    case Stock = 'stock';
    case Declined = 'declined';
    case Expired = 'expired';
    case Unreachable = 'unreachable';
}
