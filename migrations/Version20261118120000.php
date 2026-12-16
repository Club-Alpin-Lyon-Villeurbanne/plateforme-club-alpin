<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261118120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Journal admin : ajoute l\'utilisateur à l\'origine de l\'action et accepte les adresses IPv6';
    }

    public function up(Schema $schema): void
    {
        // Une seule instruction : MySQL l'applique en entier ou pas du tout, une relance repart donc d'un schéma intact.
        $this->addSql('ALTER TABLE caf_log_admin ADD user_log_admin BIGINT DEFAULT NULL, CHANGE ip_log_admin ip_log_admin VARCHAR(45) DEFAULT NULL, ADD INDEX IDX_B1BDA34EA8906BCF (user_log_admin), ADD CONSTRAINT FK_B1BDA34EA8906BCF FOREIGN KEY (user_log_admin) REFERENCES caf_user (id_user) ON DELETE SET NULL');
    }

    public function down(Schema $schema): void
    {
        // Revenir en arrière effacerait les auteurs et les adresses IPv6 du journal : on refuse tant qu'il y en a.
        // Un retour du seul code suffit, car l'ancienne version ignore ces colonnes.
        $aPerdre = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM caf_log_admin WHERE user_log_admin IS NOT NULL OR CHAR_LENGTH(ip_log_admin) > 15');
        $this->abortIf($aPerdre > 0, sprintf('%d lignes du journal ont un auteur ou une adresse IPv6 : sauvegardez-les et videz ces valeurs avant de revenir en arrière.', $aPerdre));

        $this->addSql('ALTER TABLE caf_log_admin DROP FOREIGN KEY FK_B1BDA34EA8906BCF');
        $this->addSql('ALTER TABLE caf_log_admin DROP INDEX IDX_B1BDA34EA8906BCF, DROP user_log_admin, CHANGE ip_log_admin ip_log_admin VARCHAR(15) DEFAULT NULL');
    }
}
