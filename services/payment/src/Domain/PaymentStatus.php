<?php

namespace App\Domain;

enum PaymentStatus: string
{
    /** Le montant ou la réservation n'est pas encore connu : rien n'est demandé. */
    case Waiting = 'waiting';
    /** La banque est interrogée, sa réponse n'est pas encore enregistrée. */
    case Asked = 'asked';
    /** La page de paiement est ouverte au client. */
    case Open = 'open';
    case Paid = 'paid';
    case Failed = 'failed';
}
