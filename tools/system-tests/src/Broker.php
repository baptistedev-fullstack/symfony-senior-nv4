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
     */
    public function waiting(): array
    {
        $waiting = [];
        foreach ($this->api('queues/%2F') as $queue) {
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
     * Range chaque message prêt du service dans sa file de délai de cinq secondes, comme il le ferait base coupée. Un worker
     * seul n'y arrive pas : après un échec, il fait une pause.
     *
     * @return int le nombre de messages rangés, acceptés par RabbitMQ
     */
    public function delayReady(string $service): int
    {
        $queue = new \AMQPQueue($this->channel($service));
        $queue->setName($service);
        $moved = 0;
        while (null !== $message = $queue->get()) {
            $this->publish($service, "delays_$service", "delay_{$service}_5000_retry", $message->getBody(), ['headers' => $message->getHeaders()]);
            $queue->ack((int) $message->getDeliveryTag());
            ++$moved;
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
