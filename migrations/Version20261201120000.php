<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Formulaire « Contacter » : nombre de messages envoyés par adhérent et par jour, pour le limiter';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE caf_quota_contact (user_id BIGINT NOT NULL, jour DATE NOT NULL COMMENT \'(DC2Type:date_immutable)\', nombre INT NOT NULL, PRIMARY KEY(user_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB');
        $this->addSql('ALTER TABLE caf_quota_contact ADD CONSTRAINT FK_QUOTA_CONTACT_USER FOREIGN KEY (user_id) REFERENCES caf_user (id_user) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE caf_quota_contact');
    }
}
