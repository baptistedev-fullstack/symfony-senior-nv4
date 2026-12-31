<?php

namespace App;

/** Le bouton choisi par le client. */
enum Decision: string
{
    case Pay = 'pay';
    case Decline = 'decline';
    case Late = 'late';
}
