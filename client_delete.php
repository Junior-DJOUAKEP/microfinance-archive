<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
require_login();
require_perm('client.delete');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('clients.php');
}
csrf_check();

$c = find_client_scoped((int)($_POST['id'] ?? 0));
if (!$c) {
    flash('error', 'Client introuvable.');
    redirect('clients.php');
}
delete_client_files((int)$c['id']);
db()->prepare('DELETE FROM clients WHERE id = ?')->execute([$c['id']]);
log_action('CLIENT_DELETE', 'Client ' . $c['reference'] . ' — ' . full_name($c) . ' (CNI ' . ($c['cni'] ?: '—') . ') supprimé — ' . agence_name((int)$c['agence_id']));
flash('success', 'Le client « ' . full_name($c) . ' » a été supprimé.');
redirect('clients.php');
