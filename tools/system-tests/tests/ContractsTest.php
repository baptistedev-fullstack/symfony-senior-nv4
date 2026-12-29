<?php

namespace App\Tests;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Les contrats eux-mêmes : un schéma et un exemple par événement. Chaque service vérifie de son côté qu'il les respecte.
 */
final class ContractsTest extends TestCase
{
    private const DIRECTORY = '/contracts';

    /** Chaque événement et ses propriétés obligatoires ; « items.0.ref » : la propriété « ref » du premier article. */
    private const REQUIRED = [
        'order.placed.v1' => ['orderId', 'items', 'items.0.ref', 'items.0.quantity', 'totalCents'],
        'order.contact.v1' => ['orderId', 'reference', 'email'],
        'order.confirmed.v1' => ['orderId', 'totalCents'],
        'order.refused.v1' => ['orderId', 'reason'],
        'order.cancelled.v1' => ['orderId'],
        'stock.reserved.v1' => ['orderId'],
        'stock.refused.v1' => ['orderId', 'shortages', 'shortages.0.ref', 'shortages.0.wanted', 'shortages.0.available'],
        'payment.requested.v1' => ['orderId', 'url', 'deadline'],
        'payment.succeeded.v1' => ['orderId', 'amountCents'],
        'payment.failed.v1' => ['orderId', 'reason'],
        'payment.refunded.v1' => ['orderId', 'amountCents'],
    ];

    public function testThereIsOneSchemaAndOneExamplePerEvent(): void
    {
        $expected = array_keys(self::REQUIRED);
        sort($expected);

        self::assertSame($expected, $this->names(self::DIRECTORY, '.schema.json'));
        self::assertSame($expected, $this->names(self::DIRECTORY.'/examples', '.json'));
    }

    #[DataProvider('events')]
    public function testTheExampleMatchesItsSchema(string $type): void
    {
        $this->assertAccepted($type, $this->example($type));
    }

    /**
     * Ajouter un champ facultatif est permis sans changer de version : qui lit un message ne doit pas s'en plaindre.
     */
    #[DataProvider('events')]
    public function testAnUnknownPropertyIsAccepted(string $type): void
    {
        $example = $this->example($type);
        $example->addedLater = true;

        $this->assertAccepted($type, $example);
    }

    /**
     * Une propriété de l'exemple absente du schéma serait prise pour une promesse.
     */
    #[DataProvider('events')]
    public function testTheExampleShowsOnlyDescribedProperties(string $type): void
    {
        self::assertSame([], array_diff($this->paths($this->example($type)), $this->describedPaths($this->schema($type))));
    }

    #[DataProvider('events')]
    public function testASchemaRefusesAMissingProperty(string $type): void
    {
        $this->assertAccepted($type, $this->example($type));

        foreach (self::REQUIRED[$type] as $path) {
            $example = $this->example($type);
            $this->remove($example, $path);

            self::assertFalse($this->accepts($type, $example), "Le schéma de $type accepte un message sans « $path ».");
        }
    }

    #[DataProvider('wrongValues')]
    public function testASchemaRefusesAWrongValue(string $type, string $path, mixed $value): void
    {
        $this->assertAccepted($type, $this->example($type));

        $example = $this->example($type);
        [$target, $property] = $this->locate($example, $path);
        $target->$property = $value;

        self::assertFalse($this->accepts($type, $example), "Le schéma de $type accepte $path = ".json_encode($value));
    }

    /**
     * La référence permet de voir et d'annuler une commande, et l'email est une donnée personnelle : seule Notification
     * les reçoit.
     */
    public function testOnlyOneEventCarriesTheEmailAndTheReference(): void
    {
        $carriers = [];
        foreach (array_keys(self::REQUIRED) as $type) {
            // Un nom voisin compte aussi : « customerEmail », « orderReference ».
            $private = preg_grep('/mail|reference/i', $this->describedPaths($this->schema($type)));
            if ($private) {
                $carriers[$type] = array_values($private);
            }
        }

        self::assertSame(['order.contact.v1' => ['reference', 'email']], $carriers);
    }

    /**
     * Une commande bornée donne des événements bornés : aucun destinataire n'a à refuser un message trop gros.
     */
    #[DataProvider('limitedLists')]
    public function testAListHoldsAtMostTwentyLines(string $type, string $list): void
    {
        $example = $this->example($type);
        $example->$list = array_fill(0, 20, $example->$list[0]);
        $this->assertAccepted($type, $example);

        $example->$list[] = $example->$list[0];

        self::assertFalse($this->accepts($type, $example), "Le schéma de $type accepte 21 lignes dans « $list ».");
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function limitedLists(): iterable
    {
        yield 'order.placed.v1' => ['order.placed.v1', 'items'];
        yield 'stock.refused.v1' => ['stock.refused.v1', 'shortages'];
    }

    /**
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function wrongValues(): iterable
    {
        $wrong = [
            ['order.placed.v1', 'items', []],
            ['order.placed.v1', 'items.0.ref', ''],
            ['order.placed.v1', 'items.0.quantity', 0],
            ['order.placed.v1', 'items.0.quantity', 11],
            ['order.contact.v1', 'reference', '0197a3c2'],
            ['order.contact.v1', 'email', 'camille'],
            ['order.refused.v1', 'reason', 'unknown'],
            ['stock.refused.v1', 'shortages', []],
            ['stock.refused.v1', 'shortages.0.wanted', 0],
            ['stock.refused.v1', 'shortages.0.available', -1],
            ['payment.requested.v1', 'url', 'payer'],
            ['payment.requested.v1', 'deadline', '2026-12-28T15:32:00+01:00'],
            ['payment.requested.v1', 'deadline', '28/12/2026 14:32 Z'],
            // Le stock n'est pas une raison d'échec du paiement.
            ['payment.failed.v1', 'reason', 'stock'],
        ];
        foreach (array_keys(self::REQUIRED) as $type) {
            $wrong[] = [$type, 'orderId', 'C-23456789ABCDEFGH'];
        }
        foreach (['order.placed.v1' => 'totalCents', 'order.confirmed.v1' => 'totalCents', 'payment.succeeded.v1' => 'amountCents', 'payment.refunded.v1' => 'amountCents'] as $type => $amount) {
            foreach ([0, -7600, 76.5, '7600'] as $value) {
                $wrong[] = [$type, $amount, $value];
            }
        }

        foreach ($wrong as [$type, $path, $value]) {
            yield "$type, $path = ".json_encode($value) => [$type, $path, $value];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function events(): iterable
    {
        foreach (array_keys(self::REQUIRED) as $type) {
            yield $type => [$type];
        }
    }

    private function assertAccepted(string $type, \stdClass $message): void
    {
        $error = new Validator()->validate($message, $this->schema($type))->error();

        self::assertNull($error, "$type : {$error?->message()} ".json_encode($error?->data()->fullPath()));
    }

    private function accepts(string $type, \stdClass $message): bool
    {
        return new Validator()->validate($message, $this->schema($type))->isValid();
    }

    private function schema(string $type): \stdClass
    {
        return $this->decode(self::DIRECTORY."/$type.schema.json");
    }

    private function example(string $type): \stdClass
    {
        return $this->decode(self::DIRECTORY."/examples/$type.json");
    }

    private function decode(string $file): \stdClass
    {
        $content = json_decode($this->read($file), flags: \JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $content);

        return $content;
    }

    private function read(string $file): string
    {
        self::assertFileExists($file);

        return (string) file_get_contents($file);
    }

    /**
     * @return list<string>
     */
    private function names(string $directory, string $suffix): array
    {
        $names = array_map(static fn (string $file) => basename($file, $suffix), glob("$directory/*$suffix") ?: []);
        sort($names);

        return $names;
    }

    /**
     * @return list<string> les chemins de toutes les propriétés ; dans une liste, seulement ceux du premier élément
     */
    private function paths(\stdClass $object, string $prefix = ''): array
    {
        $paths = [];
        foreach (get_object_vars($object) as $name => $value) {
            $paths[] = $prefix.$name;
            if (\is_array($value) && $value[0] instanceof \stdClass) {
                array_push($paths, ...$this->paths($value[0], "$prefix$name.0."));
            }
        }

        return $paths;
    }

    /**
     * @return list<string> les mêmes chemins, lus dans un schéma
     */
    private function describedPaths(\stdClass $schema, string $prefix = ''): array
    {
        $paths = [];
        foreach (get_object_vars($schema->properties) as $name => $property) {
            $paths[] = $prefix.$name;
            if (isset($property->items->properties)) {
                self::assertInstanceOf(\stdClass::class, $property->items);
                array_push($paths, ...$this->describedPaths($property->items, "$prefix$name.0."));
            }
        }

        return $paths;
    }

    private function remove(\stdClass $message, string $path): void
    {
        [$target, $property] = $this->locate($message, $path);
        unset($target->$property);
    }

    /**
     * @return array{\stdClass, string} l'objet qui porte la propriété, et le nom de celle-ci
     */
    private function locate(\stdClass $message, string $path): array
    {
        $steps = explode('.', $path);
        $property = array_pop($steps);
        $target = $message;
        foreach ($steps as $step) {
            $target = \is_array($target) ? $target[(int) $step] : $target->$step;
        }
        self::assertInstanceOf(\stdClass::class, $target);
        self::assertObjectHasProperty($property, $target);

        return [$target, $property];
    }
}
