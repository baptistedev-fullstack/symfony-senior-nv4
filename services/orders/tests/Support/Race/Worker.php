<?php

namespace App\Tests\Support\Race;

use Symfony\Component\Process\Process;

/**
 * Un envoi de formulaire dans son propre processus, avec sa propre connexion.
 */
final readonly class Worker
{
    private Process $process;

    /**
     * @param string $name     celui de sa connexion, tel que PostgreSQL le montre
     * @param string $action   « place » ou « cancel »
     * @param string $argument l'identifiant du formulaire, ou la référence de la commande
     */
    public function __construct(public string $name, string $action, string $argument)
    {
        $this->process = new Process([\PHP_BINARY, __DIR__.'/work.php', $action, $argument], env: ['APP_ENV' => 'test', 'PGAPPNAME' => $name], timeout: 30);
        $this->process->start();
    }

    /**
     * @return string la référence de la commande obtenue
     */
    public function finish(): string
    {
        if (0 !== $this->process->wait()) {
            throw new \RuntimeException($this->said());
        }

        return $this->process->getOutput();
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
