<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
$u = require_login();
require_perm('client.create');

$data = client_input(['nationalite' => 'Cameroun']);
$errors = [];

if (post_too_large()) {
    flash('error', 'Les fichiers envoyés sont trop volumineux pour le serveur.');
    redirect('client_create.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $data = client_input($_POST);
    $data['statut'] = 'actif'; // statut initial
    $errors = client_validate($data, null, !empty($_POST['confirm_homonyme']));
    // Agence : celle du compte ; le super admin choisit
    $agenceId = is_super($u) ? (int)($_POST['agence_id'] ?? 0) : (int)$u['agence_id'];
    if (!isset(agences_active()[$agenceId])) {
        $errors['agence_id'] = 'Veuillez sélectionner une agence active.';
    }
    $files = [];
    foreach (DOC_CATEGORIES as $k => $lbl) {
        $files[$k] = uploaded_files('docs_' . $k);
        if ($e = validate_doc_files($files[$k], $lbl)) {
            $errors['docs_' . $k] = implode(' ', $e);
        }
    }
    if (!$errors) {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $today = date('Y-m-d');
            $st = $pdo->prepare('INSERT INTO clients (agence_id, nom, prenom, sexe, date_naissance, lieu_naissance, nationalite, langue, cni, cni_expiration, telephone, email,
                                  residence, situation_matrimoniale, statut, date_creation, created_by_id, created_by_nom, gestionnaire_id, gestionnaire_nom, source)
                                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'saisie\')');
            $st->execute([
                $agenceId, $data['nom'], $data['prenom'] ?: null, $data['sexe'], $data['date_naissance'], $data['lieu_naissance'], $data['nationalite'],
                $data['langue'], $data['cni'], $data['cni_expiration'] ?: null, $data['telephone'], $data['email'] ?: null, $data['residence'], $data['situation_matrimoniale'],
                'actif', $today, $u['id'], full_name($u), $u['id'], full_name($u),
            ]);
            $id = (int)$pdo->lastInsertId();
            $ref = client_reference($id, $today);
            $pdo->prepare('UPDATE clients SET reference = ? WHERE id = ?')->execute([$ref, $id]);
            $client = find_client($id);
            $nbDocs = 0;
            foreach (DOC_CATEGORIES as $k => $lbl) {
                $nbDocs += store_client_documents($client, $k, $files[$k], '', $u, false);
            }
            client_history_add($id, 'create', null, null, "Référence $ref" . ($nbDocs ? " — $nbDocs document(s)" : ''));
            $pdo->commit();
            if (!empty($_POST['confirm_homonyme']) && find_homonym($data['nom'], $data['prenom'], $data['date_naissance'], $id)) {
                log_action('CLIENT_HOMONYM', "Client $ref enregistré malgré un homonyme (même nom, prénom et date de naissance) — confirmé par l'utilisateur");
            }
            log_action('CLIENT_CREATE', "Client $ref — " . $data['nom'] . ' ' . $data['prenom'] . ' (CNI ' . $data['cni'] . ") — $nbDocs document(s) — " . agence_name($agenceId));
            flash('success', 'Client « ' . $data['nom'] . ' ' . $data['prenom'] . " » créé avec la référence $ref" . ($nbDocs ? " et $nbDocs document(s) archivé(s)." : '.'));
            redirect('client_view.php?id=' . $id);
        } catch (Throwable $ex) {
            $pdo->rollBack();
            if (!empty($id)) {
                delete_client_files($id);
            }
            $errors['global'] = "Erreur lors de l'enregistrement : " . (APP_DEBUG ? $ex->getMessage() : 'veuillez réessayer.');
        }
    }
}

$isEdit = false;
$client = null;
$pageTitle = 'Nouveau client';
$activeNav = 'clients';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1><i class="bi bi-person-plus"></i> Nouveau client</h1>
    <p>Les champs marqués <span style="color:var(--danger)">*</span> sont obligatoires.</p>
  </div>
  <a href="<?= e(base_url('clients.php')) ?>" class="btn btn-light"><i class="bi bi-arrow-left"></i> Retour à la liste</a>
</div>
<?php if ($errors): ?>
  <div class="alert <?= isset($errors['doublon']) && count($errors) === 2 ? 'alert-warning' : 'alert-error' ?>"><i class="bi bi-exclamation-triangle"></i> <?= e($errors['global'] ?? (isset($errors['doublon']) && count($errors) === 2 ? "Doublon possible détecté : vérifiez l'alerte ci-dessous avant d'enregistrer." : 'Veuillez corriger les erreurs signalées dans le formulaire.')) ?></div>
<?php endif; ?>
<?php require __DIR__ . '/includes/client_form.php'; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
