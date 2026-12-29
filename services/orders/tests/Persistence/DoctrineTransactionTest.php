<?php

namespace App\Tests\Persistence;

use App\Domain\Refusal\NothingToOrder;
use App\Infrastructure\Persistence\OrderRecord;
use App\Tests\Support\Ports;
use App\Tests\Support\ReceivesEvents;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineTransactionTest extends KernelTestCase
{
    use ReceivesEvents;

    private const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';
    private const OTHER_FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0002';

    private Ports $ports;
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        $this->ports = self::getContainer()->get(Ports::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        self::order(self::FORM);
    }

    /**
     * Un worker traite de nombreux messages dans le même processus : un refus ne doit pas gêner le suivant.
     */
    public function testTheSameProcessStillSavesAfterARefusal(): void
    {
        $this->refuse(fn () => ($this->ports->placeOrder)(self::OTHER_FORM, [], 'lea@exemple.fr'));

        self::assertTrue($this->manager->isOpen());
        ($this->ports->placeOrder)(self::OTHER_FORM, ['TASSE' => 1], 'lea@exemple.fr');
        self::assertSame([1600, 800], $this->totals());
    }

    /** Ni ce qui était écrit, ni ce que Doctrine allait écrire. */
    public function testARefusalLeavesNothingBehind(): void
    {
        $this->refuse(fn () => $this->ports->transaction->run(function (): void {
            ($this->ports->placeOrder)(self::OTHER_FORM, ['TASSE' => 1], 'lea@exemple.fr');
            $record = $this->manager->getRepository(OrderRecord::class)->findOneBy(['formId' => self::FORM]) ?? throw new \LogicException();
            $record->totalCents = 1;

            throw new NothingToOrder();
        }));

        $this->ports->transaction->run(static fn () => null);

        self::assertSame([1600], $this->totals());
    }

    public function testWhatDoctrineStillHoldsIsWrittenBeforeTheCommit(): void
    {
        $this->ports->transaction->run(function (): void {
            $record = $this->manager->getRepository(OrderRecord::class)->findOneBy(['formId' => self::FORM]) ?? throw new \LogicException();
            $record->totalCents = 3;
        });

        self::assertSame([3], $this->totals());
    }

    /** Comme dans un handler : le bus ouvre déjà une transaction. */
    public function testARefusalInsideAnotherTransactionUndoesOnlyItsOwnPart(): void
    {
        $result = $this->ports->transaction->run(function (): string {
            ($this->ports->placeOrder)(self::OTHER_FORM, ['TASSE' => 1], 'lea@exemple.fr');
            $this->refuse(fn () => $this->ports->transaction->run(function (): void {
                ($this->ports->placeOrder)('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0003', ['TASSE' => 10], 'lea@exemple.fr');

                throw new NothingToOrder();
            }));

            return 'fini';
        });

        self::assertSame('fini', $result);
        self::assertSame([1600, 800], $this->totals());
    }

    /**
     * @param \Closure(): mixed $action
     */
    private function refuse(\Closure $action): void
    {
        try {
            $action();
        } catch (NothingToOrder) {
            return;
        }
        self::fail('NothingToOrder attendu');
    }

    /** @return list<mixed> */
    private function totals(): array
    {
        return $this->manager->getConnection()->fetchFirstColumn('SELECT total_cents FROM orders ORDER BY placed_at, total_cents DESC');
    }
}
