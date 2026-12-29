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
     * Chaque file est liée à l'échangeur de chaque publicateur, type par type.
     */
    public function testEachQueueReceivesExactlyItsEvents(): void
    {
        $expected = ['unrouted --> queue unrouted'];
        foreach (self::SERVICES as $service) {
            $expected[] = "retry_$service --> queue $service";
        }
        foreach (self::EVENTS as $type => [$publisher, $listeners]) {
            foreach ($listeners as $listener) {
                $expected[] = "events_$publisher -$type-> queue $listener";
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
     * Relier son échangeur de délai à l'échangeur de publication d'un autre ferait passer n'importe quel type.
     */
    #[DataProvider('services')]
    public function testAServiceConnectsOnlyItsOwnExchanges(string $account): void
    {
        $connect = function (string $destination) use ($account): void {
            $exchange = $this->exchange($this->channel($account), $destination);
            $exchange->bind("delays_$account", 'essai');
            $exchange->unbind("delays_$account", 'essai');
        };

        foreach (self::PUBLISHERS as $publisher) {
            $this->assertOnlyTheOwner($account, $publisher, fn () => $connect("events_$publisher"), "$account relie delays_$account à events_$publisher");
        }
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
            $key = "delay_{$owner}_essai";
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->tryToPublish($account, "delays_$owner", $key), "$account publie dans delays_$owner");
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->queue($this->channel($account), $own)->bind("delays_$owner", $key), "$account lie sa file à delays_$owner");
        }
    }

    /**
     * Lier une file exige d'y écrire : avec ce droit, un service ferait entrer n'importe quel type chez un autre.
     */
    #[DataProvider('services')]
    public function testAServiceLinksNoServiceQueue(string $account): void
    {
        $key = "delay_{$account}_essai";
        foreach (self::SERVICES as $queue) {
            // Même la sienne : RabbitMQ crée toutes ces liaisons à son démarrage.
            $this->assertForbidden($account, fn () => $this->queue($this->channel($account), $queue)->bind("delays_$account", $key), "$account lie la file $queue");
        }

        $this->queue($this->channel($account), $this->createDelayQueue($account, $account))->bind("delays_$account", $key);
    }

    #[DataProvider('services')]
    public function testADelayQueueSendsBackOnlyToItsOwnExchanges(string $account): void
    {
        foreach (self::PUBLISHERS as $publisher) {
            $create = fn () => $this->createDelayQueue($account, $account, ['x-dead-letter-exchange' => "events_$publisher"]);
            $this->assertOnlyTheOwner($account, $publisher, $create, "$account crée une file de délai renvoyée vers events_$publisher");
        }
        foreach (self::EVENTS as $type => [$publisher]) {
            if (\in_array($account, self::PUBLISHERS, true)) {
                $create = fn () => $this->createDelayQueue($account, $account, ['x-dead-letter-exchange' => "events_$account", 'x-dead-letter-routing-key' => $type]);
                $this->assertOnlyTheOwner($account, $publisher, $create, "$account crée une file de délai renvoyée avec la clé $type");
            }
        }
        $this->createDelayQueue($account, $account);
    }

    /**
     * Un service peut encore faire entrer n'importe quelle clé dans son propre échangeur de publication, sans contrôle.
     * Aucune file n'y est liée à cette clé : le message est mis de côté, ce qui prouve aussi qu'aucune ne l'a reçu.
     */
    #[DataProvider('detours')]
    public function testAForeignEventReachesNoService(string $account, string $ownType, string $detour): void
    {
        foreach ($this->foreignTypes($account) as $foreignType) {
            $body = $this->publishThrough($detour, $account, $foreignType, $foreignType);
            self::assertSame($foreignType, $this->take('essais', 'unrouted', $body)?->getRoutingKey());
        }
    }

    /**
     * RabbitMQ route aussi sur les clés des en-têtes CC et BCC, et ne les contrôle pas sur ces deux chemins.
     */
    #[DataProvider('extraRoutingKeys')]
    public function testExtraRoutingKeysReachNoOtherService(string $account, string $ownType, string $detour, string $header, bool $ownTypeInHeader): void
    {
        [, $listeners] = self::EVENTS[$ownType];
        $foreignTypes = $this->foreignTypes($account);

        $body = $this->publishThrough($detour, $account, $ownType, $ownType);
        self::assertSame($listeners, $this->receivers($body, $listeners), 'Témoin, sans clé étrangère.');

        $body = $ownTypeInHeader
            ? $this->publishThrough($detour, $account, $ownType, $foreignTypes[0], [$header => [$ownType, ...$foreignTypes]])
            : $this->publishThrough($detour, $account, $ownType, $ownType, [$header => $foreignTypes]);
        self::assertSame($listeners, $this->receivers($body, $listeners));
    }

    /**
     * @return iterable<string, array{string, string, string, string, bool}>
     */
    public static function extraRoutingKeys(): iterable
    {
        foreach (self::detours() as $name => $detour) {
            foreach (['CC', 'BCC'] as $header) {
                yield "$name, types des autres dans $header" => [...$detour, $header, false];
                yield "$name, son type et ceux des autres dans $header" => [...$detour, $header, true];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function detours(): iterable
    {
        foreach (['orders' => 'order.placed.v1', 'stock' => 'stock.reserved.v1', 'payment' => 'payment.succeeded.v1'] as $account => $ownType) {
            foreach (['liaison entre échangeurs', 'file de délai'] as $detour) {
                yield "$account, $detour" => [$account, $ownType, $detour];
            }
        }
    }

    #[DataProvider('services')]
    public function testAServiceCannotDeleteAQueue(string $account): void
    {
        foreach ([...self::SERVICES, 'unrouted'] as $queue) {
            $this->assertForbidden($account, fn () => $this->queue($this->channel($account), $queue)->delete(), "$account supprime la file $queue");
        }

        $this->queue($this->channel($account), $this->createDelayQueue($account, $account))->delete();
    }

    /**
     * Au-delà de 1 Mio, RabbitMQ refuse le message à la publication : il n'atteint aucun worker.
     */
    public function testAMessageLargerThanOneMebibyteIsRefused(): void
    {
        $publish = function (int $size): void {
            $channel = $this->channel('stock');
            $channel->startTransaction();
            $this->exchange($channel, 'events_stock')->publish(str_repeat('a', $size), 'stock.unknown.v1');
            $channel->rollbackTransaction();
        };

        $publish(1_048_576);

        try {
            $publish(1_048_577);
        } catch (\AMQPException $e) {
            self::assertSame(406, $e->getCode(), $e->getMessage());
            self::assertStringContainsString('max size', $e->getMessage());

            return;
        }

        self::fail('Un message de plus de 1 Mio est accepté.');
    }

    public function testAnEventNobodyListensToIsKeptAside(): void
    {
        $first = $this->publish('stock', 'events_stock', 'stock.unknown.v1');
        $second = $this->publish('stock', 'events_stock', 'stock.unknown.v1');

        // Le second d'abord : chercher un message laisse les autres en place, car ils signalent un vrai défaut.
        self::assertSame('stock.unknown.v1', $this->take('essais', 'unrouted', $second)?->getRoutingKey());
        self::assertSame('stock.unknown.v1', $this->take('essais', 'unrouted', $first)?->getRoutingKey());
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
     * @param array<string, list<string>> $headers
     *
     * @return string le corps du message, unique
     */
    private function publish(string $account, string $exchange, string $routingKey, array $headers = []): string
    {
        $body = bin2hex(random_bytes(8));
        $this->exchange($this->channel($account), $exchange)->publish($body, $routingKey, \AMQP_NOPARAM, ['delivery_mode' => 2, 'headers' => $headers]);

        return $body;
    }

    /**
     * Publie dans l'échangeur de délai du compte, relié à son échangeur de publication par l'un des deux chemins permis.
     *
     * @param array<string, list<string>> $headers
     */
    private function publishThrough(string $detour, string $account, string $bindingKey, string $routingKey, array $headers = []): string
    {
        if ('file de délai' === $detour) {
            // Sans clé de renvoi, le message garde toutes les siennes.
            $queue = $this->createDelayQueue($account, $account, ['x-dead-letter-exchange' => "events_$account"]);
            $this->queue($this->channel($account), $queue)->bind("delays_$account", $bindingKey);
            $body = $this->publish($account, "delays_$account", $routingKey, $headers);
            $this->queue($this->channel($account), $queue)->unbind("delays_$account", $bindingKey);

            return $body;
        }

        $publisher = $this->exchange($this->channel($account), "events_$account");
        $publisher->bind("delays_$account", $bindingKey);
        $body = $this->publish($account, "delays_$account", $routingKey, $headers);
        $publisher->unbind("delays_$account", $bindingKey);

        return $body;
    }

    /**
     * @return non-empty-list<string>
     */
    private function foreignTypes(string $account): array
    {
        $types = array_keys(array_filter(self::EVENTS, static fn (array $event) => $event[0] !== $account));
        self::assertNotEmpty($types);

        return $types;
    }

    /**
     * Retire ce message des files de service.
     *
     * @param list<string> $expected
     *
     * @return list<string> les services qui l'ont reçu, ceux qu'on attend d'abord
     */
    private function receivers(string $body, array $expected): array
    {
        $received = array_filter($expected, fn (string $service) => null !== $this->take($service, $service, $body));
        // RabbitMQ sert toutes les files d'un même message au même instant, à quelques millisecondes près.
        usleep(100000);
        $others = array_filter(array_diff(self::SERVICES, $expected), fn (string $service) => null !== $this->take($service, $service, $body, 0));

        return [...$received, ...$others];
    }

    private function peek(string $account, string $name): void
    {
        $queue = $this->queue($this->channel($account), $name);
        if ($message = $queue->get()) {
            $queue->nack((int) $message->getDeliveryTag(), \AMQP_REQUEUE);
        }
    }

    /**
     * Retire ce message de la file, et remet les autres.
     */
    private function take(string $account, string $name, string $body, int $seconds = 5): ?\AMQPEnvelope
    {
        $queue = $this->queue($this->channel($account), $name);
        $others = [];
        $deadline = microtime(true) + $seconds;
        do {
            $message = $queue->get();
            if (null === $message) {
                usleep(5000);
            } elseif ($message->getBody() === $body) {
                $queue->ack((int) $message->getDeliveryTag());
                break;
            } else {
                $others[] = (int) $message->getDeliveryTag();
            }
        } while (null !== $message || microtime(true) < $deadline);
        foreach ($others as $tag) {
            $queue->nack($tag, \AMQP_REQUEUE);
        }

        return $message;
    }

    /**
     * Crée, avec ce compte, une file de délai au nom du propriétaire et la rend. Elle disparaît après cinq secondes.
     *
     * @param array<string, string>|null $deadLetter
     */
    private function createDelayQueue(string $account, string $owner, ?array $deadLetter = null): string
    {
        $name = "delay_{$owner}_1_essai_".bin2hex(random_bytes(4));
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
