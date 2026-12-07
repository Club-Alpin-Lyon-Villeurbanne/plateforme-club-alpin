<?php

namespace App\Tests\Legacy;

use App\Legacy\IncluderWhitelist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/**
 * Le legacy ne peut pas être appelé plusieurs fois dans un même processus de test :
 * la liste blanche de /includer.php est vérifiée directement, et ses usages sur le code source.
 */
class IncluderWhitelistTest extends TestCase
{
    private const string RACINE = __DIR__ . '/../..';

    public function testLesFichiersAutorisesExistent(): void
    {
        foreach (IncluderWhitelist::FICHIERS as $fichier) {
            $this->assertFileExists(self::RACINE . '/legacy/' . $fichier);
        }
    }

    public static function fichiersRefuses(): array
    {
        return [
            'paramètre absent' => [null],
            'tableau' => [['includes/admin-log.php']],
            'fichier texte' => ['pages/test.txt'],
            'page non prévue' => ['pages/admin-log.php'],
            'remontée de dossier' => ['pages/../includes/admin-log.php'],
            'chemin absolu' => ['/includes/admin-log.php'],
            'espace en trop' => ['includes/admin-log.php '],
            'url' => ['https://exemple.org/pages/admin-pages-add.php'],
        ];
    }

    #[DataProvider('fichiersRefuses')]
    public function testUnFichierHorsListeEstRefuse(mixed $fichier): void
    {
        $this->assertFalse(IncluderWhitelist::isAllowed($fichier));
    }

    public function testUnFichierDeLaListeEstAccepte(): void
    {
        $this->assertTrue(IncluderWhitelist::isAllowed('includes/admin-log.php'));
    }

    public function testChaqueLienVersIncluderVisUnFichierAutorise(): void
    {
        $fichiers = (new Finder())
            ->files()
            ->in([self::RACINE . '/legacy', self::RACINE . '/templates'])
            ->name(['*.php', '*.twig'])
            ->contains('includer.php?');

        $liens = [];
        foreach ($fichiers as $fichier) {
            foreach (file($fichier->getPathname()) as $ligne) {
                // les liens en commentaire ne sont plus affichés
                if (str_starts_with(ltrim($ligne), '//')) {
                    continue;
                }
                if (preg_match_all('#includer\.php\?[^"\']*?[?&]?p=([a-z0-9/_.-]+)#i', $ligne, $correspondances)) {
                    array_push($liens, ...$correspondances[1]);
                }
            }
        }

        $this->assertNotEmpty($liens);
        $this->assertSame([], array_values(array_diff($liens, IncluderWhitelist::FICHIERS)));
    }
}
