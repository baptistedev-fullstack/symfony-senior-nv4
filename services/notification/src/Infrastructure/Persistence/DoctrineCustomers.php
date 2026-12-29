<?php

namespace App\Infrastructure\Persistence;

use App\Domain\Customer;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

final readonly class DoctrineCustomers
{
    public function __construct(
        private EntityManagerInterface $manager,
        private CustomerTranslator $translator,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Change le client d'une commande, sous verrou, dans une transaction. Dans un handler, le bus en a déjà ouvert une :
     * celle-ci devient un point de reprise.
     *
     * Les événements d'une commande arrivent dans n'importe quel ordre, et en même temps : la ligne est créée si elle
     * manque, sans erreur si un autre worker la crée aussi, puis lue sous verrou.
     *
     * @template T
     *
     * @param callable(Customer): T $change
     *
     * @return T
     */
    public function change(string $orderId, callable $change): mixed
    {
        $customer = Customer::start($orderId);
        try {
            return $this->manager->getConnection()->transactional(function () use ($customer, $change): mixed {
                $this->manager->getConnection()->executeStatement(
                    'INSERT INTO customer (order_id, received_at, forgotten, facts) VALUES (?, ?, false, \'[]\') ON CONFLICT (order_id) DO NOTHING',
                    [$customer->orderId, $this->clock->now()->format('Y-m-d H:i:sP')],
                );
                // Avec un verrou, find() relit la ligne même si Doctrine la connaît déjà.
                $record = $this->manager->find(CustomerRecord::class, $customer->orderId, LockMode::PESSIMISTIC_WRITE)
                    ?? throw new \LogicException('La ligne du client a disparu.');
                $locked = $this->translator->toDomain($record);
                $result = $change($locked);
                $this->translator->copy($locked, $record);
                $this->manager->flush();

                return $result;
            });
        } finally {
            // Les verrous sont rendus : ce qui reste en mémoire peut être annulé ou périmé.
            $this->manager->clear();
        }
    }

    /**
     * @return list<string> les commandes à oublier : reçues avant cette date, et pas encore oubliées
     */
    public function receivedBefore(\DateTimeImmutable $date): array
    {
        /** @var list<string> $orders */
        $orders = $this->manager->getConnection()->fetchFirstColumn(
            'SELECT order_id FROM customer WHERE NOT forgotten AND received_at < ? ORDER BY order_id',
            [$date->format('Y-m-d H:i:sP')],
        );

        return $orders;
    }

    public function isForgotten(string $orderId): bool
    {
        // Le texte, et non l'UUID : l'identifiant vient d'un message, peut-être faux.
        return false !== $this->manager->getConnection()->fetchOne('SELECT 1 FROM customer WHERE forgotten AND order_id::text = ?', [$orderId]);
    }
}
