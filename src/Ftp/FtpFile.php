<?php

namespace App\Ftp;

class FtpFile
{
    public static function shouldHide(string $file)
    {
        return \in_array($file, ['index.php', '.', '..', '.htaccess', 'Thumbs.db', 'transit', 'article', 'articles', 'commission', 'user', 'sorties', 'galeries', 'partenaires'], true);
    }

    public static function isProtected(string $file)
    {
        return \in_array($file, ['images', 'telechargements', 'transit', 'fichiers-proteges'], true);
    }

    public static function getAllowedExtensions(): array
    {
        return ['gpx', 'kml', 'kmz', 'jpg', 'gif', 'jpeg', 'bmp', 'webp', 'png', 'doc', 'docx', 'odt', 'pdf', 'avi', 'mov', 'mp3', 'rar', 'zip', 'txt', 'xls', 'csv', 'ppt', 'pptx', 'ai', 'psd', 'fla', 'swf', 'eps'];
    }

    public static function getAllowedImagesExtension(): array
    {
        return ['jpeg', 'jpg', 'gif', 'png', 'bmp', 'webp'];
    }

    /**
     * Un chemin relatif au dossier FTP ne doit pas en sortir : ni chemin absolu, ni segment « .. », ni octet nul.
     */
    public static function isSafeRelativePath(string $path): bool
    {
        if (str_contains($path, "\0") || str_starts_with($path, '/') || str_starts_with($path, '\\')) {
            return false;
        }

        return !\in_array('..', preg_split('#[/\\\\]#', $path), true);
    }
}
