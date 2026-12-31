<?php

namespace App\Tests\Web;

use App\Infrastructure\Web\HostPattern;
use App\Tests\Support\ShopWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;

/**
 * Un site malveillant peut faire pointer son nom vers 127.0.0.1 : son Origin est alors identique à l'hôte demandé,
 * et la protection CSRF ne voit rien. Seul le contrôle de l'hôte l'arrête.
 */
final class TrustedHostsTest extends ShopWebTestCase
{
    private const FIELDS = ['form_id' => self::FORM, 'email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1'], '_token' => 'csrf-token'];

    #[TestWith(['pirate.example'])]
    #[TestWith(['pirate.example:8084'])]
    #[TestWith(['localhost.pirate.example'])]
    #[TestWith(['127.0.0.1.pirate.example'])]
    public function testAnotherHostNeitherReadsNorWrites(string $host): void
    {
        $this->client->request('GET', '/', server: ['HTTP_HOST' => $host]);
        self::assertResponseStatusCodeSame(400);

        $this->client->request('POST', '/commander', self::FIELDS, server: ['HTTP_HOST' => $host, 'HTTP_ORIGIN' => 'http://'.$host]);
        self::assertResponseStatusCodeSame(400);
    }

    #[TestWith(['localhost'])]
    #[TestWith(['localhost:8084'])]
    #[TestWith(['127.0.0.1:8084'])]
    public function testTheLocalHostsAreAccepted(string $host): void
    {
        $this->client->request('GET', '/', server: ['HTTP_HOST' => $host]);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function addresses(): iterable
    {
        yield 'un nom' => ['https://boutique.example', '^boutique\.example$'];
        yield 'majuscules, port et chemin' => ['https://Boutique.Example:8443/ici', '^boutique\.example$'];
        yield 'IPv6' => ['http://[::1]:8080', '^\[\:\:1\]$'];
    }

    #[DataProvider('addresses')]
    public function testThePatternIsAnchoredAndEscaped(string $address, string $pattern): void
    {
        self::assertSame($pattern, (new HostPattern())->getEnv('host_pattern', 'DEFAULT_URI', static fn (): string => $address));
    }

    /**
     * Un motif vide accepterait tous les hôtes.
     */
    public function testAnAddressWithoutAHostStopsTheApplication(): void
    {
        $this->expectException(RuntimeException::class);

        (new HostPattern())->getEnv('host_pattern', 'DEFAULT_URI', static fn (): string => 'http://');
    }
}
