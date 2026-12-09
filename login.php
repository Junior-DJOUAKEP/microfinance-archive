<?php
require_once __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    redirect('dashboard.php');
}

$error = null;
$popup = null; // erreur d'agence affichée en fenêtre surgissante
$username = '';
$agences = agences_active();
$agChoice = (string)($_POST['agence'] ?? ($_COOKIE['mfa_agence'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    $agChoice = (string)($_POST['agence'] ?? '');
    $agSel = $agChoice === 'dg' ? 0 : (int)$agChoice;

    $st = db()->prepare('SELECT * FROM users WHERE username = ?');
    $st->execute([$username]);
    $user = $st->fetch();

    $maxAttempts = max(3, (int)setting('max_login_attempts', 5));
    $lockMin = max(1, (int)setting('lockout_minutes', 15));

    if ($user && $user['locked_until'] && strtotime($user['locked_until']) > time()) {
        $mins = (int)ceil((strtotime($user['locked_until']) - time()) / 60);
        $error = "Compte temporairement verrouillé suite à plusieurs échecs. Réessayez dans $mins minute(s).";
        log_action('LOGIN_LOCKED', "Tentative sur compte verrouillé : $username", ['id' => $user['id'], 'username' => $username, 'role' => $user['role']]);
    } elseif ($user && password_verify($password, $user['password_hash'])) {
        if (!$user['is_active']) {
            $error = 'Ce compte est désactivé. Contactez votre administrateur.';
            log_action('LOGIN_DISABLED', "Compte désactivé : $username", $user);
        } elseif (setting('maintenance_mode') === '1' && $user['role'] !== 'superadmin') {
            $error = setting('maintenance_message', 'Application en maintenance.');
            log_action('LOGIN_MAINTENANCE', "Connexion refusée (maintenance) : $username", $user);
        } elseif ($agChoice === '' || ($agSel > 0 && !isset($agences[$agSel]))) {
            $error = 'Veuillez sélectionner votre agence.';
        } elseif (!in_array($user['role'], GLOBAL_ROLES, true) && ($agSel === 0 || $agSel !== (int)$user['agence_id'])) {
            // Mauvaise agence : fenêtre d'erreur
            $popup = $agSel === 0
                ? 'La Direction générale est réservée aux super administrateurs et administrateurs généraux. Veuillez sélectionner votre agence.'
                : 'Vous n\'êtes pas rattaché(e) à l\'« ' . agence_name($agSel) . ' ». Veuillez sélectionner l\'agence à laquelle vous appartenez.';
            if (!isset($agences[(int)$user['agence_id']])) {
                $popup = 'Votre agence est désactivée ou introuvable. Contactez le super administrateur.';
            }
            log_action('LOGIN_WRONG_AGENCY', "Agence choisie : " . ($agSel ? agence_name($agSel) : 'Direction générale') . " — agence du compte : " . agence_name((int)$user['agence_id'] ?: null), $user);
        } else {
            session_regenerate_id(true);
            $_SESSION['uid'] = (int)$user['id'];
            $_SESSION['agence_id'] = in_array($user['role'], GLOBAL_ROLES, true) ? $agSel : (int)$user['agence_id'];
            setcookie('mfa_agence', $agChoice, ['expires' => time() + 86400 * 180, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
            $_SESSION['last_activity'] = time();
            $_SESSION['default_pwd'] = ($user['username'] === 'super' && $password === 'Super123');
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $user['id']]);
            }
            db()->prepare('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login = NOW() WHERE id = ?')->execute([$user['id']]);
            log_action('LOGIN', 'Connexion réussie — ' . ($_SESSION['agence_id'] ? agence_name($_SESSION['agence_id']) : 'Direction générale'), $user);
            redirect($user['must_change_password'] ? 'change_password.php' : 'dashboard.php');
        }
    } else {
        $error = "Nom d'utilisateur ou mot de passe incorrect.";
        if ($user) {
            $fails = (int)$user['failed_attempts'] + 1;
            $lock = $fails >= $maxAttempts ? date('Y-m-d H:i:s', time() + $lockMin * 60) : null;
            db()->prepare('UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?')
                ->execute([$lock ? 0 : $fails, $lock, $user['id']]);
            if ($lock) {
                $error = "Trop de tentatives échouées. Compte verrouillé pendant $lockMin minutes.";
            }
        }
        log_action('LOGIN_FAILED', "Échec de connexion pour « $username »", ['id' => $user['id'] ?? null, 'username' => $username, 'role' => $user['role'] ?? null]);
        usleep(400000); // ralentit le brute-force
    }
}
$flashes = flashes();
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Connexion · <?= e(APP_NAME) ?></title>
<link rel="icon" href="<?= e(base_url('assets/img/logo.png')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('assets/css/app.css')) ?>">
</head>
<body class="login-page">
  <div class="login-card">
    <section class="login-hero">
      <span class="bubble b1"></span><span class="bubble b2"></span><span class="bubble b3"></span>
      <div class="login-hero-inner">
        <div class="login-logo"><img src="<?= e(base_url('assets/img/logo.png')) ?>" alt="Logo MicroFinance Archive"></div>
        <h1>BIENVENUE</h1>
        <h2><?= e(APP_NAME) ?></h2>
        <p>Plateforme d'archivage numérique des dossiers clients de la microfinance : recherche instantanée, documents scannés, statistiques et traçabilité complète.</p>
      </div>
    </section>
    <section class="login-form">
      <h3>Connexion</h3>
      <p class="muted">Identifiez-vous avec votre nom d'utilisateur et votre mot de passe.</p>
      <?php foreach ($flashes as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['msg']) ?></div>
      <?php endforeach; ?>
      <?php if ($error): ?><div class="alert alert-error"><i class="bi bi-x-circle"></i> <?= e($error) ?></div><?php endif; ?>
      <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <label class="input-icon">
          <i class="bi bi-person-fill"></i>
          <input type="text" name="username" placeholder="Nom d'utilisateur" value="<?= e($username) ?>" required autofocus>
        </label>
        <label class="input-icon">
          <i class="bi bi-lock-fill"></i>
          <input type="password" name="password" id="pwd" placeholder="Mot de passe" required>
          <button type="button" class="show-pwd" data-target="pwd">AFFICHER</button>
        </label>
        <label class="input-icon">
          <i class="bi bi-building"></i>
          <select name="agence" required>
            <option value="">— Sélectionnez votre agence —</option>
            <?php foreach ($agences as $a): ?>
              <option value="<?= (int)$a['id'] ?>" <?= $agChoice === (string)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?> (<?= e($a['ville']) ?>)</option>
            <?php endforeach; ?>
            <option value="dg" <?= $agChoice === 'dg' ? 'selected' : '' ?>>DIRECTION GÉNÉRALE (administration générale)</option>
          </select>
        </label>
        <button class="btn btn-primary btn-block btn-lg" type="submit">Se connecter</button>
      </form>
      <p class="login-help"><i class="bi bi-info-circle"></i> Mot de passe oublié ? Contactez votre chef d'agence ou le super administrateur pour le réinitialiser.</p>
      <p class="login-copy"><?= copyright_line() ?></p>
    </section>
  </div>
<?php if ($popup): ?>
<div class="modal" id="agencyModal">
  <div class="modal-box" style="color:#0f172a">
    <h3><i class="bi bi-x-octagon-fill" style="color:#dc2626"></i> Erreur de connexion</h3>
    <p><?= e($popup) ?></p>
    <div class="modal-actions"><button class="btn btn-primary" type="button" onclick="document.getElementById('agencyModal').remove();document.querySelector('select[name=agence]').focus()">OK</button></div>
  </div>
</div>
<?php endif; ?>
<script>
document.querySelectorAll('.show-pwd').forEach(b => b.addEventListener('click', () => {
  const i = document.getElementById(b.dataset.target);
  i.type = i.type === 'password' ? 'text' : 'password';
  b.textContent = i.type === 'password' ? 'AFFICHER' : 'MASQUER';
}));
</script>
</body>
</html>
