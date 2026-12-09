<?php
/**
 * Connexion PDO + installation automatique de la base au premier lancement.
 */
require_once is_file(__DIR__ . '/config.php') ? __DIR__ . '/config.php' : __DIR__ . '/config.example.php';

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $opts = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    try {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
    } catch (PDOException $e) {
        // 1049 = base inconnue -> on la crée
        if ((int)$e->getCode() === 1049 || str_contains($e->getMessage(), 'Unknown database')) {
            $tmp = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
            $tmp->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $tmp = null;
            $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, $opts);
        } else {
            http_response_code(500);
            die('<h2 style="font-family:sans-serif">Connexion à la base impossible.</h2><p style="font-family:sans-serif">Vérifiez que MySQL est démarré dans XAMPP et les paramètres de <code>includes/config.php</code>.</p>'
                . (APP_DEBUG ? '<pre>' . htmlspecialchars($e->getMessage()) . '</pre>' : ''));
        }
    }
    $pdo->exec("SET time_zone = '" . (new DateTime('now', new DateTimeZone(APP_TIMEZONE)))->format('P') . "'");
    install_schema($pdo);
    return $pdo;
}

function install_schema(PDO $pdo): void
{
    $exists = $pdo->query("SHOW TABLES LIKE 'settings'")->fetchColumn();
    if ($exists) {
        $v = (int)$pdo->query("SELECT svalue FROM settings WHERE skey = 'schema_version'")->fetchColumn();
        if ($v < 2) {
            migrate_v2($pdo);
        }
        if ($v < 3) {
            migrate_v3($pdo);
        }
        if ($v < 4) {
            migrate_v4($pdo);
        }
        if ($v < 5) {
            migrate_v5($pdo);
        }
        // Contrôle de structure à chaque nouvelle version de l'application, même si le numéro
        // de schéma est déjà à jour (base modifiée à la main, import externe, autre copie du code…).
        $checked = $pdo->query("SELECT svalue FROM settings WHERE skey = 'structure_checked'")->fetchColumn();
        if ($checked !== APP_VERSION) {
            ensure_structure($pdo);
            $pdo->prepare("INSERT INTO settings (skey, svalue) VALUES ('structure_checked', ?) ON DUPLICATE KEY UPDATE svalue = VALUES(svalue)")
                ->execute([APP_VERSION]);
        }
        return;
    }
    // database.sql crée les tables + le seul compte initial (super / Super123)
    run_schema_file($pdo);
}

function run_schema_file(PDO $pdo): void
{
    $sql = file_get_contents(dirname(__DIR__) . '/database.sql') ?: '';
    foreach (sql_split($sql) as $stmt) {
        $pdo->exec($stmt);
    }
}

function column_exists(PDO $pdo, string $table, string $col): bool
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $st->execute([$table, $col]);
    return (bool)$st->fetchColumn();
}

/**
 * Mise à jour v1 -> v2 : agences + documents multiples.
 * Les données existantes sont rattachées à une « AGENCE PRINCIPALE » à renommer ensuite.
 */
function migrate_v2(PDO $pdo): void
{
    run_schema_file($pdo); // crée agences et client_documents (les tables existantes sont conservées)

    $add = [
        ['users', 'agence_id', 'INT UNSIGNED NULL AFTER id'],
        ['clients', 'agence_id', 'INT UNSIGNED NULL AFTER id'],
        ['clients', 'created_by_id', 'INT UNSIGNED NULL AFTER date_creation'],
        ['clients', 'created_by_nom', 'VARCHAR(200) NULL AFTER created_by_id'],
        ['logs', 'agence_id', 'INT UNSIGNED NULL AFTER role'],
        ['logs', 'agence_nom', 'VARCHAR(120) NULL AFTER agence_id'],
        ['imports', 'agence_id', 'INT UNSIGNED NULL AFTER id'],
    ];
    foreach ($add as [$t, $c, $def]) {
        if (!column_exists($pdo, $t, $c)) {
            $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
        }
    }

    $hasData = (int)$pdo->query("SELECT (SELECT COUNT(*) FROM clients) + (SELECT COUNT(*) FROM users WHERE role <> 'superadmin')")->fetchColumn();
    if ($hasData > 0) {
        $agId = (int)$pdo->query("SELECT id FROM agences ORDER BY id LIMIT 1")->fetchColumn();
        if (!$agId) {
            $pdo->exec("INSERT INTO agences (nom, ville, code) VALUES ('AGENCE PRINCIPALE', 'Douala', 'PRINC')");
            $agId = (int)$pdo->lastInsertId();
        }
        $pdo->exec("UPDATE users SET agence_id = $agId WHERE role <> 'superadmin' AND agence_id IS NULL");
        $pdo->exec("UPDATE clients SET agence_id = $agId WHERE agence_id IS NULL");
        $pdo->exec("UPDATE imports SET agence_id = $agId WHERE agence_id IS NULL");
    }
    $pdo->exec('UPDATE clients SET created_by_id = gestionnaire_id, created_by_nom = gestionnaire_nom WHERE created_by_nom IS NULL');

    // Anciens champs doc_ouverture / doc_credit -> table client_documents
    if (column_exists($pdo, 'clients', 'doc_ouverture')) {
        $ins = $pdo->prepare('INSERT INTO client_documents (client_id, categorie, libelle, fichier, nom_original, taille, uploaded_by, uploaded_by_nom, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($pdo->query('SELECT id, doc_ouverture, doc_credit, gestionnaire_id, gestionnaire_nom, created_at FROM clients WHERE doc_ouverture IS NOT NULL OR doc_credit IS NOT NULL')->fetchAll() as $c) {
            foreach (['doc_ouverture' => ['ouverture', 'Ouverture de compte'], 'doc_credit' => ['credit', 'Crédit bancaire']] as $col => [$cat, $lbl]) {
                if ($c[$col]) {
                    $size = is_file(DOCS_PATH . '/' . $c[$col]) ? filesize(DOCS_PATH . '/' . $c[$col]) : 0;
                    $ins->execute([$c['id'], $cat, $lbl, $c[$col], basename($c[$col]), $size, $c['gestionnaire_id'], $c['gestionnaire_nom'], $c['created_at']]);
                }
            }
        }
        $pdo->exec('ALTER TABLE clients DROP COLUMN doc_ouverture, DROP COLUMN doc_credit');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM clients WHERE agence_id IS NULL')->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE clients MODIFY agence_id INT UNSIGNED NOT NULL');
    }
    foreach ([['clients', 'idx_agence', 'agence_id'], ['clients', 'idx_createur', 'created_by_nom'], ['users', 'idx_user_agence', 'agence_id'], ['logs', 'idx_log_agence', 'agence_id'], ['imports', 'idx_imp_agence', 'agence_id']] as [$t, $i, $c]) {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?');
        $st->execute([$t, $i]);
        if (!$st->fetchColumn()) {
            $pdo->exec("ALTER TABLE `$t` ADD INDEX `$i` (`$c`)");
        }
    }
    $pdo->exec("UPDATE settings SET svalue = '2' WHERE skey = 'schema_version'");
}

/** Mise à jour v2 -> v3 : rôle Administrateur général, formats de documents, apparence, sauvegardes automatiques. */
function migrate_v3(PDO $pdo): void
{
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('agent','admin','admingen','superadmin') NOT NULL DEFAULT 'agent'");
    foreach ([
        ['users', 'theme_font', "VARCHAR(10) NOT NULL DEFAULT 'md' AFTER theme_layout"],
        ['users', 'theme_density', "VARCHAR(12) NOT NULL DEFAULT 'comfortable' AFTER theme_font"],
        ['users', 'theme_sidebar', "VARCHAR(10) NOT NULL DEFAULT 'light' AFTER theme_density"],
        ['users', 'theme_radius', "VARCHAR(10) NOT NULL DEFAULT 'round' AFTER theme_sidebar"],
        ['client_documents', 'mime', "VARCHAR(100) NOT NULL DEFAULT 'application/pdf' AFTER nom_original"],
    ] as [$t, $c, $def]) {
        if (!column_exists($pdo, $t, $c)) {
            $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
        }
    }
    run_schema_file($pdo); // nouveaux paramètres (INSERT IGNORE)
    $pdo->exec("UPDATE settings SET svalue = '3' WHERE skey = 'schema_version'");
}

/** Mise à jour v3 -> v4 : troisième catégorie de documents « Autres documents ». */
function migrate_v4(PDO $pdo): void
{
    $pdo->exec("ALTER TABLE client_documents MODIFY categorie ENUM('ouverture','credit','autre') NOT NULL");
    $pdo->exec("UPDATE settings SET svalue = '4' WHERE skey = 'schema_version'");
}

/**
 * Ajoute ce qui manque (colonnes, tables, index, catégorie « autre ») sans rien supprimer.
 * Sans effet sur une base déjà conforme.
 */
function ensure_structure(PDO $pdo): void
{
    $type = (string)$pdo->query("SELECT column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'client_documents' AND column_name = 'categorie'")->fetchColumn();
    if ($type !== '' && stripos($type, "'autre'") === false && stripos($type, 'enum(') === 0) {
        // On conserve les valeurs existantes et on ajoute « autre »
        $pdo->exec('ALTER TABLE client_documents MODIFY categorie ' . substr($type, 0, -1) . ",'autre') NOT NULL");
    }
    $before = (string)$pdo->query("SELECT svalue FROM settings WHERE skey = 'schema_version'")->fetchColumn();
    migrate_v5($pdo); // idempotent : n'ajoute que les éléments absents
    // migrate_v5 écrit '5' : on ne fait jamais redescendre un numéro supérieur
    if ((int)$before > 5) {
        $pdo->prepare("UPDATE settings SET svalue = ? WHERE skey = 'schema_version'")->execute([$before]);
    }
}

/**
 * Mise à jour v4 -> v5 : régions des agences, date d'expiration de la CNI,
 * historique avant/après des fiches, droits de modification temporaires.
 */
function migrate_v5(PDO $pdo): void
{
    foreach ([
        ['agences', 'region', 'VARCHAR(40) NULL AFTER nom'],
        ['users', 'edit_grant_until', 'DATETIME NULL AFTER last_login'],
        ['users', 'edit_grant_by', 'VARCHAR(200) NULL AFTER edit_grant_until'],
        ['clients', 'cni_expiration', 'DATE NULL AFTER cni'],
    ] as [$t, $c, $def]) {
        if (!column_exists($pdo, $t, $c)) {
            $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $def");
        }
    }
    $hasIdx = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'clients' AND index_name = 'idx_cni_exp'")->fetchColumn();
    if (!$hasIdx) {
        $pdo->exec('ALTER TABLE clients ADD INDEX idx_cni_exp (cni_expiration)');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS client_history (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, client_id INT UNSIGNED NOT NULL, user_id INT UNSIGNED NULL, user_nom VARCHAR(200) NULL,
        action VARCHAR(30) NOT NULL, champ VARCHAR(80) NULL, ancienne TEXT NULL, nouvelle TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, INDEX idx_hist_client (client_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    // Région déduite de la ville pour les agences existantes (modifiable ensuite)
    $up = $pdo->prepare('UPDATE agences SET region = ? WHERE id = ?');
    foreach ($pdo->query('SELECT id, ville FROM agences WHERE region IS NULL')->fetchAll() as $a) {
        if ($r = region_of_city((string)$a['ville'])) {
            $up->execute([$r, $a['id']]);
        }
    }
    $pdo->exec("UPDATE settings SET svalue = '5' WHERE skey = 'schema_version'");
}

/**
 * Découpe un script SQL en requêtes (respecte les chaînes et commentaires).
 */
function sql_split(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $q = null; // guillemet ouvert
    for ($i = 0; $i < $len; $i++) {
        $c = $sql[$i];
        if ($q === null) {
            if ($c === '-' && ($sql[$i + 1] ?? '') === '-') { // commentaire ligne
                $nl = strpos($sql, "\n", $i);
                $i = $nl === false ? $len : $nl;
                continue;
            }
            if ($c === '/' && ($sql[$i + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                continue;
            }
            if ($c === "'" || $c === '"' || $c === '`') {
                $q = $c;
            } elseif ($c === ';') {
                if (trim($buf) !== '') {
                    $out[] = trim($buf);
                }
                $buf = '';
                continue;
            }
        } else {
            if ($c === '\\') {
                $buf .= $c . ($sql[$i + 1] ?? '');
                $i++;
                continue;
            }
            if ($c === $q) {
                $q = null;
            }
        }
        $buf .= $c;
    }
    if (trim($buf) !== '') {
        $out[] = trim($buf);
    }
    return $out;
}
