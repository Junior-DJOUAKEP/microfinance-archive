<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
$pdo = db();

$views = ['day' => 'Journalier', 'week' => 'Hebdomadaire', 'month' => 'Mensuel', 'year' => 'Annuel'];
$view = array_key_exists($_GET['view'] ?? '', $views) ? $_GET['view'] : 'month';
$years = client_years();
$year = (int)($_GET['year'] ?? date('Y'));
if (!$year) {
    $year = (int)date('Y');
}
$gest = trim((string)($_GET['gest'] ?? ''));
$scope = scope_agence_id();
$scW = $scope === null ? '' : ' AND agence_id = :ag';
$scP = $scope === null ? [] : ['ag' => $scope];
// Filtre région (super admin / administrateur général, toutes agences)
$regionF = is_super() && $scope === null && array_key_exists($_GET['region'] ?? '', REGIONS) ? $_GET['region'] : '';
if ($regionF !== '') {
    $ids = array_keys(array_filter(agences_all(), fn($a) => $a['region'] === $regionF)) ?: [0];
    $scW .= ' AND agence_id IN (' . implode(',', array_map('intval', $ids)) . ')';
}
$gestionnaires = array_column(cached_query("SELECT DISTINCT created_by_nom FROM clients WHERE created_by_nom IS NOT NULL $scW ORDER BY created_by_nom", $scP), 'created_by_nom');

// Définition des intervalles (clé SQL, libellé, bornes)
$buckets = [];
switch ($view) {
    case 'day':
        for ($i = 29; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i day"));
            $buckets[$d] = date('d/m', strtotime($d));
        }
        $keyExpr = "DATE_FORMAT(date_creation, '%Y-%m-%d')";
        $from = array_key_first($buckets);
        $to = date('Y-m-d');
        $periodLabel = '30 derniers jours';
        break;
    case 'week':
        for ($i = 11; $i >= 0; $i--) {
            $ts = strtotime("monday this week -$i week");
            $buckets[date('o-W', $ts)] = 'S' . date('W', $ts) . ' (' . date('d/m', $ts) . ')';
        }
        $keyExpr = "DATE_FORMAT(date_creation, '%x-%v')";
        $from = date('Y-m-d', strtotime('monday this week -11 week'));
        $to = date('Y-m-d');
        $periodLabel = '12 dernières semaines';
        break;
    case 'year':
        $ys = $years ?: [(int)date('Y')];
        sort($ys);
        foreach (range(min($ys), max(max($ys), (int)date('Y'))) as $y) {
            $buckets[(string)$y] = (string)$y;
        }
        $keyExpr = 'YEAR(date_creation)';
        $from = array_key_first($buckets) . '-01-01';
        $to = array_key_last($buckets) . '-12-31';
        $periodLabel = 'Toutes les années';
        break;
    default:
        for ($m = 1; $m <= 12; $m++) {
            $buckets[sprintf('%d-%02d', $year, $m)] = ['Janv.', 'Févr.', 'Mars', 'Avr.', 'Mai', 'Juin', 'Juil.', 'Août', 'Sept.', 'Oct.', 'Nov.', 'Déc.'][$m - 1];
        }
        $keyExpr = "DATE_FORMAT(date_creation, '%Y-%m')";
        $from = "$year-01-01";
        $to = "$year-12-31";
        $periodLabel = "Année $year";
}

$gWhere = ($gest !== '' ? ' AND created_by_nom = :g' : '') . $scW;
$params = ['f' => $from, 't' => $to] + ($gest !== '' ? ['g' => $gest] : []) + $scP;

// Série globale
$serie = array_fill_keys(array_keys($buckets), 0);
foreach (cached_query("SELECT $keyExpr k, COUNT(*) n FROM clients WHERE date_creation BETWEEN :f AND :t $gWhere GROUP BY k", $params) as $r) {
    if (isset($serie[(string)$r['k']])) {
        $serie[(string)$r['k']] = (int)$r['n'];
    }
}
$periodTotal = array_sum($serie);

// Par gestionnaire (séries empilées : top 6 + autres)
$byG = [];
foreach (cached_query("SELECT IFNULL(created_by_nom,'Non renseigné') g, $keyExpr k, COUNT(*) n FROM clients
                     WHERE date_creation BETWEEN :f AND :t $gWhere GROUP BY g, k", $params) as $r) {
    $byG[$r['g']][(string)$r['k']] = (int)$r['n'];
}
uasort($byG, fn($a, $b) => array_sum($b) <=> array_sum($a));
$stacked = [];
$others = array_fill_keys(array_keys($buckets), 0);
$i = 0;
foreach ($byG as $g => $vals) {
    if ($i++ < 6) {
        $stacked[] = ['label' => $g, 'data' => array_values(array_replace(array_fill_keys(array_keys($buckets), 0), array_intersect_key($vals, $buckets)))];
    } else {
        foreach ($vals as $k => $n) {
            if (isset($others[$k])) {
                $others[$k] += $n;
            }
        }
    }
}
if (array_sum($others) > 0) {
    $stacked[] = ['label' => 'Autres', 'data' => array_values($others)];
}

// Tableau récapitulatif par gestionnaire
$recap = cached_query("SELECT IFNULL(created_by_nom,'Non renseigné') g,
        SUM(date_creation = CURDATE()) jour,
        SUM(YEARWEEK(date_creation,1) = YEARWEEK(CURDATE(),1)) semaine,
        SUM(YEAR(date_creation) = YEAR(CURDATE()) AND MONTH(date_creation) = MONTH(CURDATE())) mois,
        SUM(YEAR(date_creation) = YEAR(CURDATE())) annee,
        COUNT(*) total
        FROM clients WHERE 1=1 $scW GROUP BY g ORDER BY total DESC", $scP);

// Par agence (super admin, toutes agences)
$byAgence = [];
$byRegionChart = [];
$regRecap = [];
if (is_super() && $scope === null) {
    foreach (cached_query("SELECT agence_id, $keyExpr k, COUNT(*) n FROM clients WHERE date_creation BETWEEN :f AND :t $gWhere GROUP BY agence_id, k", $params) as $r) {
        $byAgence[(int)$r['agence_id']][(string)$r['k']] = (int)$r['n'];
    }
    // Par région (regroupement des agences)
    $regOf = fn(int $agId) => agences_all()[$agId]['region'] ?? null ?: 'Région non renseignée';
    $byRegion = [];
    foreach ($byAgence as $agId => $vals) {
        foreach ($vals as $k => $n) {
            $byRegion[$regOf($agId)][$k] = ($byRegion[$regOf($agId)][$k] ?? 0) + $n;
        }
    }
    uasort($byRegion, fn($a, $b) => array_sum($b) <=> array_sum($a));
    $byRegionChart = [];
    foreach ($byRegion as $r => $vals) {
        $byRegionChart[] = ['label' => $r, 'data' => array_values(array_replace(array_fill_keys(array_keys($buckets), 0), array_intersect_key($vals, $buckets)))];
    }
    // Récapitulatif par région
    $regRecap = [];
    $cRows = cached_query("SELECT agence_id, COUNT(*) total, SUM(date_creation BETWEEN :f AND :t) periode,
            SUM(date_creation >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) mois, SUM(YEAR(date_creation) = YEAR(CURDATE())) annee
            FROM clients WHERE 1=1 $scW GROUP BY agence_id", ['f' => $from, 't' => $to] + $scP);
    $dRows = array_column(cached_query("SELECT c.agence_id, COUNT(*) n FROM client_documents d JOIN clients c ON c.id = d.client_id GROUP BY c.agence_id"), 'n', 'agence_id');
    foreach (agences_all() as $agId => $a) {
        if ($regionF !== '' && $a['region'] !== $regionF) {
            continue;
        }
        $r = $regOf($agId);
        $regRecap[$r] ??= ['agences' => 0, 'total' => 0, 'periode' => 0, 'mois' => 0, 'annee' => 0, 'docs' => 0];
        $regRecap[$r]['agences']++;
        $regRecap[$r]['docs'] += (int)($dRows[$agId] ?? 0);
    }
    foreach ($cRows as $cr) {
        $r = $regOf((int)$cr['agence_id']);
        $regRecap[$r] ??= ['agences' => 0, 'total' => 0, 'periode' => 0, 'mois' => 0, 'annee' => 0, 'docs' => 0];
        foreach (['total', 'periode', 'mois', 'annee'] as $kk) {
            $regRecap[$r][$kk] += (int)$cr[$kk];
        }
    }
    uasort($regRecap, fn($a, $b) => $b['total'] <=> $a['total']);
    uasort($byAgence, fn($a, $b) => array_sum($b) <=> array_sum($a));
    $byAgence = array_map(null, array_keys($byAgence), array_values($byAgence));
    $byAgence = array_map(fn($x) => ['label' => agence_name($x[0]), 'data' => array_values(array_replace(array_fill_keys(array_keys($buckets), 0), array_intersect_key($x[1], $buckets)))], $byAgence);
}
$tot = ['jour' => 0, 'semaine' => 0, 'mois' => 0, 'annee' => 0, 'total' => 0];
foreach ($recap as $r) {
    foreach ($tot as $k => $v) {
        $tot[$k] += (int)$r[$k];
    }
}

// Répartitions sur la période
$dist = function (string $col) use ($pdo, $gWhere, $params) {
    return cached_query("SELECT IFNULL($col,'Non renseigné') l, COUNT(*) n FROM clients WHERE date_creation BETWEEN :f AND :t $gWhere GROUP BY l ORDER BY n DESC", $params);
};
$bySexe = array_map(fn($r) => ['l' => ['M' => 'Hommes', 'F' => 'Femmes'][$r['l']] ?? $r['l'], 'n' => (int)$r['n']], $dist('sexe'));
$byStatut = array_map(fn($r) => ['l' => STATUTS[$r['l']] ?? $r['l'], 'n' => (int)$r['n']], $dist('statut'));
$bySituation = $dist('situation_matrimoniale');

$pageTitle = 'Statistiques';
$activeNav = 'statistics';
$pageScripts = ['assets/vendor/chart.umd.js', 'assets/js/charts.js'];
require __DIR__ . '/includes/header.php';
?>
<div class="print-header"><img src="<?= e(base_url('assets/img/logo.png')) ?>" alt=""><div><strong style="font-size:20px"><?= e(APP_NAME) ?></strong><br>Statistiques — <?= e($views[$view] . ' · ' . $periodLabel) ?> — <?= date('d/m/Y H:i') ?></div></div>
<div class="page-head">
  <div>
    <h1><i class="bi bi-bar-chart-line"></i> Statistiques</h1>
    <p>Clients enregistrés par période et par gestionnaire · <i class="bi bi-building"></i> <?= e(scope_label()) ?><?= $regionF ? ' · <i class="bi bi-geo-alt"></i> Région ' . e($regionF) : '' ?></p>
  </div>
  <button class="btn btn-light no-print" onclick="window.print()"><i class="bi bi-printer"></i> Imprimer</button>
</div>

<div class="grid grid-4" style="margin-bottom:18px">
  <div class="kpi"><span class="kpi-icon"><i class="bi bi-calendar-day"></i></span><div><div class="kpi-val"><?= $tot['jour'] ?></div><div class="kpi-lbl">Aujourd'hui</div></div></div>
  <div class="kpi"><span class="kpi-icon sky"><i class="bi bi-calendar-week"></i></span><div><div class="kpi-val"><?= $tot['semaine'] ?></div><div class="kpi-lbl">Cette semaine</div></div></div>
  <div class="kpi"><span class="kpi-icon green"><i class="bi bi-calendar-month"></i></span><div><div class="kpi-val"><?= $tot['mois'] ?></div><div class="kpi-lbl">Ce mois-ci</div></div></div>
  <div class="kpi"><span class="kpi-icon orange"><i class="bi bi-calendar3"></i></span><div><div class="kpi-val"><?= $tot['annee'] ?></div><div class="kpi-lbl">Cette année · <?= $tot['total'] ?> au total</div></div></div>
</div>

<div class="card no-print">
  <form class="filters" method="get" style="margin:0">
    <div class="field"><label>Vue</label>
      <div class="radio-group">
        <?php foreach ($views as $k => $l): ?><label><input type="radio" name="view" value="<?= $k ?>" <?= $view === $k ? 'checked' : '' ?> onchange="this.form.submit()"> <?= $l ?></label><?php endforeach; ?>
      </div>
    </div>
    <?php if ($view === 'month'): ?>
    <div class="field"><label>Année</label>
      <select name="year" onchange="this.form.submit()">
        <?php foreach (array_unique(array_merge([(int)date('Y')], $years)) as $y): ?><option <?= $y === $year ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <?php if (is_super() && $scope === null): ?>
    <div class="field"><label>Région</label>
      <select name="region" onchange="this.form.submit()"><option value="">Toutes les régions</option><?php foreach (array_keys(REGIONS) as $r): ?><option <?= $regionF === $r ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?></select>
    </div>
    <?php endif; ?>
    <div class="field"><label>Gestionnaire</label>
      <select name="gest" onchange="this.form.submit()"><option value="">Tous les gestionnaires</option><?php foreach ($gestionnaires as $g): ?><option <?= $gest === $g ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select>
    </div>
  </form>
</div>

<div class="card">
  <div class="card-head">
    <h2><i class="bi bi-graph-up-arrow"></i> Évolution des enregistrements — <?= e($views[$view]) ?> (<?= e($periodLabel) ?>)</h2>
    <span class="badge badge-primary"><?= $periodTotal ?> client(s) sur la période</span>
  </div>
  <div class="chart-box"><canvas id="chSerie"></canvas></div>
</div>

<?php if ($regRecap): $rtot = max(1, array_sum(array_column($regRecap, 'total'))); ?>
<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-geo-alt"></i> Enregistrements par région — <?= e($periodLabel) ?></h2></div>
    <div class="chart-box"><canvas id="chRegion"></canvas></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-map"></i> Récapitulatif par région</h2></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Région</th><th class="text-right">Agences</th><th class="text-right">Période</th><th class="text-right">Ce mois</th><th class="text-right">Total</th><th class="text-right">Documents</th><th>Part</th></tr></thead>
      <tbody>
      <?php foreach ($regRecap as $rn => $r): $pct = round($r['total'] / $rtot * 100, 1); ?>
        <tr>
          <td><strong><?php if (array_key_exists($rn, REGIONS)): ?><a href="?<?= e(http_build_query(['view' => $view, 'year' => $year, 'region' => $rn])) ?>"><?= e($rn) ?></a><?php else: ?><?= e($rn) ?><?php endif; ?></strong></td>
          <td class="text-right"><?= $r['agences'] ?></td><td class="text-right"><?= $r['periode'] ?></td><td class="text-right"><?= $r['mois'] ?></td>
          <td class="text-right"><strong><?= number_format($r['total'], 0, ',', ' ') ?></strong></td><td class="text-right"><?= number_format($r['docs'], 0, ',', ' ') ?></td>
          <td style="min-width:90px"><div class="bar"><span style="width:<?= $pct ?>%"></span></div><span class="small muted"><?= $pct ?> %</span></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
  </div>
</div>
<?php endif; ?>

<?php if ($byAgence): ?>
<div class="card">
  <div class="card-head"><h2><i class="bi bi-buildings"></i> Enregistrements par agence — <?= e($periodLabel) ?></h2></div>
  <div class="chart-box"><canvas id="chAgence"></canvas></div>
</div>
<?php endif; ?>

<div class="card">
  <div class="card-head"><h2><i class="bi bi-people"></i> Enregistrements par gestionnaire — <?= e($periodLabel) ?></h2></div>
  <div class="chart-box"><canvas id="chGest"></canvas></div>
</div>

<div class="grid grid-3">
  <div class="card"><div class="card-head"><h3><i class="bi bi-gender-ambiguous"></i> Sexe</h3></div><div class="chart-box sm"><canvas id="chSexe"></canvas></div></div>
  <div class="card"><div class="card-head"><h3><i class="bi bi-toggles"></i> Statut des comptes</h3></div><div class="chart-box sm"><canvas id="chStatut"></canvas></div></div>
  <div class="card"><div class="card-head"><h3><i class="bi bi-heart"></i> Situation matrimoniale</h3></div><div class="chart-box sm"><canvas id="chSit"></canvas></div></div>
</div>

<div class="card">
  <div class="card-head"><h2><i class="bi bi-table"></i> Récapitulatif par gestionnaire</h2></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Gestionnaire (a enregistré)</th><th class="text-right">Aujourd'hui</th><th class="text-right">Cette semaine</th><th class="text-right">Ce mois</th><th class="text-right">Cette année</th><th class="text-right">Total</th><th style="width:22%">Part</th></tr></thead>
    <tbody>
    <?php foreach ($recap as $r): $pct = $tot['total'] ? round($r['total'] / $tot['total'] * 100, 1) : 0; ?>
      <tr>
        <td><strong><?= e($r['g']) ?></strong></td>
        <td class="text-right"><?= (int)$r['jour'] ?></td><td class="text-right"><?= (int)$r['semaine'] ?></td>
        <td class="text-right"><?= (int)$r['mois'] ?></td><td class="text-right"><?= (int)$r['annee'] ?></td>
        <td class="text-right"><strong><?= (int)$r['total'] ?></strong></td>
        <td><div class="bar"><span style="width:<?= $pct ?>%"></span></div><span class="small muted"><?= $pct ?> %</span></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$recap): ?><tr><td colspan="7" class="empty">Aucune donnée disponible.</td></tr><?php else: ?>
      <tr style="background:var(--surface-2)"><td><strong>Total</strong></td><?php foreach (['jour', 'semaine', 'mois', 'annee', 'total'] as $k): ?><td class="text-right"><strong><?= $tot[$k] ?></strong></td><?php endforeach; ?><td></td></tr>
    <?php endif; ?>
    </tbody>
  </table></div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
  const labels = <?= json_encode(array_values($buckets)) ?>;
  MFACharts.line('chSerie', labels, [{ label: 'Clients enregistrés', data: <?= json_encode(array_values($serie)) ?> }]);
  <?php if ($byRegionChart): ?>MFACharts.bar('chRegion', labels, <?= json_encode($byRegionChart, JSON_UNESCAPED_UNICODE) ?>, { stacked: true });<?php endif; ?>
  <?php if ($byAgence): ?>MFACharts.bar('chAgence', labels, <?= json_encode($byAgence, JSON_UNESCAPED_UNICODE) ?>, { stacked: true });<?php endif; ?>
  MFACharts.bar('chGest', labels, <?= json_encode($stacked, JSON_UNESCAPED_UNICODE) ?>, { stacked: true });
  MFACharts.doughnut('chSexe', <?= json_encode(array_column($bySexe, 'l')) ?>, <?= json_encode(array_column($bySexe, 'n')) ?>);
  MFACharts.doughnut('chStatut', <?= json_encode(array_column($byStatut, 'l')) ?>, <?= json_encode(array_column($byStatut, 'n')) ?>);
  MFACharts.doughnut('chSit', <?= json_encode(array_column($bySituation, 'l')) ?>, <?= json_encode(array_map('intval', array_column($bySituation, 'n'))) ?>);
});
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
