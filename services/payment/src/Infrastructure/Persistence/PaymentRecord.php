<?php

namespace App\Infrastructure\Persistence;

use App\Domain\FailureReason;
use App\Domain\PaymentStatus;
use App\Domain\RefundStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne de la table, sans aucune règle. Seul PaymentTranslator la lit ou l'écrit.
 */
#[ORM\Entity]
#[ORM\Table(name: 'payment')]
class PaymentRecord
{
    // Un paiement par commande.
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $orderId;

    #[ORM\Column(length: 7)]
    public PaymentStatus $status;

    #[ORM\Column(nullable: true)]
    public ?int $cents;

    #[ORM\Column]
    public bool $reserved;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $deadline;

    #[ORM\Column(length: 255, nullable: true)]
    public ?string $bankId;

    #[ORM\Column(length: 11, nullable: true)]
    public ?FailureReason $reason;

    #[ORM\Column(length: 4)]
    public RefundStatus $refund;
}
