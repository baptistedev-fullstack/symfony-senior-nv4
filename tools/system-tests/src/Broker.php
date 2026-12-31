<?php

namespace App;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * RabbitMQ, vu par le compte de chaque service et par celui des essais.
 */
final class Broker
{
    private const SERVICES = ['orders', 'stock', 'payment', 'notification'];

    /** Chaque attente avant une relance, en millisecondes. */
    private const WAITS = [500, 1000, 2000, 4000, 5000, 8000];

    /** Au-delà, les premiers messages rangés pour cinq secondes seraient déjà revenus. */
    private const DELAY_WITHIN = 4.0;

    /** @var array<string, \AMQPChannel> */
    private array $channels = [];

    private readonly HttpClientInterface $http;

    public function __construct(?HttpClientInterface $http = null)
    {
        $this->http = $http ?? HttpClient::create(['timeout' => 10]);
    }

    /**
     * Les messages prêts, au moment même : l'API, elle, a jusqu'à dix secondes de retard.
     *
     * @param string $account le propriétaire de la file, seul à pouvoir la voir
     */
    public function ready(string $account, string $queue): int
    {
        $view = new \AMQPQueue($this->channel($account));
        $view->setName($queue);
        $view->setFlags(\AMQP_PASSIVE);

        return $view->declareQueue();
    }

    /**
     * Les messages de chaque file de service ou de délai : prêts, ou chez un worker qui n'a pas fini. Sans « unrouted ».
     *
     * @return array<string, int>
     *
     * @throws \RuntimeException si l'API oublie une file : ses messages passeraient pour traités
     */
    public function waiting(): array
    {
        $queues = $this->api('queues/%2F');
        $missing = array_diff(self::queues(), array_column($queues, 'name'));
        if ([] !== $missing) {
            throw new \RuntimeException('L’API de RabbitMQ ne montre pas ces files : '.implode(', ', $missing).'.');
        }

        $waiting = [];
        foreach ($queues as $queue) {
            $name = (string) $queue['name'];
            if ('unrouted' === $name) {
                continue;
            }
            // delay_<service>_… et la file du service sont à lui, « essai » est aux essais.
            $owner = explode('_', str_replace('delay_', '', $name))[0];
            $waiting[$name] = $this->ready('essai' === $owner ? 'essais' : $owner, $name) + (int) ($queue['messages_unacknowledged'] ?? 0);
        }

        return array_filter($waiting);
    }

    /** @return list<string> les files de service et de délai, que RabbitMQ crée à son démarrage */
    public static function queues(): array
    {
        $queues = self::SERVICES;
        foreach (self::SERVICES as $service) {
            foreach (self::WAITS as $wait) {
                $queues[] = "delay_{$service}_{$wait}_retry";
            }
        }

        return $queues;
    }

    /**
     * Publie ce corps, tel quel, avec le compte d'un service. RabbitMQ a accepté le message quand cette méthode rend la main.
     *
     * @param array<string, mixed> $attributes « headers », « user_id »…
     */
    public function publish(string $account, string $exchange, string $routingKey, string $body, array $attributes = []): void
    {
        // Un canal neuf : RabbitMQ ferme celui dont il refuse le message.
        self::send($this->confirming($account), $exchange, $routingKey, $body, $attributes);
    }

    private function confirming(string $account): \AMQPChannel
    {
        $channel = $this->open($account);
        $channel->confirmSelect();
        $channel->setConfirmCallback(static fn (): bool => false, static fn (): never => throw new \RuntimeException('RabbitMQ refuse le message.'));

        return $channel;
    }

    /** @param array<string, mixed> $attributes */
    private static function send(\AMQPChannel $channel, string $exchange, string $routingKey, string $body, array $attributes): void
    {
        $target = new \AMQPExchange($channel);
        $target->setName($exchange);
        $target->publish($body, $routingKey, \AMQP_NOPARAM, ['delivery_mode' => 2, 'content_type' => 'application/json', ...$attributes]);
        $channel->waitForConfirm(5);
    }

    /**
     * Range chaque message prêt du service dans sa file de délai de cinq secondes, comme il le ferait base coupée. Un worker
     * seul n'y arrive pas : après un échec, il fait une pause.
     *
     * @return int le nombre de messages rangés, acceptés par RabbitMQ
     *
     * @throws \RuntimeException si les premiers ont eu le temps de revenir
     */
    public function delayReady(string $service): int
    {
        $start = microtime(true);
        $queue = new \AMQPQueue($this->channel($service));
        $queue->setName($service);
        // Un seul canal : une connexion par message prendrait plus que les cinq secondes.
        $channel = $this->confirming($service);
        $moved = 0;
        while (null !== $message = $queue->get()) {
            self::send($channel, "delays_$service", "delay_{$service}_5000_retry", $message->getBody(), ['headers' => $message->getHeaders()]);
            $queue->ack((int) $message->getDeliveryTag());
            ++$moved;
            if (microtime(true) - $start > self::DELAY_WITHIN) {
                throw new \RuntimeException("$moved messages rangés en plus de ".self::DELAY_WITHIN.' s : les premiers vont revenir avant la fin.');
            }
        }

        return $moved;
    }

    /** Retire un message de « unrouted ». */
    public function takeUnrouted(): ?string
    {
        $queue = new \AMQPQueue($this->channel('essais'));
        $queue->setName('unrouted');

        return $queue->get(\AMQP_AUTOACK)?->getBody();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function api(string $path): array
    {
        return array_values($this->http
            ->request('GET', "http://rabbitmq:15672/api/$path", ['auth_basic' => ['essais', (string) getenv('ESSAIS_AMQP_PASSWORD')]])
            ->toArray());
    }

    private function channel(string $account): \AMQPChannel
    {
        $channel = $this->channels[$account] ?? null;

        return null !== $channel && $channel->isConnected() ? $channel : $this->channels[$account] = $this->open($account);
    }

    /** Un canal neuf, pour ce que cette classe ne sait pas faire. */
    public function open(string $account): \AMQPChannel
    {
        $connection = new \AMQPConnection([
            'host' => 'rabbitmq', 'login' => $account, 'password' => (string) getenv(strtoupper($account).'_AMQP_PASSWORD'),
            'connect_timeout' => 5, 'read_timeout' => 5, 'write_timeout' => 5, 'rpc_timeout' => 5,
        ]);
        $connection->connect();

        return new \AMQPChannel($connection);
    }
}
