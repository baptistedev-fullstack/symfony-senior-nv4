<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\Incoming\OrderCancelled;
use App\Infrastructure\Messaging\Incoming\OrderConfirmed;
use App\Infrastructure\Messaging\Incoming\OrderContact;
use App\Infrastructure\Messaging\Incoming\OrderRefused;
use App\Infrastructure\Messaging\Incoming\PaymentRefunded;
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
        yield 'order.contact.v1' => ['order.contact.v1', new OrderContact(self::ORDER, 'C-23456789ABCDEFGH', 'camille@example.com')];
        yield 'order.confirmed.v1' => ['order.confirmed.v1', new OrderConfirmed(self::ORDER, 7600)];
        yield 'order.refused.v1' => ['order.refused.v1', new OrderRefused(self::ORDER, 'stock')];
        yield 'order.cancelled.v1' => ['order.cancelled.v1', new OrderCancelled(self::ORDER)];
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
