<?php

use App\Legacy\LegacyContainer;
use App\Security\SecurityConstants;

$log = (isset($log) ? $log : '') . "\n accès à " . date('H:i:s');
$log .= "\n TEST utf 8 : Смотрите эту страницу в России";

if (isGranted(SecurityConstants::ROLE_CONTENT_MANAGER)) {
    $result = [];

    $id_content_inline = (int) $_POST['id'];
    $log .= "\n id_content_inline :  " . $id_content_inline;
    $contenu_content_inline = $_POST['val'];
    $log .= "\n contenu_content_inline :  \n" . $contenu_content_inline;
    $contenu_content_inline = html_entity_decode($contenu_content_inline, \ENT_QUOTES, 'UTF-8');
    $log .= "\n html_entity_decode :  \n" . $contenu_content_inline;

    if ($id_content_inline && isset($_POST['val'])) {
        // code lu avant la mise à jour : une erreur de lecture ne laisse pas un contenu modifié sans réponse
        $stmt = LegacyContainer::get('legacy_mysqli_handler')->prepare('SELECT `code_content_inline` FROM `caf_content_inline` WHERE `id_content_inline` = ? LIMIT 1');
        $stmt->bind_param('i', $id_content_inline);
        $stmt->execute();
        $contenuCible = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // la modification et sa trace sont enregistrées ensemble, ou pas du tout
        $db = LegacyContainer::get('legacy_mysqli_handler');
        $db->beginTransaction();
        try {
            $stmt = $db->prepare('UPDATE  `caf_content_inline` SET  `contenu_content_inline` =  ? WHERE  `caf_content_inline`.`id_content_inline` = ? LIMIT 1 ;');
            $stmt->bind_param('si', $contenu_content_inline, $id_content_inline);
            $enregistre = $stmt->execute();
            $lignesModifiees = $stmt->affected_rows;
            $stmt->close();

            // aucune trace si le contenu n'existe pas ou reste identique
            if ($enregistre && $lignesModifiees > 0 && !mylog('edit-inline', 'Modif contenu inline : « ' . $contenuCible['code_content_inline'] . ' »', false)) {
                throw new RuntimeException('Trace du journal non enregistrée');
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            Sentry\captureException($e);
            $enregistre = false;
        }

        if (!$enregistre) {
            $result['error'] = 'SQL error : UPDATE caf_content_inline';
        } else {
            $result['success'] = true;
            $result['req'] = 'UPDATE caf_content_inline ...';
            $result['content'] = stripslashes($contenu_content_inline);
        }
    } else {
        $result['error'] = 'id_content_inline missing or val not set';
    }

    // to pass data through iframe you will need to encode all html tags
    echo htmlspecialchars(json_encode($result), \ENT_NOQUOTES);
}
