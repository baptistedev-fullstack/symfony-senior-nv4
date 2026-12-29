<?php

namespace App\Application;

/** Le paiement ouvert par la banque, et la page où le client le règle. */
final readonly class BankPayment
{
    public function __construct(
        public string $id,
        public string $url,
    ) {
    }
}
