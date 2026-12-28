<?php

namespace App\Tests\Architecture;

use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Deptrac ne dit rien d'une classe hors de toute couche tant qu'aucune autre ne l'utilise. Ici, elle est refusée.
 */
final class LayersTest extends TestCase
{
    public function testEveryClassBelongsToOneLayer(): void
    {
        $layers = $this->layers();
        $classified = [];
        $faults = [];

        foreach (SourceClasses::under() as $class => $file) {
            $path = strtr(substr($class, \strlen('App\\')), '\\', '/').'.php';

            // Le nom complet vient du dossier : un autre espace de noms placerait la classe dans une autre couche.
            preg_match_all('/^\s*namespace\s+([\w\\\\]+)/m', (string) file_get_contents($file), $namespaces);
            if ([substr($class, 0, (int) strrpos($class, '\\'))] !== $namespaces[1]) {
                $faults[] = "$path : espace de noms différent du dossier";
            }

            $found = array_keys(array_filter($layers, static fn (string $pattern): bool => 1 === preg_match("~$pattern~", $class)));
            if (1 !== \count($found)) {
                $faults[] = "$path : ".([] === $found ? 'hors de toute couche' : 'dans plusieurs couches');
            } else {
                $classified[$class] = $found[0];
            }
        }

        self::assertSame([], $faults);
        self::assertSame('Infrastructure', $classified['App\\Kernel'] ?? null);
        self::assertEqualsCanonicalizing(array_keys($layers), array_values(array_unique($classified)), 'Une couche est vide.');
    }

    /**
     * Les couches du projet, lues dans deptrac.yaml. Les autres décrivent PHP et les bibliothèques.
     *
     * @return array<string, string> l'expression qui reconnaît les classes de chaque couche
     */
    private function layers(): array
    {
        $layers = [];
        foreach (Yaml::parseFile(__DIR__.'/../../deptrac.yaml')['deptrac']['layers'] as $layer) {
            if (str_starts_with($layer['collectors'][0]['value'], '^App')) {
                $layers[$layer['name']] = $layer['collectors'][0]['value'];
            }
        }

        return $layers;
    }
}
