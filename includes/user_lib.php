<?php
/** Règles de gestion des comptes utilisateurs. */

function find_user(int $id): ?array
{
    $st = db()->prepare('SELECT * FROM users WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** L'utilisateur connecté peut-il gérer (modifier / réinitialiser / déverrouiller) ce compte ? */
function can_manage_user(array $target): bool
{
    $me = current_user();
    if ((int)$target['id'] === (int)$me['id']) {
        return false; // son propre compte se gère dans « Gestion du profil »
    }
    if ($me['role'] === 'superadmin') {
        return true;
    }
    // Administrateur général : tous les comptes sauf ceux des super administrateurs (lecture seule)
    if ($me['role'] === 'admingen') {
        return $target['role'] !== 'superadmin';
    }
    // Chef d'agence : uniquement les chargés de clientèle de SON agence (réinitialisation / déverrouillage)
    return $me['role'] === 'admin' && $target['role'] === 'agent' && (int)$target['agence_id'] === (int)$me['agence_id'];
}

/** Modification / suppression / habilitations : super admin, ou administrateur général hors comptes super admin. */
function can_edit_user(array $target): bool
{
    $me = current_user();
    if (!is_super($me) || (int)$target['id'] === (int)$me['id']) {
        return false;
    }
    return $me['role'] === 'superadmin' || $target['role'] !== 'superadmin';
}

function superadmin_count(): int
{
    return (int)db()->query("SELECT COUNT(*) FROM users WHERE role = 'superadmin' AND is_active = 1")->fetchColumn();
}

function user_validate(array $d, ?int $ignoreId = null): array
{
    $err = [];
    if ($d['nom'] === '') {
        $err['nom'] = 'Le nom est obligatoire.';
    }
    if (!preg_match('/^[a-zA-Z0-9._-]{3,60}$/', $d['username'])) {
        $err['username'] = "Nom d'utilisateur : 3 à 60 caractères (lettres, chiffres, . _ -).";
    } else {
        $st = db()->prepare('SELECT id FROM users WHERE username = ? AND id <> ?');
        $st->execute([$d['username'], $ignoreId ?? 0]);
        if ($st->fetch()) {
            $err['username'] = "Ce nom d'utilisateur est déjà utilisé.";
        }
    }
    if ($d['email'] === '' || !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        $err['email'] = 'Adresse email valide obligatoire.';
    }
    $digits = preg_replace('/\D/', '', $d['telephone']);
    if (strlen($digits) < 8 || strlen($digits) > 15) {
        $err['telephone'] = 'Numéro de téléphone obligatoire (8 à 15 chiffres).';
    }
    if (!array_key_exists($d['role'], assignable_roles())) {
        $err['role'] = 'Habilitation invalide ou non autorisée.';
    } elseif (!in_array($d['role'], GLOBAL_ROLES, true) && !isset(agences_all()[(int)$d['agence_id']])) {
        $err['agence_id'] = "Sélectionnez l'agence de rattachement.";
    }
    return $err;
}

/** Suggère un identifiant à partir du nom/prénom : jdupont, jdupont2… */
function suggest_username(string $nom, string $prenom): string
{
    $base = strtolower(preg_replace('/[^a-z0-9]/i', '', normalize_txt(mb_substr($prenom, 0, 1) . $nom))) ?: 'user';
    $base = substr($base, 0, 50);
    $name = $base;
    $i = 1;
    $st = db()->prepare('SELECT 1 FROM users WHERE username = ?');
    while (true) {
        $st->execute([$name]);
        if (!$st->fetch()) {
            return $name;
        }
        $name = $base . (++$i);
    }
}
