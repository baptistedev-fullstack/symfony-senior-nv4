<?php

namespace App\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Attendre le calme : répondre trop tôt rendrait tous les autres essais incertains.
 */
final class StackTest extends TestCase
{
    use UsesTheStack;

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
