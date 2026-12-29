<?php

namespace App\Tests;

use App\Tests\Support\BankWebTestCase;
use PHPUnit\Framework\Attributes\TestWith;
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
