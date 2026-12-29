<?php

namespace App\Domain;

/**
 * La banque a reçu une autre somme que celle demandée : ni acceptée, ni rendue, quelqu'un doit regarder.
 */
final class WrongAmount extends \DomainException
{
}
