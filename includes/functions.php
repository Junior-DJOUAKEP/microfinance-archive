<?php
/**
 * Fonctions utilitaires communes.
 */

function e($v): string
{
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}

function base_url(string $path = ''): string
{
    static $base = null;
    if ($base === null) {
        // Racine de l'application déduite du dossier contenant index.php
        $appRoot = str_replace('\\', '/', realpath(dirname(__DIR__)));
        $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '');
        $base = ($docRoot && str_starts_with($appRoot, $docRoot)) ? substr($appRoot, strlen($docRoot)) : '';
        $base = rtrim($base, '/');
    }
    return $base . '/' . ltrim($path, '/');
}

/** URL d'un fichier statique avec version = date de modification (le navigateur recharge dès qu'il change). */
function asset(string $path): string
{
    $file = dirname(__DIR__) . '/' . ltrim($path, '/');
    return base_url($path) . '?v=' . (is_file($file) ? filemtime($file) : APP_VERSION);
}

function redirect(string $path): never
{
    header('Location: ' . (preg_match('#^https?://#', $path) ? $path : base_url($path)));
    exit;
}

/* ---------------- Paramètres applicatifs ---------------- */

function setting(string $key, $default = null)
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (db()->query('SELECT skey, svalue FROM settings') as $r) {
            $cache[$r['skey']] = $r['svalue'];
        }
    }
    return $cache[$key] ?? $default;
}

function setting_set(string $key, $value): void
{
    db()->prepare('INSERT INTO settings (skey, svalue) VALUES (?, ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)')
        ->execute([$key, (string)$value]);
}

/* ---------------- CSRF ---------------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

function csrf_check(): void
{
    $t = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) {
        http_response_code(419);
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => 'Session expirée, rechargez la page.'], 419);
        }
        die('Jeton de sécurité invalide. <a href="javascript:history.back()">Retour</a>');
    }
}

function is_ajax(): bool
{
    return (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest')
        || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
}

function json_out($data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------------- Messages flash ---------------- */

function flash(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => $msg];
}

function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------------- Journalisation ---------------- */

function log_action(string $action, string $details = '', ?array $user = null): void
{
    $u = $user ?? current_user();
    try {
        // Agence concernée : celle du compte, ou l'agence sélectionnée par le super admin
        $agId = $u['agence_id'] ?? null;
        if (!$agId && in_array($u['role'] ?? '', GLOBAL_ROLES, true) && !empty($_SESSION['agence_id'])) {
            $agId = (int)$_SESSION['agence_id'];
        }
        db()->prepare('INSERT INTO logs (user_id, username, role, agence_id, agence_nom, action, details, ip, user_agent) VALUES (?,?,?,?,?,?,?,?,?)')
            ->execute([
                $u['id'] ?? null,
                $u['username'] ?? null,
                $u['role'] ?? null,
                $agId ?: null,
                $agId ? agence_name((int)$agId) : (in_array($u['role'] ?? '', GLOBAL_ROLES, true) ? 'Direction générale' : null),
                $action,
                mb_substr($details, 0, 500),
                client_ip(),
                mb_substr($_SERVER['HTTP_USER_AGENT'] ?? 'CLI', 0, 255),
            ]);
    } catch (Throwable $e) {
        // la journalisation ne doit jamais bloquer l'application
    }
    // Toute écriture de données invalide les statistiques en cache
    if (preg_match('/^(CLIENT_(CREATE|UPDATE|DELETE|TRANSFER)|DOC_|IMPORT|AGENCE_|USER_|EDIT_GRANT|EDIT_REVOKE|BACKUP_RESTORE|LOGIN$)/', $action)) {
        cache_bump();
    }
}

function client_ip(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

/** Purge automatique des journaux (vérifiée au plus une fois par heure). */
function auto_purge_logs(): void
{
    $last = setting('last_log_purge');
    if ($last && (time() - strtotime($last)) < 3600) {
        return;
    }
    $days = max(1, (int)setting('log_retention_days', 3));
    $st = db()->prepare('DELETE FROM logs WHERE created_at < (NOW() - INTERVAL ? DAY)');
    $st->execute([$days]);
    setting_set('last_log_purge', date('Y-m-d H:i:s'));
    if ($st->rowCount() > 0) {
        log_action('LOGS_PURGE_AUTO', $st->rowCount() . " entrée(s) de plus de $days jour(s) supprimée(s)", ['id' => null, 'username' => 'système', 'role' => 'system']);
    }
}

/* ---------------- Rôles et permissions ---------------- */

const ROLES = [
    'agent'      => 'Chargé(e) de clientèle',
    'admin'      => "Chef d'agence",
    'admingen'   => 'Administrateur général',
    'superadmin' => 'Super administrateur',
];

/** Rôles à portée globale (toutes les agences, connexion « Direction générale »). */
const GLOBAL_ROLES = ['admingen', 'superadmin'];

const PERMISSIONS = [
    'client.view'     => ['agent', 'admin', 'admingen', 'superadmin'],
    'client.create'   => ['agent', 'admin', 'admingen', 'superadmin'],
    'client.edit'     => ['admingen', 'superadmin'],
    'client.delete'   => ['admingen', 'superadmin'],
    'client.transfer' => ['admingen', 'superadmin'],
    'client.dup_override' => ['agent', 'admin', 'admingen', 'superadmin'],
    'docs.add'        => ['agent', 'admin', 'admingen', 'superadmin'],
    'docs.delete'     => ['admingen', 'superadmin'],
    'docs.edit'       => ['admingen', 'superadmin'], // reclasser / renommer un document
    'edit.grant'      => ['admingen', 'superadmin'], // accorder un droit de modification temporaire
    'client.import'   => ['admin', 'admingen', 'superadmin'],
    'client.export'   => ['agent', 'admin', 'admingen', 'superadmin'],
    'users.manage'    => ['admin', 'admingen', 'superadmin'],
    'users.edit'      => ['admingen', 'superadmin'],
    'users.delete'    => ['admingen', 'superadmin'],
    'agences.manage'  => ['admingen', 'superadmin'],
    'users.roles'     => ['admingen', 'superadmin'],
    // Réservés au super administrateur
    'logs.view'       => ['superadmin'],
    'app.maintenance' => ['superadmin'],
];

function role_label(?string $r): string
{
    return ROLES[$r] ?? (string)$r;
}

function can(string $perm, ?array $user = null): bool
{
    $u = $user ?? current_user();
    if (!$u) {
        return false;
    }
    if (in_array($u['role'], PERMISSIONS[$perm] ?? [], true)) {
        return true;
    }
    // Droit temporaire accordé par un administrateur général / super admin :
    // modifier les fiches (et libellés / classement des documents) de son agence, sans suppression.
    return in_array($perm, ['client.edit', 'docs.edit'], true) && edit_grant_active($u);
}

/* ---------------- Droit de modification temporaire ---------------- */

/** Date « sans limite » d'un droit de modification */
const EDIT_GRANT_UNLIMITED = '9999-12-31 23:59:59';
/** Durées proposées (jours ; 0 = sans limite) */
const EDIT_GRANT_DURATIONS = [1 => '1 jour', 3 => '3 jours', 7 => '7 jours', 0 => 'Sans limite (jusqu\'à révocation)'];

function edit_grant_active(array $u): bool
{
    return in_array($u['role'] ?? '', ['agent', 'admin'], true)
        && !empty($u['edit_grant_until']) && strtotime($u['edit_grant_until']) > time();
}

/** « jusqu'au 12/12/2026 à 17:05 » ou « sans limite » */
function edit_grant_label(array $u): string
{
    if (!edit_grant_active($u)) {
        return '';
    }
    return $u['edit_grant_until'] === EDIT_GRANT_UNLIMITED ? 'sans limite' : "jusqu'au " . fdate($u['edit_grant_until'], true);
}

/* ---------------- Régions du Cameroun ---------------- */

/** Les 10 régions et leurs principales villes */
const REGIONS = [
    'Adamaoua'     => ['Ngaoundéré', 'Meiganga', 'Tibati', 'Banyo', 'Tignère', 'Ngaoundal'],
    'Centre'       => ['Yaoundé', 'Mbalmayo', 'Obala', 'Bafia', 'Mfou', 'Nanga-Eboko', 'Akonolinga', 'Eséka', 'Monatélé', 'Ntui', 'Soa'],
    'Est'          => ['Bertoua', 'Batouri', 'Abong-Mbang', 'Yokadouma', 'Garoua-Boulaï', 'Bélabo'],
    'Extrême-Nord' => ['Maroua', 'Kousséri', 'Mokolo', 'Yagoua', 'Kaélé', 'Mora'],
    'Littoral'     => ['Douala', 'Nkongsamba', 'Edéa', 'Loum', 'Manjo', 'Mbanga', 'Yabassi', 'Dibombari', 'Penja'],
    'Nord'         => ['Garoua', 'Guider', 'Touboro', 'Tcholliré', 'Poli', 'Figuil', 'Pitoa'],
    'Nord-Ouest'   => ['Bamenda', 'Kumbo', 'Ndop', 'Wum', 'Nkambé', 'Bali', 'Mbengwi'],
    'Ouest'        => ['Bafoussam', 'Dschang', 'Mbouda', 'Foumban', 'Bangangté', 'Bafang', 'Bandjoun', 'Baham', 'Foumbot'],
    'Sud'          => ['Ebolowa', 'Kribi', 'Sangmélima', 'Ambam', 'Lolodorf', 'Campo', 'Mvangan'],
    'Sud-Ouest'    => ['Buea', 'Limbé', 'Kumba', 'Tiko', 'Mamfé', 'Mundemba', 'Muyuka'],
];

/** Région d'une ville connue (comparaison sans accents ni casse), sinon null. */
function region_of_city(string $ville): ?string
{
    $n = fn($s) => strtolower(preg_replace('/[^a-z]/i', '', normalize_txt($s)));
    $v = $n($ville);
    foreach (REGIONS as $r => $villes) {
        foreach ($villes as $c) {
            if ($n($c) === $v) {
                return $r;
            }
        }
    }
    return null;
}

/* ---------------- Expiration de la CNI ---------------- */

/** Nombre de jours avant expiration signalé « expire bientôt » */
const CNI_ALERT_DAYS = 60;

/** [libellé, classe du badge] selon la date d'expiration, ou null si non renseignée. */
function cni_status(?string $exp): ?array
{
    if (!$exp) {
        return null;
    }
    $days = (int)floor((strtotime($exp) - strtotime(date('Y-m-d'))) / 86400);
    if ($days < 0) {
        return ['CNI expirée depuis le ' . fdate($exp), 'badge-danger', 'expiree'];
    }
    if ($days <= CNI_ALERT_DAYS) {
        return ['CNI expire le ' . fdate($exp) . ($days === 0 ? " (aujourd'hui)" : " (dans $days j)"), 'badge-warning', 'bientot'];
    }
    return ['CNI valide jusqu\'au ' . fdate($exp), 'badge-success', 'valide'];
}

/* ---------------- Cache des statistiques ---------------- */

/** Durée de vie maximale d'une statistique en cache (secondes) */
const STATS_CACHE_TTL = 600;

function cache_dir(): string
{
    $d = TMP_PATH . '/cache';
    if (!is_dir($d)) {
        @mkdir($d, 0775, true);
    }
    return $d;
}

/** Version des données : change à chaque écriture (client, document, agence, utilisateur…). */
function cache_version(): string
{
    $f = cache_dir() . '/version';
    return is_file($f) ? (string)file_get_contents($f) : '0';
}

function cache_bump(): void
{
    @file_put_contents(cache_dir() . '/version', (string)microtime(true), LOCK_EX);
}

/** Requête d'agrégation mise en cache (lignes associatives). */
function cached_query(string $sql, array $params = []): array
{
    return cache_remember('q:' . $sql . '|' . json_encode($params), function () use ($sql, $params) {
        $st = db()->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    });
}

/** Calcule une fois puis réutilise tant que les données n'ont pas changé (et au plus STATS_CACHE_TTL). */
function cache_remember(string $key, callable $fn, int $ttl = STATS_CACHE_TTL)
{
    $file = cache_dir() . '/' . md5($key . '|' . cache_version()) . '.cache';
    if (is_file($file) && filemtime($file) > time() - $ttl) {
        $v = @unserialize((string)file_get_contents($file));
        if ($v !== false) {
            return $v;
        }
    }
    $v = $fn();
    @file_put_contents($file, serialize($v), LOCK_EX);
    // Ménage : anciennes entrées
    if (mt_rand(1, 50) === 1) {
        foreach (glob(cache_dir() . '/*.cache') ?: [] as $old) {
            if (filemtime($old) < time() - $ttl) {
                @unlink($old);
            }
        }
    }
    return $v;
}

function require_perm(string $perm): void
{
    if (!can($perm)) {
        log_action('ACCESS_DENIED', 'Permission ' . $perm . ' — ' . ($_SERVER['REQUEST_URI'] ?? ''));
        if (is_ajax()) {
            json_out(['ok' => false, 'error' => 'Accès refusé'], 403);
        }
        http_response_code(403);
        flash('error', "Vous n'avez pas l'autorisation d'accéder à cette fonctionnalité.");
        redirect('dashboard.php');
    }
}

/* ---------------- Apparence ---------------- */

/** Couleurs principales : clé => [libellé, couleur, nuance foncée] */
const THEME_COLORS = [
    'blue'      => ['Bleu', '#1d4ed8'],
    'indigo'    => ['Indigo', '#4f46e5'],
    'sky'       => ['Bleu ciel', '#0284c7'],
    'teal'      => ['Turquoise', '#0d9488'],
    'green'     => ['Vert', '#059669'],
    'amber'     => ['Ambre', '#b45309'],
    'orange'    => ['Orange', '#ea580c'],
    'red'       => ['Bordeaux', '#b91c1c'],
    'slate'     => ['Graphite', '#334155'],
    'purple'    => ['Violet', '#7c3aed'],
    'lilac'     => ['Lilas', '#9333ea'],
    'pink'      => ['Rose', '#db2777'],
    'fuchsia'   => ['Fuchsia', '#c026d3'],
    'raspberry' => ['Framboise', '#be185d'],
    'coral'     => ['Corail', '#e11d48'],
];

/** Préférences d'affichage : colonne => valeurs autorisées (la première est la valeur par défaut). */
const THEME_OPTIONS = [
    'theme_color'   => ['blue', 'indigo', 'sky', 'teal', 'green', 'amber', 'orange', 'red', 'slate', 'purple', 'lilac', 'pink', 'fuchsia', 'raspberry', 'coral'],
    'theme_mode'    => ['light', 'dark', 'auto'],
    'theme_layout'  => ['sidebar', 'compact', 'top'],
    'theme_font'    => ['md', 'sm', 'lg', 'xl'],
    'theme_density' => ['comfortable', 'compact'],
    'theme_sidebar' => ['light', 'color', 'dark'],
    'theme_radius'  => ['round', 'standard', 'square'],
];

/* ---------------- Mots de passe ---------------- */

const PASSWORD_RULES = 'Au moins 8 caractères, avec une majuscule, une minuscule et un chiffre.';

function password_policy_errors(string $p1, string $p2, ?array $user = null): array
{
    $err = [];
    if (strlen($p1) < 8 || !preg_match('/[A-Z]/', $p1) || !preg_match('/[a-z]/', $p1) || !preg_match('/\d/', $p1)) {
        $err[] = 'Mot de passe trop faible. ' . PASSWORD_RULES;
    }
    if ($p1 !== $p2) {
        $err[] = 'Les deux mots de passe ne correspondent pas.';
    }
    if ($user && $p1 !== '' && password_verify($p1, $user['password_hash'])) {
        $err[] = "Le nouveau mot de passe doit être différent de l'ancien.";
    }
    return $err;
}

/** Mot de passe temporaire lisible (réinitialisation) */
function temp_password(): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $p = '';
    for ($i = 0; $i < 6; $i++) {
        $p .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return 'Mfa' . $p . random_int(10, 99);
}

/* ---------------- Référentiels ---------------- */

const STATUTS = [
    'actif'    => 'Actif',
    'inactif'  => 'Inactif',
    'suspendu' => 'Suspendu',
    'cloture'  => 'Clôturé',
];

const SITUATIONS = [
    'Célibataire', 'Marié(e)', 'Union libre / Concubinage', 'Fiancé(e)',
    'Séparé(e)', 'Divorcé(e)', 'Veuf / Veuve',
];

const LANGUES = ['Français', 'Anglais'];

/* ---------------- Formatage ---------------- */

function fdate(?string $d, bool $time = false): string
{
    if (!$d || str_starts_with($d, '0000')) {
        return '—';
    }
    $ts = strtotime($d);
    return $ts ? date($time ? 'd/m/Y H:i' : 'd/m/Y', $ts) : '—';
}

/** Date du jour en toutes lettres : « mardi 24 novembre 2026 » */
function strftime_fr(?int $ts = null): string
{
    $ts ??= time();
    $j = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    $m = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    return $j[(int)date('w', $ts)] . ' ' . date('j', $ts) . ' ' . $m[(int)date('n', $ts)] . ' ' . date('Y', $ts);
}

function full_name(array $p): string
{
    return trim(($p['nom'] ?? '') . ' ' . ($p['prenom'] ?? ''));
}

function initials(array $p): string
{
    $a = mb_substr($p['prenom'] ?? '', 0, 1) . mb_substr($p['nom'] ?? '', 0, 1);
    return mb_strtoupper($a ?: '?');
}

function avatar_url(array $u): ?string
{
    return !empty($u['avatar']) ? base_url('avatar.php?id=' . (int)$u['id'] . '&v=' . substr(md5($u['avatar']), 0, 6)) : null;
}

function statut_badge(string $s): string
{
    $cls = ['actif' => 'success', 'inactif' => 'muted', 'suspendu' => 'warning', 'cloture' => 'danger'][$s] ?? 'muted';
    return '<span class="badge badge-' . $cls . '">' . e(STATUTS[$s] ?? $s) . '</span>';
}

function copyright_line(): string
{
    $y = (int)date('Y');
    $years = $y > APP_START_YEAR ? APP_START_YEAR . '–' . $y : (string)APP_START_YEAR;
    return 'MicroFinance Archive &copy; ' . $years . ' — Developed by ' . e(APP_COPYRIGHT_OWNER);
}

/** Référence client unique, ex. MFA-2026-000042 */
function client_reference(int $id, string $date): string
{
    return 'MFA-' . date('Y', strtotime($date) ?: time()) . '-' . str_pad((string)$id, 6, '0', STR_PAD_LEFT);
}

/** Supprime accents + minuscule (comparaisons tolérantes) */
function normalize_txt(?string $s): string
{
    $s = trim((string)$s);
    if ($s === '') {
        return '';
    }
    if (class_exists('Normalizer')) {
        $s = Normalizer::normalize($s, Normalizer::FORM_D);
        $s = preg_replace('/\p{Mn}/u', '', $s);
    } else {
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    }
    return mb_strtolower(preg_replace('/\s+/', ' ', $s));
}

function paginate(int $total, int $page, int $per): array
{
    $pages = max(1, (int)ceil($total / $per));
    $page = min(max(1, $page), $pages);
    return ['page' => $page, 'pages' => $pages, 'offset' => ($page - 1) * $per, 'per' => $per, 'total' => $total];
}

function pagination_links(array $p): string
{
    if ($p['pages'] <= 1) {
        return '';
    }
    $q = $_GET;
    $html = '<nav class="pagination">';
    $range = range(max(1, $p['page'] - 2), min($p['pages'], $p['page'] + 2));
    if ($p['page'] > 1) {
        $q['page'] = $p['page'] - 1;
        $html .= '<a href="?' . e(http_build_query($q)) . '"><i class="bi bi-chevron-left"></i></a>';
    }
    if ($range[0] > 1) {
        $q['page'] = 1;
        $html .= '<a href="?' . e(http_build_query($q)) . '">1</a>' . ($range[0] > 2 ? '<span>…</span>' : '');
    }
    foreach ($range as $i) {
        $q['page'] = $i;
        $html .= $i === $p['page'] ? '<span class="current">' . $i . '</span>' : '<a href="?' . e(http_build_query($q)) . '">' . $i . '</a>';
    }
    if (end($range) < $p['pages']) {
        $q['page'] = $p['pages'];
        $html .= (end($range) < $p['pages'] - 1 ? '<span>…</span>' : '') . '<a href="?' . e(http_build_query($q)) . '">' . $p['pages'] . '</a>';
    }
    if ($p['page'] < $p['pages']) {
        $q['page'] = $p['page'] + 1;
        $html .= '<a href="?' . e(http_build_query($q)) . '"><i class="bi bi-chevron-right"></i></a>';
    }
    return $html . '</nav>';
}

/** Formats acceptés pour les documents : extension => [type affiché, MIME servi] */
const DOC_FORMATS = [
    'pdf'  => ['PDF', 'application/pdf'],
    'doc'  => ['Word', 'application/msword'],
    'docx' => ['Word', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'odt'  => ['Texte OpenOffice', 'application/vnd.oasis.opendocument.text'],
    'rtf'  => ['Texte RTF', 'application/rtf'],
    'txt'  => ['Texte', 'text/plain'],
    'xls'  => ['Excel', 'application/vnd.ms-excel'],
    'xlsx' => ['Excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    'ods'  => ['Tableur OpenOffice', 'application/vnd.oasis.opendocument.spreadsheet'],
    'csv'  => ['CSV', 'text/csv'],
    'ppt'  => ['PowerPoint', 'application/vnd.ms-powerpoint'],
    'pptx' => ['PowerPoint', 'application/vnd.openxmlformats-officedocument.presentationml.presentation'],
    'jpg'  => ['Photo', 'image/jpeg'],
    'png'  => ['Photo', 'image/png'],
    'webp' => ['Photo', 'image/webp'],
    'gif'  => ['Photo', 'image/gif'],
    'bmp'  => ['Photo', 'image/bmp'],
];
const DOC_ACCEPT = '.pdf,.doc,.docx,.odt,.rtf,.txt,.xls,.xlsx,.ods,.csv,.ppt,.pptx,.jpg,.jpeg,.png,.webp,.gif,.bmp,image/*,application/pdf';
const DOC_FORMATS_LABEL = 'PDF, Word, Excel, PowerPoint, OpenOffice, texte ou photo · 5 Mo maximum par fichier';

/**
 * Détecte le format réel d'un fichier (contenu vérifié, pas seulement l'extension).
 * Retourne l'extension normalisée (clé de DOC_FORMATS) ou null.
 */
function detect_doc_format(string $path, string $originalName): ?string
{
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $ext = ['jpeg' => 'jpg', 'jpe' => 'jpg'][$ext] ?? $ext;
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: '';
    $head = (string)file_get_contents($path, false, null, 0, 8);
    if (str_starts_with($head, '%PDF-')) {
        return 'pdf';
    }
    $images = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'image/bmp' => 'bmp', 'image/x-ms-bmp' => 'bmp'];
    if (isset($images[$mime]) && @getimagesize($path)) {
        return $images[$mime];
    }
    // Office 97-2003 (Word, Excel, PowerPoint) : conteneur OLE2
    if ($head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" && in_array($ext, ['doc', 'xls', 'ppt'], true)) {
        return $ext;
    }
    // Office 2007+ et OpenOffice : archives ZIP avec une structure caractéristique
    if (str_starts_with($head, "PK\x03\x04") && in_array($ext, ['docx', 'xlsx', 'pptx', 'odt', 'ods'], true)) {
        if (!class_exists('ZipArchive')) {
            return $ext;
        }
        $z = new ZipArchive();
        if ($z->open($path) !== true) {
            return null;
        }
        $ok = match ($ext) {
            'docx' => $z->locateName('word/document.xml') !== false,
            'xlsx' => $z->locateName('xl/workbook.xml') !== false,
            'pptx' => $z->locateName('ppt/presentation.xml') !== false,
            'odt'  => str_contains((string)$z->getFromName('mimetype'), 'opendocument.text'),
            'ods'  => str_contains((string)$z->getFromName('mimetype'), 'opendocument.spreadsheet'),
        };
        $z->close();
        return $ok ? $ext : null;
    }
    if ($ext === 'rtf' && str_starts_with($head, '{\rtf')) {
        return 'rtf';
    }
    // Texte brut (TXT, CSV) : pas d'octets binaires
    if (in_array($ext, ['txt', 'csv'], true) && (str_starts_with($mime, 'text/') || $mime === 'application/csv' || $mime === 'inode/x-empty')) {
        $sample = (string)file_get_contents($path, false, null, 0, 4096);
        return str_contains($sample, "\0") ? null : $ext;
    }
    return null;
}

/** Vérifie un document envoyé (taille, format réel). Retourne un message d'erreur ou null. */
function validate_doc_upload(array $f, string $label): ?string
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($f['error'] === UPLOAD_ERR_INI_SIZE) {
        return "« $label » dépasse la limite d'envoi du serveur (upload_max_filesize = " . ini_get('upload_max_filesize') . ', 6M minimum requis — voir Maintenance > Système).';
    }
    if ($f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > MAX_PDF_SIZE) {
        return "« $label » dépasse la taille maximale de 5 Mo.";
    }
    if ($f['error'] !== UPLOAD_ERR_OK) {
        return "Erreur lors de l'envoi de « $label ».";
    }
    if (!detect_doc_format($f['tmp_name'], $f['name'])) {
        return "« $label » : format non accepté. Formats autorisés : PDF, Word, Excel, PowerPoint, OpenOffice, texte (TXT, CSV, RTF) ou photo (JPG, PNG, WEBP, GIF, BMP).";
    }
    return null;
}

/** Enregistre un document validé. Retourne [chemin relatif, extension, mime] ou null. */
function store_doc(array $f, string $prefix): ?array
{
    if (($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !($ext = detect_doc_format($f['tmp_name'], $f['name']))) {
        return null;
    }
    $sub = date('Y/m');
    if (!is_dir(DOCS_PATH . '/' . $sub)) {
        mkdir(DOCS_PATH . '/' . $sub, 0775, true);
    }
    $name = $sub . '/' . $prefix . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
    return move_uploaded_file($f['tmp_name'], DOCS_PATH . '/' . $name) ? [$name, $ext, DOC_FORMATS[$ext][1]] : null;
}

/** Icône Bootstrap, couleur et type affiché selon le MIME du document */
function doc_icon(string $mime): array
{
    return match (true) {
        str_starts_with($mime, 'image/')                                   => ['bi-file-earmark-image-fill', '#7c3aed', 'Photo'],
        str_contains($mime, 'word') || str_contains($mime, 'opendocument.text') || $mime === 'application/rtf' => ['bi-file-earmark-word-fill', '#2563eb', 'Word'],
        str_contains($mime, 'excel') || str_contains($mime, 'spreadsheet') => ['bi-file-earmark-excel-fill', '#16a34a', 'Excel'],
        $mime === 'text/csv'                                               => ['bi-filetype-csv', '#16a34a', 'CSV'],
        str_contains($mime, 'powerpoint') || str_contains($mime, 'presentation') => ['bi-file-earmark-ppt-fill', '#ea580c', 'PowerPoint'],
        $mime === 'text/plain'                                             => ['bi-file-earmark-text-fill', '#64748b', 'Texte'],
        default                                                            => ['bi-file-earmark-pdf-fill', '#dc2626', 'PDF'],
    };
}

/** Le navigateur sait-il afficher ce type de document (sinon : téléchargement) ? */
function doc_viewable(string $mime): bool
{
    return $mime === 'application/pdf' || $mime === 'text/plain' || in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'], true);
}

function delete_stored(?string $rel, string $base = DOCS_PATH): void
{
    if ($rel && !str_contains($rel, '..') && is_file($base . '/' . $rel)) {
        @unlink($base . '/' . $rel);
    }
}

function human_size(int $b): string
{
    $u = ['o', 'Ko', 'Mo', 'Go'];
    $i = 0;
    while ($b >= 1024 && $i < 3) {
        $b /= 1024;
        $i++;
    }
    return round($b, 1) . ' ' . $u[$i];
}

/** Années disponibles (date de création des clients) pour les exports */
function client_years(?int $agenceId = null): array
{
    [$w, $p] = $agenceId === null ? scope_where() : ['agence_id = ?', [$agenceId]];
    $st = db()->prepare("SELECT DISTINCT YEAR(date_creation) y FROM clients WHERE $w ORDER BY y DESC");
    $st->execute($p);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

/* ---------------- Agences et cloisonnement des données ---------------- */

/** Accès global : super administrateur ou administrateur général (toutes les agences). */
function is_super(?array $u = null): bool
{
    $u ??= current_user();
    return in_array($u['role'] ?? '', GLOBAL_ROLES, true);
}

/** Strictement super administrateur (maintenance, journaux, comptes super admin). */
function is_superadmin(?array $u = null): bool
{
    $u ??= current_user();
    return ($u['role'] ?? '') === 'superadmin';
}

/** Habilitations que l'utilisateur connecté peut attribuer. */
function assignable_roles(): array
{
    return match (current_user()['role'] ?? '') {
        'superadmin' => ROLES,
        'admingen'   => array_diff_key(ROLES, ['superadmin' => 1]),
        'admin'      => ['agent' => ROLES['agent']],
        default      => [],
    };
}

/** Toutes les agences (cache par requête). */
function agences_all(): array
{
    static $all = null;
    if ($all === null) {
        $all = [];
        foreach (db()->query('SELECT * FROM agences ORDER BY ville, nom') as $a) {
            $all[(int)$a['id']] = $a;
        }
    }
    return $all;
}

function agences_active(): array
{
    return array_filter(agences_all(), fn($a) => (int)$a['is_active'] === 1);
}

function agence_name(?int $id): string
{
    return $id ? (agences_all()[$id]['nom'] ?? 'Agence #' . $id) : 'Toutes les agences';
}

/**
 * Agence dont les données sont visibles :
 *  - chargé de clientèle / chef d'agence : toujours son agence ;
 *  - super admin : l'agence choisie dans le sélecteur (null = toutes).
 */
function scope_agence_id(): ?int
{
    $u = current_user();
    if (!$u) {
        return -1;
    }
    if (!is_super($u)) {
        return (int)$u['agence_id'];
    }
    $sel = (int)($_SESSION['agence_id'] ?? 0);
    return $sel > 0 && isset(agences_all()[$sel]) ? $sel : null;
}

/** Fragment SQL de cloisonnement : [where, params]. */
function scope_where(string $col = 'agence_id'): array
{
    $id = scope_agence_id();
    return $id === null ? ['1=1', []] : ["$col = ?", [$id]];
}

/** Libellé du périmètre affiché (ex. « AGENCE DE KRIBI » ou « Toutes les agences »). */
function scope_label(): string
{
    return agence_name(scope_agence_id());
}

/** Un utilisateur peut-il accéder à ce client ? (super admin : tous ; autres : leur agence) */
function can_access_client(array $c): bool
{
    $u = current_user();
    return $u && (is_super($u) || (int)$c['agence_id'] === (int)$u['agence_id']);
}
