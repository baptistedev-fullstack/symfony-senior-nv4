<?php

namespace App\Tests\Persistence;

use App\Domain\Reservation;
use App\Domain\StockItem;
use App\Tests\Support\Ports;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La base n'est pas crue sur parole : relire repasse par les invariants du métier.
 */
final class CorruptedRowsTest extends KernelTestCase
{
    private const ORDER = '0192f000-0000-7000-8000-000000000001';

    private Ports $ports;

    protected function setUp(): void
    {
        $this->ports = self::getContainer()->get(Ports::class);
        $this->ports->transaction->run($this->fillEveryTable(...));
        // Tout se relit : la suite n'échoue donc qu'à cause de la ligne abîmée.
        $this->readEverything();
    }

    /** @return iterable<string, array{string}> */
    public static function corruptedRows(): iterable
    {
        yield 'stock négatif' => ['ALTER TABLE stock_item DROP CONSTRAINT stock_item_available; UPDATE stock_item SET available = -1'];
        yield 'réservation de zéro exemplaire' => ["UPDATE reservation SET quantities = '{\"TASSE\": 0}'"];
        yield 'réservation de onze exemplaires' => ["UPDATE reservation SET quantities = '{\"TASSE\": 11}'"];
        yield 'réservation de deux exemplaires et demi' => ["UPDATE reservation SET quantities = '{\"TASSE\": 2.5}'"];
        yield 'réservation sans référence' => ["UPDATE reservation SET quantities = '{\"\": 2}'"];
        yield 'réservation refusée pour un autre article' => [self::refused('{"ref": "LAMPE", "wanted": 9, "available": 1}')];
        yield 'réservation refusée pour une autre quantité' => [self::refused('{"ref": "TASSE", "wanted": 9, "available": 1}')];
        yield 'réservation refusée deux fois pour le même article' => [self::refused('{"ref": "TASSE", "wanted": 2, "available": 1}, {"ref": "TASSE", "wanted": 2, "available": 1}')];
        yield 'réservation refusée sans manque' => ["UPDATE reservation SET status = 'refused'"];
    }

    #[DataProvider('corruptedRows')]
    public function testACorruptedRowIsRefusedWhenRead(string $sql): void
    {
        self::getContainer()->get(Connection::class)->executeStatement($sql);

        $this->expectException(\InvalidArgumentException::class);
        $this->readEverything();
    }

    /** Un refus cohérent se relit : les lignes refusées ci-dessus n'échouent donc que par leurs manques. */
    public function testACoherentRefusalIsRead(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(self::refused('{"ref": "TASSE", "wanted": 2, "available": 1}'));

        $this->readEverything();
    }

    private static function refused(string $shortages): string
    {
        return "UPDATE reservation SET status = 'refused', shortages = '[$shortages]'";
    }

    private function fillEveryTable(): void
    {
        $this->ports->stockItems->add(StockItem::open('TASSE', 5));
        $this->ports->reservations->add(Reservation::accepted(self::ORDER, ['TASSE' => 2]));
    }

    private function readEverything(): void
    {
        // Une transaction vide Doctrine en finissant : l'appel suivant relit vraiment la base.
        $this->ports->transaction->run(function (): void {
            self::assertCount(1, $this->ports->stockItems->getForChange(['TASSE']));
            self::assertNotNull($this->ports->reservations->find(self::ORDER));
        });
    }
}
