<?php

namespace App\Tests;

use App\Tests\Support\BankWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Process\Process;

/**
 * Deux requêtes en même temps, dans deux vrais processus. Le test tient le verrou d'écriture pendant qu'ils démarrent :
 * aucun ne peut finir avant qu'il le rende, puis ils partent ensemble.
 */
final class ConcurrencyTest extends BankWebTestCase
{
    public function testTwoRequestsWithOneKeyMakeOnePayment(): void
    {
        $request = self::apiRequest('/api/payments', ['reference' => self::ORDER, 'amountCents' => 4600, 'expiresAt' => '2026-12-29T11:15:00Z'], 'pay-1');

        [$first, $second] = $this->race($request, $request);

        self::assertEqualsCanonicalizing([200, 201], [$first['status'], $second['status']]);
        self::assertSame($first['body'], $second['body']);
        self::assertCount(1, $this->payments());
    }

    public function testTwoSimultaneousDecisionsMakeOne(): void
    {
        $id = $this->openPayment();

        [$first, $second] = $this->race(self::click($id, 'pay'), self::click($id, 'decline'));

        self::assertSame([303, 303], [$first['status'], $second['status']]);
        $status = $this->payments()[0]['status'];
        self::assertContains($status, ['paid', 'declined']);
        self::assertSame(['payment.'.$status], array_column($this->webhooks(), 'type'));
    }

    public function testTwoRefundsWithTwoKeysRefundOnce(): void
    {
        $id = $this->openPayment();
        $this->decide($id, 'pay');
        $body = ['paymentId' => $id, 'amountCents' => 4600];

        [$first, $second] = $this->race(self::apiRequest('/api/refunds', $body, 'refund-1'), self::apiRequest('/api/refunds', $body, 'refund-2'));

        self::assertEqualsCanonicalizing([201, 422], [$first['status'], $second['status']]);
        self::assertSame(4600, $this->payments()[0]['refundedCents']);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{string, array<string, mixed>, array<string, string>, ?string}
     */
    private static function apiRequest(string $path, array $body, string $key): array
    {
        return [$path, [], ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.self::TOKEN, 'HTTP_IDEMPOTENCY_KEY' => $key], json_encode($body, \JSON_THROW_ON_ERROR)];
    }

    /**
     * @return array{string, array<string, mixed>, array<string, string>, ?string}
     */
    private static function click(string $id, string $action): array
    {
        return ['/payer/'.$id, ['action' => $action, '_token' => 'csrf-token'], self::SAME_SITE, null];
    }

    /**
     * @param array{string, array<string, mixed>, array<string, string>, ?string} ...$requests
     *
     * @return list<array<string, mixed>> le code (« status ») et le corps (« body ») de chaque réponse
     */
    private function race(array ...$requests): array
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->beginTransaction();

        $workers = [];
        foreach ($requests as $request) {
            $workers[] = $worker = new Process([\PHP_BINARY, __DIR__.'/Support/Race/work.php', json_encode($request, \JSON_THROW_ON_ERROR)], env: ['APP_ENV' => 'test'], timeout: 30);
            $worker->start();
        }
        foreach ($workers as $worker) {
            $worker->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "prêt\n"));
        }
        usleep(500_000);
        foreach ($workers as $worker) {
            self::assertTrue($worker->isRunning(), 'Un processus n’a pas attendu : la course n’a pas eu lieu. '.$worker->getOutput().$worker->getErrorOutput());
        }
        $connection->commit();

        return array_map(static function (Process $worker): array {
            self::assertSame(0, $worker->wait(), $worker->getOutput().$worker->getErrorOutput());

            return json_decode(substr($worker->getOutput(), \strlen("prêt\n")), true, flags: \JSON_THROW_ON_ERROR);
        }, $workers);
    }
}
