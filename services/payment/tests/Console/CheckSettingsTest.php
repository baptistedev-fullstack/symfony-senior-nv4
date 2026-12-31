<?php

namespace App\Tests\Console;

use App\Infrastructure\Console\CheckSettingsCommand;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

final class CheckSettingsTest extends TestCase
{
    private const GOOD = ['PT15M', 'http://bank:8080', 'https://banque.example', 'jeton', 'whsec_MDEyMzQ1Njc4OTAxMjM0NTY3ODkwMTIz'];

    /** @return iterable<string, array{int, string, string}> le réglage changé, sa valeur, et celui que l'erreur nomme */
    public static function wrongSettings(): iterable
    {
        yield 'délai' => [0, 'PT15H', 'PAYMENT_DELAY'];
        yield 'API sans protocole' => [1, 'bank:8080', 'BANK_INTERNAL_URL'];
        yield 'API vide' => [1, '', 'BANK_INTERNAL_URL'];
        yield 'page avec un autre protocole' => [2, 'ftp://banque.example', 'BANK_PUBLIC_URL'];
        yield 'page sans hôte' => [2, 'http:/banque', 'BANK_PUBLIC_URL'];
        yield 'jeton vide' => [3, '', 'BANK_API_TOKEN'];
        yield 'jeton avec un saut de ligne' => [3, "Xsecret\n", 'BANK_API_TOKEN'];
        yield 'jeton avec un espace' => [3, 'Xsecret Xsecret', 'BANK_API_TOKEN'];
        yield 'secret vide' => [4, '', 'BANK_WEBHOOK_SECRET'];
        yield 'secret sans préfixe' => [4, substr(self::GOOD[4], 6), 'BANK_WEBHOOK_SECRET'];
        yield 'secret qui n’est pas en base64' => [4, 'whsec_Xsecret!Xsecret!Xsecret!Xsecret!Xsecret!', 'BANK_WEBHOOK_SECRET'];
        yield 'secret de 23 octets' => [4, 'whsec_'.base64_encode(str_repeat('a', 23)), 'BANK_WEBHOOK_SECRET'];
    }

    #[DataProvider('wrongSettings')]
    public function testAWrongSettingStopsTheStartAndIsNamed(int $changed, string $value, string $name): void
    {
        [$exitCode, $output] = self::check(array_replace(self::GOOD, [$changed => $value]));

        self::assertSame(1, $exitCode);
        // Ce réglage, et lui seul.
        preg_match_all('/(?:PAYMENT|BANK)_[A-Z_]+/', $output, $named);
        self::assertSame([$name], $named[0]);
        // Un secret n'est jamais affiché, même faux.
        self::assertStringNotContainsString('Xsecret', $output);
        self::assertStringNotContainsString('YWFh', $output);
    }

    public function testGoodSettingsAreAccepted(): void
    {
        self::assertSame([0, ''], self::check(self::GOOD));
    }

    /**
     * @param array<int, string> $settings
     *
     * @return array{int, string}
     */
    private static function check(array $settings): array
    {
        $output = new BufferedOutput();

        return [(new CheckSettingsCommand(...$settings))(new SymfonyStyle(new ArrayInput([]), $output)), $output->fetch()];
    }
}
