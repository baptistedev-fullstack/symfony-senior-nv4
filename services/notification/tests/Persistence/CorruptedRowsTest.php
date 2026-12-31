<?php

namespace App\Tests\Persistence;

use App\Domain\CorruptedCustomer;
use App\Infrastructure\Persistence\DoctrineCustomers;
use App\Tests\Support\Events;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class CorruptedRowsTest extends KernelTestCase
{
    #[TestWith(['{"inconnu":{"sent":false}}'], 'genre inconnu')]
    #[TestWith(['{"cancelled":{}}'], 'envoi non dit')]
    #[TestWith(['{"confirmed":{"sent":false}}'], 'montant absent')]
    #[TestWith(['{"confirmed":{"cents":0,"sent":false}}'], 'montant nul')]
    #[TestWith(['{"refused":{"reason":"caprice","sent":false}}'], 'raison inconnue')]
    #[TestWith(['{"cancelled":{"sent":true}}'], 'envoyé sans adresse')]
    public function testACorruptedRowIsRefused(string $facts): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("INSERT INTO customer (order_id, received_at, forgotten, facts) VALUES (?, '2026-12-28', false, ?)", [Events::ORDER, $facts]);

        $this->expectException(CorruptedCustomer::class);

        self::getContainer()->get(DoctrineCustomers::class)->change(Events::ORDER, static fn () => null);
    }
}
