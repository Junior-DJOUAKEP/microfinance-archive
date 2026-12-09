<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/maintenance_lib.php';
$me = require_login();
require_perm('app.maintenance');

$tabs = ['settings' => ['bi-sliders', 'Paramètres'], 'backup' => ['bi-database-down', 'Sauvegardes'], 'integrity' => ['bi-shield-check', 'Intégrité & nettoyage'], 'health' => ['bi-heart-pulse', 'Santé du système'], 'system' => ['bi-cpu', 'Système']];
$tab = array_key_exists($_GET['tab'] ?? '', $tabs) ? $_GET['tab'] : 'settings';

// Téléchargement d'une sauvegarde
if (isset($_GET['download'])) {
    $n = basename((string)$_GET['download']);
    if (!valid_backup_name($n)) {
        http_response_code(404);
        exit('Fichier introuvable.');
    }
    log_action('BACKUP_DOWNLOAD', "Téléchargement de $n");
    header('Content-Type: ' . (str_ends_with($n, '.zip') ? 'application/zip' : 'application/sql'));
    header('Content-Disposition: attachment; filename="' . $n . '"');
    header('Content-Length: ' . filesize(BACKUPS_PATH . '/' . $n));
    readfile(BACKUPS_PATH . '/' . $n);
    exit;
}

// Script d'installation de la tâche planifiée Windows (toutes les 15 minutes)
if (isset($_GET['download_task'])) {
    $ini = php_ini_loaded_file();
    $phpExe = $ini ? dirname($ini) . '\\php.exe' : 'C:\\xampp\\php\\php.exe';
    $script = str_replace('/', '\\', __DIR__ . '/cron_backup.php');
    $bat = "@echo off\r\nchcp 65001 >nul\r\n"
        . "echo ============================================================\r\n"
        . "echo  MicroFinance Archive - Installation de la sauvegarde automatique\r\n"
        . "echo ============================================================\r\n"
        . "echo.\r\necho Ce script doit etre lance avec un clic droit puis \"Executer en tant qu'administrateur\".\r\necho.\r\n"
        . "schtasks /Create /TN \"MicroFinance Archive - Sauvegarde\" /TR \"\\\"$phpExe\\\" \\\"$script\\\"\" /SC MINUTE /MO 15 /RU SYSTEM /RL HIGHEST /F\r\n"
        . "if %errorlevel%==0 (echo. & echo Tache installee : la planification choisie dans l'application sera respectee, meme sans utilisateur connecte.) else (echo. & echo ECHEC : relancez ce fichier en tant qu'administrateur.)\r\n"
        . "echo.\r\necho Pour la supprimer plus tard : schtasks /Delete /TN \"MicroFinance Archive - Sauvegarde\" /F\r\necho.\r\npause\r\n";
    log_action('BACKUP_TASK_DOWNLOAD', 'Téléchargement du script de tâche planifiée Windows');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="installer_sauvegarde_auto_MFA.bat"');
    echo $bat;
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $a = $_POST['action'] ?? '';
    @set_time_limit(300);
    try {
        switch ($a) {
            case 'settings':
                $vals = [
                    'agency_name'         => mb_substr(trim($_POST['agency_name'] ?? ''), 0, 120),
                    'log_retention_days'  => min(365, max(1, (int)$_POST['log_retention_days'])),
                    'session_timeout'     => min(480, max(5, (int)$_POST['session_timeout'])),
                    'max_login_attempts'  => min(20, max(3, (int)$_POST['max_login_attempts'])),
                    'lockout_minutes'     => min(1440, max(1, (int)$_POST['lockout_minutes'])),
                    'maintenance_message' => mb_substr(trim($_POST['maintenance_message'] ?? ''), 0, 300),
                    'maintenance_mode'    => !empty($_POST['maintenance_mode']) ? '1' : '0',
                ];
                $was = setting('maintenance_mode');
                foreach ($vals as $k => $v) {
                    setting_set($k, $v);
                }
                log_action('MAINT_SETTINGS', 'Paramètres mis à jour (rétention logs : ' . $vals['log_retention_days'] . ' j, session : ' . $vals['session_timeout'] . ' min)');
                if ($was !== $vals['maintenance_mode']) {
                    log_action('MAINT_MODE', 'Mode maintenance ' . ($vals['maintenance_mode'] === '1' ? 'ACTIVÉ' : 'désactivé'));
                }
                flash('success', 'Paramètres enregistrés.');
                break;

            case 'backup':
                $r = full_backup('full');
                $msg = 'Sauvegarde complète créée : ' . $r['file'] . ' (' . human_size($r['size']) . ' — ' . $r['counts']['clients'] . ' client(s), '
                    . $r['counts']['users'] . ' utilisateur(s), ' . $r['counts']['documents'] . ' document(s), ' . $r['counts']['avatars'] . ' photo(s) de profil)';
                if ($r['copy']) {
                    $msg .= str_starts_with($r['copy'], 'ERREUR') ? ' — ' . $r['copy'] : ' — copie : ' . $r['copy'];
                }
                log_action('BACKUP_CREATE', $msg);
                flash(str_contains((string)$r['copy'], 'ERREUR') ? 'warning' : 'success', $msg);
                $tab = 'backup';
                break;

            case 'backup_settings':
                $cfg = backup_schedule(array_merge($_POST, ['backup_weekdays' => implode(',', (array)($_POST['backup_weekdays'] ?? []))]));
                $enable = !empty($_POST['backup_auto']);
                $copyDir = normalize_dir_path((string)($_POST['backup_copy_dir'] ?? ''));
                $err = null;
                if ($cfg['mode'] === 'weekly' && !$cfg['weekdays']) {
                    $err = 'Choisissez au moins un jour de la semaine.';
                } elseif ($cfg['mode'] === 'once' && (!$cfg['once'] || strtotime($cfg['once'] . ' ' . $cfg['time']) <= time())) {
                    $err = 'Choisissez une date et une heure à venir pour la sauvegarde unique.';
                } elseif ($cfg['mode'] === 'dates' && !backup_next_slots(1, $cfg)) {
                    $err = 'Sélectionnez au moins une date à venir sur le calendrier.';
                }
                if ($err) {
                    flash('error', $err);
                    $tab = 'backup';
                    break;
                }
                foreach ([
                    'backup_auto' => $enable ? '1' : '0', 'backup_mode' => $cfg['mode'], 'backup_time' => $cfg['time'],
                    'backup_weekdays' => implode(',', $cfg['weekdays']), 'backup_monthday' => $cfg['monthday'], 'backup_interval' => $cfg['interval'],
                    'backup_start_date' => $cfg['start'], 'backup_once_date' => $cfg['once'], 'backup_dates' => implode(',', $cfg['dates']),
                    'backup_keep' => min(90, max(1, (int)($_POST['backup_keep'] ?? 7))), 'backup_copy_dir' => $copyDir,
                    // les échéances antérieures à cet enregistrement ne déclenchent pas de sauvegarde
                    'backup_schedule_saved_at' => date('Y-m-d H:i:s'),
                ] as $k => $v) {
                    setting_set($k, $v);
                }
                log_action('BACKUP_SETTINGS', 'Sauvegarde automatique ' . ($enable ? 'ACTIVÉE' : 'désactivée') . ' — ' . backup_schedule_label($cfg)
                    . ', ' . (int)$_POST['backup_keep'] . ' conservée(s)' . ($copyDir ? " — copie vers $copyDir" : ''));
                if ($copyDir !== '' && !dir_is_writable($copyDir)) {
                    flash('warning', "Planification enregistrée, mais le dossier de copie « $copyDir » n'existe pas ou n'est pas accessible en écriture. Choisissez-en un autre avec « Parcourir ».");
                } else {
                    flash('success', 'Planification enregistrée : ' . backup_schedule_label($cfg) . '.');
                }
                $tab = 'backup';
                break;

            case 'backup_delete':
                $n = basename((string)$_POST['file']);
                if (valid_backup_name($n)) {
                    unlink(BACKUPS_PATH . '/' . $n);
                    log_action('BACKUP_DELETE', "Sauvegarde supprimée : $n");
                    flash('success', "Sauvegarde $n supprimée.");
                }
                $tab = 'backup';
                break;

            case 'restore':
            case 'restore_upload':
                if ($a === 'restore') {
                    $n = basename((string)$_POST['file']);
                    if (!valid_backup_name($n) || str_starts_with($n, 'mfa_documents_')) {
                        throw new RuntimeException('Sauvegarde invalide.');
                    }
                    $path = BACKUPS_PATH . '/' . $n;
                } else {
                    $up = $_FILES['backupfile'] ?? null;
                    if (!$up || $up['error'] !== UPLOAD_ERR_OK || !preg_match('/\.(zip|sql)$/i', $up['name'])) {
                        throw new RuntimeException('Sélectionnez une sauvegarde valide (.zip complète ou ancien .sql). Taille maximale de l\'envoi : ' . ini_get('upload_max_filesize') . '.');
                    }
                    $n = 'mfa_upload_' . date('Ymd_His') . '.' . strtolower(pathinfo($up['name'], PATHINFO_EXTENSION));
                    move_uploaded_file($up['tmp_name'], BACKUPS_PATH . '/' . $n);
                    $path = BACKUPS_PATH . '/' . $n;
                }
                // Sauvegarde de sécurité complète avant toute restauration
                $safety = class_exists('ZipArchive') ? full_backup('safety')['file'] : backup_database();
                if (str_ends_with($n, '.zip')) {
                    $r = restore_full($path);
                    $detail = ($r['manifest']['counts']['clients'] ?? '?') . ' client(s), ' . ($r['manifest']['counts']['documents'] ?? '?') . ' document(s) du ' . (isset($r['manifest']['created_at']) ? date('d/m/Y H:i', strtotime($r['manifest']['created_at'])) : '?');
                } else {
                    $count = restore_sql($path);
                    install_schema(db());
                    $detail = "$count requêtes (base uniquement, ancien format)";
                }
                log_action('BACKUP_RESTORE', "Restauration depuis $n — $detail. Sauvegarde de sécurité : $safety");
                // L'utilisateur peut ne plus exister dans la base restaurée
                if (!current_user(true)) {
                    session_unset();
                    flash('success', 'Restauration effectuée. Veuillez vous reconnecter.');
                    redirect('login.php');
                }
                flash('success', "Restauration effectuée depuis $n ($detail). Sauvegarde de sécurité créée avant : $safety");
                $tab = 'backup';
                break;

            case 'clean_orphans':
                $r = integrity_report();
                $n = 0;
                foreach ($r['orphans'] as $o) {
                    delete_stored($o['file']);
                    $n++;
                }
                foreach ($r['orphan_avatars'] as $o) {
                    delete_stored($o, AVATARS_PATH);
                    $n++;
                }
                log_action('MAINT_CLEAN', "$n fichier(s) orphelin(s) supprimé(s)");
                flash('success', "$n fichier(s) orphelin(s) supprimé(s).");
                $tab = 'integrity';
                break;

            case 'fix_missing':
                $r = integrity_report();
                foreach ($r['missing'] as $m) {
                    db()->prepare('DELETE FROM client_documents WHERE id = ?')->execute([$m['doc_id']]);
                }
                $n = db()->exec('DELETE d FROM client_documents d LEFT JOIN clients c ON c.id = d.client_id WHERE c.id IS NULL');
                log_action('MAINT_FIX', count($r['missing']) . ' référence(s) de document manquant retirée(s), ' . $n . ' document(s) sans client');
                flash('success', (count($r['missing']) + $n) . ' référence(s) corrigée(s).');
                $tab = 'integrity';
                break;

            case 'optimize':
                foreach (APP_TABLES as $t) {
                    db()->query("OPTIMIZE TABLE `$t`")->fetchAll();
                }
                log_action('MAINT_OPTIMIZE', 'Optimisation des tables');
                flash('success', 'Tables optimisées.');
                $tab = 'integrity';
                break;

            case 'clear_tmp':
                $n = 0;
                foreach (glob(TMP_PATH . '/*') ?: [] as $f) {
                    if (is_file($f) && basename($f) !== '.gitkeep') {
                        unlink($f);
                        $n++;
                    }
                }
                log_action('MAINT_CLEAN', "Fichiers temporaires vidés ($n)");
                flash('success', "$n fichier(s) temporaire(s) supprimé(s).");
                $tab = 'integrity';
                break;

            case 'unlock_all':
                $n = db()->exec('UPDATE users SET failed_attempts = 0, locked_until = NULL WHERE locked_until IS NOT NULL OR failed_attempts > 0');
                log_action('MAINT_UNLOCK', "Déverrouillage de tous les comptes ($n)");
                flash('success', "$n compte(s) déverrouillé(s).");
                $tab = 'integrity';
                break;

            case 'clear_cache':
                remove_dir(TMP_PATH . '/cache');
                log_action('MAINT_CLEAN', 'Cache des statistiques vidé');
                flash('success', 'Cache des statistiques vidé : les chiffres seront recalculés à la prochaine ouverture.');
                $tab = 'health';
                break;

            case 'purge_logs':
                auto_purge_logs_now();
                flash('success', 'Purge des journaux exécutée selon la durée de rétention.');
                $tab = 'integrity';
                break;
        }
    } catch (Throwable $ex) {
        log_action('MAINT_ERROR', mb_substr($a . ' : ' . $ex->getMessage(), 0, 400));
        flash('error', 'Erreur : ' . $ex->getMessage());
    }
    redirect('maintenance.php?tab=' . $tab);
}

function auto_purge_logs_now(): void
{
    setting_set('last_log_purge', '');
    $days = max(1, (int)setting('log_retention_days', 3));
    $st = db()->prepare('DELETE FROM logs WHERE created_at < (NOW() - INTERVAL ? DAY)');
    $st->execute([$days]);
    setting_set('last_log_purge', date('Y-m-d H:i:s'));
    log_action('LOGS_PURGE', 'Purge manuelle selon rétention (' . $st->rowCount() . ' entrée(s))');
}

$pageTitle = 'Maintenance';
$activeNav = 'maintenance';
$pageScripts = $tab === 'backup' ? ['assets/js/backup.js'] : [];
require __DIR__ . '/includes/header.php';
?>
<div class="page-head">
  <div><h1><i class="bi bi-tools"></i> Maintenance de l'application</h1><p>Administration complète depuis l'interface, sans accès au code source ni à la base de données.</p></div>
</div>
<div class="tabs">
  <?php foreach ($tabs as $k => [$ic, $lbl]): ?><a href="?tab=<?= $k ?>" class="<?= $tab === $k ? 'active' : '' ?>"><i class="bi <?= $ic ?>"></i> <?= $lbl ?></a><?php endforeach; ?>
</div>

<?php if ($tab === 'settings'): ?>
<form method="post" class="card" style="max-width:900px">
  <?= csrf_field() ?><input type="hidden" name="action" value="settings">
  <div class="form-grid">
    <div class="form-section"><i class="bi bi-building"></i> Institution</div>
    <div class="field full"><label>Nom de l'institution / siège (affiché sur les exports multi-agences). Les agences se gèrent dans <a href="<?= e(base_url('agences.php')) ?>">Agences</a>.</label><input type="text" name="agency_name" value="<?= e(setting('agency_name')) ?>" maxlength="120"></div>
    <div class="form-section"><i class="bi bi-shield-lock"></i> Sécurité</div>
    <div class="field"><label>Expiration de session (minutes d'inactivité)</label><input type="number" name="session_timeout" min="5" max="480" value="<?= e(setting('session_timeout', 30)) ?>"></div>
    <div class="field"><label>Rétention des journaux (jours)</label><input type="number" name="log_retention_days" min="1" max="365" value="<?= e(setting('log_retention_days', 3)) ?>"><small>Suppression automatique au-delà (3 jours par défaut).</small></div>
    <div class="field"><label>Tentatives de connexion avant verrouillage</label><input type="number" name="max_login_attempts" min="3" max="20" value="<?= e(setting('max_login_attempts', 5)) ?>"></div>
    <div class="field"><label>Durée du verrouillage (minutes)</label><input type="number" name="lockout_minutes" min="1" max="1440" value="<?= e(setting('lockout_minutes', 15)) ?>"></div>
    <div class="form-section"><i class="bi bi-cone-striped"></i> Mode maintenance</div>
    <div class="field full">
      <label class="check"><input type="checkbox" name="maintenance_mode" value="1" <?= setting('maintenance_mode') === '1' ? 'checked' : '' ?>> Activer le mode maintenance (seuls les super administrateurs peuvent se connecter ; les autres sessions sont fermées)</label>
    </div>
    <div class="field full"><label>Message affiché aux utilisateurs</label><textarea name="maintenance_message" maxlength="300"><?= e(setting('maintenance_message')) ?></textarea></div>
  </div>
  <div class="form-actions"><button class="btn btn-primary"><i class="bi bi-check2"></i> Enregistrer les paramètres</button></div>
</form>

<?php elseif ($tab === 'backup'):
    $backups = list_backups();
    $auto = setting('backup_auto') === '1';
    $cfg = backup_schedule();
    $copyDir = (string)setting('backup_copy_dir', '');
    $copyOk = $copyDir !== '' && dir_is_writable($copyDir);
    $nextSlot = backup_next_slot();
?>
<?php if (!class_exists('ZipArchive')): ?>
  <div class="alert alert-danger"><i class="bi bi-exclamation-octagon"></i> L'extension PHP <strong>zip</strong> est désactivée : la sauvegarde complète est impossible. Activez <code>extension=zip</code> dans php.ini puis redémarrez Apache.</div>
<?php endif; ?>
<div class="grid grid-2">
  <form method="post" class="card" data-confirm="Créer maintenant une sauvegarde complète (base + tous les documents + photos) ?" data-confirm-ok="Sauvegarder">
    <?= csrf_field() ?><input type="hidden" name="action" value="backup">
    <div class="card-head"><h2><i class="bi bi-database-down"></i> Sauvegarde manuelle complète</h2></div>
    <p class="muted" style="margin-top:0">Une seule archive ZIP contient <strong>tout</strong> : la base de données (agences, clients, utilisateurs et profils, documents, imports, journaux, paramètres), tous les documents scannés (PDF, Word, photos) et les photos de profil.</p>
    <button class="btn btn-primary" <?= class_exists('ZipArchive') ? '' : 'disabled' ?>><i class="bi bi-plus-circle"></i> Sauvegarder maintenant</button>
  </form>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-activity"></i> État de la sauvegarde automatique</h2><?= $auto ? '<span class="badge badge-success">Activée</span>' : '<span class="badge badge-muted">Désactivée</span>' ?></div>
    <dl class="dl" style="grid-template-columns:1fr 1fr">
      <div style="grid-column:1/-1"><dt>Planification</dt><dd><?= e(backup_schedule_label($cfg)) ?></dd></div>
      <div><dt>Dernière sauvegarde auto</dt><dd><?= setting('last_auto_backup') ? fdate(setting('last_auto_backup'), true) : '—' ?></dd></div>
      <div><dt>Prochaine sauvegarde</dt><dd><?= $auto && $nextSlot ? date('d/m/Y à H:i', $nextSlot) : '—' ?></dd></div>
      <div style="grid-column:1/-1"><dt>Dossier de copie</dt><dd><?= $copyDir === '' ? '<span class="muted">Aucun (serveur uniquement)</span>' : '<span class="mono">' . e($copyDir) . '</span> ' . ($copyOk ? '<span class="badge badge-success"><i class="bi bi-check-circle"></i> Accessible</span>' : '<span class="badge badge-danger"><i class="bi bi-x-circle"></i> Inaccessible</span>') ?></dd></div>
    </dl>
  </div>
</div>

<form method="post" class="card" id="bkForm">
  <?= csrf_field() ?><input type="hidden" name="action" value="backup_settings">
  <input type="hidden" name="backup_dates" id="bkDates" value="<?= e(implode(',', $cfg['dates'])) ?>">
  <div class="card-head"><h2><i class="bi bi-calendar-week"></i> Planifier la sauvegarde automatique</h2>
    <label class="check" style="font-weight:600"><input type="checkbox" name="backup_auto" value="1" <?= $auto ? 'checked' : '' ?>> Activer</label>
  </div>
  <div class="grid grid-2" style="align-items:start">
    <div>
      <div class="field" style="margin-bottom:14px"><label>Fréquence</label>
        <div class="bk-modes">
          <?php foreach (BACKUP_MODES as $k => $l): ?>
            <label><input type="radio" name="backup_mode" value="<?= $k ?>" <?= $cfg['mode'] === $k ? 'checked' : '' ?>>
              <i class="bi <?= ['daily' => 'bi-calendar-day', 'weekly' => 'bi-calendar-week', 'monthly' => 'bi-calendar-month', 'interval' => 'bi-arrow-repeat', 'once' => 'bi-calendar-event', 'dates' => 'bi-calendar-check'][$k] ?>"></i> <?= e($l) ?></label>
          <?php endforeach; ?>
        </div>
      </div>
      <div class="form-grid">
        <div class="field"><label id="bkTimeLbl">Heure</label><input type="time" name="backup_time" value="<?= e($cfg['time']) ?>" step="60" required></div>
        <div class="field bk-opt" data-modes="interval"><label>Intervalle</label>
          <select name="backup_interval"><?php foreach ([1, 2, 3, 4, 6, 8, 12] as $i): ?><option value="<?= $i ?>" <?= $cfg['interval'] === $i ? 'selected' : '' ?>>Toutes les <?= $i ?> heure<?= $i > 1 ? 's' : '' ?></option><?php endforeach; ?></select>
        </div>
        <div class="field bk-opt" data-modes="monthly"><label>Jour du mois</label>
          <select name="backup_monthday"><?php for ($d = 1; $d <= 28; $d++): ?><option value="<?= $d ?>" <?= $cfg['monthday'] === (string)$d ? 'selected' : '' ?>>Le <?= $d ?></option><?php endfor; ?><option value="last" <?= $cfg['monthday'] === 'last' ? 'selected' : '' ?>>Le dernier jour du mois</option></select>
        </div>
        <div class="field bk-opt" data-modes="once"><label>Date</label><input type="date" name="backup_once_date" value="<?= e($cfg['once']) ?>"></div>
        <div class="field bk-opt" data-modes="daily weekly monthly interval"><label>À partir du <small>(facultatif)</small></label><input type="date" name="backup_start_date" value="<?= e($cfg['start']) ?>"></div>
        <div class="field full bk-opt" data-modes="weekly"><label>Jours</label>
          <div class="bk-days"><?php foreach (JOURS_SEMAINE as $k => $j): ?><label><input type="checkbox" name="backup_weekdays[]" value="<?= $k ?>" <?= in_array($k, $cfg['weekdays'], true) ? 'checked' : '' ?>><span><?= $j ?></span></label><?php endforeach; ?></div>
        </div>
        <div class="field full bk-opt" data-modes="dates"><p class="hint" style="margin:0"><i class="bi bi-hand-index"></i> Cliquez sur les jours du calendrier pour les ajouter ou les retirer.</p></div>
        <div class="field"><label>Sauvegardes auto conservées</label><input type="number" name="backup_keep" min="1" max="90" value="<?= (int)setting('backup_keep', 7) ?>"><small>Les plus anciennes sont supprimées.</small></div>
        <div class="field full"><label>Dossier de copie <small>(facultatif — disque externe, clé USB, autre disque, dossier réseau)</small></label>
          <div style="display:flex;gap:8px">
            <input type="text" name="backup_copy_dir" id="bkCopy" value="<?= e($copyDir) ?>" placeholder="Aucun : cliquez sur « Parcourir »">
            <button type="button" class="btn btn-light" id="bkBrowse"><i class="bi bi-folder2-open"></i> Parcourir…</button>
            <button type="button" class="btn btn-light btn-icon" id="bkClear" title="Ne pas copier"><i class="bi bi-x-lg"></i></button>
          </div>
          <small id="bkCopyState"></small>
        </div>
      </div>
    </div>
    <div>
      <div class="bk-cal">
        <div class="bk-cal-head">
          <button type="button" class="btn btn-light btn-sm btn-icon" data-cal="-1" title="Mois précédent"><i class="bi bi-chevron-left"></i></button>
          <strong id="bkCalTitle">…</strong>
          <button type="button" class="btn btn-light btn-sm btn-icon" data-cal="1" title="Mois suivant"><i class="bi bi-chevron-right"></i></button>
        </div>
        <div class="bk-cal-grid" id="bkCal"></div>
        <div class="bk-legend"><span><i class="dot planned"></i> Sauvegarde prévue</span><span><i class="dot today"></i> Aujourd'hui</span></div>
      </div>
      <div class="bk-next">
        <div class="small muted" id="bkLabel"></div>
        <strong class="small">Prochaines sauvegardes</strong>
        <ol id="bkNext"></ol>
      </div>
    </div>
  </div>
  <div class="form-actions"><button class="btn btn-primary"><i class="bi bi-check2"></i> Enregistrer la planification</button></div>
</form>

<div class="card">
  <div class="card-head"><h2><i class="bi bi-windows"></i> Sauvegarde même quand personne n'utilise l'application</h2></div>
  <p class="small muted" style="margin-top:0">Sans action de votre part, la sauvegarde se lance à la première visite d'un utilisateur après l'heure prévue. Pour qu'elle se fasse <strong>exactement à l'heure</strong>, même la nuit sans personne connecté, installez une fois la tâche planifiée Windows : téléchargez le fichier ci-dessous puis faites <strong>clic droit → Exécuter en tant qu'administrateur</strong>. Elle vérifie toutes les 15 minutes et respecte la planification choisie ci-dessus.</p>
  <a class="btn btn-light" href="?tab=backup&download_task=1"><i class="bi bi-download"></i> Télécharger l'installateur de la tâche (.bat)</a>
</div>

<div class="modal" id="dirModal" hidden>
  <div class="modal-box wide">
    <h3 style="justify-content:space-between"><span><i class="bi bi-folder2-open" style="color:var(--primary)"></i> Choisir le dossier de copie</span><button type="button" class="icon-btn" data-dir-close><i class="bi bi-x-lg"></i></button></h3>
    <div class="dir-drives" id="dirDrives"></div>
    <div class="dir-path"><button type="button" class="btn btn-light btn-sm btn-icon" id="dirUp" title="Dossier parent"><i class="bi bi-arrow-up"></i></button><span class="mono" id="dirPath"></span></div>
    <div class="dir-list" id="dirList"></div>
    <div class="dir-new" id="dirNew" hidden><input type="text" id="dirNewName" placeholder="Nom du nouveau dossier" maxlength="80"><button type="button" class="btn btn-primary btn-sm" id="dirNewOk">Créer</button></div>
    <div class="small" id="dirState" style="margin-top:8px"></div>
    <div class="modal-actions" style="justify-content:space-between">
      <button type="button" class="btn btn-light" id="dirNewBtn"><i class="bi bi-folder-plus"></i> Nouveau dossier</button>
      <div style="display:flex;gap:8px"><button type="button" class="btn btn-light" data-dir-close>Annuler</button><button type="button" class="btn btn-primary" id="dirChoose" disabled><i class="bi bi-check2"></i> Choisir ce dossier</button></div>
    </div>
  </div>
</div>
<form method="post" enctype="multipart/form-data" class="card" data-confirm="Restaurer depuis ce fichier ? TOUTES les données actuelles (base, documents, photos) seront remplacées. Une sauvegarde de sécurité complète sera créée avant." data-confirm-title="Restauration" data-confirm-ok="Restaurer">
  <?= csrf_field() ?><input type="hidden" name="action" value="restore_upload">
  <div class="card-head"><h2><i class="bi bi-database-up"></i> Restaurer depuis un fichier de votre ordinateur</h2><span class="small muted">Envoi max. <?= e(ini_get('upload_max_filesize')) ?> — au-delà, copiez le ZIP dans storage/backups puis restaurez-le depuis la liste</span></div>
  <div class="dropzone"><input type="file" name="backupfile" accept=".zip,.sql" required><i class="bi bi-file-zip"></i><div class="dz-name">Sauvegarde complète .zip (ou ancien fichier .sql)</div></div>
  <div class="form-actions"><button class="btn btn-danger"><i class="bi bi-arrow-counterclockwise"></i> Restaurer</button></div>
</form>
<div class="card">
  <div class="card-head"><h2><i class="bi bi-archive"></i> Sauvegardes disponibles</h2><span class="small muted"><?= count($backups) ?> fichier(s) · <?= human_size(array_sum(array_column($backups, 'size'))) ?> · dossier protégé storage/backups</span></div>
  <?php if (!$backups): ?>
    <div class="empty"><i class="bi bi-archive"></i>Aucune sauvegarde pour le moment.</div>
  <?php else: ?>
  <div class="table-wrap"><table class="table">
    <thead><tr><th>Fichier</th><th>Date</th><th class="text-right">Taille</th><th class="text-right">Actions</th></tr></thead>
    <tbody>
    <?php foreach ($backups as $b): ?>
      <tr>
        <td><i class="bi <?= str_ends_with($b['name'], '.zip') ? 'bi-file-zip' : 'bi-filetype-sql' ?>"></i> <span class="mono"><?= e($b['name']) ?></span>
          <?= ['full' => '<span class="badge badge-primary">Complète · manuelle</span>', 'auto' => '<span class="badge badge-success">Complète · automatique</span>', 'safety' => '<span class="badge badge-warning">Sécurité (avant restauration)</span>', 'upload' => '<span class="badge badge-info">Envoyée</span>', 'backup' => '<span class="badge badge-muted">Base seule (ancien format)</span>', 'documents' => '<span class="badge badge-muted">Documents seuls (ancien format)</span>'][$b['type']] ?? '' ?></td>
        <td><?= date('d/m/Y H:i', $b['date']) ?></td>
        <td class="text-right"><?= human_size($b['size']) ?></td>
        <td><div class="actions">
          <a class="btn btn-light btn-sm" href="?download=<?= urlencode($b['name']) ?>"><i class="bi bi-download"></i> Télécharger</a>
          <?php if ($b['restorable']): ?>
          <form method="post" data-confirm="Restaurer depuis <?= e($b['name']) ?> ? Les données actuelles<?= str_ends_with($b['name'], '.zip') ? ' (base, documents, photos)' : ' de la base' ?> seront remplacées. Une sauvegarde de sécurité complète sera créée avant." data-confirm-title="Restauration" data-confirm-ok="Restaurer">
            <?= csrf_field() ?><input type="hidden" name="action" value="restore"><input type="hidden" name="file" value="<?= e($b['name']) ?>">
            <button class="btn btn-light btn-sm"><i class="bi bi-arrow-counterclockwise"></i> Restaurer</button>
          </form>
          <?php endif; ?>
          <form method="post" data-confirm="Supprimer la sauvegarde <?= e($b['name']) ?> ?" data-confirm-ok="Supprimer">
            <?= csrf_field() ?><input type="hidden" name="action" value="backup_delete"><input type="hidden" name="file" value="<?= e($b['name']) ?>">
            <button class="btn btn-danger btn-sm btn-icon"><i class="bi bi-trash"></i></button>
          </form>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <p class="hint"><i class="bi bi-lightbulb"></i> Recommandation : téléchargez régulièrement une sauvegarde et conservez-la hors du serveur (disque externe, cloud).</p>
</div>

<?php elseif ($tab === 'integrity'): $r = integrity_report(); ?>
<div class="grid grid-3" style="margin-bottom:18px">
  <div class="kpi"><span class="kpi-icon <?= $r['missing'] ? 'red' : 'green' ?>"><i class="bi bi-file-earmark-x"></i></span><div><div class="kpi-val"><?= count($r['missing']) ?></div><div class="kpi-lbl">Documents référencés introuvables</div></div></div>
  <div class="kpi"><span class="kpi-icon <?= $r['orphans'] ? 'orange' : 'green' ?>"><i class="bi bi-file-earmark-break"></i></span><div><div class="kpi-val"><?= count($r['orphans']) + count($r['orphan_avatars']) ?></div><div class="kpi-lbl">Fichiers orphelins (<?= human_size(array_sum(array_column($r['orphans'], 'size'))) ?>)</div></div></div>
  <div class="kpi"><span class="kpi-icon sky"><i class="bi bi-person-lock"></i></span><div><div class="kpi-val"><?= (int)db()->query('SELECT COUNT(*) FROM users WHERE locked_until > NOW()')->fetchColumn() ?></div><div class="kpi-lbl">Comptes verrouillés</div></div></div>
</div>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-wrench-adjustable"></i> Actions de maintenance</h2></div>
    <div style="display:grid;gap:10px">
      <?php
      $actions = [
          ['fix_missing', 'bi-link-45deg', 'Corriger les références de documents manquants', 'Retirer de la base les liens vers des fichiers introuvables ?'],
          ['clean_orphans', 'bi-trash3', 'Supprimer les fichiers orphelins', 'Supprimer définitivement les fichiers non rattachés à un client ou utilisateur ?'],
          ['optimize', 'bi-speedometer2', 'Optimiser les tables de la base', ''],
          ['clear_tmp', 'bi-eraser', 'Vider les fichiers temporaires', ''],
          ['unlock_all', 'bi-unlock', 'Déverrouiller tous les comptes', 'Déverrouiller tous les comptes bloqués ?'],
          ['purge_logs', 'bi-journal-x', 'Purger les journaux selon la rétention (' . (int)setting('log_retention_days', 3) . ' j)', ''],
      ];
      foreach ($actions as [$act, $ic, $lbl, $confirm]): ?>
        <form method="post" <?= $confirm ? 'data-confirm="' . e($confirm) . '"' : '' ?>>
          <?= csrf_field() ?><input type="hidden" name="action" value="<?= $act ?>">
          <button class="btn btn-light btn-block" style="justify-content:flex-start"><i class="bi <?= $ic ?>"></i> <?= e($lbl) ?></button>
        </form>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-exclamation-triangle"></i> Documents introuvables</h2></div>
    <?php if (!$r['missing']): ?><p class="muted"><i class="bi bi-check2-circle" style="color:var(--success)"></i> Tous les documents référencés sont présents.</p><?php else: ?>
    <div class="table-wrap"><table class="table"><tbody>
      <?php foreach (array_slice($r['missing'], 0, 30) as $m): ?>
        <tr><td><a href="<?= e(base_url('client_view.php?id=' . $m['id'])) ?>"><?= e(full_name($m)) ?></a><br><span class="small mono muted"><?= e($m['reference']) ?> · <?= e(agence_name((int)$m['agence_id'])) ?></span></td><td class="small"><?= e($m['libelle'] ?: (['ouverture' => 'Ouverture de compte', 'credit' => 'Crédit bancaire', 'autre' => 'Autres documents'][$m['categorie']] ?? '')) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </div>
</div>

<?php elseif ($tab === 'health'): $h = system_health(); ?>
<div class="card">
  <div class="card-head">
    <h2><i class="bi bi-heart-pulse"></i> État général</h2>
    <span class="badge <?= ['ok' => 'badge-success', 'warn' => 'badge-warning', 'bad' => 'badge-danger'][$h['global']] ?>"><?= ['ok' => 'Tout va bien', 'warn' => 'Points à surveiller', 'bad' => 'Action nécessaire'][$h['global']] ?></span>
  </div>
  <div class="health-grid">
    <?php foreach ($h['items'] as $it): ?>
      <div class="health-item <?= $it['level'] ?>">
        <div class="hl"><i class="bi <?= $it['icon'] ?>"></i> <?= e($it['label']) ?></div>
        <div class="hv"><?= e($it['value']) ?></div>
        <div class="small muted"><?= e($it['detail']) ?></div>
      </div>
    <?php endforeach; ?>
  </div>
</div>
<?php if ($h['advice']): ?>
<div class="card">
  <div class="card-head"><h2><i class="bi bi-lightbulb"></i> Recommandations</h2></div>
  <?php foreach ($h['advice'] as [$lvl, $txt]): ?>
    <div class="alert alert-<?= $lvl === 'bad' ? 'error' : 'warning' ?>"><i class="bi <?= $lvl === 'bad' ? 'bi-x-octagon' : 'bi-exclamation-triangle' ?>"></i> <?= $txt ?></div>
  <?php endforeach; ?>
</div>
<?php endif; ?>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-table"></i> Tables de la base</h2></div>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Table</th><th class="text-right">Lignes</th><th class="text-right">Taille</th></tr></thead>
      <tbody><?php foreach ($h['tables'] as $t): ?><tr><td class="mono"><?= e($t['t']) ?></td><td class="text-right"><?= number_format((int)$t['r'], 0, ',', ' ') ?></td><td class="text-right"><?= human_size((int)$t['s']) ?></td></tr><?php endforeach; ?></tbody>
    </table></div>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-graph-up-arrow"></i> Croissance (30 derniers jours)</h2></div>
    <dl class="dl" style="grid-template-columns:1fr 1fr">
      <div><dt>Nouveaux clients</dt><dd><?= number_format($h['growth']['clients'], 0, ',', ' ') ?></dd></div>
      <div><dt>Documents archivés</dt><dd><?= number_format($h['growth']['docs'], 0, ',', ' ') ?></dd></div>
      <div><dt>Volume ajouté</dt><dd><?= human_size($h['growth']['bytes']) ?></dd></div>
      <div><dt>Espace libre estimé pour</dt><dd><?= $h['growth']['months'] === null ? '—' : ($h['growth']['months'] > 120 ? 'plus de 10 ans' : $h['growth']['months'] . ' mois') ?></dd></div>
    </dl>
    <p class="small muted">Estimation au rythme d'archivage des 30 derniers jours (documents + sauvegardes automatiques).</p>
    <form method="post" style="margin-top:12px"><?= csrf_field() ?><input type="hidden" name="action" value="clear_cache">
      <button class="btn btn-light"><i class="bi bi-arrow-clockwise"></i> Vider le cache des statistiques (<?= $h['cache_files'] ?> fichier(s))</button>
    </form>
    <p class="small muted" style="margin-bottom:0">Le tableau de bord, les statistiques et la liste des agences sont mis en cache et recalculés automatiquement après chaque modification des données.</p>
  </div>
</div>
<?php else:
    $dbSize = (int)db()->query("SELECT SUM(data_length + index_length) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn();
    $ini = fn($k) => ini_get($k);
    $toBytes = function ($v) { $v = trim((string)$v); $n = (int)$v; return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n }; };
    $exts = ['pdo_mysql' => 'Base de données', 'fileinfo' => 'Vérification des fichiers', 'mbstring' => 'Texte multi-octets', 'gd' => 'Redimensionnement des photos', 'zip' => 'Archives de documents', 'intl' => 'Normalisation des textes'];
    $counts = db()->query('SELECT (SELECT COUNT(*) FROM clients) c, (SELECT COUNT(*) FROM users) u, (SELECT COUNT(*) FROM logs) l, (SELECT COUNT(*) FROM imports) i, (SELECT COUNT(*) FROM agences) a, (SELECT COUNT(*) FROM client_documents) d')->fetch();
?>
<div class="grid grid-2">
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-info-circle"></i> Application</h2></div>
    <dl class="dl">
      <div><dt>Version</dt><dd><?= e(APP_NAME) ?> v<?= APP_VERSION ?></dd></div>
      <div><dt>Mode</dt><dd><?= APP_DEBUG ? '<span class="badge badge-warning">Débogage (désactiver en production)</span>' : '<span class="badge badge-success">Production</span>' ?></dd></div>
      <div><dt>Clients</dt><dd><?= number_format((int)$counts['c'], 0, ',', ' ') ?></dd></div>
      <div><dt>Utilisateurs</dt><dd><?= (int)$counts['u'] ?></dd></div>
      <div><dt>Entrées de journal</dt><dd><?= number_format((int)$counts['l'], 0, ',', ' ') ?></dd></div>
      <div><dt>Imports réalisés</dt><dd><?= (int)$counts['i'] ?></dd></div>
      <div><dt>Agences</dt><dd><?= (int)$counts['a'] ?></dd></div>
      <div><dt>Documents archivés</dt><dd><?= number_format((int)$counts['d'], 0, ',', ' ') ?></dd></div>
      <div><dt>Taille de la base</dt><dd><?= human_size($dbSize) ?></dd></div>
      <div><dt>Documents stockés</dt><dd><?= human_size(dir_size(DOCS_PATH)) ?></dd></div>
      <div><dt>Sauvegardes</dt><dd><?= human_size(dir_size(BACKUPS_PATH)) ?></dd></div>
      <div><dt>Espace disque libre</dt><dd><?= ($fs = @disk_free_space(STORAGE_PATH)) ? human_size((int)$fs) : '—' ?></dd></div>
    </dl>
  </div>
  <div class="card">
    <div class="card-head"><h2><i class="bi bi-hdd-stack"></i> Serveur</h2></div>
    <dl class="dl">
      <div><dt>PHP</dt><dd><?= PHP_VERSION ?></dd></div>
      <div><dt>Base de données</dt><dd><?= e(db()->query('SELECT VERSION()')->fetchColumn()) ?></dd></div>
      <div><dt>Serveur web</dt><dd class="small"><?= e($_SERVER['SERVER_SOFTWARE'] ?? 'CLI') ?></dd></div>
      <div><dt>Fuseau horaire</dt><dd><?= e(date_default_timezone_get()) ?> · <?= date('d/m/Y H:i') ?></dd></div>
      <div><dt>upload_max_filesize</dt><dd><?= e($ini('upload_max_filesize')) ?> <?= $toBytes($ini('upload_max_filesize')) < 6 * 1048576 ? '<span class="badge badge-danger">min. 6M requis</span>' : '<span class="badge badge-success">OK</span>' ?></dd></div>
      <div><dt>post_max_size</dt><dd><?= e($ini('post_max_size')) ?> <?= $toBytes($ini('post_max_size')) < 12 * 1048576 ? '<span class="badge badge-danger">min. 12M requis</span>' : '<span class="badge badge-success">OK</span>' ?></dd></div>
      <div><dt>memory_limit</dt><dd><?= e($ini('memory_limit')) ?></dd></div>
      <div><dt>max_execution_time</dt><dd><?= e($ini('max_execution_time')) ?> s</dd></div>
    </dl>
    <h3 style="font-size:14px;margin-top:16px">Extensions PHP</h3>
    <?php foreach ($exts as $x => $why): ?>
      <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px dashed var(--border)"><span><span class="mono"><?= $x ?></span> <span class="small muted">— <?= e($why) ?></span></span><?= extension_loaded($x) ? '<span class="badge badge-success">Activée</span>' : '<span class="badge badge-warning">Absente</span>' ?></div>
    <?php endforeach; ?>
  </div>
</div>
<?php endif; ?>
<?php require __DIR__ . '/includes/footer.php'; ?>
