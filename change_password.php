<?php
/** Changement obligatoire après réinitialisation par un administrateur. */
require_once __DIR__ . '/includes/bootstrap.php';
$u = require_login(true);
if (!$u['must_change_password']) {
    redirect('dashboard.php');
}

$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p1 = (string)($_POST['new_password'] ?? '');
    $p2 = (string)($_POST['confirm_password'] ?? '');
    $errors = password_policy_errors($p1, $p2, $u);
    if (!$errors) {
        db()->prepare('UPDATE users SET password_hash = ?, must_change_password = 0 WHERE id = ?')
            ->execute([password_hash($p1, PASSWORD_DEFAULT), $u['id']]);
        log_action('PASSWORD_CHANGE', 'Mot de passe défini après réinitialisation');
        flash('success', 'Mot de passe mis à jour. Bienvenue !');
        redirect('dashboard.php');
    }
}
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Nouveau mot de passe · <?= e(APP_NAME) ?></title>
<link rel="icon" href="<?= e(base_url('assets/img/logo.png')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('assets/css/app.css')) ?>">
</head>
<body class="login-page">
  <div class="login-card narrow">
    <section class="login-form">
      <div class="login-logo small"><img src="<?= e(base_url('assets/img/logo.png')) ?>" alt=""></div>
      <h3>Définissez votre mot de passe</h3>
      <p class="muted">Bonjour <?= e(full_name($u)) ?>, votre mot de passe a été réinitialisé. Choisissez-en un nouveau pour continuer.</p>
      <?php foreach ($errors as $er): ?><div class="alert alert-error"><?= e($er) ?></div><?php endforeach; ?>
      <form method="post">
        <?= csrf_field() ?>
        <label class="input-icon"><i class="bi bi-lock-fill"></i><input type="password" name="new_password" placeholder="Nouveau mot de passe" required></label>
        <label class="input-icon"><i class="bi bi-lock-fill"></i><input type="password" name="confirm_password" placeholder="Confirmer le mot de passe" required></label>
        <p class="hint"><?= e(PASSWORD_RULES) ?></p>
        <button class="btn btn-primary btn-block btn-lg">Enregistrer</button>
      </form>
      <p class="login-help"><a href="<?= e(base_url('logout.php')) ?>">Se déconnecter</a></p>
    </section>
  </div>
</body>
</html>
