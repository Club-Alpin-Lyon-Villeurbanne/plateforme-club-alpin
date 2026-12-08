<?php

namespace App\Legacy;

/**
 * Fichiers du legacy que /includer.php peut afficher (fenêtres « fancybox »).
 *
 * Toute autre valeur de `p` est refusée : includer.php ne doit jamais inclure un fichier
 * qu'il n'a pas prévu, par exemple un fichier déposé par un utilisateur.
 */
final class IncluderWhitelist
{
    public const array FICHIERS = [
        'includes/admin-log.php',
        'includes/comment-del.php',
        'includes/commission-edit-vis.php',
        'pages/admin-pages-add.php',
        'pages/admin-pages-libres-add.php',
        'pages/admin-pages-libres-edit.php',
    ];

    public static function isAllowed(mixed $fichier): bool
    {
        return \in_array($fichier, self::FICHIERS, true);
    }
}
