<?php

namespace App\Tests\Contract;

use App\Application\Payments;
use App\Domain\PaymentStatus;
use Doctrine\ORM\TransactionRequiredException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrinePaymentsTest extends KernelTestCase
{
    use DoctrineAdapter;
    use PaymentsContract;

    /** Doctrine garde la première lecture en mémoire : un autre message a pu changer la ligne depuis. */
    public function testALockedPaymentIsReadAgain(): void
    {
        $status = $this->transaction()->run(function (): PaymentStatus {
            self::assertFalse($this->payments()->getOrStartForChange(self::ORDER)->isReserved());
            $this->changeElsewhere("UPDATE payment SET status = 'asked', cents = 1600, reserved = true, deadline = now()");

            return $this->payments()->getForChange(self::ORDER)->status();
        });

        self::assertSame(PaymentStatus::Asked, $status);
    }

    public function testAPaymentCannotBeLockedOutsideATransaction(): void
    {
        try {
            $this->payments()->getOrStartForChange(self::ORDER);
            self::fail('Transaction demandée.');
        } catch (TransactionRequiredException) {
            self::assertSame(0, $this->manager()->getConnection()->fetchOne('SELECT COUNT(*) FROM payment'));
        }
    }

    private function payments(): Payments
    {
        return $this->ports()->payments;
    }
}
