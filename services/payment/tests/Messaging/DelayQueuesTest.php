<?php

namespace App\Tests\Messaging;

use App\Infrastructure\Messaging\DatabaseUnreachable;
use App\Tests\Support\SourceClasses;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpFactory;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpReceivedStamp;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\AmqpSender;
use Symfony\Component\Messenger\Bridge\Amqp\Transport\Connection;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Yaml\Yaml;

/**
 * Une file de délai toute neuve perd un message pourtant confirmé si RabbitMQ est tué dans sa première seconde. RabbitMQ
 * crée donc chacune à son démarrage, et refuse les autres au service : le message y tournerait sans fin.
 */
final class DelayQueuesTest extends KernelTestCase
{
    /** Dans les deux sens : une attente sans file, ou une file qui ne sert plus. */
    public function testRabbitMqHasTheQueueOfEachWait(): void
    {
        [$options, $service] = self::transport();

        $asked = [];
        foreach (self::waits() as $wait) {
            $asked += $this->asked($options, $service, $wait);
        }

        $declared = [];
        $definitions = json_decode((string) file_get_contents('/definitions.json'), true, flags: \JSON_THROW_ON_ERROR);
        foreach ($definitions['queues'] as $queue) {
            if (str_starts_with($queue['name'], "delay_{$service}_")) {
                $links = array_values(array_filter($definitions['bindings'], static fn (array $link): bool => $link['destination'] === $queue['name']));
                $declared[$queue['name']] = [$queue['arguments'], array_map(static fn (array $link): array => [$link['source'], $link['routing_key']], $links)];
            }
        }
        self::assertNotEmpty($declared);
        self::assertEquals($declared, $asked);
    }

    /** Une classe de plus qui choisit une attente : si elle passe par RabbitMQ, sa file et un cas ci-dessus manquent. */
    public function testNothingElseChoosesAWait(): void
    {
        $choosing = array_filter(SourceClasses::under(), static fn (string $file): bool => 1 === preg_match('/DelayStamp|Recoverable\w*Exception|retryDelay/', (string) file_get_contents($file)));

        // La date limite d'un paiement attend dans la base, et non dans RabbitMQ.
        self::assertSame([DatabaseUnreachable::class], array_values(array_diff(array_keys($choosing), ['App\\Infrastructure\\Messaging\\QueuedPaymentEvents'])));
    }

    /** @return list<int> */
    private static function waits(): array
    {
        $waits = [(int) new DatabaseUnreachable(new Envelope(new \stdClass()), new \RuntimeException())->getRetryDelay()];
        $strategy = self::getContainer()->get('messenger.retry.multiplier_retry_strategy.incoming');
        for ($retries = 0; $strategy->isRetryable($envelope = new Envelope(new \stdClass(), [new RedeliveryStamp($retries)])); ++$retries) {
            // Le hasard donnerait presque sûrement deux attentes différentes en vingt fois.
            for ($i = 0; $i < 20; ++$i) {
                $waits[] = $strategy->getWaitingTime($envelope);
            }
        }

        return array_values(array_unique($waits));
    }

    /**
     * Ce que Symfony demande vraiment à RabbitMQ pour cette attente, arrondi compris.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, array{array<string, mixed>, list<array{string, string}>}> par nom de file : arguments, liaisons
     */
    private function asked(array $options, string $service, int $wait): array
    {
        $name = '';
        $arguments = $links = [];
        $queue = $this->createStub(\AMQPQueue::class);
        $queue->method('setName')->willReturnCallback(static function (string $given) use (&$name): void { $name = $given; });
        $queue->method('setArguments')->willReturnCallback(static function (array $given) use (&$arguments): void { $arguments = $given; });
        $queue->method('bind')->willReturnCallback(static function (string $exchange, string $key) use (&$links): void { $links[] = [$exchange, $key]; });
        $factory = $this->createStub(AmqpFactory::class);
        $factory->method('createQueue')->willReturn($queue);

        $connection = Connection::fromDsn('amqp://rabbitmq', $options, $factory);
        // Tel que le worker le relance : reçu de la file du service, puis marqué.
        (new AmqpSender($connection, new PhpSerializer()))->send(new Envelope(new \stdClass(), [
            new AmqpReceivedStamp($this->createStub(\AMQPEnvelope::class), $service),
            new DelayStamp($wait),
            new RedeliveryStamp(1),
        ]));
        self::assertNotSame('', $name, "Aucune file pour $wait ms.");

        return [$name => [$arguments, $links]];
    }

    /** @return array{array<string, mixed>, string} les réglages d'« incoming », qui n'est pas RabbitMQ dans les tests, et le service */
    private static function transport(): array
    {
        $options = Yaml::parseFile(\dirname(__DIR__, 2).'/config/packages/messenger.yaml', Yaml::PARSE_CONSTANT)['messenger']['transports']['incoming']['options'];
        $options['delay']['queue_name_pattern'] = str_replace('%%', '%', $options['delay']['queue_name_pattern']);

        return [$options, array_key_first($options['queues'])];
    }
}
