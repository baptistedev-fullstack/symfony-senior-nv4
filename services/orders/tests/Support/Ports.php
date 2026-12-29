<?php

namespace App\Tests\Support;

use App\Application\CancelOrder;
use App\Application\FollowOrder;
use App\Application\OrderEvents;
use App\Application\Orders;
use App\Application\PlaceOrder;
use App\Application\Transaction;
use App\Application\ViewOrder;

/**
 * Les ports et les cas d'usage, tels que l'application les branche.
 */
final readonly class Ports
{
    public function __construct(
        public Transaction $transaction,
        public Orders $orders,
        public OrderEvents $events,
        public PlaceOrder $placeOrder,
        public CancelOrder $cancelOrder,
        public ViewOrder $viewOrder,
        public FollowOrder $followOrder,
    ) {
    }
}
