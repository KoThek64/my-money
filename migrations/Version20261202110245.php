<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202110245 extends AbstractMigration
{
    public function getDescription(): string
    {
        return "Le jour du mois d'une récurrence est limité de 1 à 31";
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurrence ADD CONSTRAINT chk_rec_day_range CHECK (day_of_month BETWEEN 1 AND 31)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE recurrence DROP CONSTRAINT chk_rec_day_range');
    }
}
