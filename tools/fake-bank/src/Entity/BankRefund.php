<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity]
class BankRefund
{
    #[ORM\Id]
    #[ORM\Column(length: 36)]
    public private(set) string $id;

    public function __construct(
        #[ORM\Column(length: 190, unique: true)]
        public private(set) string $idempotencyKey,
        #[ORM\Column(length: 64)]
        public private(set) string $fingerprint,
        #[ORM\Column(length: 36)]
        public private(set) string $paymentId,
        #[ORM\Column]
        public private(set) int $amountCents,
    ) {
        $this->id = Uuid::v4()->toRfc4122();
    }
}
