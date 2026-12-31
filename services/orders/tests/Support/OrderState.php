<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

/**
 * Ce que la base contient : de quoi dire « rien n'a changé ».
 */
final readonly class OrderState
{
    /**
     * @param list<string> $orders l'état de chaque commande
     * @param list<string> $outbox le type de chaque événement à envoyer
     * @param int          $inbox  les messages déjà traités, que l'inbox retient
     */
    public function __construct(
        public array $orders = [],
        public array $outbox = [],
        public int $inbox = 0,
        public int $failed = 0,
    ) {
    }

    public static function read(Connection $connection): self
    {
        $headers = $connection->fetchFirstColumn("SELECT headers FROM messenger_messages WHERE queue_name = 'outbox' ORDER BY id");

        return new self(
            $connection->fetchFirstColumn('SELECT status FROM orders ORDER BY id'),
            array_map(static fn (string $json): string => json_decode($json, true, flags: \JSON_THROW_ON_ERROR)['type'], $headers),
            (int) $connection->fetchOne('SELECT COUNT(*) FROM messenger_inbox'),
            (int) $connection->fetchOne("SELECT COUNT(*) FROM messenger_messages WHERE queue_name = 'failed'"),
        );
    }
}
