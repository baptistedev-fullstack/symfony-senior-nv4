<?php

namespace App\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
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

    /** Notification n'annonce rien : elle n'a pas d'échangeur de publication. */
    private const PUBLISHERS = ['orders', 'stock', 'payment'];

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
            'delays_notification' => ['direct', true, []],
            'delays_orders' => ['direct', true, []],
            'delays_payment' => ['direct', true, []],
            'delays_stock' => ['direct', true, []],
            'events' => ['topic', true, ['alternate-exchange' => 'unrouted']],
            'events_orders' => ['topic', true, ['alternate-exchange' => 'unrouted']],
            'events_payment' => ['topic', true, ['alternate-exchange' => 'unrouted']],
            'events_stock' => ['topic', true, ['alternate-exchange' => 'unrouted']],
            'retry_notification' => ['fanout', true, []],
            'retry_orders' => ['fanout', true, []],
            'retry_payment' => ['fanout', true, []],
            'retry_stock' => ['fanout', true, []],
            'unrouted' => ['fanout', true, []],
        ], $exchanges);
    }

    /**
     * « events » ne reçoit de chaque service que ses propres types, nommés un par un, puis les distribue aux files.
     */
    public function testEachQueueReceivesExactlyItsEvents(): void
    {
        $expected = ['unrouted --> queue unrouted'];
        foreach (self::SERVICES as $service) {
            $expected[] = "retry_$service --> queue $service";
        }
        foreach (self::EVENTS as $type => [$publisher, $listeners]) {
            $expected[] = "events_$publisher -$type-> exchange events";
            foreach ($listeners as $listener) {
                $expected[] = "events -$type-> queue $listener";
            }
        }

        $bindings = [];
        foreach ($this->supervise('bindings/%2F') as $binding) {
            // Chaque file est liée d'office à l'échangeur par défaut, et les files de délai vont et viennent.
            if ('' !== $binding['source'] && !str_starts_with($binding['source'], 'delays_')) {
                $bindings[] = "{$binding['source']} -{$binding['routing_key']}-> {$binding['destination_type']} {$binding['destination']}";
            }
        }

        self::assertEqualsCanonicalizing($expected, $bindings);
    }

    #[DataProvider('services')]
    public function testAServiceReadsOnlyItsQueue(string $account): void
    {
        $readable = [$account => $account];
        foreach (self::SERVICES as $service) {
            // Le propriétaire crée une file de délai ; elle disparaît seule.
            $readable[$this->createDelayQueue($service, $service)] = $service;
        }
        $queues = $readable + array_combine(self::SERVICES, self::SERVICES) + ['unrouted' => 'essais'];

        foreach ($queues as $queue => $owner) {
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->peek($account, $queue), "$account lit la file $queue");
        }
        $this->peek('essais', 'unrouted');
    }

    #[DataProvider('services')]
    public function testAServicePublishesOnlyItsEvents(string $account): void
    {
        foreach (self::EVENTS as $type => [$publisher]) {
            $this->assertOnlyTheOwner($account, $publisher, fn () => $this->tryToPublish($account, "events_$publisher", $type), "$account publie $type");

            if ($account !== $publisher && \in_array($account, self::PUBLISHERS, true)) {
                $this->assertForbidden($account, fn () => $this->tryToPublish($account, "events_$account", $type), "$account publie $type par son propre échangeur");
            }
        }
    }

    /**
     * « events » distribue tout sans contrôle : seul RabbitMQ y écrit, par les liaisons des échangeurs de publication.
     */
    #[DataProvider('services')]
    public function testNobodyWritesDirectlyToEvents(string $account): void
    {
        foreach (array_keys(self::EVENTS) as $type) {
            $this->assertForbidden($account, fn () => $this->tryToPublish($account, 'events', $type), "$account publie $type dans events");
        }

        // Le même compte, le même geste, là où il en a le droit.
        $this->tryToPublish($account, "delays_$account", 'essai');
    }

    /**
     * Relier son échangeur de délai à « events » ferait passer n'importe quel type.
     */
    #[DataProvider('services')]
    public function testNobodyConnectsAnExchangeToEvents(string $account): void
    {
        $connect = function (string $destination) use ($account): void {
            $exchange = $this->exchange($this->channel($account), $destination);
            $exchange->bind("delays_$account", 'essai');
            $exchange->unbind("delays_$account", 'essai');
        };

        $this->assertForbidden($account, fn () => $connect('events'), "$account relie delays_$account à events");
        $connect("retry_$account");
    }

    /**
     * Par l'échangeur par défaut, un service écrirait dans n'importe quelle file, sous n'importe quel nom d'événement.
     */
    #[DataProvider('services')]
    public function testAServiceWritesDirectlyOnlyToItsOwnQueue(string $account): void
    {
        foreach (self::SERVICES as $queue) {
            $this->assertForbidden($account, fn () => $this->tryToPublish($account, '', $queue), "$account écrit dans la file $queue");

            $this->assertOnlyTheOwner($account, $queue, fn () => $this->tryToPublish($account, "retry_$queue", $queue), "$account relance un message de $queue");
        }
    }

    /**
     * Messenger crée une file de délai par durée de relance ; son message revient ensuite par « retry_<service> ».
     */
    #[DataProvider('services')]
    public function testAServiceCreatesOnlyItsDelayQueues(string $account): void
    {
        foreach (self::SERVICES as $owner) {
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->createDelayQueue($account, $owner), "$account crée une file de délai de $owner");
        }
    }

    /**
     * Écrire dans l'échangeur de délai d'un autre, ce serait écrire dans sa file ; y lier la sienne, ce serait copier
     * ses relances, donc l'email que reçoit Notification.
     */
    #[DataProvider('services')]
    public function testAServiceUsesOnlyItsDelayExchange(string $account): void
    {
        $own = $this->createDelayQueue($account, $account);

        foreach (self::SERVICES as $owner) {
            $key = "delay_events_{$owner}_essai";
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->tryToPublish($account, "delays_$owner", $key), "$account publie dans delays_$owner");
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->queue($this->channel($account), $own)->bind("delays_$owner", $key), "$account lie sa file à delays_$owner");
        }
    }

    /**
     * Avec ou sans clé de renvoi : sans elle, le message garderait celle de sa publication, que rien ne contrôle.
     */
    #[DataProvider('services')]
    public function testADelayQueueCannotSendBackToEvents(string $account): void
    {
        foreach ([['x-dead-letter-routing-key' => 'payment.succeeded.v1'], []] as $key) {
            $this->assertForbidden(
                $account,
                fn () => $this->createDelayQueue($account, $account, ['x-dead-letter-exchange' => 'events'] + $key),
                "$account crée une file de délai renvoyée vers events",
            );
        }
        $this->createDelayQueue($account, $account, ['x-dead-letter-exchange' => "retry_$account"]);
    }

    /**
     * Un service peut encore faire entrer n'importe quelle clé dans son propre échangeur de publication, sans contrôle.
     * Rien ne la relie alors à « events » : le message est mis de côté, ce qui prouve aussi qu'aucune file ne l'a reçu.
     */
    #[TestWith(['orders', 'stock.reserved.v1'])]
    #[TestWith(['stock', 'payment.succeeded.v1'])]
    #[TestWith(['payment', 'order.placed.v1'])]
    public function testAForeignEventReachesNoService(string $account, string $foreignType): void
    {
        $publisher = $this->exchange($this->channel($account), "events_$account");
        $publisher->bind("delays_$account", $foreignType);
        $body = $this->publish($account, "delays_$account", $foreignType);
        self::assertSame($foreignType, $this->takeUnrouted($body)?->getRoutingKey(), 'Par une liaison entre échangeurs.');
        $publisher->unbind("delays_$account", $foreignType);

        $queue = $this->createDelayQueue($account, $account, ['x-dead-letter-exchange' => "events_$account"]);
        $this->queue($this->channel($account), $queue)->bind("delays_$account", $foreignType);
        $body = $this->publish($account, "delays_$account", $foreignType);
        self::assertSame($foreignType, $this->takeUnrouted($body)?->getRoutingKey(), 'Par une file de délai.');
        $this->queue($this->channel($account), $queue)->delete();
    }

    #[DataProvider('services')]
    public function testAServiceCannotDeleteAQueue(string $account): void
    {
        foreach ([...self::SERVICES, 'unrouted'] as $queue) {
            $this->assertForbidden($account, fn () => $this->queue($this->channel($account), $queue)->delete(), "$account supprime la file $queue");
        }

        $this->queue($this->channel($account), $this->createDelayQueue($account, $account))->delete();
    }

    public function testAnEventNobodyListensToIsKeptAside(): void
    {
        $first = $this->publish('stock', 'events_stock', 'stock.unknown.v1');
        $second = $this->publish('stock', 'events_stock', 'stock.unknown.v1');

        // Le second d'abord : chercher un message laisse les autres en place, car ils signalent un vrai défaut.
        self::assertSame('stock.unknown.v1', $this->takeUnrouted($second)?->getRoutingKey());
        self::assertSame('stock.unknown.v1', $this->takeUnrouted($first)?->getRoutingKey());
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

    private function assertOnlyTheOwner(string $account, string $owner, \Closure $action, string $description): void
    {
        if ($account === $owner) {
            $action();
        } else {
            $this->assertForbidden($account, $action, $description);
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
        $this->exchange($channel, $exchange)->publish('{}', $routingKey);
        $channel->rollbackTransaction();
    }

    /**
     * @return string le corps du message, unique
     */
    private function publish(string $account, string $exchange, string $routingKey): string
    {
        $body = bin2hex(random_bytes(8));
        $this->exchange($this->channel($account), $exchange)->publish($body, $routingKey, \AMQP_NOPARAM, ['delivery_mode' => 2]);

        return $body;
    }

    private function peek(string $account, string $name): void
    {
        $queue = $this->queue($this->channel($account), $name);
        if ($message = $queue->get()) {
            $queue->nack((int) $message->getDeliveryTag(), \AMQP_REQUEUE);
        }
    }

    /**
     * Retire ce message de « unrouted », et remet les autres.
     */
    private function takeUnrouted(string $body): ?\AMQPEnvelope
    {
        $queue = $this->queue($this->channel('essais'), 'unrouted');
        $found = null;
        $others = [];
        $deadline = microtime(true) + 5;
        while (null === $found && microtime(true) < $deadline) {
            $message = $queue->get();
            if (null === $message) {
                usleep(20000);
            } elseif ($message->getBody() === $body) {
                $queue->ack((int) $message->getDeliveryTag());
                $found = $message;
            } else {
                $others[] = (int) $message->getDeliveryTag();
            }
        }
        foreach ($others as $tag) {
            $queue->nack($tag, \AMQP_REQUEUE);
        }

        return $found;
    }

    /**
     * Crée, avec ce compte, une file de délai au nom du propriétaire et la rend. Elle disparaît après cinq secondes.
     *
     * @param array<string, string>|null $deadLetter
     */
    private function createDelayQueue(string $account, string $owner, ?array $deadLetter = null): string
    {
        $name = "delay_events_{$owner}_1_essai_".bin2hex(random_bytes(4));
        $queue = $this->queue($this->channel($account), $name);
        $queue->setFlags(\AMQP_DURABLE);
        $queue->setArguments([
            'x-queue-type' => 'quorum',
            'x-message-ttl' => 1,
            'x-expires' => 5000,
            'x-dead-letter-strategy' => 'at-least-once',
            'x-overflow' => 'reject-publish',
        ] + ($deadLetter ?? ['x-dead-letter-exchange' => "retry_$account", 'x-dead-letter-routing-key' => $account]));
        $queue->declareQueue();

        return $name;
    }

    private function exchange(\AMQPChannel $channel, string $name): \AMQPExchange
    {
        $exchange = new \AMQPExchange($channel);
        $exchange->setName($name);

        return $exchange;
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
