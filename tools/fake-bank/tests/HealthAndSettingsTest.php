<?php

namespace App\Tests;

use App\Command\CheckSettingsCommand;
use App\Controller\HealthController;
use App\Tests\Support\BankWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Process\Process;

final class HealthAndSettingsTest extends BankWebTestCase
{
    public function testTheBankIsAliveAndReady(): void
    {
        foreach (['/sante/vivant', '/sante/pret'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
        }
    }

    public function testWithoutItsDatabaseTheBankIsAliveButNotReady(): void
    {
        $connection = $this->createMock(Connection::class);
        // Un second essai, sur une connexion neuve : une base seulement redémarrée ne fait pas échouer le contrôle.
        $connection->expects(self::exactly(2))->method('fetchOne')->willThrowException(new \RuntimeException('base illisible'));
        $connection->expects(self::once())->method('close');
        $health = new HealthController($connection);

        self::assertSame(200, $health->alive()->getStatusCode());
        $ready = $health->ready();
        self::assertSame(503, $ready->getStatusCode());
        self::assertSame('', $ready->getContent());
    }

    public function testAllTheWrongSettingsAreNamedAtOnceWithoutTheSecret(): void
    {
        $output = new BufferedOutput();
        $check = new CheckSettingsCommand('', 'whsec_Y291cnQ=', '', 'bank:8080', 'javascript:alert(1)', 'ftp://payment/');

        self::assertSame(1, $check(new SymfonyStyle(new ArrayInput([]), $output)));
        $text = $output->fetch();
        foreach (['BANK_API_TOKEN', 'BANK_WEBHOOK_SECRET', 'BANK_PUBLIC_URL', 'BANK_INTERNAL_URL', 'SHOP_PUBLIC_URL', 'PAYMENT_WEBHOOK_URL'] as $name) {
            self::assertStringContainsString($name, $text);
        }
        self::assertStringNotContainsString('Y291cnQ=', $text);
    }

    public function testTheSettingsOfTheTestsAreAccepted(): void
    {
        $check = self::check([]);

        self::assertSame(0, $check->getExitCode(), $check->getOutput().$check->getErrorOutput());
    }

    #[TestWith(['BANK_API_TOKEN', ''])]
    #[TestWith(['BANK_WEBHOOK_SECRET', ''])]
    #[TestWith(['BANK_WEBHOOK_SECRET', 'un-secret-sans-prefixe'])]
    #[TestWith(['BANK_WEBHOOK_SECRET', 'whsec_pas*du*base64'])]
    #[TestWith(['BANK_WEBHOOK_SECRET', 'whsec_Y291cnQ='])]
    #[TestWith(['BANK_PUBLIC_URL', ''])]
    #[TestWith(['BANK_INTERNAL_URL', 'bank:8080'])]
    #[TestWith(['SHOP_PUBLIC_URL', 'javascript:alert(1)'])]
    #[TestWith(['PAYMENT_WEBHOOK_URL', 'ftp://payment/'])]
    public function testAMissingOrWrongSettingStopsTheStart(string $name, string $value): void
    {
        $check = self::check([$name => $value]);

        self::assertSame(1, $check->getExitCode(), $check->getOutput().$check->getErrorOutput());
        self::assertStringContainsString($name, $check->getOutput().$check->getErrorOutput());
        if ('' !== $value && str_contains($name, 'SECRET')) {
            self::assertStringNotContainsString($value, $check->getOutput().$check->getErrorOutput());
        }
    }

    /**
     * @param array<string, string> $settings
     */
    private static function check(array $settings): Process
    {
        $process = new Process([\PHP_BINARY, 'bin/console', 'app:bank:check', '--env=test'], \dirname(__DIR__), $settings, timeout: 30);
        $process->run();

        return $process;
    }
}
