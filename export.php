<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/export_lib.php';
require_login();
require_perm('client.export');

// Agence exportée : la sienne ; le super admin choisit (toutes ou une)
if (is_super()) {
    $agSel = isset($_GET['agence']) ? (int)$_GET['agence'] : (int)(scope_agence_id() ?? 0);
    $agSel = isset(agences_all()[$agSel]) ? $agSel : 0;
} else {
    $agSel = (int)current_user()['agence_id'];
}
$years = client_years($agSel ?: null);
if (is_super() && !$agSel) {
    $years = array_map('intval', db()->query('SELECT DISTINCT YEAR(date_creation) y FROM clients ORDER BY y DESC')->fetchAll(PDO::FETCH_COLUMN));
}
$counts = [];
$cs = db()->prepare('SELECT YEAR(date_creation) y, COUNT(*) n FROM clients WHERE ' . ($agSel ? 'agence_id = ?' : '1=1') . ' GROUP BY y');
$cs->execute($agSel ? [$agSel] : []);
foreach ($cs as $r) {
    $counts[(int)$r['y']] = (int)$r['n'];
}
$total = array_sum($counts);
$defaultCols = ['reference', 'nom', 'prenom', 'sexe', 'date_naissance', 'cni', 'telephone', 'residence', 'statut', 'dossier', 'date_creation', 'gestionnaire_nom'];

$pageTitle = 'Exporter';
$activeNav = 'export';
$pageScripts = ['assets/vendor/xlsx.full.min.js', 'assets/vendor/jspdf.umd.min.js', 'assets/vendor/jspdf.plugin.autotable.min.js', 'assets/vendor/html2canvas.min.js', 'assets/js/export.js'];
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-box-arrow-up"></i> Exporter les données clients</h1><p>Exportez toute la base ou une année précise en PDF, Excel, CSV ou image · <i class="bi bi-building"></i> <?= e(agence_name($agSel ?: null)) ?></p></div>
</div>

<form id="exportForm" class="grid grid-2-1">
  <div>
    <?php if (is_super()): ?>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-buildings"></i> Agence</h2></div>
      <div class="field" style="max-width:420px">
        <select name="agence" onchange="location.href='?agence=' + this.value">
          <option value="0">Toutes les agences (une colonne « Agence », un onglet Excel par agence)</option>
          <?php foreach (agences_all() as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $agSel === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?> (<?= e($a['ville']) ?>)</option><?php endforeach; ?>
        </select>
      </div>
    </div>
    <?php else: ?>
      <input type="hidden" name="agence" value="<?= $agSel ?>">
    <?php endif; ?>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-calendar-range"></i> 1. Période</h2></div>
      <div class="radio-group">
        <label><input type="radio" name="year" value="all" checked> Toute la base <span class="badge badge-muted"><?= $total ?></span></label>
        <?php foreach ($years as $y): ?>
          <label><input type="radio" name="year" value="<?= $y ?>"> <?= $y ?> <span class="badge badge-muted"><?= $counts[$y] ?? 0 ?></span></label>
        <?php endforeach; ?>
      </div>
      <?php if (!$years): ?><p class="muted small" style="margin-top:10px">Aucun client enregistré pour le moment.</p><?php endif; ?>
      <div class="field" style="margin-top:16px;max-width:280px"><label>Statut des comptes</label>
        <select name="statut"><option value="">Tous les statuts</option><?php foreach (STATUTS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
      </div>
    </div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-layout-three-columns"></i> 2. Colonnes</h2>
        <div><button type="button" class="btn btn-light btn-sm" data-cols="all">Tout</button> <button type="button" class="btn btn-light btn-sm" data-cols="default">Essentiel</button></div>
      </div>
      <div class="grid grid-3" style="gap:10px">
        <?php foreach (EXPORT_COLUMNS as $k => $l): ?>
          <label class="check"><input type="checkbox" name="cols[]" value="<?= $k ?>" <?= in_array($k, $defaultCols, true) ? 'checked' : '' ?> data-default="<?= in_array($k, $defaultCols, true) ? 1 : 0 ?>"> <?= e($l) ?></label>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
  <div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-file-earmark-arrow-down"></i> 3. Format</h2></div>
      <div style="display:grid;gap:10px">
        <button type="button" class="btn btn-light btn-lg" data-format="pdf" style="justify-content:flex-start"><i class="bi bi-filetype-pdf" style="color:#dc2626;font-size:22px"></i> PDF <small class="muted">(avec en-tête et logo)</small></button>
        <button type="button" class="btn btn-light btn-lg" data-format="xlsx" style="justify-content:flex-start"><i class="bi bi-file-earmark-excel" style="color:#16a34a;font-size:22px"></i> Excel (.xlsx)</button>
        <button type="button" class="btn btn-light btn-lg" data-format="csv" style="justify-content:flex-start"><i class="bi bi-filetype-csv" style="color:#0284c7;font-size:22px"></i> CSV</button>
        <button type="button" class="btn btn-light btn-lg" data-format="png" style="justify-content:flex-start"><i class="bi bi-file-earmark-image" style="color:#7c3aed;font-size:22px"></i> Image PNG <small class="muted">(avec en-tête et logo)</small></button>
      </div>
      <div id="exportStatus" class="hint" style="margin-top:14px"></div>
      <p class="hint"><i class="bi bi-info-circle"></i> PDF et image incluent le logo, le nom de l'application et le titre. Pour l'image, une page PNG est générée par tranche de 40 clients.</p>
    </div>
  </div>
</form>
<img id="exportLogo" src="<?= e(base_url('assets/img/logo.png')) ?>" alt="" hidden>
<?php require __DIR__ . '/includes/footer.php'; ?>
