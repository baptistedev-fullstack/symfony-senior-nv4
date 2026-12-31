<?php

namespace App\Entity;

enum PaymentStatus: string
{
    case Pending = 'pending';
    /** Accepté par le client, qui sera débité après la date limite. */
    case Late = 'late';
    case Paid = 'paid';
    case Declined = 'declined';
}
