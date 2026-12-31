<?php

namespace App\Application;

interface StockEvents
{
    /** À appeler dans la transaction qui enregistre le changement. */
    public function publish(object ...$events): void;
}
