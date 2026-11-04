<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'A product with practically unlimited stock, for load tests.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO stock (product, available, reserved) VALUES ('load-test-item', 1000000000, 0)");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM stock WHERE product = 'load-test-item'");
    }
}
