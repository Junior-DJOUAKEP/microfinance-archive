<?php
/**
 * Actions sur la fiche client :
 *  - add      : ajout de documents scannés (tous les rôles, agence du client)
 *  - delete   : suppression d'un document (super admin)
 *  - transfer : transfert du client vers une autre agence (super admin)
 *  - docmeta  : reclasser (catégorie) et/ou renommer (libellé) un document
 *               (admin. général, super admin, ou droit de modification temporaire)
 */
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/client_lib.php';
$u = require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('clients.php');
}
if (post_too_large()) {
    flash('error', 'Envoi trop volumineux pour le serveur (limite post_max_size). Envoyez moins de fichiers à la fois.');
    redirect($_SERVER['HTTP_REFERER'] ?? 'clients.php');
}
csrf_check();

$c = find_client_scoped((int)($_POST['client_id'] ?? 0));
if (!$c) {
    flash('error', 'Client introuvable.');
    redirect('clients.php');
}
$back = 'client_view.php?id=' . $c['id'];
$action = $_POST['action'] ?? '';

if ($action === 'add') {
    require_perm('docs.add');
    $cat = array_key_exists($_POST['categorie'] ?? '', DOC_CATEGORIES) ? $_POST['categorie'] : null;
    $files = uploaded_files('fichiers');
    $libelle = trim((string)($_POST['libelle'] ?? ''));
    if (!$cat) {
        flash('error', 'Choisissez le type de document.');
    } elseif (!$files) {
        flash('error', 'Sélectionnez au moins un fichier PDF.');
    } elseif ($errs = validate_doc_files($files, DOC_CATEGORIES[$cat])) {
        flash('error', implode(' ', $errs));
    } else {
        $n = store_client_documents($c, $cat, $files, $libelle, $u);
        client_history_add((int)$c['id'], 'doc_add', 'categorie', null, "$n document(s) dans « " . DOC_CATEGORIES[$cat] . ' »' . ($libelle ? " — $libelle" : ''));
        if ($n && (int)$c['gestionnaire_id'] !== (int)$u['id']) {
            client_history_add((int)$c['id'], 'update', 'gestionnaire_nom', $c['gestionnaire_nom'], full_name($u));
        }
        log_action('DOC_ADD', "$n document(s) « " . DOC_CATEGORIES[$cat] . ($libelle ? " — $libelle" : '') . ' » ajouté(s) au client ' . $c['reference']
            . ((int)$c['gestionnaire_id'] !== (int)$u['id'] ? ' — gestionnaire : ' . ($c['gestionnaire_nom'] ?: '—') . ' → ' . full_name($u) : ''));
        flash('success', "$n document(s) archivé(s) dans « " . DOC_CATEGORIES[$cat] . ' ».' . ((int)$c['gestionnaire_id'] !== (int)$u['id'] ? ' Vous êtes désormais le gestionnaire de ce client.' : ''));
    }
    if ($action === 'docmeta') {
    require_perm('docs.edit');
    $st = db()->prepare('SELECT * FROM client_documents WHERE id = ? AND client_id = ?');
    $st->execute([(int)($_POST['doc_id'] ?? 0), $c['id']]);
    $d = $st->fetch();
    $cat = array_key_exists($_POST['categorie'] ?? '', DOC_CATEGORIES) ? $_POST['categorie'] : null;
    $lib = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($_POST['libelle'] ?? ''))), 0, 150);
    if (!$d || !$cat) {
        flash('error', 'Document ou catégorie invalide.');
        redirect($back . '#documents');
    }
    // Libellé vide : le document prend le nom de sa catégorie
    $oldLib = $d['libelle'] ?: DOC_CATEGORIES[$d['categorie']];
    $newLib = $lib !== '' ? $lib : ($oldLib === DOC_CATEGORIES[$d['categorie']] ? DOC_CATEGORIES[$cat] : $oldLib);
    $changes = [];
    if ($cat !== $d['categorie']) {
        $changes[] = 'reclassé : ' . DOC_CATEGORIES[$d['categorie']] . ' → ' . DOC_CATEGORIES[$cat];
    }
    if ($newLib !== $oldLib) {
        $changes[] = "renommé : « $oldLib » → « $newLib »";
    }
    if ($cat !== $d['categorie']) {
        client_history_add((int)$c['id'], 'doc_reclass', 'categorie', DOC_CATEGORIES[$d['categorie']] . ' — ' . $oldLib, DOC_CATEGORIES[$cat] . ' — ' . $newLib);
    } elseif ($newLib !== $oldLib) {
        client_history_add((int)$c['id'], 'doc_rename', 'libelle', $oldLib, $newLib);
    }
    if (!$changes) {
        flash('info', 'Aucune modification pour ce document.');
    } else {
        db()->prepare('UPDATE client_documents SET categorie = ?, libelle = ? WHERE id = ?')->execute([$cat, $newLib, $d['id']]);
        log_action('DOC_UPDATE', 'Document « ' . $oldLib . ' » (' . $d['nom_original'] . ') ' . implode(', ', $changes) . ' — client ' . $c['reference']);
        flash('success', 'Document ' . implode(' et ', $changes) . '.');
    }
    redirect($back . '#documents');
}

redirect($back);
}

if ($action === 'delete') {
    require_perm('docs.delete');
    $st = db()->prepare('SELECT * FROM client_documents WHERE id = ? AND client_id = ?');
    $st->execute([(int)($_POST['doc_id'] ?? 0), $c['id']]);
    if ($d = $st->fetch()) {
        db()->prepare('DELETE FROM client_documents WHERE id = ?')->execute([$d['id']]);
        delete_stored($d['fichier']);
        @unlink(TMP_PATH . '/thumbs/' . (int)$d['id'] . '.jpg');
        client_history_add((int)$c['id'], 'doc_delete', 'categorie', ($d['libelle'] ?: DOC_CATEGORIES[$d['categorie']]) . ' (' . $d['nom_original'] . ') — ' . DOC_CATEGORIES[$d['categorie']], null);
        log_action('DOC_DELETE', 'Document « ' . ($d['libelle'] ?: DOC_CATEGORIES[$d['categorie']]) . ' » (' . $d['nom_original'] . ') supprimé — client ' . $c['reference']);
        flash('success', 'Document supprimé.');
    }
    if ($action === 'docmeta') {
    require_perm('docs.edit');
    $st = db()->prepare('SELECT * FROM client_documents WHERE id = ? AND client_id = ?');
    $st->execute([(int)($_POST['doc_id'] ?? 0), $c['id']]);
    $d = $st->fetch();
    $cat = array_key_exists($_POST['categorie'] ?? '', DOC_CATEGORIES) ? $_POST['categorie'] : null;
    $lib = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($_POST['libelle'] ?? ''))), 0, 150);
    if (!$d || !$cat) {
        flash('error', 'Document ou catégorie invalide.');
        redirect($back . '#documents');
    }
    // Libellé vide : le document prend le nom de sa catégorie
    $oldLib = $d['libelle'] ?: DOC_CATEGORIES[$d['categorie']];
    $newLib = $lib !== '' ? $lib : ($oldLib === DOC_CATEGORIES[$d['categorie']] ? DOC_CATEGORIES[$cat] : $oldLib);
    $changes = [];
    if ($cat !== $d['categorie']) {
        $changes[] = 'reclassé : ' . DOC_CATEGORIES[$d['categorie']] . ' → ' . DOC_CATEGORIES[$cat];
        client_history_add((int)$c['id'], 'doc_reclass', 'categorie', DOC_CATEGORIES[$d['categorie']] . ' — ' . $oldLib, DOC_CATEGORIES[$cat] . ' — ' . $newLib);
    }
    if ($newLib !== $oldLib && $cat === $d['categorie'] || ($lib !== '' && $newLib !== $oldLib && $cat !== $d['categorie'])) {
        $changes[] = "renommé : « $oldLib » → « $newLib »";
        if ($cat === $d['categorie']) {
            client_history_add((int)$c['id'], 'doc_rename', 'libelle', $oldLib, $newLib);
        }
    }
    if (!$changes) {
        flash('info', 'Aucune modification pour ce document.');
    } else {
        db()->prepare('UPDATE client_documents SET categorie = ?, libelle = ? WHERE id = ?')->execute([$cat, $newLib, $d['id']]);
        log_action('DOC_UPDATE', 'Document « ' . $oldLib . ' » (' . $d['nom_original'] . ') ' . implode(', ', $changes) . ' — client ' . $c['reference']);
        flash('success', 'Document ' . implode(' et ', $changes) . '.');
    }
    redirect($back . '#documents');
}

redirect($back);
}

if ($action === 'transfer') {
    require_perm('client.transfer');
    $to = (int)($_POST['agence_id'] ?? 0);
    if (!isset(agences_active()[$to]) || $to === (int)$c['agence_id']) {
        flash('error', 'Choisissez une autre agence active.');
    } else {
        db()->prepare('UPDATE clients SET agence_id = ?, updated_by = ? WHERE id = ?')->execute([$to, $u['id'], $c['id']]);
        client_history_add((int)$c['id'], 'transfer', 'agence_id', $c['agence_id'], $to);
        log_action('CLIENT_TRANSFER', 'Client ' . $c['reference'] . ' — ' . full_name($c) . ' transféré : ' . agence_name((int)$c['agence_id']) . ' → ' . agence_name($to));
        flash('success', 'Client transféré vers « ' . agence_name($to) . ' » avec tous ses documents.');
    }
    if ($action === 'docmeta') {
    require_perm('docs.edit');
    $st = db()->prepare('SELECT * FROM client_documents WHERE id = ? AND client_id = ?');
    $st->execute([(int)($_POST['doc_id'] ?? 0), $c['id']]);
    $d = $st->fetch();
    $cat = array_key_exists($_POST['categorie'] ?? '', DOC_CATEGORIES) ? $_POST['categorie'] : null;
    $lib = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($_POST['libelle'] ?? ''))), 0, 150);
    if (!$d || !$cat) {
        flash('error', 'Document ou catégorie invalide.');
        redirect($back . '#documents');
    }
    // Libellé vide : le document prend le nom de sa catégorie
    $oldLib = $d['libelle'] ?: DOC_CATEGORIES[$d['categorie']];
    $newLib = $lib !== '' ? $lib : ($oldLib === DOC_CATEGORIES[$d['categorie']] ? DOC_CATEGORIES[$cat] : $oldLib);
    $changes = [];
    if ($cat !== $d['categorie']) {
        $changes[] = 'reclassé : ' . DOC_CATEGORIES[$d['categorie']] . ' → ' . DOC_CATEGORIES[$cat];
        client_history_add((int)$c['id'], 'doc_reclass', 'categorie', DOC_CATEGORIES[$d['categorie']] . ' — ' . $oldLib, DOC_CATEGORIES[$cat] . ' — ' . $newLib);
    }
    if ($newLib !== $oldLib && $cat === $d['categorie'] || ($lib !== '' && $newLib !== $oldLib && $cat !== $d['categorie'])) {
        $changes[] = "renommé : « $oldLib » → « $newLib »";
        if ($cat === $d['categorie']) {
            client_history_add((int)$c['id'], 'doc_rename', 'libelle', $oldLib, $newLib);
        }
    }
    if (!$changes) {
        flash('info', 'Aucune modification pour ce document.');
    } else {
        db()->prepare('UPDATE client_documents SET categorie = ?, libelle = ? WHERE id = ?')->execute([$cat, $newLib, $d['id']]);
        log_action('DOC_UPDATE', 'Document « ' . $oldLib . ' » (' . $d['nom_original'] . ') ' . implode(', ', $changes) . ' — client ' . $c['reference']);
        flash('success', 'Document ' . implode(' et ', $changes) . '.');
    }
    redirect($back . '#documents');
}

redirect($back);
}

if ($action === 'docmeta') {
    require_perm('docs.edit');
    $st = db()->prepare('SELECT * FROM client_documents WHERE id = ? AND client_id = ?');
    $st->execute([(int)($_POST['doc_id'] ?? 0), $c['id']]);
    $d = $st->fetch();
    $cat = array_key_exists($_POST['categorie'] ?? '', DOC_CATEGORIES) ? $_POST['categorie'] : null;
    $lib = mb_substr(trim(preg_replace('/\s+/', ' ', (string)($_POST['libelle'] ?? ''))), 0, 150);
    if (!$d || !$cat) {
        flash('error', 'Document ou catégorie invalide.');
        redirect($back . '#documents');
    }
    // Libellé vide : le document prend le nom de sa catégorie
    $oldLib = $d['libelle'] ?: DOC_CATEGORIES[$d['categorie']];
    $newLib = $lib !== '' ? $lib : ($oldLib === DOC_CATEGORIES[$d['categorie']] ? DOC_CATEGORIES[$cat] : $oldLib);
    $changes = [];
    if ($cat !== $d['categorie']) {
        $changes[] = 'reclassé : ' . DOC_CATEGORIES[$d['categorie']] . ' → ' . DOC_CATEGORIES[$cat];
        client_history_add((int)$c['id'], 'doc_reclass', 'categorie', DOC_CATEGORIES[$d['categorie']] . ' — ' . $oldLib, DOC_CATEGORIES[$cat] . ' — ' . $newLib);
    }
    if ($newLib !== $oldLib && $cat === $d['categorie'] || ($lib !== '' && $newLib !== $oldLib && $cat !== $d['categorie'])) {
        $changes[] = "renommé : « $oldLib » → « $newLib »";
        if ($cat === $d['categorie']) {
            client_history_add((int)$c['id'], 'doc_rename', 'libelle', $oldLib, $newLib);
        }
    }
    if (!$changes) {
        flash('info', 'Aucune modification pour ce document.');
    } else {
        db()->prepare('UPDATE client_documents SET categorie = ?, libelle = ? WHERE id = ?')->execute([$cat, $newLib, $d['id']]);
        log_action('DOC_UPDATE', 'Document « ' . $oldLib . ' » (' . $d['nom_original'] . ') ' . implode(', ', $changes) . ' — client ' . $c['reference']);
        flash('success', 'Document ' . implode(' et ', $changes) . '.');
    }
    redirect($back . '#documents');
}

redirect($back);
