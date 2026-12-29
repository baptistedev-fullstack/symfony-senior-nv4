<?php

namespace App\Tests\Support\Memory;

use App\Application\OrderReferences;

final class InMemoryOrderReferences implements OrderReferences
{
    private int $ids = 0;
    private int $references = 0;

    public function id(): string
    {
        return 'commande-'.++$this->ids;
    }

    public function reference(): string
    {
        return 'C-'.++$this->references;
    }
}
