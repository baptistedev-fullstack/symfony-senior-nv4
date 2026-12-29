<?php

namespace App\Tests\Persistence;

use App\Infrastructure\Persistence\PaymentRecord;
use App\Tests\Support\Ports;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class DoctrineTransactionTest extends KernelTestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const OTHER_ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16';

    private Ports $ports;
    private EntityManagerInterface $manager;

    protected function setUp(): void
    {
        $this->ports = self::getContainer()->get(Ports::class);
        $this->manager = self::getContainer()->get(EntityManagerInterface::class);
        $this->ports->preparePayment->amount(self::ORDER, 1600);
    }

    /**
     * Un worker traite de nombreux messages dans le même processus : un refus ne doit pas gêner le suivant.
     * La ligne créée pour lire le paiement disparaît avec le refus.
     */
    public function testTheSameProcessStillSavesAfterARefusal(): void
    {
        $this->refuse(fn () => $this->ports->preparePayment->amount(self::OTHER_ORDER, 0));
        self::assertSame([1600], $this->amounts());

        self::assertTrue($this->manager->isOpen());
        $this->ports->preparePayment->amount(self::OTHER_ORDER, 800);
        self::assertSame([1600, 800], $this->amounts());
    }

    /** Ni ce qui était écrit, ni ce que Doctrine allait écrire. */
    public function testARefusalLeavesNothingBehind(): void
    {
        $this->refuse(fn () => $this->ports->transaction->run(function (): void {
            $this->ports->preparePayment->amount(self::OTHER_ORDER, 800);
            $this->record()->cents = 1;

            throw new \DomainException();
        }));

        $this->ports->transaction->run(static fn () => null);

        self::assertSame([1600], $this->amounts());
    }

    public function testWhatDoctrineStillHoldsIsWrittenBeforeTheCommit(): void
    {
        $this->ports->transaction->run(function (): void {
            $this->record()->cents = 3;
        });

        self::assertSame([3], $this->amounts());
    }

    /** Comme dans un handler : le bus ouvre déjà une transaction. */
    public function testARefusalInsideAnotherTransactionUndoesOnlyItsOwnPart(): void
    {
        $result = $this->ports->transaction->run(function (): string {
            $this->ports->preparePayment->amount(self::OTHER_ORDER, 800);
            $this->refuse(fn () => $this->ports->preparePayment->amount('0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b17', 0));

            return 'fini';
        });

        self::assertSame('fini', $result);
        self::assertSame([1600, 800], $this->amounts());
    }

    /**
     * @param \Closure(): mixed $action
     */
    private function refuse(\Closure $action): void
    {
        try {
            $action();
        } catch (\DomainException|\InvalidArgumentException) {
            return;
        }
        self::fail('Refus attendu');
    }

    private function record(): PaymentRecord
    {
        return $this->manager->find(PaymentRecord::class, self::ORDER) ?? throw new \LogicException();
    }

    /** @return list<mixed> */
    private function amounts(): array
    {
        return $this->manager->getConnection()->fetchFirstColumn('SELECT cents FROM payment ORDER BY order_id');
    }
}
