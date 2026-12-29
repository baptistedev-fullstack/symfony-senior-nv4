<?php

namespace App\Infrastructure\Bank;

use App\Application\Bank;
use App\Application\BankPayment;
use App\Application\BankRefused;
use App\Application\BankUnavailable;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * L'API de la banque. L'adresse, le jeton et les délais du client « bank.client » sont dans framework.yaml.
 */
final readonly class HttpBank implements Bank
{
    /** Des caractères visibles, sans espace, en nombre raisonnable : ce qui se garde et se publie sans surprise. */
    private const TEXT = '/^[\x21-\x7E]{1,%d}$/D';

    /** « http://hôte:port/ », avec sa barre finale. */
    private string $publicOrigin;

    public function __construct(
        #[Target('bank.client')] private HttpClientInterface $client,
        #[Autowire(env: 'BANK_PUBLIC_URL')] string $publicUrl,
    ) {
        $parts = parse_url($publicUrl);
        if (!isset($parts['scheme'], $parts['host'])) {
            throw new \InvalidArgumentException('BANK_PUBLIC_URL doit être une adresse HTTP.');
        }
        $this->publicOrigin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').'/';
    }

    public function ask(string $orderId, int $cents, \DateTimeImmutable $deadline): BankPayment
    {
        $answer = $this->post('/api/payments', 'pay-'.$orderId, [
            'reference' => $orderId,
            'amountCents' => $cents,
            'expiresAt' => $deadline->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
        ]);

        // Le client suivra cette adresse. La barre qui ferme l'origine écarte « …:8085.exemple.fr » et « …:8085@exemple.fr ».
        $url = self::text($answer, 'url', 2000);
        if (!str_starts_with($url, $this->publicOrigin)) {
            throw new BankUnavailable('La banque a rendu une adresse de paiement qui n\'est pas la sienne.');
        }

        return new BankPayment(self::text($answer, 'id', 255), $url);
    }

    public function refund(string $orderId, string $bankId, int $cents): void
    {
        $answer = $this->post('/api/refunds', 'refund-'.$orderId, ['paymentId' => $bankId, 'amountCents' => $cents]);

        self::text($answer, 'id', 255);
    }

    /**
     * @param array<string, string|int> $body
     *
     * @return array<mixed>
     */
    private function post(string $path, string $idempotencyKey, array $body): array
    {
        try {
            $response = $this->client->request('POST', $path, ['headers' => ['Idempotency-Key' => $idempotencyKey], 'json' => $body]);
            $status = $response->getStatusCode();
            if ($status >= 200 && $status < 300) {
                return $response->toArray();
            }
        } catch (ExceptionInterface $failure) {
            throw new BankUnavailable("La banque n'a pas répondu correctement à POST $path.", previous: $failure);
        }

        $error = "La banque a répondu $status à POST $path.";
        throw $status >= 400 && $status < 500 && 429 !== $status ? new BankRefused($error) : new BankUnavailable($error);
    }

    /**
     * @param array<mixed> $answer
     */
    private static function text(array $answer, string $name, int $maxLength): string
    {
        $text = $answer[$name] ?? null;
        if (!\is_string($text) || 1 !== preg_match(\sprintf(self::TEXT, $maxLength), $text)) {
            throw new BankUnavailable("La réponse de la banque n'a pas de champ « $name » valable.");
        }

        return $text;
    }
}
