<?php

namespace App\Tests\Architecture;

use App\Domain\Refusal\Refusal;
use App\Infrastructure\Web\RefusalMessages;
use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Un refus sans phrase ferait une erreur 500 : chacun en a une.
 */
final class RefusalMessagesTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string<Refusal>}>
     */
    public static function refusals(): iterable
    {
        foreach (array_keys(SourceClasses::under('Domain/Refusal')) as $class) {
            if (is_subclass_of($class, Refusal::class)) {
                yield substr($class, (int) strrpos($class, '\\') + 1) => [$class];
            }
        }
    }

    /**
     * @param class-string<Refusal> $class
     */
    #[DataProvider('refusals')]
    public function testEveryRefusalIsExplained(string $class): void
    {
        self::assertNotSame('', RefusalMessages::for(new $class()));
    }
}
