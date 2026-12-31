<?php

namespace App\Tests\Messaging;

use App\Tests\Support\Events;
use App\Tests\Support\ReceivesEvents;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * Du message reçu à l'email, en passant par la vraie commande du worker et la vraie base.
 */
final class NotificationFlowTest extends KernelTestCase
{
    use ReceivesEvents;

    /**
     * Chaque histoire, dans chaque ordre d'arrivée, chaque message reçu deux fois.
     *
     * @return iterable<string, array{list<array{string, array<string, mixed>}>, list<string>}>
     */
    public static function stories(): iterable
    {
        $stories = [
            'confirmée' => [[Events::contact(), Events::confirmed()], ['Commande confirmée']],
            'refusée puis remboursée' => [[Events::contact(), Events::refused('expired'), Events::refunded()], ['76,00 € remboursés', 'Commande refusée']],
            'annulée puis remboursée' => [[Events::contact(), Events::confirmed(), Events::cancelled(), Events::refunded()], ['76,00 € remboursés', 'Commande annulée', 'Commande confirmée']],
        ];
        foreach ($stories as $name => [$messages, $subjects]) {
            foreach (self::permutations($messages) as $i => $arrivals) {
                yield "$name, ordre $i" => [$arrivals, $subjects];
            }
        }
    }

    /**
     * @param list<array{string, array<string, mixed>}> $arrivals
     * @param list<string>                              $subjects
     */
    #[DataProvider('stories')]
    public function testEveryArrivalOrderSendsEachEmailOnce(array $arrivals, array $subjects): void
    {
        foreach ($arrivals as [$type, $body]) {
            $id = Uuid::v7()->toRfc4122();
            self::assertNull(self::receive($type, $body, $id));
            // Redistribué par RabbitMQ.
            self::assertNull(self::receive($type, $body, $id));
        }

        $sent = array_map(static fn (string $subject): string => str_replace("\u{00A0}", ' ', $subject), self::mail()->subjects());
        sort($sent);
        self::assertSame($subjects, $sent);
        self::assertSame(0, self::failedCount());
        self::assertSame(\count($arrivals), (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM messenger_inbox'));
    }

    public function testFactsWaitForTheAddress(): void
    {
        self::receive(...Events::confirmed());
        self::assertSame([], self::mail()->sent);

        self::receive(...Events::contact());

        self::assertSame(['Commande confirmée'], self::mail()->subjects());
    }

    public function testTheSameFactPublishedAgainIsNotSentAgain(): void
    {
        self::receive(...Events::contact());
        self::receive(...Events::confirmed());
        self::receive(...Events::confirmed());
        self::receive(...Events::contact());

        self::assertCount(1, self::mail()->sent);
    }

    /** La panne dure le premier essai et deux relances. */
    public function testMailServerDownRetriesWithoutDuplicate(): void
    {
        self::receive(...Events::contact());
        self::mail()->failures = 3;

        self::assertNull(self::receive(...Events::confirmed()));

        self::assertSame(['Commande confirmée'], self::mail()->subjects());
        self::assertSame([0, 0], [self::mail()->failures, self::failedCount()]);
    }

    /** Deux faits à envoyer, le second refusé : le premier ne repart pas. */
    public function testAFailureOnTheSecondEmailNeverSendsTheFirstAgain(): void
    {
        self::receive(...Events::confirmed());
        self::receive(...Events::cancelled());
        self::mail()->refuses = 'Commande annulée';
        self::mail()->failures = 2;

        self::assertNull(self::receive(...Events::contact()));

        self::assertSame(['Commande confirmée', 'Commande annulée'], self::mail()->subjects());
    }

    /** Une panne plus longue que les six essais : l'événement attend dans « failed », puis se rejoue. */
    #[TestWith([false], 'un fait après le contact')]
    #[TestWith([true], 'le contact après le fait')]
    public function testAnOutageLongerThanTheRetriesEndsInFailedAndIsReplayed(bool $contactLast): void
    {
        $messages = $contactLast ? [Events::confirmed(), Events::contact()] : [Events::contact(), Events::confirmed()];
        self::receive(...$messages[0]);
        self::mail()->failures = 6;

        self::assertNotNull(self::receive(...$messages[1]));

        self::assertSame([0, [], 1], [self::mail()->failures, self::mail()->sent, self::failedCount()]);

        // Toujours en panne : le message reste.
        self::mail()->failures = 1;
        self::retryFailed();
        self::assertSame([0, 1], [\count(self::mail()->sent), self::failedCount()]);

        self::retryFailed();

        self::assertSame(['Commande confirmée'], self::mail()->subjects());
        self::assertSame(0, self::failedCount());
    }

    /** Entre-temps, un autre événement de la commande a pu envoyer ce qui attendait : rien ne part deux fois. */
    public function testAReplayAfterAnotherEventSentNothingMore(): void
    {
        self::receive(...Events::contact());
        self::mail()->failures = 6;
        self::receive(...Events::confirmed());
        self::receive(...Events::cancelled());
        self::assertSame(['Commande confirmée', 'Commande annulée'], self::mail()->subjects());

        self::retryFailed();

        self::assertCount(2, self::mail()->sent);
        self::assertSame(0, self::failedCount());
    }

    /**
     * @param array<string, mixed> $body
     */
    #[TestWith(['order.contact.v1', ['orderId' => Events::ORDER, 'reference' => Events::REFERENCE, 'email' => "camille@exemple.fr\r\nBcc: autre@exemple.fr"]], 'adresse qui ajoute un en-tête')]
    #[TestWith(['order.contact.v1', ['orderId' => Events::ORDER, 'reference' => 'C-../admin', 'email' => Events::EMAIL]], 'référence qui détourne le lien')]
    #[TestWith(['order.refused.v1', ['orderId' => Events::ORDER, 'reason' => 'caprice']], 'raison inconnue')]
    #[TestWith(['order.confirmed.v1', ['orderId' => Events::ORDER, 'totalCents' => 0]], 'montant nul')]
    #[TestWith(['order.cancelled.v1', ['orderId' => 'abc']], 'commande qui n’est pas un UUID')]
    public function testAWrongEventEndsInFailedAndSendsNothing(string $type, array $body): void
    {
        self::assertNotNull(self::receive($type, $body));

        self::assertSame([[], 1], [self::mail()->sent, self::failedCount()]);
        self::assertSame(0, (int) self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM customer'));
    }

    /**
     * @template T
     *
     * @param list<T> $messages
     *
     * @return list<list<T>>
     */
    private static function permutations(array $messages): array
    {
        if (\count($messages) < 2) {
            return [$messages];
        }
        $all = [];
        foreach ($messages as $i => $first) {
            $rest = $messages;
            array_splice($rest, $i, 1);
            foreach (self::permutations($rest) as $next) {
                $all[] = [$first, ...$next];
            }
        }

        return $all;
    }
}
