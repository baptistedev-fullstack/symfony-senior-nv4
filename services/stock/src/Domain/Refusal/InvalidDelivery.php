<?php

namespace App\Domain\Refusal;

/** Une livraison compte de 1 à 10 000 exemplaires, et ne porte pas le stock au-delà d'un million. */
final class InvalidDelivery extends Refusal
{
}
