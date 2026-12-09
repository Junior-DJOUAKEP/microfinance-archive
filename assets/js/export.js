/* Exports PDF / Excel / Image (générés dans le navigateur), CSV via le serveur */
(function () {
  'use strict';
  const form = document.getElementById('exportForm');
  if (!form) return;
  const status = document.getElementById('exportStatus');
  const say = (html) => { status.innerHTML = html; };
  const pdfTxt = s => String(s ?? '').replace(/[—–]/g, '-').replace(/[’‘]/g, "'").replace(/[“”]/g, '"');

  form.querySelectorAll('[data-cols]').forEach(b => b.addEventListener('click', () => {
    form.querySelectorAll('input[name="cols[]"]').forEach(c => { c.checked = b.dataset.cols === 'all' || c.dataset.default === '1'; });
  }));

  function params(format) {
    const fd = new FormData(form);
    const p = new URLSearchParams();
    p.set('format', format);
    p.set('year', fd.get('year') || 'all');
    if (fd.get('agence')) p.set('agence', fd.get('agence'));
    if (fd.get('statut')) p.set('statut', fd.get('statut'));
    fd.getAll('cols[]').forEach(c => p.append('cols[]', c));
    return p;
  }

  function logoDataUrl() {
    const img = document.getElementById('exportLogo');
    return new Promise(resolve => {
      const draw = () => {
        try {
          const c = document.createElement('canvas');
          c.width = img.naturalWidth; c.height = img.naturalHeight;
          c.getContext('2d').drawImage(img, 0, 0);
          resolve({ url: c.toDataURL('image/png'), ratio: img.naturalWidth / img.naturalHeight });
        } catch (e) { resolve(null); }
      };
      img.complete && img.naturalWidth ? draw() : (img.onload = draw, img.onerror = () => resolve(null));
    });
  }

  const fileBase = d => 'MFA_clients_' + (d.slug || (d.year === 'all' ? 'tous' : d.year)) + '_' + new Date().toISOString().slice(0, 10);

  async function fetchData(format) {
    const r = await fetch(MFA.url('api/export_data.php?' + params(format)), { headers: { 'Accept': 'application/json' } });
    if (!r.ok) throw new Error('Erreur serveur (' + r.status + ')');
    return r.json();
  }

  /* ---------- PDF ---------- */
  async function exportPdf(d) {
    const { jsPDF } = window.jspdf;
    const doc = new jsPDF({ orientation: d.headers.length > 6 ? 'landscape' : 'portrait', unit: 'mm', format: 'a4' });
    const logo = await logoDataUrl();
    const W = doc.internal.pageSize.getWidth(), H = doc.internal.pageSize.getHeight();
    const primary = [29, 78, 216];

    const header = () => {
      if (logo) doc.addImage(logo.url, 'PNG', 12, 8, 16 * logo.ratio, 16, 'mfalogo', 'FAST');
      doc.setFont('helvetica', 'bold'); doc.setFontSize(16); doc.setTextColor(...primary);
      doc.text(d.app, 12 + (logo ? 16 * logo.ratio + 4 : 0), 15);
      doc.setFont('helvetica', 'normal'); doc.setFontSize(9); doc.setTextColor(100);
      doc.text(pdfTxt(d.agency), 12 + (logo ? 16 * logo.ratio + 4 : 0), 20.5);
      doc.setFontSize(8.5);
      doc.text(pdfTxt('Généré le ' + d.generated + ' par ' + d.by), W - 12, 15, { align: 'right' });
      doc.text(d.rows.length + ' client(s)', W - 12, 20.5, { align: 'right' });
      doc.setDrawColor(...primary); doc.setLineWidth(0.6); doc.line(12, 27, W - 12, 27);
      doc.setFont('helvetica', 'bold'); doc.setFontSize(12.5); doc.setTextColor(20);
      doc.text(pdfTxt(d.title), W / 2, 34, { align: 'center' });
    };

    doc.autoTable({
      head: [d.headers.map(pdfTxt)],
      body: d.rows.length ? d.rows.map(r => r.map(pdfTxt)) : [[{ content: 'Aucun client pour cette sélection.', colSpan: d.headers.length, styles: { halign: 'center' } }]],
      startY: 39,
      margin: { top: 39, left: 12, right: 12, bottom: 16 },
      styles: { fontSize: d.headers.length > 12 ? 6.5 : 7.8, cellPadding: 1.8, overflow: 'linebreak' },
      headStyles: { fillColor: primary, textColor: 255, fontStyle: 'bold' },
      alternateRowStyles: { fillColor: [243, 246, 251] },
      didDrawPage: () => {
        header();
        doc.setFontSize(8); doc.setTextColor(130); doc.setFont('helvetica', 'normal');
        doc.text(pdfTxt(d.copyright), 12, H - 7);
        doc.text('Page ' + doc.internal.getCurrentPageInfo().pageNumber + ' / {total}', W - 12, H - 7, { align: 'right' });
      }
    });
    if (typeof doc.putTotalPages === 'function') doc.putTotalPages('{total}');
    doc.save(fileBase(d) + '.pdf');
  }

  /* ---------- Excel ---------- */
  function exportXlsx(d) {
    const ws = XLSX.utils.aoa_to_sheet([d.headers, ...d.rows]);
    ws['!cols'] = d.headers.map((h, i) => ({ wch: Math.min(40, Math.max(h.length, ...d.rows.slice(0, 300).map(r => String(r[i] || '').length)) + 2) }));
    ws['!autofilter'] = { ref: XLSX.utils.encode_range({ s: { r: 0, c: 0 }, e: { r: d.rows.length, c: d.headers.length - 1 } }) };
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, ws, d.multi ? 'Toutes les agences' : 'Clients');
    // Export multi-agences : un onglet supplémentaire par agence
    const agCol = d.cols.indexOf('agence');
    if (d.multi && agCol >= 0) {
      const groups = {};
      d.rows.forEach(r => (groups[r[agCol]] = groups[r[agCol]] || []).push(r));
      const used = new Set(['Toutes les agences']);
      Object.keys(groups).sort().forEach(name => {
        let sheet = name.replace(/[\\\/?*\[\]:]/g, ' ').slice(0, 31).trim() || 'Agence';
        while (used.has(sheet)) sheet = sheet.slice(0, 28) + '_' + used.size;
        used.add(sheet);
        const s2 = XLSX.utils.aoa_to_sheet([d.headers, ...groups[name]]);
        s2['!cols'] = ws['!cols'];
        XLSX.utils.book_append_sheet(wb, s2, sheet);
      });
    }
    XLSX.writeFile(wb, fileBase(d) + '.xlsx');
  }

  /* ---------- Image PNG ---------- */
  async function exportPng(d) {
    const per = 40, pages = Math.max(1, Math.ceil(d.rows.length / per));
    const logo = document.getElementById('exportLogo').src;
    const esc = MFA.esc;
    for (let p = 0; p < pages; p++) {
      say('<i class="bi bi-hourglass-split"></i> Génération de l\'image ' + (p + 1) + ' / ' + pages + '…');
      const chunk = d.rows.slice(p * per, (p + 1) * per);
      const box = document.createElement('div');
      box.style.cssText = 'position:fixed;left:-10000px;top:0;width:' + Math.max(900, d.headers.length * 120) + 'px;background:#fff;color:#0f172a;padding:28px;font-family:Segoe UI,Arial,sans-serif;';
      box.innerHTML = `
        <div style="display:flex;align-items:center;gap:14px;border-bottom:3px solid #1d4ed8;padding-bottom:12px">
          <img src="${logo}" style="height:58px">
          <div style="flex:1"><div style="font-size:24px;font-weight:800;color:#1d4ed8">${esc(d.app)}</div><div style="color:#64748b;font-size:13px">${esc(d.agency)}</div></div>
          <div style="text-align:right;color:#64748b;font-size:12px">Généré le ${esc(d.generated)}<br>par ${esc(d.by)}${pages > 1 ? '<br>Page ' + (p + 1) + ' / ' + pages : ''}</div>
        </div>
        <h2 style="text-align:center;margin:16px 0;font-size:18px">${esc(d.title)}</h2>
        <table style="width:100%;border-collapse:collapse;font-size:12px">
          <thead><tr>${d.headers.map(h => `<th style="background:#1d4ed8;color:#fff;padding:7px 8px;text-align:left;border:1px solid #1e40af">${esc(h)}</th>`).join('')}</tr></thead>
          <tbody>${chunk.length ? chunk.map((r, i) => `<tr style="background:${i % 2 ? '#f3f6fb' : '#fff'}">${r.map(c => `<td style="padding:6px 8px;border:1px solid #e3e8ef">${esc(c)}</td>`).join('')}</tr>`).join('')
              : `<tr><td colspan="${d.headers.length}" style="padding:20px;text-align:center">Aucun client pour cette sélection.</td></tr>`}</tbody>
        </table>
        <div style="margin-top:14px;font-size:11px;color:#94a3b8;display:flex;justify-content:space-between"><span>${esc(d.copyright)}</span><span>${d.rows.length} client(s)</span></div>`;
      document.body.appendChild(box);
      const canvas = await html2canvas(box, { scale: 2, backgroundColor: '#ffffff', logging: false });
      box.remove();
      const a = document.createElement('a');
      a.href = canvas.toDataURL('image/png');
      a.download = fileBase(d) + (pages > 1 ? '_p' + (p + 1) : '') + '.png';
      document.body.appendChild(a); a.click(); a.remove();
      await new Promise(r => setTimeout(r, 400));
    }
  }

  form.querySelectorAll('[data-format]').forEach(btn => btn.addEventListener('click', async () => {
    const format = btn.dataset.format;
    if (!form.querySelector('input[name="cols[]"]:checked')) { say('<span style="color:var(--danger)">Sélectionnez au moins une colonne.</span>'); return; }
    if (format === 'csv') { window.location = MFA.url('api/export_data.php?' + params('csv')); say('<i class="bi bi-check2-circle"></i> Téléchargement CSV lancé.'); return; }
    const buttons = form.querySelectorAll('[data-format]');
    buttons.forEach(b => b.disabled = true);
    say('<i class="bi bi-hourglass-split"></i> Préparation des données…');
    try {
      const d = await fetchData(format);
      if (format === 'png' && d.rows.length > 400 && !(await MFA.confirm(d.rows.length + ' clients : ' + Math.ceil(d.rows.length / 40) + ' images seront générées. Pour de gros volumes, le PDF est recommandé. Continuer ?', 'Export image', 'Continuer'))) { say(''); return; }
      if (format === 'pdf') await exportPdf(d);
      if (format === 'xlsx') exportXlsx(d);
      if (format === 'png') await exportPng(d);
      say('<span style="color:var(--success)"><i class="bi bi-check2-circle"></i> Export terminé (' + d.rows.length + ' client(s)).</span>');
    } catch (e) {
      say('<span style="color:var(--danger)"><i class="bi bi-x-circle"></i> ' + MFA.esc(e.message) + '</span>');
    } finally { buttons.forEach(b => b.disabled = false); }
  }));
})();
