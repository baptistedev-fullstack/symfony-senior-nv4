<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les cinq parcours d'une commande, par les vraies pages, à travers les quatre services et la banque.
 *
 * PAYMENT_DELAY=PT10S : avec le délai normal, le parcours « payée en retard » durerait un quart d'heure.
 */
final class JourneyTest extends TestCase
{
    use UsesTheStack;

    /** @return iterable<string, array{non-empty-list<string>, string, list<string>}> */
    public static function journeys(): iterable
    {
        $refunded = "8,00\u{00A0}€ remboursés";
        yield 'payée' => [['TASSE', 'to_pay', 'pay'], 'confirmed', ['Commande confirmée']];
        // Un seul infuseur existe.
        yield 'stock insuffisant' => [['INFUSEUR'], 'refused', ['Commande refusée']];
        yield 'refusée par la banque' => [['TASSE', 'to_pay', 'decline'], 'refused', ['Commande refusée']];
        yield 'payée en retard' => [['TASSE', 'to_pay', 'late'], 'refused', ['Commande refusée', $refunded]];
        yield 'annulée' => [['TASSE', 'to_pay', 'pay', 'confirmed', 'cancel'], 'cancelled', ['Commande confirmée', 'Commande annulée', $refunded]];
    }

    /**
     * @param non-empty-list<string> $steps  l'article, puis chaque état attendu et chaque choix du client
     * @param list<string>           $emails
     */
    #[DataProvider('journeys')]
    public function testJourney(array $steps, string $status, array $emails): void
    {
        $email = self::email();
        $article = array_shift($steps);
        $reference = self::$shop->order([$article => 'INFUSEUR' === $article ? 2 : 1], $email);
        $orderId = self::$databases->orderId($reference);

        foreach ($steps as $step) {
            match ($step) {
                'pay', 'decline', 'late' => self::$bank->act($orderId, $step),
                'cancel' => self::$shop->cancel($reference),
                default => self::$shop->waitFor($reference, $step),
            };
        }
        self::settle();

        self::assertSame($status, self::$shop->status($reference));
        // L'ordre des emails n'est promis par personne.
        self::assertEqualsCanonicalizing($emails, self::subjects($email));
        self::assertTheReportIsTrue();
    }
}
