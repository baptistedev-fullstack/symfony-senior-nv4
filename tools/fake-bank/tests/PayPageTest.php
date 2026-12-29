<?php

namespace App\Tests;

use App\Tests\Support\BankWebTestCase;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class PayPageTest extends BankWebTestCase
{
    private const ORDER_PAGE = self::SHOP.'/commande/C-23456789ABCDEFGH';

    public function testThePageSaysThatNoMoneyIsReal(): void
    {
        $id = $this->openPayment();

        $this->client->request('GET', '/payer/'.$id);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.banner', 'Banque simulée : aucun argent réel');
        self::assertSelectorTextContains('main', "46,00\u{00A0}€");
        self::assertSelectorTextContains('main', '12:15');
        self::assertSame(['pay', 'decline', 'late'], $this->client->getCrawler()->filter('button[name="action"]')->each(static fn ($button): ?string => $button->attr('value')));
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Referrer-Policy', 'same-origin');
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
        // La boutique est ajoutée à « form-action » : sinon le navigateur bloquerait la redirection après le clic.
        self::assertStringContainsString("form-action 'self' ".self::SHOP, (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    /**
     * Le serveur ne pose sa politique que si la page n'en a pas : deux en-têtes se cumuleraient, et la redirection vers
     * la boutique serait bloquée. Si ce test échoue après un changement du Caddyfile, reconstruire l'image.
     */
    public function testTheServerKeepsThePolicyOfThePaymentPage(): void
    {
        self::assertStringContainsString('?Content-Security-Policy', (string) file_get_contents('/etc/frankenphp/Caddyfile'));
    }

    public function testAnUnknownPaymentIsNotFound(): void
    {
        $this->client->request('GET', '/payer/7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b9999');
        self::assertResponseStatusCodeSame(404);

        $this->decide('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b9999', 'pay');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAPaymentIsDecidedOnce(): void
    {
        $id = $this->openPayment();

        $this->decide($id, 'pay');
        self::assertResponseStatusCodeSame(303);
        $this->decide($id, 'decline');
        self::assertResponseStatusCodeSame(303);
        $this->decide($id, 'late');

        self::assertSame('paid', $this->payments()[0]['status']);
        self::assertSame(['payment.paid'], array_column($this->webhooks(), 'type'));
        $this->client->request('GET', '/payer/'.$id);
        self::assertSelectorTextContains('main', 'Paiement encaissé');
        self::assertSelectorNotExists('button');
    }

    public function testWithoutAShopAddressTheBankShowsTheResult(): void
    {
        $id = $this->openPayment();

        $this->decide($id, 'decline');

        self::assertResponseRedirects('/payer/'.$id, 303);
        $this->client->followRedirect();
        self::assertSelectorTextContains('main', 'Paiement refusé');
        self::assertSelectorNotExists('main a');
    }

    public function testTheCustomerGoesBackToTheShop(): void
    {
        $id = $this->openPayment();
        $this->client->request('GET', '/payer/'.$id.'?retour='.rawurlencode(self::ORDER_PAGE));
        self::assertSame(self::ORDER_PAGE, $this->client->getCrawler()->filter('input[name="retour"]')->attr('value'));

        $this->client->submitForm('Payer', serverParameters: self::SAME_SITE);

        self::assertResponseRedirects(self::ORDER_PAGE, 303);
        // Revenu sur la page déjà réglée : un lien ramène à la boutique.
        $this->client->request('GET', '/payer/'.$id.'?retour='.rawurlencode(self::ORDER_PAGE));
        self::assertSame(self::ORDER_PAGE, $this->client->getCrawler()->filter('main a')->attr('href'));
    }

    /**
     * Le navigateur est envoyé là, et nulle part ailleurs.
     *
     * @return iterable<string, array{string}>
     */
    public static function trappedAddresses(): iterable
    {
        yield 'un autre site' => ['https://pirate.example/commande'];
        yield 'la boutique en préfixe d’un nom' => [self::SHOP.'.pirate.example/'];
        yield 'la boutique en nom d’utilisateur' => [self::SHOP.'@pirate.example/'];
        yield 'un identifiant devant la boutique' => ['http://pirate@127.0.0.1:8084/'];
        yield 'un mot de passe devant la boutique' => ['http://:secret@127.0.0.1:8084/'];
        yield 'sans protocole' => ['//pirate.example'];
        yield 'un chemin seul' => ['/commande/C-23456789ABCDEFGH'];
        yield 'javascript' => ['javascript:alert(1)'];
        yield 'javascript devant la boutique' => ['javascript:'.self::SHOP];
        yield 'des données' => ['data:text/html,a'];
        yield 'un autre port' => ['http://127.0.0.1:8085/'];
        yield 'un port qui commence pareil' => ['http://127.0.0.1:80840/'];
        yield 'sans port' => ['http://127.0.0.1/'];
        yield 'un autre protocole' => ['https://127.0.0.1:8084/'];
        yield 'un autre nom pour la machine' => ['http://localhost:8084/'];
        yield 'des barres inversées' => ['http:\\\\pirate.example\\'];
        yield 'un retour à la ligne' => [self::SHOP."/a\r\nSet-Cookie: a=b"];
        yield 'un retour à la ligne dans l’hôte' => ["http://127.0.0.1:8084\n.pirate.example/"];
        yield 'une tabulation' => ["http://127.0.0.1:80\t84/"];
        yield 'un espace devant' => [' '.self::SHOP.'/'];
        yield 'trop long' => [self::SHOP.'/'.str_repeat('a', 2000)];
        yield 'vide' => [''];
    }

    #[DataProvider('trappedAddresses')]
    public function testTheReturnAddressMustBeTheShop(string $address): void
    {
        $id = $this->openPayment();

        $this->client->request('GET', '/payer/'.$id.'?retour='.rawurlencode($address));
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name="retour"]');

        $this->decide($id, 'pay', $address);
        self::assertResponseRedirects('/payer/'.$id, 303);
    }

    /** L'adresse suivie est celle que le navigateur lirait, réécrite. */
    #[TestWith(['HTTP://127.0.0.1:8084/commande', self::SHOP.'/commande'])]
    #[TestWith([self::SHOP, self::SHOP.'/'])]
    #[TestWith([self::SHOP.'\\\\pirate.example', self::SHOP.'//pirate.example'])]
    #[TestWith([self::SHOP.'//pirate.example', self::SHOP.'//pirate.example'])]
    public function testTheShopAddressIsRewritten(string $address, string $followed): void
    {
        $id = $this->openPayment();

        $this->decide($id, 'pay', $address);

        self::assertResponseRedirects($followed, 303);
    }

    public function testAnAddressSentAsAnArrayIsIgnored(): void
    {
        $id = $this->openPayment();

        $this->client->request('GET', '/payer/'.$id.'?retour[]=a');
        self::assertResponseIsSuccessful();

        $this->client->request('POST', '/payer/'.$id, ['action' => 'pay', '_token' => 'csrf-token', 'retour' => ['a']], server: self::SAME_SITE);
        self::assertResponseRedirects('/payer/'.$id, 303);
    }

    /** La référence de la commande est dans l'adresse de retour : elle ne va ni en base, ni dans un journal. */
    public function testTheReturnAddressIsNeitherStoredNorLogged(): void
    {
        $id = $this->openPayment();
        $this->client->disableReboot();
        $log = self::getContainer()->get(TestHandler::class);
        $log->clear();

        $this->client->request('GET', '/payer/'.$id.'?retour='.rawurlencode(self::ORDER_PAGE));
        $this->client->request('PUT', '/payer/'.$id.'?retour='.rawurlencode(self::ORDER_PAGE));
        $this->client->request('GET', '/payer/'.$id.'?retour='.rawurlencode('https://pirate.example/?secret=abc123'));
        $this->decide($id, 'pay', self::ORDER_PAGE);

        $written = implode("\n", array_map(static fn (LogRecord $record): string => $record->message.' '.json_encode($record->context, \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_UNESCAPED_SLASHES), $log->getRecords()));
        self::assertStringContainsString('app_pay', $written);
        self::assertStringNotContainsString('23456789ABCDEFGH', $written);
        self::assertStringNotContainsString('abc123', $written);

        $connection = self::getContainer()->get(Connection::class);
        foreach (['bank_payment', 'outgoing_webhook'] as $table) {
            self::assertStringNotContainsString('commande', json_encode($connection->fetchAllAssociative('SELECT * FROM '.$table), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        }
    }

    public function testAForeignPostDecidesNothing(): void
    {
        $id = $this->openPayment();

        $this->client->request('POST', '/payer/'.$id, ['action' => 'pay', '_token' => 'csrf-token', 'retour' => self::ORDER_PAGE], server: ['HTTP_ORIGIN' => 'https://pirate.example', 'HTTP_REFERER' => 'https://pirate.example/']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'n’a pas pu être vérifié');
        // Rien d'un envoi non vérifié n'est repris.
        self::assertSelectorNotExists('input[name="retour"]');
        self::assertSame('pending', $this->payments()[0]['status']);
        self::assertSame([], $this->webhooks());
    }

    public function testAnUnknownActionDecidesNothing(): void
    {
        $id = $this->openPayment();

        $this->decide($id, 'offrir');

        self::assertResponseStatusCodeSame(422);
        self::assertSame('pending', $this->payments()[0]['status']);
    }
}
