<?php

namespace App\Tests;

use App\Tests\Support\BankWebTestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Un site malveillant peut faire pointer son nom vers 127.0.0.1 : son Origin est alors identique à l'hôte demandé.
 */
final class TrustedHostsTest extends BankWebTestCase
{
    #[TestWith(['pirate.example'])]
    #[TestWith(['bank.pirate.example'])]
    #[TestWith(['localhost.pirate.example'])]
    #[TestWith(['127.0.0.1.pirate.example:8085'])]
    public function testAnotherHostNeitherReadsNorPays(string $host): void
    {
        $id = $this->openPayment();

        $this->client->request('GET', '/payer/'.$id, server: ['HTTP_HOST' => $host]);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/payer/'.$id, ['action' => 'pay', '_token' => 'csrf-token'], server: ['HTTP_HOST' => $host, 'HTTP_ORIGIN' => 'http://'.$host]);
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/payer/'.$id, ['action' => 'pay', '_token' => 'csrf-token'], server: ['HTTP_HOST' => 'localhost', 'HTTP_X_FORWARDED_HOST' => $host, 'HTTP_ORIGIN' => 'http://'.$host, 'HTTP_REFERER' => 'http://'.$host.'/']);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('pending', $this->payments()[0]['status']);
    }

    #[TestWith(['127.0.0.1:8085'])]
    #[TestWith(['bank:8080'])]
    #[TestWith(['localhost'])]
    public function testThePublicAndInternalHostsAreAccepted(string $host): void
    {
        $this->api('GET', '/api/payments', server: ['HTTP_HOST' => $host]);

        self::assertResponseIsSuccessful();
    }
}
