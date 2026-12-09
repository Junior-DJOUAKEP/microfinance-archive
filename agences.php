<?php
/** Gestion des agences (super administrateur uniquement). */
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
require_perm('agences.manage');

$edit = null;
if (!empty($_GET['edit'])) {
    $edit = agences_all()[(int)$_GET['edit']] ?? null;
}
$errors = [];
$d = ['nom' => $edit['nom'] ?? 'AGENCE DE ', 'region' => $edit['region'] ?? '', 'ville' => $edit['ville'] ?? '', 'code' => $edit['code'] ?? '', 'adresse' => $edit['adresse'] ?? '', 'telephone' => $edit['telephone'] ?? ''];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';
    $target = agences_all()[(int)($_POST['id'] ?? 0)] ?? null;

    if ($action === 'save') {
        $d = [
            'nom'       => mb_strtoupper(trim(preg_replace('/\s+/', ' ', $_POST['nom'] ?? ''))),
            'region'    => (string)($_POST['region'] ?? ''),
            'ville'     => mb_convert_case(mb_strtolower(trim($_POST['ville'] ?? '')), MB_CASE_TITLE),
            'code'      => strtoupper(preg_replace('/[^A-Za-z0-9_-]/', '', $_POST['code'] ?? '')),
            'adresse'   => trim($_POST['adresse'] ?? ''),
            'telephone' => preg_replace('/[^\d+ ]/', '', $_POST['telephone'] ?? ''),
        ];
        if (mb_strlen($d['nom']) < 3 || $d['nom'] === 'AGENCE DE') {
            $errors[] = "Le nom de l'agence est obligatoire (ex. AGENCE DE KRIBI).";
        }
        if (!array_key_exists($d['region'], REGIONS)) {
            $errors[] = 'Choisissez la région de l\'agence.';
        }
        // Ville connue : orthographe officielle (Yaounde -> Yaoundé)
        foreach (REGIONS[$d['region']] ?? [] as $vc) {
            if (region_of_city($d['ville']) === $d['region'] && strtolower(normalize_txt($vc)) === strtolower(normalize_txt($d['ville']))) {
                $d['ville'] = $vc;
            }
        }
        if ($d['ville'] === '') {
            $errors[] = 'La ville / zone est obligatoire.';
        }
        $st = db()->prepare('SELECT id FROM agences WHERE (nom = ? OR (code IS NOT NULL AND code = ?)) AND id <> ?');
        $st->execute([$d['nom'], $d['code'] ?: '#', $target['id'] ?? 0]);
        if ($st->fetch()) {
            $errors[] = 'Une agence porte déjà ce nom ou ce code.';
        }
        if (!$errors) {
            if ($target) {
                db()->prepare('UPDATE agences SET nom=?, region=?, ville=?, code=?, adresse=?, telephone=? WHERE id=?')
                    ->execute([$d['nom'], $d['region'], $d['ville'], $d['code'] ?: null, $d['adresse'] ?: null, $d['telephone'] ?: null, $target['id']]);
                log_action('AGENCE_UPDATE', 'Agence modifiée : ' . $d['nom'] . ' (' . $d['ville'] . ', ' . $d['region'] . ')');
                flash('success', 'Agence « ' . $d['nom'] . ' » mise à jour.');
            } else {
                db()->prepare('INSERT INTO agences (nom, region, ville, code, adresse, telephone) VALUES (?,?,?,?,?,?)')
                    ->execute([$d['nom'], $d['region'], $d['ville'], $d['code'] ?: null, $d['adresse'] ?: null, $d['telephone'] ?: null]);
                log_action('AGENCE_CREATE', 'Agence créée : ' . $d['nom'] . ' (' . $d['ville'] . ', ' . $d['region'] . ')');
                flash('success', 'Agence « ' . $d['nom'] . ' » créée. Créez maintenant son chef d\'agence dans « Utilisateurs ».');
            }
            redirect('agences.php');
        }
        $edit = $target;
    }

    if ($action === 'toggle' && $target) {
        db()->prepare('UPDATE agences SET is_active = 1 - is_active WHERE id = ?')->execute([$target['id']]);
        log_action($target['is_active'] ? 'AGENCE_DISABLE' : 'AGENCE_ENABLE', 'Agence ' . ($target['is_active'] ? 'désactivée' : 'réactivée') . ' : ' . $target['nom']);
        flash('success', 'Agence « ' . $target['nom'] . ' » ' . ($target['is_active'] ? 'désactivée : ses utilisateurs ne peuvent plus se connecter.' : 'réactivée.'));
        redirect('agences.php');
    }

    if ($action === 'delete' && $target) {
        $st = db()->prepare('SELECT (SELECT COUNT(*) FROM clients WHERE agence_id = ?) + (SELECT COUNT(*) FROM users WHERE agence_id = ?)');
        $st->execute([$target['id'], $target['id']]);
        if ((int)$st->fetchColumn() > 0) {
            flash('error', 'Impossible de supprimer « ' . $target['nom'] . ' » : elle contient encore des clients ou des utilisateurs. Transférez-les ou désactivez l\'agence.');
        } else {
            db()->prepare('DELETE FROM agences WHERE id = ?')->execute([$target['id']]);
            if ((int)($_SESSION['agence_id'] ?? 0) === (int)$target['id']) {
                $_SESSION['agence_id'] = 0;
            }
            log_action('AGENCE_DELETE', 'Agence supprimée : ' . $target['nom']);
            flash('success', 'Agence « ' . $target['nom'] . ' » supprimée.');
        }
        redirect('agences.php');
    }
}

$rows = cache_remember('agences:list', function () {
    $rows = db()->query('SELECT * FROM agences ORDER BY region IS NULL, region, ville, nom')->fetchAll();
    $agg = function (string $sql) {
        $out = [];
        foreach (db()->query($sql) as $r) {
            $out[(int)$r['agence_id']] = $r;
        }
        return $out;
    };
    $u = $agg("SELECT agence_id, COUNT(*) nb_users, SUM(role = 'admin') nb_admins FROM users WHERE agence_id IS NOT NULL GROUP BY agence_id");
    $c = $agg("SELECT agence_id, COUNT(*) nb_clients, SUM(date_creation >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) nb_mois FROM clients GROUP BY agence_id");
    $d = $agg('SELECT c.agence_id, COUNT(*) nb_docs FROM client_documents d JOIN clients c ON c.id = d.client_id GROUP BY c.agence_id');
    foreach ($rows as &$a) {
        $id = (int)$a['id'];
        $a += ['nb_users' => (int)($u[$id]['nb_users'] ?? 0), 'nb_admins' => (int)($u[$id]['nb_admins'] ?? 0), 'nb_clients' => (int)($c[$id]['nb_clients'] ?? 0),
               'nb_mois' => (int)($c[$id]['nb_mois'] ?? 0), 'nb_docs' => (int)($d[$id]['nb_docs'] ?? 0)];
    }
    return $rows;
});
$regionsUsed = array_values(array_unique(array_filter(array_column($rows, 'region'))));
$sansRegion = count(array_filter($rows, fn($a) => empty($a['region'])));
$villes = array_values(array_unique(array_column($rows, 'ville')));

$pageTitle = 'Agences';
$activeNav = 'agences';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-buildings"></i> Agences</h1><p><?= count($rows) ?> agence(s) dans <?= count($villes) ?> ville(s) et <?= count($regionsUsed) ?> région(s). Chaque agence ne voit que ses propres clients, utilisateurs et documents.</p></div>
</div>

<?php if ($sansRegion): ?>
  <div class="alert alert-warning"><i class="bi bi-geo-alt"></i> <?= $sansRegion ?> agence(s) sans région : cliquez sur <i class="bi bi-pencil"></i> pour choisir leur région (nécessaire pour les statistiques par région).</div>
<?php endif; ?>
<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-list-ul"></i> Liste des agences</h2></div>
    <?php if (!$rows): ?>
      <div class="empty"><i class="bi bi-buildings"></i>Aucune agence. Créez la première agence avec le formulaire.</div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Agence</th><th>Région</th><th>Ville / zone</th><th class="text-right">Utilisateurs</th><th class="text-right">Clients</th><th class="text-right">Ce mois</th><th class="text-right">Documents</th><th>Statut</th><th class="text-right">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $a): ?>
        <tr>
          <td><strong><?= e($a['nom']) ?></strong><?= $a['code'] ? '<br><span class="small mono muted">' . e($a['code']) . '</span>' : '' ?>
            <?= !$a['nb_admins'] ? '<br><span class="badge badge-warning">Sans chef d\'agence</span>' : '' ?></td>
          <td><?= $a['region'] ? e($a['region']) : '<span class="badge badge-warning">À renseigner</span>' ?></td>
          <td><?= e($a['ville']) ?><?= $a['telephone'] ? '<br><span class="small muted">' . e($a['telephone']) . '</span>' : '' ?></td>
          <td class="text-right"><a href="<?= e(base_url('users.php?agence=' . $a['id'])) ?>"><?= (int)$a['nb_users'] ?></a></td>
          <td class="text-right"><strong><?= (int)$a['nb_clients'] ?></strong></td>
          <td class="text-right"><?= (int)$a['nb_mois'] ?></td>
          <td class="text-right"><?= (int)$a['nb_docs'] ?></td>
          <td><?= $a['is_active'] ? '<span class="badge badge-success">Active</span>' : '<span class="badge badge-muted">Désactivée</span>' ?></td>
          <td><div class="actions">
            <a class="btn btn-light btn-sm btn-icon" title="Modifier" href="?edit=<?= $a['id'] ?>"><i class="bi bi-pencil"></i></a>
            <form method="post" data-confirm="<?= $a['is_active'] ? 'Désactiver' : 'Réactiver' ?> l'agence <?= e($a['nom']) ?> ?<?= $a['is_active'] ? ' Ses utilisateurs ne pourront plus se connecter.' : '' ?>">
              <?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $a['id'] ?>">
              <button class="btn btn-light btn-sm btn-icon" title="<?= $a['is_active'] ? 'Désactiver' : 'Réactiver' ?>"><i class="bi <?= $a['is_active'] ? 'bi-pause-circle' : 'bi-play-circle' ?>"></i></button>
            </form>
            <form method="post" data-confirm="Supprimer définitivement l'agence <?= e($a['nom']) ?> ? (possible uniquement si elle n'a ni client ni utilisateur)" data-confirm-title="Supprimer l'agence" data-confirm-ok="Supprimer">
              <?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $a['id'] ?>">
              <button class="btn btn-danger btn-sm btn-icon" title="Supprimer"><i class="bi bi-trash"></i></button>
            </form>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php endif; ?>
  </div>

  <form method="post" class="card">
    <?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
    <div class="card-head"><h2><i class="bi <?= $edit ? 'bi-pencil-square' : 'bi-plus-circle' ?>"></i> <?= $edit ? 'Modifier l\'agence' : 'Nouvelle agence' ?></h2></div>
    <?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
    <div class="field" style="margin-bottom:12px"><label>Nom de l'agence <span class="req">*</span></label><input type="text" name="nom" value="<?= e($d['nom']) ?>" maxlength="120" required style="text-transform:uppercase"></div>
    <div class="field" style="margin-bottom:12px"><label>Région <span class="req">*</span></label>
      <select name="region" id="fRegion" required>
        <option value="">— Choisir la région —</option>
        <?php foreach (array_keys(REGIONS) as $r): ?><option <?= $d['region'] === $r ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field" style="margin-bottom:12px"><label>Ville / zone <span class="req">*</span></label>
      <input type="text" name="ville" id="fVille" value="<?= e($d['ville']) ?>" maxlength="80" list="villes" required placeholder="Choisissez d'abord la région" autocomplete="off">
      <datalist id="villes"></datalist>
      <small>Choisissez une ville de la liste ou saisissez une autre localité.</small>
    </div>
    <div class="field" style="margin-bottom:12px"><label>Code agence</label><input type="text" name="code" value="<?= e($d['code']) ?>" maxlength="20" placeholder="ex. KRB" style="text-transform:uppercase"></div>
    <div class="field" style="margin-bottom:12px"><label>Adresse</label><input type="text" name="adresse" value="<?= e($d['adresse']) ?>" maxlength="200"></div>
    <div class="field"><label>Téléphone</label><input type="tel" name="telephone" value="<?= e($d['telephone']) ?>" maxlength="30"></div>
    <div class="form-actions">
      <?php if ($edit): ?><a href="<?= e(base_url('agences.php')) ?>" class="btn btn-light">Annuler</a><?php endif; ?>
      <button class="btn btn-primary"><i class="bi bi-check2-circle"></i> <?= $edit ? 'Enregistrer' : 'Créer l\'agence' ?></button>
    </div>
  </form>
</div>
<script>
(() => {
  const R = <?= json_encode(REGIONS, JSON_UNESCAPED_UNICODE) ?>, used = <?= json_encode($villes, JSON_UNESCAPED_UNICODE) ?>;
  const sel = document.getElementById('fRegion'), dl = document.getElementById('villes'), v = document.getElementById('fVille');
  const fill = () => {
    const list = R[sel.value] || [];
    dl.innerHTML = list.map(c => `<option value="${c}">`).join('');
    v.placeholder = sel.value ? 'ex. ' + list.slice(0, 3).join(', ') : "Choisissez d'abord la région";
  };
  sel.addEventListener('change', () => {
    // Ville d'une autre région -> on vide ; une localité saisie librement est conservée
    if (Object.entries(R).some(([k, l]) => k !== sel.value && l.includes(v.value))) v.value = '';
    fill(); v.focus();
  });
  fill();
})();
</script>
<?php require __DIR__ . '/includes/footer.php'; ?>
