<?php

namespace App\Tests\Web;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Le mode worker garde l'application en mémoire : une connexion gardée avec elle serait peut-être coupée à la requête
 * suivante, sans que rien ne le dise avant l'erreur.
 */
final class ConnectionReleaseTest extends WebTestCase
{
    public function testTheConnectionIsReleasedAfterEachResponse(): void
    {
        $client = self::createClient();

        // L'adresse locale : un hôte que les deux services acceptent.
        $client->request('GET', 'http://127.0.0.1/sante/pret');

        self::assertResponseIsSuccessful();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        self::assertFalse($connection->isConnected());
    }
}
