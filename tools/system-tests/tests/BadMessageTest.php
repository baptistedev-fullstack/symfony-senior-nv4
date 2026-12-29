<?php

namespace App\Tests;

use App\Databases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Un service qui se trompe, ou qui ment, sur le vrai RabbitMQ et avec tous les workers.
 */
final class BadMessageTest extends TestCase
{
    use UsesTheStack;

    /** Un compte, un type qu'il a le droit de publier, et le type d'un autre qu'il prétend publier. Toutes les files en reçoivent. */
    private const LIARS = [
        ['payment', 'payment.refunded.v1', 'stock.refused.v1'],
        ['orders', 'order.cancelled.v1', 'payment.failed.v1'],
        ['stock', 'stock.reserved.v1', 'order.cancelled.v1'],
    ];

    /** @var array<string, int> le dernier message connu de chaque base, avant l'essai */
    private array $before = [];

    protected function setUp(): void
    {
        foreach (Databases::SERVICES as $service) {
            $this->before[$service] = self::$databases->count($service, 'SELECT COALESCE(MAX(id), 0) FROM messenger_messages');
        }
    }

    /** « failed » ne se vide jamais seul, et le bilan le compterait. */
    private function forget(): void
    {
        foreach ($this->before as $service => $id) {
            self::write($service, "DELETE FROM messenger_messages WHERE queue_name = 'failed' AND id > $id");
        }
    }

    /**
     * Les quatre files reçoivent leurs mauvais messages, puis une commande est payée pendant leurs relances. Elle avance
     * moins vite : après chaque échec, un worker attend une à trois secondes, au cas où sa base serait coupée.
     */
    public function testABadMessageDoesNotBlockTheOthers(): void
    {
        $expected = array_fill_keys(Databases::SERVICES, ['MessageDecodingFailedException' => 2, 'ForgedEvent' => 0]);
        foreach (self::LIARS as [$liar, $type, $foreignType]) {
            $this->publishLies($liar, $type, $foreignType);
            foreach (self::listeners($type) as $service) {
                $expected[$service]['ForgedEvent'] += 4;
            }
        }
        foreach (Databases::SERVICES as $service) {
            // Par l'échangeur de ses relances, chaque file reçoit les siens et rien d'autre.
            foreach (['{"orderId":', str_pad(self::body(), 70_000)] as $body) {
                self::$broker->publish($service, "retry_$service", $service, $body, ['headers' => self::headers('order.cancelled.v1')]);
            }
        }

        try {
            $reference = self::$shop->order(['TASSE' => 1], $email = self::email());
            self::$shop->waitFor($reference, 'to_pay', 60);
            self::assertNotSame($expected, $this->failed(), 'La commande devait doubler les relances : elles étaient finies.');
            self::$bank->act(self::$databases->orderId($reference), 'pay');
            self::$shop->waitFor($reference, 'confirmed', 60);
            self::settle(120);

            self::assertSame($expected, $this->failed());
            self::assertSame(['Commande confirmée'], self::subjects($email));
            // Rien d'autre n'a changé : le bilan ne voit que les messages mis de côté.
            foreach (self::report()->errors as $error) {
                self::assertStringContainsString('« failed »', $error);
            }
        } finally {
            // Même si le calme ne vient pas : un « failed » plein ferait échouer tous les essais suivants.
            try {
                self::settle(120);
            } finally {
                $this->forget();
            }
        }
        self::assertTheReportIsTrue();
    }

    /** Quatre messages qu'un service publie avec son propre compte, là où RabbitMQ le lui permet, au nom d'un autre. */
    private function publishLies(string $liar, string $type, string $foreignType): void
    {
        $foreignTypes = array_values(array_filter(self::types(), static fn (string $other): bool => strstr($other, '.', true) !== strstr($type, '.', true)));
        self::$broker->publish($liar, "events_$liar", $type, self::body(), ['user_id' => $liar, 'headers' => self::headers($foreignType)]);
        // Sans auteur, même un type permis est refusé.
        self::$broker->publish($liar, "events_$liar", $type, self::body(), ['headers' => self::headers($type)]);

        // Par son échangeur de délai, relié au premier, un service échappe au contrôle des clés CC et BCC.
        $detour = new \AMQPExchange(self::$broker->open($liar));
        $detour->setName("events_$liar");
        $detour->bind("delays_$liar", $type);
        foreach (['CC', 'BCC'] as $header) {
            self::$broker->publish($liar, "delays_$liar", $type, self::body(), ['user_id' => $liar, 'headers' => [...self::headers($foreignType), $header => $foreignTypes]]);
        }
        $detour->unbind("delays_$liar", $type);
    }

    /** Un corps que chaque type accepterait. */
    private static function body(): string
    {
        return json_encode(['orderId' => '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15', 'amountCents' => 800, 'reason' => 'declined', 'shortages' => [['ref' => 'TASSE', 'wanted' => 2, 'available' => 1]]], \JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> */
    private static function headers(string $type): array
    {
        return ['type' => $type, 'message_id' => bin2hex(random_bytes(16))];
    }

    /** Directement, RabbitMQ contrôle aussi les clés ajoutées en CC et BCC. */
    #[DataProvider('publishers')]
    public function testForeignKeysAreRefused(string $publisher, string $type): void
    {
        foreach (['CC', 'BCC'] as $header) {
            foreach (['order.placed.v1', 'stock.refused.v1', 'payment.failed.v1'] as $key) {
                if (strstr($key, '.', true) === strstr($type, '.', true)) {
                    continue;
                }
                try {
                    self::$broker->publish($publisher, "events_$publisher", $type, '{}', ['headers' => [$header => [$key]]]);
                    self::fail("$publisher publie $key par $header.");
                } catch (\AMQPException $refusal) {
                    self::assertSame(403, $refusal->getCode(), $refusal->getMessage());
                    self::assertStringContainsString($key, $refusal->getMessage());
                }
            }
        }
    }

    /** RabbitMQ compare « user_id » au compte connecté : personne ne publie au nom d'un autre. */
    #[DataProvider('publishers')]
    public function testNobodyPublishesUnderAnotherName(string $publisher, string $type): void
    {
        foreach (array_diff([...Databases::SERVICES, 'essais'], [$publisher]) as $name) {
            try {
                self::$broker->publish($publisher, "events_$publisher", $type, '{}', ['user_id' => $name, 'headers' => ['type' => $type]]);
                self::fail("$publisher publie au nom de $name.");
            } catch (\AMQPException $refusal) {
                self::assertSame(406, $refusal->getCode(), $refusal->getMessage());
                self::assertStringContainsString('user_id', $refusal->getMessage());
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function publishers(): iterable
    {
        yield 'orders' => ['orders', 'order.cancelled.v1'];
        yield 'stock' => ['stock', 'stock.reserved.v1'];
        yield 'payment' => ['payment', 'payment.succeeded.v1'];
    }

    /** @return array<string, array<string, int>> par service, le nombre de messages mis de côté pour chaque raison */
    private function failed(): array
    {
        $failed = [];
        foreach ($this->before as $service => $id) {
            $headers = array_column(self::$databases->rows($service, "SELECT headers FROM messenger_messages WHERE queue_name = 'failed' AND id > $id"), 'headers');
            // Un message d'un type inconnu ici est illisible, mais il est d'abord refusé pour son auteur.
            $forged = array_filter($headers, static fn (string $text): bool => str_contains($text, '\\ForgedEvent'));
            $unreadable = array_filter(array_diff_key($headers, $forged), static fn (string $text): bool => str_contains($text, 'MessageDecodingFailedException'));
            $failed[$service] = ['MessageDecodingFailedException' => \count($unreadable), 'ForgedEvent' => \count($forged)];
            self::assertCount(array_sum($failed[$service]), $headers, "Une autre raison, dans $service.");
        }

        return $failed;
    }

    /** @return list<string> */
    private static function types(): array
    {
        return array_map(static fn (string $file): string => basename($file, '.schema.json'), glob('/contracts/*.schema.json') ?: []);
    }

    /** @return list<string> les files où RabbitMQ porte ce type */
    private static function listeners(string $type): array
    {
        return array_values(array_unique(array_column(array_filter(
            self::$broker->api('bindings/%2F'),
            static fn (array $binding): bool => $type === $binding['routing_key'],
        ), 'destination')));
    }
}
