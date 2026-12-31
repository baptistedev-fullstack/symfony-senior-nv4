<?php

namespace App\Tests\Support\Memory;

use App\Application\StockItems;
use App\Domain\StockItem;

final class InMemoryStockItems implements StockItems
{
    /** @var array<string, StockItem> */
    private array $items = [];

    public function __construct(private readonly InMemoryTransaction $transaction)
    {
    }

    public function getForChange(array $refs): array
    {
        $this->transaction->requireOpen('lock items');
        sort($refs, \SORT_STRING);
        $items = [];
        foreach ($refs as $ref) {
            if (isset($this->items[$ref])) {
                $items[$ref] = self::copy($this->items[$ref]);
            }
        }

        return $items;
    }

    public function add(StockItem $item): void
    {
        $this->transaction->requireOpen('add item');
        if (isset($this->items[$item->ref])) {
            throw new \LogicException("L'article {$item->ref} existe déjà.");
        }
        $this->items[$item->ref] = self::copy($item);
    }

    public function save(StockItem $item): void
    {
        $this->transaction->requireOpen('save item');
        if (!isset($this->items[$item->ref])) {
            throw new \LogicException("L'article {$item->ref} n'existe pas.");
        }
        $this->items[$item->ref] = self::copy($item);
    }

    private static function copy(StockItem $item): StockItem
    {
        return StockItem::restore($item->ref, $item->available());
    }
}
