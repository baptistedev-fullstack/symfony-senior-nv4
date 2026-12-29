<?php

namespace App\Domain;

use App\Domain\Event\BankMustBeAsked;
use App\Domain\Event\PaymentFailed;
use App\Domain\Event\PaymentSucceeded;
use App\Domain\Event\PaymentWasRefunded;
use App\Domain\Event\PaymentWasRequested;
use App\Domain\Event\RefundIsDue;

/**
 * Le paiement d'une commande : une seule tentative, et une seule décision entre « payé » et « échoué ».
 *
 * Commande, Stock et la banque parlent chacun de leur côté : leurs messages peuvent se croiser ou arriver deux fois.
 * L'argent reçu après un échec est toujours rendu, une seule fois.
 */
final class Payment
{
    /** @var list<object> */
    private array $events = [];

    private function __construct(
        public readonly string $orderId,
        private PaymentStatus $status,
        private ?int $cents,
        private bool $reserved,
        private ?\DateTimeImmutable $deadline,
        private ?string $bankId,
        private ?FailureReason $reason,
        private RefundStatus $refund,
    ) {
        $isWaiting = PaymentStatus::Waiting === $status;

        if ('' === $orderId || '' === $bankId || (null !== $cents && $cents < 1)) {
            throw new CorruptedPayment('Un identifiant n\'est jamais vide, ni un montant nul.');
        }
        if ($isWaiting === (null !== $cents && $reserved)) {
            throw new CorruptedPayment('Un paiement attend tant que le montant ou la réservation manque, et pas après.');
        }
        if ($isWaiting !== (null === $deadline)) {
            throw new CorruptedPayment('La date limite est fixée quand la banque est interrogée.');
        }
        if ((PaymentStatus::Failed === $status) !== (null !== $reason)) {
            throw new CorruptedPayment('Seul un paiement échoué a une raison, et il en a une.');
        }
        if (null !== $bankId && ($isWaiting || PaymentStatus::Asked === $status)) {
            throw new CorruptedPayment('La banque n\'a pas encore répondu.');
        }
        // Refusé ou abandonné, un paiement peut l'être avant que la réponse de la banque soit enregistrée.
        $needsTheBank = \in_array($status, [PaymentStatus::Open, PaymentStatus::Paid], true) || FailureReason::Expired === $reason || RefundStatus::None !== $refund;
        if ($needsTheBank && null === $bankId) {
            throw new CorruptedPayment('Un paiement ouvert, payé, expiré ou remboursé est connu de la banque.');
        }
        if (RefundStatus::None !== $refund && PaymentStatus::Paid !== $status && PaymentStatus::Failed !== $status) {
            throw new CorruptedPayment('Seul un paiement terminé se rembourse.');
        }
        $this->deadline = null === $deadline ? null : self::toTheSecond($deadline);
    }

    public static function start(string $orderId): self
    {
        return new self($orderId, PaymentStatus::Waiting, null, false, null, null, null, RefundStatus::None);
    }

    /**
     * Relit un paiement enregistré : ses invariants sont revérifiés.
     */
    public static function restore(string $orderId, PaymentStatus $status, ?int $cents, bool $reserved, ?\DateTimeImmutable $deadline, ?string $bankId, ?FailureReason $reason, RefundStatus $refund): self
    {
        return new self($orderId, $status, $cents, $reserved, $deadline, $bankId, $reason, $refund);
    }

    /**
     * @param \DateTimeImmutable $deadline la date limite, si la banque peut être interrogée dès maintenant
     */
    public function learnAmount(int $cents, \DateTimeImmutable $deadline): void
    {
        if ($cents < 1) {
            throw new \InvalidArgumentException('Un paiement a un montant positif.');
        }
        if (null !== $this->cents && $cents !== $this->cents) {
            throw new ContradictoryAnswer('Commande annonce un autre total pour la même commande.');
        }
        $this->cents = $cents;
        $this->askTheBankOnceReady($deadline);
    }

    /**
     * @param \DateTimeImmutable $deadline la date limite, si la banque peut être interrogée dès maintenant
     */
    public function learnReservation(\DateTimeImmutable $deadline): void
    {
        $this->reserved = true;
        $this->askTheBankOnceReady($deadline);
    }

    /** La banque a répondu : le client peut payer à cette adresse, sauf si tout est déjà décidé. */
    public function open(string $bankId, string $url): void
    {
        [, $deadline] = $this->request();
        $this->refuseAnotherBankPayment($bankId);
        $requested = new PaymentWasRequested($this->orderId, $url, $deadline);

        $this->bankId = $bankId;
        if (PaymentStatus::Asked === $this->status) {
            $this->status = PaymentStatus::Open;
            $this->events[] = $requested;
        }
    }

    /**
     * De l'argent est arrivé à la banque.
     *
     * @param \DateTimeImmutable $paidAt l'heure du paiement, et non celle de son annonce
     */
    public function receive(string $bankId, int $cents, \DateTimeImmutable $paidAt): void
    {
        [$asked, $deadline] = $this->request();
        $this->refuseAnotherBankPayment($bankId);
        if ($cents !== $asked) {
            throw new WrongAmount('La banque a reçu une autre somme que celle demandée.');
        }

        $this->bankId = $bankId;
        if ($this->isDecided()) {
            if (PaymentStatus::Failed === $this->status) {
                $this->giveBack($bankId, $asked);
            }

            return;
        }
        if (self::toTheSecond($paidAt) <= $deadline) {
            $this->status = PaymentStatus::Paid;
            $this->events[] = new PaymentSucceeded($this->orderId, $asked);

            return;
        }
        $this->fail(FailureReason::Expired);
        $this->giveBack($bankId, $asked);
    }

    /** La banque refuse : c'est définitif. */
    public function decline(): void
    {
        $this->request();
        if (PaymentStatus::Paid === $this->status) {
            throw new ContradictoryAnswer('La banque refuse un paiement qu\'elle avait encaissé.');
        }
        if (!$this->isDecided()) {
            $this->fail(FailureReason::Declined);
        }
    }

    public function expire(\DateTimeImmutable $now): void
    {
        if (PaymentStatus::Open === $this->status && self::toTheSecond($now) > $this->deadline) {
            $this->fail(FailureReason::Expired);
        }
    }

    /** La banque n'a jamais répondu. */
    public function abandon(): void
    {
        if (PaymentStatus::Asked === $this->status) {
            $this->fail(FailureReason::Unreachable);
        }
    }

    /** Le client annule sa commande. Commande ne l'accepte qu'une fois payée. */
    public function cancel(): void
    {
        if (PaymentStatus::Paid !== $this->status || null === $this->bankId || null === $this->cents) {
            throw new \DomainException('Une commande qui n\'est pas payée est annulée.');
        }
        $this->giveBack($this->bankId, $this->cents);
    }

    /** La banque a rendu l'argent. */
    public function refunded(): void
    {
        if (RefundStatus::None === $this->refund || null === $this->cents) {
            throw new \DomainException('Un remboursement que personne n\'a demandé est annoncé.');
        }
        if (RefundStatus::Due === $this->refund) {
            $this->refund = RefundStatus::Done;
            $this->events[] = new PaymentWasRefunded($this->orderId, $this->cents);
        }
    }

    public function status(): PaymentStatus
    {
        return $this->status;
    }

    public function cents(): ?int
    {
        return $this->cents;
    }

    public function isReserved(): bool
    {
        return $this->reserved;
    }

    public function deadline(): ?\DateTimeImmutable
    {
        return $this->deadline;
    }

    public function bankId(): ?string
    {
        return $this->bankId;
    }

    public function reason(): ?FailureReason
    {
        return $this->reason;
    }

    public function refund(): RefundStatus
    {
        return $this->refund;
    }

    /**
     * Rend les événements enregistrés, une seule fois.
     *
     * @return list<object>
     */
    public function pullEvents(): array
    {
        $events = $this->events;
        $this->events = [];

        return $events;
    }

    /**
     * La date limite fait partie de la demande. Elle est fixée ici, une fois : recalculée à chaque relance, elle
     * changerait la demande, et la banque refuserait la clé d'idempotence.
     */
    private function askTheBankOnceReady(\DateTimeImmutable $deadline): void
    {
        if (PaymentStatus::Waiting === $this->status && null !== $this->cents && $this->reserved) {
            $this->deadline = self::toTheSecond($deadline);
            $this->status = PaymentStatus::Asked;
            $this->events[] = new BankMustBeAsked($this->orderId, $this->cents, $this->deadline);
        }
    }

    /**
     * @return array{int, \DateTimeImmutable} le montant demandé à la banque, et la date limite
     */
    private function request(): array
    {
        if (null === $this->cents || null === $this->deadline) {
            throw new \DomainException('La banque répond à une demande qui n\'a pas été faite.');
        }

        return [$this->cents, $this->deadline];
    }

    /** Une commande n'a qu'un paiement à la banque. Un autre ferait rembourser le mauvais. */
    private function refuseAnotherBankPayment(string $bankId): void
    {
        if ('' === $bankId) {
            throw new \InvalidArgumentException('Un paiement de la banque a un identifiant.');
        }
        if (null !== $this->bankId && $bankId !== $this->bankId) {
            throw new ContradictoryAnswer('La banque parle d\'un autre paiement pour la même commande.');
        }
    }

    private function isDecided(): bool
    {
        return PaymentStatus::Paid === $this->status || PaymentStatus::Failed === $this->status;
    }

    private function fail(FailureReason $reason): void
    {
        $this->status = PaymentStatus::Failed;
        $this->reason = $reason;
        $this->events[] = new PaymentFailed($this->orderId, $reason);
    }

    private function giveBack(string $bankId, int $cents): void
    {
        if (RefundStatus::None === $this->refund) {
            $this->refund = RefundStatus::Due;
            $this->events[] = new RefundIsDue($this->orderId, $bankId, $cents);
        }
    }

    /**
     * La seconde est l'unité, comme dans la base et dans les messages : la même heure donne la même décision avec ou
     * sans ses fractions, et la seconde de la limite est comprise tout entière.
     */
    private static function toTheSecond(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->setMicrosecond(0);
    }
}
