<?php

namespace App\Tests\Ftp;

use App\Ftp\FtpFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FtpFileTest extends TestCase
{
    public static function cheminsSurs(): array
    {
        return [
            'racine du FTP' => [''],
            'dossier' => ['images/'],
            'sous-dossier' => ['images/sorties/2026/'],
            'nom qui commence par deux points' => ['..images/'],
            'nom à trois points' => ['.../'],
        ];
    }

    #[DataProvider('cheminsSurs')]
    public function testUnCheminDansLeFtpEstAccepte(string $chemin): void
    {
        $this->assertTrue(FtpFile::isSafeRelativePath($chemin));
    }

    public static function cheminsDangereux(): array
    {
        return [
            'dossier parent' => ['../'],
            'dossier parent sans barre' => ['..'],
            'remontée vers le code' => ['../../legacy/pages'],
            'remontée au milieu' => ['images/../../legacy/pages/'],
            'remontée en fin de chemin' => ['images/..'],
            'barres obliques inverses' => ['images\\..\\..\\legacy'],
            'chemin absolu' => ['/etc/'],
            'chemin absolu Windows' => ['\\etc'],
            'octet nul' => ["images/\0"],
        ];
    }

    #[DataProvider('cheminsDangereux')]
    public function testUnCheminQuiSortDuFtpEstRefuse(string $chemin): void
    {
        $this->assertFalse(FtpFile::isSafeRelativePath($chemin));
    }
}
