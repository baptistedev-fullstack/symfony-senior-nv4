<?php

declare(strict_types=1);

namespace App\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229083220 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Paiements, remboursements et webhooks à envoyer.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_payment (
                id VARCHAR(36) NOT NULL,
                status VARCHAR(255) NOT NULL,
                paid_at DATETIME DEFAULT NULL,
                collect_at DATETIME DEFAULT NULL,
                refunded_cents INTEGER NOT NULL,
                idempotency_key VARCHAR(190) NOT NULL,
                fingerprint VARCHAR(64) NOT NULL,
                reference VARCHAR(100) NOT NULL,
                amount_cents INTEGER NOT NULL,
                expires_at DATETIME NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_43BCECA37FD1C147 ON bank_payment (idempotency_key)');
        $this->addSql(<<<'SQL'
            CREATE TABLE bank_refund (
                id VARCHAR(36) NOT NULL,
                idempotency_key VARCHAR(190) NOT NULL,
                fingerprint VARCHAR(64) NOT NULL,
                payment_id VARCHAR(36) NOT NULL,
                amount_cents INTEGER NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_7B493B257FD1C147 ON bank_refund (idempotency_key)');
        $this->addSql(<<<'SQL'
            CREATE TABLE outgoing_webhook (
                id VARCHAR(36) NOT NULL,
                attempts INTEGER NOT NULL,
                next_attempt_at DATETIME DEFAULT NULL,
                delivered_at DATETIME DEFAULT NULL,
                type VARCHAR(50) NOT NULL,
                data CLOB NOT NULL,
                PRIMARY KEY (id)
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE bank_payment');
        $this->addSql('DROP TABLE bank_refund');
        $this->addSql('DROP TABLE outgoing_webhook');
    }
}
