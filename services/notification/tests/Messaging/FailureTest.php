<?php

namespace App\Tests\Messaging;

use App\Tests\Support\Events;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * En cas de panne : tout, ou rien. Puis la reprise finit le travail, et rien n'est jamais perdu.
 */
final class FailureTest extends KernelTestCase
{
    use ReceivesEvents;

    /** L'écriture de l'événement échoue : ni inbox, ni ligne à moitié écrite, et le même message est repris. */
    public function testAFailureWhileRecordingLeavesNothing(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('ALTER TABLE customer ADD CONSTRAINT panne CHECK (email IS NULL)');
        self::queue(...[...Events::contact(), 'message-1']);

        self::assertNotNull(self::work());
        // Le vrai worker remet les services à neuf entre deux messages : l'essai le fait à sa place.
        self::getContainer()->get('doctrine')->resetManager();

        self::assertSame([0, 0], [(int) $connection->fetchOne('SELECT COUNT(*) FROM customer'), (int) $connection->fetchOne('SELECT COUNT(*) FROM messenger_inbox')]);

        $connection->executeStatement('ALTER TABLE customer DROP CONSTRAINT panne');
        self::retryFailed();

        self::assertSame(Events::EMAIL, $connection->fetchOne('SELECT email FROM customer'));
    }

    /**
     * L'email est parti, et sa note ne s'enregistre pas : il repart, avec le même Message-ID. C'est le seul cas, avec
     * celui d'un serveur qui prend l'email sans que le worker l'apprenne.
     */
    public function testAnEmailWhoseRecordIsLostLeavesAgainWithTheSameMessageId(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::receive(...Events::contact());
        // La base refuse de noter l'envoi.
        $connection->executeStatement("ALTER TABLE customer ADD CONSTRAINT panne CHECK (facts::text NOT LIKE '%\"sent\":true%')");

        self::queue(...Events::confirmed());
        // Le premier essai et ses cinq relances, les services remis à neuf après chacun, comme par le vrai worker.
        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            self::work(limit: 1);
            self::getContainer()->get('doctrine')->resetManager();
        }
        self::assertSame([6, 1], [\count(self::mail()->sent), self::failedCount()]);

        $connection->executeStatement('ALTER TABLE customer DROP CONSTRAINT panne');
        self::retryFailed();

        self::assertCount(7, self::mail()->sent);
        $ids = array_map(static fn ($email): ?string => $email->getHeaders()->get('Message-ID')?->getBodyAsString(), self::mail()->sent);
        self::assertSame(['<'.Events::ORDER.'.confirmed@senior-nv4.exemple.fr>'], array_values(array_unique($ids)));
    }

    /** La connexion se perd après chaque envoi, avant sa note : attendre la base sans limite enverrait l'email sans fin. */
    public function testAConnectionLostAfterEachEmailDoesNotSendItForever(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::receive(...Events::contact());
        // 08006 : le code que PostgreSQL et PDO donnent à une connexion perdue.
        $connection->executeStatement("CREATE FUNCTION panne() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'coupée' USING ERRCODE = '08006'; END $$");
        $connection->executeStatement("CREATE TRIGGER panne BEFORE UPDATE ON customer FOR EACH ROW WHEN (NEW.facts::text LIKE '%\"sent\":true%') EXECUTE FUNCTION panne()");

        self::queue(...Events::confirmed());
        for ($attempt = 1; $attempt <= 10; ++$attempt) {
            self::work(limit: 1);
            self::getContainer()->get('doctrine')->resetManager();
        }

        self::assertSame([6, 1], [\count(self::mail()->sent), self::failedCount()]);
        $error = $connection->fetchOne("SELECT headers FROM messenger_messages WHERE queue_name = 'failed'");
        self::assertStringContainsString('ConnectionException', (string) $error, 'La connexion était bien perdue.');
    }

    /**
     * @param array<string, mixed>|string $body
     */
    #[TestWith(['order.confirmed.v1', '{"orderId": "0197a3c2'], 'JSON coupé')]
    #[TestWith(['order.confirmed.v1', ['orderId' => Events::ORDER]], 'propriété absente')]
    #[TestWith(['order.confirmed.v1', ''], 'corps vide')]
    #[TestWith(['order.nouveau.v2', ['orderId' => Events::ORDER]], 'type inconnu, de la famille de son auteur')]
    public function testAnUnreadableMessageEndsInFailedAndTheNextIsHandled(string $type, array|string $body): void
    {
        self::receive(...Events::contact());
        self::queue($type, $body);
        self::queue(...Events::confirmed());

        self::assertNotNull(self::work());

        self::assertSame([['Commande confirmée'], 1], [self::mail()->subjects(), self::failedCount()]);

        // Rejouer ne le rend pas lisible, mais ne le perd pas : quelqu'un doit pouvoir l'examiner.
        self::retryFailed();
        self::assertSame(1, self::failedCount());
    }

    public function testRetriesWaitLongerAndLonger(): void
    {
        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.incoming');
        $afterRetries = static fn (int $count): Envelope => new Envelope(new \stdClass(), [new RedeliveryStamp($count)]);

        foreach ([500, 1000, 2000, 4000, 8000] as $retries => $delay) {
            self::assertTrue($strategy->isRetryable($afterRetries($retries)));
            self::assertEqualsWithDelta($delay, $strategy->getWaitingTime($afterRetries($retries)), $delay / 10 + 1);
        }
        self::assertFalse($strategy->isRetryable($afterRetries(5)));
    }
}
