/* Aides Chart.js harmonisées avec le thème actif */
(function () {
  'use strict';
  const charts = {};
  const css = v => getComputedStyle(document.documentElement).getPropertyValue(v).trim();
  const palette = () => [css('--primary'), '#dc2626', '#16a34a', '#d97706', '#0284c7', '#7c3aed', '#db2777', '#0d9488', '#64748b', '#ea580c'];

  function base() {
    Chart.defaults.color = css('--text-2');
    Chart.defaults.borderColor = css('--border');
    Chart.defaults.font.family = css('--font') || 'Segoe UI, sans-serif';
    return {
      responsive: true, maintainAspectRatio: false,
      plugins: { legend: { labels: { usePointStyle: true, boxWidth: 8 } }, tooltip: { padding: 10, cornerRadius: 8 } }
    };
  }

  function make(id, cfg) {
    const el = document.getElementById(id);
    if (!el || typeof Chart === 'undefined') return null;
    charts[id]?.destroy();
    const src = cfg._src;
    delete cfg._src;
    charts[id] = new Chart(el, cfg);
    charts[id]._mfa = src;
    return charts[id];
  }

  const api = {
    bar(id, labels, datasets, opts = {}) {
      const pal = palette();
      const cfg = {
        type: opts.horizontal ? 'bar' : 'bar',
        data: { labels, datasets: datasets.map((d, i) => Object.assign({ backgroundColor: opts.multicolor ? pal : pal[i % pal.length], borderRadius: 6, maxBarThickness: 42 }, d)) },
        options: Object.assign(base(), {
          indexAxis: opts.horizontal ? 'y' : 'x',
          scales: { x: { grid: { display: !!opts.horizontal }, stacked: !!opts.stacked, ticks: { precision: 0 }, beginAtZero: true }, y: { beginAtZero: true, ticks: { precision: 0 }, grid: { display: !opts.horizontal }, stacked: !!opts.stacked } }
        }),
        _src: ['bar', id, labels, datasets, opts]
      };
      cfg.options.plugins.legend.display = datasets.length > 1;
      return make(id, cfg);
    },
    line(id, labels, datasets, opts = {}) {
      const pal = palette();
      const cfg = {
        type: 'line',
        data: { labels, datasets: datasets.map((d, i) => Object.assign({ borderColor: pal[i % pal.length], backgroundColor: pal[i % pal.length] + '22', fill: datasets.length === 1, tension: .35, pointRadius: 3, borderWidth: 2.5 }, d)) },
        options: Object.assign(base(), { scales: { x: { grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 } } } }),
        _src: ['line', id, labels, datasets, opts]
      };
      cfg.options.plugins.legend.display = datasets.length > 1;
      return make(id, cfg);
    },
    doughnut(id, labels, data, colors) {
      const cfg = {
        type: 'doughnut',
        data: { labels, datasets: [{ data, backgroundColor: colors || palette(), borderWidth: 2, borderColor: css('--surface') }] },
        options: Object.assign(base(), { cutout: '62%' }),
        _src: ['doughnut', id, labels, data, colors]
      };
      cfg.options.plugins.legend.position = 'bottom';
      return make(id, cfg);
    },
    get: id => charts[id]
  };

  // Redessine les graphiques lors d'un changement de thème
  document.addEventListener('mfa:theme', () => {
    Object.values(charts).forEach(c => { const s = c._mfa; if (s) api[s[0]](...s.slice(1)); });
  });
  window.MFACharts = api;
})();
