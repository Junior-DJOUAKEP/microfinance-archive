<?php
/** Données d'export : JSON (PDF / Excel / Image générés dans le navigateur) ou CSV direct. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/export_lib.php';
$u = require_login();
require_perm('client.export');

$p = export_params($_GET);
// Colonne « Agence » ajoutée automatiquement pour un export multi-agences
if ($p['agence'] === null && !in_array('agence', $p['cols'], true)) {
    $p['cols'][] = 'agence';
}
$format = in_array($_GET['format'] ?? '', ['pdf', 'xlsx', 'csv', 'png'], true) ? $_GET['format'] : 'csv';
$rows = export_rows($p);
$headers = array_map(fn($c) => EXPORT_COLUMNS[$c], $p['cols']);
$title = export_title($p);
log_action('EXPORT', strtoupper($format) . ' — ' . $title . ' (' . count($rows) . ' client(s))');

if ($format === 'csv') {
    $fname = 'MFA_clients_' . export_slug($p) . '_' . date('Ymd_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM UTF-8 pour Excel
    fputcsv($out, $headers, ';');
    foreach ($rows as $r) {
        fputcsv($out, $r, ';');
    }
    exit;
}

json_out([
    'ok'        => true,
    'title'     => $title,
    'app'       => APP_NAME,
    'agency'    => $p['agence'] ? agence_name($p['agence']) . ' (' . (agences_all()[$p['agence']]['ville'] ?? '') . ')' : setting('agency_name', 'Toutes les agences'),
    'slug'      => export_slug($p),
    'multi'     => $p['agence'] === null,
    'generated' => date('d/m/Y à H:i'),
    'by'        => full_name($u),
    'copyright' => html_entity_decode(strip_tags(copyright_line()), ENT_QUOTES, 'UTF-8'),
    'headers'   => $headers,
    'cols'      => $p['cols'],
    'rows'      => $rows,
    'year'      => $p['year'],
]);
