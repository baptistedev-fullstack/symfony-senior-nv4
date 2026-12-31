<?php

namespace App\Domain;

use App\Domain\Refusal\InvalidDelivery;

/**
 * Le nombre d'exemplaires disponibles d'un produit : jamais négatif.
 */
final class StockItem
{
    private const MAX_DELIVERY = 10_000;
    private const MAX_AFTER_DELIVERY = 1_000_000;

    private function __construct(
        public readonly string $ref,
        private int $available,
    ) {
        if ('' === $ref) {
            throw new \InvalidArgumentException('Un article en stock a une référence.');
        }
        if ($available < 0) {
            throw new \InvalidArgumentException('Un stock n\'est jamais négatif.');
        }
    }

    public static function open(string $ref, int $available): self
    {
        if ($available < 0 || $available > self::MAX_AFTER_DELIVERY) {
            throw new InvalidDelivery();
        }

        return new self($ref, $available);
    }

    /**
     * Sans plafond : il limite les livraisons, et des articles rendus par une annulation peuvent le dépasser.
     */
    public static function restore(string $ref, int $available): self
    {
        return new self($ref, $available);
    }

    public function receive(int $count): void
    {
        if ($count < 1 || $count > self::MAX_DELIVERY || $this->available + $count > self::MAX_AFTER_DELIVERY) {
            throw new InvalidDelivery();
        }

        $this->available += $count;
    }

    public function take(int $count): void
    {
        self::assertPositive($count);
        if ($count > $this->available) {
            throw new \DomainException('Il ne reste pas assez d\'exemplaires.');
        }

        $this->available -= $count;
    }

    public function giveBack(int $count): void
    {
        self::assertPositive($count);
        $this->available += $count;
    }

    public function available(): int
    {
        return $this->available;
    }

    private static function assertPositive(int $count): void
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('On déplace au moins un exemplaire.');
        }
    }
}
