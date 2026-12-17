/**
 * "See more" detail modal.
 *
 * Lists and pages show a short summary only. A "See more" button opens this modal with everything about that item,
 * laid out in labelled sections: facts as a grid, things people wrote (reasons, notes, comments) as highlighted
 * message cards, edits as before/after tables, history as a timeline.
 *
 * Pure helpers (splitMessage, initials, commentCard, changeCard, kvGrid) return HTML strings so they can be tested
 * without a browser; openDetails / openBookingDetails touch the DOM.
 */

import { escapeHtml as h, formatDate, formatTime, formatDateTime, formatDuration } from '../js/utils.js';
import { openModal, closeModal } from './modal.js';
import { statusBadge } from './status-badge.js';
import { timeline, rescheduleHistory } from './timeline.js';

// ---------------------------------------------------------------- pure helpers

export const initials = (name) => String(name || '?').trim().split(/\s+/).slice(0, 2).map((p) => p[0] || '').join('').toUpperCase() || '?';

const ROLE_LABEL = { ReviewingOfficer: 'Reviewing Officer', Administrator: 'Administrator', Manager: 'Manager', Employee: 'Requester' };
export const roleLabel = (r) => ROLE_LABEL[r] || r || '';

/** Facts as a two-column grid. pairs: [label, value, {full?: true, html?: true}] */
export function kvGrid(pairs) {
  return `<div class="dm-grid">${pairs.map(([k, v, o = {}]) => {
    const empty = v == null || v === '';
    const val = empty ? '<span class="dm-none">Not provided</span>' : (o.html ? v : h(String(v)));
    return `<div class="${o.full ? 'full' : ''}"><div class="k">${h(k)}</div><div class="v">${val}</div></div>`;
  }).join('')}</div>`;
}

/** A message written by a person, shown as a highlighted card. tone: info | warn | bad | good | gray */
export function commentCard({ author, tag, text, when, tone = 'info' }) {
  if (!text || !String(text).trim()) return '';
  return `<div class="dm-comment tone-${tone}">
    <div class="top"><span class="dm-avatar" aria-hidden="true">${h(initials(author))}</span>
      <span class="who">${h(author || 'Unknown')}</span>${tag ? `<span class="tag">${h(tag)}</span>` : ''}
      ${when ? `<span class="when">${h(formatDateTime(when))}</span>` : ''}</div>
    <blockquote>${h(String(text).trim())}</blockquote></div>`;
}

const val = (v, cls) => (v == null || v === '' ? '<span class="dm-none">none</span>' : `<span class="${cls}">${h(v)}</span>`);

/** One documented edit (override or revision): who, when, why, and a before/after table. */
export function changeCard(rev) {
  const isOv = rev.type === 'Override';
  const rows = (rev.changes || []).map((c) => `<tr><td>${h(c.label)}</td><td>${val(c.old, 'dm-old')}</td><td>${val(c.new, 'dm-new')}</td></tr>`).join('');
  const table = rows
    ? `<table class="dm-changes"><thead><tr><th>Field</th><th>Before</th><th>After</th></tr></thead><tbody>${rows}</tbody></table>`
    : `<p class="dm-empty">${rev.action === 'Cancelled' ? 'The booking was cancelled. No other detail changed.' : 'Resubmitted without changing any detail.'}</p>`;
  const reason = rev.reason
    ? commentCard({ author: rev.changedBy, tag: isOv ? 'Reason for override' : 'Note to reviewer', text: rev.reason, tone: isOv ? 'warn' : 'info' })
    : '';
  return `<div class="dm-rev">
    <div class="dm-rev-head"><span class="dm-pill ${isOv ? 'override' : 'revision'}">${isOv ? 'Emergency override' : 'Revision'}</span>
      <b>${h(rev.action || '')}</b> by ${h(rev.changedBy || 'System')}${rev.changedByRole ? ` <span class="muted">(${h(roleLabel(rev.changedByRole))})</span>` : ''}
      <span class="muted">· ${h(rev.statusBefore || '—')} → ${h(rev.statusAfter || '—')}</span>
      <span class="when">${h(formatDateTime(rev.createdAt))}</span></div>
    <div class="dm-rev-body">${reason}${table}</div></div>`;
}

/**
 * Splits a notification / message into a lead sentence and labelled parts so reasons and changes can be highlighted.
 * "BK-1 was moved. Changes: Venue: A → B. Reason: Fire drill" ->
 *   { lead: 'BK-1 was moved.', parts: [{label:'Changes',text:'Venue: A → B.'},{label:'Reason',text:'Fire drill'}] }
 */
export function splitMessage(text) {
  const src = String(text || '').trim();
  if (!src) return { lead: '', parts: [] };
  const re = /(?:^|\s)(Changes|Changed|Reason|Note|Comments?):\s+/g;
  const marks = [];
  let m;
  while ((m = re.exec(src))) marks.push({ label: m[1], start: m.index, end: re.lastIndex });
  if (marks.length) {
    const parts = marks.map((mk, i) => ({
      label: mk.label === 'Changed' ? 'Changes' : /^Comments?$/.test(mk.label) ? 'Comment' : mk.label,
      text: src.slice(mk.end, i + 1 < marks.length ? marks[i + 1].start : undefined).trim(),
    })).filter((p) => p.text);
    return { lead: src.slice(0, marks[0].start).trim(), parts };
  }
  const rev = src.match(/^(Please revise\s+\S+?):\s+([\s\S]+)$/);
  if (rev) return { lead: rev[1] + '.', parts: [{ label: 'Comment', text: rev[2].trim() }] };
  return { lead: src, parts: [] };
}

const toneOfLabel = (l) => (l === 'Reason' ? 'warn' : l === 'Changes' ? 'info' : 'gray');

/** A section card. */
export function section(key, title, bodyHtml, count) {
  return `<section class="dm-sec" id="dm-${h(key)}" data-sec="${h(key)}"><h3><span>${h(title)}</span>${count != null ? `<span class="count">${h(String(count))}</span>` : ''}</h3><div class="dm-body">${bodyHtml}</div></section>`;
}

// ---------------------------------------------------------------- generic modal

/**
 * Open a detail modal from ready-made sections.
 * @param {{title:string, ref?:string, badgeHtml?:string, subtitle?:string, sectionsHtml:string, footerHtml?:string, focus?:string}} o
 */
export function openDetails({ title, ref, badgeHtml = '', subtitle = '', sectionsHtml, footerHtml = '', focus }) {
  const el = openModal({
    title: h(title),
    xl: true,
    bodyHtml: `${ref || badgeHtml ? `<div class="dm-head">${ref ? `<span class="ref">${h(ref)}</span>` : ''}${badgeHtml}</div>` : ''}${subtitle ? `<p class="dm-sub">${h(subtitle)}</p>` : ''}${sectionsHtml}`,
    footerHtml: `${footerHtml}<button type="button" class="btn btn-primary" data-dm-close>Close</button>`,
  });
  el.querySelector('[data-dm-close]')?.addEventListener('click', closeModal);
  if (focus) {
    const target = [...el.querySelectorAll('[data-sec]')].find((x) => x.dataset.sec === focus);
    if (target) setTimeout(() => { target.scrollIntoView({ block: 'start', behavior: 'smooth' }); target.classList.add('is-flash'); }, 60);
  }
  return el;
}

// ---------------------------------------------------------------- booking details

/** Every comment a person wrote on this booking, oldest context first. */
export function bookingComments(b) {
  const out = [];
  const add = (author, tag, text, tone, when) => { if (text && String(text).trim()) out.push({ author, tag, text, tone, when }); };
  add(b.requesterName || b.requester, 'Requester · special requirements', b.additionalRequirements, 'info');
  if (b.bypassReason && !/^No active department manager/i.test(b.bypassReason)) add(b.requesterName || b.requester, 'Requester · note on submission', b.bypassReason, 'info', b.createdAt);
  add(b.validatedBy || b.departmentManager || 'Manager', 'Manager', b.managerNotes, b.status === 'Rejected by Manager' ? 'bad' : 'warn', b.validatedAt);
  add(b.decidedBy || 'Reviewing Officer', 'Reviewing Officer', b.hrNotes, 'good', b.decidedAt);
  add(b.decidedBy || 'Reviewing Officer', 'Decline reason', b.declineReason, 'bad', b.decidedAt);
  add(b.requesterName || b.requester, 'Cancellation reason', b.cancelReason, 'gray', b.updatedAt);
  add(b.decidedBy || 'Reviewing Officer', 'Proposed new schedule · reason', b.status === 'Reschedule Proposed' ? b.proposalNotes : null, 'warn');
  return out;
}

/** All sections for one booking (the booking from GET /bookings/:id, ideally with statusHistory and changeLog). */
export function bookingSections(b, only = null) {
  const reqs = Array.isArray(b.requirements) ? b.requirements : [];
  const comments = bookingComments(b);
  const changes = Array.isArray(b.changeLog) ? b.changeLog : [];
  const proposal = b.status === 'Reschedule Proposed' && b.proposedDate;

  const parts = {};
  parts.overview = (section('overview', 'Event', kvGrid([
    ['Event title', b.title], ['Category', b.eventType], ['Attendees', b.attendees], ['Department', b.department],
    ['Purpose', b.purpose, { full: true }],
  ])));
  parts.schedule = (section('schedule', 'Venue and schedule', kvGrid([
    ['Venue', b.venueName || b.venue], ['Date', formatDate(b.date)],
    ['Time', `${formatTime(b.startTime)} – ${formatTime(b.endTime)} (${formatDuration(b.startTime, b.endTime)})`],
  ]) + (proposal ? `<div class="diff" style="margin-top:10px"><div><div class="t">Original</div><b>${h(formatDate(b.date))}</b><br>${h(formatTime(b.startTime))} – ${h(formatTime(b.endTime))}</div>
    <div class="new"><div class="t">Proposed</div><b>${h(formatDate(b.proposedDate))}</b><br>${h(formatTime(b.proposedStartTime))} – ${h(formatTime(b.proposedEndTime))}</div></div>` : '')));
  parts.people = (section('people', 'People', kvGrid([
    ['Requested by', b.requesterName || b.requester], ['Department manager', b.departmentManager || b.managerName],
    ['Validated by', b.validatedBy ? `${b.validatedBy}${b.validatedAt ? ' · ' + formatDateTime(b.validatedAt) : ''}` : null],
    ['Decided by', b.decidedBy ? `${b.decidedBy}${b.decidedAt ? ' · ' + formatDateTime(b.decidedAt) : ''}` : null],
    ['Submitted', formatDateTime(b.createdAt)], ['Last updated', formatDateTime(b.updatedAt)],
  ])));
  parts.equipment = (section('equipment', 'Equipment and services', reqs.length
    ? `<div class="dm-chips">${reqs.map((r) => `<span class="dm-chip">${h(r.name || 'Item')}${Number(r.quantity) > 1 ? ` <b>×${h(String(r.quantity))}</b>` : ''}</span>`).join('')}</div>`
    : '<p class="dm-empty">No equipment or services were requested.</p>', reqs.length));
  parts.comments = (section('comments', 'Comments and decisions', comments.length
    ? `<div class="dm-comments">${comments.map(commentCard).join('')}</div>`
    : '<p class="dm-empty">Nobody has left a comment on this booking.</p>', comments.length));
  parts.changes = (section('changes', 'Edits, revisions and overrides', changes.length
    ? changes.slice().reverse().map(changeCard).join('')
    : '<p class="dm-empty">This booking has not been edited since it was submitted.</p>', changes.length));
  parts.history = (section('history', 'History', timeline(b) + (rescheduleHistory(b) ? `<h4 style="margin:14px 0 6px;font-size:.8rem">Rescheduling history</h4>${rescheduleHistory(b)}` : '')));
  return only ? (parts[only] || '') : Object.values(parts).join('');
}

/** Section teaser lines for the collapsed cards on the details page. */
export function bookingTeasers(b) {
  const reqs = Array.isArray(b.requirements) ? b.requirements : [];
  const comments = bookingComments(b);
  const changes = Array.isArray(b.changeLog) ? b.changeLog : [];
  const hist = Array.isArray(b.statusHistory) ? b.statusHistory : [];
  const last = hist[hist.length - 1];
  return {
    equipment: reqs.length ? `${reqs.length} item${reqs.length > 1 ? 's' : ''}: ${reqs.slice(0, 2).map((r) => r.name).join(', ')}${reqs.length > 2 ? ` +${reqs.length - 2} more` : ''}` : 'None requested',
    comments: comments.length ? `${comments.length} comment${comments.length > 1 ? 's' : ''}` : 'No comments',
    changes: changes.length ? `${changes.length} edit${changes.length > 1 ? 's' : ''} documented` : 'Not edited',
    history: hist.length ? `${hist.length} event${hist.length > 1 ? 's' : ''}${last ? ` · latest: ${last.toStatus}` : ''}` : 'No history yet',
  };
}

/**
 * Open the full booking in a modal. Pass the booking object, or just an id (it is fetched, with a loading state).
 * `focus` scrolls to a section: overview | schedule | people | equipment | comments | changes | history.
 */
const ONLY_TITLE = { people: 'People', history: 'History', comments: 'Comments and decisions', changes: 'Edits, revisions and overrides' };

export async function openBookingDetails(bookingOrId, { focus, only = null, page = true, extraHtml = '' } = {}) {
  let b = typeof bookingOrId === 'object' ? bookingOrId : null;
  const id = b ? b.id : bookingOrId;
  const link = `booking-details.html?id=${encodeURIComponent(id)}`;
  const footer = page ? `<a class="btn btn-outline" href="${link}">Open booking page</a>` : '';
  const needsFetch = !b || !Array.isArray(b.statusHistory);
  if (needsFetch) {
    const el = openModal({ title: only ? (ONLY_TITLE[only] || 'Details') : 'Booking details', xl: true, bodyHtml: '<div class="loading-row"><span class="spinner"></span> Loading details…</div>', footerHtml: '<button type="button" class="btn btn-primary" data-dm-close>Close</button>' });
    el.querySelector('[data-dm-close]')?.addEventListener('click', closeModal);
    try {
      const { getBooking } = await import('../js/api.js');
      b = await getBooking(id);
    } catch (err) {
      el.querySelector('.modal-body').innerHTML = `<div class="notice error"><div>Could not load this booking. ${h(err.message || '')}</div></div>`;
      return el;
    }
  }
  return openDetails({
    title: only ? `${ONLY_TITLE[only] || 'Details'} · ${b.title || b.purpose || 'Booking request'}` : (b.title || b.purpose || 'Booking request'), ref: b.ref, badgeHtml: statusBadge(b),
    subtitle: `${b.venueName || '—'} · ${formatDate(b.date)} · ${formatTime(b.startTime)} – ${formatTime(b.endTime)}`,
    sectionsHtml: (only ? '' : extraHtml) + bookingSections(b, only), footerHtml: footer, focus: only ? null : focus,
  });
}

/** Message view for a notification (or anything with a title and a free-text body). */
export function openMessage({ title, body, when, link, tone = 'info' }) {
  const { lead, parts } = splitMessage(body);
  const html = `${lead ? `<p class="dm-text" style="margin-bottom:12px">${h(lead)}</p>` : ''}${parts.length
    ? `<div class="dm-comments">${parts.map((p) => `<div class="dm-comment tone-${toneOfLabel(p.label)}"><div class="top"><span class="tag">${h(p.label)}</span></div><blockquote>${h(p.text)}</blockquote></div>`).join('')}</div>`
    : (!lead ? '<p class="dm-empty">This notification has no further detail.</p>' : '')}`;
  return openDetails({
    title: title || 'Notification', subtitle: when ? formatDateTime(when) : '',
    sectionsHtml: section('message', 'Message', html),
    footerHtml: link ? `<a class="btn btn-outline" href="${h(link)}">Open booking</a>` : '',
  });
}

/** Key/value view (activity log entries and similar). Objects are flattened to readable rows. */
export function openRecord({ title, subtitle, facts = [], data }) {
  const rows = [];
  const walk = (v, path) => {
    if (v == null || v === '') return;
    if (Array.isArray(v)) {
      if (v.every((x) => x == null || typeof x !== 'object')) { rows.push([path, v.join(', ')]); return; }
      v.forEach((x, i) => walk(x, `${path} ${i + 1}`));
    } else if (typeof v === 'object') Object.entries(v).forEach(([k, x]) => walk(x, path ? `${path} · ${prettyKey(k)}` : prettyKey(k)));
    else rows.push([path, String(v)]);
  };
  if (data != null) walk(data, '');
  return openDetails({
    title, subtitle,
    sectionsHtml: section('summary', 'Summary', kvGrid(facts)) + section('detail', 'Detail', rows.length
      ? `<table class="dm-changes"><tbody>${rows.map(([k, v]) => `<tr><td>${h(k || 'Value')}</td><td>${h(v)}</td></tr>`).join('')}</tbody></table>`
      : '<p class="dm-empty">No extra detail was recorded.</p>'),
  });
}

const prettyKey = (k) => String(k).replace(/([a-z])([A-Z])/g, '$1 $2').replace(/_/g, ' ').replace(/^./, (c) => c.toUpperCase());
