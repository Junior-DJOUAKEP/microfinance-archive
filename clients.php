<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
require_login();
require_perm('client.view');

$f = [
    'q'       => trim((string)($_GET['q'] ?? '')),
    'statut'  => $_GET['statut'] ?? '',
    'gest'    => $_GET['gest'] ?? '',
    'annee'   => $_GET['annee'] ?? '',
    'dossier' => $_GET['dossier'] ?? '',
    'sexe'    => $_GET['sexe'] ?? '',
    'cni'     => $_GET['cni'] ?? '',
    // Filtre agence (super admin / administrateur général) — par défaut l'agence du sélecteur
    'agence'  => is_super() ? (string)($_GET['agence'] ?? (scope_agence_id() ?? '')) : '',
];
$sorts = ['recent' => 'c.date_creation DESC, c.id DESC', 'ancien' => 'c.date_creation ASC, c.id ASC', 'nom' => 'c.nom ASC, c.prenom ASC', 'ref' => 'c.reference ASC'];
$sort = array_key_exists($_GET['sort'] ?? '', $sorts) ? $_GET['sort'] : 'recent';

if (is_super()) {
    $agF = (int)$f['agence'];
    [$sw, $sp] = isset(agences_all()[$agF]) ? ['c.agence_id = ?', [$agF]] : ['1=1', []];
} else {
    [$sw, $sp] = scope_where('c.agence_id');
}
$where = [$sw];
$params = $sp;
if ($f['q'] !== '') {
    $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $f['q']) . '%';
    $where[] = "(nom LIKE ? OR prenom LIKE ? OR CONCAT(nom,' ',IFNULL(prenom,'')) LIKE ? OR cni LIKE ? OR telephone LIKE ? OR reference LIKE ? OR email LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like, $like, $like);
}
if (array_key_exists($f['statut'], STATUTS)) { $where[] = 'statut = ?'; $params[] = $f['statut']; }
if ($f['gest'] !== '') { $where[] = 'gestionnaire_nom = ?'; $params[] = $f['gest']; }
if (ctype_digit($f['annee'])) { $where[] = 'YEAR(date_creation) = ?'; $params[] = (int)$f['annee']; }
if (in_array($f['sexe'], ['M', 'F'], true)) { $where[] = 'sexe = ?'; $params[] = $f['sexe']; }
$hasOuv = "EXISTS (SELECT 1 FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'ouverture')";
if ($f['dossier'] === 'complet') { $where[] = $hasOuv; }
if ($f['dossier'] === 'incomplet') { $where[] = "NOT $hasOuv"; }
if ($f['dossier'] === 'credit') { $where[] = "EXISTS (SELECT 1 FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'credit')"; }
if ($f['dossier'] === 'autre') { $where[] = "EXISTS (SELECT 1 FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'autre')"; }
if ($f['cni'] === 'expiree') { $where[] = 'cni_expiration < CURDATE()'; }
if ($f['cni'] === 'bientot') { $where[] = 'cni_expiration BETWEEN CURDATE() AND CURDATE() + INTERVAL ' . CNI_ALERT_DAYS . ' DAY'; }
if ($f['cni'] === 'inconnue') { $where[] = 'cni_expiration IS NULL'; }
$w = 'WHERE ' . implode(' AND ', $where);

$cnt = db()->prepare("SELECT COUNT(*) FROM clients c $w");
$cnt->execute($params);
$pg = paginate((int)$cnt->fetchColumn(), (int)($_GET['page'] ?? 1), 20);
$st = db()->prepare("SELECT c.id, c.agence_id, c.reference, c.nom, c.prenom, c.sexe, c.cni, c.telephone, c.cni_expiration, c.statut, c.date_creation, c.gestionnaire_nom, c.source, " . DOC_COUNTS_SQL . "
                     FROM clients c $w ORDER BY {$sorts[$sort]} LIMIT {$pg['per']} OFFSET {$pg['offset']}");
$st->execute($params);
$rows = $st->fetchAll();

$gs = db()->prepare("SELECT DISTINCT gestionnaire_nom FROM clients c WHERE gestionnaire_nom IS NOT NULL AND $sw ORDER BY gestionnaire_nom");
$gs->execute($sp);
$gestionnaires = $gs->fetchAll(PDO::FETCH_COLUMN);
$showAgence = is_super() && !isset(agences_all()[(int)$f['agence']]);
$years = client_years();
$hasFilters = array_filter($f) !== [];

$pageTitle = 'Gestion clientèle';
$activeNav = 'clients';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Gestion clientèle</h1>
    <p><?= number_format($pg['total'], 0, ',', ' ') ?> client(s)<?= $hasFilters ? ' correspondant aux filtres' : ' enregistré(s)' ?> · <i class="bi bi-building"></i> <?= e(is_super() ? agence_name(isset(agences_all()[(int)$f['agence']]) ? (int)$f['agence'] : null) : scope_label()) ?></p>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <?php if (can('client.import')): ?><a href="<?= e(base_url('import.php')) ?>" class="btn btn-light"><i class="bi bi-box-arrow-in-down"></i> Importer</a><?php endif; ?>
    <a href="<?= e(base_url('export.php')) ?>" class="btn btn-light"><i class="bi bi-box-arrow-up"></i> Exporter</a>
    <a href="<?= e(base_url('client_create.php')) ?>" class="btn btn-primary"><i class="bi bi-person-plus"></i> Nouveau client</a>
  </div>
</div>

<div class="card">
  <form class="filters" method="get">
    <div class="field grow"><label>Rechercher</label><input type="text" name="q" value="<?= e($f['q']) ?>" placeholder="Nom, CNI, téléphone, référence, email…"></div>
    <?php if (is_super()): ?>
    <div class="field"><label>Agence</label>
      <select name="agence"><option value="">Toutes les agences</option><?php foreach (agences_all() as $ag): ?><option value="<?= (int)$ag['id'] ?>" <?= $f['agence'] === (string)$ag['id'] ? 'selected' : '' ?>><?= e($ag['nom']) ?> (<?= e($ag['ville']) ?>)</option><?php endforeach; ?></select>
    </div>
    <?php endif; ?>
    <div class="field"><label>Statut</label>
      <select name="statut"><option value="">Tous</option><?php foreach (STATUTS as $k => $l): ?><option value="<?= $k ?>" <?= $f['statut'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    </div>
    <div class="field"><label>Gestionnaire</label>
      <select name="gest"><option value="">Tous</option><?php foreach ($gestionnaires as $g): ?><option <?= $f['gest'] === $g ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?></select>
    </div>
    <div class="field"><label>Année</label>
      <select name="annee"><option value="">Toutes</option><?php foreach ($years as $y): ?><option <?= $f['annee'] == $y ? 'selected' : '' ?>><?= $y ?></option><?php endforeach; ?></select>
    </div>
    <div class="field"><label>Dossier</label>
      <select name="dossier"><option value="">Tous</option><option value="complet" <?= $f['dossier'] === 'complet' ? 'selected' : '' ?>>Ouverture archivée</option><option value="incomplet" <?= $f['dossier'] === 'incomplet' ? 'selected' : '' ?>>Pièces manquantes (sans ouverture)</option><option value="credit" <?= $f['dossier'] === 'credit' ? 'selected' : '' ?>>Avec dossier(s) de crédit</option><option value="autre" <?= $f['dossier'] === 'autre' ? 'selected' : '' ?>>Avec autres documents</option></select>
    </div>
    <div class="field"><label>CNI</label>
      <select name="cni"><option value="">Toutes</option><option value="expiree" <?= $f['cni'] === 'expiree' ? 'selected' : '' ?>>Expirées</option><option value="bientot" <?= $f['cni'] === 'bientot' ? 'selected' : '' ?>>Expirent sous <?= CNI_ALERT_DAYS ?> jours</option><option value="inconnue" <?= $f['cni'] === 'inconnue' ? 'selected' : '' ?>>Expiration non renseignée</option></select>
    </div>
    <div class="field"><label>Trier par</label>
      <select name="sort"><option value="recent" <?= $sort === 'recent' ? 'selected' : '' ?>>Plus récents</option><option value="ancien" <?= $sort === 'ancien' ? 'selected' : '' ?>>Plus anciens</option><option value="nom" <?= $sort === 'nom' ? 'selected' : '' ?>>Nom (A-Z)</option><option value="ref" <?= $sort === 'ref' ? 'selected' : '' ?>>Référence</option></select>
    </div>
    <button class="btn btn-primary"><i class="bi bi-funnel"></i> Filtrer</button>
    <?php if ($hasFilters): ?><a class="btn btn-light" href="<?= e(base_url('clients.php')) ?>">Réinitialiser</a><?php endif; ?>
  </form>

  <?php if (!$rows): ?>
    <div class="empty"><i class="bi bi-people"></i><?= $hasFilters ? 'Aucun client ne correspond aux filtres.' : 'Aucun client enregistré pour le moment.' ?>
      <div style="margin-top:12px"><a class="btn btn-primary" href="<?= e(base_url('client_create.php')) ?>"><i class="bi bi-person-plus"></i> Créer le premier client</a></div>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Référence</th><th>Client</th><th>CNI</th><th>Téléphone</th><th>Statut</th><th>Documents</th><?= $showAgence ? '<th>Agence</th>' : '' ?><th>Créé le</th><th>Gestionnaire</th><th class="text-right">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="mono nowrap"><?= e($r['reference']) ?></td>
          <td>
            <div class="person">
              <span class="avatar sm" style="background:<?= $r['sexe'] === 'F' ? '#db2777' : 'var(--primary)' ?>"><?= e(initials($r)) ?></span>
              <div><strong><?= e(full_name($r)) ?></strong><?= $r['source'] === 'import' ? '<span class="small muted">Importé</span>' : '' ?><?= !(int)$r['nb_ouv'] ? '<span class="badge badge-danger" style="margin-top:2px"><i class="bi bi-exclamation-octagon"></i> Pièces manquantes</span>' : '' ?></div>
            </div>
          </td>
          <td class="mono"><?= e($r['cni'] ?: '—') ?><?php $cs = cni_status($r['cni_expiration']); if ($cs && $cs[2] !== 'valide'): ?><br><span class="badge <?= $cs[1] ?>" title="<?= e($cs[0]) ?>"><?= $cs[2] === 'expiree' ? 'Expirée' : 'Expire bientôt' ?></span><?php endif; ?></td>
          <td class="nowrap"><?= e($r['telephone'] ?: '—') ?></td>
          <td><?= statut_badge($r['statut']) ?></td>
          <td class="nowrap"><?= docs_badge((int)$r['nb_ouv'], (int)$r['nb_cred'], (int)$r['nb_autre']) ?></td>
          <?php if ($showAgence): ?><td class="small"><?= e(agence_name((int)$r['agence_id'])) ?></td><?php endif; ?>
          <td class="nowrap"><?= fdate($r['date_creation']) ?></td>
          <td><?= e($r['gestionnaire_nom'] ?: '—') ?></td>
          <td>
            <div class="actions">
              <a href="<?= e(base_url('client_view.php?id=' . $r['id'])) ?>" class="btn btn-light btn-sm btn-icon" title="Consulter"><i class="bi bi-eye"></i></a>
              <?php if (can('client.edit')): ?><a href="<?= e(base_url('client_edit.php?id=' . $r['id'])) ?>" class="btn btn-light btn-sm btn-icon" title="Modifier"><i class="bi bi-pencil"></i></a><?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?= pagination_links($pg) ?>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
