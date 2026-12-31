<?php

namespace App\Tests\Mail;

use App\Tests\Support\Events;
use App\Tests\Support\FakeSmtp;
use App\Tests\Support\ReceivesEvents;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Le vrai transport SMTP de Symfony, devant un faux serveur sur un vrai port.
 */
final class SmtpTest extends KernelTestCase
{
    use ReceivesEvents;

    private const PORT = 2525;

    private ?FakeSmtp $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        $_SERVER['MAILER_DSN'] = $_ENV['MAILER_DSN'] = 'null://null';

        parent::tearDown();
    }

    /** Le refus cite l'adresse : elle ne va ni au journal ni dans « failed ». */
    public function testARefusalThatQuotesTheAddressIsNeverLoggedNorKept(): void
    {
        $this->startServer('refuse');
        $log = self::getContainer()->get(TestHandler::class);
        $log->setSkipReset(true);
        self::receive(...Events::contact());

        $error = self::receive(...Events::confirmed());

        self::assertNotNull($error);
        self::assertSame(1, self::failedCount());
        $written = implode("\n", array_map(static fn (LogRecord $record): string => $record->message.' '.print_r(array_map(static fn (mixed $value): string => $value instanceof \Throwable ? (string) $value : (string) json_encode($value), $record->context), true), $log->getRecords()));
        self::assertStringContainsString('550', $written);
        self::assertStringContainsString('MailNotSent', $written);
        self::assertStringNotContainsString('camille', $written);
        self::assertStringNotContainsString('camille', (string) $error);
        $kept = self::getContainer()->get('doctrine.dbal.default_connection')->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'failed'");
        self::assertIsArray($kept);
        self::assertStringNotContainsString('camille', implode(' ', $kept));
    }

    /**
     * Le serveur a tout reçu, et le worker ne le sait pas : l'email repart, avec le même Message-ID.
     */
    #[TestWith(['cut'], 'connexion coupée avant la réponse')]
    #[TestWith(['hang'], 'réponse qui ne vient pas')]
    public function testAnEmailTakenWithoutAnAnswerLeavesAgainWithTheSameMessageId(string $behaviour): void
    {
        $server = $this->startServer($behaviour, 'ok');
        self::receive(...Events::contact());
        $start = microtime(true);

        self::assertNull(self::receive(...Events::confirmed()));

        // Une seconde d'attente au plus, et non la minute par défaut de PHP.
        self::assertLessThan(10, microtime(true) - $start);
        self::assertSame(array_fill(0, 2, '<'.Events::ORDER.'.confirmed@senior-nv4.exemple.fr>'), $server->messageIds());
        self::assertSame(0, self::failedCount());
    }

    public function testTheEmailReachesTheServer(): void
    {
        $server = $this->startServer('ok');
        self::receive(...Events::confirmed());
        self::receive(...Events::contact());

        self::assertSame([[Events::EMAIL]], array_column($server->received(), 'to'));
    }

    public function testAServerThatIsNotThereIsNotAnswering(): void
    {
        $_SERVER['MAILER_DSN'] = $_ENV['MAILER_DSN'] = 'smtp://127.0.0.1:2599?timeout=1';
        self::receive(...Events::contact());

        self::assertInstanceOf(\Throwable::class, self::receive(...Events::confirmed()));

        self::assertSame(1, self::failedCount());
        self::assertSame([], self::mail()->sent);
    }

    private function startServer(string ...$behaviours): FakeSmtp
    {
        $this->server = new FakeSmtp(self::PORT, ...$behaviours);
        // Lu à la création du transport, au premier envoi.
        $_SERVER['MAILER_DSN'] = $_ENV['MAILER_DSN'] = $this->server->dsn(timeout: 1);

        return $this->server;
    }
}
