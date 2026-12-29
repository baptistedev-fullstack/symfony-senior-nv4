<?php

namespace App;

use App\Entity\BankPayment;
use App\Entity\BankRefund;
use App\Entity\OutgoingWebhook;
use App\Entity\PaymentStatus;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Clock\ClockInterface;

/**
 * Chaque opération lit puis écrit dans une transaction, qui tient le verrou d'écriture de SQLite dès son début : deux
 * demandes en même temps passent l'une après l'autre, et la seconde voit ce qu'a fait la première.
 */
final readonly class Bank
{
    public function __construct(private EntityManagerInterface $entityManager, private ClockInterface $clock)
    {
    }

    /**
     * La date limite peut être passée : une demande répétée après un long silence doit aboutir.
     *
     * @return array{BankPayment, bool} le paiement, et s'il vient d'être créé
     */
    public function openPayment(string $key, string $reference, int $cents, \DateTimeImmutable $expiresAt): array
    {
        $expiresAt = $expiresAt->setTimezone(new \DateTimeZone('UTC'));
        $fingerprint = self::fingerprint($reference, $cents, $expiresAt->getTimestamp());

        [$payment, $created] = $this->entityManager->wrapInTransaction(function () use ($key, $reference, $cents, $expiresAt, $fingerprint): array {
            $known = $this->entityManager->getRepository(BankPayment::class)->findOneBy(['idempotencyKey' => $key]);
            if (null !== $known) {
                return [$known, false];
            }
            $payment = new BankPayment($key, $fingerprint, $reference, $cents, $expiresAt);
            $this->entityManager->persist($payment);

            return [$payment, true];
        });
        if ($payment->fingerprint !== $fingerprint) {
            throw new Refused(409, 'Cette clé d’idempotence a déjà servi pour une autre demande.');
        }

        return [$payment, $created];
    }

    /**
     * Un paiement ne se décide qu'une fois : ensuite, les boutons ne changent plus rien.
     *
     * @return ?BankPayment rien si le paiement n'existe pas
     */
    public function decide(string $paymentId, Decision $decision): ?BankPayment
    {
        return $this->entityManager->wrapInTransaction(function () use ($paymentId, $decision): ?BankPayment {
            $payment = $this->entityManager->find(BankPayment::class, $paymentId);
            if (PaymentStatus::Pending !== $payment?->status) {
                return $payment;
            }

            match ($decision) {
                Decision::Pay => $payment->pay($this->clock->now()),
                Decision::Decline => $payment->decline(),
                Decision::Late => $payment->payLate(),
            };
            // « Après le délai » : rien à annoncer avant l'encaissement.
            if (PaymentStatus::Late !== $payment->status) {
                $this->announce($payment);
            }

            return $payment;
        });
    }

    /** Encaisse les paiements « après le délai » dont l'heure est venue. */
    public function collectLatePayments(): void
    {
        $this->entityManager->wrapInTransaction(function (): void {
            $due = $this->entityManager
                ->createQuery('SELECT p FROM '.BankPayment::class.' p WHERE p.status = :late AND p.collectAt <= :now')
                ->setParameter('late', PaymentStatus::Late)
                ->setParameter('now', $this->clock->now(), 'datetime_immutable')
                ->setHint(Query::HINT_REFRESH, true)
                ->getResult();
            foreach ($due as $payment) {
                $payment->pay($this->clock->now());
                $this->announce($payment);
            }
        });
    }

    /**
     * @return array{BankRefund, bool} le remboursement, et s'il vient d'être fait
     */
    public function refund(string $key, string $paymentId, int $cents): array
    {
        $fingerprint = self::fingerprint($paymentId, $cents);

        [$refund, $created] = $this->entityManager->wrapInTransaction(function () use ($key, $paymentId, $cents, $fingerprint): array {
            $known = $this->entityManager->getRepository(BankRefund::class)->findOneBy(['idempotencyKey' => $key]);
            if (null !== $known) {
                return [$known, false];
            }
            $payment = $this->entityManager->find(BankPayment::class, $paymentId);
            if (!$payment?->refund($cents)) {
                return [null, false];
            }
            $refund = new BankRefund($key, $fingerprint, $paymentId, $cents);
            $this->entityManager->persist($refund);

            return [$refund, true];
        });
        if (null === $refund) {
            throw new Refused(422, 'Paiement inconnu ou non encaissé, ou montant supérieur à ce qui reste à rembourser.');
        }
        if ($refund->fingerprint !== $fingerprint) {
            throw new Refused(409, 'Cette clé d’idempotence a déjà servi pour une autre demande.');
        }

        return [$refund, $created];
    }

    /** Le webhook est enregistré dans la transaction qui décide : un arrêt juste après ne le perd pas. */
    private function announce(BankPayment $payment): void
    {
        $this->entityManager->persist(new OutgoingWebhook(
            PaymentStatus::Paid === $payment->status ? 'payment.paid' : 'payment.declined',
            [
                'paymentId' => $payment->id,
                'reference' => $payment->reference,
                'amountCents' => $payment->amountCents,
                'paidAt' => $payment->paidAt?->format(\DateTimeInterface::ATOM),
            ],
            $this->clock->now(),
        ));
    }

    private static function fingerprint(string|int ...$values): string
    {
        return hash('sha256', json_encode($values, \JSON_THROW_ON_ERROR));
    }
}
