<?php

namespace App\Application;

use App\Domain\StockItem;

interface StockItems
{
    /**
     * Verrouille les articles jusqu'à la fin de la transaction, et les rend à jour.
     * Un par un, dans l'ordre des références, pour éviter les interblocages.
     *
     * @param list<string> $refs
     *
     * @return array<string, StockItem> par référence, triées ; un article inconnu est absent
     */
    public function getForChange(array $refs): array;

    public function add(StockItem $item): void;

    public function save(StockItem $item): void;
}
