<?php
/** Données d'export (partagées entre CSV serveur et exports navigateur). */

const EXPORT_COLUMNS = [
    'reference'              => 'Référence',
    'nom'                    => 'Nom',
    'prenom'                 => 'Prénom',
    'sexe'                   => 'Sexe',
    'date_naissance'         => 'Date de naissance',
    'lieu_naissance'         => 'Lieu de naissance',
    'nationalite'            => 'Nationalité',
    'langue'                 => 'Langue',
    'cni'                    => 'N° CNI',
    'cni_expiration'         => 'Expiration CNI',
    'telephone'              => 'Téléphone',
    'email'                  => 'Email',
    'residence'              => 'Résidence',
    'situation_matrimoniale' => 'Situation matrimoniale',
    'statut'                 => 'Statut',
    'dossier'                => 'Documents (ouverture / crédit / autres)',
    'date_creation'          => 'Date de création',
    'created_by_nom'         => 'Enregistré par',
    'gestionnaire_nom'       => 'Gestionnaire actuel',
    'agence'                 => 'Agence',
    'region'                 => 'Région',
];

function export_params(array $src): array
{
    $year = $src['year'] ?? 'all';
    $cols = array_values(array_intersect(array_keys(EXPORT_COLUMNS), (array)($src['cols'] ?? array_keys(EXPORT_COLUMNS))));
    // Agence : imposée pour les agences ; au choix pour le super admin (toutes ou une seule)
    if (is_super()) {
        $ag = (int)($src['agence'] ?? 0);
        $agence = isset(agences_all()[$ag]) ? $ag : null;
    } else {
        $agence = (int)current_user()['agence_id'];
    }
    return [
        'agence' => $agence,
        'year'   => ctype_digit((string)$year) ? (int)$year : 'all',
        'statut' => array_key_exists($src['statut'] ?? '', STATUTS) ? $src['statut'] : '',
        'cols'   => $cols ?: array_keys(EXPORT_COLUMNS),
    ];
}

function export_title(array $p): string
{
    return 'Liste des clients — ' . agence_name($p['agence']) . ' — ' . ($p['year'] === 'all' ? 'Toutes les années' : 'Année ' . $p['year'])
        . ($p['statut'] ? ' — Comptes ' . mb_strtolower(STATUTS[$p['statut']]) . 's' : '');
}

function export_rows(array $p): array
{
    $where = [];
    $params = [];
    if ($p['agence'] !== null) {
        $where[] = 'agence_id = ?';
        $params[] = $p['agence'];
    }
    if ($p['year'] !== 'all') {
        $where[] = 'YEAR(date_creation) = ?';
        $params[] = $p['year'];
    }
    if ($p['statut']) {
        $where[] = 'statut = ?';
        $params[] = $p['statut'];
    }
    $st = db()->prepare("SELECT c.*, (SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'ouverture') nb_ouv,
                         (SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'credit') nb_cred,
                         (SELECT COUNT(*) FROM client_documents d WHERE d.client_id = c.id AND d.categorie = 'autre') nb_autre
                         FROM clients c " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY agence_id, date_creation, id');
    $st->execute($params);
    $out = [];
    foreach ($st as $r) {
        $row = [];
        foreach ($p['cols'] as $c) {
            $row[] = match ($c) {
                'sexe'           => ['M' => 'Masculin', 'F' => 'Féminin'][$r['sexe']] ?? '',
                'date_naissance' => $r['date_naissance'] ? date('d/m/Y', strtotime($r['date_naissance'])) : '',
                'cni_expiration' => $r['cni_expiration'] ? date('d/m/Y', strtotime($r['cni_expiration'])) : '',
                'region'         => (string)(agences_all()[(int)$r['agence_id']]['region'] ?? ''),
                'date_creation'  => date('d/m/Y', strtotime($r['date_creation'])),
                'statut'         => STATUTS[$r['statut']] ?? $r['statut'],
                'dossier'        => $r['nb_ouv'] . ' / ' . $r['nb_cred'] . ' / ' . $r['nb_autre'],
                'agence'         => agence_name((int)$r['agence_id']),
                default          => (string)($r[$c] ?? ''),
            };
        }
        $out[] = $row;
    }
    return $out;
}

function export_slug(array $p): string
{
    $ag = $p['agence'] ? (agences_all()[$p['agence']]['code'] ?: preg_replace('/[^A-Za-z0-9]+/', '-', agence_name($p['agence']))) : 'toutes-agences';
    return trim($ag, '-') . '_' . ($p['year'] === 'all' ? 'tous' : $p['year']);
}
