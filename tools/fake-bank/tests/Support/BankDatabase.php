<?php

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;

final class BankDatabase
{
    public static function empty(Connection $connection): void
    {
        foreach (['bank_refund', 'outgoing_webhook', 'bank_payment'] as $table) {
            $connection->executeStatement('DELETE FROM '.$table);
        }
    }
}
