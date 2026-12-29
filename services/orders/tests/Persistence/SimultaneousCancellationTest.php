<?php

namespace App\Tests\Persistence;

use App\Tests\Support\OrderState;
use App\Tests\Support\Ports;
use App\Tests\Support\Race\RaceTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;

#[SkipDatabaseRollback]
final class SimultaneousCancellationTest extends RaceTestCase
{
    /** Sans le verrou de ligne, les deux liraient « confirmée » et publieraient chacune son annulation. */
    public function testTwoSimultaneousCancellationsPublishOneEvent(): void
    {
        $ports = self::getContainer()->get(Ports::class);
        $order = ($ports->placeOrder)('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001', ['TASSE' => 1], 'lea@exemple.fr');
        $ports->followOrder->paid($order->id);
        $this->connection->executeStatement('DELETE FROM messenger_messages');

        $this->connection->beginTransaction();
        $this->connection->executeQuery('SELECT id FROM orders WHERE id = ? FOR UPDATE', [$order->id]);

        self::assertSame([$order->reference, $order->reference], $this->race('cancel', $order->reference));
        self::assertEquals(new OrderState(['cancelled'], ['order.cancelled.v1']), OrderState::read($this->connection));
    }
}
