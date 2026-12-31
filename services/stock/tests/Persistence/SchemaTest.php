<?php

namespace App\Tests\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * « composer test » compare déjà la base aux entités. Ici, ce que Doctrine ne contrôle pas.
 */
final class SchemaTest extends KernelTestCase
{
    private const TABLES = ['messenger_inbox', 'messenger_messages', 'reservation', 'stock_item'];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testTheMigrationCanGoDownAndUpAgain(): void
    {
        self::assertSame(self::TABLES, $this->tables());

        $this->migrateTo('first');
        self::assertSame([], $this->tables());

        $this->migrateTo('latest');
        self::assertSame(self::TABLES, $this->tables());
    }

    public function testANegativeStockIsRefusedByTheDatabase(): void
    {
        $this->expectException(DriverException::class);
        $this->expectExceptionMessage('violates check constraint "stock_item_available"');
        $this->connection->executeStatement("INSERT INTO stock_item (ref, available) VALUES ('TASSE', -1)");
    }

    /** @return list<mixed> */
    private function tables(): array
    {
        return $this->connection->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_name <> 'doctrine_migration_versions' ORDER BY table_name");
    }

    private function migrateTo(string $version): void
    {
        // Un noyau neuf : après une première commande, Doctrine fige ses migrations.
        self::ensureKernelShutdown();
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        self::assertSame(0, $tester->run(['command' => 'doctrine:migrations:migrate', 'version' => $version], ['interactive' => false]), $tester->getDisplay());
    }
}
