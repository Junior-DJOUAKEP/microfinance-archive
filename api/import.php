<?php
/**
 * Import des anciens fichiers clients (lignes déjà extraites et mappées par le navigateur).
 * Actions : start | batch | finish
 */
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/client_lib.php';
$u = require_login();
require_perm('client.import');
csrf_check();
@set_time_limit(300);

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) {
    json_out(['ok' => false, 'error' => 'Requête invalide'], 400);
}
$action = $in['action'] ?? '';

if ($action === 'start') {
    $fn = mb_substr(basename((string)($in['filename'] ?? 'fichier')), 0, 255);
    $agId = is_super($u) ? (int)($in['agence_id'] ?? 0) : (int)$u['agence_id'];
    if (!isset(agences_active()[$agId])) {
        json_out(['ok' => false, 'error' => "Sélectionnez l'agence de destination."], 422);
    }
    $type = preg_replace('/[^a-z0-9]/', '', strtolower((string)($in['type'] ?? '')));
    db()->prepare('INSERT INTO imports (agence_id, filename, file_type, total_rows, user_id, user_name) VALUES (?,?,?,?,?,?)')
        ->execute([$agId, $fn, $type, (int)($in['total'] ?? 0), $u['id'], full_name($u)]);
    $id = (int)db()->lastInsertId();
    log_action('IMPORT_START', "Import #$id — $fn (" . (int)($in['total'] ?? 0) . ' ligne(s)) → ' . agence_name($agId));
    json_out(['ok' => true, 'import_id' => $id]);
}

$importId = (int)($in['import_id'] ?? 0);
$st = db()->prepare('SELECT * FROM imports WHERE id = ?');
$st->execute([$importId]);
$imp = $st->fetch();
if (!$imp || (!is_super($u) && (int)$imp['agence_id'] !== (int)$u['agence_id'])) {
    json_out(['ok' => false, 'error' => 'Import introuvable'], 404);
}
$agId = (int)$imp['agence_id'];

if ($action === 'finish') {
    log_action('IMPORT', "Import #$importId — {$imp['filename']} : {$imp['inserted']} ajouté(s), {$imp['updated']} mis à jour, {$imp['skipped']} ignoré(s), {$imp['errors']} erreur(s)");
    json_out(['ok' => true, 'summary' => $imp]);
}

if ($action !== 'batch') {
    json_out(['ok' => false, 'error' => 'Action inconnue'], 400);
}

/* ---------------- Normalisation ---------------- */
$opt = $in['options'] ?? [];
$dupMode = ($opt['duplicates'] ?? 'skip') === 'update' ? 'update' : 'skip';
$defaultGest = trim((string)($opt['default_gestionnaire'] ?? '')) ?: full_name($u);
$defaultDate = parse_any_date($opt['default_date'] ?? '') ?? date('Y-m-d');

// Gestionnaires connus -> id
$usersByName = [];
$userNames = [];
$us = db()->prepare("SELECT id, nom, prenom, username FROM users WHERE agence_id = ? OR role IN ('admingen','superadmin')");
$us->execute([$agId]);
foreach ($us as $x) {
    $userNames[(int)$x['id']] = full_name($x);
    $usersByName[normalize_txt(full_name($x))] = (int)$x['id'];
    $usersByName[normalize_txt(trim($x['prenom'] . ' ' . $x['nom']))] = (int)$x['id'];
    $usersByName[normalize_txt($x['username'])] = (int)$x['id'];
}

$ins = db()->prepare('INSERT INTO clients (agence_id, nom, prenom, sexe, date_naissance, lieu_naissance, nationalite, langue, cni, telephone, email, residence,
                      situation_matrimoniale, statut, date_creation, created_by_id, created_by_nom, gestionnaire_id, gestionnaire_nom, source, import_id)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'import\',?)');
$ref = db()->prepare('UPDATE clients SET reference = ? WHERE id = ?');
$byCni = db()->prepare('SELECT id, agence_id FROM clients WHERE cni = ?');
$byName = db()->prepare("SELECT id, agence_id FROM clients WHERE agence_id = ? AND nom = ? AND IFNULL(prenom,'') = ? AND (IFNULL(telephone,'') = ? OR date_naissance <=> ?) LIMIT 1");

$res = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0, 'messages' => []];

foreach ((array)($in['rows'] ?? []) as $item) {
    $line = (int)($item['line'] ?? 0);
    $r = array_map(fn($v) => is_scalar($v) ? trim((string)$v) : '', (array)($item['data'] ?? []));
    try {
        $nom = $r['nom'] ?? '';
        $prenom = $r['prenom'] ?? '';
        if ($nom === '' && !empty($r['nom_complet'])) {
            [$nom, $prenom] = split_full_name($r['nom_complet']);
        }
        $nom = mb_strtoupper(mb_substr($nom, 0, 100));
        $prenom = mb_convert_case(mb_strtolower(mb_substr($prenom, 0, 100)), MB_CASE_TITLE);
        if ($nom === '') {
            throw new RuntimeException('nom manquant');
        }
        $cni = strtoupper(preg_replace('/\s+/', '', mb_substr($r['cni'] ?? '', 0, 40))) ?: null;
        $email = mb_strtolower($r['email'] ?? '');
        $email = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
        $tel = mb_substr(preg_replace('/[^\d+ ]/', '', $r['telephone'] ?? ''), 0, 30) ?: null;
        $gestName = mb_substr(($r['gestionnaire'] ?? '') ?: $defaultGest, 0, 200);
        $dn = parse_any_date($r['date_naissance'] ?? '');
        $data = [
            'nom' => $nom,
            'prenom' => $prenom ?: null,
            'sexe' => norm_sexe($r['sexe'] ?? ''),
            'date_naissance' => $dn,
            'lieu_naissance' => mb_substr($r['lieu_naissance'] ?? '', 0, 120) ?: null,
            'nationalite' => ($r['nationalite'] ?? '') !== '' ? (match_country($r['nationalite']) ?? mb_substr($r['nationalite'], 0, 80)) : null,
            'langue' => norm_langue($r['langue'] ?? ''),
            'cni' => $cni,
            'telephone' => $tel,
            'email' => $email,
            'residence' => mb_substr($r['residence'] ?? '', 0, 150) ?: null,
            'situation_matrimoniale' => norm_situation($r['situation_matrimoniale'] ?? ''),
            'statut' => norm_statut($r['statut'] ?? ''),
            'date_creation' => min(parse_any_date($r['date_creation'] ?? '') ?? $defaultDate, date('Y-m-d')), // jamais dans le futur
            'gestionnaire_id' => $gid = $usersByName[normalize_txt($gestName)] ?? null,
            // nom canonique si le gestionnaire correspond à un compte existant (statistiques cohérentes)
            'gestionnaire_nom' => $gid ? $userNames[$gid] : $gestName,
        ];

        // Doublons : CNI d'abord, sinon nom + prénom + (téléphone ou date de naissance)
        $existing = null;
        if ($cni) {
            $byCni->execute([$cni]);
            $found = $byCni->fetch();
            if ($found && (int)$found['agence_id'] !== $agId) {
                throw new RuntimeException("CNI $cni déjà client d'une autre agence (transfert à demander au super administrateur)");
            }
            $existing = $found['id'] ?? null;
        } else {
            $byName->execute([$agId, $nom, (string)$prenom, (string)$tel, $dn]);
            $existing = $byName->fetchColumn() ?: null;
        }

        if ($existing) {
            if ($dupMode === 'skip') {
                $res['skipped']++;
                continue;
            }
            // Mise à jour : on ne remplace que par des valeurs renseignées
            $sets = [];
            $vals = [];
            foreach ($data as $k => $v) {
                if ($v !== null && $v !== '' && !in_array($k, ['gestionnaire_id', 'gestionnaire_nom', 'date_creation', 'agence_id'], true)) {
                    $sets[] = "$k = ?";
                    $vals[] = $v;
                }
            }
            $vals[] = $u['id'];
            $vals[] = $existing;
            db()->prepare('UPDATE clients SET ' . implode(', ', $sets) . ', updated_by = ? WHERE id = ?')->execute($vals);
            $res['updated']++;
            continue;
        }

        // Même nom + prénom + date de naissance qu'un client existant (CNI différente) : signalé, non importé
        if ($dn && ($h = find_homonym($nom, (string)$prenom, $dn))) {
            throw new RuntimeException('même nom, prénom et date de naissance qu\'un client existant'
                . ((int)$h['agence_id'] === $agId ? ' (' . $h['reference'] . ')' : ' d\'une autre agence') . ' — non importé, à vérifier et saisir manuellement s\'il s\'agit d\'une autre personne');
        }
        $ins->execute([
            $agId, $data['nom'], $data['prenom'], $data['sexe'], $data['date_naissance'], $data['lieu_naissance'], $data['nationalite'], $data['langue'],
            $data['cni'], $data['telephone'], $data['email'], $data['residence'], $data['situation_matrimoniale'], $data['statut'],
            $data['date_creation'], $data['gestionnaire_id'], $data['gestionnaire_nom'], $data['gestionnaire_id'], $data['gestionnaire_nom'], $importId,
        ]);
        $id = (int)db()->lastInsertId();
        $ref->execute([client_reference($id, $data['date_creation']), $id]);
        $res['inserted']++;
    } catch (Throwable $ex) {
        $res['errors']++;
        if (count($res['messages']) < 100) {
            $msg = $ex instanceof PDOException ? (str_contains($ex->getMessage(), 'Duplicate') ? 'doublon (CNI déjà présente)' : 'erreur base de données') : $ex->getMessage();
            $res['messages'][] = "Ligne $line : $msg";
        }
    }
}

db()->prepare('UPDATE imports SET inserted = inserted + ?, updated = updated + ?, skipped = skipped + ?, errors = errors + ? WHERE id = ?')
    ->execute([$res['inserted'], $res['updated'], $res['skipped'], $res['errors'], $importId]);
json_out(['ok' => true] + $res);

/* ---------------- Fonctions de normalisation ---------------- */

function parse_any_date($v): ?string
{
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    // Numéro de série Excel
    if (preg_match('/^\d{4,5}(\.\d+)?$/', $v) && (float)$v > 3000 && (float)$v < 80000) {
        return date('Y-m-d', (int)round(((float)$v - 25569) * 86400));
    }
    $v = preg_replace('/[T ].*$/', '', $v);
    if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $v, $m)) {
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})$/', $v, $m)) {
        [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($y < 100) {
            $y += $y > (int)date('y') ? 1900 : 2000;
        }
        if ($mo > 12 && $d <= 12) {
            [$d, $mo] = [$mo, $d]; // format américain
        }
    } else {
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    }
    return checkdate($mo, $d, $y) && $y > 1900 && $y <= (int)date('Y') + 1 ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

function split_full_name(string $full): array
{
    $parts = preg_split('/\s+/', trim($full));
    $upper = array_filter($parts, fn($p) => mb_strlen($p) > 1 && $p === mb_strtoupper($p) && preg_match('/\p{L}/u', $p));
    if ($upper && count($upper) < count($parts)) {
        return [implode(' ', $upper), implode(' ', array_diff_key($parts, $upper))];
    }
    return [array_shift($parts), implode(' ', $parts)];
}

function norm_sexe(string $v): ?string
{
    $n = normalize_txt($v);
    if ($n === '') {
        return null;
    }
    if (in_array($n, ['m', 'h', 'masculin', 'homme', 'male', 'man', 'mr', 'monsieur', '1'], true) || str_starts_with($n, 'mas')) {
        return 'M';
    }
    if (in_array($n, ['f', 'feminin', 'femme', 'female', 'woman', 'mme', 'madame', 'mlle', '2'], true) || str_starts_with($n, 'fem')) {
        return 'F';
    }
    return null;
}

function norm_langue(string $v): ?string
{
    $n = normalize_txt($v);
    if ($n === '') {
        return null;
    }
    if (str_starts_with($n, 'fr')) {
        return 'Français';
    }
    if (str_starts_with($n, 'an') || str_starts_with($n, 'en')) {
        return 'Anglais';
    }
    return null;
}

function norm_situation(string $v): ?string
{
    $n = normalize_txt($v);
    if ($n === '') {
        return null;
    }
    $map = ['celib' => 'Célibataire', 'single' => 'Célibataire', 'mari' => 'Marié(e)', 'epou' => 'Marié(e)', 'married' => 'Marié(e)',
        'union' => 'Union libre / Concubinage', 'concub' => 'Union libre / Concubinage', 'fianc' => 'Fiancé(e)', 'separ' => 'Séparé(e)',
        'divor' => 'Divorcé(e)', 'veu' => 'Veuf / Veuve', 'widow' => 'Veuf / Veuve'];
    foreach ($map as $k => $s) {
        if (str_contains($n, $k)) {
            return $s;
        }
    }
    return mb_substr($v, 0, 40);
}

function norm_statut(string $v): string
{
    $n = normalize_txt($v);
    return match (true) {
        str_starts_with($n, 'inact') => 'inactif',
        str_starts_with($n, 'susp') || str_starts_with($n, 'bloq') => 'suspendu',
        str_starts_with($n, 'clo') || str_starts_with($n, 'ferm') || str_starts_with($n, 'clos') => 'cloture',
        default => 'actif',
    };
}
