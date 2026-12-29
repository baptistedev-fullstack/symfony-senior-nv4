<?php

namespace App\Infrastructure\Persistence;

use App\Application\Orders;
use App\Domain\Order;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\TransactionRequiredException;

final readonly class DoctrineOrders implements Orders
{
    public function __construct(
        private EntityManagerInterface $manager,
        private OrderTranslator $translator,
    ) {
    }

    public function ofForm(string $formId): ?Order
    {
        $connection = $this->manager->getConnection();
        // Hors transaction, PostgreSQL rendrait ce verrou aussitôt, sans rien dire.
        if (!$connection->isTransactionActive()) {
            throw TransactionRequiredException::transactionRequired();
        }
        // Un verrou sur l'identifiant du formulaire : tant que la commande n'existe pas, il n'y a aucune ligne à verrouiller.
        // La lecture est une autre requête : dans la même, elle daterait d'avant l'attente.
        $connection->executeStatement('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$formId]);

        return $this->translate($this->manager->getRepository(OrderRecord::class)->findOneBy(['formId' => $formId]));
    }

    public function byReference(string $reference): ?Order
    {
        return $this->translate($this->manager->getRepository(OrderRecord::class)->findOneBy(['reference' => $reference]));
    }

    public function getForChange(string $id): ?Order
    {
        // Avec un verrou, find() relit la ligne même si Doctrine la connaît déjà.
        return $this->translate($this->manager->find(OrderRecord::class, $id, LockMode::PESSIMISTIC_WRITE));
    }

    public function add(Order $order): void
    {
        $record = new OrderRecord();
        $this->translator->copy($order, $record);
        $this->manager->persist($record);
        $this->manager->flush();
    }

    public function save(Order $order): void
    {
        $record = $this->manager->find(OrderRecord::class, $order->id)
            ?? throw new \LogicException("La commande {$order->id} n'existe pas.");
        $this->translator->copy($order, $record);
        $this->manager->flush();
    }

    private function translate(?OrderRecord $record): ?Order
    {
        return null === $record ? null : $this->translator->toDomain($record);
    }
}
