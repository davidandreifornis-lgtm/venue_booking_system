/**
 * Shared UI helpers. Class strings map to assets/css/components.css so every page follows one design.
 * (Keep this file's exports stable: many pages import `ui`, `pageHeader`, `statCard`, `sectionHeader`.)
 */

export const ui = {
  /* Surfaces */
  card: 'card',
  cardInteractive: 'card',
  panel: 'panel',

  /* Buttons */
  btnPrimary: 'btn btn-primary',
  btnSecondary: 'btn btn-outline',
  btnAccent: 'btn btn-primary',
  btnDanger: 'btn btn-danger',
  btnGhost: 'btn btn-ghost',
  btnDangerOutline: 'btn btn-outline-danger',

  /* Forms */
  label: 'form-label',
  input: 'form-control',
  select: 'form-control',
  textarea: 'form-control',
  fieldError: 'form-error',

  /* Type */
  pageDesc: 'muted',
  sectionTitle: 'font-semibold',
  sectionLabel: 'muted',
  body: '',
  bodyMuted: 'muted',
  link: 'text-accent font-medium',

  /* Layout */
  section: 'mb-4',
  sectionHeader: 'row-between mb-2',
  pageHeader: 'page-head',
  statGrid: 'stat-grid',
  statGrid4: 'stat-grid',
  formGrid: 'form-grid',
  filterRow: 'filters',
  chip: 'chip',
  chipActive: 'is-active',
  chipIdle: '',
};

/** Description + optional actions row (page title itself lives in the top bar). */
export function pageHeader({ description = '', actionsHtml = '' } = {}) {
  if (!description && !actionsHtml) return '';
  return `
    <div class="page-head">
      ${description ? `<p class="muted" style="margin:0;max-width:70ch">${description}</p>` : '<div></div>'}
      ${actionsHtml ? `<div class="page-actions">${actionsHtml}</div>` : ''}
    </div>`;
}

/** Compact stat tile. `accent`: accent|clay|ink|rule (kept for older callers) or tone: blue|green|amber|red. */
export function statCard({ label, valueId, value = '0', hint = '', accent = 'rule', tone = '', href = '' } = {}) {
  const t = tone || ({ accent: 'blue', clay: 'red' }[accent] || '');
  const cls = `stat-card${t ? ` tone-${t}` : ''}`;
  const inner = `
      <p class="label">${label}</p>
      <p class="value"${valueId ? ` id="${valueId}"` : ''}>${value}</p>
      ${hint ? `<p class="hint">${hint}</p>` : ''}`;
  return href ? `<a class="${cls}" href="${href}">${inner}</a>` : `<div class="${cls}">${inner}</div>`;
}

export function sectionHeader({ title, href, linkLabel = 'View all' } = {}) {
  return `
    <div class="row-between" style="margin-bottom:8px">
      <h2 style="margin:0;font-size:.95rem;font-weight:600">${title}</h2>
      ${href ? `<a href="${href}" class="text-accent" style="font-size:.82rem;font-weight:600;text-decoration:none">${linkLabel}</a>` : ''}
    </div>`;
}

/** Inline SVG icon set (stroke icons, 24x24) used by the shell and pages. */
export const ICON = {
  dash: '<rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/>',
  plus: '<path d="M12 5v14M5 12h14"/>',
  list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
  cal: '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
  bell: '<path d="M18 8A6 6 0 006 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 01-3.46 0"/>',
  inbox: '<path d="M22 12h-6l-2 3h-4l-2-3H2"/><path d="M5.45 5.11L2 12v6a2 2 0 002 2h16a2 2 0 002-2v-6l-3.45-6.89A2 2 0 0016.76 4H7.24a2 2 0 00-1.79 1.11z"/>',
  map: '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/>',
  users: '<path d="M17 21v-2a4 4 0 00-4-4H5a4 4 0 00-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 00-3-3.87M16 3.13a4 4 0 010 7.75"/>',
  building: '<path d="M3 21h18M5 21V7l7-4 7 4v14M9 21v-6h6v6"/>',
  activity: '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
  chart: '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
  settings: '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 11-2.83 2.83l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 11-4 0v-.09a1.65 1.65 0 00-1-1.51 1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 11-2.83-2.83l.06-.06a1.65 1.65 0 00.33-1.82 1.65 1.65 0 00-1.51-1H3a2 2 0 110-4h.09a1.65 1.65 0 001.51-1 1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 112.83-2.83l.06.06a1.65 1.65 0 001.82.33h0a1.65 1.65 0 001-1.51V3a2 2 0 114 0v.09a1.65 1.65 0 001 1.51h0a1.65 1.65 0 001.82-.33l.06-.06a2 2 0 112.83 2.83l-.06.06a1.65 1.65 0 00-.33 1.82v0a1.65 1.65 0 001.51 1H21a2 2 0 110 4h-.09a1.65 1.65 0 00-1.51 1z"/>',
  search: '<circle cx="11" cy="11" r="7"/><path d="M21 21l-4.3-4.3"/>',
  check: '<path d="M20 6L9 17l-5-5"/>',
  x: '<path d="M18 6L6 18M6 6l12 12"/>',
  alert: '<path d="M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/><path d="M12 9v4M12 17h.01"/>',
  info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
  chevL: '<path d="M15 18l-6-6 6-6"/>',
  chevR: '<path d="M9 18l6-6-6-6"/>',
  menu: '<path d="M3 12h18M3 6h18M3 18h18"/>',
  panel: '<rect x="3" y="3" width="18" height="18" rx="2"/><path d="M9 3v18"/>',
  clock: '<circle cx="12" cy="12" r="10"/><path d="M12 6v6l4 2"/>',
  user: '<path d="M20 21v-2a4 4 0 00-4-4H8a4 4 0 00-4 4v2"/><circle cx="12" cy="7" r="4"/>',
  logout: '<path d="M9 21H5a2 2 0 01-2-2V5a2 2 0 012-2h4M16 17l5-5-5-5M21 12H9"/>',
  edit: '<path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 013 3L7 19l-4 1 1-4z"/>',
  pin: '<path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0118 0z"/><circle cx="12" cy="10" r="3"/>',
  box: '<path d="M21 16V8a2 2 0 00-1-1.73l-7-4a2 2 0 00-2 0l-7 4A2 2 0 003 8v8a2 2 0 001 1.73l7 4a2 2 0 002 0l7-4A2 2 0 0021 16z"/>',
};

export function icon(name, size = 16) {
  return `<svg width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICON[name] || ''}</svg>`;
}
