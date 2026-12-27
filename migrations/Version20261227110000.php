<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Schéma initial sur MySQL';
    }

    public function up(Schema $schema): void
    {
        // Protège l'ancienne base SQLite si DATABASE_URL la désigne encore
        $this->abortIf(!$this->platform instanceof AbstractMySQLPlatform, 'Kumora demande MySQL 8 : définir KUMORA_DATABASE_URL et retirer DATABASE_URL de .env.local.');

        $this->addSql('CREATE TABLE access_group (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, position INT NOT NULL, image VARCHAR(255) DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('CREATE TABLE `user` (id INT AUTO_INCREMENT NOT NULL, email VARCHAR(255) NOT NULL, roles JSON NOT NULL, password VARCHAR(255) NOT NULL, fullname VARCHAR(255) NOT NULL, last_login_at DATETIME DEFAULT NULL, preferred_view_mode VARCHAR(10) DEFAULT \'list\' NOT NULL, avatar_filename VARCHAR(255) DEFAULT NULL, access_group_id INT DEFAULT NULL, UNIQUE INDEX UNIQ_IDENTIFIER_EMAIL (email), INDEX IDX_8D93D64993411876 (access_group_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('CREATE TABLE parent_directory (id INT AUTO_INCREMENT NOT NULL, name VARCHAR(4096) NOT NULL, is_public TINYINT NOT NULL, owner_role_id INT DEFAULT NULL, user_created_id INT DEFAULT NULL, INDEX IDX_B7336B345A75A473 (owner_role_id), INDEX IDX_B7336B34F987D8A8 (user_created_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('CREATE TABLE parent_directory_permission (id INT AUTO_INCREMENT NOT NULL, `read` TINYINT NOT NULL, `write` TINYINT NOT NULL, role_id INT DEFAULT NULL, parent_directory_id INT NOT NULL, INDEX IDX_F9398662D60322AC (role_id), INDEX IDX_F93986627CFA5BB1 (parent_directory_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('CREATE TABLE user_actions (id INT AUTO_INCREMENT NOT NULL, action_type VARCHAR(50) NOT NULL, description LONGTEXT NOT NULL, target_path LONGTEXT DEFAULT NULL, old_value LONGTEXT DEFAULT NULL, new_value LONGTEXT DEFAULT NULL, metadata JSON DEFAULT NULL, created_at DATETIME NOT NULL, user_id INT DEFAULT NULL, INDEX idx_user_created (user_id, created_at), INDEX idx_action_type (action_type), INDEX IDX_5D45EFE5A76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('CREATE TABLE reset_password_request (id INT AUTO_INCREMENT NOT NULL, selector VARCHAR(20) NOT NULL, hashed_token VARCHAR(100) NOT NULL, requested_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, user_id INT NOT NULL, INDEX IDX_7CE748AA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT NOT NULL, headers LONGTEXT NOT NULL, queue_name VARCHAR(190) NOT NULL, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_0900_bin`');
        $this->addSql('ALTER TABLE `user` ADD CONSTRAINT FK_8D93D64993411876 FOREIGN KEY (access_group_id) REFERENCES access_group (id)');
        $this->addSql('ALTER TABLE parent_directory ADD CONSTRAINT FK_B7336B345A75A473 FOREIGN KEY (owner_role_id) REFERENCES access_group (id)');
        $this->addSql('ALTER TABLE parent_directory ADD CONSTRAINT FK_B7336B34F987D8A8 FOREIGN KEY (user_created_id) REFERENCES `user` (id)');
        $this->addSql('ALTER TABLE parent_directory_permission ADD CONSTRAINT FK_F9398662D60322AC FOREIGN KEY (role_id) REFERENCES access_group (id)');
        $this->addSql('ALTER TABLE parent_directory_permission ADD CONSTRAINT FK_F93986627CFA5BB1 FOREIGN KEY (parent_directory_id) REFERENCES parent_directory (id)');
        $this->addSql('ALTER TABLE user_actions ADD CONSTRAINT FK_5D45EFE5A76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id)');
        $this->addSql('ALTER TABLE reset_password_request ADD CONSTRAINT FK_7CE748AA76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException();
    }

    // MySQL valide chaque changement de structure aussitôt
    public function isTransactional(): bool
    {
        return false;
    }
}
