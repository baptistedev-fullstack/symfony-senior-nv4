<?php

namespace App\Application;

/**
 * Tout ou rien : ce que le travail écrit ou publie est gardé ensemble, et ses verrous tiennent jusqu'à la fin.
 */
interface Transaction
{
    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    public function run(callable $work): mixed;
}
