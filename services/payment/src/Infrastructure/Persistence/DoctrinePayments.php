<?php

namespace App\Infrastructure\Persistence;

use App\Application\Payments;
use App\Domain\Payment;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\TransactionRequiredException;

final readonly class DoctrinePayments implements Payments
{
    public function __construct(
        private EntityManagerInterface $manager,
        private PaymentTranslator $translator,
    ) {
    }

    public function getForChange(string $orderId): Payment
    {
        $connection = $this->manager->getConnection();
        // Hors transaction, la ligne serait créée, puis le verrou refusé.
        if (!$connection->isTransactionActive()) {
            throw TransactionRequiredException::transactionRequired();
        }
        // Les deux premiers messages peuvent arriver ensemble. PostgreSQL fait alors attendre le second, puis ne crée
        // rien : une recherche suivie d'un ajout échouerait, car aucun des deux ne verrait la ligne de l'autre.
        $new = Payment::start($orderId);
        $connection->executeStatement(
            'INSERT INTO payment (order_id, status, reserved, refund) VALUES (?, ?, false, ?) ON CONFLICT DO NOTHING',
            [$new->orderId, $new->status()->value, $new->refund()->value],
        );

        // Avec un verrou, find() relit la ligne même si Doctrine la connaît déjà.
        return $this->translator->toDomain(
            $this->manager->find(PaymentRecord::class, $orderId, LockMode::PESSIMISTIC_WRITE) ?? throw new \LogicException("Le paiement de {$orderId} vient d'être créé."),
        );
    }

    public function save(Payment $payment): void
    {
        $record = $this->manager->find(PaymentRecord::class, $payment->orderId)
            ?? throw new \LogicException("Le paiement de {$payment->orderId} n'existe pas.");
        $this->translator->copy($payment, $record);
        $this->manager->flush();
    }
}
