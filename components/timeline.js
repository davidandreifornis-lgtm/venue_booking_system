/**
 * Approval progress (compact stepper) and booking history (audit trail).
 *
 * approvalSteps() is pure so it can be unit-tested: it turns a booking + its status history into the steps
 * a person needs to see: who has acted, where the request is now, and what is still to come.
 */

import { formatDateTime, escapeHtml } from '../js/utils.js';

const MANAGER_STAGE = 'Pending Manager Validation';
const FINAL_STAGE = ['Pending HR Decision', 'Manager Validated'];

const sortedHistory = (b) => [...(Array.isArray(b.statusHistory) ? b.statusHistory : [])]
  .sort((x, y) => String(x.changedAt || '').localeCompare(String(y.changedAt || '')) || (x.historyId || 0) - (y.historyId || 0));
const actorOf = (h) => (h ? (h.isSystem ? 'System' : h.changedByName || h.changedByEmail || null) : null);

/**
 * @returns {{key:string,name:string,state:'done'|'current'|'pending'|'rejected'|'skipped',actor?:string,at?:string,note?:string,meta?:string}[]}
 */
export function approvalSteps(booking) {
  const hist = sortedHistory(booking);
  const status = booking.status;
  const first = hist[0];
  const wentThroughManager = hist.some((h) => h.toStatus === MANAGER_STAGE) || status === MANAGER_STAGE;
  const escalated = !wentThroughManager && /no active department manager|no manager/i.test(`${first?.reason || ''} ${booking.bypassReason || ''}`);
  const showManager = wentThroughManager || escalated;

  const steps = [];
  steps.push({
    key: 'submit', name: 'Submitted', state: 'done',
    actor: booking.requesterName || booking.requester || actorOf(first), at: booking.createdAt || first?.changedAt,
  });

  const closedEarly = ['Cancelled', 'Expired'].includes(status);

  if (showManager) {
    const validated = hist.find((h) => h.fromStatus === MANAGER_STAGE && FINAL_STAGE.includes(h.toStatus));
    const rejected = hist.find((h) => h.toStatus === 'Rejected by Manager');
    if (escalated) {
      steps.push({ key: 'manager', name: 'Manager validation', state: 'skipped', meta: 'Skipped: no manager assigned' });
    } else if (validated) {
      steps.push({ key: 'manager', name: 'Manager validation', state: 'done', actor: actorOf(validated) || booking.validatedBy, at: validated.changedAt, note: validated.reason });
    } else if (rejected) {
      steps.push({ key: 'manager', name: 'Manager validation', state: 'rejected', meta: 'Rejected', actor: actorOf(rejected), at: rejected.changedAt, note: rejected.reason || booking.declineReason });
    } else if (status === MANAGER_STAGE) {
      steps.push({ key: 'manager', name: 'Manager validation', state: 'current', meta: booking.departmentManager ? `Waiting for ${booking.departmentManager}` : 'Waiting for the manager' });
    } else if (status === 'Revision Requested') {
      steps.push({ key: 'manager', name: 'Manager validation', state: 'current', meta: 'Revision requested', note: booking.managerNotes });
    } else {
      steps.push({ key: 'manager', name: 'Manager validation', state: closedEarly ? 'skipped' : 'pending' });
    }
  }

  const managerRejected = status === 'Rejected by Manager';
  const decision = [...hist].reverse().find((h) => ['Approved', 'Declined'].includes(h.toStatus) && h.fromStatus !== 'Reschedule Proposed')
    || [...hist].reverse().find((h) => ['Approved', 'Declined'].includes(h.toStatus));
  const atFinal = FINAL_STAGE.includes(status);
  if (managerRejected || (showManager && status === MANAGER_STAGE)) {
    steps.push({ key: 'final', name: 'Reviewing Officer decision', state: managerRejected ? 'skipped' : 'pending' });
  } else if (decision) {
    steps.push({ key: 'final', name: 'Reviewing Officer decision', state: decision.toStatus === 'Declined' ? 'rejected' : 'done', actor: actorOf(decision) || booking.decidedBy, at: decision.changedAt, note: decision.reason });
  } else if (atFinal || status === 'Reschedule Proposed' || (status === 'Revision Requested' && !showManager)) {
    steps.push({ key: 'final', name: 'Reviewing Officer decision', state: 'current', meta: status === 'Revision Requested' ? 'Revision requested' : 'Waiting for an independent Reviewing Officer' });
  } else {
    steps.push({ key: 'final', name: 'Reviewing Officer decision', state: closedEarly ? 'skipped' : 'pending' });
  }

  const outcomeMap = {
    Approved: ['Approved', 'done'], Rescheduled: ['Rescheduled', 'done'], Completed: ['Completed', 'done'],
    Declined: ['Declined', 'rejected'], 'Rejected by Manager': ['Rejected', 'rejected'],
    Cancelled: ['Cancelled', 'skipped'], Expired: ['Expired', 'skipped'], 'No-Show': ['No-show', 'rejected'],
    'Reschedule Proposed': ['Reschedule proposed', 'current'],
  };
  const [oName, oState] = outcomeMap[status] || ['Approved or declined', 'pending'];
  const outcomeAt = oState === 'pending' ? undefined : (status === 'Cancelled' ? booking.updatedAt : decision?.changedAt || booking.decidedAt || booking.updatedAt);
  steps.push({
    key: 'outcome', name: oName, state: oState, at: outcomeAt,
    meta: status === 'Reschedule Proposed' ? 'Waiting for the requester' : (status === 'Cancelled' && booking.cancelReason ? booking.cancelReason : undefined),
  });
  return steps;
}

const MARK = { done: '✓', rejected: '✕', skipped: '–', pending: '', current: '' };

/** Compact vertical progress list (fits a narrow side panel). */
export function approvalProgress(booking) {
  const steps = approvalSteps(booking);
  return `<ol class="vsteps" aria-label="Approval progress">${steps.map((s, i) => `
    <li class="is-${s.state}" ${s.state === 'current' ? 'aria-current="step"' : ''}>
      <span class="vs-dot" aria-hidden="true">${MARK[s.state] || i + 1}</span>
      <div class="vs-body">
        <div class="vs-name">${escapeHtml(s.name)}<span class="sr-only"> — ${s.state}</span></div>
        ${s.actor || s.at ? `<div class="vs-meta">${s.actor ? escapeHtml(s.actor) : ''}${s.actor && s.at ? ' · ' : ''}${s.at ? escapeHtml(formatDateTime(s.at)) : ''}</div>` : ''}
        ${s.meta ? `<div class="vs-meta">${escapeHtml(s.meta)}</div>` : ''}
        ${s.note ? `<div class="vs-note">${escapeHtml(s.note)}</div>` : ''}
      </div>
    </li>`).join('')}</ol>`;
}

const TONE = {
  Approved: 'green', Completed: 'gray', Rescheduled: '', 'Reschedule Proposed': '',
  Declined: 'red', 'Rejected by Manager': 'red', 'No-Show': 'red',
  Cancelled: 'gray', Expired: 'gray',
  'Pending Manager Validation': 'amber', 'Pending HR Decision': 'amber', 'Manager Validated': 'amber', 'Revision Requested': 'amber',
};
const LABEL = { 'Pending HR Decision': 'Sent for Reviewing Officer decision', 'Pending Manager Validation': 'Sent for manager validation', 'Manager Validated': 'Sent for Reviewing Officer decision' };

/** A history note split into lines; "| Reason: ..." parts are highlighted so a comment never reads as one long sentence. */
function noteHtml(reason) {
  return String(reason).split(/\s\|\s/).map((part) => {
    const m = part.match(/^(Reason|Note to reviewer):\s*([\s\S]*)$/);
    return m ? `<p class="note flag"><b>${escapeHtml(m[1])}</b>${escapeHtml(m[2])}</p>` : `<p class="note">${escapeHtml(part)}</p>`;
  }).join('');
}

function eventLabel(h) {
  if (!h.fromStatus) return 'Request submitted';
  if (/^EMERGENCY OVERRIDE/i.test(h.reason || '')) return h.toStatus === 'Cancelled' ? 'Emergency override: booking cancelled' : 'Emergency override: booking edited';
  if (/^Revised and resubmitted/i.test(h.reason || '')) return 'Revised and resubmitted by the requester';
  if (h.fromStatus === MANAGER_STAGE && FINAL_STAGE.includes(h.toStatus)) return 'Validated by manager';
  if (h.fromStatus === 'Reschedule Proposed' && h.toStatus === 'Rescheduled') return 'Reschedule accepted';
  if (h.fromStatus === 'Reschedule Proposed') return `Reschedule declined — back to ${h.toStatus}`;
  if (h.toStatus === 'Reschedule Proposed') return 'New schedule proposed';
  if (h.toStatus === 'Approved') return 'Approved';
  return LABEL[h.toStatus] || h.toStatus || 'Update';
}

/** Full audit trail, oldest first, with who did what and when. */
export function timeline(booking) {
  const hist = sortedHistory(booking);
  if (!hist.length) return '<p class="muted" style="margin:0">No history has been recorded yet.</p>';
  return `<ul class="tl" aria-label="Booking history">${hist.map((h) => `
    <li>
      <span class="dot ${TONE[h.toStatus] ?? ''}"></span>
      <div class="head"><span class="what">${escapeHtml(eventLabel(h))}</span><span class="when">${escapeHtml(formatDateTime(h.changedAt))}</span></div>
      <div class="who">${escapeHtml(actorOf(h) || 'System')}</div>
      ${h.reason ? noteHtml(h.reason) : ''}
    </li>`).join('')}</ul>`;
}

/** Only the rescheduling part of the history. */
export function rescheduleHistory(booking) {
  const hist = sortedHistory(booking).filter((h) => h.toStatus === 'Reschedule Proposed' || h.fromStatus === 'Reschedule Proposed');
  if (!hist.length) return '';
  return `<ul class="tl">${hist.map((h) => `
    <li><span class="dot ${h.toStatus === 'Reschedule Proposed' ? '' : h.toStatus === 'Rescheduled' ? 'green' : 'amber'}"></span>
      <div class="head"><span class="what">${escapeHtml(eventLabel(h))}</span><span class="when">${escapeHtml(formatDateTime(h.changedAt))}</span></div>
      <div class="who">${escapeHtml(actorOf(h) || 'System')}</div>${h.reason ? `<p class="note">${escapeHtml(h.reason)}</p>` : ''}</li>`).join('')}</ul>`;
}
