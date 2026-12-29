<?php

namespace App\Tests\Support\Race;

use Symfony\Component\Process\Process;

/**
 * Un cas d'usage dans son propre processus, avec sa propre connexion.
 */
final readonly class Worker
{
    private Process $process;

    /**
     * @param string $name   celui de sa connexion, tel que PostgreSQL le montre
     * @param string $action « amount », « reservation », « received », « expired » ou « webhook »
     */
    public function __construct(public string $name, string $action, string $orderId)
    {
        $this->process = new Process([\PHP_BINARY, __DIR__.'/work.php', $action, $orderId], env: ['APP_ENV' => 'test', 'PGAPPNAME' => $name], timeout: 30);
        $this->process->start();
    }

    public function finish(): void
    {
        if (0 !== $this->process->wait()) {
            throw new \RuntimeException($this->said());
        }
    }

    public function isRunning(): bool
    {
        return $this->process->isRunning();
    }

    public function said(): string
    {
        return $this->process->getOutput().$this->process->getErrorOutput();
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
