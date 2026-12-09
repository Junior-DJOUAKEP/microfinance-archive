<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
$u = require_login();
require_perm('client.edit');

$client = find_client_scoped((int)($_GET['id'] ?? 0));
if (!$client) {
    flash('error', 'Client introuvable.');
    redirect('clients.php');
}
$data = client_input($client + ['notes' => $client['notes'] ?? '']);
$data['date_naissance'] = $client['date_naissance'] ?? '';
$errors = [];

if (post_too_large()) {
    flash('error', 'Les fichiers envoyés sont trop volumineux pour le serveur.');
    redirect('client_edit.php?id=' . $client['id']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $data = client_input($_POST);
    $errors = client_validate($data, (int)$client['id'], !empty($_POST['confirm_homonyme']));
    if (!$errors) {
        $changed = [];
        foreach (['nom', 'prenom', 'sexe', 'date_naissance', 'lieu_naissance', 'nationalite', 'langue', 'cni', 'cni_expiration', 'telephone', 'email', 'residence', 'situation_matrimoniale', 'statut', 'notes'] as $f) {
            if ((string)$client[$f] !== (string)$data[$f]) {
                $changed[] = $f;
            }
        }
        $pdo = db();
        $pdo->beginTransaction();
        $pdo->prepare('UPDATE clients SET nom=?, prenom=?, sexe=?, date_naissance=?, lieu_naissance=?, nationalite=?, langue=?, cni=?, cni_expiration=?, telephone=?,
                       email=?, residence=?, situation_matrimoniale=?, statut=?, notes=?, updated_by=? WHERE id=?')
            ->execute([
                $data['nom'], $data['prenom'] ?: null, $data['sexe'], $data['date_naissance'], $data['lieu_naissance'], $data['nationalite'],
                $data['langue'], $data['cni'], $data['cni_expiration'] ?: null, $data['telephone'], $data['email'] ?: null, $data['residence'], $data['situation_matrimoniale'],
                $data['statut'], $data['notes'] ?: null, $u['id'], $client['id'],
            ]);
        foreach ($changed as $f) {
            client_history_add((int)$client['id'], 'update', $f, $client[$f], $data[$f]);
        }
        $pdo->commit();
        log_action('CLIENT_UPDATE', 'Client ' . $client['reference'] . ' modifié' . ($changed ? ' — champs : ' . implode(', ', array_map(fn($f) => HISTORY_FIELDS[$f] ?? $f, $changed)) : ' (aucun changement)')
            . (!in_array($u['role'], PERMISSIONS['client.edit'], true) ? ' — droit temporaire ' . edit_grant_label($u) : ''));
        flash('success', $changed ? 'Les informations du client ont été mises à jour (' . count($changed) . ' champ(s) modifié(s)).' : 'Aucune modification à enregistrer.');
        redirect('client_view.php?id=' . $client['id']);
    }
}

$isEdit = true;
$pageTitle = 'Modifier ' . full_name($client);
$activeNav = 'clients';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1><i class="bi bi-pencil-square"></i> Modifier le client</h1>
    <p><?= e(full_name($client)) ?> · <span class="mono"><?= e($client['reference']) ?></span></p>
  </div>
  <a href="<?= e(base_url('client_view.php?id=' . $client['id'])) ?>" class="btn btn-light"><i class="bi bi-arrow-left"></i> Retour au profil</a>
</div>
<?php if ($client['source'] === 'import'): ?>
  <div class="alert alert-info"><i class="bi bi-info-circle"></i> Client importé depuis un ancien fichier : complétez les champs manquants.</div>
<?php endif; ?>
<?php if ($errors): ?>
  <div class="alert alert-error"><i class="bi bi-x-circle"></i> Veuillez corriger les erreurs signalées (<?= count($errors) ?>).</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/client_form.php'; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
