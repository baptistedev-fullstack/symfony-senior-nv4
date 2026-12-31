<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lancée avant le site et le worker : un réglage absent arrête le démarrage avec un message clair.
 */
#[AsCommand(name: 'app:bank:check', description: 'Contrôle les jetons et les adresses de la banque.')]
final readonly class CheckSettingsCommand
{
    /** La taille minimale d'un secret, en octets, selon Standard Webhooks. */
    private const SECRET_BYTES = 24;

    public function __construct(
        #[\SensitiveParameter] #[Autowire(env: 'BANK_API_TOKEN')] private string $apiToken,
        #[\SensitiveParameter] #[Autowire(env: 'BANK_WEBHOOK_SECRET')] private string $webhookSecret,
        #[Autowire(env: 'BANK_PUBLIC_URL')] private string $publicUrl,
        #[Autowire(env: 'BANK_INTERNAL_URL')] private string $internalUrl,
        #[Autowire(env: 'SHOP_PUBLIC_URL')] private string $shopUrl,
        #[Autowire(env: 'PAYMENT_WEBHOOK_URL')] private string $webhookUrl,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $errors = [];
        if ('' === $this->apiToken) {
            $errors[] = 'BANK_API_TOKEN est vide.';
        }
        // La valeur n'est jamais affichée : le message irait dans les journaux.
        $key = str_starts_with($this->webhookSecret, 'whsec_') ? base64_decode(substr($this->webhookSecret, 6), true) : false;
        if (false === $key || \strlen($key) < self::SECRET_BYTES) {
            $errors[] = \sprintf('BANK_WEBHOOK_SECRET doit être « whsec_ » suivi d’au moins %d octets en base64.', self::SECRET_BYTES);
        }
        foreach (['BANK_PUBLIC_URL' => $this->publicUrl, 'BANK_INTERNAL_URL' => $this->internalUrl, 'SHOP_PUBLIC_URL' => $this->shopUrl, 'PAYMENT_WEBHOOK_URL' => $this->webhookUrl] as $name => $url) {
            if (!\in_array(parse_url($url, \PHP_URL_SCHEME), ['http', 'https'], true) || !\is_string(parse_url($url, \PHP_URL_HOST))) {
                $errors[] = $name.' doit être une adresse HTTP.';
            }
        }

        if ([] !== $errors) {
            $io->error($errors);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
