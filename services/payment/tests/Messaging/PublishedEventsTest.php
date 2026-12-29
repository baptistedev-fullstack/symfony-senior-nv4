<?php

namespace App\Tests\Messaging;

use App\Application\PaymentEvents;
use App\Domain\Event\BankMustBeAsked;
use App\Domain\Event\PaymentFailed;
use App\Domain\Event\PaymentSucceeded;
use App\Domain\Event\PaymentWasRefunded;
use App\Domain\Event\PaymentWasRequested;
use App\Domain\Event\RefundIsDue;
use App\Domain\FailureReason;
use App\Infrastructure\Jobs\AbandonPayment;
use App\Infrastructure\Jobs\AskBank;
use App\Infrastructure\Jobs\CheckDeadline;
use App\Infrastructure\Jobs\RefundPayment;
use App\Tests\Support\SourceClasses;
use Doctrine\DBAL\Connection;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Errors\ErrorFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\OutboxStamp;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;

/**
 * D'un événement de domaine au JSON lu par les autres services.
 */
final class PublishedEventsTest extends KernelTestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    /**
     * @return iterable<string, array{string}>
     */
    public static function publishedEvents(): iterable
    {
        foreach (SourceClasses::under('Infrastructure/Messaging/Published') as $class => $file) {
            foreach ((new \ReflectionClass($class))->getAttributes(AsMessage::class) as $attribute) {
                $type = (string) $attribute->newInstance()->serializedTypeName;
                yield $type => [$type];
            }
        }
    }

    #[DataProvider('publishedEvents')]
    public function testWhatIsPublishedMatchesTheContract(string $type): void
    {
        $this->publishOneOfEach();

        $this->assertMatchesTheContract($type);
    }

    private function assertMatchesTheContract(string $type): void
    {
        $json = $this->waiting()[$type]['json'] ?? self::fail("$type n'est pas publié.");

        $schema = json_decode((string) file_get_contents("/contracts/$type.schema.json"), false, flags: \JSON_THROW_ON_ERROR);
        self::refuseUnknownProperties($schema);
        $error = (new CompliantValidator())->validate(json_decode($json, false, flags: \JSON_THROW_ON_ERROR), $schema)->error();
        self::assertNull($error, $json.' '.json_encode(null === $error ? null : (new ErrorFormatter())->format($error)));
    }

    /** @return iterable<string, array{FailureReason}> */
    public static function reasons(): iterable
    {
        foreach (FailureReason::cases() as $reason) {
            yield $reason->value => [$reason];
        }
    }

    #[DataProvider('reasons')]
    public function testEveryReasonMatchesTheContract(FailureReason $reason): void
    {
        $this->publishOneOfEach($reason);

        self::assertSame($reason->value, json_decode($this->waiting()['payment.failed.v1']['json'], true, flags: \JSON_THROW_ON_ERROR)['reason']);
        $this->assertMatchesTheContract('payment.failed.v1');
    }

    /** Un travail interne n'entre jamais dans l'outbox, qui mène à RabbitMQ. Relu, il est identique : la date compte. */
    public function testBankJobsStayInTheirOwnQueues(): void
    {
        $this->publishOneOfEach();

        self::assertEquals([new AskBank(self::ORDER, 7600, new \DateTimeImmutable('2026-12-28 14:32:00 UTC'))], $this->messagesIn('bank_requests'));
        self::assertEquals([new RefundPayment(self::ORDER, 'banque-1', 7600)], $this->messagesIn('bank_refunds'));
        self::assertEquals([new CheckDeadline(self::ORDER)], $this->messagesIn('jobs'));
        self::assertSame([], self::getQueuedMessages('events'));
    }

    /** @return list<object> */
    private function messagesIn(string $name): array
    {
        $transport = self::getContainer()->get("messenger.transport.$name");
        self::assertInstanceOf(ListableReceiverInterface::class, $transport);

        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), iterator_to_array($transport->all(), false));
    }

    /**
     * Un événement de domaine sans traduction, ou une classe publiée jamais envoyée, fait échouer ce test.
     */
    public function testEveryDomainEventIsPublished(): void
    {
        $published = $this->publishOneOfEach();

        self::assertEqualsCanonicalizing(array_keys(SourceClasses::under('Domain/Event')), $published);
        self::assertEqualsCanonicalizing(array_keys([...self::publishedEvents()]), array_keys($this->waiting()));
    }

    /**
     * RabbitMQ range le message d'après sa clé, et refuse un « user_id » qui n'est pas le compte connecté.
     */
    #[DataProvider('publishedEvents')]
    public function testAnEventCarriesItsRoutingKeyAndItsAuthor(string $type): void
    {
        $this->publishOneOfEach();

        $stamp = $this->waiting()[$type]['stamp'] ?? null;

        self::assertSame([$type, \AMQP_MANDATORY, 'payment'], [$stamp?->getRoutingKey(), $stamp?->getFlags(), $stamp?->getAttributes()['user_id'] ?? null]);
    }

    /**
     * Un message peut attendre pendant une mise en production : renommer une classe ne doit pas le perdre.
     */
    public function testWaitingMessagesNameNoClassOfTheService(): void
    {
        $this->publishOneOfEach();

        $stored = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT body || headers FROM messenger_messages');

        self::assertCount(7, $stored);
        // Seule exception : Symfony écrit le nom de cette classe dans le tampon d'échec de AskBank.
        preg_match_all('/App\\\\[\w\\\\]+/', implode("\n", $stored), $classes);
        self::assertSame([AbandonPayment::class], array_map(static fn (string $name): string => rtrim((string) preg_replace('/\\\\+/', '\\', $name), '\\'), $classes[0]));
    }

    public function testAnUnknownEventIsNeverLostInSilence(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('stdClass');

        self::getContainer()->get(PaymentEvents::class)->publish(new \stdClass());
    }

    /**
     * @return list<class-string> les événements de domaine publiés
     */
    private function publishOneOfEach(FailureReason $reason = FailureReason::Declined): array
    {
        $deadline = new \DateTimeImmutable('2026-12-28 14:32:00 UTC');
        $events = [
            new BankMustBeAsked(self::ORDER, 7600, $deadline),
            new PaymentWasRequested(self::ORDER, 'http://127.0.0.1:8085/payer/0197a3c2-6f10-7c2d-9b3e-51d8a4c7e960', $deadline),
            new PaymentSucceeded(self::ORDER, 7600),
            new PaymentFailed(self::ORDER, $reason),
            new RefundIsDue(self::ORDER, 'banque-1', 7600),
            new PaymentWasRefunded(self::ORDER, 7600),
        ];
        self::getContainer()->get(PaymentEvents::class)->publish(...$events);

        return array_map(static fn (object $event): string => $event::class, $events);
    }

    /**
     * Ce qui attend dans l'outbox, écrit comme le relais l'enverra.
     *
     * @return array<string, array{json: string, stamp: ?AmqpStamp}> par type
     */
    private function waiting(): array
    {
        $waiting = [];
        $outbox = self::getContainer()->get('messenger.transport.outbox');
        self::assertInstanceOf(ListableReceiverInterface::class, $outbox);
        foreach ($outbox->all() as $envelope) {
            // L'outbox garde ce qui ne sert qu'à l'envoi dans son propre tampon, et le relais le remet.
            $kept = $envelope->last(OutboxStamp::class)?->getSenderStamps()[AmqpStamp::class] ?? null;
            [$stamp] = null === $kept ? [null] : unserialize((string) base64_decode($kept, true));
            $sent = self::getContainer()->get('messenger.transport.interop_serializer')->encode($envelope);
            $waiting[$sent['headers']['type'] ?? ''] = ['json' => $sent['body'], 'stamp' => $stamp instanceof AmqpStamp ? $stamp : null];
        }

        return $waiting;
    }

    /**
     * Les contrats acceptent une propriété inconnue à la lecture ; à la publication, elle serait une fuite ou un oubli.
     */
    private static function refuseUnknownProperties(\stdClass $schema): void
    {
        if (isset($schema->properties)) {
            $schema->additionalProperties = false;
        }
        foreach (get_object_vars($schema) as $part) {
            if ($part instanceof \stdClass) {
                self::refuseUnknownProperties($part);
            }
        }
    }
}
