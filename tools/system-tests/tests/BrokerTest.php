<?php

namespace App\Tests;

use App\Broker;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;

/**
 * Sans RabbitMQ : la liste des files, dont dépend l'attente du calme.
 */
final class BrokerTest extends TestCase
{
    /** Une file oubliée par l'API ne compterait aucun message : « tout est calme », à tort. */
    public function testAMissingQueueIsNotTakenForAnEmptyOne(): void
    {
        $all = Broker::queues();
        self::assertCount(28, $all);

        foreach ([[], ...array_map(static fn (string $name): array => array_diff($all, [$name]), $all)] as $shown) {
            $answer = array_map(static fn (string $name): array => ['name' => $name], array_values($shown));
            try {
                (new Broker(new MockHttpClient(new JsonMockResponse($answer))))->waiting();
                self::fail(\count($shown).' files montrées, et aucune erreur.');
            } catch (\RuntimeException $error) {
                self::assertSame('L’API de RabbitMQ ne montre pas ces files : '.implode(', ', array_diff($all, $shown)).'.', $error->getMessage());
            }
        }
    }

    public function testTheseAreTheQueuesOfTheDefinitions(): void
    {
        $definitions = json_decode((string) file_get_contents('/infra/rabbitmq/definitions.template.json'), true, flags: \JSON_THROW_ON_ERROR);

        self::assertEqualsCanonicalizing([...Broker::queues(), 'unrouted'], array_column($definitions['queues'], 'name'));
    }
}
