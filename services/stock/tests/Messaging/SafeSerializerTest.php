<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\SafeSerializer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\TransportMessageIdStamp;
use Symfony\Component\Messenger\Transport\Serialization\Serializer;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class SafeSerializerTest extends TestCase
{
    /** Le cas du 8.2 : un type qui ne donne pas un objet. Un autre défaut de Symfony aurait le même effet. */
    public function testAnyErrorBecomesAnUnreadableMessageThatRemembersItsRetries(): void
    {
        $failing = new class(Serializer::create()) implements SerializerInterface {
            public function __construct(private readonly SerializerInterface $inner)
            {
            }

            public function decode(array $encodedEnvelope): Envelope
            {
                return isset($encodedEnvelope['headers']['type']) ? throw new \TypeError('Une panne.') : $this->inner->decode($encodedEnvelope);
            }

            public function encode(Envelope $envelope): array
            {
                return $this->inner->encode($envelope);
            }
        };
        $received = ['body' => '{}', 'headers' => [
            'type' => 'order.placed.v1',
            'X-Message-Stamp-'.RedeliveryStamp::class => '[{"retryCount":3}]',
        ]];

        $read = (new SafeSerializer($failing))->decode($received);

        $message = $read->getMessage();
        self::assertInstanceOf(MessageDecodingFailedException::class, $message);
        self::assertSame('Une panne.', $message->getMessage());
        self::assertEquals($received, $message->encodedEnvelope);
        self::assertSame(3, $read->last(RedeliveryStamp::class)?->getRetryCount());
    }

    /** L'identifiant donné par RabbitMQ peut contenir n'importe quels octets, et « failed » n'en a pas besoin. */
    public function testTheIdentifierOfRabbitMqIsNotKept(): void
    {
        $sent = (new SafeSerializer(Serializer::create()))->encode(new Envelope(new \stdClass(), [new TransportMessageIdStamp("\xFF")]));

        self::assertSame(['type', 'Content-Type'], array_keys($sent['headers'] ?? []));
    }
}
