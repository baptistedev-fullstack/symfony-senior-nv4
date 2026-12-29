<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
class BankPayment
{
    /** « Payer après le délai » : encaissé ce nombre de secondes après la date limite. */
    private const LATE_AFTER = 5;

    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public private(set) string $id;

    #[ORM\Column(enumType: PaymentStatus::class)]
    public private(set) PaymentStatus $status = PaymentStatus::Pending;

    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $paidAt = null;

    /** Seulement pour un paiement « après le délai » : l'heure à laquelle l'encaisser. */
    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $collectAt = null;

    #[ORM\Column]
    public private(set) int $refundedCents = 0;

    public function __construct(
        #[ORM\Column(length: 190, unique: true)]
        public private(set) string $idempotencyKey,
        /** Empreinte de la demande : la même clé avec un autre contenu est refusée. */
        #[ORM\Column(length: 64)]
        public private(set) string $fingerprint,
        /** L'identifiant de la commande, tel que Paiement le connaît. */
        #[ORM\Column(length: 100)]
        public private(set) string $reference,
        #[ORM\Column]
        public private(set) int $amountCents,
        /** En UTC : SQLite ne garde pas le fuseau. */
        #[ORM\Column]
        public private(set) \DateTimeImmutable $expiresAt,
    ) {
        $this->id = Uuid::v4()->toRfc4122();
    }

    public function pay(\DateTimeImmutable $now): void
    {
        $this->status = PaymentStatus::Paid;
        $this->paidAt = $now;
    }

    public function decline(): void
    {
        $this->status = PaymentStatus::Declined;
    }

    public function payLate(): void
    {
        $this->status = PaymentStatus::Late;
        $this->collectAt = $this->expiresAt->modify('+'.self::LATE_AFTER.' seconds');
    }

    public function paidCents(): int
    {
        return PaymentStatus::Paid === $this->status ? $this->amountCents : 0;
    }

    /** Jamais plus de remboursé que d'encaissé. */
    public function refund(int $cents): bool
    {
        if ($cents > $this->paidCents() - $this->refundedCents) {
            return false;
        }
        $this->refundedCents += $cents;

        return true;
    }
}
