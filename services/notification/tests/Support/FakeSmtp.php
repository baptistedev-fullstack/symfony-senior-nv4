<?php

namespace App\Tests\Support;

use Symfony\Component\Process\Process;

/**
 * Lance fake-smtp.php, et lit les emails qu'il a reçus.
 */
final class FakeSmtp
{
    private readonly Process $process;
    private readonly string $log;

    public function __construct(private readonly int $port, string ...$behaviours)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'courrier');
        $this->process = new Process([\PHP_BINARY, __DIR__.'/fake-smtp.php', (string) $port, $this->log, ...$behaviours], timeout: 90);
        $this->process->start();
        if (!$this->process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'prêt'))) {
            throw new \RuntimeException('Le faux serveur de mail ne démarre pas : '.$this->process->getErrorOutput());
        }
    }

    public function dsn(int $timeout = 5): string
    {
        return "smtp://127.0.0.1:{$this->port}?timeout=$timeout";
    }

    /** @return list<array{to: list<string>, data: string}> */
    public function received(): array
    {
        $emails = [];
        foreach (file($this->log) ?: [] as $line) {
            /** @var array{to: list<string>, data: string} $email */
            $email = json_decode($line, true, flags: \JSON_THROW_ON_ERROR);
            $emails[] = $email;
        }

        return $emails;
    }

    /** @return list<string> */
    public function messageIds(): array
    {
        return array_map(static fn (array $email): string => preg_match('/^Message-ID: (.+?)\r$/mi', $email['data'], $found) ? $found[1] : '', $this->received());
    }

    public function stop(): void
    {
        $this->process->stop(0);
        @unlink($this->log);
    }
}
