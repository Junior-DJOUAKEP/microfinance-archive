-- =============================================================
-- MicroFinance Archive — Schéma de la base de données (version 5 : multi-agences, régions, historique des fiches, droits temporaires)
-- L'application crée automatiquement la base au premier lancement
-- et met à jour une ancienne installation (version 1).
-- Import manuel possible via phpMyAdmin (créer d'abord la base
-- `microfinance_archive` en utf8mb4_unicode_ci).
-- =============================================================

CREATE TABLE IF NOT EXISTS agences (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  nom VARCHAR(120) NOT NULL UNIQUE,
  region VARCHAR(40) NULL,
  ville VARCHAR(80) NOT NULL,
  code VARCHAR(20) NULL UNIQUE,
  adresse VARCHAR(200) NULL,
  telephone VARCHAR(30) NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agence_id INT UNSIGNED NULL,
  nom VARCHAR(100) NOT NULL,
  prenom VARCHAR(100) NULL,
  username VARCHAR(60) NOT NULL UNIQUE,
  email VARCHAR(150) NULL,
  telephone VARCHAR(30) NULL,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('agent','admin','admingen','superadmin') NOT NULL DEFAULT 'agent',
  avatar VARCHAR(120) NULL,
  theme_color VARCHAR(20) NOT NULL DEFAULT 'blue',
  theme_mode VARCHAR(10) NOT NULL DEFAULT 'light',
  theme_layout VARCHAR(10) NOT NULL DEFAULT 'sidebar',
  theme_font VARCHAR(10) NOT NULL DEFAULT 'md',
  theme_density VARCHAR(12) NOT NULL DEFAULT 'comfortable',
  theme_sidebar VARCHAR(10) NOT NULL DEFAULT 'light',
  theme_radius VARCHAR(10) NOT NULL DEFAULT 'round',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  must_change_password TINYINT(1) NOT NULL DEFAULT 0,
  failed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  locked_until DATETIME NULL,
  last_login DATETIME NULL,
  edit_grant_until DATETIME NULL,
  edit_grant_by VARCHAR(200) NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_user_agence (agence_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS imports (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agence_id INT UNSIGNED NULL,
  filename VARCHAR(255) NOT NULL,
  file_type VARCHAR(20) NOT NULL,
  total_rows INT UNSIGNED NOT NULL DEFAULT 0,
  inserted INT UNSIGNED NOT NULL DEFAULT 0,
  updated INT UNSIGNED NOT NULL DEFAULT 0,
  skipped INT UNSIGNED NOT NULL DEFAULT 0,
  errors INT UNSIGNED NOT NULL DEFAULT 0,
  user_id INT UNSIGNED NULL,
  user_name VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_imp_agence (agence_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clients (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  agence_id INT UNSIGNED NOT NULL,
  reference VARCHAR(30) NULL UNIQUE,
  nom VARCHAR(100) NOT NULL,
  prenom VARCHAR(100) NULL,
  sexe ENUM('M','F') NULL,
  date_naissance DATE NULL,
  lieu_naissance VARCHAR(120) NULL,
  nationalite VARCHAR(80) NULL,
  langue ENUM('Français','Anglais') NULL,
  cni VARCHAR(40) NULL UNIQUE,
  cni_expiration DATE NULL,
  telephone VARCHAR(30) NULL,
  email VARCHAR(150) NULL,
  residence VARCHAR(150) NULL,
  situation_matrimoniale VARCHAR(40) NULL,
  statut ENUM('actif','inactif','suspendu','cloture') NOT NULL DEFAULT 'actif',
  date_creation DATE NOT NULL,
  created_by_id INT UNSIGNED NULL,
  created_by_nom VARCHAR(200) NULL,
  gestionnaire_id INT UNSIGNED NULL,
  gestionnaire_nom VARCHAR(200) NULL,
  source ENUM('saisie','import') NOT NULL DEFAULT 'saisie',
  import_id INT UNSIGNED NULL,
  notes TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  INDEX idx_agence (agence_id),
  INDEX idx_nom (nom, prenom),
  INDEX idx_tel (telephone),
  INDEX idx_date (date_creation),
  INDEX idx_gest (gestionnaire_nom),
  INDEX idx_createur (created_by_nom),
  INDEX idx_statut (statut),
  INDEX idx_cni_exp (cni_expiration)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_documents (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id INT UNSIGNED NOT NULL,
  categorie ENUM('ouverture','credit','autre') NOT NULL,
  libelle VARCHAR(150) NULL,
  fichier VARCHAR(160) NOT NULL,
  nom_original VARCHAR(255) NULL,
  mime VARCHAR(100) NOT NULL DEFAULT 'application/pdf',
  taille INT UNSIGNED NOT NULL DEFAULT 0,
  uploaded_by INT UNSIGNED NULL,
  uploaded_by_nom VARCHAR(200) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_doc_client (client_id, categorie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS client_history (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  client_id INT UNSIGNED NOT NULL,
  user_id INT UNSIGNED NULL,
  user_nom VARCHAR(200) NULL,
  action VARCHAR(30) NOT NULL,
  champ VARCHAR(80) NULL,
  ancienne TEXT NULL,
  nouvelle TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_hist_client (client_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS logs (
  id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id INT UNSIGNED NULL,
  username VARCHAR(60) NULL,
  role VARCHAR(20) NULL,
  agence_id INT UNSIGNED NULL,
  agence_nom VARCHAR(120) NULL,
  action VARCHAR(50) NOT NULL,
  details VARCHAR(500) NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_created (created_at),
  INDEX idx_action (action),
  INDEX idx_log_agence (agence_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS settings (
  skey VARCHAR(60) PRIMARY KEY,
  svalue TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO settings (skey, svalue) VALUES
  ('schema_version', '5'),
  ('backup_auto', '0'),
  ('backup_frequency', 'daily'),
  ('backup_hour', '20'),
  ('backup_weekday', '5'),
  ('backup_keep', '7'),
  ('backup_copy_dir', ''),
  ('last_auto_backup', ''),
  ('agency_name', 'Direction générale'),
  ('log_retention_days', '3'),
  ('session_timeout', '30'),
  ('maintenance_mode', '0'),
  ('maintenance_message', 'L''application est en maintenance. Merci de réessayer plus tard.'),
  ('max_login_attempts', '5'),
  ('lockout_minutes', '15'),
  ('last_log_purge', '');

-- Seul compte disponible au départ : super / Super123 (rattaché à toutes les agences)
INSERT IGNORE INTO users (nom, prenom, username, password_hash, role)
VALUES ('Super', 'Administrateur', 'super', '$2y$10$zA18MgcljPaz8yFTCMSoCOV6UFez8AWgcfMNbN3qZCkTQxstUIkSi', 'superadmin');
