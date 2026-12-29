<?php

namespace App\Tests\Support;

use App\Domain\Order;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * La boutique, visitée comme le ferait une personne. Le Stock et le Paiement répondent par les cas d'usage.
 */
abstract class ShopWebTestCase extends WebTestCase
{
    use ClockSensitiveTrait;

    /** Ce qu'un navigateur envoie depuis le site lui-même, avec le jeton CSRF sans état. */
    protected const SAME_SITE = ['HTTP_ORIGIN' => 'http://localhost'];

    protected const FORM = '7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b0001';

    protected KernelBrowser $client;

    protected function setUp(): void
    {
        // Midi et demi à Paris.
        self::mockTime('2026-12-28 11:30:00 UTC');
        $this->client = self::createClient();
    }

    /** Commande deux tasses, à 16,00 €, par le formulaire, et rend l'adresse de la page de commande. */
    protected function orderedAddress(): string
    {
        $this->client->request('GET', '/');
        $this->client->submitForm('Commander', ['quantities[TASSE]' => '2', 'email' => 'lea@exemple.fr']);
        self::assertResponseStatusCodeSame(303);

        return (string) $this->client->getResponse()->headers->get('Location');
    }

    protected static function ports(): Ports
    {
        return self::getContainer()->get(Ports::class);
    }

    protected static function order(string $address): Order
    {
        return (self::ports()->viewOrder)(basename($address));
    }

    /**
     * Un envoi écrit à la main, tel qu'un navigateur le ferait depuis le site.
     *
     * @param array<string, mixed> $fields
     */
    protected function post(string $path, array $fields = []): void
    {
        $this->client->request('POST', $path, $fields + ['_token' => 'csrf-token'], server: self::SAME_SITE);
    }

    /** Le texte de la page, les espaces insécables remplacés. */
    protected function page(): string
    {
        return str_replace(["\u{00A0}", "\u{202F}"], ' ', $this->client->getCrawler()->filter('main')->text());
    }
}
