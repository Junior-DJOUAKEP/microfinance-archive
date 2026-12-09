/* Import : lecture Excel/CSV/ODS (SheetJS) et PDF (pdf.js), correspondance des colonnes, envoi par lots */
(function () {
  'use strict';
  const $ = id => document.getElementById(id);
  const esc = MFA.esc;
  const state = { file: null, type: '', sheets: {}, sheet: null, aoa: [], headerIdx: 0 };

  const norm = s => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, ' ').trim();

  const PATTERNS = {
    nom_complet: ['nom complet', 'noms et prenoms', 'nom et prenom', 'nom et prenoms', 'noms et prenom', 'nom prenom', 'noms prenoms', 'full name', 'nom du client', 'client', 'clients', 'intitule', 'noms'],
    prenom: ['prenom', 'prenoms', 'first name', 'firstname', 'given name'],
    nom: ['nom', 'name', 'last name', 'lastname', 'surname', 'nom de famille'],
    sexe: ['sexe', 'genre', 'sex', 'gender', 'civilite'],
    date_naissance: ['date de naissance', 'date naissance', 'ne le', 'nee le', 'date nais', 'dob', 'birth date', 'date of birth', 'naissance'],
    lieu_naissance: ['lieu de naissance', 'lieu naissance', 'ne a', 'nee a', 'place of birth', 'birth place', 'lieu nais'],
    nationalite: ['nationalite', 'nationality', 'pays'],
    langue: ['langue', 'language', 'lang'],
    cni: ['cni', 'n cni', 'no cni', 'num cni', 'numero cni', 'numero de cni', 'piece', 'numero piece', 'n piece', 'piece d identite', 'carte d identite', 'id', 'passport', 'identite'],
    telephone: ['telephone', 'tel', 'phone', 'mobile', 'contact', 'portable', 'gsm', 'cellulaire', 'numero de telephone', 'n telephone'],
    email: ['email', 'e mail', 'mail', 'courriel', 'adresse email'],
    residence: ['residence', 'lieu de residence', 'adresse', 'address', 'domicile', 'quartier', 'ville', 'localite'],
    situation_matrimoniale: ['situation matrimoniale', 'situation familiale', 'situation', 'etat civil', 'marital status', 'marital'],
    statut: ['statut', 'statut du compte', 'etat du compte', 'etat', 'status'],
    date_creation: ['date de creation', 'date creation', 'date ouverture', 'date d ouverture', 'ouverture', 'date adhesion', 'date d adhesion', 'date enregistrement', 'date de creation du compte', 'created'],
    gestionnaire: ['gestionnaire', 'nom du gestionnaire', 'agent', 'conseiller', 'charge de clientele', 'charge', 'manager', 'officer', 'cree par']
  };

  function guessMapping(headers) {
    const cands = [];
    headers.forEach((h, col) => {
      const n = norm(h);
      if (!n) return;
      for (const [field, pats] of Object.entries(PATTERNS)) {
        for (const p of pats) {
          let s = 0;
          if (n === p) s = 3;
          else if (n.startsWith(p + ' ')) s = 2;
          else if ((' ' + n + ' ').includes(' ' + p + ' ')) s = 1;
          if (s) cands.push({ field, col, s, len: p.length });
        }
      }
    });
    cands.sort((a, b) => b.s - a.s || b.len - a.len);
    const map = {}, used = new Set();
    for (const c of cands) {
      if (map[c.field] !== undefined || used.has(c.col)) continue;
      map[c.field] = c.col; used.add(c.col);
    }
    return map;
  }

  /* ---------- Lecture des fichiers ---------- */
  async function readSheet(file) {
    const buf = await file.arrayBuffer();
    const wb = XLSX.read(buf, { type: 'array', cellDates: true, dense: false });
    state.sheets = {};
    wb.SheetNames.forEach(n => {
      state.sheets[n] = XLSX.utils.sheet_to_json(wb.Sheets[n], { header: 1, raw: false, dateNF: 'yyyy-mm-dd', defval: '', blankrows: false });
    });
    return wb.SheetNames;
  }

  async function readPdf(file) {
    pdfjsLib.GlobalWorkerOptions.workerSrc = window.PDFJS_WORKER;
    const pdf = await pdfjsLib.getDocument({ data: await file.arrayBuffer() }).promise;
    let rows = [];
    for (let p = 1; p <= pdf.numPages; p++) {
      $('parseStatus').innerHTML = '<i class="bi bi-hourglass-split"></i> Lecture du PDF : page ' + p + ' / ' + pdf.numPages + '…';
      const content = await (await pdf.getPage(p)).getTextContent();
      const lines = [];
      content.items.filter(i => i.str && i.str.trim()).forEach(i => {
        const x = i.transform[4], y = i.transform[5];
        let line = lines.find(l => Math.abs(l.y - y) < 3.5);
        if (!line) { line = { y, items: [] }; lines.push(line); }
        line.items.push({ x, w: i.width || 0, s: i.str });
      });
      lines.sort((a, b) => b.y - a.y);
      lines.forEach(l => {
        l.items.sort((a, b) => a.x - b.x);
        const cells = [];
        l.items.forEach(it => {
          const last = cells[cells.length - 1];
          if (last && it.x - (last.x + last.w) < 5) { last.s += (it.x - (last.x + last.w) > 1 ? ' ' : '') + it.s; last.w = it.x + it.w - last.x; }
          else cells.push({ x: it.x, w: it.w, s: it.s });
        });
        rows.push(cells);
      });
    }
    if (!rows.length) throw new Error('Aucun texte détecté : ce PDF est probablement scanné (image). Utilisez un fichier Excel/CSV ou un PDF texte.');
    // En-tête = ligne avec le plus de cellules parmi les 15 premières
    let hIdx = 0;
    rows.slice(0, 15).forEach((r, i) => { if (r.length > rows[hIdx].length) hIdx = i; });
    const anchors = rows[hIdx].map(c => c.x);
    const headerKey = rows[hIdx].map(c => c.s.trim()).join('|');
    const aoa = [];
    rows.slice(hIdx).forEach((r, i) => {
      if (i > 0 && r.map(c => c.s.trim()).join('|') === headerKey) return; // en-tête répété sur chaque page
      const out = new Array(anchors.length).fill('');
      r.forEach(c => {
        let best = 0, dist = Infinity;
        anchors.forEach((a, k) => { const d = Math.abs(a - c.x); if (d < dist) { dist = d; best = k; } });
        out[best] = (out[best] ? out[best] + ' ' : '') + c.s.trim();
      });
      if (out.filter(Boolean).length) aoa.push(out);
    });
    state.sheets = { PDF: aoa };
    return ['PDF'];
  }

  $('importFile').addEventListener('change', async e => {
    const f = e.target.files[0];
    if (!f) return;
    state.file = f;
    state.type = (f.name.split('.').pop() || '').toLowerCase();
    $('parseStatus').innerHTML = '<i class="bi bi-hourglass-split"></i> Analyse du fichier…';
    ['step2', 'step3', 'step4'].forEach(s => $(s).hidden = true);
    try {
      let names;
      if (state.type === 'pdf') names = await readPdf(f);
      else if (['csv', 'txt'].includes(state.type)) {
        let text = await f.text();
        const first = text.split(/\r?\n/)[0] || '';
        const sep = [';', '\t', ',', '|'].sort((a, b) => first.split(b).length - first.split(a).length)[0];
        const wb = XLSX.read(text, { type: 'string', FS: sep, raw: true });
        state.sheets = { CSV: XLSX.utils.sheet_to_json(wb.Sheets[wb.SheetNames[0]], { header: 1, raw: true, defval: '', blankrows: false }) };
        names = ['CSV'];
      } else names = await readSheet(f);

      $('sheetSel').innerHTML = names.map(n => `<option>${esc(n)}</option>`).join('');
      $('sheetWrap').hidden = names.length < 2;
      selectSheet(names[0]);
      $('parseStatus').innerHTML = '<span style="color:var(--success)"><i class="bi bi-check2-circle"></i> Fichier analysé : ' + esc(f.name) + '</span>';
    } catch (err) {
      $('parseStatus').innerHTML = '<span style="color:var(--danger)"><i class="bi bi-x-circle"></i> ' + esc(err.message || err) + '</span>';
    }
  });

  function selectSheet(name) {
    state.sheet = name;
    state.aoa = (state.sheets[name] || []).map(r => r.map(c => (c instanceof Date ? c.toISOString().slice(0, 10) : String(c ?? '')).trim()));
    // Ligne d'en-tête : première ligne avec au moins 2 cellules renseignées
    let h = state.aoa.findIndex(r => r.filter(Boolean).length >= 2);
    state.headerIdx = Math.max(0, h);
    $('headerRow').value = state.headerIdx + 1;
    buildMapping();
  }
  $('sheetSel').addEventListener('change', e => selectSheet(e.target.value));
  $('headerRow').addEventListener('change', e => { state.headerIdx = Math.max(0, (parseInt(e.target.value, 10) || 1) - 1); buildMapping(); });

  function headers() {
    const h = state.aoa[state.headerIdx] || [];
    const width = Math.max(h.length, ...state.aoa.slice(state.headerIdx, state.headerIdx + 50).map(r => r.length));
    return Array.from({ length: width }, (_, i) => h[i] || 'Colonne ' + (i + 1));
  }

  function buildMapping() {
    const hs = headers();
    const guess = guessMapping(hs);
    document.querySelectorAll('#mapping select').forEach(sel => {
      const f = sel.dataset.field;
      sel.innerHTML = '<option value="">— Ignorer —</option>' + hs.map((h, i) => `<option value="${i}">${esc(h)}</option>`).join('');
      sel.value = guess[f] !== undefined ? String(guess[f]) : '';
      sel.onchange = preview;
    });
    $('step2').hidden = false;
    $('step3').hidden = false;
    preview();
  }

  function mapping() {
    const m = {};
    document.querySelectorAll('#mapping select').forEach(s => { if (s.value !== '') m[s.dataset.field] = parseInt(s.value, 10); });
    return m;
  }

  function dataRows() {
    const m = mapping();
    const out = [];
    state.aoa.slice(state.headerIdx + 1).forEach((r, i) => {
      if (!r.some(c => String(c).trim())) return;
      const d = {};
      for (const [f, col] of Object.entries(m)) d[f] = r[col] ?? '';
      out.push({ line: state.headerIdx + i + 2, data: d });
    });
    return out;
  }

  function preview() {
    const m = mapping();
    const rows = dataRows();
    const fields = Object.keys(m);
    const labels = {};
    document.querySelectorAll('#mapping select').forEach(s => labels[s.dataset.field] = s.closest('.field').querySelector('label').textContent.replace('*', '').trim());
    $('rowCount').textContent = rows.length + ' ligne(s) de données';
    const hasName = m.nom !== undefined || m.nom_complet !== undefined;
    $('btnImport').disabled = !hasName || !rows.length;
    if (!fields.length) { $('preview').innerHTML = '<tbody><tr><td class="empty">Aucune colonne associée.</td></tr></tbody>'; return; }
    $('preview').innerHTML = '<thead><tr><th>Ligne</th>' + fields.map(f => `<th>${esc(labels[f])}</th>`).join('') + '</tr></thead><tbody>' +
      rows.slice(0, 10).map(r => {
        const missing = !(r.data.nom || r.data.nom_complet);
        return `<tr${missing ? ' style="background:color-mix(in srgb,var(--danger) 8%,transparent)"' : ''}><td>${r.line}${missing ? ' <i class="bi bi-exclamation-triangle" style="color:var(--danger)" title="Nom manquant"></i>' : ''}</td>` + fields.map(f => `<td class="small">${esc(r.data[f])}</td>`).join('') + '</tr>';
      }).join('') + '</tbody>';
    if (!hasName) $('preview').insertAdjacentHTML('beforeend', '<caption style="caption-side:top;color:var(--danger);padding:6px">Associez la colonne « Nom » ou « Nom complet » pour continuer.</caption>');
  }

  $('btnReset').addEventListener('click', () => { $('importFile').value = ''; $('importFile').dispatchEvent(new Event('change')); ['step2', 'step3', 'step4'].forEach(s => $(s).hidden = true); $('parseStatus').innerHTML = ''; window.scrollTo({ top: 0, behavior: 'smooth' }); });

  $('btnImport').addEventListener('click', async () => {
    const rows = dataRows();
    if (!rows.length) return;
    const agSel = $('optAgence');
    if (agSel && !agSel.value) { await MFA.confirm("Choisissez l'agence de destination des clients importés.", 'Agence requise', 'OK'); agSel.focus(); return; }
    if (!(await MFA.confirm('Importer ' + rows.length + ' ligne(s) depuis « ' + state.file.name + ' »' + (agSel ? ' vers ' + agSel.options[agSel.selectedIndex].text : '') + ' ?', 'Confirmer l\'import', 'Importer'))) return;
    $('btnImport').disabled = true;
    $('step4').hidden = false;
    $('step4').scrollIntoView({ behavior: 'smooth' });
    const options = { duplicates: $('optDup').value, default_gestionnaire: $('optGest').value, default_date: $('optDate').value };
    const tot = { inserted: 0, updated: 0, skipped: 0, errors: 0, messages: [] };
    try {
      const start = await MFA.post('api/import.php', { action: 'start', filename: state.file.name, type: state.type, total: rows.length, agence_id: agSel ? agSel.value : null });
      if (!start.ok) throw new Error(start.error);
      const size = 200;
      for (let i = 0; i < rows.length; i += size) {
        const r = await MFA.post('api/import.php', { action: 'batch', import_id: start.import_id, options, rows: rows.slice(i, i + size) });
        if (!r.ok) throw new Error(r.error || 'Erreur pendant l\'import');
        ['inserted', 'updated', 'skipped', 'errors'].forEach(k => tot[k] += r[k]);
        tot.messages.push(...r.messages);
        const done = Math.min(rows.length, i + size);
        $('progBar').style.width = Math.round(done / rows.length * 100) + '%';
        $('progText').textContent = done + ' / ' + rows.length + ' ligne(s) traitée(s)…';
      }
      await MFA.post('api/import.php', { action: 'finish', import_id: start.import_id });
      $('progText').textContent = 'Import terminé.';
      $('importResult').innerHTML = `
        <div class="grid grid-4" style="margin-top:12px">
          <div class="kpi"><span class="kpi-icon green"><i class="bi bi-person-plus"></i></span><div><div class="kpi-val">${tot.inserted}</div><div class="kpi-lbl">Ajoutés</div></div></div>
          <div class="kpi"><span class="kpi-icon sky"><i class="bi bi-arrow-repeat"></i></span><div><div class="kpi-val">${tot.updated}</div><div class="kpi-lbl">Mis à jour</div></div></div>
          <div class="kpi"><span class="kpi-icon orange"><i class="bi bi-skip-forward"></i></span><div><div class="kpi-val">${tot.skipped}</div><div class="kpi-lbl">Ignorés (doublons)</div></div></div>
          <div class="kpi"><span class="kpi-icon red"><i class="bi bi-x-octagon"></i></span><div><div class="kpi-val">${tot.errors}</div><div class="kpi-lbl">Erreurs</div></div></div>
        </div>
        ${tot.messages.length ? '<div class="alert alert-warning" style="margin-top:14px;display:block"><strong>Détail des erreurs :</strong><br>' + tot.messages.map(esc).join('<br>') + '</div>' : ''}
        <div class="form-actions"><a class="btn btn-light" href="${MFA.url('import.php')}">Nouvel import</a><a class="btn btn-primary" href="${MFA.url('clients.php')}"><i class="bi bi-people"></i> Voir les clients</a></div>`;
    } catch (err) {
      $('progText').innerHTML = '<span style="color:var(--danger)"><i class="bi bi-x-circle"></i> ' + esc(err.message) + '</span>';
      $('btnImport').disabled = false;
    }
  });
})();
