<?php
/** Recherche partagée (barre rapide + page de résultats). */

function search_clients(string $q, int $limit = 8, int $offset = 0, ?int &$total = null): array
{
    $q = trim($q);
    if ($q === '') {
        $total = 0;
        return [];
    }
    $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
    $digits = preg_replace('/\D/', '', $q);
    $where = "(nom LIKE :l1 OR prenom LIKE :l2 OR CONCAT(nom,' ',IFNULL(prenom,'')) LIKE :l3 OR CONCAT(IFNULL(prenom,''),' ',nom) LIKE :l4
              OR cni LIKE :l5 OR reference LIKE :l6 OR email LIKE :l7 OR telephone LIKE :l8"
        . (strlen($digits) >= 3 ? " OR REPLACE(REPLACE(REPLACE(telephone,' ',''),'+',''),'-','') LIKE :d" : '') . ')';
    $params = ['l1' => $like, 'l2' => $like, 'l3' => $like, 'l4' => $like, 'l5' => $like, 'l6' => $like, 'l7' => $like, 'l8' => $like];
    if (strlen($digits) >= 3) {
        $params['d'] = '%' . $digits . '%';
    }
    // Cloisonnement par agence
    $scope = scope_agence_id();
    if ($scope !== null) {
        $where .= ' AND agence_id = :ag';
        $params['ag'] = $scope;
    }
    $c = db()->prepare("SELECT COUNT(*) FROM clients WHERE $where");
    $c->execute($params);
    $total = (int)$c->fetchColumn();

    $st = db()->prepare("SELECT id, agence_id, reference, nom, prenom, cni, telephone, statut, date_creation, gestionnaire_nom
                         FROM clients WHERE $where
                         ORDER BY (nom = :exact) DESC, nom, prenom LIMIT $limit OFFSET $offset");
    $st->execute($params + ['exact' => $q]);
    return $st->fetchAll();
}

function search_users(string $q, int $limit = 5): array
{
    if (!can('users.manage') || trim($q) === '') {
        return [];
    }
    $like = '%' . str_replace(['%', '_'], ['\%', '\_'], trim($q)) . '%';
    [$sw, $sp] = is_super() ? scope_where() : ['agence_id = ?', [(int)current_user()['agence_id']]];
    $st = db()->prepare("SELECT id, agence_id, nom, prenom, username, role, email, telephone, is_active FROM users
                         WHERE (nom LIKE ? OR prenom LIKE ? OR username LIKE ? OR email LIKE ? OR CONCAT(nom,' ',IFNULL(prenom,'')) LIKE ?) AND ($sw)
                         ORDER BY nom LIMIT $limit");
    $st->execute(array_merge([$like, $like, $like, $like, $like], $sp));
    return array_map(fn($u) => $u + ['role_label' => role_label($u['role']), 'agence' => $u['agence_id'] ? agence_name((int)$u['agence_id']) : 'Direction générale'], $st->fetchAll());
}
