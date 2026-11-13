<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261127000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stock, reservations, outbox and inbox, with example stock';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stock (
            product VARCHAR(255) PRIMARY KEY,
            available INTEGER NOT NULL CHECK (available >= 0),
            reserved INTEGER NOT NULL DEFAULT 0 CHECK (reserved >= 0)
        )');
        $this->addSql('CREATE TABLE reservations (
            order_id UUID PRIMARY KEY,
            status VARCHAR(16) NOT NULL,
            items JSONB NOT NULL,
            failure_reason VARCHAR(255),
            created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->addSql('CREATE TABLE outbox_messages (
            id BIGINT GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
            event_id UUID NOT NULL UNIQUE,
            payload TEXT NOT NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
            published_at TIMESTAMPTZ
        )');
        $this->addSql('CREATE INDEX outbox_unpublished ON outbox_messages (id) WHERE published_at IS NULL');
        $this->addSql('CREATE TABLE processed_events (
            event_id UUID PRIMARY KEY,
            processed_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');

        // Example data for local development.
        $this->addSql(
            "INSERT INTO stock (product, available)"
            . " VALUES ('laptop', 10), ('monitor', 20), ('keyboard', 50), ('mouse', 100)"
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE processed_events');
        $this->addSql('DROP TABLE outbox_messages');
        $this->addSql('DROP TABLE reservations');
        $this->addSql('DROP TABLE stock');
    }
}
