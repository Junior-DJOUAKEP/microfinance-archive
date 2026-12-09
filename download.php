<?php
/** Accès sécurisé aux documents des clients (PDF, Word, photos), cloisonné par agence. */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
require_login();
require_perm('client.view');

$st = db()->prepare('SELECT * FROM client_documents WHERE id = ?');
$st->execute([(int)($_GET['doc'] ?? 0)]);
$d = $st->fetch();
$c = $d ? find_client_scoped((int)$d['client_id']) : null;
if (!$d || !$c || str_contains($d['fichier'], '..') || !is_file(DOCS_PATH . '/' . $d['fichier'])) {
    http_response_code(404);
    exit('Document introuvable.');
}
$path = DOCS_PATH . '/' . $d['fichier'];
$mime = $d['mime'] ?: 'application/pdf';
$isImg = str_starts_with($mime, 'image/');

// Miniature des photos (mise en cache)
if (!empty($_GET['thumb']) && $isImg) {
    $thumbDir = TMP_PATH . '/thumbs';
    $thumb = $thumbDir . '/' . (int)$d['id'] . '.jpg';
    if (!is_file($thumb) && function_exists('imagecreatetruecolor')) {
        @mkdir($thumbDir, 0775, true);
        $src = match ($mime) {
            'image/png'  => @imagecreatefrompng($path),
            'image/gif'  => @imagecreatefromgif($path),
            'image/bmp'  => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false,
            'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default      => @imagecreatefromjpeg($path),
        };
        if ($src) {
            $w = imagesx($src); $h = imagesy($src); $s = min($w, $h);
            $dst = imagecreatetruecolor(120, 120);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, (int)(($w - $s) / 2), (int)(($h - $s) / 2), 120, 120, $s, $s);
            imagejpeg($dst, $thumb, 80);
        }
    }
    header('Content-Type: ' . (is_file($thumb) ? 'image/jpeg' : $mime));
    header('Cache-Control: private, max-age=86400');
    readfile(is_file($thumb) ? $thumb : $path);
    exit;
}

$ext = strtolower(pathinfo($d['fichier'], PATHINFO_EXTENSION)) ?: 'pdf';
$label = ['ouverture' => 'Ouverture', 'credit' => 'Credit', 'autre' => 'Autre'][$d['categorie']] ?? 'Document';
$name = $label . '_' . preg_replace('/[^A-Za-z0-9_-]/', '', str_replace(' ', '_', $c['reference'] . '_' . $c['nom'])) . '_' . $d['id'] . '.' . $ext;
// Word, Excel, PowerPoint… ne s'affichent pas dans le navigateur : téléchargement direct
$download = !empty($_GET['dl']) || !doc_viewable($mime);
log_action($download ? 'DOC_DOWNLOAD' : 'DOC_VIEW', ($d['libelle'] ?: DOC_CATEGORIES[$d['categorie']]) . ' (' . strtoupper($ext) . ') — client ' . $c['reference']);

header('Content-Type: ' . $mime . (str_starts_with($mime, 'text/') ? '; charset=utf-8' : ''));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($download ? 'attachment' : 'inline') . '; filename="' . $name . '"');
header('Cache-Control: private, no-store');
readfile($path);
