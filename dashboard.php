<?php
require_once __DIR__ . '/includes/bootstrap.php';
$u = require_login();
$pdo = db();
$isSuper = is_super($u);
$tab = $isSuper && in_array($_GET['tab'] ?? '', ['users', 'agences'], true) ? $_GET['tab'] : 'clients';

$hour = (int)date('H');
$greet = $hour < 12 ? 'Bonjour' : ($hour < 18 ? 'Bon après-midi' : 'Bonsoir');
$q = function (string $sql, array $p = []) use ($pdo) {
    $st = $pdo->prepare($sql);
    $st->execute($p);
    return $st;
};
// Agrégats lourds : mis en cache jusqu'à la prochaine modification des données
$cq = fn(string $sql, array $p = []) => cached_query($sql, $p);
[$sw, $sp] = scope_where('c.agence_id');
$moisFr = ['01' => 'Jan', '02' => 'Fév', '03' => 'Mar', '04' => 'Avr', '05' => 'Mai', '06' => 'Juin', '07' => 'Juil', '08' => 'Août', '09' => 'Sep', '10' => 'Oct', '11' => 'Nov', '12' => 'Déc'];
$months = [];
for ($i = 11; $i >= 0; $i--) {
    $months[date('Y-m', strtotime("first day of -$i month"))] = 0;
}
$monthLabels = array_map(fn($m) => $moisFr[substr($m, 5)] . ' ' . substr($m, 2, 2), array_keys($months));
$since = date('Y-m-01', strtotime('first day of -11 month'));

if ($tab === 'clients') {
    $k = $cq("SELECT COUNT(*) total,
            SUM(statut='actif') actifs, SUM(statut='inactif') inactifs, SUM(statut='suspendu') suspendus, SUM(statut='cloture') clotures,
            SUM(EXISTS (SELECT 1 FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'ouverture')) complets,
            SUM(date_creation = CURDATE()) today,
            SUM(YEAR(date_creation)=YEAR(CURDATE()) AND MONTH(date_creation)=MONTH(CURDATE())) month,
            SUM(YEARWEEK(date_creation,1) = YEARWEEK(CURDATE(),1)) week,
            SUM(sexe='M') hommes, SUM(sexe='F') femmes, SUM(source='import') importes,
            SUM(cni_expiration < CURDATE()) cni_expirees,
            SUM(cni_expiration BETWEEN CURDATE() AND CURDATE() + INTERVAL " . CNI_ALERT_DAYS . " DAY) cni_bientot
            FROM clients c WHERE $sw", $sp)[0];
    $k = array_map('intval', $k);
    $total = max(1, $k['total']);
    $docsK = array_map('intval', $cq("SELECT COUNT(*) n, SUM(d.categorie='credit') credits, SUM(d.categorie='autre') autres, SUM(d.created_at >= DATE_FORMAT(CURDATE(),'%Y-%m-01')) mois
                                     FROM client_documents d JOIN clients c ON c.id = d.client_id WHERE $sw", $sp)[0]);

    foreach ($cq("SELECT DATE_FORMAT(date_creation,'%Y-%m') m, COUNT(*) n FROM clients c WHERE date_creation >= ? AND $sw GROUP BY m", array_merge([$since], $sp)) as $r) {
        if (isset($months[$r['m']])) {
            $months[$r['m']] = (int)$r['n'];
        }
    }
    $recent = $q("SELECT id, agence_id, reference, nom, prenom, sexe, statut, date_creation, gestionnaire_nom FROM clients c WHERE $sw ORDER BY id DESC LIMIT 8", $sp)->fetchAll();
    $topGest = $cq("SELECT IFNULL(gestionnaire_nom,'Non renseigné') g, COUNT(*) n FROM clients c WHERE $sw GROUP BY g ORDER BY n DESC LIMIT 6", $sp);
    $topMax = max(1, (int)($topGest[0]['n'] ?? 1));
    $mine = (int)$q('SELECT COUNT(*) FROM clients WHERE gestionnaire_id = ?', [$u['id']])->fetchColumn();
} elseif ($tab === 'agences') {
    // Comparaison des agences (super admin)
    $period = in_array($_GET['period'] ?? '', ['month', 'year', 'all'], true) ? $_GET['period'] : 'year';
    $periodLbl = ['month' => 'ce mois-ci', 'year' => 'cette année', 'all' => 'depuis le début'][$period];
    $cond = ['month' => "YEAR(c.date_creation)=YEAR(CURDATE()) AND MONTH(c.date_creation)=MONTH(CURDATE())", 'year' => 'YEAR(c.date_creation)=YEAR(CURDATE())', 'all' => '1=1'][$period];
    $ag = $cq("SELECT a.id, a.nom, a.region, a.ville, a.is_active,
            COUNT(c.id) total, SUM($cond) periode,
            SUM(YEAR(c.date_creation)=YEAR(CURDATE()) AND MONTH(c.date_creation)=MONTH(CURDATE())) mois,
            SUM(YEAR(c.date_creation)=YEAR(CURDATE())) annee,
            SUM(c.statut='actif') actifs,
            (SELECT COUNT(*) FROM client_documents d JOIN clients c2 ON c2.id = d.client_id WHERE c2.agence_id = a.id) docs,
            (SELECT COUNT(*) FROM client_documents d JOIN clients c2 ON c2.id = d.client_id WHERE c2.agence_id = a.id AND d.categorie='credit') credits,
            (SELECT COUNT(*) FROM users u WHERE u.agence_id = a.id) users
            FROM agences a LEFT JOIN clients c ON c.agence_id = a.id GROUP BY a.id ORDER BY periode DESC, total DESC");
    $sumPeriode = max(1, array_sum(array_column($ag, 'periode')));
    $villes = [];
    foreach ($ag as $a) {
        $villes[$a['ville']] = ($villes[$a['ville']] ?? 0) + (int)$a['periode'];
    }
    arsort($villes);
    $regions = [];
    foreach ($ag as $a) {
        $rn = $a['region'] ?: 'Région non renseignée';
        $regions[$rn] ??= ['periode' => 0, 'total' => 0, 'agences' => 0, 'docs' => 0];
        $regions[$rn]['periode'] += (int)$a['periode'];
        $regions[$rn]['total'] += (int)$a['total'];
        $regions[$rn]['docs'] += (int)$a['docs'];
        $regions[$rn]['agences']++;
    }
    uasort($regions, fn($x, $y) => [$y['periode'], $y['total']] <=> [$x['periode'], $x['total']]);
    // Évolution sur 12 mois des 6 premières agences
    $top = array_slice($ag, 0, 6);
    $serieAg = [];
    foreach ($top as $a) {
        $serieAg[$a['id']] = ['label' => $a['nom'], 'data' => $months];
    }
    if ($top) {
        $ids = implode(',', array_map(fn($a) => (int)$a['id'], $top));
        foreach ($cq("SELECT agence_id, DATE_FORMAT(date_creation,'%Y-%m') m, COUNT(*) n FROM clients WHERE date_creation >= ? AND agence_id IN ($ids) GROUP BY agence_id, m", [$since]) as $r) {
            if (isset($serieAg[$r['agence_id']]['data'][$r['m']])) {
                $serieAg[$r['agence_id']]['data'][$r['m']] = (int)$r['n'];
            }
        }
    }
    $serieAg = array_map(fn($s) => ['label' => $s['label'], 'data' => array_values($s['data'])], array_values($serieAg));
} else {
    [$uw, $up] = scope_where('agence_id');
    $uk = array_map('intval', $q("SELECT COUNT(*) total, SUM(role='agent') agents, SUM(role='admin') admins, SUM(role='admingen') admingens, SUM(role='superadmin') supers,
              SUM(is_active=1) actifs, SUM(is_active=0) inactifs, SUM(locked_until > NOW()) verrouilles,
              SUM(last_login >= NOW() - INTERVAL 1 DAY) actifs24h FROM users WHERE ($uw OR role IN ('admingen','superadmin'))", $up)->fetch());
    $lastLogins = $q("SELECT id, agence_id, nom, prenom, username, role, last_login, is_active, avatar FROM users WHERE ($uw OR role IN ('admingen','superadmin')) ORDER BY last_login IS NULL, last_login DESC LIMIT 8", $up)->fetchAll();
    $perf = $q("SELECT u.id, u.agence_id, u.nom, u.prenom, u.role, COUNT(c.id) n, SUM(c.date_creation >= CURDATE() - INTERVAL 30 DAY) n30
                FROM users u LEFT JOIN clients c ON c.created_by_id = u.id WHERE (" . str_replace('agence_id', 'u.agence_id', $uw) . " OR u.role IN ('admingen','superadmin')) GROUP BY u.id ORDER BY n DESC LIMIT 10", $up)->fetchAll();
    $activity = !can('logs.view') ? [] : $q("SELECT username, agence_nom, action, details, created_at FROM logs WHERE $uw ORDER BY id DESC LIMIT 10", $up)->fetchAll();
    $logStats = !can('logs.view') ? ['fails' => 0] : $q("SELECT SUM(action='LOGIN') logins, SUM(action IN ('LOGIN_FAILED','LOGIN_WRONG_AGENCY')) fails, COUNT(*) total FROM logs WHERE created_at >= NOW() - INTERVAL 1 DAY AND $uw", $up)->fetch();
}

$pageTitle = 'Tableau de bord';
$activeNav = 'dashboard';
$pageScripts = ['assets/vendor/chart.umd.js', 'assets/js/charts.js'];
require __DIR__ . '/includes/header.php';
?>
<section class="welcome">
  <h1><?= $greet ?>, Bienvenue <?= e(full_name($u)) ?> 👋</h1>
  <p><?= e(role_label($u['role'])) ?> · <i class="bi bi-building"></i> <?= e($isSuper ? scope_label() : agence_name((int)$u['agence_id'])) ?> · <?= e(strftime_fr()) ?></p>
  <div class="welcome-actions">
    <a href="<?= e(base_url('client_create.php')) ?>" class="btn btn-white"><i class="bi bi-person-plus"></i> Nouveau client</a>
    <a href="<?= e(base_url('clients.php')) ?>" class="btn btn-ghost-white"><i class="bi bi-people"></i> Liste des clients</a>
    <a href="<?= e(base_url('statistics.php')) ?>" class="btn btn-ghost-white"><i class="bi bi-bar-chart"></i> Statistiques</a>
  </div>
</section>

<?php if (edit_grant_active($u)): ?>
  <div class="alert alert-info"><i class="bi bi-pencil-square"></i> Vous pouvez modifier les fiches clients de votre agence <strong><?= e(edit_grant_label($u)) ?></strong> (droit accordé par <?= e($u['edit_grant_by'] ?: 'un administrateur') ?>). Les suppressions restent réservées à l'administration.</div>
<?php endif; ?>
<?php if ($isSuper): ?>
<div class="tabs">
  <a href="?tab=clients" class="<?= $tab === 'clients' ? 'active' : '' ?>"><i class="bi bi-people"></i> Clients de la microfinance</a>
  <a href="?tab=agences" class="<?= $tab === 'agences' ? 'active' : '' ?>"><i class="bi bi-buildings"></i> Comparaison des agences</a>
  <a href="?tab=users" class="<?= $tab === 'users' ? 'active' : '' ?>"><i class="bi bi-person-gear"></i> Comptes utilisateurs</a>
</div>
<?php endif; ?>

<?php if ($tab === 'clients'): ?>
<div class="grid grid-4" style="margin-bottom:18px">
  <div class="kpi"><span class="kpi-icon"><i class="bi bi-people-fill"></i></span><div><div class="kpi-val"><?= number_format($k['total'], 0, ',', ' ') ?></div><div class="kpi-lbl">Clients enregistrés</div></div></div>
  <div class="kpi"><span class="kpi-icon green"><i class="bi bi-check2-circle"></i></span><div><div class="kpi-val"><?= number_format($k['actifs'], 0, ',', ' ') ?></div><div class="kpi-lbl">Comptes actifs (<?= round($k['actifs'] / $total * 100) ?>%)</div></div></div>
  <div class="kpi"><span class="kpi-icon sky"><i class="bi bi-calendar-plus"></i></span><div><div class="kpi-val"><?= $k['month'] ?></div><div class="kpi-lbl">Nouveaux ce mois · <?= $k['today'] ?> aujourd'hui</div></div></div>
  <a class="kpi" href="<?= e(base_url('clients.php?dossier=incomplet')) ?>" style="text-decoration:none;color:inherit"><span class="kpi-icon orange"><i class="bi bi-folder-x"></i></span><div><div class="kpi-val"><?= $k['total'] - $k['complets'] ?></div><div class="kpi-lbl">Pièces manquantes (sans ouverture) · <?= $docsK['n'] ?> documents archivés</div></div></a>
</div>
<?php if ($k['cni_expirees'] || $k['cni_bientot']): ?>
<div class="alert alert-warning" style="display:flex;gap:14px;flex-wrap:wrap;align-items:center">
  <i class="bi bi-person-vcard"></i>
  <?php if ($k['cni_expirees']): ?><a href="<?= e(base_url('clients.php?cni=expiree')) ?>"><strong><?= $k['cni_expirees'] ?></strong> client(s) avec une CNI expirée</a><?php endif; ?>
  <?php if ($k['cni_bientot']): ?><a href="<?= e(base_url('clients.php?cni=bientot')) ?>"><strong><?= $k['cni_bientot'] ?></strong> CNI expirent dans les <?= CNI_ALERT_DAYS ?> jours</a><?php endif; ?>
</div>
<?php endif; ?>

<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-graph-up"></i> Nouveaux clients — 12 derniers mois</h2></div>
    <div class="chart-box"><canvas id="chMonths"></canvas></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-pie-chart"></i> État des comptes</h2></div>
    <div class="chart-box sm"><canvas id="chStatut"></canvas></div>
    <div class="grid grid-2" style="margin-top:12px;gap:8px">
      <div class="small"><span class="badge badge-success">Actifs</span> <?= $k['actifs'] ?></div>
      <div class="small"><span class="badge badge-muted">Inactifs</span> <?= $k['inactifs'] ?></div>
      <div class="small"><span class="badge badge-warning">Suspendus</span> <?= $k['suspendus'] ?></div>
      <div class="small"><span class="badge badge-danger">Clôturés</span> <?= $k['clotures'] ?></div>
    </div>
  </div>
</div>

<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head">
      <h2><i class="bi bi-clock-history"></i> Derniers clients enregistrés</h2>
      <a href="<?= e(base_url('clients.php')) ?>" class="btn btn-light btn-sm">Tout voir</a>
    </div>
    <?php if (!$recent): ?>
      <div class="empty"><i class="bi bi-inbox"></i>Aucun client pour le moment.</div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Client</th><th>Référence</th><th>Statut</th><th>Créé le</th><th>Gestionnaire</th></tr></thead>
      <tbody>
      <?php foreach ($recent as $r): ?>
        <tr style="cursor:pointer" onclick="location.href='<?= e(base_url('client_view.php?id=' . $r['id'])) ?>'">
          <td><div class="person"><span class="avatar sm" style="background:<?= $r['sexe'] === 'F' ? '#db2777' : 'var(--primary)' ?>"><?= e(initials($r)) ?></span><strong><?= e(full_name($r)) ?></strong></div></td>
          <td class="mono"><?= e($r['reference']) ?></td>
          <td><?= statut_badge($r['statut']) ?></td>
          <td><?= fdate($r['date_creation']) ?></td>
          <td><?= e($r['gestionnaire_nom'] ?: '—') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>
  <div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-trophy"></i> Clients par gestionnaire</h2></div>
      <div class="bar-list">
        <?php foreach ($topGest as $g): ?>
          <div class="bar-row"><div class="bar-top"><span><?= e($g['g']) ?></span><strong><?= $g['n'] ?></strong></div><div class="bar"><span style="width:<?= round($g['n'] / $topMax * 100) ?>%"></span></div></div>
        <?php endforeach; ?>
        <?php if (!$topGest): ?><p class="muted">Aucune donnée.</p><?php endif; ?>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-person-check"></i> Mon activité</h2></div>
      <dl class="dl" style="grid-template-columns:1fr 1fr">
        <div><dt>Mes clients</dt><dd><?= $mine ?></dd></div>
        <div><dt>Cette semaine (agence)</dt><dd><?= $k['week'] ?></dd></div>
        <div><dt>Hommes / Femmes</dt><dd><?= $k['hommes'] ?> / <?= $k['femmes'] ?></dd></div>
        <div><dt>Importés</dt><dd><?= $k['importes'] ?></dd></div>
        <div><dt>Dossiers de crédit</dt><dd><?= $docsK['credits'] ?></dd></div>
        <div><dt>Autres documents</dt><dd><?= $docsK['autres'] ?></dd></div>
        <div><dt>Documents ajoutés ce mois</dt><dd><?= $docsK['mois'] ?></dd></div>
      </dl>
    </div>
  </div>
</div>
<script>
window.DASH = {
  months: { labels: <?= json_encode($monthLabels) ?>, data: <?= json_encode(array_values($months)) ?> },
  statut: { labels: ['Actifs', 'Inactifs', 'Suspendus', 'Clôturés'], data: [<?= "{$k['actifs']},{$k['inactifs']},{$k['suspendus']},{$k['clotures']}" ?>] }
};
document.addEventListener('DOMContentLoaded', () => {
  MFACharts.bar('chMonths', DASH.months.labels, [{ label: 'Nouveaux clients', data: DASH.months.data }]);
  MFACharts.doughnut('chStatut', DASH.statut.labels, DASH.statut.data, ['#16a34a', '#94a3b8', '#d97706', '#dc2626']);
});
</script>

<?php elseif ($tab === 'agences'): /* ---------- Comparaison des agences ---------- */ $best = $ag[0] ?? null; ?>
<?php if (!$ag): ?>
  <div class="card"><div class="empty"><i class="bi bi-buildings"></i>Aucune agence. <a href="<?= e(base_url('agences.php')) ?>">Créez la première agence</a>.</div></div>
<?php else: ?>
<div class="card" style="padding:14px 20px">
  <div class="radio-group">
    <?php foreach (['month' => 'Ce mois-ci', 'year' => 'Cette année', 'all' => 'Depuis le début'] as $pk => $pl): ?>
      <label><input type="radio" name="period" <?= $period === $pk ? 'checked' : '' ?> onchange="location.href='?tab=agences&period=<?= $pk ?>'"> <?= $pl ?></label>
    <?php endforeach; ?>
  </div>
</div>
<div class="grid grid-4" style="margin-bottom:18px">
  <div class="kpi"><span class="kpi-icon"><i class="bi bi-buildings"></i></span><div><div class="kpi-val"><?= count($ag) ?></div><div class="kpi-lbl">Agences · <?= count($regions) ?> région(s) · <?= count($villes) ?> ville(s)</div></div></div>
  <div class="kpi"><span class="kpi-icon green"><i class="bi bi-person-plus"></i></span><div><div class="kpi-val"><?= array_sum(array_column($ag, 'periode')) ?></div><div class="kpi-lbl">Nouveaux clients <?= $periodLbl ?></div></div></div>
  <div class="kpi"><span class="kpi-icon orange"><i class="bi bi-trophy"></i></span><div><div class="kpi-val" style="font-size:17px"><?= e($best['nom']) ?></div><div class="kpi-lbl">Meilleure agence <?= $periodLbl ?> (<?= (int)$best['periode'] ?>)</div></div></div>
  <div class="kpi"><span class="kpi-icon sky"><i class="bi bi-geo-alt"></i></span><div><div class="kpi-val" style="font-size:17px"><?= e(array_key_first($regions)) ?></div><div class="kpi-lbl">Région la plus productive (<?= (int)(reset($regions)['periode'] ?? 0) ?>) · ville : <?= e(array_key_first($villes)) ?></div></div></div>
</div>
<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-bar-chart"></i> Nouveaux clients par agence — <?= e($periodLbl) ?></h2></div>
    <div class="chart-box" style="height:<?= max(260, count($ag) * 38) ?>px"><canvas id="chAg"></canvas></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-map"></i> Par région</h2><a href="<?= e(base_url('statistics.php')) ?>" class="btn btn-light btn-sm">Détails</a></div>
    <div class="bar-list">
      <?php $rmax = max(1, max(array_column($regions, 'periode') ?: [1])); foreach ($regions as $rn => $rv): ?>
        <div class="bar-row"><div class="bar-top"><span><?= e($rn) ?> <span class="small muted">(<?= $rv['agences'] ?> agence<?= $rv['agences'] > 1 ? 's' : '' ?>)</span></span><strong><?= $rv['periode'] ?></strong></div><div class="bar"><span style="width:<?= round($rv['periode'] / $rmax * 100) ?>%"></span></div></div>
      <?php endforeach; ?>
    </div>
    <div class="card-head" style="margin-top:16px"><h2><i class="bi bi-geo-alt"></i> Par ville / zone</h2></div>
    <div class="bar-list">
      <?php $vmax = max(1, max($villes ?: [1])); foreach ($villes as $v => $n): ?>
        <div class="bar-row"><div class="bar-top"><span><?= e($v) ?></span><strong><?= $n ?></strong></div><div class="bar"><span style="width:<?= round($n / $vmax * 100) ?>%"></span></div></div>
      <?php endforeach; ?>
    </div>
  </div>
</div>
<div class="card">
  <div class="card-head"><h2><i class="bi bi-graph-up"></i> Évolution sur 12 mois (6 premières agences)</h2></div>
  <div class="chart-box"><canvas id="chAgMonths"></canvas></div>
</div>
<div class="card">
  <div class="card-head"><h2><i class="bi bi-table"></i> Classement des agences — <?= e($periodLbl) ?></h2><a href="<?= e(base_url('agences.php')) ?>" class="btn btn-light btn-sm">Gérer les agences</a></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>#</th><th>Agence</th><th>Région</th><th>Ville</th><th class="text-right">Période</th><th class="text-right">Ce mois</th><th class="text-right">Cette année</th><th class="text-right">Total clients</th><th class="text-right">Actifs</th><th class="text-right">Documents</th><th class="text-right">Crédits</th><th class="text-right">Utilisateurs</th><th style="width:14%">Part</th></tr></thead>
    <tbody>
    <?php foreach ($ag as $i => $a): $pct = round($a['periode'] / $sumPeriode * 100, 1); ?>
      <tr>
        <td><?= $i === 0 && $a['periode'] > 0 ? '🥇' : ($i === 1 && $a['periode'] > 0 ? '🥈' : ($i === 2 && $a['periode'] > 0 ? '🥉' : $i + 1)) ?></td>
        <td><strong><?= e($a['nom']) ?></strong><?= $a['is_active'] ? '' : ' <span class="badge badge-muted">Désactivée</span>' ?></td>
        <td class="small"><?= e($a['region'] ?: '—') ?></td>
        <td><?= e($a['ville']) ?></td>
        <td class="text-right"><strong><?= (int)$a['periode'] ?></strong></td>
        <td class="text-right"><?= (int)$a['mois'] ?></td>
        <td class="text-right"><?= (int)$a['annee'] ?></td>
        <td class="text-right"><?= (int)$a['total'] ?></td>
        <td class="text-right"><?= (int)$a['actifs'] ?></td>
        <td class="text-right"><?= (int)$a['docs'] ?></td>
        <td class="text-right"><?= (int)$a['credits'] ?></td>
        <td class="text-right"><?= (int)$a['users'] ?></td>
        <td><div class="bar"><span style="width:<?= $pct ?>%"></span></div><span class="small muted"><?= $pct ?> %</span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  MFACharts.bar('chAg', <?= json_encode(array_column($ag, 'nom'), JSON_UNESCAPED_UNICODE) ?>, [{ label: 'Nouveaux clients', data: <?= json_encode(array_map('intval', array_column($ag, 'periode'))) ?> }], { horizontal: true, multicolor: true });
  MFACharts.line('chAgMonths', <?= json_encode($monthLabels) ?>, <?= json_encode($serieAg, JSON_UNESCAPED_UNICODE) ?>);
});
</script>
<?php endif; ?>

<?php else: /* ---------- Tableau de bord utilisateurs (super admin) ---------- */ ?>
<div class="grid grid-4" style="margin-bottom:18px">
  <div class="kpi"><span class="kpi-icon"><i class="bi bi-person-badge"></i></span><div><div class="kpi-val"><?= $uk['total'] ?></div><div class="kpi-lbl">Comptes utilisateurs</div></div></div>
  <div class="kpi"><span class="kpi-icon green"><i class="bi bi-person-check"></i></span><div><div class="kpi-val"><?= $uk['actifs'] ?></div><div class="kpi-lbl">Actifs · <?= $uk['inactifs'] ?> désactivé(s)</div></div></div>
  <div class="kpi"><span class="kpi-icon sky"><i class="bi bi-door-open"></i></span><div><div class="kpi-val"><?= $uk['actifs24h'] ?></div><div class="kpi-lbl">Connectés (24 h)</div></div></div>
  <div class="kpi"><span class="kpi-icon red"><i class="bi bi-shield-exclamation"></i></span><div><?php if (can('logs.view')): ?><div class="kpi-val"><?= (int)$logStats['fails'] ?></div><div class="kpi-lbl">Échecs de connexion (24 h) · <?= $uk['verrouilles'] ?> verrouillé(s)</div><?php else: ?><div class="kpi-val"><?= $uk['verrouilles'] ?></div><div class="kpi-lbl">Comptes verrouillés</div><?php endif; ?></div></div>
</div>
<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-bar-chart-steps"></i> Clients enregistrés par utilisateur</h2><a class="btn btn-light btn-sm" href="<?= e(base_url('users.php')) ?>">Gérer les utilisateurs</a></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Utilisateur</th><th>Rôle</th><th class="text-right">Total clients</th><th class="text-right">30 derniers jours</th></tr></thead>
      <tbody>
      <?php foreach ($perf as $p): ?>
        <tr><td><strong><?= e(full_name($p)) ?></strong><br><span class="small muted"><?= e($p['agence_id'] ? agence_name((int)$p['agence_id']) : 'Direction générale') ?></span></td><td><span class="badge badge-primary"><?= e(role_label($p['role'])) ?></span></td><td class="text-right"><?= (int)$p['n'] ?></td><td class="text-right"><?= (int)$p['n30'] ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-diagram-3"></i> Répartition des rôles</h2></div>
    <div class="chart-box sm"><canvas id="chRoles"></canvas></div>
  </div>
</div>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-box-arrow-in-right"></i> Dernières connexions</h2></div>
    <div class="table-wrap"><table class="table">
      <tbody>
      <?php foreach ($lastLogins as $l): $av = avatar_url($l); ?>
        <tr>
          <td><div class="person"><span class="avatar sm"><?php if ($av): ?><img src="<?= e($av) ?>" alt=""><?php else: ?><?= e(initials($l)) ?><?php endif; ?></span><div><strong><?= e(full_name($l)) ?></strong><span class="small muted">@<?= e($l['username']) ?> · <?= e(role_label($l['role'])) ?></span></div></div></td>
          <td class="text-right small"><?= $l['last_login'] ? fdate($l['last_login'], true) : '<span class="muted">Jamais connecté</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
  <?php if (can('logs.view')): ?>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-activity"></i> Activité récente</h2><a class="btn btn-light btn-sm" href="<?= e(base_url('logs.php')) ?>">Tous les journaux</a></div>
    <div class="table-wrap"><table class="table">
      <tbody>
      <?php foreach ($activity as $a): ?>
        <tr><td class="small nowrap"><?= fdate($a['created_at'], true) ?></td><td><span class="log-action"><?= e($a['action']) ?></span></td><td class="small"><strong><?= e($a['username'] ?: '—') ?></strong> <span class="muted">(<?= e($a['agence_nom'] ?: '—') ?>)</span> <?= e(mb_strimwidth((string)$a['details'], 0, 70, '…')) ?></td></tr>
      <?php endforeach; ?>
      <?php if (!$activity): ?><tr><td class="muted">Aucune activité.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>
  <?php endif; ?>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  MFACharts.doughnut('chRoles', ['Chargés de clientèle', "Chefs d'agence", 'Administrateurs généraux', 'Super administrateurs'], [<?= "{$uk['agents']},{$uk['admins']},{$uk['admingens']},{$uk['supers']}" ?>]);
});
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
