<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Ce que la base contient : de quoi dire « rien n'a changé ».
 */
final readonly class PaymentState
{
    /**
     * @param list<string> $payments l'état de chaque paiement, suivi de son remboursement s'il en a un : « paid, due »
     * @param list<string> $outbox   le type de chaque événement à envoyer
     * @param list<string> $jobs     le type de chaque travail à demander à la banque
     * @param int          $inbox    les messages déjà traités, que l'inbox retient
     */
    public function __construct(
        public array $payments = [],
        public array $outbox = [],
        public array $jobs = [],
        public int $inbox = 0,
        public int $failed = 0,
    ) {
    }

    public static function read(Connection $connection): self
    {
        $types = static fn (string ...$queues): array => $connection->fetchFirstColumn(
            "SELECT headers::json->>'type' FROM messenger_messages WHERE queue_name IN ('".implode("', '", $queues)."') ORDER BY id",
        );

        return new self(
            $connection->fetchFirstColumn("SELECT status || CASE refund WHEN 'none' THEN '' ELSE ', ' || refund END FROM payment ORDER BY order_id"),
            $types('outbox'),
            $types('bank_requests', 'bank_refunds'),
            (int) $connection->fetchOne('SELECT COUNT(*) FROM messenger_inbox'),
            (int) $connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'"),
        );
    }
}
