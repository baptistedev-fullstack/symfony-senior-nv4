<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * La banque, appelée comme le feraient Paiement (l'API) et le client (la page).
 */
abstract class BankWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    protected const TOKEN = 'jeton-des-essais';

    protected const ORDER = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';

    protected const SHOP = 'http://127.0.0.1:8084';

    /** Ce qu'un navigateur envoie depuis le site lui-même, avec le jeton CSRF sans état. */
    protected const SAME_SITE = ['HTTP_ORIGIN' => 'http://localhost'];

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        self::mockTime('2026-12-29 11:00:00 UTC');
        $this->client = self::createClient();
        BankDatabase::empty(self::getContainer()->get(Connection::class));
    }

    /**
     * @param array<array-key, mixed>|string|null $body
     * @param array<string, string>               $server
     */
    protected function api(string $method, string $path, array|string|null $body = null, ?string $key = null, ?string $token = self::TOKEN, array $server = []): void
    {
        $server += ['CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        if (null !== $key) {
            $server['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request($method, $path, server: $server, content: \is_array($body) ? json_encode($body, \JSON_THROW_ON_ERROR) : $body);
    }

    /**
     * @return array<mixed>
     */
    protected function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
    }

    /** Un paiement demandé par l'API, qui rend son identifiant. */
    protected function openPayment(string $key = 'pay-1', string $reference = self::ORDER, int $cents = 4600, string $expiresAt = '2026-12-29T11:15:00+00:00'): string
    {
        $this->api('POST', '/api/payments', ['reference' => $reference, 'amountCents' => $cents, 'expiresAt' => $expiresAt], $key);
        self::assertResponseStatusCodeSame(201);

        return $this->json()['id'];
    }

    /** Un clic sur un bouton de la page de paiement. */
    protected function decide(string $paymentId, string $action, ?string $retour = null): void
    {
        $this->client->request('POST', '/payer/'.$paymentId, ['action' => $action, '_token' => 'csrf-token'] + (null === $retour ? [] : ['retour' => $retour]), server: self::SAME_SITE);
    }

    /**
     * @return list<array<string, mixed>> ce que la banque dit de ses paiements
     */
    protected function payments(): array
    {
        $this->api('GET', '/api/payments');

        return array_values($this->json());
    }

    /**
     * @return list<array<string, mixed>> les webhooks à envoyer ou envoyés
     */
    protected function webhooks(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative('SELECT * FROM outgoing_webhook ORDER BY rowid');
    }
}
