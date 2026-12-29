<?php

namespace App\Domain;

/** Ses messages ne recopient jamais la valeur reçue : ils vont au journal et dans « failed ». */
final class InvalidContact extends \DomainException
{
}
