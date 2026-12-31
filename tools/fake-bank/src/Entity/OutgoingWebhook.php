<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * Un webhook à porter à Paiement, enregistré avec le paiement : l'un ne va pas sans l'autre.
 */
#[ORM\Entity]
class OutgoingWebhook
{
    /** Les premières attentes, en secondes ; ensuite, toujours la dernière valeur, jusqu'à une réponse 2xx. */
    private const WAITS = [1, 2, 4, 8, 10];

    /** Le « Webhook-Id », le même à chaque envoi : c'est à lui que le destinataire reconnaît un doublon. */
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public private(set) string $id;

    #[ORM\Column]
    public private(set) int $attempts = 0;

    /** Rien une fois reçu. */
    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $nextAttemptAt;

    #[ORM\Column(nullable: true)]
    public private(set) ?\DateTimeImmutable $deliveredAt = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        #[ORM\Column(length: 50)]
        public private(set) string $type,
        #[ORM\Column]
        public private(set) array $data,
        \DateTimeImmutable $now,
    ) {
        $this->id = Uuid::v4()->toRfc4122();
        $this->nextAttemptAt = $now;
    }

    public function delivered(\DateTimeImmutable $now): void
    {
        ++$this->attempts;
        $this->deliveredAt = $now;
        $this->nextAttemptAt = null;
    }

    /**
     * @return int l'attente avant le prochain essai, en secondes
     */
    public function failed(\DateTimeImmutable $now): int
    {
        $wait = self::WAITS[min($this->attempts, \count(self::WAITS) - 1)];
        ++$this->attempts;
        // La base ne garde que des secondes entières : on arrondit au-dessus, pour ne pas attendre moins.
        $this->nextAttemptAt = $now->modify(\sprintf('+%d seconds', $wait + ('000000' === $now->format('u') ? 0 : 1)));

        return $wait;
    }
}
