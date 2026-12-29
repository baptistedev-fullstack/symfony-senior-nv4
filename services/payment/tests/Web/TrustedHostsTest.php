<?php

namespace App\Tests\Web;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** La banque appelle « payment », son nom sur le réseau interne ; le contrôle de santé, l'adresse locale. */
final class TrustedHostsTest extends WebTestCase
{
    #[TestWith(['payment', 200])]
    #[TestWith(['payment:8080', 200])]
    #[TestWith(['127.0.0.1:8080', 200])]
    #[TestWith(['localhost', 400])]
    #[TestWith(['pirate.example', 400])]
    #[TestWith(['payment.pirate.example', 400])]
    #[TestWith(['autre-payment', 400])]
    #[TestWith(['127.0.0.1.pirate.example', 400])]
    #[TestWith(['127a0b0c1', 400])]
    public function testOnlyTheKnownHostsAreServed(string $host, int $status): void
    {
        $client = self::createClient();

        // X-Forwarded-Host ne change rien : aucun proxy n'est déclaré.
        $client->request('GET', '/sante/vivant', server: ['HTTP_HOST' => $host, 'HTTP_X_FORWARDED_HOST' => 200 === $status ? 'pirate.example' : 'payment']);

        self::assertResponseStatusCodeSame($status);
    }
}
