<?php
/**
 * Sauvegarde automatique en ligne de commande (Planificateur de tâches Windows / cron).
 *   php cron_backup.php          -> sauvegarde si l'échéance est passée
 *   php cron_backup.php --force  -> sauvegarde immédiate
 * Inaccessible depuis le navigateur.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Accès interdit.');
}
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/maintenance_lib.php';

$force = in_array('--force', $argv ?? [], true);
if (!$force && setting('backup_auto') !== '1') {
    echo "Sauvegarde automatique désactivée (Maintenance > Sauvegardes).\n";
    exit(0);
}
$r = run_auto_backup_if_due($force);
if ($r === null) {
    $next = backup_next_slot();
    echo 'Rien à faire : ' . ($next ? 'prochaine sauvegarde le ' . date('d/m/Y H:i', $next) : 'aucune sauvegarde à venir dans la planification') . ".\n";
    exit(0);
}
if (isset($r['error'])) {
    fwrite(STDERR, "ERREUR : {$r['error']}\n");
    exit(1);
}
echo "Sauvegarde créée : {$r['file']} (" . human_size($r['size']) . ")" . ($r['copy'] ? " — copie : {$r['copy']}" : '') . "\n";
