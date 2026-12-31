<?php

namespace App\Domain;

/**
 * La banque, ou Commande, dit le contraire de ce qu'elle a déjà dit : une anomalie, mise de côté pour être examinée.
 */
final class ContradictoryAnswer extends \DomainException
{
}
