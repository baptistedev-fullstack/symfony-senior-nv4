<?php

namespace App\Tests\Persistence;

use App\Domain\ReservationStatus;
use App\Infrastructure\Persistence\ReservationRecord;
use App\Infrastructure\Persistence\ReservationTranslator;
use App\Infrastructure\Persistence\StockItemRecord;
use App\Infrastructure\Persistence\StockItemTranslator;
use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\TestCase;

final class TranslatorsTest extends TestCase
{
    /**
     * Une propriété ajoutée à une entité, mais oubliée ici ou dans son traducteur, fait échouer ce test.
     */
    public function testEveryRecordPropertyIsTranslated(): void
    {
        $translators = $records = [];
        foreach (self::pairs() as [$translator, $source, $target]) {
            $translators[] = $translator::class;
            $expected = self::values($source, $records);
            foreach (self::values($target, $records) as $property => $value) {
                self::assertNotEquals($expected[$property], $value, "$property : deux valeurs différentes sont nécessaires.");
            }

            $domain = (new \ReflectionMethod($translator, 'toDomain'))->invoke($translator, $source);
            (new \ReflectionMethod($translator, 'copy'))->invoke($translator, $domain, $target);

            self::assertEquals($expected, self::values($target, $records));
        }

        // Aucun traducteur ni aucune entité du projet n'est oublié par ce test.
        $classes = array_keys(SourceClasses::under('Infrastructure/Persistence'));
        self::assertEqualsCanonicalizing(array_values((array) preg_grep('/Translator$/', $classes)), $translators);
        self::assertEqualsCanonicalizing(array_values((array) preg_grep('/Record$/', $classes)), array_keys($records));
    }

    /** @return iterable<array{object, object, object}> un traducteur et deux entités dont aucune valeur n'est commune */
    private static function pairs(): iterable
    {
        yield [
            new StockItemTranslator(),
            self::fill(new StockItemRecord(), ['ref' => 'TASSE', 'available' => 5]),
            self::fill(new StockItemRecord(), ['ref' => 'BOL', 'available' => 0]),
        ];
        yield [
            new ReservationTranslator(),
            self::fill(new ReservationRecord(), ['orderId' => 'a', 'quantities' => ['TASSE' => 2], 'status' => ReservationStatus::Refused, 'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 1]]]),
            self::fill(new ReservationRecord(), ['orderId' => 'b', 'quantities' => ['BOL' => 1], 'status' => ReservationStatus::Accepted, 'shortages' => []]),
        ];
    }

    /**
     * @param array<class-string, true> $seen les classes rencontrées
     *
     * @return array<string, mixed>
     */
    private static function values(object $record, array &$seen): array
    {
        $seen[$record::class] = true;

        return get_object_vars($record);
    }

    /**
     * @template T of object
     *
     * @param T                    $record
     * @param array<string, mixed> $values
     *
     * @return T
     */
    private static function fill(object $record, array $values): object
    {
        foreach ($values as $property => $value) {
            (new \ReflectionProperty($record, $property))->setValue($record, $value);
        }

        return $record;
    }
}
