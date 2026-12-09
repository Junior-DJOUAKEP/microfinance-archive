<?php
require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/search.php';
require_login();

$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 80);
json_out([
    'clients' => search_clients($q, 8),
    'users'   => search_users($q, 5),
]);
