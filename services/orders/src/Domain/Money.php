<?php

namespace App\Domain;

/**
 * Un montant en centimes d'euro : des entiers, pour ne jamais arrondir par accident.
 */
final readonly class Money
{
    private function __construct(public int $cents)
    {
        if ($cents < 0) {
            throw new \InvalidArgumentException('Un montant ne peut pas être négatif.');
        }
    }

    public static function ofCents(int $cents): self
    {
        return new self($cents);
    }

    public function plus(self $other): self
    {
        return new self($this->cents + $other->cents);
    }

    public function times(int $count): self
    {
        return new self($this->cents * $count);
    }

    public function equals(self $other): bool
    {
        return $this->cents === $other->cents;
    }
}
