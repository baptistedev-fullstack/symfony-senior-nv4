<?php

namespace App\Tests;

use App\BankClient;
use App\Broker;
use App\Databases;
use App\Report;
use App\Shop;
use App\Stack;
use Symfony\Component\HttpClient\HttpClient;

/**
 * Pour un essai de l'ensemble : la boutique, la banque, les bases et RabbitMQ, déjà lancés.
 */
trait UsesTheStack
{
    private static Databases $databases;
    private static Broker $broker;
    private static BankClient $bank;
    private static Shop $shop;

    public static function setUpBeforeClass(): void
    {
        self::$databases = new Databases();
        self::$broker = new Broker();
        self::$bank = new BankClient(self::$databases);
        self::$shop = new Shop();
    }

    private static function settle(int $seconds = 90): void
    {
        (new Stack(self::$databases, self::$broker, self::$bank))->waitUntilSettled($seconds);
    }

    private static function report(bool $final = true): Report
    {
        return Report::read(self::$databases, self::$broker, self::$bank, $final);
    }

    private static function assertTheReportIsTrue(): void
    {
        $report = self::report();
        self::assertSame([], $report->errors);
        self::assertGreaterThan(0, array_sum($report->orders));
    }

    /** Une adresse par commande : un email trouvé ne peut venir que d'elle. */
    private static function email(): string
    {
        return 'camille.'.bin2hex(random_bytes(6)).'@exemple.fr';
    }

    /** Une commande d'une tasse, prête à être payée. */
    private static function orderToPay(?string $email = null): string
    {
        $reference = self::$shop->order(['TASSE' => 1], $email ?? self::email());
        self::$shop->waitFor($reference, 'to_pay');

        return $reference;
    }

    private static function paidOrder(?string $email = null): string
    {
        $reference = self::orderToPay($email);
        self::$bank->act(self::$databases->orderId($reference), 'pay');
        self::$shop->waitFor($reference, 'confirmed');

        return $reference;
    }

    /**
     * @return list<string> les sujets des emails reçus à cette adresse, du premier au dernier
     */
    private static function subjects(string $email): array
    {
        $messages = HttpClient::create(['timeout' => 10])->request('GET', 'http://mailpit:8025/api/v1/search', [
            'query' => ['query' => "to:\"$email\"", 'limit' => 100],
        ])->toArray()['messages'];

        return array_reverse(array_column($messages, 'Subject'));
    }

    /**
     * Un message reste dans une file de délai de Stock, que personne ne lit, le temps de ce travail.
     */
    private static function withAMessageInRabbitMq(callable $work): void
    {
        $queue = new \AMQPQueue(self::$broker->open('stock'));
        $queue->setName('delay_stock_essai');
        $queue->setFlags(\AMQP_DURABLE);
        $queue->declareQueue();
        try {
            $queue->bind('delays_stock', 'essai');
            self::$broker->publish('stock', 'delays_stock', 'essai', '{}');
            $work();
        } finally {
            $queue->delete();
        }
    }

    /**
     * Écrit avec le compte du service : celui des essais ne peut que lire.
     */
    private static function write(string $service, string $sql): int
    {
        $connection = new \PDO("pgsql:host=postgres;dbname=$service;connect_timeout=5", $service, (string) getenv(strtoupper($service).'_DB_PASSWORD'));

        return (int) $connection->exec($sql);
    }
}
