<?php

namespace App\Infrastructure\Messaging;

/** Un événement d'une commande : après lui, il y a peut-être des emails à envoyer. */
interface AboutAnOrder
{
    public string $orderId { get; }
}
