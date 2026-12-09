    </main>
    <footer class="footer">
      <span><?= copyright_line() ?></span>
      <span><?= e(APP_NAME) ?> v<?= APP_VERSION ?> · <?= e(scope_label()) ?></span>
    </footer>
  </div>
</div>
<div class="modal" id="confirmModal" hidden>
  <div class="modal-box">
    <h3><i class="bi bi-exclamation-triangle"></i> <span data-title>Confirmation</span></h3>
    <p data-text></p>
    <div class="modal-actions">
      <button class="btn btn-light" data-cancel>Annuler</button>
      <button class="btn btn-danger" data-ok>Confirmer</button>
    </div>
  </div>
</div>
<script src="<?= e(asset('assets/js/app.js')) ?>"></script>
<?php
// Sauvegarde automatique due : déclenchement discret en arrière-plan
if (setting('backup_auto') === '1') {
    require_once __DIR__ . '/maintenance_lib.php';
    if (backup_is_due()): ?>
<script>setTimeout(() => MFA.post('api/auto_backup.php', {}).catch(() => {}), 1500);</script>
<?php endif;
} ?>
<?php foreach (($pageScripts ?? []) as $s): ?>
<script src="<?= e(asset($s)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
