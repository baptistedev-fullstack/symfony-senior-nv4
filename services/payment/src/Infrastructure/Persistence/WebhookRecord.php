<?php

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un webhook déjà reçu. La banque répète le sien, sous le même identifiant, tant qu'elle n'a pas reçu notre réponse.
 */
#[ORM\Entity]
#[ORM\Table(name: 'webhook_event')]
class WebhookRecord
{
    // L'empreinte de l'identifiant : sa taille est connue, quoi qu'écrive la banque.
    #[ORM\Id]
    #[ORM\Column(length: 64)]
    public string $fingerprint;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $receivedAt;
}
