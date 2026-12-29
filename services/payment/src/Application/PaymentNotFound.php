<?php

namespace App\Application;

/**
 * La banque, l'horloge ou le client parle d'une commande dont ni le montant ni la réservation n'est arrivé : une
 * anomalie, mise de côté pour être examinée.
 */
final class PaymentNotFound extends \RuntimeException
{
}
