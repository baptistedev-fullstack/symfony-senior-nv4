<?php

namespace App\Tests\Persistence;

use App\Domain\Order;
use App\Tests\Support\Ports;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * La base n'est pas crue sur parole : relire repasse par les invariants du métier.
 */
final class CorruptedRowsTest extends KernelTestCase
{
    use ReceivesEvents;

    private string $reference;

    protected function setUp(): void
    {
        $this->reference = self::order()->reference;
        // Tout se relit : la suite n'échoue donc qu'à cause de la ligne abîmée.
        $this->readAgain();
    }

    /** @return iterable<string, array{string}> */
    public static function corruptedRows(): iterable
    {
        yield 'total faux' => ['total_cents = 1599'];
        yield 'sans ligne' => ["lines = '[]', total_cents = 0"];
        yield 'onze exemplaires' => [self::line('"quantity": 11', 8800)];
        yield 'deux exemplaires et demi' => [self::line('"quantity": 2.5', 1600)];
        yield 'quantité en texte' => [self::line('"quantity": "2"', 1600)];
        yield 'à payer sans demande' => ["status = 'to_pay'"];
        yield 'adresse sans date limite' => ["payment_url = 'http://banque'"];
        yield 'date limite sans adresse' => ['payment_deadline = now()'];
        yield 'montant remboursé sans date' => ['refunded_cents = 1600'];
        yield 'date de remboursement sans montant' => ['refunded_at = now()'];
        yield 'remboursement de zéro' => ['refunded_cents = 0, refunded_at = now()'];
        yield 'remboursement d’une autre somme' => ['refunded_cents = 1599, refunded_at = now()'];
        yield 'raison sans refus' => ["reason = 'declined'"];
        yield 'refus sans raison' => ["status = 'refused'"];
        yield 'manques d’un autre article' => ["status = 'refused', reason = 'stock', shortages = '[{\"ref\": \"THEIERE\", \"wanted\": 2, \"available\": 1}]'"];
    }

    #[DataProvider('corruptedRows')]
    public function testACorruptedRowIsRefusedWhenRead(string $changes): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE orders SET $changes");

        try {
            $this->readAgain();
            self::fail('La ligne abîmée a été lue.');
        } catch (\LogicException|\TypeError $refusal) {
            self::assertNotSame('', $refusal->getMessage());
        }
    }

    /** Un refus cohérent se relit : les lignes refusées ci-dessus n'échouent donc que par leurs défauts. */
    public function testACoherentRefusalIsRead(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE orders SET status = 'refused', reason = 'stock', shortages = '[{\"ref\": \"TASSE\", \"wanted\": 2, \"available\": 1}]'");

        self::assertSame(1, $this->readAgain()->shortages()[0]->available);
    }

    /** Une transaction vide Doctrine en finissant : la lecture suivante interroge vraiment la base. */
    private function readAgain(): Order
    {
        return self::getContainer()->get(Ports::class)->transaction->run(fn (): Order => self::read($this->reference));
    }

    private static function line(string $quantity, int $total): string
    {
        return "total_cents = $total, lines = '[{\"ref\": \"TASSE\", \"name\": \"Tasse\", \"cents\": 800, $quantity}]'";
    }
}
