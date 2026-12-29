<?php

namespace App\Tests\Persistence;

use App\Domain\FailureReason;
use App\Domain\PaymentStatus;
use App\Domain\RefundStatus;
use App\Infrastructure\Persistence\PaymentRecord;
use App\Infrastructure\Persistence\PaymentTranslator;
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
        // WebhookRecord n'est pas du métier : il ne se traduit pas.
        self::assertEqualsCanonicalizing(array_values((array) preg_grep('/(?<!Webhook)Record$/', $classes)), array_keys($records));
    }

    /** @return iterable<array{object, object, object}> un traducteur et deux entités dont aucune valeur n'est commune */
    private static function pairs(): iterable
    {
        yield [
            new PaymentTranslator(),
            self::fill(new PaymentRecord(), [
                'orderId' => 'a', 'status' => PaymentStatus::Failed, 'cents' => 1600, 'reserved' => true,
                'deadline' => new \DateTimeImmutable('2026-12-28 12:15 UTC'), 'bankId' => 'banque-1',
                'reason' => FailureReason::Expired, 'refund' => RefundStatus::Due,
            ]),
            self::fill(new PaymentRecord(), [
                'orderId' => 'b', 'status' => PaymentStatus::Waiting, 'cents' => 3000, 'reserved' => false,
                'deadline' => null, 'bankId' => null, 'reason' => null, 'refund' => RefundStatus::None,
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
