<?php

namespace App\Tests\Web;

use App\Domain\FailureReason;
use App\Tests\Support\PaymentState;
use App\Tests\Support\RunsJobs;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Messenger\Stamp\CorrelationStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * Le webhook tel que la banque l'envoie, octet par octet : Standard Webhooks, signé ici à la main.
 */
final class BankWebhookTest extends WebTestCase
{
    use ClockSensitiveTrait;
    use RunsJobs;

    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';
    private const KEY = 'secret-des-essais-secret-des-essais';
    private const NOW = '2026-12-28 12:05:00 UTC';
    private const DATA = ['paymentId' => 'banque-1', 'reference' => self::ORDER, 'amountCents' => 1600, 'paidAt' => '2026-12-28T12:04:58+00:00'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        // Le même noyau d'une requête à l'autre : le journal et la banque simulée y sont gardés.
        $this->client->disableReboot();
        self::getContainer()->get(TestHandler::class)->setSkipReset(true);
        self::mockTime('2026-12-28 12:00:00 UTC');
        self::askable(self::ORDER);
        self::ports()->settlePayment->opened(self::ORDER, 'banque-1', 'http://127.0.0.1:8085/payer/banque-1');
        self::emptyQueues();
        self::mockTime(self::NOW);
    }

    /** @return iterable<string, array{int, list<string>, array<string, mixed>}> */
    public static function webhooks(): iterable
    {
        $record = ['job.record_bank_answer.v1'];
        yield 'bon' => [202, $record, []];
        yield 'mauvaise clé' => [406, [], ['key' => 'une-autre-cle-une-autre-cle-une-autre']];
        yield 'corps modifié' => [406, [], ['sentBody' => self::body(['amountCents' => 1] + self::DATA)]];
        yield 'corps modifié d’un espace' => [406, [], ['sentBody' => self::body(self::DATA).' ']];
        yield 'identifiant modifié' => [406, [], ['sentId' => 'webhook-2']];
        yield 'envoyé il y a 5 minutes' => [202, $record, ['at' => '2026-12-28 12:00:00 UTC']];
        yield 'envoyé il y a 6 minutes' => [406, [], ['at' => '2026-12-28 11:59:00 UTC']];
        yield 'envoyé dans 6 minutes' => [406, [], ['at' => '2026-12-28 12:11:00 UTC']];
        yield 'heure modifiée' => [406, [], ['at' => '2026-12-28 11:59:00 UTC', 'sentAt' => self::NOW]];
        yield 'sans signature' => [406, [], ['signature' => null]];
        yield 'signature vide' => [406, [], ['signature' => '']];
        yield 'type inconnu' => [202, [], ['type' => 'payment.nouveau']];
        yield 'corps qui n’est pas du JSON' => [406, [], ['body' => '{"type":"payment.paid"']];
        yield 'sans type' => [406, [], ['body' => '{"data":{}}']];
    }

    /**
     * @param list<string>         $jobs
     * @param array<string, mixed> $changes
     */
    #[DataProvider('webhooks')]
    public function testWebhookSignature(int $status, array $jobs, array $changes): void
    {
        $this->send($changes);

        self::assertResponseStatusCodeSame($status);
        // Rien n'est décidé dans la requête : au plus, un travail attend.
        self::assertEquals(new PaymentState(['open'], jobs: $jobs), self::state());
        self::assertSame(\count($jobs), $this->received());
        self::assertSame('type inconnu' === $this->dataName(), self::getContainer()->get(TestHandler::class)->hasWarningThatContains('type inconnu'));
        $this->assertNoSecretInTheLog();
    }

    public function testAnotherAddressIsNotAWebhook(): void
    {
        $this->send(['path' => '/webhook/autre']);

        self::assertResponseStatusCodeSame(404);
    }

    public function testPaidThenAnnounced(): void
    {
        $this->send();
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['paid'], ['payment.succeeded.v1']), self::state());
    }

    /** La banque répond par une nouvelle requête : la commande qu'elle cite garde pourtant le même suivi. */
    #[TestWith([self::ORDER, self::ORDER])]
    #[TestWith(['camille.secret@exemple.fr', null])]
    public function testTheAnswerIsFollowedByItsOrder(string $reference, ?string $correlation): void
    {
        self::getContainer()->get(TestHandler::class)->clear();
        $this->send(['data' => ['reference' => $reference] + self::DATA]);

        $jobs = self::getContainer()->get('messenger.transport.jobs');
        self::assertInstanceOf(ListableReceiverInterface::class, $jobs);
        [$job] = [...$jobs->all()];
        $found = (string) $job->last(CorrelationStamp::class)?->getId();
        self::assertSame($correlation, $found === $correlation ? $found : null);
        self::assertStringNotContainsString('camille', $found);
        // Les lignes écrites pendant la requête le portent déjà.
        $written = array_filter(array_map(static fn ($record): ?string => $record->extra['correlation_id'] ?? null, self::getContainer()->get(TestHandler::class)->getRecords()));
        self::assertNotEmpty($written);
        self::assertSame([$found], array_values(array_unique($written)));

        if (null !== $correlation) {
            self::runJobs('jobs');
            $outbox = self::getContainer()->get('messenger.transport.outbox');
            self::assertInstanceOf(ListableReceiverInterface::class, $outbox);
            [$event] = [...$outbox->all()];
            self::assertSame($correlation, $event->last(CorrelationStamp::class)?->getId());
        }
    }

    /** L'heure du paiement décide, et non celle de l'annonce. */
    public function testPaidTooLateIsRefunded(): void
    {
        $this->send(['data' => ['paidAt' => '2026-12-28T12:15:01+00:00'] + self::DATA]);
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['failed, due'], ['payment.failed.v1'], ['job.refund_payment.v1']), self::state());
    }

    public function testDeclined(): void
    {
        $this->send(['type' => 'payment.declined']);
        self::runJobs('jobs');

        self::assertEquals(new PaymentState(['failed'], ['payment.failed.v1']), self::state());
        self::assertSame(FailureReason::Declined, self::ports()->read(self::ORDER)->reason());
    }

    /** La banque n'a pas reçu notre réponse : elle renvoie le même, signé à une nouvelle heure. */
    #[TestWith([false], 'avant le traitement')]
    #[TestWith([true], 'après le traitement')]
    public function testTheSameWebhookTwiceCountsOnce(bool $handledBetween): void
    {
        $this->send();
        if ($handledBetween) {
            self::runJobs('jobs');
        }
        self::mockTime('2026-12-28 12:06:00 UTC');
        $this->send(['at' => '2026-12-28 12:06:00 UTC']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame($handledBetween ? 0 : 1, self::runJobs('jobs'));
        self::assertSame(1, $this->received());
        self::assertEquals(new PaymentState(['paid'], ['payment.succeeded.v1']), self::state());
    }

    /** Le travail n'a pas pu être rangé : le webhook n'est pas retenu non plus, et son renvoi compte. */
    public function testAFailureForgetsTheWebhook(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement("ALTER TABLE messenger_messages ADD CONSTRAINT panne CHECK (queue_name <> 'jobs')");
        $this->client->catchExceptions(false);
        try {
            $this->send();
            self::fail('Panne attendue');
        } catch (\Throwable $failure) {
            self::assertStringContainsString('panne', $failure->getMessage());
        }
        self::assertSame(0, $this->received());

        $connection->executeStatement('ALTER TABLE messenger_messages DROP CONSTRAINT panne');
        $this->send();
        self::assertResponseStatusCodeSame(202);
        self::assertSame(['job.record_bank_answer.v1'], self::state()->jobs);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function anomalies(): iterable
    {
        yield 'autre somme' => [['data' => ['amountCents' => 1] + self::DATA], 'WrongAmount'];
        yield 'autre paiement, payé' => [['data' => ['paymentId' => 'banque-2'] + self::DATA], 'ContradictoryAnswer'];
        yield 'autre paiement, refusé' => [['type' => 'payment.declined', 'data' => ['paymentId' => 'banque-2'] + self::DATA], 'ContradictoryAnswer'];
        yield 'commande inconnue' => [['data' => ['reference' => '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b16'] + self::DATA], 'PaymentNotFound'];

        $unreadable = [
            'sans données' => '{"type":"payment.paid"}',
            'données qui sont un texte' => '{"type":"payment.paid","data":"abc"}',
            'données vides' => '{"type":"payment.paid","data":{}}',
        ];
        foreach (array_keys(self::DATA) as $field) {
            $unreadable["sans $field"] = self::body(array_diff_key(self::DATA, [$field => true]));
            foreach (['nul' => null, 'liste' => [], 'texte vide' => '', 'booléen' => true, 'octet nul' => "a\0"] as $name => $value) {
                $unreadable["$field : $name"] = self::body([$field => $value] + self::DATA);
            }
        }
        $unreadable += [
            'commande qui n’est pas un UUID' => self::body(['reference' => 'abc'] + self::DATA),
            'identifiant démesuré' => self::body(['paymentId' => str_repeat('a', 256)] + self::DATA),
            'centimes à virgule' => self::body(['amountCents' => 16.5] + self::DATA),
            'montant en texte' => self::body(['amountCents' => '1600'] + self::DATA),
            'date impossible' => self::body(['paidAt' => '2026-02-30T12:00:00+00:00'] + self::DATA),
            'date relative' => self::body(['paidAt' => 'tomorrow'] + self::DATA),
        ];
        foreach ($unreadable as $case => $body) {
            yield $case => [['body' => $body], 'UnreadableBankAnswer'];
        }
        yield 'montant que PHP lit infini' => [['body' => str_replace('1600', '1e999', self::body(self::DATA))], 'WrongAmount'];
        yield 'montant nul' => [['data' => ['amountCents' => 0] + self::DATA], 'WrongAmount'];
        yield 'montant négatif' => [['data' => ['amountCents' => -1600] + self::DATA], 'WrongAmount'];
    }

    /**
     * Renvoyer une erreur à la banque ne servirait à rien : elle répéterait le même webhook sans fin. Il est accepté,
     * puis finit dans « failed », où quelqu'un peut lire tout ce qu'elle a dit.
     *
     * @param array<string, mixed> $changes
     */
    #[DataProvider('anomalies')]
    public function testAnAnomalyIsAcceptedThenKeptInFailed(array $changes, string $error): void
    {
        $this->send($changes);
        self::assertResponseStatusCodeSame(202);

        self::assertSame(6, self::runJobs('jobs'));

        self::assertEquals(new PaymentState(['open'], failed: 1), self::state());
        $failed = self::getContainer()->get(Connection::class)->fetchAssociative("SELECT body, headers FROM messenger_messages WHERE queue_name = 'failed'") ?: [];
        self::assertStringContainsString($error, (string) $failed['headers']);
        self::assertStringContainsString($changes['type'] ?? 'payment.paid', (string) $failed['body']);
    }

    public function testALongIdentifierIsRemembered(): void
    {
        $id = str_repeat('é', 5000);
        $this->send(['id' => $id]);
        $this->send(['id' => $id]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame(1, $this->received());
        self::assertCount(1, self::state()->jobs);
    }

    /**
     * @param array<string, mixed> $changes par rapport à un bon « payment.paid »
     */
    private function send(array $changes = []): void
    {
        $id = $changes['id'] ?? 'webhook-1';
        $at = (string) (new \DateTimeImmutable($changes['at'] ?? self::NOW))->getTimestamp();
        $body = $changes['body'] ?? self::body($changes['data'] ?? self::DATA, $changes['type'] ?? 'payment.paid');
        $signature = 'v1,'.base64_encode(hash_hmac('sha256', "$id.$at.$body", $changes['key'] ?? self::KEY, true));
        $signature = \array_key_exists('signature', $changes) ? $changes['signature'] : $signature;

        $this->client->request('POST', 'http://payment:8080'.($changes['path'] ?? '/webhook/bank'), server: array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => $changes['sentId'] ?? $id,
            'HTTP_WEBHOOK_TIMESTAMP' => isset($changes['sentAt']) ? (string) (new \DateTimeImmutable($changes['sentAt']))->getTimestamp() : $at,
            'HTTP_WEBHOOK_SIGNATURE' => $signature,
        ], is_string(...)), content: $changes['sentBody'] ?? $body);
    }

    /** @param array<mixed> $data */
    private static function body(array $data, string $type = 'payment.paid'): string
    {
        return json_encode(['data' => $data, 'type' => $type], \JSON_THROW_ON_ERROR);
    }

    private function received(): int
    {
        return (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM webhook_event');
    }

    private function assertNoSecretInTheLog(): void
    {
        $log = print_r(array_map(static fn ($record): array => [$record->message, $record->context, $record->extra], self::getContainer()->get(TestHandler::class)->getRecords()), true);
        foreach ([self::KEY, base64_encode(self::KEY), 'whsec_', 'jeton-des-essais'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
    }
}
