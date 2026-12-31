<?php

namespace App\Domain;

/** Un message dit autre chose que ce qui est déjà connu de la commande : une personne doit regarder. */
final class ContradictoryMessage extends \DomainException
{
}
