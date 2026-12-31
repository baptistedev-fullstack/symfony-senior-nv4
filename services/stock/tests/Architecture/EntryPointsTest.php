<?php

namespace App\Tests\Architecture;

use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Un handler lit le message et appelle un cas d'usage, un seul : ni dépôt, ni connexion, ni entité.
 */
final class EntryPointsTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function handlers(): iterable
    {
        foreach (SourceClasses::under('Infrastructure/Messaging') as $class => $file) {
            if (str_contains((string) file_get_contents($file), '#[AsMessageHandler]')) {
                yield substr($class, (int) strrpos($class, '\\') + 1) => [$class];
            }
        }
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('handlers')]
    public function testAHandlerDependsOnOneUseCase(string $class): void
    {
        $dependencies = array_map(
            static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [],
        );

        self::assertCount(1, $dependencies);
        // Un cas d'usage est une classe de l'Application qui s'appelle ; un port est une interface.
        self::assertStringStartsWith('App\\Application\\', $dependencies[0]);
        self::assertTrue(method_exists($dependencies[0], '__invoke'), $dependencies[0]);
    }
}
