<?php
require_once __DIR__ . '/includes/bootstrap.php';
$me = require_login();
require_perm('logs.view');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['action'] ?? '') === 'purge_all') {
        $n = db()->exec('DELETE FROM logs');
        log_action('LOGS_PURGE', "Journaux vidés manuellement ($n entrée(s))");
        flash('success', "$n entrée(s) supprimée(s).");
    }
    if (($_POST['action'] ?? '') === 'purge_old') {
        $days = max(1, (int)($_POST['days'] ?? 1));
        $st = db()->prepare('DELETE FROM logs WHERE created_at < NOW() - INTERVAL ? DAY');
        $st->execute([$days]);
        log_action('LOGS_PURGE', 'Suppression des journaux de plus de ' . $days . ' jour(s) (' . $st->rowCount() . ' entrée(s))');
        flash('success', $st->rowCount() . ' entrée(s) supprimée(s).');
    }
    redirect('logs.php');
}

$f = [
    'q'      => trim((string)($_GET['q'] ?? '')),
    'user'   => trim((string)($_GET['user'] ?? '')),
    'action' => trim((string)($_GET['action'] ?? '')),
    'from'   => $_GET['from'] ?? '',
    'to'     => $_GET['to'] ?? '',
    'agence' => $_GET['agence'] ?? (string)(scope_agence_id() ?? ''),
];
$where = [];
$p = [];
if ($f['q'] !== '') { $where[] = '(details LIKE ? OR ip LIKE ?)'; $p[] = "%{$f['q']}%"; $p[] = "%{$f['q']}%"; }
if ($f['user'] !== '') { $where[] = 'username = ?'; $p[] = $f['user']; }
if ($f['action'] !== '') { $where[] = 'action = ?'; $p[] = $f['action']; }
if ($f['agence'] === 'dg') { $where[] = 'agence_id IS NULL'; }
elseif (ctype_digit($f['agence']) && (int)$f['agence'] > 0) { $where[] = 'agence_id = ?'; $p[] = (int)$f['agence']; }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['from'])) { $where[] = 'created_at >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $f['to'])) { $where[] = 'created_at <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Export CSV des journaux filtrés
if (($_GET['export'] ?? '') === 'csv') {
    $st = db()->prepare("SELECT created_at, username, role, agence_nom, action, details, ip, user_agent FROM logs $w ORDER BY id DESC");
    $st->execute($p);
    log_action('LOGS_EXPORT', 'Export CSV des journaux');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="MFA_journaux_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date', 'Utilisateur', 'Rôle', 'Agence', 'Action', 'Détails', 'Adresse IP', 'Navigateur'], ';');
    foreach ($st as $r) {
        fputcsv($out, array_values($r), ';');
    }
    exit;
}

$c = db()->prepare("SELECT COUNT(*) FROM logs $w");
$c->execute($p);
$pg = paginate((int)$c->fetchColumn(), (int)($_GET['page'] ?? 1), 50);
$st = db()->prepare("SELECT * FROM logs $w ORDER BY id DESC LIMIT {$pg['per']} OFFSET {$pg['offset']}");
$st->execute($p);
$logs = $st->fetchAll();

$users = db()->query('SELECT DISTINCT username FROM logs WHERE username IS NOT NULL ORDER BY username')->fetchAll(PDO::FETCH_COLUMN);
$actions = db()->query('SELECT DISTINCT action FROM logs ORDER BY action')->fetchAll(PDO::FETCH_COLUMN);
$oldest = db()->query('SELECT MIN(created_at) FROM logs')->fetchColumn();
$retention = (int)setting('log_retention_days', 3);
$tone = fn($a) => match (true) {
    str_contains($a, 'FAIL') || str_contains($a, 'DENIED') || str_contains($a, 'LOCKED') || str_contains($a, 'DELETE') => 'badge-danger',
    str_contains($a, 'LOGIN') || str_contains($a, 'LOGOUT') => 'badge-info',
    str_contains($a, 'CREATE') || str_contains($a, 'IMPORT') || str_contains($a, 'DOC_ADD') => 'badge-success',
    str_contains($a, 'UPDATE') || str_contains($a, 'RESET') || str_contains($a, 'ROLE') || str_contains($a, 'MAINT') || str_contains($a, 'TRANSFER') || str_contains($a, 'AGENCY') => 'badge-warning',
    default => 'badge-muted',
};

$pageTitle = 'Journaux';
$activeNav = 'logs';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1><i class="bi bi-journal-text"></i> Journaux d'activité (logs)</h1>
    <p>Tous les mouvements de l'application. Suppression automatique des entrées de plus de <strong><?= $retention ?> jour(s)</strong><?= $oldest ? ' · plus ancienne : ' . fdate($oldest, true) : '' ?>.</p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="btn btn-light" href="?<?= e(http_build_query(array_filter($f) + ['export' => 'csv'])) ?>"><i class="bi bi-filetype-csv"></i> Exporter CSV</a>
    <form method="post" data-confirm="Vider TOUS les journaux ? Cette action est irréversible." data-confirm-title="Vider les journaux" data-confirm-ok="Tout supprimer">
      <?= csrf_field() ?><input type="hidden" name="action" value="purge_all">
      <button class="btn btn-danger"><i class="bi bi-trash"></i> Vider les journaux</button>
    </form>
  </div>
</div>

<div class="card">
  <form class="filters" method="get">
    <div class="field grow"><label>Recherche</label><input type="text" name="q" value="<?= e($f['q']) ?>" placeholder="Détails, adresse IP…"></div>
    <div class="field"><label>Utilisateur</label><select name="user"><option value="">Tous</option><?php foreach ($users as $x): ?><option <?= $f['user'] === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Agence</label><select name="agence"><option value="">Toutes</option><option value="dg" <?= $f['agence'] === 'dg' ? 'selected' : '' ?>>Direction générale / système</option><?php foreach (agences_all() as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $f['agence'] === (string)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Action</label><select name="action"><option value="">Toutes</option><?php foreach ($actions as $x): ?><option <?= $f['action'] === $x ? 'selected' : '' ?>><?= e($x) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Du</label><input type="date" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="field"><label>Au</label><input type="date" name="to" value="<?= e($f['to']) ?>"></div>
    <button class="btn btn-primary"><i class="bi bi-funnel"></i> Filtrer</button>
    <?php if (array_filter($f)): ?><a href="<?= e(base_url('logs.php')) ?>" class="btn btn-light">Réinitialiser</a><?php endif; ?>
  </form>
  <p class="small muted"><?= number_format($pg['total'], 0, ',', ' ') ?> entrée(s)</p>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Date</th><th>Utilisateur</th><th>Agence</th><th>Action</th><th>Détails</th><th>Adresse IP</th></tr></thead>
      <tbody>
      <?php foreach ($logs as $l): ?>
        <tr>
          <td class="nowrap small"><?= fdate($l['created_at'], true) ?>:<?= date('s', strtotime($l['created_at'])) ?></td>
          <td><strong><?= e($l['username'] ?: '—') ?></strong><?= $l['role'] ? '<br><span class="small muted">' . e(role_label($l['role'])) . '</span>' : '' ?></td>
          <td class="small"><?= e($l['agence_nom'] ?: '—') ?></td>
          <td><span class="badge <?= $tone($l['action']) ?>"><?= e($l['action']) ?></span></td>
          <td class="small"><?= e($l['details']) ?></td>
          <td class="mono small" title="<?= e($l['user_agent']) ?>"><?= e($l['ip']) ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$logs): ?><tr><td colspan="6" class="empty"><i class="bi bi-journal"></i>Aucune entrée.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($pg) ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
