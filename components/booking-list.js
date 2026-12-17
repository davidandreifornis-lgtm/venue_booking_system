/**
 * Booking list: status summary tiles (also filters), search, status / date range / venue / department filters,
 * sortable + paginated table. Used by All Bookings and My Bookings. All data is the real API response.
 */

import { getBookings } from '../js/api.js';
import { dataTable } from './data-table.js';
import { statusBadge, bookingPhase, statusLabel } from './status-badge.js';
import { escapeHtml, formatDateShort, formatTime, formatDateTime } from '../js/utils.js';
import { icon } from '../js/ui.js';
import { toast } from './toast.js';
import { openBookingDetails } from './detail-modal.js';

export const GROUPS = [
  { key: 'pending', label: 'Pending', tone: 'amber', statuses: ['Pending Manager Validation', 'Pending HR Decision', 'Manager Validated', 'Revision Requested', 'Reschedule Proposed'] },
  { key: 'approved', label: 'Approved', tone: 'green', statuses: ['Approved', 'Rescheduled'] },
  { key: 'declined', label: 'Declined', tone: 'red', statuses: ['Declined', 'Rejected by Manager', 'Expired', 'No-Show'] },
  { key: 'completed', label: 'Completed', tone: '', statuses: ['Completed'] },
  { key: 'cancelled', label: 'Cancelled', tone: '', statuses: ['Cancelled'] },
];

/** Which summary group a booking belongs to (approved bookings whose time has passed count as completed). */
export function groupOf(b) {
  if (bookingPhase(b) === 'done') return 'completed';
  return GROUPS.find((g) => g.statuses.includes(b.status))?.key || 'pending';
}

const STATUS_OPTIONS = [
  'Pending Manager Validation', 'Pending HR Decision', 'Revision Requested', 'Reschedule Proposed',
  'Approved', 'Rescheduled', 'Declined', 'Rejected by Manager', 'Completed', 'Cancelled', 'Expired',
];

const labelOf = (b) => b.title || b.purpose || '—';

export async function mountBookingList({ container, scope = '', mode = 'all', initial = {}, emptyCreate = true }) {
  container.innerHTML = '<div class="panel"><div class="loading-row"><span class="spinner"></span> Loading bookings…</div></div>';

  let all = [];
  try {
    const data = await getBookings(scope ? { scope } : {});
    all = Array.isArray(data) ? data : data?.items || [];
  } catch (err) {
    container.innerHTML = `<div class="notice error"><div><b>Could not load bookings.</b> ${escapeHtml(err.message || '')}
      <button type="button" class="btn btn-outline btn-sm" id="bl-retry" style="margin-left:8px">Try again</button></div></div>`;
    container.querySelector('#bl-retry')?.addEventListener('click', () => mountBookingList({ container, scope, mode, initial, emptyCreate }));
    toast('Unable to load bookings.', 'error');
    return null;
  }

  const showRequester = mode !== 'mine';
  const venues = [...new Map(all.filter((b) => b.venueId).map((b) => [b.venueId, b.venueName || b.venue])).entries()].sort((a, b) => String(a[1]).localeCompare(String(b[1])));
  const depts = [...new Set(all.map((b) => b.department).filter(Boolean))].sort();
  const f = { q: initial.q || '', group: initial.group || '', status: initial.status || '', from: '', to: '', venue: '', dept: '' };

  const counts = Object.fromEntries(GROUPS.map((g) => [g.key, 0]));
  all.forEach((b) => { counts[groupOf(b)] += 1; });

  container.innerHTML = `
    <div class="stat-grid" id="bl-stats"></div>
    <div class="panel">
      <div class="filters" id="bl-filters">
        <div class="f grow search"><span>Search</span>
          <div class="search">${icon('search', 15)}<input class="form-control" id="bl-q" type="search" placeholder="Reference, event, ${showRequester ? 'requester, ' : ''}venue…" value="${escapeHtml(f.q)}" aria-label="Search bookings" /></div>
        </div>
        <div class="f"><span>Status</span>
          <select class="form-control" id="bl-status" aria-label="Status"><option value="">All statuses</option>${STATUS_OPTIONS.map((s) => `<option value="${escapeHtml(s)}">${escapeHtml(statusLabel(s))}</option>`).join('')}</select></div>
        <div class="f"><span>From</span><input class="form-control" id="bl-from" type="date" aria-label="From date" /></div>
        <div class="f"><span>To</span><input class="form-control" id="bl-to" type="date" aria-label="To date" /></div>
        <div class="f"><span>Venue</span>
          <select class="form-control" id="bl-venue" aria-label="Venue"><option value="">All venues</option>${venues.map(([id, n]) => `<option value="${id}">${escapeHtml(n)}</option>`).join('')}</select></div>
        ${depts.length > 1 && mode !== 'mine' ? `<div class="f"><span>Department</span>
          <select class="form-control" id="bl-dept" aria-label="Department"><option value="">All departments</option>${depts.map((d) => `<option>${escapeHtml(d)}</option>`).join('')}</select></div>` : ''}
        <button type="button" class="btn btn-ghost btn-sm" id="bl-clear" style="align-self:flex-end">Clear filters</button>
      </div>
      <div id="bl-count" class="muted" style="padding:6px 12px;font-size:.78rem;border-bottom:1px solid var(--border)"></div>
      <div id="bl-table"></div>
    </div>`;

  const $ = (id) => container.querySelector(id);

  function renderStats() {
    $('#bl-stats').innerHTML = [
      `<button type="button" class="stat-card ${!f.group ? 'is-active' : ''}" data-group="" style="text-align:left;cursor:pointer;font:inherit"><p class="label">All bookings</p><p class="value">${all.length}</p></button>`,
      ...GROUPS.map((g) => `<button type="button" class="stat-card ${f.group === g.key ? 'is-active' : ''} ${g.tone ? 'tone-' + g.tone : ''}" data-group="${g.key}" style="text-align:left;cursor:pointer;font:inherit"><p class="label">${g.label}</p><p class="value">${counts[g.key]}</p></button>`),
    ].join('');
    $('#bl-stats').querySelectorAll('[data-group]').forEach((b) => b.addEventListener('click', () => {
      f.group = b.getAttribute('data-group');
      f.status = '';
      $('#bl-status').value = '';
      apply();
    }));
  }

  function filtered() {
    const q = f.q.trim().toLowerCase();
    return all.filter((b) => {
      if (f.group && groupOf(b) !== f.group) return false;
      if (f.status && b.status !== f.status) return false;
      if (f.venue && String(b.venueId) !== f.venue) return false;
      if (f.dept && b.department !== f.dept) return false;
      if (f.from && (b.date || '') < f.from) return false;
      if (f.to && (b.date || '') > f.to) return false;
      if (q) {
        const hay = [b.ref, b.title, b.purpose, b.requesterName, b.venueName, b.department, b.eventType].join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }

  const columns = [
    { key: 'ref', label: 'Reference', className: 'ref', render: (r) => escapeHtml(r.ref || r.id || '—') },
    { key: 'title', label: 'Event', sortValue: (r) => labelOf(r).toLowerCase(), render: (r) => `<div class="title" title="${escapeHtml(labelOf(r))}">${escapeHtml(labelOf(r))}</div><span class="sub">${escapeHtml([r.venueName || r.venue, r.eventType].filter(Boolean).join(' · '))}</span>` },
    ...(showRequester ? [{ key: 'requesterName', label: 'Requester', sortValue: (r) => (r.requesterName || '').toLowerCase(), render: (r) => `${escapeHtml(r.requesterName || '—')}${r.department ? `<span class="sub">${escapeHtml(r.department)}</span>` : ''}` }] : []),
    { key: 'date', label: 'Date & time', sortValue: (r) => `${r.date || ''} ${r.startTime || ''}`, className: 'nowrap', render: (r) => `${escapeHtml(formatDateShort(r.date))}<span class="sub">${escapeHtml(formatTime(r.startTime))} – ${escapeHtml(formatTime(r.endTime))}</span>` },
    { key: 'status', label: 'Status', sortValue: (r) => r.status, render: (r) => statusBadge(r) },
    { key: 'open', label: '', sortable: false, className: 'nowrap', render: (r) => `<button type="button" class="btn btn-outline btn-sm" data-more="${escapeHtml(String(r.id))}">See more</button>` },
  ];

  const table = dataTable({
    container: $('#bl-table'),
    columns,
    rows: [],
    pageSize: 15,
    initialSort: { key: 'date', dir: 'desc' },
    // Rows stay short; "See more" (or clicking the row) opens every detail in a modal. "Open" goes to the full page.
    onRowClick: (row) => openBookingDetails(row.id),
    empty: { title: 'No bookings found', hint: 'Try changing or clearing the filters.' },
  });

  // The table is re-rendered often, so one delegated listener handles every "See more" button.
  $('#bl-table').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-more]');
    if (btn) openBookingDetails(btn.getAttribute('data-more'));
  });

  function apply() {
    const rows = filtered();
    renderStats();
    $('#bl-count').textContent = rows.length === all.length ? `${all.length} booking${all.length === 1 ? '' : 's'}` : `${rows.length} of ${all.length} bookings match`;
    if (!all.length) {
      $('#bl-table').innerHTML = `<div class="empty-state"><h3>No bookings yet</h3><p>${mode === 'mine' ? 'Reserve a venue to get started.' : 'Bookings will appear here as people submit requests.'}</p>
        ${emptyCreate ? '<a class="btn btn-primary" href="booking-form.html">Create booking</a>' : ''}</div>`;
      return;
    }
    table.setRows(rows);
  }

  const bind = (id, key, ev = 'input') => $(id)?.addEventListener(ev, (e) => { f[key] = e.target.value; if (key === 'status') f.group = ''; apply(); });
  bind('#bl-q', 'q'); bind('#bl-status', 'status', 'change'); bind('#bl-from', 'from', 'change'); bind('#bl-to', 'to', 'change');
  bind('#bl-venue', 'venue', 'change'); bind('#bl-dept', 'dept', 'change');
  $('#bl-clear').addEventListener('click', () => {
    Object.assign(f, { q: '', group: '', status: '', from: '', to: '', venue: '', dept: '' });
    container.querySelectorAll('#bl-filters input, #bl-filters select').forEach((el) => { el.value = ''; });
    apply();
  });
  if (initial.status) $('#bl-status').value = initial.status;

  apply();
  return { reload: () => mountBookingList({ container, scope, mode, initial: f, emptyCreate }) };
}
