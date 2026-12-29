<?php

namespace App\Tests\Architecture;

use App\Infrastructure\Persistence\DoctrineCustomers;
use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Un handler lit le message et note ce qu'il apprend au client : ni connexion, ni entité, ni envoi d'email.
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
    public function testAHandlerOnlyRecords(string $class): void
    {
        $dependencies = array_map(
            static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [],
        );

        self::assertSame([DoctrineCustomers::class], $dependencies);
    }
}
