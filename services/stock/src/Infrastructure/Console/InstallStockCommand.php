<?php

namespace App\Infrastructure\Console;

use App\Application\StockItems;
use App\Application\Transaction;
use App\Domain\StockItem;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Lancée à chaque démarrage : elle ajoute les articles absents, sans toucher aux autres.
 */
#[AsCommand(name: 'app:stock:install', description: 'Ajoute les articles qui manquent au stock, sans rien remettre à zéro')]
final readonly class InstallStockCommand
{
    private const STOCK = ['THEIERE' => 20, 'TASSE' => 50, 'BOITE' => 10, 'INFUSEUR' => 1];

    public function __construct(
        private StockItems $items,
        private Transaction $transaction,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $this->transaction->run(function (): void {
            $known = $this->items->getForChange(array_keys(self::STOCK));
            foreach (array_diff_key(self::STOCK, $known) as $ref => $available) {
                $this->items->add(StockItem::open($ref, $available));
            }
        });
        $io->writeln('Stock installé.');

        return Command::SUCCESS;
    }
}
