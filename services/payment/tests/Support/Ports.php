<?php

namespace App\Tests\Support;

use App\Application\PaymentEvents;
use App\Application\Payments;
use App\Application\PreparePayment;
use App\Application\SettlePayment;
use App\Application\Transaction;
use App\Domain\Payment;

/**
 * Les ports et les cas d'usage, tels que l'application les branche.
 */
final readonly class Ports
{
    public function __construct(
        public Transaction $transaction,
        public Payments $payments,
        public PaymentEvents $events,
        public PreparePayment $preparePayment,
        public SettlePayment $settlePayment,
    ) {
    }

    /** Le paiement tel que la base le garde : une transaction vide Doctrine en finissant. Inconnu, il n'est pas créé. */
    public function read(string $orderId): Payment
    {
        $this->transaction->run(static fn () => null);

        return $this->transaction->run(fn (): Payment => $this->payments->getForChange($orderId));
    }
}
