<?php

namespace App\Tests\Messaging;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpSender;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\MessageIdStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

/**
 * Le transport en mémoire n'a pas les limites d'AMQP. Ici, on regarde donc ce qui partirait vers RabbitMQ.
 */
final class BoundedSerializerTest extends KernelTestCase
{
    private const CANCELLED = '{"orderId":"0197a3c2-5d4e-7b1f-8a60-3c9d2e7f4b15"}';

    #[TestWith([65_536, false])]
    #[TestWith([65_537, true])]
    public function testABodyHasALimit(int $size, bool $refused): void
    {
        $message = self::read(str_pad(self::CANCELLED, $size))->getMessage();

        self::assertSame($refused, $message instanceof MessageDecodingFailedException);
        if ($message instanceof MessageDecodingFailedException) {
            // La taille d'origine et le début, pour qui l'examinera.
            self::assertStringStartsWith("Message de $size octets", $message->encodedEnvelope['body']);
            self::assertStringContainsString(base64_encode(self::CANCELLED.' '), $message->encodedEnvelope['body']);
        }
    }

    #[TestWith([255, false])]
    #[TestWith([256, true])]
    public function testAnIdentifierHasALimit(int $size, bool $refused): void
    {
        $envelope = self::read(self::CANCELLED, ['message_id' => str_repeat('a', $size)]);

        self::assertSame($refused, $envelope->getMessage() instanceof MessageDecodingFailedException);
        self::assertSame(255, \strlen((string) $envelope->last(MessageIdStamp::class)?->getId()));
    }

    /** @param non-empty-string $body */
    #[TestWith([100, self::CANCELLED])]
    #[TestWith([101, 'Message de 50 octets'])]
    public function testATypeHasALimit(int $size, string $body): void
    {
        $message = self::read(self::CANCELLED, ['type' => str_pad('order.', $size, 'a')])->getMessage();

        self::assertInstanceOf(MessageDecodingFailedException::class, $message);
        self::assertSame(100, \strlen($message->encodedEnvelope['headers']['type']));
        self::assertStringStartsWith($body, $message->encodedEnvelope['body']);
    }

    /** Un message refusé revient par ses relances : il ne doit ni grossir, ni perdre sa taille d'origine. */
    public function testARefusedMessageStaysTheSame(): void
    {
        $once = self::read(str_repeat("\xFF", 100_000))->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $once);
        $twice = self::read($once->encodedEnvelope['body'])->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $twice);

        self::assertSame($once->encodedEnvelope['body'], $twice->encodedEnvelope['body']);
    }

    /**
     * L'erreur recopie la valeur reçue, et Symfony recopie les en-têtes de l'émetteur : la relance serait trop grande.
     */
    public function testARetryStaysSmallAndKeepsItsCount(): void
    {
        $received = self::createStub(\AMQPEnvelope::class);
        $received->method('getHeaders')->willReturn(['x-inconnu' => str_repeat('a', 100_000)]);
        $retry = self::read(self::CANCELLED, ['message_id' => 'message-1', 'x-inconnu' => str_repeat('a', 100_000)])->with(
            new ReceivedStamp('incoming'),
            new AmqpReceivedStamp($received, 'stock'),
            ErrorDetailsStamp::create(new \RuntimeException(str_repeat('a', 60_000))),
            ...array_map(static fn (int $count): RedeliveryStamp => new RedeliveryStamp($count), range(1, 5)),
        );

        $connection = $this->createMock(Connection::class);
        $connection->method('getQueueNames')->willReturn(['stock']);
        $connection->expects(self::once())->method('publish')->willReturnCallback(function (string $body, array $headers, int $delay, AmqpStamp $stamp): void {
            self::assertSame([], $stamp->getAttributes()['headers']);
            self::assertLessThan(1000, \strlen(json_encode($headers, \JSON_THROW_ON_ERROR)));
            $back = self::serializer()->decode(['body' => $body, 'headers' => $headers]);
            self::assertSame(5, $back->last(RedeliveryStamp::class)?->getRetryCount());
            self::assertSame('message-1', $back->last(MessageIdStamp::class)?->getId());
        });
        (new AmqpSender($connection, self::serializer()))->send($retry);
    }

    /**
     * @param array<string, string> $headers
     */
    private static function read(string $body, array $headers = []): Envelope
    {
        return self::serializer()->decode(['body' => $body, 'headers' => $headers + ['type' => 'order.cancelled.v1']]);
    }

    private static function serializer(): SerializerInterface
    {
        return self::getContainer()->get('messenger.transport.interop_serializer');
    }
}
