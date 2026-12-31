<?php

namespace App\Tests\Support\Race;

use Symfony\Component\Process\Process;

/**
 * Un vrai worker, dans son propre processus. Il traite les messages donnés, un essai chacun, puis s'arrête.
 */
final readonly class Worker
{
    private Process $process;

    /**
     * @param string                     $name   celui de sa connexion, tel que PostgreSQL le montre
     * @param list<array<string, mixed>> $orders le contenu de chaque « order.placed.v1 »
     */
    public function __construct(public string $name, array $orders)
    {
        $this->process = new Process(
            [\PHP_BINARY, __DIR__.'/work.php', json_encode($orders, \JSON_THROW_ON_ERROR)],
            env: ['APP_ENV' => 'test', 'PGAPPNAME' => $name],
            timeout: 30,
        );
        $this->process->start();
    }

    /**
     * @return string tout ce qu'il a dit, échecs de messages compris : eux ne l'arrêtent pas
     */
    public function finish(): string
    {
        if (0 !== $this->process->wait()) {
            throw new \RuntimeException($this->said());
        }

        return $this->said();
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
