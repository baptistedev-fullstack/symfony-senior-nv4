<?php

namespace App\Tests\Persistence;

use App\Domain\OrderStatus;
use App\Domain\RefusalReason;
use App\Infrastructure\Persistence\OrderRecord;
use App\Infrastructure\Persistence\OrderTranslator;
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
            new OrderTranslator(),
            self::fill(new OrderRecord(), [
                'id' => 'a', 'reference' => 'C-1', 'formId' => 'f', 'totalCents' => 1600,
                'lines' => [['ref' => 'TASSE', 'name' => 'Tasse', 'cents' => 800, 'quantity' => 2]],
                'placedAt' => new \DateTimeImmutable('2026-12-28 12:00 UTC'), 'status' => OrderStatus::Refused,
                'paymentUrl' => null, 'paymentDeadline' => null, 'reason' => RefusalReason::Stock,
                'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 1]],
                'refundedCents' => 1600, 'refundedAt' => new \DateTimeImmutable('2026-12-28 13:00 UTC'),
            ]),
            self::fill(new OrderRecord(), [
                'id' => 'b', 'reference' => 'C-2', 'formId' => 'g', 'totalCents' => 3000,
                'lines' => [['ref' => 'THEIERE', 'name' => 'Théière', 'cents' => 3000, 'quantity' => 1]],
                'placedAt' => new \DateTimeImmutable('2026-12-27 12:00 UTC'), 'status' => OrderStatus::ToPay,
                'paymentUrl' => 'http://banque/2', 'paymentDeadline' => new \DateTimeImmutable('2026-12-27 12:15 UTC'), 'reason' => null,
                'shortages' => [],
                'refundedCents' => null, 'refundedAt' => null,
            ]),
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
