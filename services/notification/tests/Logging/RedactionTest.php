<?php

namespace App\Tests\Logging;

use App\Infrastructure\Logging\RedactPersonalData;
use App\Tests\Support\Events;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La référence d'une commande donne accès à la commande, et l'email désigne une personne : ils ne vont dans aucun journal.
 * Un serveur de mail cite l'adresse dans ses refus, et PostgreSQL recopie dans ses erreurs la ligne refusée.
 */
final class RedactionTest extends KernelTestCase
{
    use ReceivesEvents;

    public function testNoAddressInTheLogs(): void
    {
        $log = self::bootKernel()->getLogDir().'/test.log';
        file_put_contents($log, '');
        // En test, rien n'est écrit avant une erreur : la première vide le tampon, et tout s'écrit ensuite au fil de l'eau.
        $logger = self::getContainer()->get('logger');
        $logger->error('Début de l’essai.');

        self::receive(...Events::contact());
        self::receive(...Events::confirmed());
        self::mail()->failures = 6;
        self::receive(...Events::cancelled());
        // Une ligne refusée par la base, que PostgreSQL recopierait.
        self::getContainer()->get(Connection::class)->executeStatement('ALTER TABLE customer ADD CONSTRAINT refus_essai CHECK (email IS NULL) NOT VALID');
        self::receive(...Events::contact(orderId: '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16'));
        // Une adresse refusée par les règles.
        self::receive(...Events::contact('camille.secret@@exemple.fr', '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b17'));
        $logger->error('Fin de l’essai.');

        $written = (string) file_get_contents($log);
        foreach (['Fin de l’essai.', 'OrderContact', 'MailNotSent', 'refus_essai'] as $expected) {
            self::assertStringContainsString($expected, $written);
        }
        foreach (['camille', Events::REFERENCE] as $secret) {
            self::assertStringNotContainsString($secret, $written);
        }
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
}
