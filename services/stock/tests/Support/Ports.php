<?php

namespace App\Tests\Support;

use App\Application\ReceiveStock;
use App\Application\Reservations;
use App\Application\StockItems;
use App\Application\Transaction;

/**
 * Les ports et les cas d'usage, tels que l'application les branche.
 */
final readonly class Ports
{
    public function __construct(
        public Transaction $transaction,
        public StockItems $stockItems,
        public Reservations $reservations,
        public ReceiveStock $receiveStock,
    ) {
    }
}
