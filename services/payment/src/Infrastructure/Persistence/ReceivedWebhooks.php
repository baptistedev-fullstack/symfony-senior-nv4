<?php

namespace App\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Psr\Clock\ClockInterface;

final readonly class ReceivedWebhooks
{
    public function __construct(
        private Connection $connection,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Retient ce webhook et dit s'il est nouveau. À appeler dans la transaction qui enregistre son travail : de deux
     * envois simultanés, le second attend que le premier soit enregistré, puis se sait en double.
     */
    public function remember(string $webhookId): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO webhook_event (fingerprint, received_at) VALUES (?, ?) ON CONFLICT DO NOTHING',
            [hash('sha256', $webhookId), $this->clock->now()],
            [Types::STRING, Types::DATETIMETZ_IMMUTABLE],
        );
    }
}
