<?php
/**
 * MicroFinance Archive — Configuration
 * Copiez ce fichier en config.php et adaptez-le (XAMPP par défaut : root / mot de passe vide).
 * config.php est ignoré par Git : vos vrais identifiants ne seront jamais publiés.
 */

define('APP_NAME', 'MicroFinance Archive');
define('APP_VERSION', '2.5.0');
define('APP_COPYRIGHT_OWNER', 'Ing. DJOUAKEP DIEKEP Junior');
define('APP_START_YEAR', 2026);

// --- Base de données (MySQL / MariaDB) ---
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'microfinance_archive');
define('DB_USER', 'root');
define('DB_PASS', '');

// --- Fuseau horaire ---
define('APP_TIMEZONE', 'Africa/Douala');

// --- Stockage (hors accès direct grâce au .htaccess) ---
define('STORAGE_PATH', dirname(__DIR__) . '/storage');
define('DOCS_PATH', STORAGE_PATH . '/documents');
define('AVATARS_PATH', STORAGE_PATH . '/avatars');
define('BACKUPS_PATH', STORAGE_PATH . '/backups');
define('TMP_PATH', STORAGE_PATH . '/tmp');

// --- Limites ---
define('MAX_PDF_SIZE', 5 * 1024 * 1024);     // 5 Mo par document scanné
define('MAX_AVATAR_SIZE', 2 * 1024 * 1024);  // 2 Mo photo de profil

// Mettre à false en production
define('APP_DEBUG', false);
