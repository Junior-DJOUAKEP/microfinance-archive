<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
require_login();
require_perm('client.view');

$c = find_client_scoped((int)($_GET['id'] ?? 0));
if (!$c) {
    flash('error', 'Client introuvable.');
    redirect('clients.php');
}
log_action('CLIENT_VIEW', 'Consultation du profil ' . $c['reference'] . ' — ' . full_name($c));

$age = $c['date_naissance'] ? (new DateTime($c['date_naissance']))->diff(new DateTime())->y : null;
$updatedBy = null;
if ($c['updated_by']) {
    $st = db()->prepare('SELECT nom, prenom FROM users WHERE id = ?');
    $st->execute([$c['updated_by']]);
    $updatedBy = $st->fetch();
}
$docs = client_documents((int)$c['id']);
$nbOuv = count($docs['ouverture']);
$nbCred = count($docs['credit']);
$nbAutre = count($docs['autre']);
$cniSt = cni_status($c['cni_expiration'] ?? null);
$history = client_history((int)$c['id']);
$canDocEdit = can('docs.edit');
$missing = array_filter([
    'Sexe' => $c['sexe'], 'Date de naissance' => $c['date_naissance'], 'Lieu de naissance' => $c['lieu_naissance'],
    'Nationalité' => $c['nationalite'], 'Langue' => $c['langue'], 'CNI' => $c['cni'], 'Téléphone' => $c['telephone'],
    'Résidence' => $c['residence'], 'Situation matrimoniale' => $c['situation_matrimoniale'],
], fn($v) => $v === null || $v === '');

$pageTitle = full_name($c);
$activeNav = 'clients';
require __DIR__ . '/includes/header.php';
?>
<div class="print-header">
  <img src="<?= e(base_url('assets/img/logo.png')) ?>" alt="">
  <div><strong style="font-size:20px"><?= e(APP_NAME) ?></strong><br>Fiche client — imprimée le <?= date('d/m/Y à H:i') ?></div>
</div>

<div class="page-head no-print">
  <a href="<?= e(base_url('clients.php')) ?>" class="btn btn-light"><i class="bi bi-arrow-left"></i> Liste des clients</a>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <button onclick="window.print()" class="btn btn-light"><i class="bi bi-printer"></i> Imprimer la fiche</button>
    <?php if (can('client.edit')): ?>
      <a href="<?= e(base_url('client_edit.php?id=' . $c['id'])) ?>" class="btn btn-primary"><i class="bi bi-pencil"></i> Modifier</a>
    <?php endif; ?>
    <?php if (can('client.delete')): ?>
      <form method="post" action="<?= e(base_url('client_delete.php')) ?>" data-confirm="Supprimer définitivement le client <?= e(full_name($c)) ?> et ses documents ? Cette action est irréversible." data-confirm-title="Supprimer le client" data-confirm-ok="Supprimer">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
        <button class="btn btn-danger"><i class="bi bi-trash"></i> Supprimer</button>
      </form>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="profile-head">
    <span class="avatar" style="background:<?= $c['sexe'] === 'F' ? '#db2777' : 'var(--primary)' ?>"><?= e(initials($c)) ?></span>
    <div style="flex:1">
      <h1><?= e(full_name($c)) ?></h1>
      <div class="muted">
        <span class="mono"><?= e($c['reference']) ?></span> ·
        Client depuis le <?= fdate($c['date_creation']) ?> ·
        <i class="bi bi-building"></i> <?= e(agence_name((int)$c['agence_id'])) ?>
        <?= $c['source'] === 'import' ? ' · <span class="badge badge-info"><i class="bi bi-box-arrow-in-down"></i> Importé</span>' : '' ?>
      </div>
    </div>
    <div class="text-right">
      <?= statut_badge($c['statut']) ?>
      <div style="margin-top:6px"><span class="badge <?= $nbOuv ? 'badge-success' : 'badge-danger' ?>"><i class="bi <?= $nbOuv ? 'bi-folder2' : 'bi-exclamation-octagon' ?>"></i> <?= $nbOuv ? 'Dossier d\'ouverture archivé' : 'Pièces manquantes : ouverture de compte' ?></span></div>
      <?php if ($cniSt && $cniSt[2] !== 'valide'): ?><div style="margin-top:6px"><span class="badge <?= $cniSt[1] ?>"><i class="bi bi-person-vcard"></i> <?= e($cniSt[0]) ?></span></div><?php endif; ?>
      <div style="margin-top:6px"><span class="badge badge-info"><i class="bi bi-cash-coin"></i> <?= $nbCred ?> dossier(s) de crédit</span></div>
      <div style="margin-top:6px"><span class="badge badge-primary"><i class="bi bi-paperclip"></i> <?= $nbAutre ?> autre(s) document(s)</span></div>
    </div>
  </div>
</div>

<?php if (!$nbOuv): ?>
  <div class="alert alert-error no-print"><i class="bi bi-exclamation-octagon"></i> Dossier incomplet : aucun document d'ouverture de compte n'est archivé pour ce client.<?= can('docs.add') ? ' Ajoutez-le dans « Ajouter des documents » ci-dessous.' : '' ?></div>
<?php endif; ?>
<?php if ($cniSt && $cniSt[2] === 'expiree'): ?>
  <div class="alert alert-error no-print"><i class="bi bi-person-vcard"></i> <?= e($cniSt[0]) ?> : demandez au client sa nouvelle pièce d'identité et mettez la fiche à jour.</div>
<?php elseif ($cniSt && $cniSt[2] === 'bientot'): ?>
  <div class="alert alert-warning no-print"><i class="bi bi-person-vcard"></i> <?= e($cniSt[0]) ?>.</div>
<?php endif; ?>
<?php if ($missing): ?>
  <div class="alert alert-warning no-print"><i class="bi bi-exclamation-triangle"></i> Informations manquantes : <?= e(implode(', ', array_keys($missing))) ?>.</div>
<?php endif; ?>

<div class="grid grid-2-1">
  <div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-person-vcard"></i> Informations personnelles</h2></div>
      <dl class="dl">
        <div><dt>Nom</dt><dd><?= e($c['nom']) ?></dd></div>
        <div><dt>Prénom</dt><dd><?= e($c['prenom'] ?: '—') ?></dd></div>
        <div><dt>Sexe</dt><dd><?= $c['sexe'] === 'M' ? 'Masculin' : ($c['sexe'] === 'F' ? 'Féminin' : '—') ?></dd></div>
        <div><dt>Situation matrimoniale</dt><dd><?= e($c['situation_matrimoniale'] ?: '—') ?></dd></div>
        <div><dt>Date de naissance</dt><dd><?= fdate($c['date_naissance']) ?><?= $age !== null ? " <span class='muted'>($age ans)</span>" : '' ?></dd></div>
        <div><dt>Lieu de naissance</dt><dd><?= e($c['lieu_naissance'] ?: '—') ?></dd></div>
        <div><dt>Nationalité</dt><dd><?= e($c['nationalite'] ?: '—') ?></dd></div>
        <div><dt>Langue</dt><dd><?= e($c['langue'] ?: '—') ?></dd></div>
      </dl>
    </div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-telephone"></i> Pièce d'identité &amp; contact</h2></div>
      <dl class="dl">
        <div><dt>Numéro de CNI</dt><dd class="mono"><?= e($c['cni'] ?: '—') ?></dd></div>
        <div><dt>Expiration de la CNI</dt><dd><?= $cniSt ? fdate($c['cni_expiration']) . ' <span class="badge ' . $cniSt[1] . '">' . ['expiree' => 'Expirée', 'bientot' => 'Bientôt', 'valide' => 'Valide'][$cniSt[2]] . '</span>' : '<span class="muted">Non renseignée</span>' ?></dd></div>
        <div><dt>Téléphone</dt><dd><?= $c['telephone'] ? '<a href="tel:' . e(preg_replace('/\s/', '', $c['telephone'])) . '">' . e($c['telephone']) . '</a>' : '—' ?></dd></div>
        <div><dt>Email</dt><dd><?= $c['email'] ? '<a href="mailto:' . e($c['email']) . '">' . e($c['email']) . '</a>' : '—' ?></dd></div>
        <div><dt>Lieu de résidence</dt><dd><?= e($c['residence'] ?: '—') ?></dd></div>
      </dl>
    </div>
    <?php if (!empty($c['notes']) && can('client.edit')): ?>
    <div class="card"><div class="card-head"><h2><i class="bi bi-sticky"></i> Notes internes</h2></div><p style="white-space:pre-line;margin:0"><?= e($c['notes']) ?></p></div>
    <?php endif; ?>
  </div>
  <div>
    <div class="card">
      <div class="card-head"><h2><i class="bi bi-gear"></i> Gestion du compte</h2></div>
      <dl class="dl" style="grid-template-columns:1fr">
        <div><dt>Date de création du compte</dt><dd><?= fdate($c['date_creation']) ?></dd></div>
        <div><dt>Agence</dt><dd><?= e(agence_name((int)$c['agence_id'])) ?></dd></div>
        <div><dt>Gestionnaire actuel</dt><dd><?= e($c['gestionnaire_nom'] ?: '—') ?></dd></div>
        <div><dt>Créé par</dt><dd><?= e($c['created_by_nom'] ?: '—') ?></dd></div>
        <div><dt>Enregistré dans le système le</dt><dd><?= fdate($c['created_at'], true) ?></dd></div>
        <?php if ($c['updated_at']): ?>
        <div><dt>Dernière modification</dt><dd><?= fdate($c['updated_at'], true) ?><?= $updatedBy ? ' par ' . e(full_name($updatedBy)) : '' ?></dd></div>
        <?php endif; ?>
      </dl>
    </div>
  </div>
</div>
<div class="card" id="documents">
  <div class="card-head">
    <h2><i class="bi bi-archive"></i> Archive des documents scannés</h2>
    <span class="small muted"><?= $nbOuv + $nbCred + $nbAutre ?> document(s) · <?= human_size(array_sum(array_map(fn($d) => (int)$d['taille'], array_merge(...array_values($docs))))) ?></span>
  </div>
  <div class="grid grid-3 doc-cols">
    <?php foreach (DOC_CATEGORIES as $cat => $lbl): ?>
    <div>
      <h3 style="font-size:14px;display:flex;gap:8px;align-items:center"><i class="bi <?= DOC_CATEGORY_ICONS[$cat] ?>" style="color:var(--primary)"></i> <?= e($lbl) ?> <span class="badge badge-muted"><?= count($docs[$cat]) ?></span></h3>
      <?php if (!$docs[$cat]): ?>
        <div class="doc-item missing"><i class="bi bi-file-earmark"></i><div class="doc-meta"><span class="muted">Aucun document</span></div></div>
      <?php endif; ?>
      <?php foreach ($docs[$cat] as $d): $exists = is_file(DOCS_PATH . '/' . $d['fichier']); [$dIcon, $dColor, $dType] = doc_icon($d['mime']); $isImg = str_starts_with($d['mime'], 'image/'); $canView = doc_viewable($d['mime']); ?>
        <div class="doc-item <?= $exists ? '' : 'missing' ?>">
          <?php if ($isImg && $exists): ?>
            <a href="<?= e(base_url('download.php?doc=' . $d['id'])) ?>" target="_blank" class="doc-thumb"><img src="<?= e(base_url('download.php?doc=' . $d['id'] . '&thumb=1')) ?>" alt="" loading="lazy"></a>
          <?php else: ?>
            <i class="bi <?= $dIcon ?>" style="color:<?= $dColor ?>"></i>
          <?php endif; ?>
          <div class="doc-meta">
            <strong><?= e($d['libelle'] ?: $lbl) ?></strong>
            <div class="small muted"><span class="badge badge-muted"><?= $dType ?></span> <?= fdate($d['created_at'], true) ?> · <?= e($d['uploaded_by_nom'] ?: '—') ?> · <?= $exists ? human_size((int)$d['taille']) : 'fichier introuvable' ?></div>
            <div class="small muted" style="word-break:break-all"><?= e($d['nom_original']) ?></div>
          </div>
          <?php if ($exists): ?>
            <?php if ($canView): ?><a class="btn btn-light btn-sm btn-icon no-print" title="Ouvrir" target="_blank" href="<?= e(base_url('download.php?doc=' . $d['id'])) ?>"><i class="bi bi-eye"></i></a><?php endif; ?>
            <a class="btn btn-light btn-sm btn-icon no-print" title="Télécharger" href="<?= e(base_url('download.php?doc=' . $d['id'] . '&dl=1')) ?>"><i class="bi bi-download"></i></a>
          <?php endif; ?>
          <?php if ($canDocEdit): ?>
            <button type="button" class="btn btn-light btn-sm btn-icon no-print" title="Reclasser / renommer" data-doc-edit="<?= (int)$d['id'] ?>" data-cat="<?= e($d['categorie']) ?>" data-lib="<?= e($d['libelle'] ?: $lbl) ?>" data-file="<?= e($d['nom_original']) ?>"><i class="bi bi-pencil"></i></button>
          <?php endif; ?>
          <?php if (can('docs.delete')): ?>
            <form method="post" action="<?= e(base_url('client_docs.php')) ?>" class="no-print" data-confirm="Supprimer définitivement ce document ?" data-confirm-ok="Supprimer">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="doc_id" value="<?= (int)$d['id'] ?>">
              <button class="btn btn-danger btn-sm btn-icon" title="Supprimer"><i class="bi bi-trash"></i></button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="grid grid-2 no-print">
  <?php if (can('docs.add')): ?>
  <form method="post" action="<?= e(base_url('client_docs.php')) ?>" enctype="multipart/form-data" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="add"><input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
    <div class="card-head"><h2><i class="bi bi-file-earmark-plus"></i> Ajouter des documents</h2></div>
    <div class="form-grid">
      <div class="field"><label>Type de document <span class="req">*</span></label>
        <select name="categorie" required><option value="">— Choisir —</option><?php foreach (DOC_CATEGORIES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
      </div>
      <div class="field"><label>Libellé</label><input type="text" name="libelle" maxlength="150" placeholder="ex. Prêt 2 000 000 FCFA — <?= date('m/Y') ?>"></div>
      <div class="field full">
        <div class="dropzone" data-max="<?= MAX_PDF_SIZE ?>" data-accept="docs">
          <input type="file" name="fichiers[]" accept="<?= DOC_ACCEPT ?>" multiple required>
          <i class="bi bi-cloud-arrow-up"></i><div class="dz-name">Cliquez ou glissez un ou plusieurs fichiers (PDF, Word, Excel, photos…)</div><small><?= e(DOC_FORMATS_LABEL) ?></small>
        </div>
      </div>
    </div>
    <?php if ((int)$c['gestionnaire_id'] !== (int)current_user()['id']): ?>
      <p class="hint"><i class="bi bi-person-check"></i> En ajoutant des documents, vous deviendrez le gestionnaire de ce client (actuellement : <?= e($c['gestionnaire_nom'] ?: '—') ?>).</p>
    <?php endif; ?>
    <div class="form-actions"><button class="btn btn-primary"><i class="bi bi-upload"></i> Archiver</button></div>
  </form>
  <?php endif; ?>
  <?php if (can('client.transfer')): $others = array_filter(agences_active(), fn($a) => (int)$a['id'] !== (int)$c['agence_id']); ?>
  <form method="post" action="<?= e(base_url('client_docs.php')) ?>" class="card" data-confirm="Transférer ce client (et tous ses documents) vers l'agence sélectionnée ?" data-confirm-ok="Transférer">
    <?= csrf_field() ?><input type="hidden" name="action" value="transfer"><input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>">
    <div class="card-head"><h2><i class="bi bi-arrow-left-right"></i> Transférer vers une autre agence</h2></div>
    <p class="muted small">Agence actuelle : <strong><?= e(agence_name((int)$c['agence_id'])) ?></strong>. Le client et toutes ses archives seront visibles uniquement par la nouvelle agence.</p>
    <div class="field"><select name="agence_id" required><option value="">— Agence de destination —</option><?php foreach ($others as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['nom']) ?> (<?= e($a['ville']) ?>)</option><?php endforeach; ?></select></div>
    <div class="form-actions"><button class="btn btn-outline"><i class="bi bi-arrow-left-right"></i> Transférer</button></div>
  </form>
  <?php endif; ?>
</div>
<div class="card" id="historique">
  <div class="card-head">
    <h2><i class="bi bi-clock-history"></i> Historique des modifications</h2>
    <span class="small muted"><?= count($history) ?> événement(s)</span>
  </div>
  <?php if (!$history): ?>
    <p class="muted" style="margin:0">Aucune modification enregistrée depuis la mise en place de l'historique.</p>
  <?php else: ?>
  <div class="table-wrap"><table class="table hist-table">
    <thead><tr><th>Date</th><th>Par</th><th>Événement</th><th>Champ</th><th>Avant</th><th>Après</th></tr></thead>
    <tbody>
    <?php foreach ($history as $h): [$hLbl, $hIcon] = HISTORY_ACTIONS[$h['action']] ?? [$h['action'], 'bi-dot']; $isField = $h['action'] === 'update'; ?>
      <tr>
        <td class="nowrap small"><?= fdate($h['created_at'], true) ?></td>
        <td class="small"><?= e($h['user_nom'] ?: '—') ?></td>
        <td class="nowrap"><i class="bi <?= $hIcon ?>" style="color:var(--primary)"></i> <?= e($hLbl) ?></td>
        <td class="small"><?= $isField || $h['action'] === 'transfer' ? e(HISTORY_FIELDS[$h['champ']] ?? (string)$h['champ']) : ($h['action'] === 'doc_rename' ? 'Libellé' : ($h['action'] === 'doc_reclass' ? 'Catégorie' : '—')) ?></td>
        <td class="hist-old"><?= e($isField || $h['action'] === 'transfer' ? history_value($h['champ'], $h['ancienne']) : ($h['ancienne'] ?? '—')) ?></td>
        <td class="hist-new"><?= e($isField || $h['action'] === 'transfer' ? history_value($h['champ'], $h['nouvelle']) : ($h['nouvelle'] ?? '—')) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</div>

<?php if ($canDocEdit): ?>
<div class="modal" id="docEditModal" hidden>
  <form method="post" action="<?= e(base_url('client_docs.php')) ?>" class="modal-box">
    <?= csrf_field() ?><input type="hidden" name="action" value="docmeta"><input type="hidden" name="client_id" value="<?= (int)$c['id'] ?>"><input type="hidden" name="doc_id" value="">
    <h3><i class="bi bi-folder-symlink" style="color:var(--primary)"></i> Reclasser / renommer le document</h3>
    <p class="small muted" data-file style="word-break:break-all"></p>
    <div class="field" style="margin-bottom:12px"><label>Catégorie</label>
      <select name="categorie" required><?php foreach (DOC_CATEGORIES as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
    </div>
    <div class="field"><label>Libellé</label><input type="text" name="libelle" maxlength="150"><small>Laissez vide pour utiliser le nom de la catégorie.</small></div>
    <div class="modal-actions"><button type="button" class="btn btn-light" data-close>Annuler</button><button class="btn btn-primary"><i class="bi bi-check2-circle"></i> Enregistrer</button></div>
  </form>
</div>
<script>
(() => {
  const m = document.getElementById('docEditModal'), f = m.querySelector('form');
  document.querySelectorAll('[data-doc-edit]').forEach(b => b.addEventListener('click', () => {
    f.doc_id.value = b.dataset.docEdit; f.categorie.value = b.dataset.cat; f.libelle.value = b.dataset.lib;
    m.querySelector('[data-file]').textContent = 'Fichier : ' + b.dataset.file;
    m.hidden = false; f.libelle.focus();
  }));
  m.querySelector('[data-close]').addEventListener('click', () => m.hidden = true);
  m.addEventListener('click', e => { if (e.target === m) m.hidden = true; });
  document.addEventListener('keydown', e => { if (e.key === 'Escape') m.hidden = true; });
})();
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
