<?php
/** Sélecteur d'agence du super administrateur. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
$u = require_login();
csrf_check();
if (!is_super($u)) {
    redirect('dashboard.php');
}
$id = (int)($_POST['scope_agence'] ?? 0);
$_SESSION['agence_id'] = ($id > 0 && isset(agences_all()[$id])) ? $id : 0;
log_action('SCOPE_CHANGE', 'Affichage : ' . agence_name($_SESSION['agence_id'] ?: null));
$back = $_SERVER['HTTP_REFERER'] ?? '';
// retour à la page précédente (même site uniquement)
if (preg_match('#^https?://' . preg_quote($_SERVER['HTTP_HOST'] ?? '', '#') . '(/[^\s]*)$#', $back, $m) && !str_contains($m[1], '/api/')) {
    header('Location: ' . preg_replace('/([?&])page=\d+&?/', '$1', $m[1]));
    exit;
}
redirect('dashboard.php');
