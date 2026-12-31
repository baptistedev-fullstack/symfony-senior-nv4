<?php

namespace App\Tests\Bank;

use App\Application\BankRefused;
use App\Application\BankUnavailable;
use App\Infrastructure\Bank\HttpBank;
use App\Tests\Support\RunsJobs;
use App\Tests\Support\SimulatedBank;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class HttpBankTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use RunsJobs;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    public function testWhatTheBankReceives(): void
    {
        // Un autre fuseau : la demande doit rester la même au caractère près.
        $payment = $this->httpBank()->ask(self::ORDER, 1600, new \DateTimeImmutable('2026-12-28 13:15:00 Europe/Paris'));
        $this->httpBank()->refund(self::ORDER, 'banque-1', 1600);

        self::assertSame(['banque-1', 'http://127.0.0.1:8085/payer/banque-1'], [$payment->id, $payment->url]);
        self::assertSame([
            ['POST http://bank:8080/api/payments', 'pay-'.self::ORDER, '{"reference":"'.self::ORDER.'","amountCents":1600,"expiresAt":"2026-12-28T12:15:00+00:00"}'],
            ['POST http://bank:8080/api/refunds', 'refund-'.self::ORDER, '{"paymentId":"banque-1","amountCents":1600}'],
        ], array_map(static fn (array $request): array => [$request['url'], $request['key'], $request['body']], self::bank()->requests));
        foreach (self::bank()->requests as $request) {
            self::assertSame(['Authorization: Bearer jeton-des-essais'], $request['options']['normalized_headers']['authorization']);
            // Un worker n'attend jamais plus de cinq secondes, et le jeton ne suit aucune redirection.
            self::assertEquals([5, 5, 0], [$request['options']['timeout'], $request['options']['max_duration'], $request['options']['max_redirects']]);
            // Sans mémoire du DNS : une banque redémarrée peut avoir changé d'adresse.
            self::assertSame(0, $request['options']['extra']['curl'][\CURLOPT_DNS_CACHE_TIMEOUT] ?? null);
        }
    }

    /** La réponse s'est perdue : la banque a peut-être ouvert le paiement. La relance doit être la même demande. */
    public function testTheRequestIsSafeToRepeat(): void
    {
        self::mockTime('2026-12-28 12:00:00 UTC');
        self::askable(self::ORDER);
        self::bank()->answers = [SimulatedBank::cut()];
        self::runOneJob('bank_requests');

        self::mockTime('2026-12-28 12:01:00 UTC');
        self::runOneJob('bank_requests');

        [$first, $second] = self::bank()->requests;
        self::assertSame([$first['key'], $first['body']], [$second['key'], $second['body']]);
        self::assertStringContainsString('"expiresAt":"2026-12-28T12:15:00+00:00"', $second['body']);
        self::assertSame(['open'], self::state()->payments);
    }

    /** @param class-string<\Throwable> $error */
    #[TestWith([300, BankUnavailable::class])]
    #[TestWith([302, BankUnavailable::class])]
    #[TestWith([400, BankRefused::class])]
    #[TestWith([401, BankRefused::class])]
    #[TestWith([409, BankRefused::class])]
    #[TestWith([422, BankRefused::class])]
    #[TestWith([429, BankUnavailable::class])]
    #[TestWith([499, BankRefused::class])]
    #[TestWith([500, BankUnavailable::class])]
    #[TestWith([503, BankUnavailable::class])]
    public function testAnErrorIsNamedWithoutTheToken(int $status, string $error): void
    {
        foreach (['ask', 'refund'] as $call) {
            self::bank()->answers = [new JsonMockResponse(['id' => 'banque-1', 'url' => 'http://127.0.0.1:8085/payer/banque-1'], ['http_code' => $status])];
            try {
                $this->call($call);
                self::fail("Erreur $status acceptée.");
            } catch (BankRefused|BankUnavailable $caught) {
                self::assertInstanceOf($error, $caught);
                self::assertStringContainsString((string) $status, $caught->getMessage());
                self::assertStringNotContainsString('jeton-des-essais', (string) $caught);
            }
        }
    }

    /** @return iterable<string, array{string, ResponseInterface}> */
    public static function uselessAnswers(): iterable
    {
        $url = 'http://127.0.0.1:8085/payer/1';
        foreach (['ask', 'refund'] as $call) {
            yield "$call : connexion coupée" => [$call, SimulatedBank::cut()];
            yield "$call : vide" => [$call, new MockResponse('', ['http_code' => 201])];
            yield "$call : page HTML" => [$call, new MockResponse('<html>', ['http_code' => 200])];
            yield "$call : JSON qui n’est pas un objet" => [$call, new MockResponse('12', ['http_code' => 200, 'response_headers' => ['Content-Type: application/json']])];
            yield "$call : sans identifiant" => [$call, new JsonMockResponse(['url' => $url])];
            yield "$call : identifiant vide" => [$call, new JsonMockResponse(['id' => '', 'url' => $url])];
            yield "$call : identifiant trop long" => [$call, new JsonMockResponse(['id' => str_repeat('a', 256), 'url' => $url])];
            yield "$call : identifiant avec un octet nul" => [$call, new JsonMockResponse(['id' => "a\0", 'url' => $url])];
            yield "$call : identifiant suivi d’un saut de ligne" => [$call, new JsonMockResponse(['id' => "a\n", 'url' => $url])];
            yield "$call : identifiant numérique" => [$call, new JsonMockResponse(['id' => 12, 'url' => $url])];
        }
        foreach ([
            'sans adresse' => null,
            'autre hôte' => 'http://pirate.example/payer/1',
            'autre port' => 'http://127.0.0.1:8084/payer/1',
            'autre protocole' => 'https://127.0.0.1:8085/payer/1',
            'script' => 'javascript:alert(1)',
            'l’origine n’est qu’un début de nom' => 'http://127.0.0.1:8085.pirate.example/payer/1',
            'l’origine n’est qu’un identifiant' => 'http://127.0.0.1:8085@pirate.example/payer/1',
            'saut de ligne' => "http://127.0.0.1:8085/payer/1\n",
            'espace' => 'http://127.0.0.1:8085/payer/1 2',
            'démesurée' => 'http://127.0.0.1:8085/'.str_repeat('a', 2000),
            'liste' => [$url],
        ] as $case => $wrong) {
            yield "adresse : $case" => ['ask', new JsonMockResponse(['id' => 'banque-1', 'url' => $wrong])];
        }
    }

    /** On ne sait pas ce que la banque a fait : la demande est répétée, sans danger. */
    #[DataProvider('uselessAnswers')]
    public function testAUselessAnswerMeansUnavailable(string $call, ResponseInterface $answer): void
    {
        self::bank()->answers = [$answer];

        $this->expectException(BankUnavailable::class);
        $this->call($call);
    }

    #[TestWith(['https://banque.example', 'https://banque.example/payer/1'])]
    #[TestWith(['https://banque.example:8443/ici', 'https://banque.example:8443/payer/1'])]
    public function testThePublicAddressDecidesWhereTheCustomerGoes(string $publicUrl, string $url): void
    {
        $bank = new HttpBank(new MockHttpClient(new JsonMockResponse(['id' => '1', 'url' => $url]), 'http://bank:8080'), $publicUrl);

        self::assertSame($url, $bank->ask(self::ORDER, 1600, new \DateTimeImmutable())->url);
    }

    private function call(string $call): void
    {
        'ask' === $call ? $this->httpBank()->ask(self::ORDER, 1600, new \DateTimeImmutable('2026-12-28 12:15:00 UTC')) : $this->httpBank()->refund(self::ORDER, 'banque-1', 1600);
    }

    private function httpBank(): HttpBank
    {
        return self::getContainer()->get(HttpBank::class);
    }
}
