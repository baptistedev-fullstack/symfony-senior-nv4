<?php

namespace App\Tests\Messaging;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Un vrai worker, sans aucun message à traiter : un mauvais délai doit l'arrêter avant le premier.
 */
final class DelayAtStartTest extends TestCase
{
    #[TestWith(['quinze'])]
    #[TestWith(['PT0S'])]
    #[TestWith(['-PT15M'])]
    #[TestWith([''])]
    #[TestWith(['PT15H'])]
    public function testAWorkerRefusesToStartWithABadDelay(string $delay): void
    {
        $worker = $this->start($delay);

        self::assertNotSame(0, $worker->getExitCode());
        // La console coupe les longues lignes.
        $said = (string) preg_replace('/\s+/', ' ', $worker->getOutput().$worker->getErrorOutput());
        self::assertStringContainsString((string) preg_replace('/\s+/', ' ', "PAYMENT_DELAY vaut « $delay » : il faut une durée ISO 8601 d'une seconde à une heure"), $said);
    }

    /** Le même, avec un bon délai : les échecs ci-dessus ne viennent donc que de lui. */
    public function testAWorkerStartsWithAGoodDelay(): void
    {
        $worker = $this->start('PT10S');

        self::assertSame(0, $worker->getExitCode(), $worker->getOutput().$worker->getErrorOutput());
    }

    /** « payment-migrate » lance ce contrôle avant tout : ni le relais, ni les workers ne démarrent alors, ni ne bouclent. */
    #[TestWith(['PT15H', 1])]
    #[TestWith(['quinze', 1])]
    #[TestWith(['PT10S', 0])]
    public function testTheSettingsAreCheckedBeforeTheServiceStarts(string $delay, int $exitCode): void
    {
        $check = $this->console($delay, 'app:payment:check');

        self::assertSame($exitCode, $check->getExitCode(), $check->getOutput().$check->getErrorOutput());
        self::assertSame(1 === $exitCode, str_contains($check->getOutput(), "PAYMENT_DELAY vaut « $delay »"));
    }

    private function start(string $delay): Process
    {
        return $this->console($delay, 'messenger:consume', 'incoming', '--time-limit=1');
    }

    private function console(string $delay, string ...$command): Process
    {
        $process = new Process([\PHP_BINARY, 'bin/console', ...$command], \dirname(__DIR__, 2), ['APP_ENV' => 'test', 'PAYMENT_DELAY' => $delay], timeout: 30);
        $process->run();

        return $process;
    }
}
