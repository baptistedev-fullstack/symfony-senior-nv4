<?php

namespace App\Tests;

use App\Tests\Support\BankWebTestCase;
use App\Tests\Support\Receiver;
use App\Webhook\SendDueWebhooks;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\RequestParser;
use Symfony\Component\Webhook\Server\SignatureFormat;
use Symfony\Component\Yaml\Yaml;

final class WebhookTest extends BankWebTestCase
{
    private ?Receiver $receiver = null;

    protected function tearDown(): void
    {
        $this->receiver?->stop();

        parent::tearDown();
    }

    public function testAWebhookIsSignedForStandardWebhooks(): void
    {
        $this->receiver = new Receiver(['204']);
        $id = $this->openPayment();
        self::mockTime('2026-12-29 11:02:00 UTC');
        $this->decide($id, 'pay');

        $this->send();

        $received = $this->receiver->received();
        self::assertCount(1, $received);
        self::assertSame('POST /webhook/bank HTTP/1.1', $received[0]['request']);
        self::assertSame(['webhook-id', 'webhook-signature', 'webhook-timestamp'], self::webhookHeaders($received[0]['headers']));
        self::assertStringStartsWith('v1,', $received[0]['headers']['webhook-signature']);
        $event = self::parse($received[0]);
        self::assertSame('payment.paid', $event->getName());
        self::assertSame(
            ['data' => ['paymentId' => $id, 'reference' => self::ORDER, 'amountCents' => 4600, 'paidAt' => '2026-12-29T11:02:00+00:00'], 'type' => 'payment.paid'],
            $event->getPayload(),
        );
    }

    /**
     * Paiement redémarré peut avoir changé d'adresse : gardée en mémoire, l'ancienne recevrait encore les webhooks.
     *
     * Ce test ne relit que le réglage. tests/verifier-pannes.sh essaie un vrai redémarrage de Paiement.
     */
    public function testTheAddressOfPaymentIsNeverRemembered(): void
    {
        $options = Yaml::parseFile(\dirname(__DIR__).'/config/packages/framework.yaml', Yaml::PARSE_CONSTANT)['framework']['http_client']['default_options'];

        self::assertSame([\CURLOPT_DNS_CACHE_TIMEOUT => 0], $options['extra']['curl'] ?? null);
    }

    public function testADeclinedPaymentSendsItsWebhook(): void
    {
        $this->receiver = new Receiver(['200']);
        $id = $this->openPayment();
        $this->decide($id, 'decline');

        $this->send();

        $event = self::parse($this->receiver->received()[0]);
        self::assertSame('payment.declined', $event->getName());
        self::assertSame(['paymentId' => $id, 'reference' => self::ORDER, 'amountCents' => 4600, 'paidAt' => null], $event->getPayload()['data']);
    }

    public function testAWebhookIsRepeatedWithTheSameId(): void
    {
        $this->receiver = new Receiver(['503', '503', '204', '204']);
        $this->decide($this->openPayment(), 'pay');

        $this->send();
        // Rien avant l'heure du nouvel essai.
        $this->send();
        self::assertCount(1, $this->receiver->received());
        self::sleep(1);
        $this->send();
        self::sleep(2);
        $this->send();
        // La vérification du destinataire : elle refuse une signature de plus de cinq minutes.
        self::parse($this->receiver->received()[2]);
        // Reçu : plus aucun envoi.
        self::sleep(3600);
        $this->send();

        $received = $this->receiver->received();
        self::assertCount(3, $received);
        self::assertCount(1, array_unique(array_column(array_column($received, 'headers'), 'webhook-id')));
        self::assertCount(1, array_unique(array_column($received, 'body')));
        // L'heure signée est celle de chaque envoi : un webhook tardif reste dans la tolérance de cinq minutes.
        self::assertCount(3, array_unique(array_column(array_column($received, 'headers'), 'webhook-timestamp')));
    }

    public function testTheWaitDoublesThenStaysAtTenSeconds(): void
    {
        $this->decide($this->openPayment(), 'pay');
        $waits = [];
        // Personne n'écoute : le premier démarrage, sans le service Paiement.
        for ($attempt = 1; $attempt <= 7; ++$attempt) {
            $this->send();
            $webhook = $this->webhooks()[0];
            self::assertSame($attempt, (int) $webhook['attempts']);
            self::assertNull($webhook['delivered_at']);
            $wait = (new \DateTimeImmutable($webhook['next_attempt_at'], new \DateTimeZone('UTC')))->getTimestamp() - Clock::get()->now()->getTimestamp();
            $waits[] = $wait;
            self::sleep($wait);
        }

        self::assertSame([1, 2, 4, 8, 10, 10, 10], $waits);
    }

    /** Ni une réponse lente, ni une connexion coupée, ni une redirection ne valent un accusé de réception. */
    #[TestWith(['hold'])]
    #[TestWith(['cut'])]
    #[TestWith(['302'])]
    #[TestWith(['404'])]
    public function testOnlyAQuickSuccessEndsTheRetries(string $answer): void
    {
        $this->receiver = new Receiver([$answer, '204']);
        $this->decide($this->openPayment(), 'pay');

        $start = microtime(true);
        $this->send();

        self::assertLessThan(3.9, microtime(true) - $start);
        self::assertNull($this->webhooks()[0]['delivered_at']);
        self::sleep(1);
        $this->send();
        self::assertNotNull($this->webhooks()[0]['delivered_at']);
        self::assertSame('POST /webhook/bank HTTP/1.1', $this->receiver->received()[1]['request']);
    }

    /** Un délai d'inactivité seul ne suffirait pas : la réponse goutte à goutte ne se tait jamais assez. */
    public function testAResponseThatNeverEndsIsCutShort(): void
    {
        $this->receiver = new Receiver(['drip']);
        $this->decide($this->openPayment(), 'pay');

        $start = microtime(true);
        $this->send();

        self::assertLessThan(4.5, microtime(true) - $start);
        self::assertNull($this->webhooks()[0]['delivered_at']);
    }

    public function testTheLatePaymentArrivesAfterTheDeadline(): void
    {
        $this->receiver = new Receiver(['204']);
        $id = $this->openPayment(expiresAt: '2026-12-29T11:15:00+00:00');
        $this->decide($id, 'late');
        self::assertSame(['reference' => self::ORDER, 'status' => 'late', 'paidCents' => 0, 'refundedCents' => 0], $this->payments()[0]);
        // Décidé : un autre bouton ne change plus rien.
        $this->decide($id, 'pay');

        self::mockTime('2026-12-29 11:15:04 UTC');
        $this->collect();
        self::assertSame('late', $this->payments()[0]['status']);
        self::assertSame([], $this->webhooks());

        self::mockTime('2026-12-29 11:15:05 UTC');
        $this->collect();
        $this->collect();
        self::assertSame(['reference' => self::ORDER, 'status' => 'paid', 'paidCents' => 4600, 'refundedCents' => 0], $this->payments()[0]);
        $this->send();

        self::assertSame('2026-12-29T11:15:05+00:00', self::parse($this->receiver->received()[0])->getPayload()['data']['paidAt']);
        self::assertCount(1, $this->webhooks());
    }

    /** Une ligne que la banque ne sait plus lire ne bloque pas les autres, et ne se répète pas au journal. */
    #[TestWith(["next_attempt_at = '10000-01-01 00:00:00'"])]
    #[TestWith(["data = 'pas du JSON'"])]
    public function testAnUnreadableWebhookDoesNotStopTheOthers(string $damage): void
    {
        $this->receiver = new Receiver(['204']);
        $this->decide($this->openPayment('pay-1'), 'pay');
        $this->decide($this->openPayment('pay-2'), 'pay');
        $broken = $this->webhooks()[0]['id'];
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE outgoing_webhook SET '.$damage.' WHERE id = ?', [$broken]);
        $this->client->disableReboot();
        $log = self::getContainer()->get(TestHandler::class);
        $log->clear();

        $this->send();
        $this->send();

        self::assertCount(1, $this->receiver->received());
        self::assertNotNull($this->webhooks()[1]['delivered_at']);
        $errors = array_values(array_filter($log->getRecords(), static fn (LogRecord $record): bool => $record->level->value >= 400));
        self::assertCount(1, $errors);
        self::assertSame($broken, $errors[0]->context['id']);
    }

    public function testAnUnreadableLatePaymentDoesNotStopTheOthers(): void
    {
        $broken = $this->openPayment('pay-1');
        $healthy = $this->openPayment('pay-2');
        $this->decide($broken, 'late');
        $this->decide($healthy, 'late');
        // Ce qu'une date limite de fin d'an 9999 donnait : une année à cinq chiffres, « passée » pour SQLite.
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE bank_payment SET collect_at = '10000-01-01 00:00:04' WHERE id = ?", [$broken]);
        $this->client->disableReboot();
        $log = self::getContainer()->get(TestHandler::class);
        $log->clear();
        self::mockTime('2026-12-29 11:20:00 UTC');

        $this->collect();
        $this->collect();

        self::assertSame('paid', $connection->fetchOne('SELECT status FROM bank_payment WHERE id = ?', [$healthy]));
        self::assertCount(1, $this->webhooks());
        self::assertCount(1, array_filter($log->getRecords(), static fn (LogRecord $record): bool => $record->level->value >= 400));
    }

    /** Sur « SIGTERM », l'envoi en cours se termine et est noté ; aucun autre ne commence. */
    public function testAStoppedWorkerStartsNoOtherSend(): void
    {
        self::mockTime(new \DateTimeImmutable('-1 minute'));
        $this->decide($this->openPayment('pay-1'), 'pay');
        $this->decide($this->openPayment('pay-2'), 'pay');
        $this->receiver = new Receiver(['hold', '204']);

        $worker = new Process([\PHP_BINARY, 'bin/console', 'app:bank:run', '--env=test'], \dirname(__DIR__), timeout: 60);
        $worker->start();
        $this->receiver->waitFor(1);
        $worker->signal(\SIGTERM);

        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        self::assertCount(1, $this->receiver->received());
        $attempts = array_column($this->webhooks(), 'attempts');
        sort($attempts);
        self::assertSame([0, 1], array_map(intval(...), $attempts));
    }

    /** Un worker tué pendant un envoi n'a rien noté : le webhook repart. */
    public function testAWorkerKilledWhileSendingSendsAgain(): void
    {
        // De vrais processus : leur heure est la vraie.
        self::mockTime(new \DateTimeImmutable('-1 minute'));
        $this->decide($this->openPayment(), 'pay');
        $this->receiver = new Receiver(['hold', '204']);

        $worker = new Process([\PHP_BINARY, 'bin/console', 'app:bank:run', '--env=test'], \dirname(__DIR__), timeout: 60);
        $worker->start();
        $this->receiver->waitFor(1);
        $worker->signal(\SIGKILL);
        $worker->wait();
        self::assertNull($this->webhooks()[0]['delivered_at']);

        $worker = new Process([\PHP_BINARY, 'bin/console', 'app:bank:run', '--env=test', '--time-limit=6'], \dirname(__DIR__), timeout: 60);
        $worker->mustRun();

        $received = $this->receiver->received();
        self::assertCount(2, $received);
        self::assertSame($received[0]['headers']['webhook-id'], $received[1]['headers']['webhook-id']);
        self::assertNotNull($this->webhooks()[0]['delivered_at']);
    }

    public function testOnePassOfTheWorkerCollectsThenSends(): void
    {
        $this->receiver = new Receiver(['204']);
        $this->decide($this->openPayment(), 'late');
        self::mockTime('2026-12-29 11:15:05 UTC');

        $worker = new CommandTester(new Application(self::$kernel ?? throw new \LogicException())->find('app:bank:run'));
        self::assertSame(0, $worker->execute(['--time-limit' => '1'], ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]));

        self::assertSame("Banque démarrée.\nBanque arrêtée.\n", $worker->getDisplay());
        self::assertSame('payment.paid', self::parse($this->receiver->received()[0])->getName());
        self::assertCount(1, $this->receiver->received());
    }

    public function testTheWorkerStopsCleanlyWhenAsked(): void
    {
        $worker = new Process([\PHP_BINARY, 'bin/console', 'app:bank:run', '--env=test', '-v'], \dirname(__DIR__), timeout: 30);
        $worker->start();
        $worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'démarrée'));
        $worker->signal(\SIGTERM);

        self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
        self::assertStringContainsString('arrêtée', $worker->getOutput());
    }

    public function testTheSecretReachesNoLog(): void
    {
        $this->receiver = new Receiver(['503', 'cut', '204']);
        $this->client->disableReboot();
        $log = self::getContainer()->get(TestHandler::class);
        $this->decide($this->openPayment(), 'pay');
        $log->clear();

        foreach ([0, 1, 2] as $wait) {
            self::sleep($wait);
            $this->send();
        }

        $written = implode("\n", array_map(static fn (LogRecord $record): string => $record->message.' '.json_encode($record->context, \JSON_PARTIAL_OUTPUT_ON_ERROR), $log->getRecords()));
        self::assertStringContainsString('Webhook', $written);
        self::assertStringNotContainsString('whsec_', $written);
        self::assertStringNotContainsString('secret-des-essais', $written);
        self::assertStringNotContainsString('jeton-des-essais', $written);
        // Un Paiement absent n'est pas une erreur de la banque.
        self::assertSame([], array_filter($log->getRecords(), static fn (LogRecord $record): bool => $record->level->value >= 300));
    }

    private function send(): void
    {
        self::getContainer()->get(SendDueWebhooks::class)();
    }

    private function collect(): void
    {
        self::getContainer()->get(\App\Bank::class)->collectLatePayments();
    }

    private static function sleep(int $seconds): void
    {
        Clock::get()->sleep($seconds);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return list<string>
     */
    private static function webhookHeaders(array $headers): array
    {
        $names = array_values(array_filter(array_keys($headers), static fn (string $name): bool => str_starts_with($name, 'webhook-')));
        sort($names);

        return $names;
    }

    /**
     * La vérification que fera Paiement, avec le même composant.
     *
     * @param array{headers: array<string, string>, body: string} $received
     */
    private static function parse(array $received): RemoteEvent
    {
        $server = ['CONTENT_TYPE' => $received['headers']['content-type']];
        foreach (self::webhookHeaders($received['headers']) as $name) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $received['headers'][$name];
        }
        $parser = new RequestParser(format: SignatureFormat::Standard, clock: Clock::get());

        $event = $parser->parse(Request::create('/webhook/bank', 'POST', server: $server, content: $received['body']), (string) $_SERVER['BANK_WEBHOOK_SECRET']);
        self::assertInstanceOf(RemoteEvent::class, $event);

        return $event;
    }
}
