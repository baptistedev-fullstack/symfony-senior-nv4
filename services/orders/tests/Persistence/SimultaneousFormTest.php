<?php

namespace App\Tests\Persistence;

use App\Tests\Support\Ports;
use App\Tests\Support\Race\RaceTestCase;
use DAMA\DoctrineTestBundle\PHPUnit\SkipDatabaseRollback;

#[SkipDatabaseRollback]
final class SimultaneousFormTest extends RaceTestCase
{
    private const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';

    public function testTwoSimultaneousSendsOfOneFormGiveOneOrder(): void
    {
        $this->connection->beginTransaction();
        // Le verrou d'ofForm, pris avant eux.
        self::getContainer()->get(Ports::class)->orders->ofForm(self::FORM);

        [$first, $second] = $this->race('place', self::FORM);

        self::assertSame($first, $second);
        self::assertSame([$first], $this->connection->fetchFirstColumn('SELECT reference FROM orders'));
        // Une commande passée et un contact, pas deux de chaque.
        self::assertSame(2, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'outbox'"));
    }
}
