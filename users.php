<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/user_lib.php';
$me = require_login();
require_perm('users.manage');
$isSuper = is_super($me); // super admin ou administrateur général

/* ---------------- Actions ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $target = find_user((int)($_POST['id'] ?? 0));
    $action = $_POST['action'] ?? '';
    if (!$target || !can_manage_user($target)) {
        flash('error', 'Action non autorisée sur ce compte.');
        redirect('users.php');
    }
    $who = full_name($target) . ' (@' . $target['username'] . ')';

    switch ($action) {
        case 'reset':
            $tmp = temp_password();
            db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 1, failed_attempts = 0, locked_until = NULL WHERE id = ?')
                ->execute([password_hash($tmp, PASSWORD_DEFAULT), $target['id']]);
            log_action('USER_PASSWORD_RESET', "Mot de passe réinitialisé pour $who");
            $_SESSION['temp_pwd'] = ['user' => $who, 'username' => $target['username'], 'pwd' => $tmp];
            break;

        case 'unlock':
            db()->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE id = ?')->execute([$target['id']]);
            log_action('USER_UNLOCK', "Compte déverrouillé : $who");
            flash('success', "Le compte $who a été déverrouillé.");
            break;

        case 'toggle':
            if (!can_edit_user($target)) {
                break;
            }
            if ($target['is_active'] && $target['role'] === 'superadmin' && superadmin_count() <= 1) {
                flash('error', 'Impossible de désactiver le dernier super administrateur actif.');
                break;
            }
            db()->prepare('UPDATE users SET is_active = 1 - is_active WHERE id = ?')->execute([$target['id']]);
            log_action($target['is_active'] ? 'USER_DISABLE' : 'USER_ENABLE', "Compte " . ($target['is_active'] ? 'désactivé' : 'activé') . " : $who");
            flash('success', "Compte $who " . ($target['is_active'] ? 'désactivé' : 'réactivé') . '.');
            break;

        case 'role':
            if (!$isSuper) {
                break;
            }
            $role = $_POST['role'] ?? '';
            if (!array_key_exists($role, assignable_roles()) || $role === $target['role'] || !can_edit_user($target)) {
                break;
            }
            if ($target['role'] === 'superadmin' && superadmin_count() <= 1) {
                flash('error', 'Impossible de retirer le rôle du dernier super administrateur.');
                break;
            }
            if (!in_array($role, GLOBAL_ROLES, true) && !$target['agence_id']) {
                flash('error', 'Ce compte n\'est rattaché à aucune agence : utilisez « Modifier » pour choisir son agence et son habilitation.');
                break;
            }
            db()->prepare('UPDATE users SET role = ?, agence_id = ? WHERE id = ?')->execute([$role, in_array($role, GLOBAL_ROLES, true) ? null : $target['agence_id'], $target['id']]);
            log_action('USER_ROLE_CHANGE', "Habilitation de $who : " . role_label($target['role']) . ' → ' . role_label($role));
            flash('success', "Habilitation de $who modifiée : " . role_label($role) . '.');
            break;

        case 'grant':
            // Droit de modification temporaire des fiches clients (admin. général / super admin)
            if (!can('edit.grant') || !can_edit_user($target) || !in_array($target['role'], ['agent', 'admin'], true)) {
                flash('error', 'Ce droit ne peut être accordé qu\'à un chargé de clientèle ou à un chef d\'agence.');
                break;
            }
            $days = (int)($_POST['duree'] ?? -1);
            if (!array_key_exists($days, EDIT_GRANT_DURATIONS)) {
                flash('error', 'Choisissez une durée.');
                break;
            }
            $until = $days === 0 ? EDIT_GRANT_UNLIMITED : date('Y-m-d H:i:s', time() + $days * 86400);
            db()->prepare('UPDATE users SET edit_grant_until = ?, edit_grant_by = ? WHERE id = ?')->execute([$until, full_name($me), $target['id']]);
            $lbl = edit_grant_label(['role' => $target['role'], 'edit_grant_until' => $until]);
            log_action('EDIT_GRANT', "Droit de modification des fiches clients accordé à $who — " . EDIT_GRANT_DURATIONS[$days] . " ($lbl)");
            flash('success', "$who peut modifier les fiches clients de son agence $lbl (sans pouvoir les supprimer).");
            break;

        case 'revoke':
            if (!can('edit.grant') || !can_edit_user($target)) {
                break;
            }
            db()->prepare('UPDATE users SET edit_grant_until = NULL, edit_grant_by = NULL WHERE id = ?')->execute([$target['id']]);
            log_action('EDIT_REVOKE', "Droit de modification des fiches clients retiré à $who");
            flash('success', "Le droit de modification de $who a été retiré.");
            break;

        case 'delete':
            if (!can_edit_user($target)) {
                break;
            }
            if ($target['role'] === 'superadmin' && superadmin_count() <= 1) {
                flash('error', 'Impossible de supprimer le dernier super administrateur.');
                break;
            }
            // Les clients conservent le nom du gestionnaire (historique)
            db()->prepare('UPDATE clients SET gestionnaire_id = NULL WHERE gestionnaire_id = ?')->execute([$target['id']]);
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$target['id']]);
            delete_stored($target['avatar'], AVATARS_PATH);
            log_action('USER_DELETE', "Compte supprimé : $who — " . role_label($target['role']));
            flash('success', "Le compte $who a été supprimé.");
            break;
    }
    if (($_POST['return'] ?? '') === 'form') {
        redirect('user_form.php?id=' . (int)$target['id'] . '#droits');
    }
    redirect('users.php' . (!empty($_POST['back']) ? '?' . $_POST['back'] : ''));
}

/* ---------------- Liste ---------------- */
$q = trim((string)($_GET['q'] ?? ''));
$roleF = array_key_exists($_GET['role'] ?? '', ROLES) ? $_GET['role'] : '';
$where = [];
$params = [];
if ($q !== '') {
    $like = '%' . $q . '%';
    $where[] = "(u.nom LIKE ? OR u.prenom LIKE ? OR u.username LIKE ? OR u.email LIKE ? OR u.telephone LIKE ?)";
    array_push($params, $like, $like, $like, $like, $like);
}
if ($roleF) {
    $where[] = 'u.role = ?';
    $params[] = $roleF;
}
// Cloisonnement : le chef d'agence ne voit que son agence ; le super admin filtre par agence
if ($isSuper) {
    $agF = isset($_GET['agence']) ? (int)$_GET['agence'] : (int)(scope_agence_id() ?? 0);
    $agF = isset(agences_all()[$agF]) ? $agF : 0;
    if ($agF) {
        $where[] = "(u.agence_id = ? OR u.role IN ('admingen','superadmin'))";
        $params[] = $agF;
    }
} else {
    $agF = (int)$me['agence_id'];
    $where[] = 'u.agence_id = ?';
    $params[] = $agF;
}
$st = db()->prepare('SELECT u.*, (SELECT COUNT(*) FROM clients c WHERE c.created_by_id = u.id) nb_clients,
                     cb.nom cb_nom, cb.prenom cb_prenom
                     FROM users u LEFT JOIN users cb ON cb.id = u.created_by '
    . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . " ORDER BY FIELD(u.role,'superadmin','admingen','admin','agent'), u.nom");
$st->execute($params);
$users = $st->fetchAll();
$tempPwd = $_SESSION['temp_pwd'] ?? null;
unset($_SESSION['temp_pwd']);
$back = http_build_query(array_filter(['q' => $q, 'role' => $roleF, 'agence' => $isSuper ? $agF : 0]));

$pageTitle = 'Utilisateurs';
$activeNav = 'users';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1><i class="bi bi-person-gear"></i> Comptes utilisateurs</h1>
    <p><?= $isSuper ? 'Créez des comptes par agence, attribuez les habilitations, modifiez, réinitialisez ou supprimez des comptes.' : 'Créez des comptes « Chargé(e) de clientèle » pour ' . e(agence_name((int)$me['agence_id'])) . ' et réinitialisez leurs mots de passe.' ?></p>
  </div>
  <a href="<?= e(base_url('user_form.php')) ?>" class="btn btn-primary"><i class="bi bi-person-plus"></i> Nouvel utilisateur</a>
</div>

<?php if ($tempPwd): ?>
<div class="modal" id="pwdModal">
  <div class="modal-box">
    <h3><i class="bi bi-key" style="color:var(--success)"></i> Mot de passe temporaire</h3>
    <p>Communiquez ce mot de passe à <strong><?= e($tempPwd['user']) ?></strong>. Il devra le changer à sa prochaine connexion. <strong>Il ne sera plus affiché.</strong></p>
    <p class="small muted">Identifiant : <span class="mono"><?= e($tempPwd['username']) ?></span></p>
    <div class="temp-pwd" id="tmpPwd"><?= e($tempPwd['pwd']) ?></div>
    <div class="modal-actions">
      <button class="btn btn-light" data-copy="#tmpPwd"><i class="bi bi-clipboard"></i> Copier</button>
      <button class="btn btn-primary" onclick="document.getElementById('pwdModal').remove()">J'ai noté le mot de passe</button>
    </div>
  </div>
</div>
<?php endif; ?>

<div class="card">
  <form class="filters" method="get">
    <div class="field grow"><label>Rechercher</label><input type="text" name="q" value="<?= e($q) ?>" placeholder="Nom, identifiant, email, téléphone…"></div>
    <?php if ($isSuper): ?>
    <div class="field"><label>Agence</label>
      <select name="agence"><option value="0">Toutes les agences</option><?php foreach (agences_all() as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $agF === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?></option><?php endforeach; ?></select>
    </div>
    <?php endif; ?>
    <div class="field"><label>Habilitation</label>
      <select name="role"><option value="">Toutes</option><?php foreach (ROLES as $k => $l): ?><option value="<?= $k ?>" <?= $roleF === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
    </div>
    <button class="btn btn-primary"><i class="bi bi-funnel"></i> Filtrer</button>
    <?php if ($q || $roleF): ?><a href="<?= e(base_url('users.php')) ?>" class="btn btn-light">Réinitialiser</a><?php endif; ?>
  </form>
  <div class="table-wrap">
    <table class="table">
      <thead><tr><th>Utilisateur</th><th>Contact</th><?= $isSuper ? '<th>Agence</th>' : '' ?><th>Habilitation</th><th>Statut</th><th class="text-right">Clients</th><th>Dernière connexion</th><th class="text-right">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($users as $x):
          $manage = can_manage_user($x);
          $self = (int)$x['id'] === (int)$me['id'];
          $locked = $x['locked_until'] && strtotime($x['locked_until']) > time();
          $av = avatar_url($x);
      ?>
        <tr>
          <td>
            <div class="person">
              <span class="avatar sm"><?php if ($av): ?><img src="<?= e($av) ?>" alt=""><?php else: ?><?= e(initials($x)) ?><?php endif; ?></span>
              <div><strong><?= e(full_name($x)) ?><?= $self ? ' <span class="badge badge-info">Vous</span>' : '' ?></strong><span class="small muted mono">@<?= e($x['username']) ?></span></div>
            </div>
          </td>
          <td class="small"><?= e($x['email'] ?: '—') ?><br><span class="muted"><?= e($x['telephone'] ?: '') ?></span></td>
          <?php if ($isSuper): ?><td class="small"><?= $x['agence_id'] ? e(agence_name((int)$x['agence_id'])) : '<span class="badge badge-primary">Direction générale</span>' ?></td><?php endif; ?>
          <td>
            <?php if (can_edit_user($x)): ?>
              <form method="post" data-confirm="Modifier l'habilitation de <?= e(full_name($x)) ?> ?" style="margin:0">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="action" value="role"><input type="hidden" name="back" value="<?= e($back) ?>">
                <select name="role" onchange="this.form.requestSubmit()" style="padding:6px 8px;font-size:13px;width:auto">
                  <?php foreach (assignable_roles() as $k => $l): ?><option value="<?= $k ?>" <?= $x['role'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
                </select>
              </form>
            <?php else: ?>
              <span class="badge badge-primary"><?= e(role_label($x['role'])) ?></span>
            <?php endif; ?>
            <?php if (edit_grant_active($x)): ?><br><a href="<?= e(base_url('user_form.php?id=' . $x['id'] . '#droits')) ?>" class="badge badge-warning" style="margin-top:4px" title="Accordé par <?= e($x['edit_grant_by'] ?: '—') ?>"><i class="bi bi-pencil-square"></i> Modification <?= e(edit_grant_label($x)) ?></a><?php endif; ?>
          </td>
          <td>
            <?php if (!$x['is_active']): ?><span class="badge badge-muted">Désactivé</span>
            <?php elseif ($locked): ?><span class="badge badge-danger"><i class="bi bi-lock"></i> Verrouillé</span>
            <?php elseif ($x['must_change_password']): ?><span class="badge badge-warning">Mdp à changer</span>
            <?php else: ?><span class="badge badge-success">Actif</span><?php endif; ?>
          </td>
          <td class="text-right"><?= (int)$x['nb_clients'] ?></td>
          <td class="small nowrap"><?= $x['last_login'] ? fdate($x['last_login'], true) : '<span class="muted">Jamais</span>' ?></td>
          <td>
            <div class="actions">
              <?php if ($manage): ?>
                <?php if (can_edit_user($x)): ?><a class="btn btn-light btn-sm btn-icon" title="Modifier" href="<?= e(base_url('user_form.php?id=' . $x['id'])) ?>"><i class="bi bi-pencil"></i></a><?php endif; ?>
                <?php if ($locked): ?>
                <form method="post"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="action" value="unlock"><input type="hidden" name="back" value="<?= e($back) ?>"><button class="btn btn-light btn-sm btn-icon" title="Déverrouiller"><i class="bi bi-unlock"></i></button></form>
                <?php endif; ?>
                <form method="post" data-confirm="Réinitialiser le mot de passe de <?= e(full_name($x)) ?> ? Un mot de passe temporaire sera généré." data-confirm-ok="Réinitialiser">
                  <?= csrf_field() ?><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="action" value="reset"><input type="hidden" name="back" value="<?= e($back) ?>">
                  <button class="btn btn-light btn-sm btn-icon" title="Réinitialiser le mot de passe"><i class="bi bi-key"></i></button>
                </form>
                <?php if (can_edit_user($x)): ?>
                <form method="post" data-confirm="<?= $x['is_active'] ? 'Désactiver' : 'Réactiver' ?> le compte de <?= e(full_name($x)) ?> ?">
                  <?= csrf_field() ?><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="action" value="toggle"><input type="hidden" name="back" value="<?= e($back) ?>">
                  <button class="btn btn-light btn-sm btn-icon" title="<?= $x['is_active'] ? 'Désactiver' : 'Réactiver' ?>"><i class="bi <?= $x['is_active'] ? 'bi-person-slash' : 'bi-person-check' ?>"></i></button>
                </form>
                <form method="post" data-confirm="Supprimer définitivement le compte de <?= e(full_name($x)) ?> ? Les clients enregistrés par ce compte sont conservés." data-confirm-title="Supprimer le compte" data-confirm-ok="Supprimer">
                  <?= csrf_field() ?><input type="hidden" name="id" value="<?= $x['id'] ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="back" value="<?= e($back) ?>">
                  <button class="btn btn-danger btn-sm btn-icon" title="Supprimer"><i class="bi bi-trash"></i></button>
                </form>
                <?php endif; ?>
              <?php elseif ($self): ?>
                <a class="btn btn-light btn-sm" href="<?= e(base_url('profile.php')) ?>">Mon profil</a>
              <?php else: ?>
                <span class="small muted"><i class="bi bi-lock"></i> Lecture seule</span>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$users): ?><tr><td colspan="8" class="empty">Aucun utilisateur trouvé.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php require __DIR__ . '/includes/footer.php'; ?>
