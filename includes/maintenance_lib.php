<?php
/** Outils de maintenance : sauvegarde / restauration SQL, intégrité des fichiers. */

const APP_TABLES = ['agences', 'users', 'imports', 'clients', 'client_documents', 'client_history', 'logs', 'settings'];

/** Exporte toute la base en SQL dans $path (ou dans storage/backups). Retourne le chemin. */
function dump_database(string $path): string
{
    $pdo = db();
    $fh = fopen($path, 'w');
    fwrite($fh, "-- " . APP_NAME . " v" . APP_VERSION . " — sauvegarde du " . date('d/m/Y H:i:s') . "\n-- Base : " . DB_NAME . "\n\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");
    foreach (APP_TABLES as $t) {
        $create = $pdo->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        fwrite($fh, "DROP TABLE IF EXISTS `$t`;\n$create;\n\n");
        $stmt = $pdo->query("SELECT * FROM `$t`");
        $batch = [];
        $cols = null;
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $cols ??= '`' . implode('`,`', array_keys($row)) . '`';
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
            if (count($batch) >= 200) {
                fwrite($fh, "INSERT INTO `$t` ($cols) VALUES\n" . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) {
            fwrite($fh, "INSERT INTO `$t` ($cols) VALUES\n" . implode(",\n", $batch) . ";\n");
        }
        fwrite($fh, "\n");
    }
    fwrite($fh, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($fh);
    return $path;
}

/** Ancienne sauvegarde SQL seule (conservée pour compatibilité). */
function backup_database(): string
{
    $file = 'mfa_backup_' . date('Ymd_His') . '.sql';
    dump_database(BACKUPS_PATH . '/' . $file);
    return $file;
}

/**
 * Sauvegarde COMPLÈTE dans une seule archive ZIP :
 * base de données (clients, utilisateurs/profils, agences, documents, journaux, paramètres)
 * + tous les fichiers scannés (PDF, Word, photos) + photos de profil + manifeste.
 * $type : full (manuelle) | auto (automatique) | safety (avant restauration)
 */
function full_backup(string $type = 'full'): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException("L'extension PHP « zip » est requise pour la sauvegarde complète (activez extension=zip dans php.ini).");
    }
    @set_time_limit(0);
    $file = 'mfa_' . $type . '_' . date('Ymd_His') . '.zip';
    $zipPath = BACKUPS_PATH . '/' . $file;
    $sqlTmp = TMP_PATH . '/dump_' . bin2hex(random_bytes(4)) . '.sql';
    dump_database($sqlTmp);

    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($sqlTmp);
        throw new RuntimeException("Impossible de créer l'archive de sauvegarde.");
    }
    $zip->addFile($sqlTmp, 'database.sql');
    $counts = ['documents' => 0, 'avatars' => 0];
    foreach (['documents' => DOCS_PATH, 'avatars' => AVATARS_PATH] as $prefix => $dir) {
        if (!is_dir($dir)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && !in_array($f->getFilename(), ['.gitkeep', '.htaccess'], true)) {
                $zip->addFile($f->getPathname(), $prefix . '/' . str_replace('\\', '/', substr($f->getPathname(), strlen($dir) + 1)));
                $counts[$prefix]++;
            }
        }
    }
    $db = db()->query('SELECT (SELECT COUNT(*) FROM clients) clients, (SELECT COUNT(*) FROM users) users, (SELECT COUNT(*) FROM agences) agences, (SELECT COUNT(*) FROM client_documents) docs')->fetch();
    $zip->addFromString('manifest.json', json_encode([
        'app' => APP_NAME, 'version' => APP_VERSION, 'schema' => (int)setting('schema_version', 3),
        'created_at' => date('c'), 'type' => $type, 'database' => DB_NAME,
        'counts' => array_map('intval', $db) + $counts,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    $ok = $zip->close();
    @unlink($sqlTmp);
    if (!$ok || !is_file($zipPath)) {
        throw new RuntimeException("Échec de l'écriture de l'archive (espace disque ?).");
    }
    $copy = copy_backup_offsite($file);
    return ['file' => $file, 'size' => filesize($zipPath), 'counts' => array_map('intval', $db) + $counts, 'copy' => $copy];
}

/** Copie de la sauvegarde dans le dossier secondaire configuré (disque externe, réseau…). */
function copy_backup_offsite(string $file): ?string
{
    $dir = normalize_dir_path((string)setting('backup_copy_dir', ''));
    if ($dir === '') {
        return null;
    }
    if (!dir_is_writable($dir)) {
        return 'ERREUR : dossier de copie inaccessible en écriture (' . $dir . ')';
    }
    $target = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $file;
    return @copy(BACKUPS_PATH . '/' . $file, $target) ? $target : 'ERREUR : copie impossible vers ' . $dir;
}

/** Chemin de dossier normalisé (« D: » -> « D:\ », séparateurs finaux retirés sauf racine). */
function normalize_dir_path(string $p): string
{
    $p = trim($p, " \t\n\r\0\x0B\"");
    if ($p === '') {
        return '';
    }
    if (preg_match('/^[A-Za-z]:[\\\\\/]?$/', $p)) {
        return strtoupper($p[0]) . ':\\';
    }
    if ($p === '/' || $p === '\\') {
        return $p;
    }
    return rtrim($p, '/\\');
}

/** Test d'écriture réel (is_writable n'est pas fiable sous Windows). */
function dir_is_writable(string $dir): bool
{
    if ($dir === '' || !is_dir($dir)) {
        return false;
    }
    $test = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.mfa_test_' . bin2hex(random_bytes(4));
    if (@file_put_contents($test, 'test') === false) {
        return false;
    }
    @unlink($test);
    return true;
}

/** Ne conserve que les N dernières sauvegardes automatiques (serveur + dossier de copie). */
function prune_auto_backups(): int
{
    $keep = max(1, (int)setting('backup_keep', 7));
    $n = 0;
    $dirs = [BACKUPS_PATH];
    $copy = normalize_dir_path((string)setting('backup_copy_dir', ''));
    if ($copy !== '' && dir_is_writable($copy)) {
        $dirs[] = rtrim($copy, '/\\');
    }
    foreach ($dirs as $dir) {
        $files = glob($dir . '/mfa_auto_*.zip') ?: [];
        rsort($files); // les noms contiennent la date : tri décroissant = plus récents d'abord
        foreach (array_slice($files, $keep) as $f) {
            if (@unlink($f)) {
                $n++;
            }
        }
    }
    return $n;
}

/** Restaure une archive complète (ZIP) : base + documents + photos de profil. */
function restore_full(string $zipPath): array
{
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException("L'extension PHP « zip » est requise.");
    }
    @set_time_limit(0);
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true || $zip->locateName('database.sql') === false || $zip->locateName('manifest.json') === false) {
        throw new RuntimeException("Archive invalide : ce n'est pas une sauvegarde complète MicroFinance Archive.");
    }
    $manifest = json_decode((string)$zip->getFromName('manifest.json'), true) ?: [];
    // Sécurité : aucun chemin hors des dossiers attendus
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = $zip->getNameIndex($i);
        if (str_contains($n, '..') || !preg_match('#^(database\.sql|manifest\.json|documents/.+|avatars/.+)$#', $n)) {
            $zip->close();
            throw new RuntimeException('Archive refusée : contenu inattendu (' . $n . ').');
        }
    }
    $tmp = TMP_PATH . '/restore_' . bin2hex(random_bytes(4));
    mkdir($tmp, 0775, true);
    if (!$zip->extractTo($tmp)) {
        $zip->close();
        throw new RuntimeException("Impossible d'extraire l'archive.");
    }
    $zip->close();

    // L'historique des fiches suit la sauvegarde restaurée (une sauvegarde ancienne n'en contient pas)
    db()->exec('DROP TABLE IF EXISTS client_history');
    $statements = restore_sql($tmp . '/database.sql');
    foreach (['documents' => DOCS_PATH, 'avatars' => AVATARS_PATH] as $sub => $dir) {
        clear_dir_files($dir);
        if (is_dir($tmp . '/' . $sub)) {
            copy_dir($tmp . '/' . $sub, $dir);
        }
    }
    remove_dir($tmp);
    remove_dir(TMP_PATH . '/thumbs');
    remove_dir(TMP_PATH . '/cache');
    // Une ancienne sauvegarde (schéma plus ancien) est mise à jour automatiquement
    install_schema(db());
    return ['statements' => $statements, 'manifest' => $manifest];
}

function restore_sql(string $path): int
{
    $sql = file_get_contents($path);
    if ($sql === false || !str_contains($sql, 'CREATE TABLE')) {
        throw new RuntimeException('Fichier de sauvegarde invalide.');
    }
    $n = 0;
    $pdo = db();
    foreach (sql_split($sql) as $stmt) {
        $pdo->exec($stmt);
        $n++;
    }
    return $n;
}

function clear_dir_files(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) {
        if (in_array($f->getFilename(), ['.gitkeep', '.htaccess'], true) && $f->getPath() === $dir) {
            continue;
        }
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
}

function copy_dir(string $from, string $to): void
{
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $f) {
        $target = $to . '/' . substr($f->getPathname(), strlen($from) + 1);
        if ($f->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            if (!is_dir(dirname($target))) {
                mkdir(dirname($target), 0775, true);
            }
            copy($f->getPathname(), $target);
        }
    }
}

function remove_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

function list_backups(): array
{
    $out = [];
    foreach (array_merge(glob(BACKUPS_PATH . '/mfa_*.sql') ?: [], glob(BACKUPS_PATH . '/mfa_*.zip') ?: []) as $f) {
        $b = basename($f);
        $type = preg_match('/^mfa_(full|auto|safety|backup|documents|upload)_/', $b, $m) ? $m[1] : 'autre';
        $out[] = ['name' => $b, 'size' => filesize($f), 'date' => filemtime($f), 'type' => $type, 'restorable' => in_array($type, ['full', 'auto', 'safety', 'backup', 'upload'], true)];
    }
    usort($out, fn($a, $b) => $b['date'] <=> $a['date'] ?: strcmp($b['name'], $a['name']));
    return $out;
}

function valid_backup_name(string $n): bool
{
    return (bool)preg_match('/^mfa_(backup|documents|upload|full|auto|safety)_\d{8}_\d{6}\.(sql|zip)$/', $n) && is_file(BACKUPS_PATH . '/' . $n);
}

/* ---------------- Planification des sauvegardes automatiques ---------------- */

const BACKUP_MODES = [
    'daily'    => 'Chaque jour',
    'weekly'   => 'Certains jours de la semaine',
    'monthly'  => 'Chaque mois',
    'interval' => 'Toutes les X heures',
    'once'     => 'Une seule fois (date précise)',
    'dates'    => 'Dates choisies sur le calendrier',
];
const JOURS_SEMAINE = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

/** Configuration de la planification (avec reprise des anciens réglages v2.2). */
function backup_schedule(?array $src = null): array
{
    $g = fn($k, $d = '') => $src !== null ? (string)($src[$k] ?? $d) : (string)(setting($k) ?? $d);
    $mode = $g('backup_mode');
    if ($src === null && $mode === '') { // ancien format
        $mode = setting('backup_frequency') === 'weekly' ? 'weekly' : 'daily';
    }
    $time = $g('backup_time');
    if ($src === null && $time === '') {
        $time = sprintf('%02d:00', (int)setting('backup_hour', 20));
    }
    $weekdays = $g('backup_weekdays');
    if ($src === null && $weekdays === '') {
        $weekdays = (string)(int)setting('backup_weekday', 5);
    }
    $cfg = [
        'mode'      => array_key_exists($mode, BACKUP_MODES) ? $mode : 'daily',
        'time'      => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '20:00',
        'weekdays'  => array_values(array_unique(array_filter(array_map('intval', explode(',', $weekdays)), fn($d) => $d >= 1 && $d <= 7))),
        'monthday'  => in_array($g('backup_monthday', '1'), array_merge(array_map('strval', range(1, 28)), ['last']), true) ? $g('backup_monthday', '1') : '1',
        'interval'  => in_array((int)$g('backup_interval', '6'), [1, 2, 3, 4, 6, 8, 12], true) ? (int)$g('backup_interval', '6') : 6,
        'start'     => preg_match('/^\d{4}-\d{2}-\d{2}$/', $g('backup_start_date')) ? $g('backup_start_date') : '',
        'once'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', $g('backup_once_date')) ? $g('backup_once_date') : '',
        'dates'     => array_values(array_unique(array_filter(explode(',', $g('backup_dates')), fn($d) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)))),
    ];
    sort($cfg['weekdays']);
    sort($cfg['dates']);
    return $cfg;
}

/** Toutes les échéances (timestamps) comprises entre $from et $to. */
function backup_slots(array $cfg, int $from, int $to, int $limit = 500): array
{
    [$h, $m] = array_map('intval', explode(':', $cfg['time']));
    $startTs = $cfg['start'] ? strtotime($cfg['start'] . ' 00:00:00') : 0;
    $from = max($from, $startTs);
    $out = [];
    if ($to < $from) {
        return [];
    }
    $at = fn(string $day) => mktime($h, $m, 0, (int)substr($day, 5, 2), (int)substr($day, 8, 2), (int)substr($day, 0, 4));
    switch ($cfg['mode']) {
        case 'once':
            if ($cfg['once'] && ($t = $at($cfg['once'])) >= $from && $t <= $to) {
                $out[] = $t;
            }
            return $out;
        case 'dates':
            foreach ($cfg['dates'] as $d) {
                if (($t = $at($d)) >= $from && $t <= $to) {
                    $out[] = $t;
                }
            }
            return array_slice($out, 0, $limit);
        case 'interval':
            $step = $cfg['interval'] * 3600;
            $anchor = $at($cfg['start'] ?: '2026-01-01');
            $k = max(0, (int)ceil(($from - $anchor) / $step));
            for ($t = $anchor + $k * $step; $t <= $to && count($out) < $limit; $t += $step) {
                if ($t >= $from) {
                    $out[] = $t;
                }
            }
            return $out;
    }
    // Modes par jour : quotidien, hebdomadaire, mensuel
    $day = strtotime(date('Y-m-d', $from) . ' 00:00:00');
    for ($i = 0; $i < 800 && $day <= $to && count($out) < $limit; $i++, $day = strtotime('+1 day', $day)) {
        $ok = match ($cfg['mode']) {
            'weekly'  => in_array((int)date('N', $day), $cfg['weekdays'], true),
            'monthly' => $cfg['monthday'] === 'last' ? date('j', $day) === date('t', $day) : (int)date('j', $day) === (int)$cfg['monthday'],
            default   => true,
        };
        if ($ok && ($t = $at(date('Y-m-d', $day))) >= $from && $t <= $to) {
            $out[] = $t;
        }
    }
    return $out;
}

/** Dernière échéance passée (0 si aucune). */
function backup_last_slot(?int $now = null, ?array $cfg = null): int
{
    $now ??= time();
    $cfg ??= backup_schedule();
    $since = max($now - 400 * 86400, (int)strtotime((string)setting('backup_schedule_saved_at', '2000-01-01')));
    $slots = backup_slots($cfg, $since, $now, 100000);
    return $slots ? end($slots) : 0;
}

/** Prochaines échéances. */
function backup_next_slots(int $n = 5, ?array $cfg = null, ?int $now = null): array
{
    $now ??= time();
    return backup_slots($cfg ?? backup_schedule(), $now + 1, $now + 400 * 86400, $n);
}

function backup_next_slot(): int
{
    return backup_next_slots(1)[0] ?? 0;
}

/** Description lisible de la planification. */
function backup_schedule_label(?array $cfg = null): string
{
    $cfg ??= backup_schedule();
    $hm = str_replace(':', ' h ', $cfg['time']);
    $jours = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];
    $label = match ($cfg['mode']) {
        'daily'    => "Chaque jour à $hm",
        'weekly'   => 'Chaque ' . implode(', ', array_map(fn($d) => $jours[$d], $cfg['weekdays'])) . " à $hm",
        'monthly'  => ($cfg['monthday'] === 'last' ? 'Le dernier jour de chaque mois' : 'Le ' . $cfg['monthday'] . ' de chaque mois') . " à $hm",
        'interval' => ($cfg['interval'] === 1 ? 'Toutes les heures' : 'Toutes les ' . $cfg['interval'] . ' heures') . ", en commençant à $hm",
        'once'     => 'Une seule fois, le ' . ($cfg['once'] ? date('d/m/Y', strtotime($cfg['once'])) : '—') . " à $hm",
        'dates'    => count($cfg['dates']) . " date(s) choisie(s), à $hm",
    };
    if ($cfg['start'] && in_array($cfg['mode'], ['daily', 'weekly', 'monthly', 'interval'], true)) {
        $label .= ', à partir du ' . date('d/m/Y', strtotime($cfg['start']));
    }
    return $label;
}

function backup_is_due(): bool
{
    if (setting('backup_auto') !== '1') {
        return false;
    }
    $ls = backup_last_slot();
    $last = setting('last_auto_backup');
    return $ls > 0 && (!$last || strtotime($last) < $ls);
}

/** Lance la sauvegarde automatique si elle est due (verrou anti-doublon). Retourne le résultat ou null. */
function run_auto_backup_if_due(bool $force = false): ?array
{
    if (!$force && !backup_is_due()) {
        return null;
    }
    $lock = fopen(TMP_PATH . '/backup.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return null; // une sauvegarde est déjà en cours
    }
    try {
        // Revérifie sous verrou (autre processus a pu terminer entre-temps)
        $last = db()->query("SELECT svalue FROM settings WHERE skey = 'last_auto_backup'")->fetchColumn();
        if (!$force && ($last && strtotime($last) >= backup_last_slot())) {
            return null;
        }
        $r = full_backup('auto');
        setting_set('last_auto_backup', date('Y-m-d H:i:s'));
        $pruned = prune_auto_backups();
        log_action('BACKUP_AUTO', 'Sauvegarde automatique : ' . $r['file'] . ' (' . human_size($r['size']) . ', ' . $r['counts']['documents'] . ' document(s))'
            . ($r['copy'] ? ' — copie : ' . $r['copy'] : '') . ($pruned ? " — $pruned ancienne(s) supprimée(s)" : ''), ['id' => null, 'username' => 'système', 'role' => 'system']);
        return $r;
    } catch (Throwable $e) {
        log_action('BACKUP_AUTO_ERROR', mb_substr($e->getMessage(), 0, 400), ['id' => null, 'username' => 'système', 'role' => 'system']);
        return ['error' => $e->getMessage()];
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function dir_size(string $dir): int
{
    $s = 0;
    if (!is_dir($dir)) {
        return 0;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        $s += $f->isFile() ? $f->getSize() : 0;
    }
    return $s;
}

/** Documents référencés mais absents, et fichiers présents mais non référencés. */
function integrity_report(): array
{
    $referenced = [];
    $missing = [];
    foreach (db()->query('SELECT d.id doc_id, d.fichier, d.categorie, d.libelle, c.id, c.reference, c.nom, c.prenom, c.agence_id FROM client_documents d JOIN clients c ON c.id = d.client_id') as $d) {
        $referenced[$d['fichier']] = true;
        if (!is_file(DOCS_PATH . '/' . $d['fichier'])) {
            $missing[] = $d;
        }
    }
    $orphanRows = db()->query('SELECT COUNT(*) FROM client_documents d LEFT JOIN clients c ON c.id = d.client_id WHERE c.id IS NULL')->fetchColumn();
    $orphans = [];
    if (is_dir(DOCS_PATH)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(DOCS_PATH, FilesystemIterator::SKIP_DOTS)) as $f) {
            if (!$f->isFile() || $f->getFilename() === '.gitkeep') {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen(DOCS_PATH) + 1));
            if (!isset($referenced[$rel])) {
                $orphans[] = ['file' => $rel, 'size' => $f->getSize()];
            }
        }
    }
    $avatarRefs = array_flip(array_filter(db()->query('SELECT avatar FROM users')->fetchAll(PDO::FETCH_COLUMN)));
    $orphanAvatars = [];
    foreach (glob(AVATARS_PATH . '/*') ?: [] as $f) {
        if (is_file($f) && basename($f) !== '.gitkeep' && !isset($avatarRefs[basename($f)])) {
            $orphanAvatars[] = basename($f);
        }
    }
    return ['missing' => $missing, 'orphans' => $orphans, 'orphan_avatars' => $orphanAvatars, 'orphan_rows' => (int)$orphanRows];
}

/* ---------------- Santé du système ---------------- */

/** Bilan de santé : espace disque, base, mémoire MySQL, sauvegardes, temps de réponse. */
function system_health(): array
{
    $pdo = db();
    $items = [];
    $advice = [];
    $add = function (string $level, string $icon, string $label, string $value, string $detail) use (&$items) {
        $items[] = compact('level', 'icon', 'label', 'value', 'detail');
    };

    // Espace disque
    $free = (int)@disk_free_space(STORAGE_PATH);
    $total = (int)@disk_total_space(STORAGE_PATH);
    $pct = $total ? round($free / $total * 100) : null;
    $lvl = ($pct !== null && ($pct < 5 || $free < 2 * 1073741824)) ? 'bad' : (($pct !== null && ($pct < 15 || $free < 10 * 1073741824)) ? 'warn' : 'ok');
    $add($lvl, 'bi-device-hdd', 'Espace disque libre', $free ? human_size($free) : '—', $total ? "$pct % libre sur " . human_size($total) : 'Information indisponible');
    if ($lvl !== 'ok') {
        $advice[] = [$lvl, "Espace disque faible : libérez de la place (anciennes sauvegardes, fichiers temporaires) ou prévoyez un disque plus grand. Gardez une copie des sauvegardes sur un disque externe."];
    }

    // Base de données
    $tables = $pdo->query("SELECT table_name t, table_rows r, data_length + index_length s FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY s DESC")->fetchAll();
    $dbSize = array_sum(array_map(fn($t) => (int)$t['s'], $tables));
    $c = $pdo->query('SELECT (SELECT COUNT(*) FROM clients) c, (SELECT COUNT(*) FROM client_documents) d, (SELECT IFNULL(SUM(taille),0) FROM client_documents) b, (SELECT COUNT(*) FROM logs) l')->fetch();
    $add('ok', 'bi-database', 'Base de données', human_size($dbSize), number_format((int)$c['c'], 0, ',', ' ') . ' clients · ' . number_format((int)$c['l'], 0, ',', ' ') . ' entrées de journal');
    $add('ok', 'bi-archive', 'Documents archivés', number_format((int)$c['d'], 0, ',', ' '), human_size((int)$c['b']) . ' de fichiers');

    // Mémoire MySQL (innodb_buffer_pool_size)
    $bp = (int)($pdo->query("SHOW VARIABLES LIKE 'innodb_buffer_pool_size'")->fetch(PDO::FETCH_NUM)[1] ?? 0);
    $lvl = $bp && $bp < 64 * 1048576 && $dbSize > $bp ? 'bad' : ($bp && $bp < 256 * 1048576 && $dbSize > $bp / 2 ? 'warn' : 'ok');
    $add($lvl, 'bi-memory', 'Mémoire MySQL', $bp ? human_size($bp) : '—', 'innodb_buffer_pool_size · base : ' . human_size($dbSize));
    if ($lvl !== 'ok') {
        $advice[] = [$lvl, 'La mémoire de MySQL est trop faible pour la taille de la base : l\'application ralentit. Dans <code>C:\xampp\mysql\bin\my.ini</code>, mettez <code>innodb_buffer_pool_size = 1G</code> (environ 25 % de la RAM du serveur), puis redémarrez MySQL depuis XAMPP.'];
    }

    // Temps de réponse de la base
    $t0 = microtime(true);
    $pdo->query("SELECT COUNT(*) FROM clients c WHERE EXISTS (SELECT 1 FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'ouverture')")->fetchColumn();
    $ms = (int)round((microtime(true) - $t0) * 1000);
    $lvl = $ms > 1500 ? 'bad' : ($ms > 400 ? 'warn' : 'ok');
    $add($lvl, 'bi-speedometer2', 'Temps de réponse', "$ms ms", 'Requête test sur tous les clients et documents');
    if ($lvl !== 'ok') {
        $advice[] = [$lvl, 'La base répond lentement. Vérifiez la mémoire MySQL, lancez « Optimiser les tables » (onglet Intégrité) et excluez le dossier XAMPP de l\'analyse antivirus.'];
    }
    if (DB_HOST === 'localhost') {
        $advice[] = ['warn', 'Dans <code>includes/config.php</code>, remplacez <code>DB_HOST = \'localhost\'</code> par <code>\'127.0.0.1\'</code> : sous Windows, « localhost » peut ajouter environ 1 seconde à chaque page.'];
    }

    // Sauvegardes
    $files = glob(BACKUPS_PATH . '/*.zip') ?: [];
    $last = $files ? max(array_map('filemtime', $files)) : 0;
    $age = $last ? (int)floor((time() - $last) / 86400) : null;
    $lvl = $age === null ? 'bad' : ($age > 7 ? 'warn' : 'ok');
    $add($lvl, 'bi-database-check', 'Dernière sauvegarde', $last ? date('d/m/Y H:i', $last) : 'Aucune', $age === null ? 'Aucune sauvegarde sur le serveur' : ($age === 0 ? "Aujourd'hui" : "Il y a $age jour(s)") . ' · ' . count($files) . ' archive(s), ' . human_size(array_sum(array_map('filesize', $files))));
    if ($lvl !== 'ok') {
        $advice[] = [$lvl, 'Aucune sauvegarde récente : créez-en une maintenant (onglet Sauvegardes) et activez la sauvegarde automatique.'];
    }

    // Mode débogage
    if (APP_DEBUG) {
        $add('warn', 'bi-bug', 'Mode', 'Débogage', 'À désactiver en production');
        $advice[] = ['warn', 'Mettez <code>APP_DEBUG</code> à <code>false</code> dans <code>includes/config.php</code> pour la mise en production.'];
    }

    // Croissance sur 30 jours -> autonomie du disque
    $g = $pdo->query('SELECT (SELECT COUNT(*) FROM clients WHERE created_at >= NOW() - INTERVAL 30 DAY) c,
                             (SELECT COUNT(*) FROM client_documents WHERE created_at >= NOW() - INTERVAL 30 DAY) d,
                             (SELECT IFNULL(SUM(taille),0) FROM client_documents WHERE created_at >= NOW() - INTERVAL 30 DAY) b')->fetch();
    $bytes = (int)$g['b'];
    // Les sauvegardes automatiques conservées dupliquent les documents : on en tient compte
    $perMonth = $bytes * (1 + max(0, (int)setting('backup_keep', 7)) / 10);
    $months = $perMonth > 0 && $free ? (int)floor($free / $perMonth) : null;
    if ($months !== null && $months < 6) {
        $advice[] = [$months < 2 ? 'bad' : 'warn', "Au rythme actuel, l'espace disque libre sera épuisé dans environ $months mois."];
    }

    $levels = array_column($items, 'level');
    $global = in_array('bad', $levels, true) ? 'bad' : (in_array('warn', $levels, true) ? 'warn' : 'ok');
    return [
        'global' => $global, 'items' => $items, 'advice' => $advice, 'tables' => $tables,
        'growth' => ['clients' => (int)$g['c'], 'docs' => (int)$g['d'], 'bytes' => $bytes, 'months' => $months],
        'cache_files' => count(glob(TMP_PATH . '/cache/*.cache') ?: []),
    ];
}
