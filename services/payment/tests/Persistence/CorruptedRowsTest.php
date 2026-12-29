<?php

namespace App\Tests\Persistence;

use App\Domain\CorruptedPayment;
use App\Domain\FailureReason;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La base n'est pas crue sur parole : relire repasse par les invariants du métier. Tous les cas sont dans PaymentTest.
 */
final class CorruptedRowsTest extends KernelTestCase
{
    use ReceivesEvents;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    protected function setUp(): void
    {
        self::asked(self::ORDER);
        // Tout se relit : la suite n'échoue donc qu'à cause de la ligne abîmée.
        self::ports()->read(self::ORDER);
    }

    #[TestWith(['cents = 0'])]
    #[TestWith(['reserved = false'])]
    #[TestWith(['deadline = null'])]
    #[TestWith(["bank_id = 'banque-1'"])]
    #[TestWith(["status = 'paid'"])]
    #[TestWith(["status = 'failed'"])]
    #[TestWith(["reason = 'declined'"])]
    #[TestWith(["refund = 'due'"])]
    public function testACorruptedRowIsRefusedWhenRead(string $changes): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE payment SET $changes");

        $this->expectException(CorruptedPayment::class);
        self::ports()->read(self::ORDER);
    }

    /** Un échec cohérent se relit : les lignes refusées ci-dessus n'échouent donc que par leurs défauts. */
    public function testACoherentFailureIsRead(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE payment SET status = 'failed', reason = 'unreachable'");

        self::assertSame(FailureReason::Unreachable, self::ports()->read(self::ORDER)->reason());
    }
}
