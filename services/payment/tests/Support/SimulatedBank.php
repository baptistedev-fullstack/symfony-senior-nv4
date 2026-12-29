<?php

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * L'API de la banque dans les tests : elle note chaque demande et accepte tout, sauf réponse prévue par le test.
 */
final class SimulatedBank
{
    /** @var list<array{url: string, key: ?string, body: string, options: array<string, mixed>}> */
    public array $requests = [];

    /** @var list<ResponseInterface> les prochaines réponses, avant de tout accepter */
    public array $answers = [];

    /** Elle ne répond plus, quoi qu'il y ait dans « answers ». */
    public bool $isDown = false;

    /** Ce qui arrive ailleurs pendant l'appel, une seule fois. */
    public ?\Closure $meanwhile = null;

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options): ResponseInterface
    {
        $key = $options['normalized_headers']['idempotency-key'][0] ?? null;
        $this->requests[] = ['url' => $method.' '.$url, 'key' => null === $key ? null : substr($key, \strlen('Idempotency-Key: ')), 'body' => $options['body'], 'options' => $options];

        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        if (null !== $meanwhile) {
            $meanwhile();
        }

        return $this->isDown ? self::cut() : array_shift($this->answers) ?? self::accepts();
    }

    public static function accepts(): ResponseInterface
    {
        return new JsonMockResponse(['id' => 'banque-1', 'url' => 'http://127.0.0.1:8085/payer/banque-1'], ['http_code' => 201]);
    }

    /** La demande est partie, la réponse n'arrive pas. */
    public static function cut(): ResponseInterface
    {
        return new MockResponse((static function (): \Generator {
            yield new TransportException('Connexion coupée.');
        })());
    }
}
