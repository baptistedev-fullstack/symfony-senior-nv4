<?php

namespace App\Tests\Messaging;

use App\Tests\Support\Ports;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * L'email n'est gardé que dans l'outbox, le temps d'être envoyé. La référence, elle, reste avec la commande.
 */
final class ContactPrivacyTest extends KernelTestCase
{
    use ReceivesEvents;

    private const EMAIL = 'camille.secret@exemple.fr';

    public function testTheEmailIsOnlyInTheContactEvent(): void
    {
        $order = self::getContainer()->get(Ports::class)->placeOrder->__invoke('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001', ['TASSE' => 2], self::EMAIL);

        $rows = $this->rowsContaining(self::EMAIL);

        self::assertCount(1, $rows);
        self::assertSame(['messenger_messages', 'outbox', 'order.contact.v1'], $rows[0]);

        // Une fois les deux événements partis, et les réponses traitées, l'email a disparu de la base.
        $relay = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));
        self::assertSame(0, $relay->execute(['receivers' => ['outbox'], '--limit' => 2, '--time-limit' => 5]), $relay->getDisplay());
        self::receive('payment.succeeded.v1', ['orderId' => $order->id, 'amountCents' => 1600]);

        self::assertSame([], $this->rowsContaining(self::EMAIL));
        // La même recherche trouve bien ce qui est resté : elle a lu les tables.
        self::assertContains(['orders', null, null], $this->rowsContaining($order->reference));
    }

    /**
     * Toutes les lignes de toutes les tables, lues en entier.
     *
     * @return list<array{string, ?string, ?string}> la table, et pour un message sa file et son type
     */
    private function rowsContaining(string $needle): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $tables = $connection->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' ORDER BY table_name");
        self::assertContains('messenger_messages', $tables);
        self::assertContains('orders', $tables);

        $found = [];
        foreach ($tables as $table) {
            foreach ($connection->fetchFirstColumn("SELECT row_to_json(t)::text FROM $table t") as $row) {
                if (str_contains((string) $row, $needle)) {
                    $values = json_decode((string) $row, true, flags: \JSON_THROW_ON_ERROR);
                    $headers = isset($values['headers']) ? json_decode($values['headers'], true, flags: \JSON_THROW_ON_ERROR) : [];
                    $found[] = [(string) $table, $values['queue_name'] ?? null, $headers['type'] ?? null];
                }
            }
        }

        return $found;
    }
}
