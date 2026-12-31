<?php

namespace App\Tests\Persistence;

use App\Application\Refusal\UnknownItem;
use App\Domain\StockItem;
use App\Infrastructure\Persistence\StockItemRecord;
use App\Tests\Support\Ports;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineTransactionTest extends KernelTestCase
{
    private Ports $ports;
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        $this->ports = self::getContainer()->get(Ports::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->ports->transaction->run(fn () => $this->ports->stockItems->add(StockItem::open('TASSE', 5)));
    }

    /**
     * Un worker traite de nombreux messages dans le même processus : un refus ne doit pas gêner le suivant.
     */
    public function testTheSameProcessStillSavesAfterARefusal(): void
    {
        $this->refuse(fn () => ($this->ports->receiveStock)('ABSENT', 1));

        self::assertTrue($this->manager->isOpen());
        ($this->ports->receiveStock)('TASSE', 2);
        self::assertSame(7, $this->available());
    }

    /** Ni ce qui était écrit, ni ce que Doctrine allait écrire. */
    public function testARefusalLeavesNothingBehind(): void
    {
        $this->refuse(fn () => $this->ports->transaction->run(function (): void {
            $this->ports->stockItems->add(StockItem::open('BOL', 1));
            $record = $this->manager->find(StockItemRecord::class, 'TASSE') ?? throw new \LogicException();
            $record->available = 99;

            throw new UnknownItem();
        }));

        $this->ports->transaction->run(static fn () => null);

        self::assertSame(['TASSE' => 5], $this->stock());
    }

    public function testWhatDoctrineStillHoldsIsWrittenBeforeTheCommit(): void
    {
        $this->ports->transaction->run(function (): void {
            $record = $this->manager->find(StockItemRecord::class, 'TASSE') ?? throw new \LogicException();
            $record->available = 3;
        });

        self::assertSame(['TASSE' => 3], $this->stock());
    }

    /** Comme dans un handler : le bus ouvre déjà une transaction. */
    public function testARefusalInsideAnotherTransactionUndoesOnlyItsOwnPart(): void
    {
        $result = $this->ports->transaction->run(function (): string {
            ($this->ports->receiveStock)('TASSE', 1);
            $this->refuse(fn () => $this->ports->transaction->run(function (): void {
                ($this->ports->receiveStock)('TASSE', 10);

                throw new UnknownItem();
            }));
            ($this->ports->receiveStock)('TASSE', 1);

            return 'fini';
        });

        self::assertSame('fini', $result);
        self::assertSame(['TASSE' => 7], $this->stock());
    }

    /**
     * @param \Closure(): mixed $action
     */
    private function refuse(\Closure $action): void
    {
        try {
            $action();
        } catch (UnknownItem) {
            return;
        }
        self::fail('UnknownItem attendu');
    }

    private function available(): int
    {
        return $this->ports->transaction->run(fn (): int => $this->ports->stockItems->getForChange(['TASSE'])['TASSE']->available());
    }

    /** @return array<mixed> */
    private function stock(): array
    {
        return $this->manager->getConnection()->fetchAllKeyValue('SELECT ref, available FROM stock_item ORDER BY ref');
    }
}
