<?php

namespace App\Tests;

use App\Hazard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Un échec de tests/verifier-hasard.sh ne se rejoue que si sa graine redonne les mêmes choix.
 */
final class HazardTest extends TestCase
{
    public function testASeedAlwaysGivesTheSameChoices(): void
    {
        self::assertSame(Hazard::orders(7), Hazard::orders(7));
        self::assertSame(Hazard::cuts(7), Hazard::cuts(7));
        self::assertNotSame(Hazard::orders(7), Hazard::orders(8));
        self::assertNotSame(Hazard::cuts(7), Hazard::cuts(8));
    }

    /** Un conteneur ajouté à la production doit l'être ici aussi. */
    public function testEveryContainerButPostgresIsKilled(): void
    {
        $running = array_keys(array_filter(
            Yaml::parseFile('/compose.prod.yaml')['services'],
            static fn (array $service, string $name): bool => 'secrets' !== $name && !str_ends_with($name, '-migrate'),
            \ARRAY_FILTER_USE_BOTH,
        ));
        self::assertEqualsCanonicalizing($running, [...Hazard::VICTIMS, 'postgres']);

        foreach (range(1, 50) as $seed) {
            $cuts = Hazard::cuts($seed);
            $of = static fn (string $gesture): array => array_column(array_filter($cuts, static fn (array $cut): bool => $gesture === $cut['gesture']), 'container');
            self::assertSame([], array_diff(Hazard::VICTIMS, $of('kill')));
            self::assertNotContains('postgres', $of('kill'));
            self::assertSame(['postgres'], $of('stop'));
            self::assertLessThan(8, array_search('mailpit', array_column($cuts, 'container'), true));
        }
    }

    public function testEverySeedMixesTheChoices(): void
    {
        foreach (range(1, 50) as $seed) {
            $choices = array_column(Hazard::orders($seed), 'choice');
            self::assertCount(60, $choices);
            self::assertSame([], array_diff(['pay', 'decline', 'late', 'cancel', 'nothing'], $choices), "Graine $seed.");
        }
    }
}
