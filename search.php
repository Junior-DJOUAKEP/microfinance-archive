<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/search.php';
require_login();

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
$total = 0;
$pg = paginate(PHP_INT_MAX, (int)($_GET['page'] ?? 1), 20);
$clients = search_clients($q, 20, $pg['offset'], $total);
$pg = paginate($total, (int)($_GET['page'] ?? 1), 20);
$users = search_users($q, 20);
if ($q !== '') {
    log_action('SEARCH', "Recherche « $q » ($total client(s))");
}

$pageTitle = 'Recherche';
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div>
    <h1>Résultats de recherche</h1>
    <p><?= $q === '' ? 'Saisissez un terme dans la barre de recherche.' : $total . ' client(s) trouvé(s) pour « ' . e($q) . ' »' ?> · <i class="bi bi-building"></i> <?= e(scope_label()) ?></p>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2><i class="bi bi-people"></i> Clients</h2></div>
  <?php if (!$clients): ?>
    <div class="empty"><i class="bi bi-search"></i>Aucun client ne correspond à votre recherche.</div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Référence</th><th>Client</th><th>CNI</th><th>Téléphone</th><th>Statut</th><th>Créé le</th><th>Gestionnaire</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($clients as $c): ?>
      <tr>
        <td class="mono"><?= e($c['reference']) ?></td>
        <td><strong><?= e(full_name($c)) ?></strong></td>
        <td><?= e($c['cni'] ?: '—') ?></td>
        <td class="nowrap"><?= e($c['telephone'] ?: '—') ?></td>
        <td><?= statut_badge($c['statut']) ?></td>
        <td><?= fdate($c['date_creation']) ?></td>
        <td><?= e($c['gestionnaire_nom'] ?: '—') ?><?= is_super() ? '<br><span class="small muted">' . e(agence_name((int)$c['agence_id'])) . '</span>' : '' ?></td>
        <td class="text-right"><a class="btn btn-light btn-sm" href="<?= e(base_url('client_view.php?id=' . $c['id'])) ?>"><i class="bi bi-eye"></i> Consulter</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?= pagination_links($pg) ?>
  <?php endif; ?>
</div>

<?php if (can('users.manage') && $users): ?>
<div class="card">
  <div class="card-head"><h2><i class="bi bi-person-badge"></i> Utilisateurs de l'application</h2></div>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Nom</th><th>Identifiant</th><th>Rôle</th><th>Email</th><th>Statut</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $x): ?>
      <tr>
        <td><strong><?= e(full_name($x)) ?></strong></td>
        <td class="mono">@<?= e($x['username']) ?></td>
        <td><span class="badge badge-primary"><?= e($x['role_label']) ?></span></td>
        <td><?= e($x['email'] ?: '—') ?></td>
        <td><?= $x['is_active'] ? '<span class="badge badge-success">Actif</span>' : '<span class="badge badge-muted">Désactivé</span>' ?></td>
        <td class="text-right"><a class="btn btn-light btn-sm" href="<?= e(base_url('users.php?q=' . urlencode($x['username']))) ?>">Gérer</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
