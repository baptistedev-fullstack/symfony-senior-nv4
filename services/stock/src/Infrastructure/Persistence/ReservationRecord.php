<?php

namespace App\Infrastructure\Persistence;

use App\Domain\ReservationStatus;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne de la table, sans aucune règle. Seul ReservationTranslator la lit ou l'écrit.
 */
#[ORM\Entity]
#[ORM\Table(name: 'reservation')]
class ReservationRecord
{
    // Aucune clé étrangère : la commande est dans un autre service.
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $orderId;

    /** @var array<string, int> */
    #[ORM\Column]
    public array $quantities;

    #[ORM\Column(length: 10)]
    public ReservationStatus $status;

    /** @var list<array{ref: string, wanted: int, available: int}> */
    #[ORM\Column]
    public array $shortages;
}
