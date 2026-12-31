<?php

namespace App\Domain;

enum ReservationStatus: string
{
    case Accepted = 'accepted';
    case Refused = 'refused';
    case Released = 'released';
}
