<?php

namespace App\Tests\Web;

use App\Tests\Support\OrderState;
use App\Tests\Support\ShopWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;

final class ShopPageTest extends ShopWebTestCase
{
    public function testTheFourProductsAreOfferedWithTheirPrices(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        foreach (['Théière 30,00 €', 'Tasse 8,00 €', 'Boîte à thé 12,50 €', 'Infuseur 6,90 €'] as $product) {
            self::assertStringContainsString($product, $this->page());
        }
        self::assertSelectorCount(4, 'input[name^="quantities["]');
        self::assertSelectorExists('label[for="email"]');
    }

    /** Sans « no-store » : le retour arrière doit montrer le même formulaire, donc le même identifiant. */
    public function testEachFormHasItsOwnIdentifierAndCanBeReturnedTo(): void
    {
        $first = $this->client->request('GET', '/')->filter('input[name="form_id"]')->attr('value');
        self::assertFalse($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $second = $this->client->request('GET', '/')->filter('input[name="form_id"]')->attr('value');

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $first);
        self::assertNotSame($first, $second);
    }

    public function testOrderingLeadsToAPageBeingChecked(): void
    {
        $address = $this->orderedAddress();

        self::assertMatchesRegularExpression('#^/commande/C-[2-9A-Z]{16}$#', $address);
        $this->client->followRedirect();
        self::assertStringContainsString('⟳ vérification du stock. Rechargez la page.', $this->page());
        self::assertStringContainsString('Commande '.basename($address), $this->page());
        self::assertStringContainsString('2 × 8,00 € 16,00 €', $this->page());
        self::assertStringContainsString('Total 16,00 €', $this->page());
        self::assertSelectorNotExists('button');
        self::assertSame(['order.placed.v1', 'order.contact.v1'], $this->state()->outbox);
    }

    public function testGoingBackAndOrderingAgainShowsTheSameOrder(): void
    {
        $form = $this->client->request('GET', '/')->selectButton('Commander')->form(['quantities[TASSE]' => '2', 'email' => 'lea@exemple.fr']);

        $this->client->submit($form);
        $first = [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Location')];
        // Le retour arrière, une autre quantité, puis un nouveau clic.
        $form['quantities[TASSE]'] = '9';
        $this->client->submit($form);

        self::assertSame(303, $first[0]);
        self::assertSame($first, [$this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('Location')]);
        self::assertCount(1, $this->state()->orders);
        self::assertCount(2, $this->state()->outbox);
    }

    /** Commander, revenir en arrière, se tromper dans l'email, corriger : toujours la même commande. */
    public function testAMistakeAfterGoingBackStillShowsTheSameOrder(): void
    {
        $form = $this->client->request('GET', '/')->selectButton('Commander')->form(['quantities[TASSE]' => '2', 'email' => 'lea@exemple.fr']);
        $this->client->submit($form);
        $first = (string) $this->client->getResponse()->headers->get('Location');

        $form['email'] = 'lea@exemple';
        $refused = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $this->client->submit($refused->selectButton('Commander')->form(['email' => 'lea@exemple.fr']));

        self::assertResponseRedirects($first, 303);
        self::assertSame(['order.placed.v1', 'order.contact.v1'], $this->state()->outbox);
    }

    /**
     * Le site piégé choisit un identifiant et la victime renvoie la page affichée : sa commande ne doit pas se ranger
     * sous cet identifiant, sinon celui qui le connaît la retrouve.
     */
    public function testAForeignSiteCannotChooseTheIdentifierOfTheVictimsOrder(): void
    {
        $shown = $this->foreignPost(['email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1']]);
        self::assertNotSame(self::FORM, $shown->filter('input[name="form_id"]')->attr('value'));

        $this->client->submit($shown->selectButton('Commander')->form(['email' => 'lea@exemple.fr', 'quantities[TASSE]' => '1']));
        self::assertResponseStatusCodeSame(303);
        $victim = (string) $this->client->getResponse()->headers->get('Location');

        $this->post('/commander', ['form_id' => self::FORM, 'email' => 'pirate@exemple.fr', 'quantities' => ['TASSE' => '1']]);

        self::assertNotSame($victim, $this->client->getResponse()->headers->get('Location'));
    }

    /** Reprises, ces valeurs feraient commander à la victime ce que l'autre site a choisi, à l'adresse qu'il a choisie. */
    public function testNothingFromAForeignPostIsShownAgain(): void
    {
        $shown = $this->foreignPost(['email' => 'pirate@exemple.fr', 'quantities' => ['TASSE' => '9', 'THEIERE' => 'abc']]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Cet envoi n’a pas pu être vérifié', $this->page());
        self::assertSame(['', '', '', '', ''], $shown->filter('input[name^="quantities["], input[name="email"]')->extract(['value']));
        foreach (['pirate', 'abc', self::FORM] as $foreign) {
            self::assertStringNotContainsString($foreign, (string) $this->client->getResponse()->getContent());
        }
    }

    public function testAForeignPostWithAUsedIdentifierNeverLeadsToTheOrder(): void
    {
        $this->post('/commander', ['form_id' => self::FORM, 'email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1']]);
        self::assertResponseStatusCodeSame(303);

        $shown = $this->foreignPost(['email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1']]);

        self::assertResponseStatusCodeSame(422);
        self::assertFalse($this->client->getResponse()->headers->has('Location'));
        self::assertNotSame(self::FORM, $shown->filter('input[name="form_id"]')->attr('value'));
        self::assertStringNotContainsString('C-', (string) $this->client->getResponse()->getContent());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function foreignPost(array $fields): Crawler
    {
        return $this->client->request('POST', '/commander', ['form_id' => self::FORM, '_token' => 'csrf-token'] + $fields, server: ['HTTP_ORIGIN' => 'http://pirate.example', 'HTTP_REFERER' => 'http://pirate.example/']);
    }

    /**
     * PHP ne lit que les 1000 premiers champs : le début d'un tel envoi passerait pour une commande.
     */
    public function testAFormWithTooManyFieldsIsRefused(): void
    {
        $this->post('/commander', ['form_id' => self::FORM, 'email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1'], 'more' => array_fill(0, 60, 'x')]);

        self::assertResponseStatusCodeSame(400);
        self::assertSame([], $this->state()->orders);
    }

    /**
     * Annoncée ou non, la taille d'un envoi est bornée.
     *
     * @param array<string, string> $server
     */
    #[TestWith([['CONTENT_LENGTH' => '16385'], null])]
    #[TestWith([[], 16385])]
    public function testATooBigFormIsRefused(array $server, ?int $length): void
    {
        $this->client->request('POST', '/commander', ['form_id' => self::FORM, 'email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1'], '_token' => 'csrf-token'], server: $server + self::SAME_SITE, content: null === $length ? null : str_repeat('a', $length));

        self::assertResponseStatusCodeSame(413);
        self::assertSame([], $this->state()->orders);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function badForms(): iterable
    {
        $email = ['email' => 'lea@exemple.fr'];
        $valid = $email + ['form_id' => self::FORM];

        yield 'aucun produit' => [$valid + ['quantities' => ['TASSE' => '', 'THEIERE' => '0']], 'Choisissez au moins un article.'];
        yield 'aucun champ de quantité' => [$valid, 'Choisissez au moins un article.'];
        yield 'quantités en texte' => [$valid + ['quantities' => '2'], 'Choisissez au moins un article.'];
        yield 'onze' => [$valid + ['quantities' => ['TASSE' => '11']], 'De 1 à 10 exemplaires par article.'];
        yield 'moins un' => [$valid + ['quantities' => ['TASSE' => '-1']], 'De 1 à 10 exemplaires par article.'];
        yield 'des lettres' => [$valid + ['quantities' => ['TASSE' => 'abc']], 'De 1 à 10 exemplaires par article.'];
        yield 'un nombre à virgule' => [$valid + ['quantities' => ['TASSE' => '1.5']], 'De 1 à 10 exemplaires par article.'];
        yield 'un tableau' => [$valid + ['quantities' => ['TASSE' => ['1']]], 'De 1 à 10 exemplaires par article.'];
        yield 'UTF-8 invalide' => [$valid + ['quantities' => ['TASSE' => "\xff"]], 'De 1 à 10 exemplaires par article.'];
        yield 'produit inconnu' => [$valid + ['quantities' => ['TASSE' => '1', 'CAFETIERE' => '1']], 'Un des articles demandés n’est pas en vente.'];
        yield 'sans identifiant de formulaire' => [$email + ['quantities' => ['TASSE' => '1']], 'Cette page n’est plus à jour. Envoyez de nouveau le formulaire.'];
        yield 'identifiant mal formé' => [$email + ['quantities' => ['TASSE' => '1'], 'form_id' => 'abc'], 'Cette page n’est plus à jour.'];
        yield 'identifiant en tableau' => [$email + ['quantities' => ['TASSE' => '1'], 'form_id' => [self::FORM]], 'Cette page n’est plus à jour.'];
        yield 'email en tableau' => [['form_id' => self::FORM, 'email' => ['lea@exemple.fr'], 'quantities' => ['TASSE' => '1']], 'Saisissez une seule adresse email'];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('badForms')]
    public function testABadFormIsRefusedAndKept(array $fields, string $message): void
    {
        $this->post('/commander', $fields);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, $this->page());
        self::assertSame([], $this->state()->orders);
        self::assertSame([], $this->state()->outbox);
        $crawler = $this->client->getCrawler();
        $typed = \is_array($fields['quantities'] ?? null) ? ($fields['quantities']['TASSE'] ?? '') : '';
        self::assertSame(\is_string($typed) ? mb_scrub($typed) : '', $crawler->filter('#quantity-TASSE')->attr('value'));
        self::assertSame(\is_string($fields['email'] ?? null) ? $fields['email'] : '', $crawler->filter('#email')->attr('value'));
        // Un identifiant bien formé est gardé ; sinon le serveur en crée un, et un nouvel envoi peut réussir.
        $shown = (string) $crawler->filter('input[name="form_id"]')->attr('value');
        if (self::FORM === ($fields['form_id'] ?? null)) {
            self::assertSame(self::FORM, $shown);
        } else {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $shown);
        }
    }

    public function testAnErrorIsTiedToTheFieldToCorrect(): void
    {
        $this->post('/commander', ['form_id' => self::FORM, 'email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '11', 'THEIERE' => '1']]);

        self::assertSelectorExists('#quantity-TASSE[aria-invalid="true"][aria-describedby="quantities-error"]');
        self::assertSelectorNotExists('#quantity-THEIERE[aria-invalid]');
        self::assertSelectorExists('#quantities-error[role="alert"]');
        self::assertSelectorNotExists('#email[aria-invalid]');

        $this->post('/commander', ['form_id' => self::FORM, 'email' => 'lea', 'quantities' => ['TASSE' => '1']]);

        self::assertSelectorExists('#email[aria-invalid="true"][aria-describedby="email-error"]');
        self::assertSelectorExists('#email-error[role="alert"]');
        self::assertSelectorNotExists('#quantity-TASSE[aria-invalid]');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function emails(): iterable
    {
        yield 'entourée d’espaces' => [' Lea@Exemple.fr ', true];
        // 254 octets : la partie avant « @ » en compte au plus 64, et chaque partie du domaine 63.
        yield 'la plus longue' => [str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 58).'.fr', true];
        yield 'un octet de trop' => [str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 59).'.fr', false];
        yield 'vide' => ['', false];
        yield 'sans arobase' => ['lea', false];
        yield 'sans domaine complet' => ['lea@exemple', false];
        yield 'deux adresses' => ['lea@exemple.fr, tom@exemple.fr', false];
        yield 'deux adresses, point-virgule' => ['lea@exemple.fr;tom@exemple.fr', false];
        yield 'deux adresses entre guillemets' => ['"lea@exemple.fr,tom"@exemple.fr', false];
        yield 'avec un nom' => ['Léa <lea@exemple.fr>', false];
        yield 'retour à la ligne à la fin' => ["lea@exemple.fr\n", false];
        yield 'retour à la ligne au milieu' => ["lea@exemple.fr\r\nBcc: tom@exemple.fr", false];
        yield 'caractère nul' => ["lea@exemple.fr\0", false];
        yield 'UTF-8 invalide' => ["\xff@exemple.fr", false];
    }

    #[DataProvider('emails')]
    public function testEmail(string $typed, bool $accepted): void
    {
        $this->post('/commander', ['form_id' => self::FORM, 'email' => $typed, 'quantities' => ['TASSE' => '1']]);

        self::assertResponseStatusCodeSame($accepted ? 303 : 422);
        self::assertCount($accepted ? 1 : 0, $this->state()->orders);
        if ($accepted) {
            $headers = self::getContainer()->get(Connection::class)->fetchFirstColumn("SELECT body FROM messenger_messages WHERE queue_name = 'outbox' ORDER BY id");
            self::assertSame(trim($typed, ' '), json_decode($headers[1], true, flags: \JSON_THROW_ON_ERROR)['email']);
        }
    }

    #[TestWith(['/commander'])]
    #[TestWith(['/commande/C-2222222222222222/annuler'])]
    public function testAPostFromAnotherSiteIsRefused(string $path): void
    {
        if (str_ends_with($path, 'annuler')) {
            $address = $this->orderedAddress();
            self::ports()->followOrder->paid(self::order($address)->id);
            $path = $address.'/annuler';
        }
        $before = $this->state();

        // Le « Referer » est écrit, sinon le navigateur de test garde le nôtre.
        $this->client->request('POST', $path, ['_token' => 'csrf-token', 'form_id' => self::FORM, 'email' => 'lea@exemple.fr', 'quantities' => ['TASSE' => '1']], server: ['HTTP_ORIGIN' => 'http://pirate.example', 'HTTP_REFERER' => 'http://pirate.example/']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Cet envoi n’a pas pu être vérifié', $this->page());
        self::assertEquals($before, $this->state());
    }

    private function state(): OrderState
    {
        return OrderState::read(self::getContainer()->get(Connection::class));
    }
}
