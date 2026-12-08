<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203120000 extends AbstractMigration
{
    private const CODE = 'mainmenu-adherer-au-club';

    public function getDescription(): string
    {
        return 'Adhésion FFCAM : amorce le texte éditable du bloc « Adhérer au club »';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'INSERT INTO caf_content_html
                (code_content_html, lang_content_html, contenu_content_html, date_content_html, linkedtopage_content_html, current_content_html, vis_content_html)
             SELECT :code, :lang, :contenu, UNIX_TIMESTAMP(), :page, 1, 1
             FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM caf_content_html WHERE code_content_html = :code)',
            [
                'code' => self::CODE,
                'lang' => 'fr',
                'contenu' => '<p>L\'adhésion se fait sur le site de la FFCAM.</p>',
                'page' => '',
            ]
        );
    }

    public function down(Schema $schema): void
    {
        // Emporte aussi les révisions saisies depuis le CMS.
        $this->addSql('DELETE FROM caf_content_html WHERE code_content_html = :code', ['code' => self::CODE]);
    }
}
