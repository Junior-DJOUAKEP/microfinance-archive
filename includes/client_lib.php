<?php
/** Logique métier client : validation, enregistrement. */
require_once __DIR__ . '/countries.php';

function client_input(array $src): array
{
    $t = fn($k) => trim((string)($src[$k] ?? ''));
    return [
        'nom'                    => mb_strtoupper($t('nom')),
        'prenom'                 => mb_convert_case(mb_strtolower($t('prenom')), MB_CASE_TITLE),
        'sexe'                   => $t('sexe'),
        'date_naissance'         => $t('date_naissance'),
        'lieu_naissance'         => $t('lieu_naissance'),
        'nationalite'            => $t('nationalite'),
        'langue'                 => $t('langue'),
        'cni'                    => strtoupper(preg_replace('/\s+/', '', $t('cni'))),
        'cni_expiration'         => $t('cni_expiration'),
        'telephone'              => preg_replace('/[^\d+ ]/', '', $t('telephone')),
        'email'                  => mb_strtolower($t('email')),
        'residence'              => $t('residence'),
        'situation_matrimoniale' => $t('situation_matrimoniale'),
        'statut'                 => $t('statut') ?: 'actif',
        'notes'                  => $t('notes'),
    ];
}

function client_validate(array $d, ?int $ignoreId = null, bool $allowHomonym = false): array
{
    $err = [];
    $required = [
        'nom' => 'Nom', 'sexe' => 'Sexe', 'date_naissance' => 'Date de naissance', 'lieu_naissance' => 'Lieu de naissance',
        'nationalite' => 'Nationalité', 'langue' => 'Langue', 'cni' => 'Numéro de CNI', 'telephone' => 'Téléphone',
        'residence' => 'Lieu de résidence', 'situation_matrimoniale' => 'Situation matrimoniale',
    ];
    foreach ($required as $k => $lbl) {
        if ($d[$k] === '') {
            $err[$k] = "Le champ « $lbl » est obligatoire.";
        }
    }
    if ($d['sexe'] !== '' && !in_array($d['sexe'], ['M', 'F'], true)) {
        $err['sexe'] = 'Sexe invalide.';
    }
    if ($d['date_naissance'] !== '') {
        $dt = DateTime::createFromFormat('Y-m-d', $d['date_naissance']);
        if (!$dt || $dt->format('Y-m-d') !== $d['date_naissance']) {
            $err['date_naissance'] = 'Date de naissance invalide.';
        } elseif ($dt > new DateTime('today')) {
            $err['date_naissance'] = 'La date de naissance ne peut pas être dans le futur.';
        } elseif ((int)$dt->diff(new DateTime())->y > 120) {
            $err['date_naissance'] = 'Date de naissance improbable.';
        }
    }
    if ($d['nationalite'] !== '' && !in_array($d['nationalite'], COUNTRIES, true)) {
        $err['nationalite'] = 'Veuillez choisir un pays dans la liste.';
    }
    if ($d['langue'] !== '' && !in_array($d['langue'], LANGUES, true)) {
        $err['langue'] = 'Langue invalide.';
    }
    if ($d['situation_matrimoniale'] !== '' && !in_array($d['situation_matrimoniale'], SITUATIONS, true)) {
        $err['situation_matrimoniale'] = 'Situation matrimoniale invalide.';
    }
    $digits = preg_replace('/\D/', '', $d['telephone']);
    if ($d['telephone'] !== '' && (strlen($digits) < 8 || strlen($digits) > 15)) {
        $err['telephone'] = 'Numéro de téléphone invalide (8 à 15 chiffres).';
    }
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        $err['email'] = 'Adresse email invalide.';
    }
    if ($d['cni_expiration'] !== '') {
        $dx = DateTime::createFromFormat('Y-m-d', $d['cni_expiration']);
        if (!$dx || $dx->format('Y-m-d') !== $d['cni_expiration'] || (int)$dx->format('Y') < 1990 || (int)$dx->format('Y') > 2100) {
            $err['cni_expiration'] = "Date d'expiration de la CNI invalide.";
        }
    }
    if ($d['cni'] !== '' && !preg_match('/^[A-Z0-9\-\/]{4,40}$/', $d['cni'])) {
        $err['cni'] = 'Numéro de CNI invalide (lettres, chiffres, - ou /).';
    }
    if ($d['cni'] !== '' && empty($err['cni'])) {
        $st = db()->prepare('SELECT id, nom, prenom, reference, agence_id FROM clients WHERE cni = ? AND id <> ?');
        $st->execute([$d['cni'], $ignoreId ?? 0]);
        if ($dup = $st->fetch()) {
            // Pas de détails sur les clients d'une autre agence (cloisonnement)
            $err['cni'] = can_access_client($dup)
                ? 'Ce numéro de CNI est déjà enregistré pour ' . full_name($dup) . ' (' . $dup['reference'] . (is_super() ? ' — ' . agence_name((int)$dup['agence_id']) : '') . '). Ajoutez plutôt les nouveaux documents sur sa fiche.'
                : "Ce numéro de CNI correspond déjà à un client d'une autre agence. Contactez le super administrateur pour un transfert du client.";
        }
    }
    // Doublon probable : même nom + prénom + date de naissance (CNI différente) -> alerte, confirmation possible
    if (empty($err['cni']) && empty($err['date_naissance']) && $d['nom'] !== '' && $d['date_naissance'] !== '' && !$allowHomonym) {
        if ($h = find_homonym($d['nom'], $d['prenom'], $d['date_naissance'], $ignoreId)) {
            $err['doublon'] = can_access_client($h)
                ? 'Attention : un client portant le même nom, prénom et date de naissance existe déjà : ' . full_name($h) . ' (' . $h['reference'] . ', CNI ' . ($h['cni'] ?: '—') . (is_super() ? ', ' . agence_name((int)$h['agence_id']) : '') . ').'
                : "Attention : un client portant le même nom, prénom et date de naissance existe déjà dans une autre agence. S'il s'agit de la même personne, demandez un transfert au super administrateur.";
            $err['doublon_id'] = can_access_client($h) ? (int)$h['id'] : 0;
        }
    }
    if (!array_key_exists($d['statut'], STATUTS)) {
        $err['statut'] = 'Statut invalide.';
    }
    if (mb_strlen($d['nom']) > 100 || mb_strlen($d['prenom']) > 100) {
        $err['nom'] = 'Nom ou prénom trop long.';
    }
    return $err;
}

/** Client existant avec le même nom, prénom et date de naissance (comparaison sans casse ni accents). */
function find_homonym(string $nom, string $prenom, string $dateNaissance, ?int $ignoreId = null): ?array
{
    $st = db()->prepare("SELECT id, agence_id, reference, nom, prenom, cni FROM clients
                         WHERE nom = ? AND IFNULL(prenom,'') = ? AND date_naissance = ? AND id <> ? LIMIT 1");
    $st->execute([$nom, $prenom, $dateNaissance, $ignoreId ?? 0]);
    return $st->fetch() ?: null;
}

function post_too_large(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
}

function find_client(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM clients WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Client accessible par l'utilisateur connecté (null si autre agence). */
function find_client_scoped(int $id): ?array
{
    $c = find_client($id);
    if ($c && !can_access_client($c)) {
        log_action('ACCESS_DENIED', 'Tentative d\'accès au client #' . $id . ' d\'une autre agence');
        return null;
    }
    return $c;
}

/* ---------------- Documents scannés (nombre illimité par client) ---------------- */

const DOC_CATEGORIES = [
    'ouverture' => 'Ouverture de compte',
    'credit'    => 'Crédit bancaire',
    'autre'     => 'Autres documents',
];

/** Icône Bootstrap de chaque catégorie */
const DOC_CATEGORY_ICONS = ['ouverture' => 'bi-folder2', 'credit' => 'bi-cash-coin', 'autre' => 'bi-paperclip'];

/** Transforme un champ <input type="file" multiple> en liste de fichiers. */
function uploaded_files(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!$f) {
        return [];
    }
    if (!is_array($f['name'])) {
        return ($f['error'] === UPLOAD_ERR_NO_FILE) ? [] : [$f];
    }
    $out = [];
    foreach ($f['name'] as $i => $name) {
        if ($f['error'][$i] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $out[] = ['name' => $name, 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $out;
}

function validate_doc_files(array $files, string $label): array
{
    $err = [];
    foreach ($files as $f) {
        if ($m = validate_doc_upload($f, $label . ' — ' . $f['name'])) {
            $err[] = $m;
        }
    }
    return $err;
}

/**
 * Archive des PDF pour un client. Le gestionnaire du client devient l'auteur de l'ajout
 * (le créateur initial reste enregistré dans created_by_*).
 */
function store_client_documents(array $client, string $cat, array $files, string $libelle, array $user, bool $updateManager = true): int
{
    $ins = db()->prepare('INSERT INTO client_documents (client_id, categorie, libelle, fichier, nom_original, mime, taille, uploaded_by, uploaded_by_nom) VALUES (?,?,?,?,?,?,?,?,?)');
    $n = 0;
    foreach ($files as $f) {
        $size = (int)$f['size'];
        if ($saved = store_doc($f, $cat)) {
            [$path, , $mime] = $saved;
            $ins->execute([$client['id'], $cat, $libelle !== '' ? mb_substr($libelle, 0, 150) : DOC_CATEGORIES[$cat], $path, mb_substr($f['name'], 0, 255), $mime, $size, $user['id'], full_name($user)]);
            $n++;
        }
    }
    if ($n && $updateManager && (int)$client['gestionnaire_id'] !== (int)$user['id']) {
        db()->prepare('UPDATE clients SET gestionnaire_id = ?, gestionnaire_nom = ? WHERE id = ?')->execute([$user['id'], full_name($user), $client['id']]);
    }
    return $n;
}

function client_documents(int $clientId): array
{
    $st = db()->prepare('SELECT * FROM client_documents WHERE client_id = ? ORDER BY created_at DESC, id DESC');
    $st->execute([$clientId]);
    $out = array_fill_keys(array_keys(DOC_CATEGORIES), []);
    foreach ($st as $d) {
        $out[$d['categorie']][] = $d;
    }
    return $out;
}

function delete_client_files(int $clientId): void
{
    $st = db()->prepare('SELECT fichier FROM client_documents WHERE client_id = ?');
    $st->execute([$clientId]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $f) {
        delete_stored($f);
    }
    db()->prepare('DELETE FROM client_documents WHERE client_id = ?')->execute([$clientId]);
    db()->prepare('DELETE FROM client_history WHERE client_id = ?')->execute([$clientId]);
}

/** Sous-requêtes de comptage des documents (à utiliser dans un SELECT sur clients c). */
const DOC_COUNTS_SQL = "(SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'ouverture') nb_ouv,
                        (SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'credit') nb_cred,
                        (SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'autre') nb_autre";

function docs_badge(int $ouv, int $cred, int $autre = 0): string
{
    return '<span class="badge ' . ($ouv ? 'badge-success' : 'badge-warning') . '" title="Ouverture de compte"><i class="bi bi-folder2"></i> ' . $ouv . '</span> '
        . '<span class="badge ' . ($cred ? 'badge-info' : 'badge-muted') . '" title="Crédit bancaire"><i class="bi bi-cash-coin"></i> ' . $cred . '</span> '
        . '<span class="badge ' . ($autre ? 'badge-primary' : 'badge-muted') . '" title="Autres documents"><i class="bi bi-paperclip"></i> ' . $autre . '</span>';
}

/* ---------------- Historique avant / après des fiches ---------------- */

/** Libellés des champs suivis dans l'historique */
const HISTORY_FIELDS = [
    'nom' => 'Nom', 'prenom' => 'Prénom', 'sexe' => 'Sexe', 'date_naissance' => 'Date de naissance', 'lieu_naissance' => 'Lieu de naissance',
    'nationalite' => 'Nationalité', 'langue' => 'Langue', 'cni' => 'Numéro de CNI', 'cni_expiration' => 'Expiration de la CNI',
    'telephone' => 'Téléphone', 'email' => 'Email', 'residence' => 'Lieu de résidence', 'situation_matrimoniale' => 'Situation matrimoniale',
    'statut' => 'Statut du compte', 'notes' => 'Notes internes', 'agence_id' => 'Agence', 'gestionnaire_nom' => 'Gestionnaire',
];

/** Types d'événements de l'historique : [libellé, icône] */
const HISTORY_ACTIONS = [
    'create'      => ['Création de la fiche', 'bi-person-plus'],
    'update'      => ['Modification', 'bi-pencil'],
    'transfer'    => ["Transfert d'agence", 'bi-arrow-left-right'],
    'doc_add'     => ['Documents archivés', 'bi-file-earmark-plus'],
    'doc_delete'  => ['Document supprimé', 'bi-trash'],
    'doc_reclass' => ['Document reclassé', 'bi-folder-symlink'],
    'doc_rename'  => ['Document renommé', 'bi-input-cursor-text'],
];

function client_history_add(int $clientId, string $action, ?string $champ = null, $old = null, $new = null, ?array $user = null): void
{
    $u = $user ?? current_user();
    db()->prepare('INSERT INTO client_history (client_id, user_id, user_nom, action, champ, ancienne, nouvelle) VALUES (?,?,?,?,?,?,?)')
        ->execute([$clientId, $u['id'] ?? null, $u ? full_name($u) : 'système', $action, $champ,
            $old === null || $old === '' ? null : mb_substr((string)$old, 0, 2000), $new === null || $new === '' ? null : mb_substr((string)$new, 0, 2000)]);
}

/** Valeur lisible d'un champ pour l'historique */
function history_value(?string $champ, ?string $v): string
{
    if ($v === null || $v === '') {
        return '—';
    }
    switch ($champ) {
        case 'sexe':
            return ['M' => 'Masculin', 'F' => 'Féminin'][$v] ?? $v;
        case 'statut':
            return STATUTS[$v] ?? $v;
        case 'date_naissance':
        case 'cni_expiration':
            return fdate($v);
        case 'agence_id':
            return agence_name((int)$v);
        case 'categorie':
            return DOC_CATEGORIES[$v] ?? $v;
    }
    return $v;
}

function client_history(int $clientId, int $limit = 200): array
{
    $st = db()->prepare("SELECT * FROM client_history WHERE client_id = ? ORDER BY id DESC LIMIT $limit");
    $st->execute([$clientId]);
    return $st->fetchAll();
}
