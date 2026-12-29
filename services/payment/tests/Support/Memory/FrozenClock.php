<?php

namespace App\Tests\Support\Memory;

use Psr\Clock\ClockInterface;

/**
 * Sans Symfony : les cas d'usage se testent aussi sans aucun framework chargé.
 */
final class FrozenClock implements ClockInterface
{
    private \DateTimeImmutable $now;

    public function __construct(string $now = '2026-12-28 12:00:00 UTC')
    {
        $this->now = new \DateTimeImmutable($now);
    }

    public function moveTo(string $now): void
    {
        $this->now = new \DateTimeImmutable($now);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}
