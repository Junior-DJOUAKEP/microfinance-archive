<?php
/** Aperçu de la planification des sauvegardes (calendrier + prochaines échéances). */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/maintenance_lib.php';
require_login();
require_perm('app.maintenance');
csrf_check();

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$cfg = backup_schedule($in);
$y = (int)($in['year'] ?? date('Y'));
$m = (int)($in['month'] ?? date('n'));
if ($m < 1 || $m > 12 || $y < 2000 || $y > 2100) {
    [$y, $m] = [(int)date('Y'), (int)date('n')];
}
$first = mktime(0, 0, 0, $m, 1, $y);
$last = mktime(23, 59, 59, $m, (int)date('t', $first), $y);
$days = [];
foreach (backup_slots($cfg, $first, $last, 1000) as $t) {
    $days[(int)date('j', $t)][] = date('H:i', $t);
}
$mois = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
$jours = [1 => 'lun.', 2 => 'mar.', 3 => 'mer.', 4 => 'jeu.', 5 => 'ven.', 6 => 'sam.', 7 => 'dim.'];
json_out([
    'ok'     => true,
    'label'  => backup_schedule_label($cfg),
    'title'  => $mois[$m] . ' ' . $y,
    'year'   => $y,
    'month'  => $m,
    'offset' => (int)date('N', $first) - 1, // décalage du 1er jour (lundi = 0)
    'count'  => (int)date('t', $first),
    'today'  => date('Y-m-d'),
    'days'   => (object)$days,
    'dates'  => $cfg['dates'],
    'next'   => array_map(fn($t) => $jours[(int)date('N', $t)] . ' ' . date('d/m/Y \à H:i', $t), backup_next_slots(5, $cfg)),
]);
