<?php
require_once __DIR__ . '/includes/bootstrap.php';
$u = require_login();
$tabs = ['info' => ['bi-person', 'Mon profil'], 'security' => ['bi-shield-lock', 'Mot de passe'], 'theme' => ['bi-palette', 'Apparence']];
$tab = array_key_exists($_GET['tab'] ?? '', $tabs) ? $_GET['tab'] : 'info';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $action = $_POST['action'] ?? '';

    if ($action === 'info') {
        $email = mb_strtolower(trim($_POST['email'] ?? ''));
        $tel = preg_replace('/[^\d+ ]/', '', trim($_POST['telephone'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Adresse email invalide.';
        }
        if ($tel !== '' && strlen(preg_replace('/\D/', '', $tel)) < 8) {
            $errors[] = 'Numéro de téléphone invalide.';
        }
        if (!$errors) {
            db()->prepare('UPDATE users SET email = ?, telephone = ? WHERE id = ?')->execute([$email ?: null, $tel ?: null, $u['id']]);
            log_action('PROFILE_UPDATE', 'Coordonnées mises à jour');
            flash('success', 'Profil mis à jour.');
            redirect('profile.php');
        }
    }

    if ($action === 'avatar') {
        $f = $_FILES['avatar'] ?? ['error' => UPLOAD_ERR_NO_FILE];
        if ($f['error'] !== UPLOAD_ERR_OK) {
            $errors[] = $f['error'] === UPLOAD_ERR_NO_FILE ? 'Choisissez une image.' : "Erreur lors de l'envoi (2 Mo max.).";
        } elseif ($f['size'] > MAX_AVATAR_SIZE) {
            $errors[] = "L'image dépasse 2 Mo.";
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if (!$ext || !@getimagesize($f['tmp_name'])) {
                $errors[] = 'Formats acceptés : JPG, PNG ou WEBP.';
            } else {
                $name = 'u' . $u['id'] . '_' . bin2hex(random_bytes(5));
                $saved = false;
                // Recadrage carré 320 px (supprime aussi les métadonnées)
                if (function_exists('imagecreatetruecolor')) {
                    $src = match ($mime) {
                        'image/png' => @imagecreatefrompng($f['tmp_name']),
                        'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($f['tmp_name']) : false,
                        default => @imagecreatefromjpeg($f['tmp_name']),
                    };
                    if ($src) {
                        $w = imagesx($src);
                        $h = imagesy($src);
                        $s = min($w, $h);
                        $dst = imagecreatetruecolor(320, 320);
                        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                        imagecopyresampled($dst, $src, 0, 0, (int)(($w - $s) / 2), (int)(($h - $s) / 2), 320, 320, $s, $s);
                        $saved = imagejpeg($dst, AVATARS_PATH . "/$name.jpg", 88);
                        $name .= '.jpg';
                    }
                }
                if (!$saved) {
                    $name .= ".$ext";
                    $saved = move_uploaded_file($f['tmp_name'], AVATARS_PATH . "/$name");
                }
                if ($saved) {
                    delete_stored($u['avatar'], AVATARS_PATH);
                    db()->prepare('UPDATE users SET avatar = ? WHERE id = ?')->execute([$name, $u['id']]);
                    log_action('AVATAR_UPDATE', 'Photo de profil modifiée');
                    flash('success', 'Photo de profil mise à jour.');
                    redirect('profile.php');
                }
                $errors[] = "Impossible d'enregistrer l'image.";
            }
        }
    }

    if ($action === 'avatar_remove') {
        delete_stored($u['avatar'], AVATARS_PATH);
        db()->prepare('UPDATE users SET avatar = NULL WHERE id = ?')->execute([$u['id']]);
        log_action('AVATAR_UPDATE', 'Photo de profil supprimée');
        flash('success', 'Photo supprimée.');
        redirect('profile.php');
    }

    if ($action === 'password') {
        $tab = 'security';
        $cur = (string)($_POST['current_password'] ?? '');
        if (!password_verify($cur, $u['password_hash'])) {
            $errors[] = 'Mot de passe actuel incorrect.';
            log_action('PASSWORD_CHANGE_FAILED', 'Mot de passe actuel incorrect');
        } else {
            $errors = password_policy_errors((string)$_POST['new_password'], (string)$_POST['confirm_password'], $u);
        }
        if (!$errors) {
            db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
                ->execute([password_hash((string)$_POST['new_password'], PASSWORD_DEFAULT), $u['id']]);
            session_regenerate_id(true);
            $_SESSION['default_pwd'] = false;
            log_action('PASSWORD_CHANGE', 'Mot de passe modifié par l\'utilisateur');
            flash('success', 'Votre mot de passe a été modifié.');
            redirect('profile.php?tab=security');
        }
    }

    if ($action === 'theme') {
        $tab = 'theme';
        $vals = [];
        foreach (THEME_OPTIONS as $col => $allowed) {
            $vals[$col] = in_array($_POST[$col] ?? '', $allowed, true) ? $_POST[$col] : $allowed[0];
        }
        db()->prepare('UPDATE users SET ' . implode(' = ?, ', array_keys($vals)) . ' = ? WHERE id = ?')->execute([...array_values($vals), $u['id']]);
        [$c, $m, $l] = [$vals['theme_color'], $vals['theme_mode'], $vals['theme_layout']];
        log_action('THEME_UPDATE', "Thème : $c / $m / $l");
        flash('success', 'Apparence enregistrée.');
        redirect('profile.php?tab=theme');
    }
    $u = current_user(true);
}

$st = db()->prepare('SELECT COUNT(*) FROM clients WHERE created_by_id = ?');
$st->execute([$u['id']]);
$myClients = (int)$st->fetchColumn();
$creator = null;
if ($u['created_by']) {
    $s = db()->prepare('SELECT nom, prenom FROM users WHERE id = ?');
    $s->execute([$u['created_by']]);
    $creator = $s->fetch();
}
$av = avatar_url($u);

$pageTitle = 'Gestion du profil';
$activeNav = 'profile';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head"><div><h1><i class="bi bi-person-circle"></i> Gestion du profil</h1><p>Paramètres de votre compte de connexion.</p></div></div>

<?php if (can('users.manage') || can('app.maintenance')): ?>
<div class="grid grid-3" style="margin-bottom:18px">
  <?php if (can('users.manage')): ?>
  <a class="kpi" href="<?= e(base_url('users.php')) ?>" style="color:inherit;text-decoration:none"><span class="kpi-icon"><i class="bi bi-person-gear"></i></span><div><strong>Utilisateurs</strong><div class="kpi-lbl"><?= can('users.roles') ? 'Créer, habiliter, modifier, supprimer' : 'Créer des chargés de clientèle de votre agence, réinitialiser' ?></div></div></a>
  <?php endif; ?>
  <?php if (can('logs.view')): ?>
  <a class="kpi" href="<?= e(base_url('logs.php')) ?>" style="color:inherit;text-decoration:none"><span class="kpi-icon sky"><i class="bi bi-journal-text"></i></span><div><strong>Journaux (logs)</strong><div class="kpi-lbl">Tous les mouvements de l'application</div></div></a>
  <?php endif; ?>
  <?php if (can('app.maintenance')): ?>
  <a class="kpi" href="<?= e(base_url('maintenance.php')) ?>" style="color:inherit;text-decoration:none"><span class="kpi-icon orange"><i class="bi bi-tools"></i></span><div><strong>Maintenance</strong><div class="kpi-lbl">Paramètres, sauvegardes, intégrité</div></div></a>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="tabs">
  <?php foreach ($tabs as $k => [$ic, $lbl]): ?><a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'active' : '' ?>"><i class="bi <?= $ic ?>"></i> <?= $lbl ?></a><?php endforeach; ?>
</div>
<?php foreach ($errors as $er): ?><div class="alert alert-error"><i class="bi bi-x-circle"></i> <?= e($er) ?></div><?php endforeach; ?>

<?php if ($tab === 'info'): ?>
<div class="grid grid-2-1">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-person-lines-fill"></i> Informations du compte</h2></div>
    <form method="post">
      <?= csrf_field() ?><input type="hidden" name="action" value="info">
      <div class="form-grid">
        <div class="field"><label>Nom</label><input type="text" value="<?= e($u['nom']) ?>" readonly></div>
        <div class="field"><label>Prénom</label><input type="text" value="<?= e($u['prenom']) ?>" readonly></div>
        <div class="field"><label>Nom d'utilisateur (connexion)</label><input type="text" value="<?= e($u['username']) ?>" readonly></div>
        <div class="field"><label>Habilitation</label><input type="text" value="<?= e(role_label($u['role'])) ?>" readonly></div>
        <div class="field full"><label>Agence de rattachement</label><input type="text" value="<?= e($u['agence_id'] ? agence_name((int)$u['agence_id']) : 'Direction générale (toutes les agences)') ?>" readonly></div>
        <div class="field"><label>Email</label><input type="email" name="email" value="<?= e($u['email']) ?>"></div>
        <div class="field"><label>Téléphone</label><input type="tel" name="telephone" value="<?= e($u['telephone']) ?>"></div>
      </div>
      <p class="hint"><i class="bi bi-info-circle"></i> Le nom, l'identifiant et l'habilitation ne peuvent être modifiés que par un administrateur.</p>
      <div class="form-actions"><button class="btn btn-primary"><i class="bi bi-check2"></i> Enregistrer</button></div>
    </form>
  </div>
  <div>
    <div class="card text-center">
      <div class="card-head"><h2><i class="bi bi-camera"></i> Photo de profil</h2></div>
      <span class="avatar lg" style="margin:0 auto 14px"><?php if ($av): ?><img src="<?= e($av) ?>" alt=""><?php else: ?><?= e(initials($u)) ?><?php endif; ?></span>
      <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="avatar">
        <div class="dropzone" data-max="<?= MAX_AVATAR_SIZE ?>">
          <input type="file" name="avatar" accept="image/jpeg,image/png,image/webp" onchange="this.files.length && this.form.submit()">
          <i class="bi bi-image"></i><div class="dz-name">Choisir une image</div><small>JPG, PNG, WEBP · 2 Mo max.</small>
        </div>
      </form>
      <?php if ($av): ?>
      <form method="post" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="avatar_remove"><button class="btn btn-light btn-sm"><i class="bi bi-trash"></i> Retirer la photo</button></form>
      <?php endif; ?>
    </div>
    <div class="card">
      <dl class="dl" style="grid-template-columns:1fr">
        <div><dt>Clients enregistrés par moi</dt><dd><?= $myClients ?></dd></div>
        <div><dt>Compte créé le</dt><dd><?= fdate($u['created_at'], true) ?><?= $creator ? ' par ' . e(full_name($creator)) : '' ?></dd></div>
        <div><dt>Dernière connexion</dt><dd><?= fdate($u['last_login'], true) ?></dd></div>
      </dl>
    </div>
  </div>
</div>

<?php elseif ($tab === 'security'): ?>
<div class="card" style="max-width:560px">
  <div class="card-head"><h2><i class="bi bi-key"></i> Changer mon mot de passe</h2></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="password">
    <div class="field" style="margin-bottom:14px"><label>Mot de passe actuel</label><input type="password" name="current_password" required autocomplete="current-password"></div>
    <div class="field" style="margin-bottom:14px"><label>Nouveau mot de passe</label>
      <div style="display:flex;gap:6px"><input type="password" name="new_password" id="np" required autocomplete="new-password"><button type="button" class="btn btn-light btn-icon" data-toggle-pwd="np"><i class="bi bi-eye"></i></button></div>
      <small><?= e(PASSWORD_RULES) ?></small>
    </div>
    <div class="field"><label>Confirmer le nouveau mot de passe</label><input type="password" name="confirm_password" required autocomplete="new-password"></div>
    <div class="form-actions"><button class="btn btn-primary"><i class="bi bi-shield-check"></i> Mettre à jour</button></div>
  </form>
</div>

<?php else: ?>
<form method="post" class="card" id="themeForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="theme">
  <div class="card-head"><h2><i class="bi bi-palette"></i> Couleur principale</h2></div>
  <div class="theme-swatches">
    <?php foreach (THEME_COLORS as $k => [$lbl, $hex]): ?>
      <label><input type="radio" name="theme_color" value="<?= $k ?>" <?= $u['theme_color'] === $k ? 'checked' : '' ?>><span class="sw" style="background:<?= $hex ?>"></span><?= e($lbl) ?></label>
    <?php endforeach; ?>
  </div>

  <div class="grid grid-2" style="margin-top:24px">
    <div>
      <div class="card-head"><h2><i class="bi bi-circle-half"></i> Mode d'affichage</h2></div>
      <div class="radio-group">
        <label><input type="radio" name="theme_mode" value="light" <?= $u['theme_mode'] === 'light' ? 'checked' : '' ?>> <i class="bi bi-sun"></i> Clair</label>
        <label><input type="radio" name="theme_mode" value="dark" <?= $u['theme_mode'] === 'dark' ? 'checked' : '' ?>> <i class="bi bi-moon-stars"></i> Sombre</label>
        <label><input type="radio" name="theme_mode" value="auto" <?= $u['theme_mode'] === 'auto' ? 'checked' : '' ?>> <i class="bi bi-display"></i> Automatique (selon l'appareil)</label>
      </div>
    </div>
    <div>
      <div class="card-head"><h2><i class="bi bi-fonts"></i> Taille du texte</h2></div>
      <div class="radio-group">
        <?php foreach (['sm' => 'Petite', 'md' => 'Normale', 'lg' => 'Grande', 'xl' => 'Très grande'] as $k => $lbl): ?>
          <label><input type="radio" name="theme_font" value="<?= $k ?>" <?= ($u['theme_font'] ?? 'md') === $k ? 'checked' : '' ?>> <?= $lbl ?></label>
        <?php endforeach; ?>
      </div>
    </div>
    <div>
      <div class="card-head"><h2><i class="bi bi-arrows-collapse"></i> Densité des listes</h2></div>
      <div class="radio-group">
        <label><input type="radio" name="theme_density" value="comfortable" <?= ($u['theme_density'] ?? 'comfortable') === 'comfortable' ? 'checked' : '' ?>> Confortable</label>
        <label><input type="radio" name="theme_density" value="compact" <?= ($u['theme_density'] ?? '') === 'compact' ? 'checked' : '' ?>> Compacte (plus de lignes à l'écran)</label>
      </div>
    </div>
    <div>
      <div class="card-head"><h2><i class="bi bi-bounding-box-circles"></i> Coins</h2></div>
      <div class="radio-group">
        <?php foreach (['round' => 'Arrondis', 'standard' => 'Légers', 'square' => 'Carrés'] as $k => $lbl): ?>
          <label><input type="radio" name="theme_radius" value="<?= $k ?>" <?= ($u['theme_radius'] ?? 'round') === $k ? 'checked' : '' ?>> <?= $lbl ?></label>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="card-head" style="margin-top:24px"><h2><i class="bi bi-layout-sidebar"></i> Disposition du menu</h2></div>
  <div class="layout-options">
    <label><input type="radio" name="theme_layout" value="sidebar" <?= $u['theme_layout'] === 'sidebar' ? 'checked' : '' ?>><div class="mini sidebar"></div>Menu latéral</label>
    <label><input type="radio" name="theme_layout" value="compact" <?= $u['theme_layout'] === 'compact' ? 'checked' : '' ?>><div class="mini compact"></div>Menu compact (icônes)</label>
    <label><input type="radio" name="theme_layout" value="top" <?= $u['theme_layout'] === 'top' ? 'checked' : '' ?>><div class="mini top"></div>Menu horizontal</label>
  </div>

  <div class="card-head" style="margin-top:24px"><h2><i class="bi bi-paint-bucket"></i> Style du menu latéral</h2></div>
  <div class="layout-options">
    <label><input type="radio" name="theme_sidebar" value="light" <?= ($u['theme_sidebar'] ?? 'light') === 'light' ? 'checked' : '' ?>><div class="mini sb-light"></div>Clair</label>
    <label><input type="radio" name="theme_sidebar" value="color" <?= ($u['theme_sidebar'] ?? '') === 'color' ? 'checked' : '' ?>><div class="mini sb-color"></div>Couleur principale</label>
    <label><input type="radio" name="theme_sidebar" value="dark" <?= ($u['theme_sidebar'] ?? '') === 'dark' ? 'checked' : '' ?>><div class="mini sb-dark"></div>Sombre</label>
  </div>
  <div class="form-actions">
    <button type="button" class="btn btn-light" id="themeReset"><i class="bi bi-arrow-counterclockwise"></i> Valeurs par défaut</button>
    <button class="btn btn-primary"><i class="bi bi-check2"></i> Enregistrer l'apparence</button>
  </div>
</form>
<script>
// Aperçu instantané
document.getElementById('themeForm').addEventListener('change', e => {
  const h = document.documentElement, n = e.target.name;
  if (n && n.startsWith('theme_')) h.dataset[n.slice(6)] = e.target.value;
  document.dispatchEvent(new CustomEvent('mfa:theme'));
});
document.getElementById('themeReset').addEventListener('click', () => {
  const def = <?= json_encode(array_map(fn($v) => $v[0], THEME_OPTIONS)) ?>;
  for (const [n, v] of Object.entries(def)) { const r = document.querySelector(`#themeForm input[name="${n}"][value="${v}"]`); if (r) { r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true })); } }
});
</script>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
