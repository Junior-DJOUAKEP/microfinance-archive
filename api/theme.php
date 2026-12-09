<?php
/** Enregistre les préférences d'affichage de l'utilisateur connecté. */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
$u = require_login();
csrf_check();
$in = json_decode(file_get_contents('php://input'), true) ?: $_POST;
foreach (THEME_OPTIONS as $col => $vals) {
    $key = substr($col, 6); // color, mode, layout, font, density, sidebar, radius
    if (isset($in[$key]) && in_array($in[$key], $vals, true)) {
        db()->prepare("UPDATE users SET $col = ? WHERE id = ?")->execute([$in[$key], $u['id']]);
    }
}
json_out(['ok' => true]);
