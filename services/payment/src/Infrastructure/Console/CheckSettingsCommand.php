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
    public function __construct(
        #[Autowire(env: 'PAYMENT_DELAY')] private string $delay,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        try {
            new PaymentDelay($this->delay);
        } catch (\InvalidArgumentException $error) {
            $io->error($error->getMessage());

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }
}
