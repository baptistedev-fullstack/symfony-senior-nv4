<?php

namespace App\Application;

/** Aucune réponse utilisable : on ne sait pas si la banque a reçu la demande. */
final class BankUnavailable extends \RuntimeException
{
}
