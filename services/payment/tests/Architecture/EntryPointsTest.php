<?php

namespace App\Tests\Architecture;

use App\Application\Transaction;
use App\Infrastructure\Persistence\ReceivedWebhooks;
use App\Infrastructure\Web\BankWebhookConsumer;
use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RemoteEvent\Attribute\AsRemoteEventConsumer;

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
        foreach (array_keys(SourceClasses::under('Infrastructure')) as $class) {
            if ([] !== (new \ReflectionClass($class))->getAttributes(AsMessageHandler::class)) {
                yield substr($class, (int) strrpos($class, '\\') + 1) => [$class];
            }
        }
    }

    /**
     * Le bus des événements ouvre une transaction autour du handler ; celui des travaux internes, non : elle resterait
     * ouverte pendant l'appel à la banque.
     *
     * @param class-string $class
     */
    #[DataProvider('handlers')]
    public function testOnlyAJobRunsOutsideTheCommonTransaction(string $class): void
    {
        $bus = (new \ReflectionClass($class))->getAttributes(AsMessageHandler::class)[0]->newInstance()->bus;

        self::assertSame(str_starts_with($class, 'App\\Infrastructure\\Jobs\\') ? 'job.bus' : null, $bus);
    }

    /** Le webhook range un travail : ce qu'il annonce se décide dans un worker, qui réessaie et met de côté. */
    public function testTheWebhookDecidesNothing(): void
    {
        $consumers = [];
        foreach (array_keys(SourceClasses::under('Infrastructure')) as $class) {
            if ([] !== (new \ReflectionClass($class))->getAttributes(AsRemoteEventConsumer::class)) {
                $consumers[] = $class;
            }
        }
        self::assertSame([BankWebhookConsumer::class], $consumers);
        self::assertSame(
            [Transaction::class, ReceivedWebhooks::class, MessageBusInterface::class, LoggerInterface::class],
            self::dependencies(BankWebhookConsumer::class),
        );
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('handlers')]
    public function testAHandlerDependsOnOneUseCase(string $class): void
    {
        $dependencies = self::dependencies($class);

        self::assertCount(1, $dependencies);
        // Un cas d'usage est une classe de l'Application ; un port est une interface.
        self::assertStringStartsWith('App\\Application\\', $dependencies[0]);
        self::assertTrue(class_exists($dependencies[0]), $dependencies[0]);
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private static function dependencies(string $class): array
    {
        return array_map(
            static fn (\ReflectionParameter $parameter): string => (string) $parameter->getType(),
            (new \ReflectionClass($class))->getConstructor()?->getParameters() ?? [],
        );
    }
}
