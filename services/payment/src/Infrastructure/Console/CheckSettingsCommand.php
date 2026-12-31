<?php

namespace App\Infrastructure\Console;

use App\Application\PaymentDelay;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lancée par « payment-migrate », que tout le service attend : un mauvais réglage arrête le démarrage, avec un message
 * clair, au lieu de faire redémarrer le relais et les workers en boucle.
 */
#[AsCommand(name: 'app:payment:check', description: 'Contrôle les réglages du Paiement.')]
final readonly class CheckSettingsCommand
{
    /** La taille minimale d'un secret, en octets, selon Standard Webhooks. */
    private const SECRET_BYTES = 24;

    public function __construct(
        #[Autowire(env: 'PAYMENT_DELAY')] private string $delay,
        #[Autowire(env: 'BANK_INTERNAL_URL')] private string $bankUrl,
        #[Autowire(env: 'BANK_PUBLIC_URL')] private string $bankPublicUrl,
        #[\SensitiveParameter] #[Autowire(env: 'BANK_API_TOKEN')] private string $apiToken,
        #[\SensitiveParameter] #[Autowire(env: 'BANK_WEBHOOK_SECRET')] private string $webhookSecret,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $errors = [];
        try {
            new PaymentDelay($this->delay);
        } catch (\InvalidArgumentException $error) {
            $errors[] = $error->getMessage();
        }
        foreach (['BANK_INTERNAL_URL' => $this->bankUrl, 'BANK_PUBLIC_URL' => $this->bankPublicUrl] as $name => $url) {
            if (!\in_array(parse_url($url, \PHP_URL_SCHEME), ['http', 'https'], true) || !\is_string(parse_url($url, \PHP_URL_HOST))) {
                $errors[] = $name.' doit être une adresse HTTP.';
            }
        }
        // Les valeurs secrètes ne sont jamais affichées : ce message va dans les journaux.
        if (1 !== preg_match('/^[\x21-\x7E]+$/D', $this->apiToken)) {
            $errors[] = 'BANK_API_TOKEN est vide, ou contient autre chose que des caractères ASCII visibles.';
        }
        $key = str_starts_with($this->webhookSecret, 'whsec_') ? base64_decode(substr($this->webhookSecret, 6), true) : false;
        if (false === $key || \strlen($key) < self::SECRET_BYTES) {
            $errors[] = \sprintf('BANK_WEBHOOK_SECRET doit être « whsec_ » suivi d’au moins %d octets en base64.', self::SECRET_BYTES);
        }

        if ([] !== $errors) {
            $io->error($errors);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
