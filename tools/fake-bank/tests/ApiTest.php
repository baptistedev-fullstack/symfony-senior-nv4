<?php

namespace App\Tests;

use App\Bank;
use App\Tests\Support\BankWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

final class ApiTest extends BankWebTestCase
{
    private const PAYMENT = ['reference' => self::ORDER, 'amountCents' => 4600, 'expiresAt' => '2026-12-29T11:15:00+00:00'];

    #[TestWith(['POST', '/api/payments', null])]
    #[TestWith(['POST', '/api/refunds', null])]
    #[TestWith(['GET', '/api/payments', null])]
    #[TestWith(['GET', '/api/payments', 'un-autre-jeton'])]
    #[TestWith(['GET', '/api/payments', ''])]
    public function testTheApiNeedsTheToken(string $method, string $path, ?string $token): void
    {
        $this->api($method, $path, self::PAYMENT, 'pay-1', $token);

        self::assertResponseStatusCodeSame(401);
        self::assertResponseHeaderSame('WWW-Authenticate', 'Bearer');
        self::assertArrayHasKey('error', $this->json());
        $this->api('GET', '/api/payments');
        self::assertSame([], $this->json());
    }

    public function testTheTokenAloneIsNotEnoughWithoutBearer(): void
    {
        $this->api('GET', '/api/payments', token: null, server: ['HTTP_AUTHORIZATION' => self::TOKEN]);

        self::assertResponseStatusCodeSame(401);
    }

    public function testTheSameKeyGivesTheSamePayment(): void
    {
        $this->api('POST', '/api/payments', self::PAYMENT, 'pay-1', server: ['HTTP_HOST' => 'bank:8080']);
        self::assertResponseStatusCodeSame(201);
        $first = $this->json();
        // L'adresse est celle que le navigateur voit, pas celle par laquelle Paiement a appelé.
        self::assertSame('http://127.0.0.1:8085/payer/'.$first['id'], $first['url']);
        self::assertSame(['id', 'url'], array_keys($first));

        // La même demande, écrite autrement : une relance, après une réponse perdue.
        self::mockTime('+1 minute');
        $this->api('POST', '/api/payments', ['expiresAt' => '2026-12-29T11:15:00Z'] + self::PAYMENT, 'pay-1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $this->json());
        self::assertCount(1, $this->payments());
    }

    /**
     * @param array<string, mixed> $change
     */
    #[TestWith([['amountCents' => 4601]])]
    #[TestWith([['reference' => 'autre']])]
    #[TestWith([['expiresAt' => '2026-12-29T11:15:01+00:00']])]
    public function testTheSameKeyWithAnotherBodyIsRefused(array $change): void
    {
        $this->openPayment('pay-1');

        $this->api('POST', '/api/payments', $change + self::PAYMENT, 'pay-1');

        self::assertResponseStatusCodeSame(409);
        self::assertSame([['reference' => self::ORDER, 'status' => 'pending', 'paidCents' => 0, 'refundedCents' => 0]], $this->payments());
    }

    /** Avec un délai court, la relance peut arriver après la date limite : elle est acceptée. */
    public function testADeadlineAlreadyPassedIsAccepted(): void
    {
        $this->openPayment(expiresAt: '2026-12-29T10:00:00+00:00');
    }

    /** Les bornes comptent en UTC, et le paiement reste lisible jusqu'à la dernière. */
    #[TestWith(['2000-01-01T00:00:00Z'])]
    #[TestWith(['1999-12-31T23:59:00-00:01'])]
    #[TestWith(['2100-12-31T23:59:59Z'])]
    #[TestWith(['2101-01-01T00:00:00+00:01'])]
    public function testADeadlineAtTheLimitsIsAccepted(string $expiresAt): void
    {
        $id = $this->openPayment(expiresAt: $expiresAt);

        $this->decide($id, 'late');
        self::getContainer()->get(Bank::class)->collectLatePayments();

        $this->client->request('GET', '/payer/'.$id);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->payments());
    }

    /**
     * @return iterable<string, array{array<mixed>|string, ?string, int}>
     */
    public static function invalidRequests(): iterable
    {
        yield 'sans clé' => [self::PAYMENT, null, 400];
        yield 'clé vide' => [self::PAYMENT, '', 400];
        yield 'clé trop longue' => [self::PAYMENT, str_repeat('a', 191), 400];
        yield 'pas du JSON' => ['{', 'pay-1', 400];
        yield 'pas un objet' => ['"a"', 'pay-1', 400];
        yield 'référence absente' => [['amountCents' => 1, 'expiresAt' => '2026-12-29T11:15:00Z'], 'pay-1', 422];
        yield 'référence vide' => [['reference' => ''] + self::PAYMENT, 'pay-1', 422];
        yield 'référence trop longue' => [['reference' => str_repeat('a', 101)] + self::PAYMENT, 'pay-1', 422];
        yield 'montant nul' => [['amountCents' => 0] + self::PAYMENT, 'pay-1', 422];
        yield 'montant en texte' => [['amountCents' => '4600'] + self::PAYMENT, 'pay-1', 422];
        yield 'montant à virgule' => [['amountCents' => 46.5] + self::PAYMENT, 'pay-1', 422];
        yield 'montant démesuré' => [['amountCents' => 100_000_001] + self::PAYMENT, 'pay-1', 422];
        yield 'date sans fuseau' => [['expiresAt' => '2026-12-29T11:15:00'] + self::PAYMENT, 'pay-1', 422];
        yield 'date impossible' => [['expiresAt' => '2026-02-30T11:15:00Z'] + self::PAYMENT, 'pay-1', 422];
        yield 'fuseau impossible' => [['expiresAt' => '2026-01-01T00:00:00+99:99'] + self::PAYMENT, 'pay-1', 422];
        yield 'heure impossible' => [['expiresAt' => '2026-01-01T99:00:00Z'] + self::PAYMENT, 'pay-1', 422];
        yield 'minuit écrit 24 h' => [['expiresAt' => '2026-01-01T24:00:00Z'] + self::PAYMENT, 'pay-1', 422];
        yield 'après l’an 9999, une fois en UTC' => [['expiresAt' => '9999-12-31T23:59:59-23:00'] + self::PAYMENT, 'pay-1', 422];
        yield 'dernière seconde de l’an 9999' => [['expiresAt' => '9999-12-31T23:59:59Z'] + self::PAYMENT, 'pay-1', 422];
        yield 'avant 2000' => [['expiresAt' => '1999-12-31T23:59:59Z'] + self::PAYMENT, 'pay-1', 422];
        yield 'après 2100' => [['expiresAt' => '2101-01-01T00:00:00Z'] + self::PAYMENT, 'pay-1', 422];
        yield 'avant 2000 une fois en UTC' => [['expiresAt' => '2000-01-01T00:00:00+00:01'] + self::PAYMENT, 'pay-1', 422];
        yield 'après 2100 une fois en UTC' => [['expiresAt' => '2100-12-31T23:59:59-00:01'] + self::PAYMENT, 'pay-1', 422];
        yield 'date en toutes lettres' => [['expiresAt' => 'tomorrow'] + self::PAYMENT, 'pay-1', 422];
    }

    /**
     * @param array<mixed>|string $body
     */
    #[DataProvider('invalidRequests')]
    public function testAnInvalidPaymentRequestIsRefused(array|string $body, ?string $key, int $status): void
    {
        $this->api('POST', '/api/payments', $body, $key);

        self::assertResponseStatusCodeSame($status);
        self::assertArrayHasKey('error', $this->json());
        self::assertSame([], $this->payments());
    }

    public function testRefundingTwiceWithOneKeyRefundsOnce(): void
    {
        $id = $this->paidPayment();

        $this->refund($id, 4600, 'refund-1');
        self::assertResponseStatusCodeSame(201);
        $first = $this->json();
        self::assertSame(['id'], array_keys($first));
        $this->refund($id, 4600, 'refund-1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $this->json());
        self::assertSame([['reference' => self::ORDER, 'status' => 'paid', 'paidCents' => 4600, 'refundedCents' => 4600]], $this->payments());
    }

    public function testNeverMoreRefundedThanCollected(): void
    {
        $id = $this->paidPayment();
        $this->refund($id, 4601, 'refund-1');
        self::assertResponseStatusCodeSame(422);

        $this->refund($id, 4000, 'refund-2');
        self::assertResponseStatusCodeSame(201);
        $this->refund($id, 601, 'refund-3');
        self::assertResponseStatusCodeSame(422);
        $this->refund($id, 600, 'refund-4');
        self::assertResponseStatusCodeSame(201);

        self::assertSame(4600, $this->payments()[0]['refundedCents']);
    }

    public function testARefundKeyWithAnotherBodyIsRefused(): void
    {
        $id = $this->paidPayment();
        $this->refund($id, 100, 'refund-1');

        $this->refund($id, 200, 'refund-1');

        self::assertResponseStatusCodeSame(409);
        self::assertSame(100, $this->payments()[0]['refundedCents']);
    }

    #[TestWith([null])]
    #[TestWith(['decline'])]
    #[TestWith(['late'])]
    public function testOnlyCollectedMoneyIsRefunded(?string $action): void
    {
        $id = $this->openPayment();
        if (null !== $action) {
            $this->decide($id, $action);
        }

        $this->refund($id, 4600, 'refund-1');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->payments()[0]['refundedCents']);
    }

    public function testRefundingAnUnknownPaymentIsRefused(): void
    {
        $this->refund('7f1c3c1e-6a53-4a8e-9a55-1f0d0f3b9999', 4600, 'refund-1');

        self::assertResponseStatusCodeSame(422);
    }

    /**
     * @param array<string, mixed> $body
     */
    #[TestWith([['amountCents' => 4600]])]
    #[TestWith([['paymentId' => 12, 'amountCents' => 4600]])]
    #[TestWith([['paymentId' => 'a', 'amountCents' => -1]])]
    public function testAnInvalidRefundIsRefused(array $body): void
    {
        $this->api('POST', '/api/refunds', $body, 'refund-1');

        self::assertResponseStatusCodeSame(422);
    }

    private function paidPayment(): string
    {
        $id = $this->openPayment();
        $this->decide($id, 'pay');

        return $id;
    }

    private function refund(string $paymentId, int $cents, string $key): void
    {
        $this->api('POST', '/api/refunds', ['paymentId' => $paymentId, 'amountCents' => $cents], $key);
    }
}
