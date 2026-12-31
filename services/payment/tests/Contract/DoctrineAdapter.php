<?php

namespace App\Tests\Contract;

use App\Application\Transaction;
use App\Tests\Support\Ports;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Ce que les contrats demandent, pris dans l'application. Chaque test se passe dans une transaction annulée à la fin.
 */
trait DoctrineAdapter
{
    private function ports(): Ports
    {
        return self::getContainer()->get(Ports::class);
    }

    private function manager(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function transaction(): Transaction
    {
        return $this->ports()->transaction;
    }

    /**
     * Change la base sans passer par Doctrine, comme le ferait un autre processus.
     */
    private function changeElsewhere(string $sql): void
    {
        self::assertGreaterThan(0, $this->manager()->getConnection()->executeStatement($sql), 'Rien n’a été changé.');
    }
}
