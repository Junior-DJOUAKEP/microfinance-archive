<?php
/**
 * Déclencheur de la sauvegarde automatique (appelé en arrière-plan depuis les pages
 * quand l'échéance est passée). Ne ralentit pas l'utilisateur : la session est libérée
 * et le traitement continue même si la page est quittée.
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/maintenance_lib.php';
require_login();
csrf_check();
session_write_close();
ignore_user_abort(true);
@set_time_limit(0);
if (!backup_is_due()) {
    json_out(['ok' => true, 'ran' => false]);
}
$r = run_auto_backup_if_due();
json_out(['ok' => !isset($r['error']), 'ran' => $r !== null]);
