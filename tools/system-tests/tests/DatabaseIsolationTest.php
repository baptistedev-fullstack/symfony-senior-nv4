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
