<?php

namespace App\Application;

/**
 * La banque. Répéter une demande est sans danger : la même commande donne la même demande, et la même réponse.
 *
 * Un appel peut durer plusieurs secondes : il se fait hors de toute transaction.
 */
interface Bank
{
    /**
     * @throws BankUnavailable
     * @throws BankRefused
     */
    public function ask(string $orderId, int $cents, \DateTimeImmutable $deadline): BankPayment;

    /**
     * @throws BankUnavailable
     * @throws BankRefused
     */
    public function refund(string $orderId, string $bankId, int $cents): void;
}
