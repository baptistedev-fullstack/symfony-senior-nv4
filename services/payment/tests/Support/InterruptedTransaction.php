<?php

namespace App\Tests\Support;

use App\Application\Transaction;

/**
 * Une panne au pire moment : le cas d'usage a tout écrit et tout envoyé.
 */
final class InterruptedTransaction implements Transaction
{
    public int $failuresLeft = 0;

    /** La panne ; une erreur ordinaire si rien n'est donné. */
    public ?\Throwable $failure = null;

    /** Faux : juste avant la fin de sa transaction. Vrai : juste après, dans le handler. */
    public bool $afterItsEnd = false;

    public ?PaymentState $stateAtFailure = null;

    /**
     * @param \Closure(): PaymentState $readState
     */
    public function __construct(
        private readonly Transaction $inner,
        private readonly \Closure $readState,
    ) {
    }

    public function run(callable $work): mixed
    {
        if (0 === $this->failuresLeft) {
            return $this->inner->run($work);
        }

        --$this->failuresLeft;
        if ($this->afterItsEnd) {
            $this->inner->run($work);
            $this->fail();
        }

        return $this->inner->run(function () use ($work): never {
            $work();
            $this->fail();
        });
    }

    private function fail(): never
    {
        $this->stateAtFailure = ($this->readState)();

        throw $this->failure ?? new \RuntimeException('Panne après l’envoi.');
    }
}
