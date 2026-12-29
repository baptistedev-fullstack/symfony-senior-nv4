<?php

namespace App\Tests\Web;

use App\Application\FollowOrder;
use App\Domain\RefusalReason;
use App\Domain\Shortage;
use App\Tests\Support\OrderState;
use App\Tests\Support\ShopWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

final class OrderPageTest extends ShopWebTestCase
{
    private const BANK = 'http://127.0.0.1:8085';

    /**
     * Les phrases de la conception, dans « Ce qu'on voit ».
     *
     * @return iterable<string, array{\Closure(FollowOrder, string): void, list<string>, list<string>}>
     */
    public static function states(): iterable
    {
        $ask = static fn (FollowOrder $follow, string $id) => $follow->paymentRequested($id, self::BANK.'/payer/1', new \DateTimeImmutable('2026-12-28 13:32:00 UTC'));
        $paid = static fn (FollowOrder $follow, string $id) => $follow->paid($id);
        $refused = static fn (RefusalReason $reason): \Closure => static fn (FollowOrder $follow, string $id) => $follow->paymentFailed($id, $reason);

        yield 'en vérification' => [static fn () => null, ['⟳ vérification du stock. Rechargez la page.'], []];
        // 13:32 UTC : 14:32 à Paris en hiver.
        yield 'à payer' => [$ask, ['€ 16,00 € à payer avant 14:32', 'Payer'], []];
        yield 'confirmée' => [$paid, ['✓ confirmée'], ['remboursé']];
        yield 'refusée par le stock' => [
            static fn (FollowOrder $follow, string $id) => $follow->stockRefused($id, [new Shortage('TASSE', 2, 1)]),
            ['✗ refusée : il reste 1 « Tasse », vous en demandiez 2'],
            ['Payer'],
        ];
        yield 'paiement refusé' => [$refused(RefusalReason::Declined), ['✗ refusée : paiement refusé'], ['Payer']];
        yield 'délai dépassé' => [$refused(RefusalReason::Expired), ['✗ refusée : délai dépassé'], ['Payer', 'vérification en cours']];
        yield 'banque injoignable' => [$refused(RefusalReason::Unreachable), ['✗ refusée : banque injoignable'], ['Payer']];
        yield 'refusée puis remboursée' => [
            static function (FollowOrder $follow, string $id) use ($refused): void {
                $refused(RefusalReason::Expired)($follow, $id);
                $follow->refunded($id, 1600);
            },
            ['✗ refusée : délai dépassé', '↩ 16,00 € remboursés'],
            [],
        ];
        // Les messages peuvent se croiser : le remboursement peut précéder le refus.
        yield 'remboursée avant le refus' => [
            static fn (FollowOrder $follow, string $id) => $follow->refunded($id, 1600),
            ['⟳ vérification du stock.', '↩ 16,00 € remboursés'],
            [],
        ];
    }

    /**
     * @param \Closure(FollowOrder, string): void $happen
     * @param list<string>                        $shown
     * @param list<string>                        $hidden
     */
    #[DataProvider('states')]
    public function testEachStateIsExplained(\Closure $happen, array $shown, array $hidden): void
    {
        $address = $this->orderedAddress();
        $happen(self::ports()->followOrder, self::order($address)->id);

        $this->client->request('GET', $address);

        self::assertResponseIsSuccessful();
        foreach ($shown as $text) {
            self::assertStringContainsString($text, $this->page());
        }
        foreach ($hidden as $text) {
            self::assertStringNotContainsString($text, $this->page());
        }
    }

    public function testThePayLinkCarriesTheAddressOfTheOrderPage(): void
    {
        $address = $this->askedToPay(self::BANK.'/payer/1');

        self::assertSame(self::BANK.'/payer/1?retour='.rawurlencode('http://127.0.0.1:8084'.$address), $this->client->getCrawler()->selectLink('Payer')->attr('href'));
    }

    /** La banque ne renvoie qu'à l'adresse publique : quel que soit l'hôte par lequel la personne est entrée. */
    public function testTheReturnAddressIsThePublicOneHoweverOneCameIn(): void
    {
        $address = $this->askedToPay(self::BANK.'/payer/1');
        $this->client->request('GET', $address, server: ['HTTP_HOST' => 'localhost:8084']);

        $link = (string) $this->client->getCrawler()->selectLink('Payer')->attr('href');
        self::assertStringEndsWith('?retour='.rawurlencode('http://127.0.0.1:8084'.$address), $link);
    }

    public function testAQueryAlreadyInTheAddressIsKept(): void
    {
        $address = $this->askedToPay(self::BANK.'/payer?id=1');

        self::assertSame(self::BANK.'/payer?id=1&retour='.rawurlencode('http://127.0.0.1:8084'.$address), $this->client->getCrawler()->selectLink('Payer')->attr('href'));
    }

    public function testAfterTheDeadlineThePayLinkIsGone(): void
    {
        $address = $this->askedToPay(self::BANK.'/payer/1');

        // La limite est comprise.
        self::mockTime('2026-12-28 11:45:00 UTC');
        $this->client->request('GET', $address);
        self::assertSelectorExists('main a.button');

        self::mockTime('2026-12-28 11:45:01 UTC');
        $this->client->request('GET', $address);
        self::assertStringContainsString('délai dépassé, vérification en cours', $this->page());
        self::assertStringNotContainsString('à payer', $this->page());
        self::assertSelectorNotExists('main a.button');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignAddresses(): iterable
    {
        yield 'un autre hôte' => ['http://exemple.fr/payer/1'];
        yield 'le même début, un autre hôte' => ['http://127.0.0.1:8085.exemple.fr/payer/1'];
        yield 'le même début, en identifiant' => ['http://127.0.0.1:8085@exemple.fr/payer/1'];
        yield 'un autre port' => ['http://127.0.0.1:80850/payer/1'];
        yield 'sans port' => ['http://127.0.0.1/payer/1'];
        yield 'un autre protocole' => ['https://127.0.0.1:8085/payer/1'];
        yield 'des barres obliques inverses' => ['http://127.0.0.1:8085\\@exemple.fr/payer/1'];
        yield 'du JavaScript' => ['javascript:alert(1)//http://127.0.0.1:8085/'];
        yield 'relative au protocole' => ['//exemple.fr/payer/1'];
        yield 'relative' => ['/payer/1'];
        yield 'une espace devant' => [' http://127.0.0.1:8085/payer/1'];
    }

    #[DataProvider('foreignAddresses')]
    public function testAPaymentUrlFromAnotherSiteIsNotShown(string $url): void
    {
        $this->askedToPay($url);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('16,00 € à payer', $this->page());
        self::assertStringContainsString('Le lien de paiement est inutilisable.', $this->page());
        self::assertSelectorNotExists('main a.button');
        self::assertStringNotContainsString('exemple.fr', (string) $this->client->getResponse()->getContent());
    }

    public function testCancellingTwiceLeadsToTheSamePage(): void
    {
        $address = $this->orderedAddress();
        self::ports()->followOrder->paid(self::order($address)->id);
        $form = $this->client->request('GET', $address)->selectButton('Annuler')->form();

        $this->client->submit($form);
        self::assertResponseRedirects($address, 303);
        $this->client->submit($form);

        self::assertResponseRedirects($address, 303);
        $this->client->followRedirect();
        self::assertStringContainsString('↩ annulée, remboursement en cours', $this->page());
        self::assertSelectorNotExists('button');
        self::assertCount(1, array_keys($this->state()->outbox, 'order.cancelled.v1'));

        self::ports()->followOrder->refunded(self::order($address)->id, 1600);
        $this->client->request('GET', $address);
        self::assertStringContainsString('↩ annulée, 16,00 € remboursés', $this->page());
        self::assertStringNotContainsString('en cours', $this->page());
    }

    public function testCancellingTooLateOrTooSoonIs409(): void
    {
        $address = $this->orderedAddress();
        $this->post($address.'/annuler');
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('Seule une commande confirmée s’annule.', $this->page());
        $this->assertNotKept();
        self::assertStringContainsString('vérification du stock', $this->page());

        self::ports()->followOrder->paid(self::order($address)->id);
        self::mockTime('2026-12-29 11:30:01 UTC');
        $this->client->request('GET', $address);
        self::assertSelectorNotExists('button');
        self::assertStringContainsString('L’annulation n’est plus possible', $this->page());
        $this->post($address.'/annuler');
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('L’annulation n’est possible que pendant 24 heures.', $this->page());
        self::assertSame(['confirmed'], $this->state()->orders);
    }

    public function testTheOrderPageIsNeitherCachedNorIndexed(): void
    {
        $address = $this->orderedAddress();

        $this->client->request('GET', $address);

        $headers = $this->client->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex', $headers->get('X-Robots-Tag'));
        // Ni « Referer » vers la banque, ni « no-referrer » : l'en-tête Origin serait nul, et « Annuler » refusé.
        self::assertSame('same-origin', $headers->get('Referrer-Policy'));
        self::assertSelectorExists('meta[name="robots"][content="noindex"]');
        self::assertFalse($headers->has('Set-Cookie'), 'Ni session ni cookie.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownOrders(): iterable
    {
        yield 'inconnue' => ['C-2222222222222222'];
        yield 'trop courte' => ['C-222'];
        yield 'caractère nul' => ['C-%00'];
        yield 'UTF-8 invalide' => ['%ff%fe'];
        yield 'très longue' => ['C-'.str_repeat('A', 5000)];
    }

    #[DataProvider('unknownOrders')]
    public function testAnUnknownOrderIs404(string $reference): void
    {
        $this->client->request('GET', '/commande/'.$reference);
        self::assertResponseStatusCodeSame(404);

        $this->post('/commande/'.$reference.'/annuler');
        self::assertResponseStatusCodeSame(404);
    }

    /** Une page refusée montre aussi la commande : mêmes en-têtes. */
    private function assertNotKept(): void
    {
        $headers = $this->client->getResponse()->headers;
        self::assertTrue($headers->hasCacheControlDirective('no-store'));
        self::assertSame('noindex', $headers->get('X-Robots-Tag'));
        self::assertSame('same-origin', $headers->get('Referrer-Policy'));
    }

    public function testARefusedCancellationIsNotCachedEither(): void
    {
        $address = $this->orderedAddress();

        $this->client->request('POST', $address.'/annuler', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://pirate.example', 'HTTP_REFERER' => 'http://pirate.example/']);

        self::assertResponseStatusCodeSame(422);
        $this->assertNotKept();
    }

    private function askedToPay(string $url): string
    {
        $address = $this->orderedAddress();
        self::ports()->followOrder->paymentRequested(self::order($address)->id, $url, new \DateTimeImmutable('2026-12-28 11:45:00 UTC'));
        $this->client->request('GET', $address);

        return $address;
    }

    private function state(): OrderState
    {
        return OrderState::read(self::getContainer()->get(Connection::class));
    }
}
