<?php

namespace App\Tests;

use App\Broker;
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

    /** Chaque attente avant une relance, en millisecondes. DelayQueuesTest, dans chaque service, prouve qu'il n'y en a pas d'autre. */
    private const WAITS = [500, 1000, 2000, 4000, 5000, 8000];

    /**
     * Une file absente à la publication perdrait le message sans avertissement.
     */
    public function testQueuesExistBeforeAnyServiceStarts(): void
    {
        $queues = [];
        foreach ($this->supervise('queues/%2F') as $queue) {
            if (!str_starts_with($queue['name'], 'delay_') && 'essai' !== $queue['name']) {
                $queues[$queue['name']] = [$queue['type'], $queue['durable'], $queue['arguments']['x-delivery-limit'] ?? null];
            }
        }

        // -1 : sans limite, RabbitMQ ne jette jamais un message trop souvent redistribué.
        self::assertEquals(array_fill_keys([...self::SERVICES, 'unrouted'], ['quorum', true, -1]), $queues);
    }

    /** Toutes, dès le démarrage : une file de délai créée par une relance pourrait perdre son premier message. */
    public function testTheDelayQueuesExistToo(): void
    {
        $expected = [];
        foreach (self::SERVICES as $service) {
            foreach (self::WAITS as $wait) {
                $expected[self::delayQueue($service, $wait)] = self::delayArguments($service, $wait);
            }
        }

        $queues = [];
        foreach ($this->supervise('queues/%2F') as $queue) {
            if (str_starts_with($queue['name'], 'delay_')) {
                self::assertSame(['quorum', true], [$queue['type'], $queue['durable']]);
                $queues[$queue['name']] = $queue['arguments'];
            }
        }

        self::assertEquals($expected, $queues);
    }

    public function testTheExchanges(): void
    {
        $exchanges = [];
        foreach ($this->supervise('exchanges/%2F') as $exchange) {
            // « essai » n'existe que pour ces essais.
            if (!\in_array($exchange['name'], ['', 'essai'], true) && !str_starts_with($exchange['name'], 'amq.')) {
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
            foreach (self::WAITS as $wait) {
                $queue = self::delayQueue($service, $wait);
                $expected[] = "delays_$service -$queue-> queue $queue";
            }
        }
        foreach (self::EVENTS as $type => [$publisher, $listeners]) {
            foreach ($listeners as $listener) {
                $expected[] = "events_$publisher -$type-> queue $listener";
            }
        }

        $bindings = [];
        foreach ($this->supervise('bindings/%2F') as $binding) {
            // Chaque file est liée d'office à l'échangeur par défaut.
            if (!\in_array($binding['source'], ['', 'essai'], true)) {
                $bindings[] = "{$binding['source']} -{$binding['routing_key']}-> {$binding['destination_type']} {$binding['destination']}";
            }
        }

        self::assertEqualsCanonicalizing($expected, $bindings);
    }

    /** Le bilan et l'attente du calme voient une relance tout de suite, et elle revient à son service. */
    #[DataProvider('services')]
    public function testAWaitingRetryIsSeenAtOnce(string $account): void
    {
        $queue = self::delayQueue($account, 4000);
        $body = $this->publish($account, "delays_$account", $queue);
        self::assertSame(1, (new Broker())->waiting()[$queue] ?? 0);
        self::assertSame($account, $this->take($account, $account, $body, 10)?->getRoutingKey());
    }

    /** Ce que fait tests/verifier-pertes.sh avec deux cents messages : tous rangés avant que le premier revienne, puis tous rendus. */
    public function testReadyMessagesAreDelayedTogether(): void
    {
        $broker = new Broker();
        for ($i = 0; $i < 200; ++$i) {
            $broker->publish('stock', 'retry_stock', 'stock', "{\"essai\": $i}");
        }

        self::assertSame(200, $broker->delayReady('stock'));
        // Pas « waiting() », qui ajoute les messages non acquittés vus par l'API : en retard, elle en montre parfois un déjà rangé.
        self::assertSame([200, 0], [$broker->ready('stock', 'delay_stock_5000_retry'), $broker->ready('stock', 'stock')]);

        $deadline = microtime(true) + 15;
        while (200 !== $broker->ready('stock', 'stock') && microtime(true) < $deadline) {
            usleep(200_000);
        }
        $queue = new \AMQPQueue($broker->open('stock'));
        $queue->setName('stock');
        self::assertSame(200, $queue->purge());
    }

    #[DataProvider('services')]
    public function testAServiceReadsOnlyItsQueue(string $account): void
    {
        foreach (array_combine(self::SERVICES, self::SERVICES) + ['unrouted' => 'essais'] as $queue => $owner) {
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->peek($account, $queue), "$account lit la file $queue");
        }
        $this->peek('essais', 'unrouted');

        // Pas même les siennes. RabbitMQ exige ce droit pour créer une file de délai : voir testAServiceCreatesNoDelayQueue.
        foreach (self::SERVICES as $owner) {
            foreach (self::WAITS as $wait) {
                $queue = self::delayQueue($owner, $wait);
                $this->assertForbidden($account, fn () => $this->peek($account, $queue), "$account lit la file $queue");
            }
        }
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
     * Messenger redéclare la file et sa liaison à chaque relance : permis à son service, et à lui seul.
     */
    #[DataProvider('services')]
    public function testAServiceDeclaresAgainOnlyItsDelayQueues(string $account): void
    {
        foreach (self::SERVICES as $owner) {
            foreach (self::WAITS as $wait) {
                $name = self::delayQueue($owner, $wait);
                $this->assertOnlyTheOwner($account, $owner, function () use ($account, $owner, $wait, $name): void {
                    $this->declare($account, $name, self::delayArguments($owner, $wait));
                    $this->queue($this->channel($account), $name)->bind("delays_$owner", $name);
                }, "$account redéclare $name");
            }
        }
    }

    /**
     * Une file toute neuve oublie un message pourtant confirmé si RabbitMQ est tué dans sa première seconde.
     */
    #[DataProvider('services')]
    public function testAServiceCreatesNoDelayQueue(string $account): void
    {
        foreach (["delay_{$account}_600_retry", "delay_{$account}_500_retry_2026-12-30", "delay_{$account}_500_delay", "delay_{$account}_essai", "delay_{$account}_500_retry2"] as $name) {
            $this->assertForbidden($account, fn () => $this->declare($account, $name, self::delayArguments($account, 500)), "$account crée $name");
        }
    }

    /**
     * Écrire dans l'échangeur de délai d'un autre, ce serait écrire dans sa file ; y lier la sienne, ce serait copier
     * ses relances, donc l'email que reçoit Notification.
     */
    #[DataProvider('services')]
    public function testAServiceUsesOnlyItsDelayExchange(string $account): void
    {
        foreach (self::SERVICES as $owner) {
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->tryToPublish($account, "delays_$owner", self::delayQueue($owner, 500)), "$account publie dans delays_$owner");
            $this->assertOnlyTheOwner($account, $owner, fn () => $this->linkAndUnlink($account, self::delayQueue($account, 8000), "delays_$owner"), "$account lie sa file à delays_$owner");
        }
    }

    /**
     * Lier une file exige d'y écrire : avec ce droit, un service ferait entrer n'importe quel type chez un autre.
     */
    #[DataProvider('services')]
    public function testAServiceLinksNoServiceQueue(string $account): void
    {
        foreach (self::SERVICES as $queue) {
            // Même la sienne : RabbitMQ crée toutes ces liaisons à son démarrage.
            $this->assertForbidden($account, fn () => $this->linkAndUnlink($account, $queue, "delays_$account"), "$account lie la file $queue");
        }

        $this->linkAndUnlink($account, self::delayQueue($account, 8000), "delays_$account");
    }

    /**
     * Le renvoi d'une file de délai ferait entrer n'importe quel type chez un autre : il ne se change pas.
     */
    #[DataProvider('services')]
    public function testADelayQueueSendsBackOnlyToItsService(string $account): void
    {
        $name = self::delayQueue($account, 500);
        $detours = array_map(static fn (string $publisher): array => ['x-dead-letter-exchange' => "events_$publisher"], self::PUBLISHERS);
        foreach ([...$detours, ['x-dead-letter-exchange' => ''], ['x-dead-letter-routing-key' => 'order.placed.v1']] as $detour) {
            try {
                $this->declare($account, $name, $detour + self::delayArguments($account, 500));
                self::fail("Permis, alors que ce devrait être refusé : $name, avec ".json_encode($detour));
            } catch (\AMQPException $e) {
                self::assertSame(406, $e->getCode(), $e->getMessage());
                self::assertStringContainsString("inequivalent arg '".array_key_first($detour)."'", $e->getMessage());
            }
        }
        $this->declare($account, $name, self::delayArguments($account, 500));
    }

    /**
     * Un service peut encore faire entrer n'importe quelle clé dans son propre échangeur de publication, sans contrôle.
     * Aucune file n'y est liée à cette clé : le message est mis de côté, ce qui prouve aussi qu'aucune ne l'a reçu.
     */
    #[DataProvider('publishers')]
    public function testAForeignEventReachesNoService(string $account, string $ownType): void
    {
        foreach ($this->foreignTypes($account) as $foreignType) {
            $body = $this->publishThroughDelays($account, $foreignType, $foreignType);
            self::assertSame($foreignType, $this->take('essais', 'unrouted', $body)?->getRoutingKey());
        }
    }

    /**
     * RabbitMQ route aussi sur les clés des en-têtes CC et BCC, et ne les contrôle pas sur ce chemin.
     */
    #[DataProvider('extraRoutingKeys')]
    public function testExtraRoutingKeysReachNoOtherService(string $account, string $ownType, string $header, bool $ownTypeInHeader): void
    {
        [, $listeners] = self::EVENTS[$ownType];
        $foreignTypes = $this->foreignTypes($account);

        $body = $this->publishThroughDelays($account, $ownType, $ownType);
        self::assertSame($listeners, $this->receivers($body, $listeners), 'Témoin, sans clé étrangère.');

        $body = $ownTypeInHeader
            ? $this->publishThroughDelays($account, $ownType, $foreignTypes[0], [$header => [$ownType, ...$foreignTypes]])
            : $this->publishThroughDelays($account, $ownType, $ownType, [$header => $foreignTypes]);
        self::assertSame($listeners, $this->receivers($body, $listeners));
    }

    /**
     * @return iterable<string, array{string, string, string, bool}>
     */
    public static function extraRoutingKeys(): iterable
    {
        foreach (self::publishers() as $account => $publisher) {
            foreach (['CC', 'BCC'] as $header) {
                yield "$account, types des autres dans $header" => [...$publisher, $header, false];
                yield "$account, son type et ceux des autres dans $header" => [...$publisher, $header, true];
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function publishers(): iterable
    {
        yield 'orders' => ['orders', 'order.placed.v1'];
        yield 'stock' => ['stock', 'stock.reserved.v1'];
        yield 'payment' => ['payment', 'payment.succeeded.v1'];
    }

    /**
     * Redéclarer donne aussi le droit de supprimer : chacun peut supprimer ses files de délai, et aucune autre.
     */
    #[DataProvider('services')]
    public function testAServiceCannotDeleteTheQueueOfAnother(string $account): void
    {
        $others = [...self::SERVICES, 'unrouted'];
        foreach (array_diff(self::SERVICES, [$account]) as $service) {
            $others = [...$others, ...array_map(static fn (int $wait): string => self::delayQueue($service, $wait), self::WAITS)];
        }
        foreach ($others as $queue) {
            $this->assertForbidden($account, fn () => $this->queue($this->channel($account), $queue)->delete(), "$account supprime la file $queue");
        }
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
     * RabbitMQ a accepté le message quand cette méthode rend la main : sans cela, un compteur lu aussitôt dirait encore zéro.
     *
     * @param array<string, list<string>> $headers
     *
     * @return string le corps du message, unique
     */
    private function publish(string $account, string $exchange, string $routingKey, array $headers = []): string
    {
        $body = bin2hex(random_bytes(8));
        (new Broker())->publish($account, $exchange, $routingKey, $body, ['headers' => $headers]);

        return $body;
    }

    /**
     * Publie dans l'échangeur de délai du compte, relié à son échangeur de publication.
     *
     * @param array<string, list<string>> $headers
     */
    private function publishThroughDelays(string $account, string $bindingKey, string $routingKey, array $headers = []): string
    {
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

    private static function delayQueue(string $service, int $wait): string
    {
        return "delay_{$service}_{$wait}_retry";
    }

    /** @return array<string, int|string> */
    private static function delayArguments(string $service, int $wait): array
    {
        return [
            'x-queue-type' => 'quorum',
            'x-message-ttl' => $wait,
            // Dix ans : la plus longue durée que RabbitMQ accepte.
            'x-expires' => 315_360_000_000,
            'x-dead-letter-exchange' => "retry_$service",
            'x-dead-letter-routing-key' => $service,
            'x-dead-letter-strategy' => 'at-least-once',
            'x-overflow' => 'reject-publish',
        ];
    }

    /** @param array<string, int|string> $arguments */
    private function declare(string $account, string $name, array $arguments): void
    {
        $queue = $this->queue($this->channel($account), $name);
        $queue->setFlags(\AMQP_DURABLE);
        $queue->setArguments($arguments);
        $queue->declareQueue();
    }

    private function linkAndUnlink(string $account, string $name, string $exchange): void
    {
        $queue = $this->queue($this->channel($account), $name);
        $queue->bind($exchange, 'essai');
        $queue->unbind($exchange, 'essai');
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
