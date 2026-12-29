<?php

namespace App\Infrastructure\Jobs;

use App\Application\SettlePayment;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler(bus: 'job.bus')]
final readonly class RecordBankAnswerHandler
{
    public function __construct(private SettlePayment $settlePayment)
    {
    }

    public function __invoke(RecordBankAnswer $job): void
    {
        $data = json_decode($job->payload, true)['data'] ?? null;
        $orderId = $data['reference'] ?? null;
        $bankId = $data['paymentId'] ?? null;
        if (!\is_string($orderId) || !Uuid::isValid($orderId) || !\is_string($bankId) || 1 !== preg_match('/^[\x21-\x7E]{1,255}$/D', $bankId)) {
            throw new UnreadableBankAnswer('Le webhook ne désigne pas une commande et son paiement.');
        }

        match ($job->type) {
            RecordBankAnswer::PAID => $this->settlePayment->received($orderId, $bankId, self::cents($data), self::paidAt($data)),
            RecordBankAnswer::DECLINED => $this->settlePayment->declined($orderId, $bankId),
            default => throw new UnreadableBankAnswer('Type de webhook inconnu.'),
        };
    }

    /**
     * @param array<mixed> $data
     */
    private static function cents(array $data): int
    {
        $cents = $data['amountCents'] ?? null;

        return \is_int($cents) ? $cents : throw new UnreadableBankAnswer('Le webhook ne donne pas un montant en centimes.');
    }

    /**
     * @param array<mixed> $data
     */
    private static function paidAt(array $data): \DateTimeImmutable
    {
        $text = $data['paidAt'] ?? null;
        // PHP lève une erreur sur un octet nul, au lieu de refuser la date.
        $paidAt = \is_string($text) && !str_contains($text, "\0") ? \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $text) : false;
        // Un 30 février serait accepté, reporté au 2 mars.
        if (false === $paidAt || false !== \DateTimeImmutable::getLastErrors()) {
            throw new UnreadableBankAnswer('Le webhook ne donne pas l\'heure du paiement.');
        }

        return $paidAt;
    }
}
