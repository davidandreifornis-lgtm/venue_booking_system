/**
 * Small helpers shared by the four role dashboards. Everything is computed from real API data.
 */
import { escapeHtml, formatDateShort, formatTime, formatDateTime } from '../js/utils.js';
import { statusBadge, bookingPhase } from './status-badge.js';
import { groupOf } from './booking-list.js';
import { icon } from '../js/ui.js';

/** Run a loader; never throw. Returns { items, error }. */
export async function load(fn) {
  try {
    const data = await fn();
    return { items: Array.isArray(data) ? data : data?.items || [], error: null };
  } catch (err) {
    return { items: [], error: err?.message || 'Could not load data.' };
  }
}

export const title = (b) => b.title || b.purpose || '—';
export const todayIso = () => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`; };

export function counts(list) {
  const c = { total: list.length, pending: 0, approved: 0, declined: 0, completed: 0, cancelled: 0 };
  list.forEach((b) => { c[groupOf(b)] += 1; });
  return c;
}

export function tile({ label, value, tone = '', hint = '', href = '' }) {
  const cls = `stat-card${tone ? ' tone-' + tone : ''}`;
  const inner = `<p class="label">${escapeHtml(label)}</p><p class="value">${escapeHtml(String(value))}</p>${hint ? `<p class="hint">${escapeHtml(hint)}</p>` : ''}`;
  return href ? `<a class="${cls}" href="${href}">${inner}</a>` : `<div class="${cls}">${inner}</div>`;
}

export function panel({ title: t, link, linkLabel = 'View all', body, id = '' }) {
  return `<section class="panel"${id ? ` id="${id}"` : ''}>
    <div class="panel-head"><h2>${escapeHtml(t)}</h2>${link ? `<a href="${link}" class="btn btn-ghost btn-sm">${escapeHtml(linkLabel)} →</a>` : ''}</div>
    ${body}</section>`;
}

export function error(msg) {
  return `<div class="notice error" style="margin:12px"><div>${escapeHtml(msg)}</div></div>`;
}

/** Compact list of bookings, each linking to its details page. */
export function bookingItems(list, { limit = 6, requester = true, time = true, empty = 'Nothing to show.' } = {}) {
  const rows = list.slice(0, limit);
  if (!rows.length) return `<div class="empty-state" style="padding:22px"><p style="margin:0">${escapeHtml(empty)}</p></div>`;
  return `<ul class="list-plain">${rows.map((b) => `
    <li><a href="booking-details.html?id=${encodeURIComponent(b.id)}">
      <div class="main"><b>${escapeHtml(title(b))}</b>
        <small>${escapeHtml(b.ref || '')} · ${requester ? escapeHtml(b.requesterName || '—') + ' · ' : ''}${escapeHtml(b.venueName || '—')} · ${escapeHtml(formatDateShort(b.date))}${time ? ', ' + escapeHtml(formatTime(b.startTime)) : ''}</small></div>
      <div>${statusBadge(b)}</div></a></li>`).join('')}</ul>`;
}

export const sortBy = {
  updated: (a, b) => String(b.updatedAt || b.createdAt || '').localeCompare(String(a.updatedAt || a.createdAt || '')),
  created: (a, b) => String(b.createdAt || '').localeCompare(String(a.createdAt || '')),
  oldestWaiting: (a, b) => String(a.stageEnteredAt || a.hrQueuedAt || a.createdAt || '').localeCompare(String(b.stageEnteredAt || b.hrQueuedAt || b.createdAt || '')),
  eventAsc: (a, b) => `${a.date} ${a.startTime}`.localeCompare(`${b.date} ${b.startTime}`),
};

/** Confirmed bookings that have not started yet, soonest first. */
export function upcoming(list) {
  const now = new Date();
  return list
    .filter((b) => ['Approved', 'Rescheduled'].includes(b.status) && bookingPhase(b, now) !== 'done')
    .sort(sortBy.eventAsc);
}

/** Requests submitted per month for the last `months` months, with how many of them were approved. Real data only. */
export function trend(list, months = 6) {
  const now = new Date();
  const buckets = [];
  for (let i = months - 1; i >= 0; i--) {
    const d = new Date(now.getFullYear(), now.getMonth() - i, 1);
    buckets.push({ key: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`, label: d.toLocaleDateString(undefined, { month: 'short' }), submitted: 0, approved: 0 });
  }
  list.forEach((b) => {
    const k = String(b.createdAt || '').slice(0, 7);
    const bucket = buckets.find((x) => x.key === k);
    if (!bucket) return;
    bucket.submitted += 1;
    if (['Approved', 'Rescheduled', 'Completed'].includes(b.status)) bucket.approved += 1;
  });
  return buckets;
}

export function trendChart(buckets) {
  const max = Math.max(1, ...buckets.map((b) => b.submitted));
  if (buckets.every((b) => !b.submitted)) return '<div class="empty-state" style="padding:22px"><p style="margin:0">No requests were submitted in the last 6 months.</p></div>';
  return `<div class="panel-body">
    <div class="bars" role="img" aria-label="Requests submitted per month: ${buckets.map((b) => `${b.label} ${b.submitted}`).join(', ')}">
      ${buckets.map((b) => `<div class="bar-col">
        <span class="bar-val">${b.submitted}</span>
        <div style="display:flex;align-items:flex-end;gap:2px;height:78px;width:100%;justify-content:center">
          <div class="bar" style="height:${Math.max(3, (b.submitted / max) * 78)}px" title="${b.submitted} submitted"></div>
          <div class="bar alt" style="height:${b.approved ? Math.max(3, (b.approved / max) * 78) : 0}px" title="${b.approved} approved"></div>
        </div>
        <span class="bar-lab">${escapeHtml(b.label)}</span></div>`).join('')}
    </div>
    <div class="legend"><span><i style="background:var(--blue-500);border-color:var(--blue-500)"></i>Submitted</span><span><i style="background:var(--blue-100);border-color:var(--blue-100)"></i>Approved or completed</span></div>
  </div>`;
}

export function quickLinks(links) {
  return `<div class="panel-body"><div class="quick-links">${links.map((l) => `<a href="${l.href}">${icon(l.icon, 17)}<span>${escapeHtml(l.label)}</span></a>`).join('')}</div></div>`;
}

export { formatDateTime };
