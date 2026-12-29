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
    public function testAWorkerRefusesToStartWithABadDelay(string $delay): void
    {
        $worker = $this->start($delay);

        self::assertNotSame(0, $worker->getExitCode());
        // La console coupe les longues lignes.
        $said = (string) preg_replace('/\s+/', ' ', $worker->getOutput().$worker->getErrorOutput());
        self::assertStringContainsString((string) preg_replace('/\s+/', ' ', "PAYMENT_DELAY vaut « $delay » : il faut une durée ISO 8601 positive"), $said);
    }

    /** Le même, avec un bon délai : les échecs ci-dessus ne viennent donc que de lui. */
    public function testAWorkerStartsWithAGoodDelay(): void
    {
        $worker = $this->start('PT10S');

        self::assertSame(0, $worker->getExitCode(), $worker->getOutput().$worker->getErrorOutput());
    }

    private function start(string $delay): Process
    {
        $worker = new Process([\PHP_BINARY, 'bin/console', 'messenger:consume', 'incoming', '--time-limit=1'], \dirname(__DIR__, 2), ['APP_ENV' => 'test', 'PAYMENT_DELAY' => $delay], timeout: 30);
        $worker->run();

        return $worker;
    }
}
