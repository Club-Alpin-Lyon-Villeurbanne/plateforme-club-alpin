<?php

use App\Legacy\IncluderWhitelist;

require __DIR__ . '/app/includes.php';

$p = $_GET['p'] ?? null;
$pageAdmin = $_GET['admin'] ?? null;

// verification d'inclusion : seuls les fichiers prévus peuvent être inclus
if (!IncluderWhitelist::isAllowed($p)) {
    echo 'err 1';
} else {
    // lien vers cette page (pour formulaires, ou ancres)
    $versCettePage = 'includer.php?null=0';
    foreach ($_GET as $key => $val) {
        $versCettePage .= '&' . $key . '=' . $val;
    }

    // _________________________________________________ HEADER AU CHOIX (inclut le doctype)
    if ($pageAdmin) {
        require __DIR__ . '/includes/generic/header-admin.php';
    } else {
        require __DIR__ . '/includes/generic/header.php';
    }

    echo '<div id="includer-stuff">';
    if (file_exists(__DIR__ . '/' . $p)) {
        require __DIR__ . '/' . $p;
    } else {
        echo 'Fichier introuvable : ' . __DIR__ . '/' . $p;
    }
    echo '</div>
	<!-- Waiters -->
	<div id="loading1" class="mybox-down"></div>
	<div id="loading2" class="mybox-up">
		<p>Opération en cours<br /><br /><img src="/img/base/loading.gif" alt="" title="" /></p>
	</div>
	';
}
