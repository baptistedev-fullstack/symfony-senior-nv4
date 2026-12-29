<?php

namespace App;

/**
 * Les quatre bases, lues avec le compte « essais ». PostgreSQL lui refuse toute écriture.
 */
final class Databases
{
    public const SERVICES = ['orders', 'stock', 'payment', 'notification'];

    /** @var array<string, \PDO> */
    private array $connections = [];

    /**
     * @param list<string> $values
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $service, string $sql, array $values = []): array
    {
        try {
            $statement = $this->connection($service)->prepare($sql);
            $statement->execute($values);

            return array_values($statement->fetchAll(\PDO::FETCH_ASSOC));
        } catch (\PDOException $error) {
            // 57014 : PostgreSQL a coupé la requête, trop longue.
            throw '57014' === $error->getCode() ? new \RuntimeException("La base $service ne répond pas en 5 s : une table est sans doute verrouillée.", previous: $error) : $error;
        }
    }

    public function count(string $service, string $sql): int
    {
        return (int) current($this->rows($service, $sql)[0]);
    }

    /**
     * Ce que le service doit encore envoyer ou faire de lui-même, par file.
     *
     * Un contrôle de date limite reste dans « jobs » jusqu'à son heure. Si le paiement est déjà décidé, il ne changera
     * rien : il ne compte pas.
     *
     * @return array<string, int>
     */
    public function waiting(string $service): array
    {
        $useless = 'payment' !== $service ? 'false' : <<<'SQL'
            headers::json->>'type' = 'job.check_deadline.v1' AND NOT EXISTS (
                SELECT 1 FROM payment WHERE status = 'open' AND order_id::text = body::json->>'orderId'
            )
            SQL;

        return array_map(intval(...), array_column($this->rows($service, <<<SQL
            SELECT queue_name, COUNT(*) AS messages FROM messenger_messages
            WHERE queue_name <> 'failed' AND NOT ($useless) GROUP BY queue_name ORDER BY queue_name
            SQL), 'messages', 'queue_name'));
    }

    /**
     * Des compteurs qui ne reviennent jamais en arrière : s'ils n'ont pas bougé, rien n'a été ni reçu, ni écrit.
     *
     * @return array<string, mixed>
     */
    public function activity(): array
    {
        $activity = [];
        foreach (self::SERVICES as $service) {
            $activity[$service] = $this->rows($service, <<<'SQL'
                SELECT (SELECT COUNT(*) FROM messenger_inbox) AS inbox,
                       (SELECT last_value FROM pg_sequences WHERE sequencename = 'messenger_messages_id_seq') AS written
                SQL)[0];
        }
        $activity['webhooks'] = $this->count('payment', 'SELECT COUNT(*) FROM webhook_event');

        return $activity;
    }

    /** L'identifiant interne d'une commande, celui que portent ses messages, ses journaux et sa trace. */
    public function orderId(string $reference): string
    {
        return $this->rows('orders', 'SELECT id FROM orders WHERE reference = ?', [$reference])[0]['id'] ?? throw new \RuntimeException('Commande introuvable.');
    }

    private function connection(string $service): \PDO
    {
        return $this->connections[$service] ??= new \PDO("pgsql:host=postgres;dbname=$service;connect_timeout=5;options='-c statement_timeout=5s'", 'essais', (string) getenv('ESSAIS_DB_PASSWORD'));
    }
}
