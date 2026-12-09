<?php
/**
 * Explorateur de dossiers du serveur (bouton « Parcourir » du dossier de copie des sauvegardes).
 * Liste uniquement des dossiers (jamais le contenu des fichiers). Super administrateur uniquement.
 *   GET  ?path=...            -> dossiers du chemin (vide = lecteurs / racine)
 *   POST {action:mkdir, path, name} -> crée un sous-dossier
 *   POST {action:test, path}        -> test d'écriture
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/maintenance_lib.php';
require_login();
require_perm('app.maintenance');

$isWin = DIRECTORY_SEPARATOR === '\\';
$join = fn(string $dir, string $name) => rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $in = json_decode(file_get_contents('php://input'), true) ?: [];
    $path = normalize_dir_path((string)($in['path'] ?? ''));
    if (($in['action'] ?? '') === 'test') {
        json_out(['ok' => true, 'writable' => dir_is_writable($path), 'exists' => is_dir($path)]);
    }
    if (($in['action'] ?? '') === 'mkdir') {
        $name = trim((string)($in['name'] ?? ''));
        if ($name === '' || preg_match('#[\\\\/:*?"<>|]#', $name) || $name === '.' || $name === '..' || mb_strlen($name) > 80) {
            json_out(['ok' => false, 'error' => 'Nom de dossier invalide.'], 422);
        }
        if (!is_dir($path)) {
            json_out(['ok' => false, 'error' => 'Dossier parent introuvable.'], 404);
        }
        $new = $join($path, $name);
        if (!is_dir($new) && !@mkdir($new, 0775)) {
            json_out(['ok' => false, 'error' => "Impossible de créer le dossier (droits insuffisants ?)."], 422);
        }
        log_action('MAINT_MKDIR', "Dossier créé pour les sauvegardes : $new");
        json_out(['ok' => true, 'path' => $new]);
    }
    json_out(['ok' => false, 'error' => 'Action inconnue'], 400);
}

$path = normalize_dir_path((string)($_GET['path'] ?? ''));

// Lecteurs (Windows) ou racine (Linux/Mac)
$drives = [];
if ($isWin) {
    foreach (range('A', 'Z') as $l) {
        if (@is_dir("$l:\\")) {
            $drives[] = ['name' => "$l:", 'path' => "$l:\\"];
        }
    }
} else {
    $drives[] = ['name' => '/', 'path' => '/'];
}
if ($path === '') {
    json_out(['ok' => true, 'path' => '', 'parent' => null, 'dirs' => $drives, 'drives' => $drives, 'writable' => false, 'root' => true]);
}
if (!@is_dir($path)) {
    json_out(['ok' => false, 'error' => "Dossier introuvable ou inaccessible : $path", 'drives' => $drives]);
}

$dirs = [];
$skip = ['$recycle.bin', 'system volume information', 'recovery', 'config.msi', 'msocache', 'proc', 'sys', 'dev'];
foreach (@scandir($path) ?: [] as $name) {
    if ($name === '.' || $name === '..' || str_starts_with($name, '.') || in_array(strtolower($name), $skip, true)) {
        continue;
    }
    $full = $join($path, $name);
    if (@is_dir($full)) {
        $dirs[] = ['name' => $name, 'path' => $full];
    }
    if (count($dirs) >= 500) {
        break;
    }
}
usort($dirs, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
$parent = dirname($path);
$isRoot = $parent === $path || ($isWin && preg_match('/^[A-Z]:\\\\$/', $path)) || $path === '/';
json_out([
    'ok'       => true,
    'path'     => $path,
    'parent'   => $isRoot ? '' : normalize_dir_path($parent),
    'dirs'     => $dirs,
    'drives'   => $drives,
    'writable' => dir_is_writable($path),
    'root'     => false,
]);
