<?php
/** Photo de profil des utilisateurs (stockée hors accès direct). */
require_once __DIR__ . '/includes/bootstrap.php';
require_login();
$st = db()->prepare('SELECT avatar FROM users WHERE id = ?');
$st->execute([(int)($_GET['id'] ?? 0)]);
$f = $st->fetchColumn();
if (!$f || str_contains($f, '..') || !is_file(AVATARS_PATH . '/' . $f)) {
    http_response_code(404);
    exit;
}
$path = AVATARS_PATH . '/' . $f;
header('Content-Type: ' . ((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'image/jpeg'));
header('Cache-Control: private, max-age=86400');
readfile($path);
