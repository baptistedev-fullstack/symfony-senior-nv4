<?php

namespace App\Tests\Application;

use App\Application\PaymentDelay;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PaymentDelayTest extends TestCase
{
    #[TestWith(['PT15M', '2026-12-28 12:15:00'])]
    #[TestWith(['PT10S', '2026-12-28 12:00:10'])]
    #[TestWith(['PT1S', '2026-12-28 12:00:01'])]
    #[TestWith(['P1DT2H', '2026-12-29 14:00:00'])]
    public function testTheDeadlineComesAfterTheDelay(string $delay, string $expected): void
    {
        self::assertEquals(new \DateTimeImmutable("$expected UTC"), (new PaymentDelay($delay))->deadline(new \DateTimeImmutable('2026-12-28 12:00:00 UTC')));
    }

    /** Un quart d'heure reste un quart d'heure, même quand l'heure de Paris recule. */
    public function testTheDelayIgnoresTimeChanges(): void
    {
        $now = new \DateTimeImmutable('2026-10-25 02:55:00+02:00')->setTimezone(new \DateTimeZone('Europe/Paris'));

        self::assertEquals(new \DateTimeImmutable('2026-10-25 01:10:00 UTC'), (new PaymentDelay('PT15M'))->deadline($now));
    }

    #[TestWith([''], 'vide')]
    #[TestWith(['15'], 'sans unité')]
    #[TestWith(['15 minutes'], 'en toutes lettres')]
    #[TestWith(['PT15M '], 'espace en trop')]
    #[TestWith(["PT15M\n"], 'retour à la ligne en trop')]
    #[TestWith(['PT15M PT1H'], 'deux durées')]
    #[TestWith(['PT15'], 'unité oubliée')]
    #[TestWith(['PT0S'], 'nul')]
    #[TestWith(['P0D'], 'nul, en jours')]
    #[TestWith(['-PT15M'], 'négatif')]
    #[TestWith(['PT-15M'], 'négatif, signe au milieu')]
    public function testABadDelayIsRefusedWithAClearMessage(string $delay): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("PAYMENT_DELAY vaut « $delay » : il faut une durée ISO 8601 positive, comme « PT15M ».");

        new PaymentDelay($delay);
    }
}
