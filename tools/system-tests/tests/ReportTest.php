<?php

namespace App\Tests;

use App\Databases;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Le bilan contrôle tout le reste : il doit donc voir chaque mensonge. Une seule ligne est modifiée à la fois, avec le
 * compte du service, puis remise en place.
 */
final class ReportTest extends TestCase
{
    use UsesTheStack;

    /** @var array<string, string> l'identifiant de la commande de chaque sorte */
    private static array $orders = [];

    private ?string $undo = null;
    private string $service;

    /** Quatre commandes, une de chaque fin. */
    private static function orders(): void
    {
        if ([] !== self::$orders) {
            return;
        }
        $references = ['stock' => self::$shop->order(['INFUSEUR' => 2], self::email()), 'confirmed' => self::paidOrder(), 'cancelled' => self::paidOrder(), 'declined' => self::orderToPay()];
        self::$shop->cancel($references['cancelled']);
        self::$bank->act(self::$databases->orderId($references['declined']), 'decline');
        self::settle();
        self::$orders = array_map(self::$databases->orderId(...), $references);
    }

    protected function tearDown(): void
    {
        if (null !== $this->undo) {
            self::write($this->service, $this->undo);
        }
    }

    /**
     * « {confirmed} » : l'identifiant de la commande confirmée.
     *
     * @return iterable<string, array{string, string, string, string, bool}>
     */
    public static function lies(): iterable
    {
        // Ce qui est faux même pendant que les services travaillent.
        yield 'confirmée, sans demande à la banque' => ['orders', "UPDATE orders SET status = 'confirmed', reason = NULL WHERE id = '{stock}'", '{stock} : confirmée, mais la banque n\'a rien encaissé', '', false];
        yield 'confirmée, mais refusée par la banque' => ['orders', "UPDATE orders SET status = 'confirmed', reason = NULL WHERE id = '{declined}'", '{declined} : confirmée, mais la banque n\'a rien encaissé', '', false];
        yield 'confirmée, mais remboursée' => ['orders', "UPDATE orders SET status = 'confirmed' WHERE id = '{cancelled}'", '{cancelled} : confirmée, mais remboursée', '', false];
        yield 'confirmée, remboursement promis' => ['payment', "UPDATE payment SET refund = 'due' WHERE order_id = '{confirmed}'", '{confirmed} : confirmée, mais remboursée', '', false];
        yield 'confirmée, articles rendus' => ['stock', "UPDATE reservation SET status = 'released' WHERE order_id = '{confirmed}'", '{confirmed} : confirmed, mais sa réservation est « released »', '', false];
        yield 'autre somme que le total' => ['orders', "UPDATE orders SET total_cents = total_cents + 1 WHERE id = '{confirmed}'", '{confirmed} : la banque a encaissé 800 centimes, et non 801', '', false];
        yield 'refusée faute de stock, mais demandée à la banque' => ['orders', "UPDATE orders SET reason = 'stock' WHERE id = '{declined}'", '{declined} : refusée faute de stock, mais demandée', '', false];
        yield 'refusée faute de stock, mais réservée' => ['stock', "UPDATE reservation SET status = 'accepted' WHERE order_id = '{stock}'", '{stock} : refused, mais sa réservation est « accepted »', '', false];
        yield 'refusée, réservation jamais faite' => ['stock', "DELETE FROM reservation WHERE order_id = '{declined}'", '{declined} : refused, mais sa réservation est « absente »', '', false];
        yield 'd\'autres articles réservés' => ['stock', "UPDATE reservation SET quantities = '{\"TASSE\": 2}' WHERE order_id = '{confirmed}'", '{confirmed} : d\'autres articles', '', false];
        yield 'annulée, jamais payée' => ['orders', "UPDATE orders SET status = 'cancelled', reason = NULL WHERE id = '{declined}'", '{declined} : annulée après paiement, mais', '', false];
        yield 'commande effacée' => ['orders', "DELETE FROM orders WHERE id = '{confirmed}'", '{confirmed} : une demande à la banque, mais la boutique', '', false];
        yield 'article perdu' => ['stock', "UPDATE stock_item SET available = available - 1 WHERE ref = 'BOITE'", 'Produit BOITE : 9 disponibles et 0 réservés, pour 10', '', false];
        yield 'article inventé' => ['stock', "INSERT INTO stock_item (ref, available) VALUES ('SUCRIER', 3)", 'Produit SUCRIER : 3 disponibles', '', false];
        yield 'email dit parti' => ['notification', "UPDATE customer SET facts = '{\"refused\": {\"reason\": \"declined\", \"sent\": true}, \"confirmed\": {\"cents\": 800, \"sent\": true}}' WHERE order_id = '{declined}'", '{declined} : l\'email « confirmed » est dit parti', "UPDATE orders SET status = 'confirmed' WHERE id = '{declined}'", false];
        foreach (Databases::SERVICES as $service) {
            yield "message mis de côté dans $service" => [$service, self::message('failed'), "Service $service : 1 messages mis de côté", '', false];
        }

        // Ce qui n'est faux qu'une fois tout terminé.
        yield 'commande sans fin' => ['orders', "UPDATE orders SET status = 'checking' WHERE id = '{confirmed}'", '{confirmed} : encore « checking »', '', true];
        yield 'paiement sans fin' => ['orders', "UPDATE orders SET status = 'to_pay' WHERE id = '{confirmed}'", '{confirmed} : encore « to_pay »', '', true];
        yield 'annulée, payée, jamais remboursée' => ['orders', "UPDATE orders SET status = 'cancelled' WHERE id = '{confirmed}'", '{confirmed} : 800 centimes encaissés, 0 rendus', '', true];
        yield 'refusée, payée, jamais remboursée' => ['orders', "UPDATE orders SET status = 'refused', reason = 'expired' WHERE id = '{confirmed}'", '{confirmed} : 800 centimes encaissés, 0 rendus', '', true];
        yield 'remboursement que la boutique ignore' => ['orders', "UPDATE orders SET refunded_cents = NULL, refunded_at = NULL WHERE id = '{cancelled}'", '{cancelled} : l\'argent est rendu, mais la boutique', '', true];
        yield 'annulée, articles gardés' => ['stock', "UPDATE reservation SET status = 'accepted' WHERE order_id = '{cancelled}'", '{cancelled} : cancelled, mais ses articles ne sont pas rendus', '', true];
        yield 'refusée, articles gardés' => ['stock', "UPDATE reservation SET status = 'accepted' WHERE order_id = '{declined}'", '{declined} : refused, mais ses articles ne sont pas rendus', '', true];
        yield 'email jamais parti' => ['notification', "UPDATE customer SET facts = '{\"confirmed\": {\"cents\": 800, \"sent\": false}}' WHERE order_id = '{confirmed}'", '{confirmed} : l\'email « confirmed » n\'est pas parti', '', true];
        yield 'client inconnu de Notification' => ['notification', "DELETE FROM customer WHERE order_id = '{confirmed}'", '{confirmed} : l\'email « confirmed » n\'est pas parti', '', true];
        foreach (['orders', 'stock', 'payment'] as $service) {
            yield "événement jamais parti de $service" => [$service, self::message('outbox'), "Service $service : 1 messages attendent dans « outbox »", '', true];
        }
        yield 'remboursement jamais demandé' => ['payment', self::message('bank_refunds'), 'Service payment : 1 messages attendent dans « bank_refunds »', '', true];
    }

    /**
     * @param string $also  une seconde ligne, dans la base de la boutique, quand un mensonge isolé n'aurait pas de sens
     * @param bool   $final faux seulement une fois que tout doit être terminé
     */
    #[DataProvider('lies')]
    public function testTheReportSeesALie(string $service, string $sql, string $expected, string $also, bool $final): void
    {
        self::orders();
        self::assertTheReportIsTrue();

        $this->lie($service, self::named($sql));
        if ('' !== $also) {
            self::write('orders', self::named($also));
        }
        try {
            $during = self::report(final: false);
            $after = self::report();
        } finally {
            if ('' !== $also) {
                self::write('orders', self::named("UPDATE orders SET status = 'refused' WHERE id = '{declined}'"));
            }
        }

        self::assertStringContainsString(self::named($expected), implode("\n", $after->errors));
        self::assertStringContainsString(self::named($expected), implode("\n", $final ? $during->pending : $during->errors));

        $this->tearDown();
        $this->undo = null;
        self::assertTheReportIsTrue();
    }

    public function testTheReportSeesAnEventNobodyListensTo(): void
    {
        self::orders();
        self::$broker->publish('stock', 'events_stock', 'stock.unknown.v1', '{}');
        try {
            self::assertSame(['RabbitMQ : 1 événements que personne n\'écoute, dans « unrouted ».'], self::report(final: false)->errors);
        } finally {
            self::assertSame('{}', self::$broker->takeUnrouted());
        }
        self::assertTheReportIsTrue();
    }

    /** Notification peut mourir entre l'envoi et son enregistrement : un email en double est dit, sans être une faute. */
    public function testASecondEmailIsOnlyNoted(): void
    {
        self::orders();
        $id = self::$orders['confirmed'];
        $smtp = stream_socket_client('tcp://mailpit:1025', $code, $error, 5);
        self::assertIsResource($smtp, (string) $error);
        foreach (['HELO essais', 'MAIL FROM:<essais@exemple.fr>', 'RCPT TO:<essais@exemple.fr>', 'DATA', "Message-ID: <$id.confirmed@senior-nv4.exemple.fr>\r\nSubject: Double\r\n\r\nDouble\r\n.", 'QUIT'] as $line) {
            fgets($smtp);
            fwrite($smtp, "$line\r\n");
        }
        stream_get_contents($smtp);

        $report = self::report();
        self::assertSame([], $report->errors);
        self::assertContains("Commande $id : l'email « confirmed » est arrivé 2 fois.", $report->notes);
    }

    /** La commande se lance à la main et dans les scripts : son code de sortie compte autant que son texte. */
    public function testTheCommandSaysItWithItsExitCode(): void
    {
        self::orders();
        [$code, $text] = self::command('--final');
        self::assertSame(0, $code, $text);
        self::assertStringContainsString('Bilan juste : tout est terminé.', $text);

        $this->lie('orders', self::named("UPDATE orders SET status = 'cancelled' WHERE id = '{confirmed}'"));
        [$code, $text] = self::command('--final');
        self::assertSame(1, $code, $text);
        self::assertStringContainsString('FAUX — Commande '.self::$orders['confirmed'], $text);
        // Ni référence, ni email : le texte peut être copié n'importe où.
        self::assertDoesNotMatchRegularExpression('/C-[0-9A-Z]{16}|@/', $text);

        self::assertSame(0, self::command()[0], 'Sans --final, un remboursement peut encore être en route.');
        self::assertSame(2, self::command('--finale')[0]);
    }

    /**
     * Garde une copie de la table, change une ligne, et prépare la remise en place.
     */
    private function lie(string $service, string $sql): void
    {
        $table = preg_replace('/^(?:UPDATE|DELETE FROM|INSERT INTO) (\w+).*$/s', '$1', $sql);
        $this->service = $service;
        if ('messenger_messages' === $table) {
            $this->undo = "DELETE FROM messenger_messages WHERE headers = '{\"type\":\"essai\"}'";
        } else {
            self::write($service, "DROP TABLE IF EXISTS essai_copie; CREATE TABLE essai_copie AS TABLE $table");
            $this->undo = "BEGIN; DELETE FROM $table; INSERT INTO $table SELECT * FROM essai_copie; DROP TABLE essai_copie; COMMIT";
        }
        self::assertSame(1, self::write($service, $sql), 'Une ligne, et une seule, doit changer.');
    }

    /** Un message que personne ne prendra avant l'an 2100. */
    private static function message(string $queue): string
    {
        return "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('{}', '{\"type\":\"essai\"}', '$queue', now(), '2100-01-01')";
    }

    private static function named(string $text): string
    {
        return strtr($text, array_combine(array_map(static fn (string $name): string => "{{$name}}", array_keys(self::$orders)), self::$orders));
    }

    /** @return array{int, string} */
    private static function command(string ...$options): array
    {
        exec(\dirname(__DIR__).'/bin/bilan '.implode(' ', $options).' 2>&1', $lines, $code);

        return [$code, implode("\n", $lines)];
    }
}
