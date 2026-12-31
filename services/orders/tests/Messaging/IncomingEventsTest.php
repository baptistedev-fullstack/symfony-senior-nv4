<?php

namespace App\Tests\Messaging;

use App\Domain\RefusalReason;
use App\Infrastructure\Messaging\Incoming\MissingItem;
use App\Infrastructure\Messaging\Incoming\PaymentFailed;
use App\Infrastructure\Messaging\Incoming\PaymentRefunded;
use App\Infrastructure\Messaging\Incoming\PaymentRequested;
use App\Infrastructure\Messaging\Incoming\PaymentSucceeded;
use App\Infrastructure\Messaging\Incoming\StockRefused;
use App\Tests\Support\SourceClasses;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Attribute\AsMessage;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocatorInterface;

/**
 * Du JSON d'un autre service à la classe qui le lit ici.
 */
final class IncomingEventsTest extends KernelTestCase
{
    private const ORDER = '0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15';

    /**
     * @return iterable<string, array{string, object}>
     */
    public static function incomingExamples(): iterable
    {
        yield 'stock.refused.v1' => ['stock.refused.v1', new StockRefused(self::ORDER, [new MissingItem('INFUSEUR', 2, 1)])];
        yield 'payment.requested.v1' => ['payment.requested.v1', new PaymentRequested(self::ORDER, 'http://127.0.0.1:8085/payer/0197a3c2-6f10-7c2d-9b3e-51d8a4c7e960', new \DateTimeImmutable('2026-12-28T14:32:00+00:00'))];
        yield 'payment.succeeded.v1' => ['payment.succeeded.v1', new PaymentSucceeded(self::ORDER)];
        yield 'payment.failed.v1' => ['payment.failed.v1', new PaymentFailed(self::ORDER, RefusalReason::Declined)];
        yield 'payment.refunded.v1' => ['payment.refunded.v1', new PaymentRefunded(self::ORDER, 7600)];
    }

    #[DataProvider('incomingExamples')]
    public function testTheContractExampleIsUnderstood(string $type, object $expected): void
    {
        $example = (string) file_get_contents("/contracts/examples/$type.json");
        $withMore = json_encode(['ajoutéPlusTard' => 1] + json_decode($example, true, flags: \JSON_THROW_ON_ERROR), \JSON_THROW_ON_ERROR);

        foreach ([$example, $withMore] as $body) {
            $envelope = self::getContainer()->get('messenger.transport.interop_serializer')->decode([
                'body' => $body,
                'headers' => ['type' => $type, 'Content-Type' => 'application/json'],
            ]);

            self::assertEquals($expected, $envelope->getMessage());
        }
    }

    public function testEveryIncomingEventHasExactlyOneHandler(): void
    {
        $handlers = self::getContainer()->get('event.bus.messenger.handlers_locator');
        self::assertInstanceOf(HandlersLocatorInterface::class, $handlers);

        $types = [];
        foreach (array_keys(SourceClasses::under('Infrastructure/Messaging/Incoming')) as $class) {
            $reflection = new \ReflectionClass($class);
            // Une partie d'un événement, comme MissingItem, n'a pas de nom public.
            $attribute = $reflection->getAttributes(AsMessage::class)[0] ?? null;
            if (null === $attribute) {
                continue;
            }
            self::assertCount(1, [...$handlers->getHandlers(new Envelope($reflection->newInstanceWithoutConstructor()))], $class);
            $types[] = $attribute->newInstance()->serializedTypeName;
        }

        self::assertEqualsCanonicalizing(array_keys([...self::incomingExamples()]), $types);
    }
}
