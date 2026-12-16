<?php

use App\Legacy\LegacyContainer;
use App\Security\SecurityConstants;

$log = (isset($log) ? $log : '') . "\n accès à " . date('H:i:s');
$result['success'] = false;

if (isGranted(SecurityConstants::ROLE_CONTENT_MANAGER)) {
    $code_content_html = stripslashes($_POST['code_content_html']);
    $vis_content_html = (int) $_POST['vis_content_html'];
    $log .= "\n code_content_html :  " . $code_content_html;

    if ($code_content_html) {
        // update VIS : la modification et sa trace sont enregistrées ensemble, ou pas du tout
        $db = LegacyContainer::get('legacy_mysqli_handler');
        $db->beginTransaction();
        try {
            $stmt = $db->prepare("UPDATE `caf_content_html` SET  `vis_content_html` =  ? WHERE  `code_content_html` = ? AND  `lang_content_html` LIKE  'fr' ORDER BY  `date_content_html` DESC  LIMIT 1");
            $stmt->bind_param('is', $vis_content_html, $code_content_html);
            $enregistre = $stmt->execute();
            $lignesModifiees = $stmt->affected_rows;
            $stmt->close();

            // aucune trace si le bloc avait déjà cette visibilité
            if ($enregistre && $lignesModifiees > 0 && !mylog('edit-html-vis', ($vis_content_html ? 'Activation' : 'Désactivation') . ' du bloc : « ' . $code_content_html . ' »', false)) {
                throw new RuntimeException('Trace du journal non enregistrée');
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            Sentry\captureException($e);
            $enregistre = false;
        }
        $result['success'] = $enregistre;
        if (!$enregistre) {
            $result['error'] = 'visibilité non enregistrée';
        }
        $log .= "\n req :  UPDATE ...";
        // retour contenu si visible
        if ($vis_content_html) {
            $stmt = LegacyContainer::get('legacy_mysqli_handler')->prepare("SELECT `contenu_content_html` FROM  `caf_content_html` WHERE  `code_content_html` = ? AND  `lang_content_html` LIKE  'fr' ORDER BY  `date_content_html` DESC  LIMIT 1");
            $stmt->bind_param('s', $code_content_html);
            $stmt->execute();
            $handleSql = $stmt->get_result();
            while ($handle = $handleSql->fetch_array(\MYSQLI_ASSOC)) {
                $result['content'] = $handle['contenu_content_html'];
            }
            $stmt->close();
        } else {
            $result['content'] = '<div class="blocdesactive"><img src="/img/base/bullet_key.png" alt="" title="" /> Bloc de contenu désactivé</div>';
        }
        $log .= "\n retour : " . $result['content'];
    } else {
        $result['error'] = 'code_content_html missing';
    }

    // to pass data through iframe you will need to encode all html tags
    echo htmlspecialchars(json_encode($result), \ENT_NOQUOTES);
}
