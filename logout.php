<?php
require_once __DIR__ . '/includes/bootstrap.php';

if (current_user()) {
    log_action('LOGOUT', 'Déconnexion');
}
$_SESSION = [];
session_destroy();
session_start();
flash('success', 'Vous êtes déconnecté(e).');
redirect('login.php');
