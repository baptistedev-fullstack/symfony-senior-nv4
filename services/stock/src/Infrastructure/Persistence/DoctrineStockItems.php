<?php

namespace App\Infrastructure\Persistence;

use App\Application\StockItems;
use App\Domain\StockItem;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;

final readonly class DoctrineStockItems implements StockItems
{
    public function __construct(
        private EntityManagerInterface $manager,
        private StockItemTranslator $translator,
    ) {
    }

    public function getForChange(array $refs): array
    {
        sort($refs, \SORT_STRING);
        $items = [];
        foreach ($refs as $ref) {
            // Avec un verrou, find() relit la ligne même si Doctrine la connaît déjà.
            $record = $this->manager->find(StockItemRecord::class, $ref, LockMode::PESSIMISTIC_WRITE);
            if (null !== $record) {
                $items[$ref] = $this->translator->toDomain($record);
            }
        }

        return $items;
    }

    public function add(StockItem $item): void
    {
        $record = new StockItemRecord();
        $this->translator->copy($item, $record);
        $this->manager->persist($record);
        $this->manager->flush();
    }

    public function save(StockItem $item): void
    {
        $record = $this->manager->find(StockItemRecord::class, $item->ref)
            ?? throw new \LogicException("L'article {$item->ref} n'existe pas.");
        $this->translator->copy($item, $record);
        $this->manager->flush();
    }
}
