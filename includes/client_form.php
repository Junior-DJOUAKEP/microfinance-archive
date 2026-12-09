<?php
/**
 * Formulaire client (création / modification).
 * @var array $data  @var array $errors  @var bool $isEdit  @var array|null $client
 */
$fe = function (string $k) use ($errors) {
    return isset($errors[$k]) ? '<small style="color:var(--danger)">' . e($errors[$k]) . '</small>' : '';
};
$inv = fn(string $k) => isset($errors[$k]) ? ' invalid' : '';
?>
<form method="post" enctype="multipart/form-data" class="card" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="MAX_FILE_SIZE" value="<?= MAX_PDF_SIZE ?>">
  <?php if (!empty($errors['doublon'])): ?>
  <div class="alert alert-warning" style="display:block">
    <strong><i class="bi bi-people"></i> Doublon possible</strong><br><?= e($errors['doublon']) ?>
    <?php if (!empty($errors['doublon_id'])): ?> <a href="<?= e(base_url('client_view.php?id=' . $errors['doublon_id'])) ?>" target="_blank">Voir la fiche existante</a> — pour un nouveau prêt, ajoutez plutôt les documents sur cette fiche.<?php endif; ?>
    <label class="check" style="margin-top:10px;color:var(--text)"><input type="checkbox" name="confirm_homonyme" value="1"> Je confirme qu'il s'agit d'une autre personne (homonyme) et je veux l'enregistrer quand même.</label>
  </div>
  <?php endif; ?>
  <div class="form-grid">
    <div class="form-section"><i class="bi bi-person"></i> Identité</div>
    <div class="field">
      <label>Nom <span class="req">*</span></label>
      <input type="text" name="nom" value="<?= e($data['nom']) ?>" class="<?= $inv('nom') ?>" maxlength="100" required style="text-transform:uppercase">
      <?= $fe('nom') ?>
    </div>
    <div class="field">
      <label>Prénom</label>
      <input type="text" name="prenom" value="<?= e($data['prenom']) ?>" maxlength="100">
    </div>
    <div class="field">
      <label>Sexe <span class="req">*</span></label>
      <div class="radio-group">
        <label><input type="radio" name="sexe" value="M" <?= $data['sexe'] === 'M' ? 'checked' : '' ?> required> Masculin</label>
        <label><input type="radio" name="sexe" value="F" <?= $data['sexe'] === 'F' ? 'checked' : '' ?>> Féminin</label>
      </div>
      <?= $fe('sexe') ?>
    </div>
    <div class="field">
      <label>Situation matrimoniale <span class="req">*</span></label>
      <select name="situation_matrimoniale" class="<?= $inv('situation_matrimoniale') ?>" required>
        <option value="">— Sélectionner —</option>
        <?php foreach (SITUATIONS as $s): ?><option <?= $data['situation_matrimoniale'] === $s ? 'selected' : '' ?>><?= e($s) ?></option><?php endforeach; ?>
      </select>
      <?= $fe('situation_matrimoniale') ?>
    </div>
    <div class="field">
      <label>Date de naissance <span class="req">*</span></label>
      <input type="date" name="date_naissance" value="<?= e($data['date_naissance']) ?>" max="<?= date('Y-m-d') ?>" class="<?= $inv('date_naissance') ?>" required>
      <?= $fe('date_naissance') ?>
    </div>
    <div class="field">
      <label>Lieu de naissance <span class="req">*</span></label>
      <input type="text" name="lieu_naissance" value="<?= e($data['lieu_naissance']) ?>" class="<?= $inv('lieu_naissance') ?>" maxlength="120" required>
      <?= $fe('lieu_naissance') ?>
    </div>
    <div class="field">
      <label>Nationalité <span class="req">*</span></label>
      <select name="nationalite" class="<?= $inv('nationalite') ?>" required>
        <option value="">— Sélectionner un pays —</option>
        <?php foreach (COUNTRIES as $c): ?><option <?= $data['nationalite'] === $c ? 'selected' : '' ?>><?= e($c) ?></option><?php endforeach; ?>
      </select>
      <?= $fe('nationalite') ?>
    </div>
    <div class="field">
      <label>Langue <span class="req">*</span></label>
      <div class="radio-group">
        <?php foreach (LANGUES as $l): ?>
          <label><input type="radio" name="langue" value="<?= e($l) ?>" <?= $data['langue'] === $l ? 'checked' : '' ?> required> <?= e($l) ?></label>
        <?php endforeach; ?>
      </div>
      <?= $fe('langue') ?>
    </div>

    <div class="form-section"><i class="bi bi-telephone"></i> Pièce d'identité &amp; contact</div>
    <div class="field">
      <label>Numéro de CNI <span class="req">*</span></label>
      <input type="text" name="cni" value="<?= e($data['cni']) ?>" class="<?= $inv('cni') ?>" maxlength="40" required style="text-transform:uppercase">
      <?= $fe('cni') ?>
    </div>
    <div class="field">
      <label>Date d'expiration de la CNI</label>
      <input type="date" name="cni_expiration" value="<?= e($data['cni_expiration'] ?? '') ?>" class="<?= $inv('cni_expiration') ?>">
      <small>Facultatif : une alerte s'affiche quand la CNI est expirée ou expire dans les <?= CNI_ALERT_DAYS ?> jours.</small>
      <?= $fe('cni_expiration') ?>
    </div>
    <div class="field">
      <label>Numéro de téléphone <span class="req">*</span></label>
      <input type="tel" name="telephone" value="<?= e($data['telephone']) ?>" placeholder="+237 6XX XX XX XX" class="<?= $inv('telephone') ?>" maxlength="30" required>
      <?= $fe('telephone') ?>
    </div>
    <div class="field">
      <label>Email</label>
      <input type="email" name="email" value="<?= e($data['email']) ?>" class="<?= $inv('email') ?>" maxlength="150">
      <?= $fe('email') ?>
    </div>
    <div class="field">
      <label>Lieu de résidence <span class="req">*</span></label>
      <input type="text" name="residence" value="<?= e($data['residence']) ?>" placeholder="Ville, quartier" class="<?= $inv('residence') ?>" maxlength="150" required>
      <?= $fe('residence') ?>
    </div>

    <?php if (!$isEdit): ?>
    <div class="form-section"><i class="bi bi-file-earmark-pdf"></i> Documents à archiver (PDF, Word, Excel, photos… · 5 Mo max. par fichier)</div>
    <?php foreach (DOC_CATEGORIES as $k => $lbl): ?>
    <div class="field">
      <label><?= e($lbl) ?> <small>(plusieurs fichiers possibles)</small></label>
      <div class="dropzone<?= isset($errors['docs_' . $k]) ? ' invalid' : '' ?>" data-max="<?= MAX_PDF_SIZE ?>" data-accept="docs">
        <input type="file" name="docs_<?= $k ?>[]" accept="<?= DOC_ACCEPT ?>" multiple>
        <i class="bi bi-cloud-arrow-up"></i>
        <div class="dz-name">Cliquez ou glissez un ou plusieurs fichiers ici</div>
        <small><?= e(DOC_FORMATS_LABEL) ?></small>
      </div>
      <?= $fe('docs_' . $k) ?>
    </div>
    <?php endforeach; ?>
    <p class="hint field full" style="margin:0"><i class="bi bi-info-circle"></i> « Autres documents » : toute autre pièce importante liée au client (justificatif de domicile, attestation, garanties, correspondances…). D'autres documents pourront être ajoutés à tout moment depuis la fiche du client.</p>
    <?php endif; ?>

    <div class="form-section"><i class="bi bi-gear"></i> Informations de gestion</div>
    <div class="field">
      <label>Agence <?= !$isEdit && is_super() ? '<span class="req">*</span>' : '' ?></label>
      <?php if (!$isEdit && is_super()): $selAg = (int)($_POST['agence_id'] ?? (scope_agence_id() ?? 0)); ?>
        <select name="agence_id" class="<?= $inv('agence_id') ?>" required>
          <option value="">— Sélectionner l'agence —</option>
          <?php foreach (agences_active() as $a): ?><option value="<?= (int)$a['id'] ?>" <?= $selAg === (int)$a['id'] ? 'selected' : '' ?>><?= e($a['nom']) ?> (<?= e($a['ville']) ?>)</option><?php endforeach; ?>
        </select>
        <?= $fe('agence_id') ?>
      <?php else: ?>
        <input type="text" value="<?= e(agence_name($isEdit ? (int)$client['agence_id'] : (int)current_user()['agence_id'])) ?>" readonly>
        <small><i class="bi bi-lock"></i> <?= $isEdit ? 'Changement d\'agence : utilisez « Transférer » sur la fiche.' : 'Agence de votre compte.' ?></small>
      <?php endif; ?>
    </div>
    <div class="field">
      <label>Date de création du compte</label>
      <input type="text" value="<?= e($isEdit ? fdate($client['date_creation']) : date('d/m/Y')) ?>" readonly>
      <small><i class="bi bi-lock"></i> Renseignée automatiquement, non modifiable.</small>
    </div>
    <div class="field">
      <label>Nom du gestionnaire</label>
      <input type="text" value="<?= e($isEdit ? $client['gestionnaire_nom'] : full_name(current_user())) ?>" readonly>
      <small><i class="bi bi-lock"></i> Renseigné automatiquement, non modifiable.</small>
    </div>
    <?php if ($isEdit): ?>
    <div class="field">
      <label>Statut du compte</label>
      <select name="statut">
        <?php foreach (STATUTS as $k => $l): ?><option value="<?= $k ?>" <?= $data['statut'] === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>Référence</label>
      <input type="text" value="<?= e($client['reference']) ?>" readonly>
    </div>
    <div class="field full">
      <label>Notes internes</label>
      <textarea name="notes" maxlength="2000"><?= e($data['notes']) ?></textarea>
    </div>
    <?php endif; ?>
  </div>
  <div class="form-actions">
    <a href="<?= e(base_url($isEdit ? 'client_view.php?id=' . $client['id'] : 'clients.php')) ?>" class="btn btn-light">Annuler</a>
    <button type="submit" class="btn btn-primary"><i class="bi bi-check2-circle"></i> <?= $isEdit ? 'Enregistrer les modifications' : 'Créer le client' ?></button>
  </div>
</form>
