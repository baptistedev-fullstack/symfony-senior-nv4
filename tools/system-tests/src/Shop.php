<?php

namespace App;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * La boutique, utilisée comme par un navigateur : par ses pages et ses formulaires.
 */
final class Shop
{
    /**
     * @param array<string, int> $quantities par produit
     * @param ?string            $formId     celui d'un envoi à refaire ; un neuf par défaut
     *
     * @return string la référence de la commande
     */
    public function order(array $quantities, string $email, ?string $formId = null): string
    {
        $response = $this->submit('/commander', ['form_id' => $formId ?? self::formId(), 'quantities' => $quantities, 'email' => $email]);
        $location = $response->getHeaders(false)['location'][0] ?? '';
        if (303 !== $response->getStatusCode() || 1 !== preg_match('~/commande/(C-\w+)$~D', $location, $found)) {
            throw new \RuntimeException("La boutique refuse la commande : réponse {$response->getStatusCode()}.");
        }

        return $found[1];
    }

    /** L'état affiché au client : checking, to_pay, confirmed, refused ou cancelled. */
    public function status(string $reference): string
    {
        $page = $this->request('GET', "/commande/$reference")->getContent();

        return 1 === preg_match('/<p class="status (\w+)"/', $page, $found) ? $found[1] : throw new \RuntimeException('La page ne montre aucun état.');
    }

    public function waitFor(string $reference, string $status, int $seconds = 20): void
    {
        $deadline = microtime(true) + $seconds;
        while ($status !== $current = $this->status($reference)) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException("Après $seconds s, la commande est « $current » et non « $status ».");
            }
            usleep(100_000);
        }
    }

    public function cancel(string $reference): void
    {
        $status = $this->submit("/commande/$reference/annuler")->getStatusCode();
        if (303 !== $status) {
            throw new \RuntimeException("La boutique refuse l'annulation : réponse $status.");
        }
    }

    /** @param array<string, mixed> $fields */
    private function submit(string $path, array $fields = []): ResponseInterface
    {
        // Le jeton fixe et l'en-tête Origin : la protection CSRF sans session de Symfony compare l'origine à l'adresse.
        return $this->request('POST', $path, ['body' => ['_token' => 'csrf-token', ...$fields], 'headers' => ['Origin' => getenv('SHOP_PUBLIC_URL')]]);
    }

    /** @param array<string, mixed> $options */
    private function request(string $method, string $path, array $options = []): ResponseInterface
    {
        // Le conteneur appelle « orders », mais demande l'adresse que le navigateur voit : la boutique n'accepte qu'elle.
        $options['headers']['Host'] = self::host((string) getenv('SHOP_PUBLIC_URL'));

        return HttpClient::create(['max_redirects' => 0, 'timeout' => 10])->request($method, "http://orders:8080$path", $options);
    }

    public static function host(string $url): string
    {
        return parse_url($url, \PHP_URL_HOST).':'.parse_url($url, \PHP_URL_PORT);
    }

    /** Un UUID v4, comme celui que la page donne au formulaire. */
    public static function formId(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = \chr(\ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = \chr(\ord($bytes[8]) & 0x3F | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
