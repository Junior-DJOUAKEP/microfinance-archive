<?php
/** @var string $pageTitle  @var string $activeNav */
$u = current_user();
$pageTitle = $pageTitle ?? APP_NAME;
$activeNav = $activeNav ?? '';
$av = avatar_url($u);

$nav = [
    ['dashboard',  'dashboard.php',  'bi-grid-1x2-fill',   'Tableau de bord', true],
    ['clients',    'clients.php',    'bi-people-fill',     'Gestion clientèle', true],
    ['statistics', 'statistics.php', 'bi-bar-chart-line-fill', 'Statistiques', true],
    ['export',     'export.php',     'bi-box-arrow-up',    'Exporter', can('client.export')],
    ['import',     'import.php',     'bi-box-arrow-in-down', 'Importer', can('client.import')],
];
$navAdmin = [
    ['agences',     'agences.php',     'bi-buildings',         'Agences', can('agences.manage')],
    ['users',       'users.php',       'bi-person-gear',       'Utilisateurs', can('users.manage')],
    ['logs',        'logs.php',        'bi-journal-text',      'Journaux (logs)', can('logs.view')],
    ['maintenance', 'maintenance.php', 'bi-tools',             'Maintenance', can('app.maintenance')],
    ['profile',     'profile.php',     'bi-person-circle',     'Gestion du profil', true],
];
?><!DOCTYPE html>
<html lang="fr" data-color="<?= e($u['theme_color']) ?>" data-mode="<?= e($u['theme_mode']) ?>" data-layout="<?= e($u['theme_layout']) ?>" data-font="<?= e($u['theme_font'] ?? 'md') ?>" data-density="<?= e($u['theme_density'] ?? 'comfortable') ?>" data-sidebar="<?= e($u['theme_sidebar'] ?? 'light') ?>" data-radius="<?= e($u['theme_radius'] ?? 'round') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="base-url" content="<?= e(base_url()) ?>">
<title><?= e($pageTitle) ?> · <?= e(APP_NAME) ?></title>
<link rel="icon" href="<?= e(base_url('assets/img/logo.png')) ?>">
<link rel="stylesheet" href="<?= e(base_url('assets/vendor/bootstrap-icons.min.css')) ?>">
<link rel="stylesheet" href="<?= e(asset('assets/css/app.css')) ?>">
</head>
<body>
<div class="app">
  <aside class="sidebar" id="sidebar">
    <a class="brand" href="<?= e(base_url('dashboard.php')) ?>">
      <span class="brand-logo"><img src="<?= e(base_url('assets/img/logo.png')) ?>" alt="MicroFinance Archive"></span>
      <span class="brand-text"><strong>MicroFinance</strong><small>Archive</small></span>
    </a>
    <nav class="nav">
      <div class="nav-section">Principal</div>
      <?php foreach ($nav as [$key, $href, $icon, $label, $show]): if (!$show) continue; ?>
        <a href="<?= e(base_url($href)) ?>" class="nav-link <?= $activeNav === $key ? 'active' : '' ?>" title="<?= e($label) ?>">
          <i class="bi <?= $icon ?>"></i><span><?= e($label) ?></span>
        </a>
      <?php endforeach; ?>
      <div class="nav-section">Paramètres</div>
      <?php foreach ($navAdmin as [$key, $href, $icon, $label, $show]): if (!$show) continue; ?>
        <a href="<?= e(base_url($href)) ?>" class="nav-link <?= $activeNav === $key ? 'active' : '' ?>" title="<?= e($label) ?>">
          <i class="bi <?= $icon ?>"></i><span><?= e($label) ?></span>
        </a>
      <?php endforeach; ?>
    </nav>
    <div class="sidebar-foot">
      <a href="<?= e(base_url('logout.php')) ?>" class="nav-link" title="Déconnexion"><i class="bi bi-box-arrow-left"></i><span>Déconnexion</span></a>
    </div>
  </aside>

  <div class="main">
    <header class="topbar">
      <button class="icon-btn" id="menuToggle" aria-label="Menu"><i class="bi bi-list"></i></button>
      <div class="search" id="quickSearch">
        <i class="bi bi-search"></i>
        <form action="<?= e(base_url('search.php')) ?>" method="get">
          <input type="search" name="q" placeholder="Recherche rapide : nom, CNI, téléphone, référence…" autocomplete="off" value="<?= e($_GET['q'] ?? '') ?>">
        </form>
        <kbd>/</kbd>
        <div class="search-results" hidden></div>
      </div>
      <?php if (is_super($u)): $scopeId = scope_agence_id(); ?>
        <form class="scope-switch" method="post" action="<?= e(base_url('api/scope.php')) ?>" title="Agence affichée">
          <?= csrf_field() ?>
          <i class="bi bi-buildings"></i>
          <select name="scope_agence" onchange="this.form.submit()">
            <option value="0">Toutes les agences</option>
            <?php foreach (agences_all() as $hdrAg): ?>
              <option value="<?= (int)$hdrAg['id'] ?>" <?= $scopeId === (int)$hdrAg['id'] ? 'selected' : '' ?>><?= e($hdrAg['nom']) ?><?= $hdrAg['is_active'] ? '' : ' (désactivée)' ?></option>
            <?php endforeach; ?>
          </select>
        </form>
      <?php else: ?>
        <span class="scope-badge" title="Votre agence"><i class="bi bi-building"></i> <?= e(agence_name((int)$u['agence_id'])) ?></span>
      <?php endif; ?>
      <div class="topbar-right">
        <button class="icon-btn" id="modeToggle" title="Mode clair / sombre"><i class="bi bi-moon-stars"></i></button>
        <div class="user-menu" id="userMenu">
          <button class="user-btn">
            <span class="avatar"><?php if ($av): ?><img src="<?= e($av) ?>" alt=""><?php else: ?><?= e(initials($u)) ?><?php endif; ?></span>
            <span class="user-meta"><strong><?= e(full_name($u)) ?></strong><small><?= e(role_label($u['role'])) ?><?= is_super($u) ? '' : ' · ' . e(agence_name((int)$u['agence_id'])) ?></small></span>
            <i class="bi bi-chevron-down"></i>
          </button>
          <div class="dropdown">
            <a href="<?= e(base_url('profile.php')) ?>"><i class="bi bi-person"></i> Mon profil</a>
            <a href="<?= e(base_url('profile.php?tab=security')) ?>"><i class="bi bi-shield-lock"></i> Mot de passe</a>
            <a href="<?= e(base_url('profile.php?tab=theme')) ?>"><i class="bi bi-palette"></i> Thème</a>
            <hr>
            <a href="<?= e(base_url('logout.php')) ?>" class="danger"><i class="bi bi-box-arrow-left"></i> Déconnexion</a>
          </div>
        </div>
      </div>
    </header>
    <nav class="topnav">
      <?php foreach (array_merge($nav, $navAdmin) as [$key, $href, $icon, $label, $show]): if (!$show) continue; ?>
        <a href="<?= e(base_url($href)) ?>" class="<?= $activeNav === $key ? 'active' : '' ?>"><i class="bi <?= $icon ?>"></i> <?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>

    <main class="content">
      <?php if (setting('maintenance_mode') === '1'): ?>
        <div class="alert alert-warning"><i class="bi bi-cone-striped"></i> Mode maintenance activé : seuls les super administrateurs peuvent se connecter.</div>
      <?php endif; ?>
      <?php if (!empty($_SESSION['default_pwd'])): ?>
        <div class="alert alert-danger"><i class="bi bi-exclamation-octagon"></i> Le compte super utilise encore le mot de passe par défaut. <a href="<?= e(base_url('profile.php?tab=security')) ?>">Changez-le maintenant</a> avant la mise en production.</div>
      <?php endif; ?>
      <?php foreach (flashes() as $flashItem): ?>
        <div class="alert alert-<?= e($flashItem['type']) ?>" data-autohide>
          <i class="bi <?= ['success' => 'bi-check-circle', 'error' => 'bi-x-circle', 'warning' => 'bi-exclamation-triangle'][$flashItem['type']] ?? 'bi-info-circle' ?>"></i>
          <?= e($flashItem['msg']) ?>
        </div>
      <?php endforeach; ?>
