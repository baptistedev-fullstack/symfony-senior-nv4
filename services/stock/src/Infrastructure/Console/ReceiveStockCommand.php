<?php

namespace App\Infrastructure\Console;

use App\Application\ReceiveStock;
use App\Application\Refusal\UnknownItem;
use App\Domain\Refusal\InvalidDelivery;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:stock:receive', description: 'Enregistre une livraison')]
final readonly class ReceiveStockCommand
{
    public function __construct(private ReceiveStock $receiveStock)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Référence du produit, par exemple THEIERE')] string $ref,
        #[Argument('Nombre d\'exemplaires reçus')] string $count,
    ): int {
        try {
            // Contrôlée avant de la chercher en base, qui refuserait des octets invalides.
            if (1 !== preg_match('/^[A-Z][A-Z0-9]{1,19}$/D', $ref)) {
                throw new UnknownItem();
            }
            if (1 !== preg_match('/^\d{1,9}$/D', $count)) {
                throw new InvalidDelivery();
            }
            ($this->receiveStock)($ref, (int) $count);
        } catch (UnknownItem) {
            return $this->explain($io, 'Aucun article en stock sous cette référence.');
        } catch (InvalidDelivery) {
            return $this->explain($io, "Une livraison compte de 1 à 10\u{202F}000 exemplaires, et ne porte pas le stock au-delà d'un million.");
        }
        $io->writeln('Livraison enregistrée.');

        return Command::SUCCESS;
    }

    private function explain(SymfonyStyle $io, string $message): int
    {
        $io->getErrorStyle()->error($message);

        return Command::FAILURE;
    }
}
