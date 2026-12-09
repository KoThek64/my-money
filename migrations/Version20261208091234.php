<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208091234 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Objectifs : catégorie supprimée = objectif supprimé, cohérence portée/catégorie';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE goal DROP CONSTRAINT FK_FCDCEB2E12469DE2');
        $this->addSql('ALTER TABLE goal ADD CONSTRAINT FK_FCDCEB2E12469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE goal ADD CONSTRAINT chk_goal_scope_category CHECK ((type = \'depense_categorie\') = (category_id IS NOT NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE goal DROP CONSTRAINT chk_goal_scope_category');
        $this->addSql('ALTER TABLE goal DROP CONSTRAINT FK_FCDCEB2E12469DE2');
        $this->addSql('ALTER TABLE goal ADD CONSTRAINT FK_FCDCEB2E12469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE SET NULL NOT DEFERRABLE');
    }
}
