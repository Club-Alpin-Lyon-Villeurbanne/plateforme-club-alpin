<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Formulaire « Contacter » : lien vers la charte éthique et destinataire des signalements d\'abus, modifiables dans Admin > Contenus';
    }

    public function up(Schema $schema): void
    {
        // Groupe 1 : « Ensemble du site ». L'adresse de la charte est propre à chaque club : vide par défaut,
        // le texte « la charte éthique du club » s'affiche alors sans lien.
        $this->addSql("
            INSERT INTO caf_content_inline (groupe_content_inline, code_content_inline, lang_content_inline, contenu_content_inline, date_content_inline, linkedtopage_content_inline)
            SELECT 1, 'charte-ethique-url', 'fr', '', UNIX_TIMESTAMP(), '' FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM caf_content_inline WHERE code_content_inline = 'charte-ethique-url')
        ");
        $this->addSql("
            INSERT INTO caf_content_inline (groupe_content_inline, code_content_inline, lang_content_inline, contenu_content_inline, date_content_inline, linkedtopage_content_inline)
            SELECT 1, 'contact-signalement-abus', 'fr', 'la présidence du club', UNIX_TIMESTAMP(), '' FROM DUAL
            WHERE NOT EXISTS (SELECT 1 FROM caf_content_inline WHERE code_content_inline = 'contact-signalement-abus')
        ");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM caf_content_inline WHERE code_content_inline IN ('charte-ethique-url', 'contact-signalement-abus')");
    }
}
