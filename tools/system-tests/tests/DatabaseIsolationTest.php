<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseIsolationTest extends TestCase
{
    private const SERVICES = ['orders', 'stock', 'payment', 'notification'];

    #[DataProvider('accounts')]
    public function testADatabaseAccountOpensOnlyItsDatabases(string $account): void
    {
        $own = [$account, $account.'_test'];
        foreach ($own as $database) {
            self::assertSame($database, $this->read($this->open($account, $database), 'SELECT current_database()'));
        }

        // « postgres » et « template1 » sont ouvertes à tous dans une installation neuve.
        $databases = [...self::SERVICES, ...array_map(static fn (string $service): string => $service.'_test', self::SERVICES), 'postgres', 'template1'];
        foreach (array_diff($databases, $own) as $database) {
            try {
                $this->open($account, $database);
            } catch (\PDOException $e) {
                self::assertStringContainsString("permission denied for database \"$database\"", $e->getMessage());
                continue;
            }

            self::fail("Le compte $account ouvre la base $database.");
        }
    }

    /**
     * Un service crée ses tables par ses migrations, avec son propre compte.
     */
    #[DataProvider('accounts')]
    public function testAnAccountCreatesTablesInItsDatabase(string $account): void
    {
        $database = $this->open($account, $account);
        $database->beginTransaction();
        $database->exec('CREATE TABLE essai (id INT)');

        self::assertSame(0, $this->read($database, 'SELECT COUNT(*) FROM essai'));
        $database->rollBack();
    }

    /**
     * Le compte du bilan lit les quatre bases, et rien d'autre : ni les bases de test, ni une écriture.
     */
    #[DataProvider('accounts')]
    public function testTheReportAccountOnlyReads(string $service): void
    {
        foreach ([$service.'_test', 'postgres', 'template1'] as $database) {
            try {
                $this->open('essais', $database);
                self::fail("Le compte essais ouvre la base $database.");
            } catch (\PDOException $e) {
                self::assertStringContainsString("permission denied for database \"$database\"", $e->getMessage());
            }
        }

        $database = $this->open('essais', $service);
        self::assertIsInt($this->read($database, 'SELECT COUNT(*) FROM messenger_messages'));
        self::assertSame('0', $this->read($database, "SELECT COUNT(*)::text FROM pg_roles WHERE rolname = 'essais' AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolreplication OR rolbypassrls)"));

        // Ce n'est pas un simple réglage de la session, que n'importe qui peut changer : le droit manque.
        $database->exec('SET default_transaction_read_only = off');
        foreach ([
            "INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('', '', '', now(), now())",
            "UPDATE messenger_messages SET body = ''",
            'DELETE FROM messenger_messages',
            'TRUNCATE messenger_messages',
            'DROP TABLE messenger_messages',
            'SELECT * FROM messenger_messages FOR UPDATE',
            'CREATE TABLE essai (id INT)',
            'CREATE TEMPORARY TABLE essai (id INT)',
            "SELECT setval('messenger_messages_id_seq', 1)",
            // Les grands objets, que PostgreSQL laisse d'habitude créer à tous.
            'SELECT lo_create(0)',
            'SELECT lo_creat(-1)',
            "SELECT lo_from_bytea(0, 'essai')",
            "SET ROLE $service",
        ] as $sql) {
            try {
                $database->exec($sql);
                self::fail("Le compte essais a pu : $sql");
            } catch (\PDOException $e) {
                // 42501 : droit insuffisant. Une faute dans la requête aurait un autre code.
                self::assertSame('42501', $e->getCode(), $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function accounts(): iterable
    {
        foreach (self::SERVICES as $service) {
            yield $service => [$service];
        }
    }

    private function open(string $account, string $database): \PDO
    {
        $password = getenv(strtoupper($account).'_DB_PASSWORD');
        self::assertIsString($password);

        return new \PDO("pgsql:host=postgres;dbname=$database;connect_timeout=5", $account, $password);
    }

    private function read(\PDO $database, string $sql): mixed
    {
        $result = $database->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $result);

        return $result->fetchColumn();
    }
}
