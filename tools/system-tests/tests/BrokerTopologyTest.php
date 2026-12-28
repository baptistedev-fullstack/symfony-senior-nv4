<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Ce que RabbitMQ crée à son démarrage, sans qu'aucun service n'ait tourné, et ce que chaque compte peut y faire.
 *
 * À côté de chaque refus, le même geste réussit avec le bon compte : sans cela, une panne passerait pour un refus.
 */
final class BrokerTopologyTest extends TestCase
{
    private const SERVICES = ['orders', 'stock', 'payment', 'notification'];

    /** Chaque événement, le service qui le publie et ceux qui l'écoutent. */
    private const EVENTS = [
        'order.placed.v1' => ['orders', ['stock', 'payment']],
        'order.contact.v1' => ['orders', ['notification']],
        'order.confirmed.v1' => ['orders', ['notification']],
        'order.refused.v1' => ['orders', ['notification']],
        'order.cancelled.v1' => ['orders', ['stock', 'payment', 'notification']],
        'stock.reserved.v1' => ['stock', ['payment']],
        'stock.refused.v1' => ['stock', ['orders']],
        'payment.requested.v1' => ['payment', ['orders']],
        'payment.succeeded.v1' => ['payment', ['orders']],
        'payment.failed.v1' => ['payment', ['orders', 'stock']],
        'payment.refunded.v1' => ['payment', ['orders', 'notification']],
    ];

    /**
     * Une file absente à la publication perdrait le message sans avertissement.
     */
    public function testQueuesExistBeforeAnyServiceStarts(): void
    {
        $queues = [];
        foreach ($this->supervise('queues/%2F') as $queue) {
            if (!str_starts_with($queue['name'], 'delay_')) {
                $queues[$queue['name']] = [$queue['type'], $queue['durable'], $queue['arguments']['x-delivery-limit'] ?? null];
            }
        }

        // -1 : sans limite, RabbitMQ ne jette jamais un message trop souvent redistribué.
        self::assertEquals(array_fill_keys([...self::SERVICES, 'unrouted'], ['quorum', true, -1]), $queues);
    }

    public function testTheExchanges(): void
    {
        $exchanges = [];
        foreach ($this->supervise('exchanges/%2F') as $exchange) {
            if ('' !== $exchange['name'] && !str_starts_with($exchange['name'], 'amq.')) {
                $exchanges[$exchange['name']] = [$exchange['type'], $exchange['durable'], $exchange['arguments']];
            }
        }
        ksort($exchanges);

        self::assertSame([
            'delays' => ['direct', true, []],
            'events' => ['topic', true, ['alternate-exchange' => 'unrouted']],
            'retry_notification' => ['fanout', true, []],
            'retry_orders' => ['fanout', true, []],
            'retry_payment' => ['fanout', true, []],
            'retry_stock' => ['fanout', true, []],
            'unrouted' => ['fanout', true, []],
        ], $exchanges);
    }

    public function testEachQueueReceivesExactlyItsEvents(): void
    {
        $expected = ['unrouted --> unrouted'];
        foreach (self::SERVICES as $service) {
            $expected[] = "retry_$service --> $service";
        }
        foreach (self::EVENTS as $type => [, $listeners]) {
            foreach ($listeners as $listener) {
                $expected[] = "events -$type-> $listener";
            }
        }

        $bindings = [];
        foreach ($this->supervise('bindings/%2F') as $binding) {
            // Chaque file est liée d'office à l'échangeur par défaut, et les files de délai vont et viennent.
            if ('' !== $binding['source'] && 'delays' !== $binding['source']) {
                $bindings[] = "{$binding['source']} -{$binding['routing_key']}-> {$binding['destination']}";
            }
        }

        self::assertEqualsCanonicalizing($expected, $bindings);
    }

    public function testAServiceReadsOnlyItsQueue(): void
    {
        foreach (self::SERVICES as $account) {
            foreach (self::SERVICES as $queue) {
                $read = function () use ($account, $queue): void {
                    $queue = $this->queue($this->channel($account), $queue);
                    if ($message = $queue->get()) {
                        $queue->nack((int) $message->getDeliveryTag(), \AMQP_REQUEUE);
                    }
                };

                if ($account === $queue) {
                    $read();
                } else {
                    $this->assertForbidden($account, $read, "$account lit la file $queue");
                }
            }
        }
    }

    #[DataProvider('services')]
    public function testAServicePublishesOnlyItsEvents(string $account): void
    {
        foreach (self::EVENTS as $type => [$publisher]) {
            $publish = fn () => $this->tryToPublish($account, 'events', $type);

            if ($account === $publisher) {
                $publish();
            } else {
                $this->assertForbidden($account, $publish, "$account publie $type");
            }
        }
    }

    /**
     * Par l'échangeur par défaut, un service écrirait dans n'importe quelle file, sous n'importe quel nom d'événement.
     */
    #[DataProvider('services')]
    public function testAServiceWritesDirectlyOnlyToItsOwnQueue(string $account): void
    {
        foreach (self::SERVICES as $queue) {
            $this->assertForbidden($account, fn () => $this->tryToPublish($account, '', $queue), "$account écrit dans la file $queue");

            $retry = fn () => $this->tryToPublish($account, "retry_$queue", $queue);
            if ($account === $queue) {
                $retry();
            } else {
                $this->assertForbidden($account, $retry, "$account relance un message de $queue");
            }
        }
    }

    /**
     * Messenger crée une file de délai par durée de relance ; son message revient ensuite par « retry_<service> ».
     */
    #[DataProvider('services')]
    public function testAServiceCreatesOnlyItsDelayQueues(string $account): void
    {
        foreach (self::SERVICES as $owner) {
            $create = function () use ($account, $owner): void {
                $name = "delay_events_{$owner}_1_retry_essai";
                $queue = $this->queue($this->channel($account), $name);
                $queue->setFlags(\AMQP_DURABLE);
                $queue->setArguments([
                    'x-queue-type' => 'quorum',
                    'x-message-ttl' => 1,
                    'x-expires' => 60000,
                    'x-dead-letter-strategy' => 'at-least-once',
                    'x-overflow' => 'reject-publish',
                    'x-dead-letter-exchange' => "retry_$account",
                    'x-dead-letter-routing-key' => $owner,
                ]);
                $queue->declareQueue();
                $queue->bind('delays', $name);
                $queue->delete();
            };

            if ($account === $owner) {
                $create();
            } else {
                $this->assertForbidden($account, $create, "$account crée une file de délai de $owner");
            }
        }
    }

    #[DataProvider('services')]
    public function testAServiceCannotDeleteAQueue(string $account): void
    {
        // Le geste qui réussit, sur une file de délai, est dans testAServiceCreatesOnlyItsDelayQueues.
        foreach ([...self::SERVICES, 'unrouted'] as $queue) {
            $this->assertForbidden($account, fn () => $this->queue($this->channel($account), $queue)->delete(), "$account supprime la file $queue");
        }
    }

    public function testAnEventNobodyListensToIsKeptAside(): void
    {
        $exchange = new \AMQPExchange($this->channel('stock'));
        $exchange->setName('events');
        $body = bin2hex(random_bytes(8));
        $exchange->publish($body, 'stock.unknown.v1');

        // La file peut contenir d'autres messages, et celui-ci met quelques millisecondes à arriver.
        $unrouted = $this->queue($this->channel('essais'), 'unrouted');
        $deadline = microtime(true) + 5;
        do {
            $message = $unrouted->get(\AMQP_AUTOACK);
            if (null === $message) {
                usleep(20000);
            }
        } while ($message?->getBody() !== $body && microtime(true) < $deadline);

        self::assertSame($body, $message?->getBody());
        self::assertSame('stock.unknown.v1', $message->getRoutingKey());
    }

    /**
     * L'image officielle accepte « guest » depuis le réseau : seule son absence protège.
     */
    public function testGuestCannotConnect(): void
    {
        $this->channel('essais');

        try {
            $this->connect('guest', 'guest');
            self::fail('Le compte guest existe.');
        } catch (\AMQPConnectionException $e) {
            self::assertStringContainsString('ACCESS_REFUSED', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function services(): iterable
    {
        foreach (self::SERVICES as $service) {
            yield $service => [$service];
        }
    }

    private function assertForbidden(string $account, \Closure $action, string $description): void
    {
        try {
            $action();
        } catch (\AMQPException $e) {
            self::assertSame(403, $e->getCode(), "$description : {$e->getMessage()}");
            self::assertStringContainsString("refused for user '$account'", $e->getMessage(), $description);

            return;
        }

        self::fail("Permis, alors que ce devrait être refusé : $description.");
    }

    /**
     * RabbitMQ contrôle le droit dès la publication ; la transaction annulée évite d'envoyer un faux événement.
     */
    private function tryToPublish(string $account, string $exchange, string $routingKey): void
    {
        $channel = $this->channel($account);
        $channel->startTransaction();
        $target = new \AMQPExchange($channel);
        $target->setName($exchange);
        $target->publish('{}', $routingKey);
        $channel->rollbackTransaction();
    }

    private function queue(\AMQPChannel $channel, string $name): \AMQPQueue
    {
        $queue = new \AMQPQueue($channel);
        $queue->setName($name);

        return $queue;
    }

    /**
     * Un canal neuf à chaque geste : RabbitMQ ferme celui qui reçoit un refus.
     */
    private function channel(string $account): \AMQPChannel
    {
        return $this->connect($account, $this->password($account));
    }

    private function connect(string $account, string $password): \AMQPChannel
    {
        $connection = new \AMQPConnection(['host' => 'rabbitmq', 'login' => $account, 'password' => $password, 'connect_timeout' => 5, 'read_timeout' => 5]);
        $connection->connect();

        return new \AMQPChannel($connection);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function supervise(string $path): array
    {
        return array_values(HttpClient::create()
            ->request('GET', "http://rabbitmq:15672/api/$path", ['auth_basic' => ['essais', $this->password('essais')]])
            ->toArray());
    }

    private function password(string $account): string
    {
        $password = getenv(strtoupper($account).'_AMQP_PASSWORD');
        self::assertIsString($password);

        return $password;
    }
}
