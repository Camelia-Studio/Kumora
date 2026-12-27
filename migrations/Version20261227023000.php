<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227023000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Dossiers et actions sans auteur après la suppression d\'un compte, et retrait des références déjà orphelines';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TEMPORARY TABLE __temp__parent_directory AS SELECT id, name, user_created_id, is_public, owner_role_id FROM parent_directory');
        $this->addSql('DROP TABLE parent_directory');
        $this->addSql('CREATE TABLE parent_directory (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, name VARCHAR(255) NOT NULL, user_created_id INTEGER DEFAULT NULL, is_public BOOLEAN NOT NULL, owner_role_id INTEGER DEFAULT NULL, CONSTRAINT FK_B7336B34F987D8A8 FOREIGN KEY (user_created_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_B7336B345A75A473 FOREIGN KEY (owner_role_id) REFERENCES access_group (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO parent_directory (id, name, user_created_id, is_public, owner_role_id) SELECT id, name, (SELECT u.id FROM user u WHERE u.id = user_created_id), is_public, owner_role_id FROM __temp__parent_directory');
        $this->addSql('DROP TABLE __temp__parent_directory');
        $this->addSql('CREATE INDEX IDX_B7336B345A75A473 ON parent_directory (owner_role_id)');
        $this->addSql('CREATE INDEX IDX_B7336B34F987D8A8 ON parent_directory (user_created_id)');

        $this->addSql('CREATE TEMPORARY TABLE __temp__user_actions AS SELECT id, action_type, description, target_path, old_value, new_value, metadata, created_at, user_id FROM user_actions');
        $this->addSql('DROP TABLE user_actions');
        $this->addSql('CREATE TABLE user_actions (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, action_type VARCHAR(50) NOT NULL, description VARCHAR(500) NOT NULL, target_path VARCHAR(255) DEFAULT NULL, old_value VARCHAR(255) DEFAULT NULL, new_value VARCHAR(255) DEFAULT NULL, metadata CLOB DEFAULT NULL, created_at DATETIME NOT NULL, user_id INTEGER DEFAULT NULL, CONSTRAINT FK_5D45EFE5A76ED395 FOREIGN KEY (user_id) REFERENCES user (id) ON UPDATE NO ACTION ON DELETE NO ACTION NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('INSERT INTO user_actions (id, action_type, description, target_path, old_value, new_value, metadata, created_at, user_id) SELECT id, action_type, description, target_path, old_value, new_value, metadata, created_at, (SELECT u.id FROM user u WHERE u.id = user_id) FROM __temp__user_actions');
        $this->addSql('DROP TABLE __temp__user_actions');
        $this->addSql('CREATE INDEX idx_action_type ON user_actions (action_type)');
        $this->addSql('CREATE INDEX idx_user_created ON user_actions (user_id, created_at)');
        $this->addSql('CREATE INDEX IDX_5D45EFE5A76ED395 ON user_actions (user_id)');

        $this->addSql('DELETE FROM reset_password_request WHERE user_id NOT IN (SELECT id FROM user)');
    }

    public function down(Schema $schema): void
    {
        // L'auteur des lignes devenues anonymes est perdu. La version précédente fonctionne avec ce schéma.
        $this->throwIrreversibleMigrationException();
    }
}
