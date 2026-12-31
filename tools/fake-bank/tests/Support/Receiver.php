<?php

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Un vrai serveur, dans son processus, à l'adresse PAYMENT_WEBHOOK_URL des essais : les délais, les coupures et les
 * redirections sont ceux d'un vrai client HTTP.
 */
final class Receiver
{
    private Process $process;
    private string $log;

    /**
     * @param list<string> $answers
     */
    public function __construct(array $answers)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'webhooks');
        $this->process = new Process([\PHP_BINARY, __DIR__.'/fake-payment.php', '8099', $this->log, ...$answers], timeout: 60);
        $this->process->start();
        if (!$this->process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'prêt'))) {
            throw new \RuntimeException('Le faux Paiement n’a pas démarré. '.$this->process->getErrorOutput());
        }
    }

    /**
     * @return list<array{request: string, headers: array<string, string>, body: string}>
     */
    public function received(): array
    {
        /** @var list<array{request: string, headers: array<string, string>, body: string}> $received */
        $received = array_map(
            static fn (string $line): mixed => json_decode($line, true, flags: \JSON_THROW_ON_ERROR),
            file($this->log, \FILE_IGNORE_NEW_LINES) ?: [],
        );

        return $received;
    }

    /** Attend que ce nombre de requêtes soit arrivé. */
    public function waitFor(int $count): void
    {
        $deadline = microtime(true) + 10;
        while (\count($this->received()) < $count) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException('Rien reçu.');
            }
            usleep(10_000);
        }
    }

    public function stop(): void
    {
        $this->process->stop(0);
        @unlink($this->log);
    }
}
