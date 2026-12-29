<?php

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une ligne de la table, sans aucune règle. Seuls CustomerTranslator et DoctrineCustomers la lisent ou l'écrivent.
 */
#[ORM\Entity]
#[ORM\Table(name: 'customer')]
class CustomerRecord
{
    // Aucune clé étrangère : la commande est dans un autre service.
    #[ORM\Id]
    #[ORM\Column(type: Types::GUID)]
    public string $orderId;

    /** Le premier message reçu pour la commande : l'oubli compte depuis lui. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $receivedAt;

    #[ORM\Column(length: 254, nullable: true)]
    public ?string $email;

    #[ORM\Column(length: 18, nullable: true)]
    public ?string $reference;

    #[ORM\Column]
    public bool $forgotten;

    /** @var array<string, array<string, mixed>> par genre de fait : « sent », et « cents » ou « reason » */
    #[ORM\Column]
    public array $facts;
}
