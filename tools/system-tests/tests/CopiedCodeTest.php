<?php

namespace App\Tests;

use App\Databases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les services ne partagent aucun code : chacun peut changer sans attendre les autres. Ce qui leur est commun est
 * recopié, et une correction oubliée dans l'un d'eux fait échouer ce test.
 */
final class CopiedCodeTest extends TestCase
{
    private const PUBLISHERS = ['orders', 'stock', 'payment'];

    /** @return iterable<string, array{string, list<string>}> */
    public static function copies(): iterable
    {
        $all = Databases::SERVICES;
        foreach (['OrderTraceIds', 'PausingExporter', 'TraceMiddleware', 'TraceStamp', 'TraceStampHeaderMapper', 'Traces'] as $class) {
            yield $class => ["src/Infrastructure/Tracing/$class.php", $all];
        }
        yield 'CorrelationId' => ['src/Infrastructure/Logging/CorrelationId.php', $all];
        yield 'RedactPersonalData' => ['src/Infrastructure/Logging/RedactPersonalData.php', ['orders', 'notification']];
        foreach (['BoundedSerializer', 'SafeSerializer', 'ForgedEvent', 'RefuseForgedEvent', 'WaitForDatabase', 'DatabaseUnreachable'] as $class) {
            yield $class => ["src/Infrastructure/Messaging/$class.php", $all];
        }
        // Les deux services dont des pages ou un webhook lisent la base à travers le mode worker de FrankenPHP.
        foreach (['src/Infrastructure/Persistence/CloseConnectionAfterResponse.php', 'tests/Web/ConnectionReleaseTest.php'] as $file) {
            yield $file => [$file, ['orders', 'payment']];
        }
        yield 'Kernel' => ['src/Kernel.php', $all];
        foreach (['src/Application/Transaction.php', 'src/Infrastructure/Persistence/DoctrineTransaction.php', 'src/Infrastructure/Messaging/Published/Event.php'] as $file) {
            yield $file => [$file, self::PUBLISHERS];
        }
        yield 'OrderCancelled' => ['src/Infrastructure/Messaging/Incoming/OrderCancelled.php', ['stock', 'payment']];
        yield 'Refusal' => ['src/Domain/Refusal/Refusal.php', ['orders', 'stock']];
        yield 'RoutingKeyMiddleware' => ['src/Infrastructure/Messaging/RoutingKeyMiddleware.php', self::PUBLISHERS];
        yield 'TracesTest' => ['tests/Tracing/TracesTest.php', $all];
        yield 'CorrelationIdTest' => ['tests/Logging/CorrelationIdTest.php', $all];
        yield 'DelayQueuesTest' => ['tests/Messaging/DelayQueuesTest.php', $all];
        yield 'WaitForDatabaseTest' => ['tests/Messaging/WaitForDatabaseTest.php', $all];
    }

    /** @param list<string> $services */
    #[DataProvider('copies')]
    public function testTheCopiesAreIdentical(string $file, array $services): void
    {
        $first = self::code($services[0], $file);
        foreach ($services as $service) {
            self::assertSame($first, self::code($service, $file), "$file : $service diffère de {$services[0]}.");
        }
    }

    /** Un fichier de traces ajouté dans un seul service échapperait à la liste ci-dessus. */
    public function testEveryTracingFileIsCompared(): void
    {
        $compared = array_filter(array_column([...self::copies()], 0), static fn (string $file): bool => str_contains($file, '/Tracing/') && str_starts_with($file, 'src/'));
        foreach (Databases::SERVICES as $service) {
            self::assertEqualsCanonicalizing($compared, array_map(
                static fn (string $path): string => substr($path, \strlen("/services/$service/")),
                glob("/services/$service/src/Infrastructure/Tracing/*.php") ?: [],
            ));
        }
    }

    /** Le code, sans ce qui nomme le service : ses constantes privées en texte, et l'exemple d'un commentaire. */
    private static function code(string $service, string $file): string
    {
        $code = file_get_contents("/services/$service/$file");
        self::assertIsString($code);
        if (str_ends_with($file, 'RefuseForgedEvent.php') || str_ends_with($file, 'RoutingKeyMiddleware.php')) {
            $code = preg_replace(['/^( +private const (OWNERS|RETRIES|ACCOUNT) = ).+$/m', '/^ \* Sans ce contrôle, .+$/m'], ['$1…;', ' * …'], $code);
        }

        return (string) $code;
    }
}
