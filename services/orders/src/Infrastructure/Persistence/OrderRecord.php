<?php

namespace App\Infrastructure\Persistence;

use App\Domain\OrderStatus;
use App\Domain\RefusalReason;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne de la table, sans aucune règle. Seul OrderTranslator la lit ou l'écrit. Aucune colonne pour l'email.
 */
#[ORM\Entity]
#[ORM\Table(name: 'orders')]
class OrderRecord
{
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $id;

    #[ORM\Column(length: 18, unique: true)]
    public string $reference;

    // Unique : un formulaire ne donne qu'une commande.
    #[ORM\Column(type: Types::GUID, unique: true)]
    public string $formId;

    // En JSON : les lignes sont figées, et lues toujours ensemble.
    /** @var list<array{ref: string, name: string, cents: int, quantity: int}> */
    #[ORM\Column]
    public array $lines;

    // Se déduit des lignes : gardé pour découvrir, à la lecture, une commande abîmée.
    #[ORM\Column]
    public int $totalCents;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $placedAt;

    #[ORM\Column(length: 10)]
    public OrderStatus $status;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    public ?string $paymentUrl;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $paymentDeadline;

    #[ORM\Column(length: 11, nullable: true)]
    public ?RefusalReason $reason;

    /** @var list<array{ref: string, wanted: int, available: int}> */
    #[ORM\Column]
    public array $shortages;

    #[ORM\Column(nullable: true)]
    public ?int $refundedCents;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $refundedAt;
}
