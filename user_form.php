<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/user_lib.php';
$me = require_login();
require_perm('users.manage');
$isSuper = is_super($me); // super admin ou administrateur général

$target = null;
if (!empty($_GET['id'])) {
    $target = find_user((int)$_GET['id']);
    if (!$target || !can_edit_user($target)) {
        flash('error', 'Vous ne pouvez pas modifier ce compte.');
        redirect('users.php');
    }
}
$isEdit = (bool)$target;
$d = [
    'nom' => $target['nom'] ?? '', 'prenom' => $target['prenom'] ?? '', 'username' => $target['username'] ?? '',
    'email' => $target['email'] ?? '', 'telephone' => $target['telephone'] ?? '', 'role' => $target['role'] ?? 'agent',
    'agence_id' => $target['agence_id'] ?? ($isSuper ? (scope_agence_id() ?? '') : $me['agence_id']),
];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $d = [
        'nom'       => mb_strtoupper(trim($_POST['nom'] ?? '')),
        'prenom'    => mb_convert_case(mb_strtolower(trim($_POST['prenom'] ?? '')), MB_CASE_TITLE),
        'username'  => strtolower(trim($_POST['username'] ?? '')),
        'email'     => mb_strtolower(trim($_POST['email'] ?? '')),
        'telephone' => preg_replace('/[^\d+ ]/', '', trim($_POST['telephone'] ?? '')),
        // Seul le super admin attribue les habilitations ; le chef d'agence crée uniquement des utilisateurs simples
        'role'      => $isSuper ? ($_POST['role'] ?? 'agent') : 'agent',
        // Le chef d'agence crée uniquement dans SON agence
        'agence_id' => $isSuper ? (int)($_POST['agence_id'] ?? 0) : (int)$me['agence_id'],
    ];
    if (in_array($d['role'], GLOBAL_ROLES, true)) {
        $d['agence_id'] = null; // accès à toutes les agences
    }
    if ($d['username'] === '' && !$isEdit) {
        $d['username'] = suggest_username($d['nom'], $d['prenom']);
    }
    $errors = user_validate($d, $target['id'] ?? null);
    if ($isEdit && $isSuper && $target['role'] === 'superadmin' && $d['role'] !== 'superadmin' && superadmin_count() <= 1) {
        $errors['role'] = 'Impossible de retirer le rôle du dernier super administrateur.';
    }

    if (!$errors) {
        if ($isEdit) {
            db()->prepare('UPDATE users SET nom=?, prenom=?, username=?, email=?, telephone=?, role=?, agence_id=? WHERE id=?')
                ->execute([$d['nom'], $d['prenom'] ?: null, $d['username'], $d['email'], $d['telephone'], $d['role'], $d['agence_id'], $target['id']]);
            // Le nom affiché du gestionnaire suit le compte
            if (full_name($target) !== full_name($d)) {
                db()->prepare('UPDATE clients SET gestionnaire_nom = ? WHERE gestionnaire_id = ?')->execute([full_name($d), $target['id']]);
                db()->prepare('UPDATE clients SET created_by_nom = ? WHERE created_by_id = ?')->execute([full_name($d), $target['id']]);
            }
            log_action('USER_UPDATE', 'Compte modifié : ' . full_name($d) . ' (@' . $d['username'] . ')' . ($d['role'] !== $target['role'] ? ' — rôle : ' . role_label($d['role']) : '')
                . ((int)$d['agence_id'] !== (int)$target['agence_id'] ? ' — agence : ' . ($d['agence_id'] ? agence_name($d['agence_id']) : 'Direction générale') : ''));
            flash('success', 'Compte mis à jour.');
        } else {
            $tmp = temp_password();
            db()->prepare('INSERT INTO users (agence_id, nom, prenom, username, email, telephone, password_hash, role, must_change_password, created_by) VALUES (?,?,?,?,?,?,?,?,1,?)')
                ->execute([$d['agence_id'], $d['nom'], $d['prenom'] ?: null, $d['username'], $d['email'], $d['telephone'], password_hash($tmp, PASSWORD_DEFAULT), $d['role'], $me['id']]);
            log_action('USER_CREATE', 'Compte créé : ' . full_name($d) . ' (@' . $d['username'] . ') — ' . role_label($d['role']) . ' — ' . ($d['agence_id'] ? agence_name($d['agence_id']) : 'Direction générale'));
            $_SESSION['temp_pwd'] = ['user' => full_name($d), 'username' => $d['username'], 'pwd' => $tmp];
            flash('success', 'Compte « ' . $d['username'] . ' » créé avec l\'habilitation ' . role_label($d['role']) . '.');
        }
        redirect('users.php');
    }
}

$fe = fn($k) => isset($errors[$k]) ? '<small style="color:var(--danger)">' . e($errors[$k]) . '</small>' : '';
$pageTitle = $isEdit ? 'Modifier un utilisateur' : 'Nouvel utilisateur';
$activeNav = 'users';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-person-plus"></i> <?= e($pageTitle) ?></h1><p>On se connecte avec le nom d'utilisateur et le mot de passe.</p></div>
  <a href="<?= e(base_url('users.php')) ?>" class="btn btn-light"><i class="bi bi-arrow-left"></i> Retour</a>
</div>
<?php if ($errors): ?><div class="alert alert-error"><i class="bi bi-x-circle"></i> Veuillez corriger les erreurs du formulaire.</div><?php endif; ?>
<form method="post" class="card" style="max-width:860px">
  <?= csrf_field() ?>
  <div class="form-grid">
    <div class="field"><label>Nom <span class="req">*</span></label><input type="text" name="nom" id="fNom" value="<?= e($d['nom']) ?>" required maxlength="100"><?= $fe('nom') ?></div>
    <div class="field"><label>Prénom</label><input type="text" name="prenom" id="fPrenom" value="<?= e($d['prenom']) ?>" maxlength="100"></div>
    <div class="field"><label>Email <span class="req">*</span></label><input type="email" name="email" value="<?= e($d['email']) ?>" required maxlength="150"><?= $fe('email') ?></div>
    <div class="field"><label>Numéro de téléphone <span class="req">*</span></label><input type="tel" name="telephone" value="<?= e($d['telephone']) ?>" required maxlength="30" placeholder="+237 6XX XX XX XX"><?= $fe('telephone') ?></div>
    <div class="field"><label>Nom d'utilisateur (connexion) <span class="req">*</span></label><input type="text" name="username" id="fUser" value="<?= e($d['username']) ?>" maxlength="60" placeholder="ex. jdupont" <?= $isEdit ? 'required' : '' ?>><small>Laissez vide pour le générer automatiquement.</small><?= $fe('username') ?></div>
    <div class="field">
      <label>Agence de rattachement <span class="req">*</span></label>
      <?php if ($isSuper): ?>
        <select name="agence_id" id="fAgence">
          <option value="">— Sélectionner l'agence —</option>
          <?php foreach (agences_active() as $a): ?><option value="<?= (int)$a['id'] ?>" <?= (int)$d['agence_id'] === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?> (<?= e($a['ville']) ?>)</option><?php endforeach; ?>
        </select>
        <small>Non utilisée pour un administrateur général ou un super administrateur (accès à toutes les agences).</small>
        <?= $fe('agence_id') ?>
        <?php if (!agences_active()): ?><small style="color:var(--danger)">Aucune agence : <a href="<?= e(base_url('agences.php')) ?>">créez d'abord une agence</a>.</small><?php endif; ?>
      <?php else: ?>
        <input type="text" value="<?= e(agence_name((int)$me['agence_id'])) ?>" readonly>
        <small><i class="bi bi-lock"></i> Les comptes sont créés dans votre agence.</small>
      <?php endif; ?>
    </div>
    <div class="field">
      <label>Habilitation</label>
      <?php if ($isSuper): ?>
        <select name="role"><?php foreach (assignable_roles() as $k => $l): ?><option value="<?= $k ?>" <?= $d['role'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
        <?= $fe('role') ?>
      <?php else: ?>
        <input type="text" value="<?= e(role_label($d['role'])) ?>" readonly>
        <small><i class="bi bi-lock"></i> Seuls les administrateurs généraux et super administrateurs attribuent les habilitations.</small>
      <?php endif; ?>
    </div>
  </div>
  <?php if (!$isEdit): ?>
  <div class="alert alert-info" style="margin-top:18px"><i class="bi bi-info-circle"></i> Un mot de passe temporaire sera généré et affiché une seule fois. L'utilisateur devra le changer à sa première connexion.</div>
  <?php endif; ?>
  <div class="form-actions">
    <a href="<?= e(base_url('users.php')) ?>" class="btn btn-light">Annuler</a>
    <button class="btn btn-primary"><i class="bi bi-check2-circle"></i> <?= $isEdit ? 'Enregistrer' : 'Créer le compte' ?></button>
  </div>
</form>
<?php if ($isEdit && can('edit.grant') && in_array($target['role'], ['agent', 'admin'], true)): $active = edit_grant_active($target); ?>
<div class="card" id="droits" style="max-width:860px">
  <div class="card-head"><h2><i class="bi bi-pencil-square"></i> Droit de modification des fiches clients</h2></div>
  <p class="muted small" style="margin-top:0">Autorise <?= e(full_name($target)) ?> (<?= e(role_label($target['role'])) ?>) à <strong>modifier</strong> les fiches clients de son agence, à renommer et reclasser leurs documents, <strong>sans pouvoir supprimer</strong> ni fiche ni document. Chaque modification est enregistrée dans l'historique de la fiche.</p>
  <div class="grant-box" style="margin-bottom:14px">
    <?php if ($active): ?>
      <i class="bi bi-unlock" style="color:var(--success)"></i> <strong>Droit actif <?= e(edit_grant_label($target)) ?></strong><span class="small muted"> — accordé par <?= e($target['edit_grant_by'] ?: '—') ?></span>
    <?php else: ?>
      <i class="bi bi-lock"></i> <strong>Aucun droit de modification</strong><?= !empty($target['edit_grant_until']) ? '<span class="small muted"> — le dernier droit a expiré le ' . fdate($target['edit_grant_until'], true) . '</span>' : '' ?>
    <?php endif; ?>
  </div>
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end">
    <form method="post" action="<?= e(base_url('users.php')) ?>" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;margin:0">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$target['id'] ?>"><input type="hidden" name="action" value="grant"><input type="hidden" name="return" value="form">
      <div class="field" style="min-width:240px"><label><?= $active ? 'Prolonger / modifier la durée' : 'Durée' ?></label>
        <select name="duree" required><?php foreach (EDIT_GRANT_DURATIONS as $k => $l): ?><option value="<?= $k ?>"><?= e($l) ?></option><?php endforeach; ?></select>
      </div>
      <button class="btn btn-primary"><i class="bi bi-unlock"></i> <?= $active ? 'Mettre à jour' : 'Accorder le droit' ?></button>
    </form>
    <?php if ($active): ?>
    <form method="post" action="<?= e(base_url('users.php')) ?>" data-confirm="Retirer immédiatement le droit de modification de <?= e(full_name($target)) ?> ?" data-confirm-ok="Retirer" style="margin:0">
      <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$target['id'] ?>"><input type="hidden" name="action" value="revoke"><input type="hidden" name="return" value="form">
      <button class="btn btn-danger"><i class="bi bi-x-circle"></i> Révoquer maintenant</button>
    </form>
    <?php endif; ?>
  </div>
  <p class="small muted" style="margin-bottom:0"><i class="bi bi-info-circle"></i> La durée part du moment où vous cliquez. Le droit s'arrête tout seul à l'échéance.</p>
</div>
<?php endif; ?>
<?php if (!$isEdit): ?>
<script>
// Suggestion d'identifiant
const fu = document.getElementById('fUser'), fn = document.getElementById('fNom'), fp = document.getElementById('fPrenom');
let touched = fu.value !== '';
fu.addEventListener('input', () => touched = fu.value !== '');
const sug = () => {
  if (touched) return;
  const n = s => s.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]/g, '');
  fu.placeholder = (n(fp.value).slice(0, 1) + n(fn.value)) || 'ex. jdupont';
};
fn.addEventListener('input', sug); fp.addEventListener('input', sug);
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
