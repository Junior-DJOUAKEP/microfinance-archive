/* MicroFinance Archive — scripts communs */
(function () {
  'use strict';
  const BASE = (document.querySelector('meta[name="base-url"]')?.content || '/').replace(/\/?$/, '/');
  const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
  window.MFA = { BASE, CSRF, url: p => BASE + p.replace(/^\//, '') };

  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  window.MFA.esc = esc;

  window.MFA.post = async function (path, data) {
    const isForm = data instanceof FormData;
    const res = await fetch(MFA.url(path), {
      method: 'POST',
      headers: Object.assign({ 'X-CSRF-Token': CSRF, 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, isForm ? {} : { 'Content-Type': 'application/json' }),
      body: isForm ? data : JSON.stringify(data || {})
    });
    const json = await res.json().catch(() => ({ ok: false, error: 'Réponse invalide du serveur (' + res.status + ')' }));
    if (!res.ok && json.ok !== false) json.ok = false;
    return json;
  };

  /* Menu mobile */
  document.getElementById('menuToggle')?.addEventListener('click', e => {
    e.stopPropagation();
    if (window.innerWidth <= 860) document.body.classList.toggle('menu-open');
    else {
      const html = document.documentElement;
      const next = html.dataset.layout === 'compact' ? 'sidebar' : 'compact';
      html.dataset.layout = next;
      MFA.post('api/theme.php', { layout: next });
    }
  });
  document.addEventListener('click', e => {
    if (document.body.classList.contains('menu-open') && !e.target.closest('.sidebar')) document.body.classList.remove('menu-open');
  });

  /* Menu utilisateur */
  const um = document.getElementById('userMenu');
  um?.querySelector('.user-btn').addEventListener('click', e => { e.stopPropagation(); um.classList.toggle('open'); });
  document.addEventListener('click', e => { if (um && !um.contains(e.target)) um.classList.remove('open'); });

  /* Mode sombre */
  const mt = document.getElementById('modeToggle');
  const syncModeIcon = () => { if (mt) mt.innerHTML = document.documentElement.dataset.mode === 'dark' ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>'; };
  syncModeIcon();
  mt?.addEventListener('click', () => {
    const html = document.documentElement;
    html.dataset.mode = html.dataset.mode === 'dark' ? 'light' : 'dark';
    syncModeIcon();
    MFA.post('api/theme.php', { mode: html.dataset.mode });
    document.dispatchEvent(new CustomEvent('mfa:theme'));
  });

  /* Alertes auto-masquées */
  document.querySelectorAll('[data-autohide]').forEach(a => setTimeout(() => { a.style.transition = 'opacity .4s'; a.style.opacity = '0'; setTimeout(() => a.remove(), 400); }, 6000));

  /* Recherche rapide */
  const qs = document.getElementById('quickSearch');
  if (qs) {
    const input = qs.querySelector('input');
    const box = qs.querySelector('.search-results');
    let timer = null, ctrl = null, idx = -1;
    const close = () => { box.hidden = true; idx = -1; };
    input.addEventListener('input', () => {
      clearTimeout(timer);
      const q = input.value.trim();
      if (q.length < 2) return close();
      timer = setTimeout(async () => {
        ctrl?.abort(); ctrl = new AbortController();
        try {
          const r = await fetch(MFA.url('api/search.php?q=' + encodeURIComponent(q)), { signal: ctrl.signal, headers: { 'Accept': 'application/json' } });
          const d = await r.json();
          let html = '';
          if (d.clients?.length) {
            html += '<div class="sr-group">Clients</div>' + d.clients.map(c =>
              `<a href="${MFA.url('client_view.php?id=' + c.id)}"><i class="bi bi-person-vcard"></i><div><div>${esc(c.nom)} ${esc(c.prenom || '')}</div><div class="sr-sub">${esc(c.reference || '')} · CNI ${esc(c.cni || '—')} · ${esc(c.telephone || '')}</div></div></a>`).join('');
          }
          if (d.users?.length) {
            html += '<div class="sr-group">Utilisateurs</div>' + d.users.map(u =>
              `<a href="${MFA.url('users.php?q=' + encodeURIComponent(u.username))}"><i class="bi bi-person-badge"></i><div><div>${esc(u.nom)} ${esc(u.prenom || '')}</div><div class="sr-sub">@${esc(u.username)} · ${esc(u.role_label)}</div></div></a>`).join('');
          }
          if (!html) html = '<div class="sr-empty">Aucun résultat pour « ' + esc(q) + ' »</div>';
          else html += `<a href="${MFA.url('search.php?q=' + encodeURIComponent(q))}" class="sr-sub"><i class="bi bi-arrow-right"></i> Voir tous les résultats</a>`;
          box.innerHTML = html; box.hidden = false; idx = -1;
        } catch (e) { /* requête annulée */ }
      }, 220);
    });
    input.addEventListener('keydown', e => {
      const links = [...box.querySelectorAll('a')];
      if (box.hidden || !links.length) return;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        idx = (idx + (e.key === 'ArrowDown' ? 1 : -1) + links.length) % links.length;
        links.forEach((l, i) => l.classList.toggle('focus', i === idx));
      } else if (e.key === 'Enter' && idx >= 0) { e.preventDefault(); links[idx].click(); }
      else if (e.key === 'Escape') close();
    });
    document.addEventListener('click', e => { if (!qs.contains(e.target)) close(); });
    document.addEventListener('keydown', e => {
      if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test(document.activeElement.tagName)) { e.preventDefault(); input.focus(); }
    });
  }

  /* Confirmation (formulaires et liens data-confirm) */
  const modal = document.getElementById('confirmModal');
  window.MFA.confirm = function (text, title, okLabel) {
    return new Promise(resolve => {
      if (!modal) return resolve(window.confirm(text));
      modal.querySelector('[data-text]').textContent = text;
      modal.querySelector('[data-title]').textContent = title || 'Confirmation';
      modal.querySelector('[data-ok]').textContent = okLabel || 'Confirmer';
      modal.hidden = false;
      const done = v => { modal.hidden = true; ok.removeEventListener('click', y); cancel.removeEventListener('click', n); resolve(v); };
      const ok = modal.querySelector('[data-ok]'), cancel = modal.querySelector('[data-cancel]');
      const y = () => done(true), n = () => done(false);
      ok.addEventListener('click', y); cancel.addEventListener('click', n);
    });
  };
  document.addEventListener('submit', async e => {
    const f = e.target;
    if (f.dataset.confirm && !f.dataset.confirmed) {
      e.preventDefault();
      if (await MFA.confirm(f.dataset.confirm, f.dataset.confirmTitle, f.dataset.confirmOk)) {
        f.dataset.confirmed = '1';
        const btn = e.submitter;
        if (btn && btn.name) { const h = document.createElement('input'); h.type = 'hidden'; h.name = btn.name; h.value = btn.value; f.appendChild(h); }
        f.submit();
      }
    }
  });

  /* Zones de dépôt de fichiers */
  document.querySelectorAll('.dropzone').forEach(dz => {
    const input = dz.querySelector('input[type=file]');
    const name = dz.querySelector('.dz-name');
    const max = parseInt(dz.dataset.max || '0', 10);
    const initial = name ? name.innerHTML : '';
    ['dragenter', 'dragover'].forEach(ev => dz.addEventListener(ev, () => dz.classList.add('drag')));
    ['dragleave', 'drop'].forEach(ev => dz.addEventListener(ev, () => dz.classList.remove('drag')));
    const DOC_RE = /\.(pdf|docx?|odt|rtf|txt|xlsx?|ods|csv|pptx?|jpe?g|png|webp|gif|bmp)$/i;
    // Réduit une photo trop lourde (téléphone) pour respecter la limite de taille
    const shrinkImage = (file, maxBytes) => new Promise(resolve => {
      const img = new Image();
      const url = URL.createObjectURL(file);
      img.onload = () => {
        let w = img.naturalWidth, h = img.naturalHeight;
        const scale = Math.min(1, 2400 / Math.max(w, h));
        w = Math.round(w * scale); h = Math.round(h * scale);
        const c = document.createElement('canvas'); c.width = w; c.height = h;
        c.getContext('2d').drawImage(img, 0, 0, w, h);
        URL.revokeObjectURL(url);
        const tryQ = q => c.toBlob(b => {
          if (b && (b.size <= maxBytes || q <= 0.45)) resolve(b.size <= maxBytes ? new File([b], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : null);
          else tryQ(q - 0.1);
        }, 'image/jpeg', q);
        tryQ(0.85);
      };
      img.onerror = () => { URL.revokeObjectURL(url); resolve(null); };
      img.src = url;
    });
    input.addEventListener('change', async () => {
      let files = [...input.files];
      dz.classList.remove('has-file');
      if (!files.length) { if (name) name.innerHTML = initial; return; }
      const reset = (msg, title) => { MFA.confirm(msg, title, 'OK'); input.value = ''; if (name) name.innerHTML = initial; };
      const accept = dz.dataset.accept;
      const bad = files.find(f => (accept === 'pdf' && !/\.pdf$/i.test(f.name)) || (accept === 'docs' && !DOC_RE.test(f.name)));
      if (bad) return reset('« ' + bad.name + ' » : format non accepté. ' + (accept === 'docs' ? 'Formats autorisés : PDF, Word, Excel, PowerPoint, OpenOffice, texte (TXT, CSV, RTF) ou photo (JPG, PNG, WEBP, GIF, BMP).' : 'Seuls les fichiers PDF sont acceptés.'), 'Format invalide');
      // Photos trop lourdes : compression automatique
      let shrunk = 0;
      if (accept === 'docs' && max && files.some(f => f.size > max && /^image\/(jpeg|png|webp)$/.test(f.type)) && window.DataTransfer) {
        if (name) name.textContent = 'Optimisation des photos…';
        const out = [];
        for (const f of files) {
          if (f.size > max && /^image\/(jpeg|png|webp)$/.test(f.type)) { const r = await shrinkImage(f, max); if (r) { out.push(r); shrunk++; continue; } }
          out.push(f);
        }
        const dt = new DataTransfer(); out.forEach(f => dt.items.add(f)); input.files = dt.files; files = out;
      }
      const big = files.find(f => max && f.size > max);
      if (big) return reset('Le fichier « ' + big.name + ' » dépasse la taille maximale autorisée (' + Math.round(max / 1048576) + ' Mo par fichier).', 'Fichier trop volumineux');
      const total = files.reduce((a, f) => a + f.size, 0);
      if (files.length > 20) return reset('20 fichiers maximum par envoi. Envoyez le reste en plusieurs fois.', 'Trop de fichiers');
      if (total > 60 * 1048576) return reset('Envoi trop volumineux (' + (total / 1048576).toFixed(1) + ' Mo). Limitez chaque envoi à 60 Mo.', 'Envoi trop volumineux');
      dz.classList.add('has-file');
      if (name) name.textContent = (files.length === 1 ? files[0].name + ' (' + (files[0].size / 1048576).toFixed(2) + ' Mo)' : files.length + ' fichiers sélectionnés (' + (total / 1048576).toFixed(2) + ' Mo)') + (shrunk ? ' — ' + shrunk + ' photo(s) optimisée(s)' : '');
    });
  });

  /* Afficher / masquer mot de passe */
  document.querySelectorAll('[data-toggle-pwd]').forEach(b => b.addEventListener('click', () => {
    const i = document.getElementById(b.dataset.togglePwd);
    i.type = i.type === 'password' ? 'text' : 'password';
    b.innerHTML = i.type === 'password' ? '<i class="bi bi-eye"></i>' : '<i class="bi bi-eye-slash"></i>';
  }));

  /* Copie dans le presse-papiers */
  document.querySelectorAll('[data-copy]').forEach(b => b.addEventListener('click', () => {
    navigator.clipboard?.writeText(document.querySelector(b.dataset.copy).textContent.trim());
    b.innerHTML = '<i class="bi bi-check2"></i> Copié';
  }));
})();
