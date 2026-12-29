<?php

namespace App\Tests\Web;

use App\Infrastructure\Web\HealthController;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\Exception as PdoDriverException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class HealthTest extends WebTestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function paths(): iterable
    {
        yield 'vivant' => ['/sante/vivant'];
        yield 'prêt' => ['/sante/pret'];
    }

    #[DataProvider('paths')]
    public function testBothChecksAre200WithoutStateAndNotCached(string $path): void
    {
        $client = self::createClient();

        $client->request('GET', 'http://payment:8080'.$path);

        self::assertResponseIsSuccessful();
        self::assertSame('ok', $client->getResponse()->getContent());
        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertFalse($client->getResponse()->headers->has('Set-Cookie'), 'Ni session ni cookie.');
    }

    public function testADatabaseThatDoesNotAnswerGives503WithAnEmptyBody(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->exactly(2))->method('fetchOne')->willThrowException(self::failure(DriverException::class));

        $response = (new HealthController($connection))->ready();

        self::assertSame(503, $response->getStatusCode());
        self::assertSame('', $response->getContent(), 'Aucun détail dans le corps.');
    }

    public function testAStaleConnectionIsClosedAndTheCheckRetriedOnce(): void
    {
        $calls = 0;
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())->method('close');
        $connection->method('fetchOne')->willReturnCallback(static function () use (&$calls) {
            if (1 === ++$calls) {
                throw self::failure(ConnectionLost::class);
            }

            return 1;
        });

        self::assertSame(200, (new HealthController($connection))->ready()->getStatusCode());
        self::assertSame(2, $calls);
    }

    public function testTheLivenessCheckNeverUsesTheConnection(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method($this->anything());

        self::assertSame(200, (new HealthController($connection))->alive()->getStatusCode());
    }

    /**
     * @param class-string<DriverException> $class
     */
    private static function failure(string $class): DriverException
    {
        return new $class(PdoDriverException::new(new \PDOException('SQLSTATE[08006] password=secret@db')), null);
    }
}
