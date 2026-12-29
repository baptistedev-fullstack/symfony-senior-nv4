<?php

namespace App\Tests;

use App\Stack;
use PHPUnit\Framework\TestCase;

/**
 * Attendre le calme : répondre trop tôt rendrait tous les autres essais incertains.
 */
final class StackTest extends TestCase
{
    use UsesTheStack;

    /** @return list<string> */
    private static function left(): array
    {
        return (new Stack(self::$databases, self::$broker, self::$bank))->left();
    }

    /** Rien n'attend dans une file pendant que le client hésite : seule la date limite, à venir, dit que ce n'est pas fini. */
    public function testItWaitsForTheDeadlineOfAnOpenPayment(): void
    {
        $reference = self::orderToPay();

        self::settle();

        self::assertSame('refused', self::$shop->status($reference));
        self::assertTheReportIsTrue();
    }

    /** Un message écrit puis repris entre deux regards ne laisse qu'une trace : le compteur de la table a avancé. */
    public function testAMessageNobodySawStartsTheWaitAgain(): void
    {
        self::settle();
        $passing = proc_open(['php', '-r', <<<'PHP'
            sleep(4);
            (new PDO('pgsql:host=postgres;dbname=stock', 'stock', getenv('STOCK_DB_PASSWORD')))->exec(
                "BEGIN; INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('{}', '{}', 'outbox', now(), now()); ROLLBACK"
            );
            PHP], [], $pipes);
        self::assertIsResource($passing);

        $start = microtime(true);
        self::settle();

        self::assertGreaterThan(9.0, microtime(true) - $start);
        self::assertSame(0, proc_close($passing));
    }

    public function testItWaitsForWhatTheBankWillDo(): void
    {
        self::settle();
        $reference = self::orderToPay();
        self::$bank->act(self::$databases->orderId($reference), 'late');
        self::assertContains('1 paiements que la banque encaissera après leur date limite', self::left());
        self::settle();

        self::write('payment', 'CREATE TABLE essai_copie AS TABLE webhook_event; DELETE FROM webhook_event WHERE fingerprint = (SELECT MAX(fingerprint) FROM webhook_event)');
        try {
            self::assertSame(["1 webhooks de la banque que Paiement n'a pas reçus"], self::left());
        } finally {
            self::write('payment', 'BEGIN; DELETE FROM webhook_event; INSERT INTO webhook_event SELECT * FROM essai_copie; DROP TABLE essai_copie; COMMIT');
        }
        self::assertSame([], self::left());
    }

    public function testItWaitsForAMessageInRabbitMq(): void
    {
        self::settle();
        self::withAMessageInRabbitMq(function (): void {
            $this->expectExceptionMessage('Il reste : 1 dans la file RabbitMQ « delay_stock_essai ».');
            self::settle(8);
        });
    }

    /** Une table verrouillée ne fait pas attendre sans fin. */
    public function testALockedTableDoesNotHoldItForever(): void
    {
        self::settle();
        $lock = proc_open(['php', '-r', <<<'PHP'
            $stock = new PDO('pgsql:host=postgres;dbname=stock', 'stock', getenv('STOCK_DB_PASSWORD'));
            $stock->exec('BEGIN; LOCK TABLE messenger_messages IN ACCESS EXCLUSIVE MODE');
            sleep(20);
            PHP], [], $pipes);
        self::assertIsResource($lock);
        sleep(1);

        $start = microtime(true);
        try {
            self::settle(2);
            self::fail('La table est verrouillée.');
        } catch (\RuntimeException $late) {
            self::assertSame('La base stock ne répond pas en 5 s : une table est sans doute verrouillée.', $late->getMessage());
            self::assertLessThan(10.0, microtime(true) - $start);
        } finally {
            proc_terminate($lock, \SIGKILL);
            proc_close($lock);
        }
    }

    public function testItSaysWhatIsLeft(): void
    {
        self::write('stock', "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('{}', '{\"type\":\"attente\"}', 'outbox', now(), '2100-01-01')");
        try {
            self::settle(2);
            self::fail('Un message attend encore.');
        } catch (\RuntimeException $late) {
            self::assertSame('Toujours pas calme après 2 s. Il reste : 1 dans « outbox » de stock.', $late->getMessage());
        } finally {
            self::write('stock', "DELETE FROM messenger_messages WHERE headers = '{\"type\":\"attente\"}'");
        }
    }
}
