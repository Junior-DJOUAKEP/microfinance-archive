<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
$me = require_login();
require_perm('client.import');

// Annulation d'un import : supprime les clients ajoutés par cet import
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'rollback') {
    csrf_check();
    $id = (int)$_POST['id'];
    $imp = db()->prepare('SELECT agence_id FROM imports WHERE id = ?');
    $imp->execute([$id]);
    $impAg = $imp->fetchColumn();
    if ($impAg === false || (!is_super() && (int)$impAg !== (int)$me['agence_id'])) {
        flash('error', 'Import introuvable.');
        redirect('import.php');
    }
    $st = db()->prepare("SELECT id FROM clients WHERE import_id = ? AND source = 'import'");
    $st->execute([$id]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $cid) {
        delete_client_files((int)$cid);
    }
    $del = db()->prepare("DELETE FROM clients WHERE import_id = ? AND source = 'import'");
    $del->execute([$id]);
    db()->prepare('DELETE FROM imports WHERE id = ?')->execute([$id]);
    log_action('IMPORT_ROLLBACK', "Import #$id annulé — " . $del->rowCount() . ' client(s) supprimé(s)');
    flash('success', "Import #$id annulé : " . $del->rowCount() . ' client(s) supprimé(s).');
    redirect('import.php');
}

[$hw, $hp] = scope_where('i.agence_id');
$hs = db()->prepare("SELECT i.*, (SELECT COUNT(*) FROM clients c WHERE c.import_id = i.id) still FROM imports i WHERE $hw ORDER BY i.id DESC LIMIT 15");
$hs->execute($hp);
$history = $hs->fetchAll();
$fields = [
    'nom' => 'Nom', 'prenom' => 'Prénom', 'nom_complet' => 'Nom complet (nom + prénom)', 'sexe' => 'Sexe',
    'date_naissance' => 'Date de naissance', 'lieu_naissance' => 'Lieu de naissance', 'nationalite' => 'Nationalité', 'langue' => 'Langue',
    'cni' => 'Numéro de CNI', 'telephone' => 'Téléphone', 'email' => 'Email', 'residence' => 'Lieu de résidence',
    'situation_matrimoniale' => 'Situation matrimoniale', 'statut' => 'Statut du compte', 'date_creation' => 'Date de création du compte', 'gestionnaire' => 'Gestionnaire',
];

$pageTitle = 'Importer';
$activeNav = 'import';
$pageScripts = ['assets/vendor/xlsx.full.min.js', 'assets/vendor/pdf.min.js', 'assets/js/import.js'];
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-box-arrow-in-down"></i> Importer les anciens clients</h1><p>Excel (.xlsx, .xls), OpenDocument (.ods), CSV / TXT ou PDF contenant un tableau.<?= is_super() ? '' : ' Les clients seront rattachés à <strong>' . e(agence_name((int)$me['agence_id'])) . '</strong>.' ?></p></div>
</div>

<div class="card" id="step1">
  <div class="card-head"><h2><i class="bi bi-1-circle"></i> Choisir le fichier</h2></div>
  <div class="dropzone" style="padding:34px">
    <input type="file" id="importFile" accept=".xlsx,.xls,.ods,.csv,.txt,.pdf">
    <i class="bi bi-file-earmark-spreadsheet" style="font-size:40px"></i>
    <div class="dz-name">Cliquez ou glissez votre fichier ici</div>
    <small>Le fichier est analysé dans votre navigateur ; seules les données validées sont envoyées.</small>
  </div>
  <p class="hint"><i class="bi bi-lightbulb"></i> Astuce : la première ligne du tableau doit contenir les intitulés de colonnes (Nom, Prénom, CNI, Téléphone…). Les PDF scannés (images) ne peuvent pas être lus : il faut un PDF « texte » (exporté depuis Excel/Word).</p>
  <div id="parseStatus" class="hint"></div>
</div>

<div class="card" id="step2" hidden>
  <div class="card-head">
    <h2><i class="bi bi-2-circle"></i> Correspondance des colonnes</h2>
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <label class="field" id="sheetWrap" hidden style="flex-direction:row;align-items:center;gap:6px">Feuille <select id="sheetSel" style="width:auto"></select></label>
      <label class="field" style="flex-direction:row;align-items:center;gap:6px">Ligne d'en-tête <input type="number" id="headerRow" min="1" value="1" style="width:80px"></label>
    </div>
  </div>
  <p class="hint">Associez chaque champ de l'application à une colonne de votre fichier. Les correspondances évidentes sont proposées automatiquement.</p>
  <div class="form-grid cols-3" id="mapping">
    <?php foreach ($fields as $k => $l): ?>
      <div class="field"><label><?= e($l) ?><?= in_array($k, ['nom', 'nom_complet'], true) ? ' <span class="req">*</span>' : '' ?></label><select data-field="<?= $k ?>"></select></div>
    <?php endforeach; ?>
  </div>
  <p class="hint"><span class="req" style="color:var(--danger)">*</span> « Nom » ou « Nom complet » est requis. Les autres champs manquants pourront être complétés plus tard (fiche marquée incomplète).</p>
</div>

<div class="card" id="step3" hidden>
  <div class="card-head"><h2><i class="bi bi-3-circle"></i> Options et aperçu</h2><span class="badge badge-primary" id="rowCount"></span></div>
  <div class="form-grid cols-3">
    <?php if (is_super()): ?>
    <div class="field"><label>Agence de destination <span class="req">*</span></label>
      <select id="optAgence"><option value="">— Choisir l'agence —</option><?php foreach (agences_active() as $a): ?><option value="<?= (int)$a['id'] ?>" <?= scope_agence_id() === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?> (<?= e($a['ville']) ?>)</option><?php endforeach; ?></select>
    </div>
    <?php endif; ?>
    <div class="field"><label>Clients déjà existants (même CNI)</label>
      <select id="optDup"><option value="skip">Ignorer (ne rien modifier)</option><option value="update">Mettre à jour avec les données du fichier</option></select>
    </div>
    <div class="field"><label>Gestionnaire par défaut</label><input type="text" id="optGest" value="<?= e(full_name($me)) ?>"><small>Utilisé si la colonne « Gestionnaire » est vide.</small></div>
    <div class="field"><label>Date de création par défaut</label><input type="date" id="optDate" value="<?= date('Y-m-d') ?>"><small>Utilisée si la colonne « Date de création » est vide.</small></div>
  </div>
  <h3 style="margin-top:20px;font-size:14px">Aperçu (10 premières lignes)</h3>
  <div class="table-wrap"><table class="table" id="preview"></table></div>
  <div class="form-actions">
    <button class="btn btn-light" id="btnReset" type="button"><i class="bi bi-arrow-counterclockwise"></i> Changer de fichier</button>
    <button class="btn btn-primary" id="btnImport" type="button"><i class="bi bi-cloud-upload"></i> Lancer l'import</button>
  </div>
</div>

<div class="card" id="step4" hidden>
  <div class="card-head"><h2><i class="bi bi-4-circle"></i> Import en cours</h2></div>
  <div class="progress"><span id="progBar"></span></div>
  <p id="progText" class="hint"></p>
  <div id="importResult"></div>
</div>

<div class="card">
  <div class="card-head"><h2><i class="bi bi-clock-history"></i> Historique des imports</h2></div>
  <?php if (!$history): ?>
    <div class="empty"><i class="bi bi-inbox"></i>Aucun import réalisé.</div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>#</th><th>Fichier</th><?= is_super() ? '<th>Agence</th>' : '' ?><th>Date</th><th>Par</th><th class="text-right">Lignes</th><th class="text-right">Ajoutés</th><th class="text-right">Mis à jour</th><th class="text-right">Ignorés</th><th class="text-right">Erreurs</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): ?>
      <tr>
        <td><?= $h['id'] ?></td>
        <td><i class="bi bi-file-earmark"></i> <?= e($h['filename']) ?> <span class="badge badge-muted"><?= e(strtoupper($h['file_type'])) ?></span></td>
        <?php if (is_super()): ?><td class="small"><?= e(agence_name((int)$h['agence_id'])) ?></td><?php endif; ?>
        <td class="nowrap small"><?= fdate($h['created_at'], true) ?></td>
        <td class="small"><?= e($h['user_name']) ?></td>
        <td class="text-right"><?= $h['total_rows'] ?></td>
        <td class="text-right" style="color:var(--success)"><strong><?= $h['inserted'] ?></strong></td>
        <td class="text-right"><?= $h['updated'] ?></td>
        <td class="text-right"><?= $h['skipped'] ?></td>
        <td class="text-right" style="color:<?= $h['errors'] ? 'var(--danger)' : 'inherit' ?>"><?= $h['errors'] ?></td>
        <td class="text-right">
          <?php if ($h['still'] > 0): ?>
          <form method="post" data-confirm="Annuler l'import #<?= $h['id'] ?> ? Les <?= $h['still'] ?> client(s) ajouté(s) par cet import seront supprimés (les mises à jour ne sont pas annulées)." data-confirm-title="Annuler l'import" data-confirm-ok="Annuler l'import">
            <?= csrf_field() ?><input type="hidden" name="action" value="rollback"><input type="hidden" name="id" value="<?= $h['id'] ?>">
            <button class="btn btn-light btn-sm" title="Annuler cet import"><i class="bi bi-arrow-counterclockwise"></i> Annuler</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>
<script>window.PDFJS_WORKER = <?= json_encode(base_url('assets/vendor/pdf.worker.min.js')) ?>;</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
