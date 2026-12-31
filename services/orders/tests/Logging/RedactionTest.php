<?php

namespace App\Tests\Logging;

use App\Infrastructure\Logging\RedactPersonalData;
use App\Tests\Support\Ports;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * La référence d'une commande donne accès à la commande, et l'email désigne une personne : ils ne vont dans aucun journal.
 * Doctrine sait écrire chaque requête avec ses valeurs, Symfony écrit l'adresse demandée, et PostgreSQL recopie dans ses
 * erreurs la ligne refusée.
 */
final class RedactionTest extends WebTestCase
{
    use ReceivesEvents;

    public function testNeitherEmailNorReferenceReachesTheLogs(): void
    {
        $log = self::bootKernel()->getLogDir().'/test.log';
        file_put_contents($log, '');
        // En test, rien n'est écrit avant une erreur : la première vide le tampon, et tout s'écrit ensuite au fil de l'eau.
        $logger = self::getContainer()->get('logger');
        $logger->error('Début de l’essai.');

        $order = self::getContainer()->get(Ports::class)->placeOrder->__invoke('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001', ['TASSE' => 2], 'camille.secret@exemple.fr');
        $relay = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find('messenger:consume'));
        self::assertSame(0, $relay->execute(['receivers' => ['outbox'], '--limit' => 2, '--time-limit' => 5, '--no-reset' => true], ['verbosity' => OutputInterface::VERBOSITY_DEBUG]), $relay->getDisplay());
        self::receive('payment.succeeded.v1', ['orderId' => $order->id, 'amountCents' => 1600]);
        $logger->error('Fin de l’essai.');

        $written = (string) file_get_contents($log);
        self::assertStringContainsString('Fin de l’essai.', $written);
        self::assertStringContainsString('OrderContact', $written);
        foreach (['camille.secret', $order->reference] as $secret) {
            self::assertStringNotContainsString($secret, $written);
            self::assertStringNotContainsString($secret, $relay->getDisplay());
        }
    }

    public function testNeitherEmailNorReferenceReachesTheLogsOfThePages(): void
    {
        $client = self::createClient();
        $address = self::orderByThePages($client);
        $reference = basename($address);
        $client->disableReboot();
        $log = self::getContainer()->get(TestHandler::class);
        $log->clear();

        $client->request('GET', $address);
        self::getContainer()->get(Ports::class)->followOrder->paid(self::getContainer()->get(Ports::class)->viewOrder->__invoke($reference)->id);
        $client->request('GET', $address);
        $client->submitForm('Annuler');
        $client->request('GET', '/commande/C-2222222222222222');
        $client->request('GET', '/?retour='.rawurlencode('http://localhost'.$address).'&email=camille.secret%40exemple.fr');

        $written = self::written($log);
        self::assertStringContainsString('app_order', $written);
        self::assertStringContainsString('app_order_cancel', $written);
        self::assertStringNotContainsString($reference, $written);
        self::assertStringNotContainsString('C-2222222222222222', $written);
        self::assertStringNotContainsString('camille.secret', $written);
    }

    /**
     * Symfony décode l'adresse avant de chercher la route : ces écritures ouvrent la commande, sauf la dernière.
     *
     * @return iterable<string, array{\Closure(string): string, int}>
     */
    public static function encodedAddresses(): iterable
    {
        $encode = static fn (string $text): string => '%'.implode('%', str_split(bin2hex($text), 2));
        yield 'le tiret' => [static fn (string $reference): string => '/commande/C%2D'.substr($reference, 2), 200];
        yield 'toute la référence' => [static fn (string $reference): string => '/commande/'.$encode($reference), 200];
        yield 'le mot « commande » aussi' => [static fn (string $reference): string => '/%63ommande/'.$encode($reference), 200];
        yield 'encodée deux fois' => [static fn (string $reference): string => '/%2563ommande/'.str_replace('%', '%25', $encode($reference)), 404];
    }

    /**
     * @param \Closure(string): string $write
     */
    #[DataProvider('encodedAddresses')]
    public function testAnEncodedReferenceIsNeverLoggedEither(\Closure $write, int $status): void
    {
        $client = self::createClient();
        $reference = basename(self::orderByThePages($client));
        $client->disableReboot();
        $log = self::getContainer()->get(TestHandler::class);
        $log->clear();

        $address = $write($reference);
        $client->request('GET', $address);
        self::assertResponseStatusCodeSame($status);

        $written = self::written($log);
        self::assertNotSame('', $written);
        self::assertStringNotContainsString(substr($reference, 2), rawurldecode(rawurldecode($written)));
        self::assertStringNotContainsString(substr($address, -20), $written);
    }

    /**
     * PostgreSQL recopie la ligne refusée : ici la commande, avec sa référence, ou l'outbox, avec l'email.
     */
    #[TestWith(['orders', 'total_cents < 0'])]
    #[TestWith(['messenger_messages', "queue_name <> 'outbox'"])]
    public function testARefusedRowShowsNeitherEmailNorReferenceInTheLogs(string $table, string $check): void
    {
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement("ALTER TABLE $table ADD CONSTRAINT refus_essai CHECK ($check) NOT VALID");
        $client->disableReboot();
        $client->request('GET', '/');
        $log = self::getContainer()->get(TestHandler::class);
        $log->clear();

        $client->submitForm('Commander', ['quantities[TASSE]' => '1', 'email' => 'camille.secret@exemple.fr']);
        self::assertResponseStatusCodeSame(500);

        $written = self::written($log);
        self::assertStringContainsString('refus_essai', $written);
        self::assertStringNotContainsString('camille', $written);
        self::assertDoesNotMatchRegularExpression('/C-[0-9A-Z]{6}/', $written);
    }

    #[TestWith(['Envoi à camille.secret@exemple.fr refusé', 'Envoi à (email) refusé'])]
    #[TestWith(['GET /commande/C%2D23456789ABCDEFGH', 'GET /commande/…'])]
    #[TestWith(['Référence C-23456789ABCDEFGH inconnue', 'Référence C-… inconnue'])]
    #[TestWith(["violates check constraint\nDETAIL:  Failing row contains (camille.sec, C-2345).", "violates check constraint\nDETAIL: …"])]
    #[TestWith(['Rien à masquer : 100 %25 sûr', 'Rien à masquer : 100 %25 sûr'])]
    public function testWhatIsMasked(string $message, string $expected): void
    {
        $record = new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, $message);

        self::assertSame($expected, (new RedactPersonalData())($record)->message);
    }

    /** Tous les caractères que la page accepte avant l'arobase. */
    #[TestWith(["o'brien@exemple.fr"])]
    #[TestWith(['a!#$%&\'*+-/=?^_`{|}~.b@exemple.fr'])]
    #[TestWith(['léa@exemple.fr'])]
    #[TestWith(['camille@[192.168.0.1]'])]
    public function testTheWholeEmailIsMasked(string $email): void
    {
        self::assertSame('Envoi à (email) refusé', self::masked("Envoi à $email refusé"));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function tooMuch(): iterable
    {
        yield 'encodé sans fin' => ['/%'.str_repeat('25', 400_000)];
        yield 'encodé six fois' => ['camille.secret%25252525252540exemple.fr'];
        yield 'un seul mot démesuré' => ['camille.secret@exemple'.str_repeat('.fr', 100_000)];
    }

    /** Ce qui ne se masque pas à coup sûr disparaît, et vite : le décodage sans borne prenait 45 s. */
    #[DataProvider('tooMuch')]
    public function testWhatCannotBeMaskedDisappears(string $text): void
    {
        $start = microtime(true);

        self::assertSame('(masqué)', self::masked($text));
        self::assertLessThan(1, microtime(true) - $start);
    }

    /**
     * La coupure peut tomber au milieu d'un email ou d'une référence : le mot coupé est ôté en entier.
     */
    #[TestWith(['camille.secret@exemple.fr', 4])]
    #[TestWith(['camille.secret@exemple.fr', 17])]
    #[TestWith(['C-23456789ABCDEFGH', 4])]
    #[TestWith(['C-23456789ABCDEFGH', 12])]
    #[TestWith(['camille.secret%40exemple.fr', 17])]
    public function testACutNeverLeavesHalfASecret(string $secret, int $kept): void
    {
        $start = str_repeat('mot ', 2048);
        $masked = self::masked(substr($start, 0, 8192 - $kept - 1).' '.$secret.' suite');

        self::assertStringEndsWith('(coupé)', $masked);
        self::assertStringNotContainsString(substr($secret, 0, 4), $masked);
        self::assertLessThan(8300, \strlen($masked));
    }

    public function testBytesThatAreNotUtf8DoNotStopTheMasks(): void
    {
        self::assertStringNotContainsString('camille', self::masked("\xff Envoi à camille\xfe.secret@exemple.fr refusé"));
    }

    /** preg_replace() rend null quand PCRE abandonne : le texte d'origine ne doit pas ressortir. */
    public function testATextThatPcreGivesUpOnDisappears(): void
    {
        $jit = (string) \ini_get('pcre.jit');
        $limit = (string) \ini_get('pcre.backtrack_limit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');
        try {
            $masked = self::masked('Envoi à camille.secret@exemple.fr refusé');
        } finally {
            ini_set('pcre.jit', $jit);
            ini_set('pcre.backtrack_limit', $limit);
        }

        self::assertSame('(masqué)', $masked);
    }

    private static function masked(string $message): string
    {
        return (new RedactPersonalData())(new LogRecord(new \DateTimeImmutable(), 'app', Level::Error, $message))->message;
    }

    /** L'adresse d'une commande passée par le formulaire. */
    private static function orderByThePages(KernelBrowser $client): string
    {
        $client->request('GET', '/');
        $client->submitForm('Commander', ['quantities[TASSE]' => '2', 'email' => 'camille.secret@exemple.fr']);
        self::assertResponseStatusCodeSame(303);

        return (string) $client->getResponse()->headers->get('Location');
    }

    private static function written(TestHandler $log): string
    {
        return implode("\n", array_map(static fn (LogRecord $record): string => $record->message.' '.json_encode($record->context, \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_UNESCAPED_SLASHES), $log->getRecords()));
    }
}
