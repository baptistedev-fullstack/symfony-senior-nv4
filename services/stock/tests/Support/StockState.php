<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Ce que la base contient : de quoi dire « rien n'a changé ».
 */
final readonly class StockState
{
    /**
     * @param array<string, int> $stock        par référence
     * @param list<string>       $reservations l'état de chaque réservation
     * @param list<string>       $outbox       le type de chaque réponse à envoyer
     * @param int                $inbox        les messages déjà traités, que l'inbox retient
     */
    public function __construct(
        public array $stock,
        public array $reservations = [],
        public array $outbox = [],
        public int $inbox = 0,
        public int $failed = 0,
    ) {
    }

    public static function read(Connection $connection): self
    {
        $headers = $connection->fetchFirstColumn("SELECT headers FROM messenger_messages WHERE queue_name = 'outbox' ORDER BY id");

        return new self(
            $connection->fetchAllKeyValue('SELECT ref, available FROM stock_item ORDER BY ref'),
            $connection->fetchFirstColumn('SELECT status FROM reservation ORDER BY order_id'),
            array_map(static fn (string $json): string => json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['type'], $headers),
            (int) $connection->fetchOne('SELECT COUNT(*) FROM messenger_inbox'),
            (int) $connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'"),
        );
    }
}
