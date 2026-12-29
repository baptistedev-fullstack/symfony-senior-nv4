<?php

namespace App\Domain;

enum FailureReason: string
{
    case Declined = 'declined';
    case Expired = 'expired';
    case Unreachable = 'unreachable';
}
