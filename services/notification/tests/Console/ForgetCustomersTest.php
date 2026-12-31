<?php

namespace App\Tests\Console;

use App\Tests\Support\Events;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class ForgetCustomersTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use ReceivesEvents;

    private const OTHER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16';

    private Connection $connection;

    protected function setUp(): void
    {
        // Les échecs sont datés par Messenger, à l'heure de la machine : on part de là.
        self::mockTime('now');
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testForgettingErasesTheAddressFromEveryTable(): void
    {
        // Un email envoyé, un autre pour toujours en attente dans « failed ».
        self::receive(...Events::contact());
        self::receive(...Events::confirmed());
        self::mail()->failures = 6;
        self::receive(...Events::cancelled());
        // Un contact inutilisable, et un message illisible qui cite l'adresse : ni l'un ni l'autre n'a de ligne.
        self::receive('order.contact.v1', ['orderId' => self::OTHER, 'reference' => 'C-../x', 'email' => Events::EMAIL]);
        self::receive('order.contact.v1', '{"email":"'.Events::EMAIL.'","reference":"'.Events::REFERENCE);
        self::assertSame(3, self::failedCount());
        self::assertStringContainsString('camille', $this->everything());

        self::mockTime('+31 days');
        self::assertSame('1 client oublié, 3 messages retirés de « failed ».', $this->forget());

        $left = $this->everything();
        self::assertStringNotContainsString('camille', $left);
        self::assertStringNotContainsString(base64_encode('camille'), $left);
        self::assertStringNotContainsString(Events::REFERENCE, $left);
        // Les faits restent.
        self::assertSame('{"confirmed":{"cents":7600,"sent":true},"cancelled":{"sent":false}}', str_replace(' ', '', (string) $this->connection->fetchOne('SELECT facts FROM customer')));
        self::assertSame(0, self::failedCount());

        // Un message tardif n'envoie rien et ne recrée pas l'adresse.
        self::receive(...Events::refunded());
        self::receive(...Events::contact());
        self::assertSame(['Commande confirmée'], self::mail()->subjects());
        self::assertStringNotContainsString('camille', $this->everything());

        // Relancer ne change rien.
        $before = $this->everything();
        self::assertSame('0 client oublié, 0 message retiré de « failed ».', $this->forget());
        self::assertSame($before, $this->everything());
    }

    /** Trente jours depuis le premier message de la commande, pas depuis le dernier. */
    public function testThirtyDaysAfterTheFirstMessage(): void
    {
        self::mockTime('2026-10-01 12:00:00 UTC');
        self::receive(...Events::confirmed());
        self::mockTime('2026-10-20 12:00:00 UTC');
        self::receive(...Events::contact());

        self::mockTime('2026-10-31 11:59:59 UTC');
        self::assertStringStartsWith('0 client', $this->forget());
        self::assertSame(Events::EMAIL, $this->connection->fetchOne('SELECT email FROM customer'));

        self::mockTime('2026-10-31 12:00:01 UTC');
        self::assertStringStartsWith('1 client', $this->forget());
        self::assertNull($this->connection->fetchOne('SELECT email FROM customer'));
    }

    /** Un contact mis de côté hier se rejoue encore. */
    public function testARecentFailureIsKept(): void
    {
        self::receive('order.contact.v1', ['orderId' => self::OTHER, 'reference' => 'C-../x', 'email' => Events::EMAIL]);
        self::mockTime('+29 days');

        $this->forget();

        self::assertSame(1, self::failedCount());
    }

    /** Le rejeu réécrit le message dans « failed » : son âge reste celui du premier échec. */
    public function testAReplayedFailureKeepsItsAge(): void
    {
        self::receive('order.contact.v1', ['orderId' => self::OTHER, 'reference' => 'C-../x', 'email' => Events::EMAIL]);
        self::mockTime('+29 days');
        self::retryFailed();
        self::assertSame(1, self::failedCount());

        self::mockTime('+31 days');
        $this->forget();

        self::assertSame(0, self::failedCount());
    }

    /** L'erreur gardée avec un message, quel que soit son type, peut recopier une ligne de la base. */
    public function testAnOldFailureIsRemovedWhateverItsType(): void
    {
        self::receive(...Events::contact());
        self::mail()->failures = 12;
        self::receive(...Events::confirmed());
        self::mockTime('+20 days');
        self::receive('payment.refunded.v1', ['orderId' => self::OTHER, 'amountCents' => 0]);
        self::assertSame(2, self::failedCount());

        self::mockTime('+11 days');
        self::assertSame('1 client oublié, 1 message retiré de « failed ».', $this->forget());

        self::assertStringContainsString('payment.refunded.v1', (string) $this->connection->fetchOne("SELECT headers FROM messenger_messages WHERE queue_name = 'failed'"));
    }

    /** Une ligne que le domaine refuse, ou que Doctrine ne sait pas lire, n'empêche pas d'oublier les autres. */
    #[TestWith(['{"inconnu":{"sent":false}}'])]
    #[TestWith(['"du texte"'])]
    public function testACorruptedRowDoesNotStopTheOthers(string $facts): void
    {
        $corrupted = '00000000-5d4e-7b1f-8a60-3c9d2e7f4b15';
        self::receive(...Events::contact(orderId: $corrupted));
        $this->connection->executeStatement('UPDATE customer SET facts = ?', [$facts]);
        self::receive(...Events::contact());
        self::receive('order.contact.v1', ['orderId' => self::OTHER, 'reference' => 'C-../x', 'email' => Events::EMAIL]);
        self::mockTime('+31 days');

        $command = $this->command();

        self::assertSame(Command::FAILURE, $command->execute([]));
        self::assertStringContainsString($corrupted, $command->getDisplay());
        self::assertStringNotContainsString('camille', $command->getDisplay());
        self::assertSame([$corrupted], $this->connection->fetchFirstColumn('SELECT order_id FROM customer WHERE NOT forgotten'));
        self::assertSame(0, self::failedCount());
    }

    /** Une écriture refusée par la base ferme l'EntityManager de Doctrine : les clients suivants doivent en avoir un autre. */
    public function testARefusedWriteDoesNotStopTheOthers(): void
    {
        $refused = '00000000-5d4e-7b1f-8a60-3c9d2e7f4b15';
        self::receive(...Events::contact(orderId: $refused));
        self::receive(...Events::contact());
        self::receive(...Events::contact(orderId: self::OTHER));
        $this->connection->executeStatement("ALTER TABLE customer ADD CONSTRAINT essai CHECK (NOT forgotten OR order_id <> '$refused')");
        self::mockTime('+31 days');

        $command = $this->command();

        self::assertSame(Command::FAILURE, $command->execute([]));
        self::assertStringContainsString('2 clients oubliés', $command->getDisplay());
        self::assertSame([$refused], $this->connection->fetchFirstColumn('SELECT order_id FROM customer WHERE NOT forgotten'));
    }

    /** Après une longue panne, « failed » peut être plus grand que la mémoire. */
    public function testFailedMessagesAreReadOneAtATime(): void
    {
        $this->connection->executeStatement(<<<'SQL'
            INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at)
            SELECT rpad('{', 60000, 'x'), '{"type":"order.contact.v1"}', 'failed', now(), now() FROM generate_series(1, 400)
            SQL);
        self::mockTime('+31 days');
        $command = $this->command();

        memory_reset_peak_usage();
        $before = memory_get_usage();
        $command->execute([]);

        self::assertLessThan(8_000_000, memory_get_peak_usage() - $before);
    }

    #[TestWith(['1'])]
    #[TestWith(['3650'])]
    public function testTheNumberOfDaysIsAccepted(string $days): void
    {
        self::receive(...Events::contact());

        $this->forget($days);

        self::assertSame(Events::EMAIL, $this->connection->fetchOne('SELECT email FROM customer'));
    }

    #[TestWith(['0'])]
    #[TestWith(['-1'])]
    #[TestWith(['3651'])]
    #[TestWith(['99999999999999999999'])]
    #[TestWith(['1.5'])]
    #[TestWith(['30 jours'])]
    #[TestWith([''])]
    #[TestWith(["30\n"])]
    public function testAnAbsurdNumberOfDaysChangesNothing(string $days): void
    {
        self::receive(...Events::contact());
        self::mockTime('+1 year');

        $command = $this->command();

        self::assertSame(Command::INVALID, $command->execute(['--days' => $days]));
        self::assertStringContainsString('--days', $command->getDisplay());
        self::assertSame(Events::EMAIL, $this->connection->fetchOne('SELECT email FROM customer'));
    }

    private function command(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('app:customers:forget'));
    }

    private function forget(?string $days = null): string
    {
        $command = $this->command();
        self::assertSame(Command::SUCCESS, $command->execute(null === $days ? [] : ['--days' => $days]), $command->getDisplay());

        return trim((string) preg_replace('/\s+/', ' ', str_replace('[OK]', '', $command->getDisplay())));
    }

    /** Toutes les lignes de toutes les tables du service. */
    private function everything(): string
    {
        $all = '';
        foreach ($this->connection->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' ORDER BY table_name") as $table) {
            $all .= json_encode($this->connection->fetchAllAssociative("SELECT * FROM $table"), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        }

        return $all;
    }
}
