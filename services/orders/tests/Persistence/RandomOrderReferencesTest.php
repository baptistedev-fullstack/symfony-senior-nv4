<?php

namespace App\Tests\Persistence;

use App\Infrastructure\RandomOrderReferences;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

final class RandomOrderReferencesTest extends TestCase
{
    public function testReferencesUseTheWholeAlphabetAndNeverRepeat(): void
    {
        $references = new RandomOrderReferences();
        $drawn = [];
        for ($i = 0; $i < 1000; ++$i) {
            $drawn[] = $reference = $references->reference();
            self::assertMatchesRegularExpression('/^'.RandomOrderReferences::PATTERN.'$/D', $reference);
        }

        self::assertCount(1000, array_unique($drawn));
        // 16 000 tirages parmi 30 caractères : en manquer un seul voudrait dire qu'il n'est jamais tiré.
        self::assertSame('-23456789ABCDEFGHJKMNPQRSTVWXYZ', count_chars(implode('', $drawn), 3));
    }

    public function testIdentifiersAreUuidsOfVersion7(): void
    {
        $references = new RandomOrderReferences();

        self::assertInstanceOf(UuidV7::class, Uuid::fromString($references->id()));
        self::assertNotSame($references->id(), $references->id());
    }
}
