<?php

namespace App\Tests\Contract;

use App\Application\Orders;
use App\Domain\OrderStatus;
use Doctrine\ORM\TransactionRequiredException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineOrdersTest extends KernelTestCase
{
    use DoctrineAdapter;
    use OrdersContract;

    public function testALockedOrderIsReadAgain(): void
    {
        $orders = $this->orders();
        $this->transaction()->run(static fn () => $orders->add(self::order()));

        $order = $this->transaction()->run(function () use ($orders) {
            self::assertSame(OrderStatus::Checking, $orders->byReference('C-0001')?->status());
            $this->changeElsewhere("UPDATE orders SET status = 'confirmed'");

            return $orders->getForChange(self::ID);
        });

        self::assertSame(OrderStatus::Confirmed, $order?->status());
    }

    /** Hors transaction, PostgreSQL rendrait le verrou du formulaire aussitôt, sans rien dire. */
    public function testAFormCannotBeLockedOutsideATransaction(): void
    {
        $this->expectException(TransactionRequiredException::class);
        $this->orders()->ofForm(self::FORM);
    }

    private function orders(): Orders
    {
        return $this->ports()->orders;
    }
}
