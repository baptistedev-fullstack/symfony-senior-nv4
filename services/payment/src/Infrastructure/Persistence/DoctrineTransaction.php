<?php

namespace App\Infrastructure\Persistence;

use App\Application\Transaction;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Une transaction DBAL, et non wrapInTransaction() : celle-ci ferme l'EntityManager à la moindre exception, alors
 * qu'après un refus métier le même processus doit encore pouvoir lire et enregistrer.
 *
 * Dans un handler, le bus a déjà ouvert une transaction : celle-ci devient un point de reprise (savepoint).
 * Après une erreur SQL, l'EntityManager reste fermé jusqu'à la remise à zéro des services, entre deux messages.
 */
final readonly class DoctrineTransaction implements Transaction
{
    public function __construct(private EntityManagerInterface $manager)
    {
    }

    public function run(callable $work): mixed
    {
        try {
            return $this->manager->getConnection()->transactional(function () use ($work): mixed {
                $result = $work();
                $this->manager->flush();

                return $result;
            });
        } finally {
            // Les verrous sont rendus : ce qui reste en mémoire peut être annulé ou périmé.
            $this->manager->clear();
        }
    }
}
