<?php

namespace App\Application;

/**
 * Appelle la banque sans rien verrouiller, puis reporte sa réponse sous verrou. Pendant l'appel, le client a pu payer ou
 * annuler, et le délai se terminer : c'est l'état relu sous verrou qui décide de ce que vaut la réponse.
 */
final readonly class CallBank
{
    public function __construct(
        private Bank $bank,
        private SettlePayment $settlePayment,
    ) {
    }

    public function ask(string $orderId, int $cents, \DateTimeImmutable $deadline): void
    {
        $payment = $this->bank->ask($orderId, $cents, $deadline);
        $this->settlePayment->opened($orderId, $payment->id, $payment->url);
    }

    public function refund(string $orderId, string $bankId, int $cents): void
    {
        $this->bank->refund($orderId, $bankId, $cents);
        $this->settlePayment->refunded($orderId);
    }
}
