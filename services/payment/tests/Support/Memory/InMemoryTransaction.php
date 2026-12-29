<?php

namespace App\Tests\Support\Memory;

use App\Application\Transaction;

/**
 * Sans retour arrière. Elle refuse ce qui verrouille ou écrit hors transaction, et note l'ordre des étapes.
 */
final class InMemoryTransaction implements Transaction
{
    /** @var list<string> */
    public array $journal = [];

    private int $depth = 0;

    public function run(callable $work): mixed
    {
        ++$this->depth;
        try {
            return $work();
        } finally {
            --$this->depth;
        }
    }

    public function note(string $step): void
    {
        $this->journal[] = $step;
    }

    public function requireOpen(string $step): void
    {
        if (0 === $this->depth) {
            throw new \LogicException("« $step » demande une transaction.");
        }
        $this->note($step);
    }
}
