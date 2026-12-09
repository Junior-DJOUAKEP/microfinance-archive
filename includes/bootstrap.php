<?php
/**
 * Point d'entrée commun à toutes les pages.
 */
require_once is_file(__DIR__ . '/config.php') ? __DIR__ . '/config.php' : __DIR__ . '/config.example.php';

date_default_timezone_set(APP_TIMEZONE);
error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';

foreach ([DOCS_PATH, AVATARS_PATH, BACKUPS_PATH, TMP_PATH] as $dir) {
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
}

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('MFASESSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

// En-têtes de sécurité
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

db();               // installe la base si nécessaire
auto_purge_logs();  // rotation des journaux (3 jours par défaut)

/* ---------------- Authentification ---------------- */

function current_user(bool $reload = false): ?array
{
    static $user = false;
    if ($reload || $user === false || ($user['id'] ?? null) !== ($_SESSION['uid'] ?? null)) {
        if (empty($_SESSION['uid'])) {
            return $user = null;
        }
        $st = db()->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$_SESSION['uid']]);
        $user = $st->fetch() ?: null;
    }
    return $user;
}

function require_login(bool $allowPwdChange = false): array
{
    $u = current_user();
    if (!$u || !$u['is_active']) {
        if ($u) {
            session_destroy();
        }
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => 'Non authentifié'], 401);
        }
        redirect('login.php');
    }
    // Expiration de session après inactivité
    $timeout = max(5, (int)setting('session_timeout', 30)) * 60;
    if (isset($_SESSION['last_activity']) && time() - $_SESSION['last_activity'] > $timeout) {
        log_action('SESSION_EXPIRED', 'Déconnexion automatique après inactivité');
        session_unset();
        session_destroy();
        session_start();
        flash('warning', 'Votre session a expiré. Veuillez vous reconnecter.');
        redirect('login.php');
    }
    $_SESSION['last_activity'] = time();

    // Mode maintenance : seul le super administrateur reste connecté
    if (setting('maintenance_mode') === '1' && $u['role'] !== 'superadmin') {
        session_unset();
        flash('warning', setting('maintenance_message', 'Application en maintenance.'));
        redirect('login.php');
    }
    // Cloisonnement par agence : rattachement modifié ou agence désactivée -> reconnexion
    if (!in_array($u['role'], GLOBAL_ROLES, true)) {
        $ag = agences_all()[(int)$u['agence_id']] ?? null;
        if (!$ag || !$ag['is_active'] || (int)($_SESSION['agence_id'] ?? 0) !== (int)$u['agence_id']) {
            log_action('SESSION_AGENCY', !$ag || !$ag['is_active'] ? 'Agence désactivée ou inexistante' : 'Rattachement à une autre agence');
            session_unset();
            flash('warning', !$ag || !$ag['is_active'] ? 'Votre agence est désactivée ou introuvable. Contactez le super administrateur.' : 'Votre agence de rattachement a changé. Veuillez vous reconnecter.');
            redirect('login.php');
        }
    }
    // Mot de passe réinitialisé : changement obligatoire
    if ($u['must_change_password'] && !$allowPwdChange) {
        redirect('change_password.php');
    }
    return $u;
}
