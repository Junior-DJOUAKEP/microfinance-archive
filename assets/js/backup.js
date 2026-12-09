/* Maintenance > Sauvegardes : planification avec calendrier et explorateur de dossiers */
(function () {
  'use strict';
  const form = document.getElementById('bkForm');
  if (!form) return;
  const $ = id => document.getElementById(id);
  const esc = MFA.esc;
  const datesInput = $('bkDates');
  const now = new Date();
  let view = { year: now.getFullYear(), month: now.getMonth() + 1 };
  let timer = null;

  const mode = () => form.querySelector('input[name=backup_mode]:checked')?.value || 'daily';
  const selectedDates = () => new Set(datesInput.value.split(',').filter(Boolean));

  /* Affiche uniquement les options du mode choisi */
  function syncModes() {
    const m = mode();
    form.querySelectorAll('.bk-opt').forEach(el => { el.hidden = !el.dataset.modes.split(' ').includes(m); });
    $('bkTimeLbl').textContent = m === 'interval' ? 'Première sauvegarde à' : 'Heure';
    form.querySelector('.bk-cal').classList.toggle('picking', m === 'dates');
  }

  function payload() {
    const fd = new FormData(form);
    const o = {};
    for (const [k, v] of fd.entries()) if (!k.endsWith('[]')) o[k] = v;
    o.backup_weekdays = fd.getAll('backup_weekdays[]').join(',');
    o.year = view.year; o.month = view.month;
    return o;
  }

  /* Calendrier + prochaines échéances (calculés par le serveur : même logique que l'exécution) */
  async function refresh() {
    const d = await MFA.post('api/backup_preview.php', payload());
    if (!d.ok) return;
    $('bkCalTitle').textContent = d.title;
    $('bkLabel').textContent = d.label;
    $('bkNext').innerHTML = d.next.length ? d.next.map(n => `<li>${esc(n)}</li>`).join('') : '<li class="muted">Aucune sauvegarde prévue</li>';
    const sel = new Set(d.dates);
    let html = ['Lu', 'Ma', 'Me', 'Je', 'Ve', 'Sa', 'Di'].map(j => `<div class="bk-dow">${j}</div>`).join('');
    for (let i = 0; i < d.offset; i++) html += '<div></div>';
    for (let day = 1; day <= d.count; day++) {
      const iso = `${d.year}-${String(d.month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
      const times = d.days[day] || [];
      const cls = ['bk-day', times.length ? 'planned' : '', iso === d.today ? 'today' : '', iso < d.today ? 'past' : '', sel.has(iso) ? 'selected' : ''].join(' ');
      const tip = times.length ? `Sauvegarde à ${times.slice(0, 6).join(', ')}${times.length > 6 ? '…' : ''}` : '';
      html += `<button type="button" class="${cls}" data-date="${iso}" title="${esc(tip)}"><span>${day}</span>${times.length ? `<small>${times.length > 1 ? times.length + '×' : times[0]}</small>` : ''}</button>`;
    }
    $('bkCal').innerHTML = html;
  }
  const schedule = () => { clearTimeout(timer); timer = setTimeout(refresh, 200); };

  form.addEventListener('change', e => { if (e.target.name === 'backup_mode') syncModes(); schedule(); });
  form.addEventListener('input', e => { if (e.target.type === 'time' || e.target.type === 'date') schedule(); });
  form.querySelectorAll('[data-cal]').forEach(b => b.addEventListener('click', () => {
    view.month += parseInt(b.dataset.cal, 10);
    if (view.month < 1) { view.month = 12; view.year--; } else if (view.month > 12) { view.month = 1; view.year++; }
    refresh();
  }));
  // Mode « dates choisies » : clic sur un jour = ajout / retrait
  $('bkCal').addEventListener('click', e => {
    const b = e.target.closest('.bk-day');
    if (!b || mode() !== 'dates' || b.classList.contains('past')) return;
    const set = selectedDates();
    set.has(b.dataset.date) ? set.delete(b.dataset.date) : set.add(b.dataset.date);
    datesInput.value = [...set].sort().join(',');
    refresh();
  });
  syncModes();
  refresh();

  /* ---------------- Explorateur de dossiers ---------------- */
  const modal = $('dirModal');
  const copy = $('bkCopy');
  let current = '';

  async function testCopy() {
    const p = copy.value.trim();
    if (!p) { $('bkCopyState').innerHTML = '<span class="muted">Aucune copie : les sauvegardes restent dans le dossier protégé du serveur.</span>'; return; }
    const r = await MFA.post('api/browse_dirs.php', { action: 'test', path: p });
    $('bkCopyState').innerHTML = r.writable
      ? '<span style="color:var(--success)"><i class="bi bi-check-circle"></i> Dossier accessible en écriture.</span>'
      : `<span style="color:var(--danger)"><i class="bi bi-x-circle"></i> ${r.exists ? "Le serveur n'a pas le droit d'écrire dans ce dossier." : 'Dossier introuvable.'} Choisissez-en un autre avec « Parcourir ».</span>`;
  }

  async function open(path) {
    $('dirState').textContent = 'Chargement…';
    const r = await fetch(MFA.url('api/browse_dirs.php?path=' + encodeURIComponent(path)), { headers: { 'Accept': 'application/json' } }).then(x => x.json()).catch(() => ({ ok: false, error: 'Erreur réseau' }));
    $('dirDrives').innerHTML = (r.drives || []).map(d => `<button type="button" class="btn btn-light btn-sm" data-path="${esc(d.path)}"><i class="bi bi-device-hdd"></i> ${esc(d.name)}</button>`).join('');
    if (!r.ok && path) { await open(''); $('dirState').innerHTML = `<span style="color:var(--warning)">${esc(r.error)} — choisissez un autre emplacement.</span>`; return; }
    if (!r.ok) { $('dirState').innerHTML = `<span style="color:var(--danger)">${esc(r.error)}</span>`; return; }
    current = r.path;
    $('dirPath').textContent = r.root ? 'Ordinateur' : r.path;
    $('dirUp').disabled = r.root;
    $('dirUp').dataset.path = r.parent || '';
    $('dirList').innerHTML = r.dirs.length
      ? r.dirs.map(d => `<button type="button" class="dir-item" data-path="${esc(d.path)}"><i class="bi ${r.root ? 'bi-device-hdd' : 'bi-folder-fill'}"></i> ${esc(d.name)}</button>`).join('')
      : '<div class="empty" style="padding:20px">Aucun sous-dossier</div>';
    $('dirChoose').disabled = r.root || !r.writable;
    $('dirNewBtn').disabled = r.root;
    $('dirState').innerHTML = r.root ? '<span class="muted">Choisissez un lecteur.</span>'
      : r.writable ? '<span style="color:var(--success)"><i class="bi bi-check-circle"></i> Les sauvegardes pourront être copiées ici.</span>'
      : '<span style="color:var(--danger)"><i class="bi bi-x-circle"></i> Écriture impossible dans ce dossier (lecteur protégé, CD/DVD ou droits insuffisants).</span>';
  }

  $('bkBrowse').addEventListener('click', () => { modal.hidden = false; $('dirNew').hidden = true; open(copy.value.trim()); });
  $('bkClear').addEventListener('click', () => { copy.value = ''; testCopy(); });
  copy.addEventListener('change', testCopy);
  modal.querySelectorAll('[data-dir-close]').forEach(b => b.addEventListener('click', () => { modal.hidden = true; }));
  modal.addEventListener('click', e => {
    const b = e.target.closest('[data-path]');
    if (b) open(b.dataset.path);
  });
  $('dirUp').addEventListener('click', e => { e.stopPropagation(); open($('dirUp').dataset.path || ''); });
  $('dirChoose').addEventListener('click', () => { copy.value = current; modal.hidden = true; testCopy(); });
  $('dirNewBtn').addEventListener('click', () => { $('dirNew').hidden = false; $('dirNewName').focus(); });
  $('dirNewOk').addEventListener('click', async () => {
    const r = await MFA.post('api/browse_dirs.php', { action: 'mkdir', path: current, name: $('dirNewName').value.trim() });
    if (!r.ok && path) { await open(''); $('dirState').innerHTML = `<span style="color:var(--warning)">${esc(r.error)} — choisissez un autre emplacement.</span>`; return; }
    if (!r.ok) { $('dirState').innerHTML = `<span style="color:var(--danger)">${esc(r.error)}</span>`; return; }
    $('dirNew').hidden = true; $('dirNewName').value = '';
    open(r.path);
  });
  $('dirNewName').addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); $('dirNewOk').click(); } });
  testCopy();
})();
