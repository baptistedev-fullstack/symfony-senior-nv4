<?php

namespace App\Domain;

/**
 * Un fait à annoncer. Seuls la confirmation et le remboursement ont un montant, seul le refus a une raison.
 */
final readonly class Fact
{
    private function __construct(
        public FactKind $kind,
        public ?int $cents = null,
        public ?RefusalReason $reason = null,
    ) {
        if (null !== $cents && $cents < 1) {
            throw new \InvalidArgumentException('Un montant est positif.');
        }
    }

    public static function confirmed(int $cents): self
    {
        return new self(FactKind::Confirmed, cents: $cents);
    }

    public static function refused(RefusalReason $reason): self
    {
        return new self(FactKind::Refused, reason: $reason);
    }

    public static function cancelled(): self
    {
        return new self(FactKind::Cancelled);
    }

    public static function refunded(int $cents): self
    {
        return new self(FactKind::Refunded, cents: $cents);
    }
}
