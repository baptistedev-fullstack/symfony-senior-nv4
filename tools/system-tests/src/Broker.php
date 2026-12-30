<?php

namespace App;

use Symfony\Component\HttpClient\HttpClient;

/**
 * RabbitMQ, vu par le compte de chaque service et par celui des essais.
 */
final class Broker
{
    /** @var array<string, \AMQPChannel> */
    private array $channels = [];

    /**
     * Les messages prêts, au moment même : l'API, elle, a quelques secondes de retard.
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
     */
    public function waiting(): array
    {
        $waiting = [];
        foreach ($this->api('queues/%2F') as $queue) {
            $name = (string) $queue['name'];
            if ('unrouted' === $name) {
                continue;
            }
            $waiting[$name] = (int) ($queue['messages'] ?? 0);
            if (\in_array($name, Databases::SERVICES, true)) {
                $waiting[$name] = $this->ready($name, $name) + (int) ($queue['messages_unacknowledged'] ?? 0);
            }
        }

        return array_filter($waiting);
    }

    /**
     * Publie ce corps, tel quel, avec le compte d'un service. RabbitMQ a accepté le message quand cette méthode rend la main.
     *
     * @param array<string, mixed> $attributes « headers », « user_id »…
     */
    public function publish(string $account, string $exchange, string $routingKey, string $body, array $attributes = []): void
    {
        // Un canal neuf : RabbitMQ ferme celui dont il refuse le message.
        $channel = $this->open($account);
        $channel->confirmSelect();
        $channel->setConfirmCallback(static fn (): bool => false, static fn (): never => throw new \RuntimeException('RabbitMQ refuse le message.'));
        $target = new \AMQPExchange($channel);
        $target->setName($exchange);
        $target->publish($body, $routingKey, \AMQP_NOPARAM, ['delivery_mode' => 2, 'content_type' => 'application/json', ...$attributes]);
        $channel->waitForConfirm(5);
    }

    /**
     * Range chaque message prêt du service dans la file de délai qu'il a lui-même créée pour sa dernière relance, comme il
     * le ferait. Un worker seul n'y arrive pas : après un échec, il fait une pause.
     *
     * @return int le nombre de messages rangés, acceptés par RabbitMQ
     */
    public function delayReady(string $service): int
    {
        $links = array_values(array_filter($this->api("exchanges/%2F/delays_$service/bindings/source"), static fn (array $link): bool => str_starts_with((string) $link['destination'], "delay_{$service}_")));
        if (1 !== \count($links)) {
            throw new \RuntimeException(\count($links)." files de délai pour $service, et non une.");
        }

        $queue = new \AMQPQueue($this->channel($service));
        $queue->setName($service);
        $moved = 0;
        while (null !== $message = $queue->get()) {
            $this->publish($service, "delays_$service", (string) $links[0]['routing_key'], $message->getBody(), ['headers' => $message->getHeaders()]);
            $queue->ack((int) $message->getDeliveryTag());
            ++$moved;
        }

        return $moved;
    }

    /** Retire un message de « unrouted », seule file que le compte des essais peut lire. */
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
        return array_values(HttpClient::create(['timeout' => 10])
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
