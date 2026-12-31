<?php

namespace App\Tests;

use App\Logging\RedactPersonalData;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * Le masquage recopié de Commande, avec ses essais : borné, et sans rien écrire de ce qu'il ne sait pas masquer.
 */
final class RedactionTest extends TestCase
{
    #[TestWith(['Envoi à camille.secret@exemple.fr refusé', 'Envoi à (email) refusé'])]
    #[TestWith(['GET /commande/C%2D23456789ABCDEFGH', 'GET /commande/…'])]
    #[TestWith(['Référence C-23456789ABCDEFGH inconnue', 'Référence C-… inconnue'])]
    #[TestWith(["violates check constraint\nDETAIL:  Failing row contains (camille.sec, C-2345).", "violates check constraint\nDETAIL: …"])]
    #[TestWith(['Rien à masquer : 100 %25 sûr', 'Rien à masquer : 100 %25 sûr'])]
    #[TestWith(['GET /payer/1?retour=http%3A%2F%2Fboutique%2Fcommande%2FC-23456789ABCDEFGH', 'GET /payer/1?retour=…'])]
    #[TestWith(['retour[]=https://ailleurs.example/?secret=abc', 'retour=…'])]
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
