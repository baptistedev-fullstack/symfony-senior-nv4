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
     * L'exemple décrit le contrat et rien d'autre : une propriété absente du schéma y serait prise pour une promesse.
     */
    #[DataProvider('events')]
    public function testTheExampleShowsOnlyDescribedProperties(string $type): void
    {
        self::assertEqualsCanonicalizing(self::REQUIRED[$type], $this->paths($this->example($type)));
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

    /**
     * La référence permet de voir et d'annuler une commande, et l'email est une donnée personnelle : seule Notification
     * les reçoit.
     */
    public function testOnlyOneEventCarriesTheEmailAndTheReference(): void
    {
        $carriers = ['email' => [], 'reference' => []];
        foreach (array_keys(self::REQUIRED) as $type) {
            $schema = $this->read(self::DIRECTORY."/$type.schema.json");
            foreach (array_keys($carriers) as $property) {
                if (str_contains($schema, "\"$property\"")) {
                    $carriers[$property][] = $type;
                }
            }
        }

        self::assertSame(['email' => ['order.contact.v1'], 'reference' => ['order.contact.v1']], $carriers);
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

    private function remove(\stdClass $message, string $path): void
    {
        $steps = explode('.', $path);
        $property = array_pop($steps);
        $target = $message;
        foreach ($steps as $step) {
            $target = \is_array($target) ? $target[(int) $step] : $target->$step;
        }

        self::assertObjectHasProperty($property, $target);
        unset($target->$property);
    }
}
