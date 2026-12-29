<?php

namespace App\Tests;

use App\Broker;
use App\Databases;
use PHPUnit\Framework\TestCase;

/**
 * Qui annonce quoi, et qui l'écoute : la page lue par un humain, les liaisons de RabbitMQ et le code doivent s'accorder.
 */
final class EventMapTest extends TestCase
{
    private const NAMES = ['Commande' => 'orders', 'Stock' => 'stock', 'Paiement' => 'payment', 'Notification' => 'notification'];

    public function testTheMapTheBrokerAndTheCodeAgree(): void
    {
        $map = self::map();

        self::assertCount(11, $map);
        self::assertSame($map, self::bindings(), 'docs/evenements.md et RabbitMQ');
        self::assertSame($map, self::classes(), 'docs/evenements.md et les classes des services');
    }

    /**
     * Le tableau de docs/evenements.md.
     *
     * @return array<string, array{list<string>, list<string>}> par type, qui l'annonce et qui l'écoute
     */
    private static function map(): array
    {
        $map = [];
        preg_match_all('/^\| `([\w.]+)` \| ([^|]+) \| ([^|]+) \|/m', (string) file_get_contents('/docs/evenements.md'), $rows, \PREG_SET_ORDER);
        foreach ($rows as [, $type, $publishers, $listeners]) {
            self::assertArrayNotHasKey($type, $map);
            $map[$type] = [self::services($publishers), self::services($listeners)];
        }
        ksort($map);

        return $map;
    }

    /** @return array<string, array{list<string>, list<string>}> */
    private static function bindings(): array
    {
        $map = [];
        foreach ((new Broker())->api('bindings/%2F') as $binding) {
            if (str_starts_with($binding['source'], 'events_')) {
                $map[$binding['routing_key']][0][] = substr($binding['source'], \strlen('events_'));
                $map[$binding['routing_key']][1][] = $binding['destination'];
            }
        }

        return self::sorted($map);
    }

    /**
     * Une classe de « Published » annonce ; une classe de « Incoming » écoute, si un handler la reçoit.
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    private static function classes(): array
    {
        $map = [];
        foreach (Databases::SERVICES as $service) {
            $messaging = "/services/$service/src/Infrastructure/Messaging";
            $code = implode("\n", array_map(file_get_contents(...), glob("$messaging/*.php") ?: []));
            foreach (['Published', 'Incoming'] as $side => $directory) {
                foreach (glob("$messaging/$directory/*.php") ?: [] as $file) {
                    if (1 !== preg_match("/#\[AsMessage\(serializedTypeName: '([\w.]+)'\)\]/", (string) file_get_contents($file), $found)) {
                        continue;
                    }
                    if ('Incoming' === $directory) {
                        self::assertMatchesRegularExpression('/#\[AsMessageHandler[^#]+function __invoke\('.basename($file, '.php').' \$/', $code, "$file n'a pas de handler.");
                    }
                    $map[$found[1]][$side][] = $service;
                }
            }
        }

        return self::sorted($map);
    }

    /** @return list<string> */
    private static function services(string $cell): array
    {
        $services = array_map(static fn (string $name): string => self::NAMES[trim($name)], explode(',', $cell));
        sort($services);

        return $services;
    }

    /**
     * @param array<string, array<int, list<string>>> $map
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    private static function sorted(array $map): array
    {
        ksort($map);

        return array_map(static function (array $sides): array {
            $publishers = array_values(array_unique($sides[0] ?? []));
            $listeners = array_values(array_unique($sides[1] ?? []));
            sort($publishers);
            sort($listeners);

            return [$publishers, $listeners];
        }, $map);
    }
}
