<?php

namespace App\Tests\Console;

use App\Tests\Support\StockState;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class CommandsTest extends KernelTestCase
{
    public function testInstallingFillsTheStock(): void
    {
        $this->assertSucceeds('app:stock:install');

        self::assertSame(['BOITE' => 10, 'INFUSEUR' => 1, 'TASSE' => 50, 'THEIERE' => 20], $this->stock());
    }

    public function testInstallingTwiceResetsNothing(): void
    {
        $this->assertSucceeds('app:stock:install');
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE stock_item SET available = 45 WHERE ref = 'TASSE'");
        $connection->executeStatement("DELETE FROM stock_item WHERE ref = 'BOITE'");

        $this->assertSucceeds('app:stock:install');

        self::assertSame(['BOITE' => 10, 'INFUSEUR' => 1, 'TASSE' => 45, 'THEIERE' => 20], $this->stock());
    }

    public function testADeliveryIsAddedToTheStock(): void
    {
        $this->assertSucceeds('app:stock:install');

        $this->assertSucceeds('app:stock:receive', ['ref' => 'THEIERE', 'count' => '20']);

        self::assertSame(40, $this->stock()['THEIERE']);
    }

    #[TestWith(['THEIERE', '0', 'Une livraison compte'])]
    #[TestWith(['THEIERE', '10001', 'Une livraison compte'])]
    #[TestWith(['THEIERE', 'abc', 'Une livraison compte'])]
    #[TestWith(['THEIERE', '1.5', 'Une livraison compte'])]
    #[TestWith(['LICORNE', '1', 'Aucun article en stock'])]
    #[TestWith(["\xff", '1', 'Aucun article en stock'])]
    public function testARefusedDeliveryIsExplained(string $ref, string $count, string $message): void
    {
        $this->assertSucceeds('app:stock:install');

        $tester = $this->launch('app:stock:receive', ['ref' => $ref, 'count' => $count]);

        self::assertSame(1, $tester->getStatusCode());
        // La console coupe les lignes longues.
        self::assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertSame(20, $this->stock()['THEIERE']);
    }

    /**
     * @param array<string, string> $arguments
     */
    private function assertSucceeds(string $command, array $arguments = []): void
    {
        $tester = $this->launch($command, $arguments);

        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
    }

    /**
     * @param array<string, string> $arguments
     */
    private function launch(string $command, array $arguments): CommandTester
    {
        $tester = new CommandTester((new Application(self::$kernel ?? self::bootKernel()))->find($command));
        $tester->execute($arguments);

        return $tester;
    }

    /**
     * @return array<string, int>
     */
    private function stock(): array
    {
        return StockState::read(self::getContainer()->get(Connection::class))->stock;
    }
}
