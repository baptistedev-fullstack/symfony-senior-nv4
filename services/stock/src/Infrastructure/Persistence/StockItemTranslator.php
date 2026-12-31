<?php

namespace App\Infrastructure\Persistence;

use App\Domain\StockItem;

final readonly class StockItemTranslator
{
    public function toDomain(StockItemRecord $record): StockItem
    {
        return StockItem::restore($record->ref, $record->available);
    }

    public function copy(StockItem $item, StockItemRecord $record): void
    {
        $record->ref = $item->ref;
        $record->available = $item->available();
    }
}
