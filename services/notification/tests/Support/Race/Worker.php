<?php

namespace App\Tests\Support\Race;

use Symfony\Component\Process\Process;

/**
 * Un vrai worker, dans son propre processus. Il traite un événement, envoie au serveur donné, puis s'arrête.
 */
final readonly class Worker
{
    public Process $process;

    /**
     * @param string                              $name  celui de sa connexion, tel que PostgreSQL le montre
     * @param array{string, array<string, mixed>} $event le type et le corps
     */
    public function __construct(public string $name, array $event, string $messageId, string $mailerDsn)
    {
        $this->process = new Process(
            [\PHP_BINARY, __DIR__.'/work.php', $event[0], json_encode($event[1], \JSON_THROW_ON_ERROR), $messageId],
            env: ['APP_ENV' => 'test', 'PGAPPNAME' => $name, 'MAILER_DSN' => $mailerDsn],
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

    public function said(): string
    {
        return $this->process->getOutput().$this->process->getErrorOutput();
    }
}
