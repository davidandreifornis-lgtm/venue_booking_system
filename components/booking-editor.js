/**
 * Full booking editor, used for both:
 *   mode 'revision' - the requester edits the WHOLE request after a revision was requested, then resubmits it
 *   mode 'override' - a Reviewing Officer / Administrator changes (or cancels) an approved booking in an emergency
 *
 * Everything on the original booking form can be changed: title, category, purpose, attendees, department, venue,
 * date and time, equipment with quantities, and special requirements. A live "What will change" list shows the
 * differences before anything is sent; the server records the same differences in the booking's change log.
 */

import { escapeHtml as h } from '../js/utils.js';
import { openModal, closeModal } from './modal.js';
import { toast } from './toast.js';
import { mountAvailabilityPicker } from './availability-picker.js';

const CATEGORIES = ['Meeting', 'Training', 'Conference', 'Workshop', 'Social', 'Other'];

// ---------------------------------------------------------------- pure helpers (unit tested)

const norm = (v) => (v == null ? '' : String(v).replace(/\s+/g, ' ').trim());
const hhmm = (t) => String(t || '').slice(0, 5);
const reqKey = (list) => (list || []).map((r) => `${r.name}${Number(r.quantity) > 1 ? ` ×${r.quantity}` : ''}`).sort((a, b) => a.localeCompare(b)).join(', ');

/**
 * Differences between the original booking and the form state, in the same order and wording the server uses.
 * @returns {{key:string,label:string,old:string,new:string}[]}
 */
export function diffBooking(orig, cur) {
  const out = [];
  const add = (key, label, o, n) => { if (norm(o) !== norm(n)) out.push({ key, label, old: norm(o) || 'none', new: norm(n) || 'none' }); };
  add('title', 'Event title', orig.title, cur.title);
  add('eventType', 'Category', orig.eventType, cur.eventType);
  add('purpose', 'Purpose', orig.purpose, cur.purpose);
  add('attendees', 'Attendees', orig.attendees, cur.attendees);
  add('department', 'Department', orig.department, cur.departmentName);
  add('venue', 'Venue', orig.venueName, cur.venueName);
  add('date', 'Date', orig.date, cur.date);
  add('time', 'Time', `${hhmm(orig.startTime)}–${hhmm(orig.endTime)}`, cur.startTime ? `${hhmm(cur.startTime)}–${hhmm(cur.endTime)}` : '');
  add('equipment', 'Equipment / services', reqKey(orig.requirements), reqKey(cur.requirements));
  add('remarks', 'Special requirements', orig.additionalRequirements, cur.additionalRequirements);
  return out;
}

// ---------------------------------------------------------------- editor

/**
 * @param {{booking:object, mode:'revision'|'override', onDone?:(result:any)=>void}} o
 * `submit` is injected so this module needs no API knowledge: (payload) => Promise.
 */
export async function openBookingEditor({ booking, mode, submit, onDone }) {
  const isOv = mode === 'override';
  const api = await import('../js/api.js');
  const [venuesRaw, depts, options] = await Promise.all([
    api.getVenues().catch(() => []),
    api.getDepartments().catch(() => []),
    api.getRequirementOptions().catch(() => []),
  ]);
  const venues = (Array.isArray(venuesRaw) ? venuesRaw : venuesRaw?.items || []).filter((v) => v.isActive !== false || String(v.id) === String(booking.venueId));
  const deptList = (Array.isArray(depts) ? depts : depts?.items || []).filter((d) => d.isActive !== false || String(d.id) === String(booking.departmentId));
  const reqOptions = Array.isArray(options) ? options : [];

  const state = {
    venueId: String(booking.venueId),
    date: booking.date, startTime: hhmm(booking.startTime), endTime: hhmm(booking.endTime),
    reqAvail: null, reqSeq: 0,
  };
  const chosen = new Map((booking.requirements || []).map((r) => [String(r.optionId), Number(r.quantity) || 1]));

  const venueOpts = venues.map((v) => `<option value="${v.id}" ${String(v.id) === state.venueId ? 'selected' : ''}>${h(v.name)}${v.capacity != null ? ` (capacity ${v.capacity})` : ''}</option>`).join('')
    || `<option value="${h(booking.venueId)}" selected>${h(booking.venueName || 'Current venue')}</option>`;
  const deptOpts = deptList.length
    ? deptList.map((d) => `<option value="${d.id}" ${String(d.id) === String(booking.departmentId) ? 'selected' : ''}>${h(d.name)}</option>`).join('')
    : `<option value="${h(booking.departmentId ?? '')}" selected>${h(booking.department || 'Current department')}</option>`;
  const catOpts = ['<option value="">Select…</option>', ...CATEGORIES.map((c) => `<option ${booking.eventType === c ? 'selected' : ''}>${c}</option>`)].join('');

  const intro = isOv
    ? `<div class="notice warn"><div><b>Emergency override.</b> Changes apply immediately and the requester is notified. Every change and your reason are saved in the booking's record.</div></div>`
    : `<p class="muted" style="margin:0 0 6px">Change anything that needs fixing, then resubmit. The same rules as a new request apply, and your changes are recorded for the reviewer.</p>`;

  const el = openModal({
    title: isOv ? 'Emergency override' : 'Edit and resubmit',
    xl: true,
    bodyHtml: `${intro}
      <p id="ed-err" class="form-error hidden" role="alert"></p>
      ${isOv ? `<div class="ed-sec" style="margin-top:6px">What do you want to do?</div>
        <div class="form-row cols-2">
          <label class="check"><input type="radio" name="ed-mode" value="edit" checked /> <span><b>Edit or move the booking</b><span class="muted" style="display:block;font-size:.78rem">Change any detail. The requester keeps the booking.</span></span></label>
          <label class="check"><input type="radio" name="ed-mode" value="cancel" /> <span><b>Cancel the booking</b><span class="muted" style="display:block;font-size:.78rem">The venue is freed at once.</span></span></label>
        </div>` : ''}
      <div id="ed-fields">
        <div class="ed-sec">Event</div>
        <div class="form-grid">
          <div class="span-2"><span class="form-label">Event title</span><input id="ed-title" class="form-control" maxlength="200" value="${h(booking.title || '')}" /></div>
          <div><span class="form-label">Category</span><select id="ed-type" class="form-control">${catOpts}</select></div>
          <div><span class="form-label">Attendees</span><input id="ed-att" type="number" min="1" class="form-control" value="${Number(booking.attendees) || 1}" /><span id="ed-cap" class="form-hint"></span></div>
          <div class="span-2"><span class="form-label">Purpose</span><textarea id="ed-purpose" class="form-control" rows="2" maxlength="500">${h(booking.purpose || '')}</textarea></div>
          <div><span class="form-label">Department</span><select id="ed-dept" class="form-control">${deptOpts}</select></div>
          <div><span class="form-label">Venue</span><select id="ed-venue" class="form-control">${venueOpts}</select></div>
        </div>
        <div class="ed-sec">Date and time</div>
        ${isOv ? `<label class="check" style="margin-bottom:8px"><input type="checkbox" id="ed-auto" /> <span>Let the system pick the nearest free time at the current venue</span></label>` : ''}
        <div id="ed-picker"></div>
        <p id="ed-sched" class="form-hint"></p>
        <div class="ed-sec">Equipment and services</div>
        <div id="ed-reqs" class="ed-reqs"></div>
        <div class="ed-sec">Special requirements</div>
        <textarea id="ed-remarks" class="form-control" rows="2" maxlength="1000" placeholder="Anything else the venue team should know">${h(booking.additionalRequirements || '')}</textarea>
      </div>
      ${isOv ? `<div id="ed-take" class="hidden">
        <div class="ed-sec">Use the freed time yourself (optional)</div>
        <label class="check"><input type="checkbox" id="ed-take-on" /> <span>Book the original time for me right after</span></label>
        <div id="ed-take-box" class="form-grid hidden" style="margin-top:8px">
          <div class="span-2"><span class="form-label">What is the venue needed for?</span><input id="ed-take-purpose" class="form-control" maxlength="500" /></div>
          <div><span class="form-label">Attendees</span><input id="ed-take-att" type="number" min="1" value="1" class="form-control" /></div>
        </div></div>` : ''}
      <div class="ed-diff" id="ed-diff"><h4>What will change</h4><div id="ed-diff-list" class="muted">Nothing yet.</div></div>
      <div class="ed-sec">${isOv ? 'Reason (required, shown to the requester)' : 'Note to the reviewer (optional)'}</div>
      <textarea id="ed-reason" class="form-control" rows="2" maxlength="${isOv ? 500 : 900}" placeholder="${isOv ? 'Why is this change necessary?' : 'Briefly explain what you changed'}"></textarea>`,
    footerHtml: `<button type="button" class="btn btn-outline" data-cancel>Cancel</button>
      <button type="button" class="btn ${isOv ? 'btn-danger' : 'btn-primary'}" id="ed-submit">${isOv ? 'Apply override' : 'Resubmit request'}</button>`,
  });

  const $ = (id) => el.querySelector(`#${id}`);
  const errBox = $('ed-err');
  const showErr = (m) => { errBox.textContent = m || ''; errBox.classList.toggle('hidden', !m); if (m) errBox.scrollIntoView({ block: 'nearest' }); };
  el.querySelector('[data-cancel]').addEventListener('click', closeModal);
  const venueById = (id) => venues.find((v) => String(v.id) === String(id));
  const modeNow = () => (isOv ? el.querySelector('input[name="ed-mode"]:checked').value : 'edit');

  // ---- equipment
  const reqBox = $('ed-reqs');
  function renderReqs() {
    reqBox.innerHTML = reqOptions.length ? reqOptions.map((o) => {
      const a = state.reqAvail?.get(o.id);
      const limited = !!a && a.total != null;
      const left = limited ? a.available : null;
      const isChosen = chosen.has(String(o.id));
      const out = limited && left <= 0 && !isChosen;
      const cap = limited ? Math.max(1, Math.min(o.maxQuantity, isChosen ? Math.max(left, chosen.get(String(o.id))) : left)) : (o.maxQuantity || 1);
      const note = limited ? (out ? 'Not available at this time' : `${left} of ${a.total} available`) : '';
      return `<label class="check" style="border:1px solid var(--border);border-radius:var(--radius-sm);padding:8px 10px;${out ? 'opacity:.55' : ''}">
        <input type="checkbox" class="ed-req" value="${o.id}" ${isChosen ? 'checked' : ''} ${out ? 'disabled' : ''} />
        <span style="flex:1;min-width:0"><b style="font-weight:600">${h(o.name)}</b>${note ? `<span style="display:block;font-size:.76rem;color:${out ? 'var(--danger)' : 'var(--blue-600)'}">${h(note)}</span>` : ''}</span>
        ${cap > 1 ? `<input type="number" class="form-control ed-qty" min="1" max="${cap}" value="${Math.min(chosen.get(String(o.id)) || 1, cap)}" data-id="${o.id}" style="width:64px;height:30px" aria-label="Quantity for ${h(o.name)}" />` : ''}
      </label>`;
    }).join('') : '<p class="muted">No equipment options are configured.</p>';
    reqBox.querySelectorAll('.ed-req').forEach((c) => c.addEventListener('change', () => {
      if (c.checked) chosen.set(c.value, Number(reqBox.querySelector(`.ed-qty[data-id="${c.value}"]`)?.value) || 1); else chosen.delete(c.value);
      refresh();
    }));
    reqBox.querySelectorAll('.ed-qty').forEach((q) => q.addEventListener('change', () => {
      q.value = Math.max(1, Math.min(Number(q.value) || 1, Number(q.max)));
      if (chosen.has(q.dataset.id)) chosen.set(q.dataset.id, Number(q.value));
      refresh();
    }));
  }
  let availTimer;
  function loadReqAvail() {
    clearTimeout(availTimer);
    availTimer = setTimeout(async () => {
      const seq = ++state.reqSeq;
      if (!state.venueId || !state.date || !state.startTime || !state.endTime) { state.reqAvail = null; renderReqs(); return; }
      try {
        const list = await api.getRequirementAvailability({ venueId: state.venueId, date: state.date, startTime: state.startTime, endTime: state.endTime, exclude: booking.id });
        if (seq !== state.reqSeq) return;
        state.reqAvail = new Map(list.map((a) => [a.optionId, a]));
      } catch { if (seq !== state.reqSeq) return; state.reqAvail = null; }
      renderReqs();
    }, 250);
  }

  // ---- current form state, and the live "what will change" list
  const current = () => ({
    title: $('ed-title').value, eventType: $('ed-type').value, purpose: $('ed-purpose').value, attendees: $('ed-att').value,
    departmentName: $('ed-dept').selectedOptions[0]?.textContent || booking.department,
    venueName: venueById(state.venueId)?.name || booking.venueName,
    date: state.date, startTime: state.startTime, endTime: state.endTime,
    requirements: [...chosen.entries()].map(([id, quantity]) => ({ name: reqOptions.find((o) => String(o.id) === id)?.name || (booking.requirements || []).find((r) => String(r.optionId) === id)?.name || 'Item', quantity })),
    additionalRequirements: $('ed-remarks').value,
  });
  function refresh() {
    const box = $('ed-diff-list');
    if (modeNow() === 'cancel') { box.innerHTML = '<b>The booking will be cancelled.</b>'; $('ed-take').classList.remove('hidden'); return; }
    const auto = isOv && $('ed-auto').checked;
    const changes = diffBooking(booking, current());
    const slotChanged = changes.some((c) => ['venue', 'date', 'time'].includes(c.key));
    $('ed-take').classList?.toggle('hidden', !(isOv && (slotChanged || auto)));
    if (auto) { box.innerHTML = 'The booking will move to the nearest free time at the current venue.'; return; }
    box.innerHTML = changes.length
      ? `<ul>${changes.map((c) => `<li><b>${h(c.label)}:</b> <span class="dm-old">${h(c.old)}</span> → <span class="dm-new">${h(c.new)}</span></li>`).join('')}</ul>`
      : 'Nothing yet. Change a detail above.';
    $('ed-sched').textContent = state.startTime ? `Selected: ${state.date}, ${state.startTime} – ${state.endTime}` : 'Pick a date and time.';
  }
  const capHint = () => {
    const v = venueById(state.venueId); const n = Number($('ed-att').value) || 0;
    $('ed-cap').textContent = v?.capacity != null ? `Capacity ${v.capacity}${n > v.capacity ? ' — too many attendees' : ''}` : '';
  };

  // ---- schedule picker (the booking's own slot counts as free)
  const picker = mountAvailabilityPicker($('ed-picker'), {
    excludeId: booking.id,
    onChange: ({ date, startTime, endTime, complete }) => {
      state.date = date || state.date;
      if (complete) { state.startTime = startTime; state.endTime = endTime; } else { state.startTime = ''; state.endTime = ''; }
      loadReqAvail(); refresh();
    },
  });
  picker.setVenue(state.venueId).then(() => picker.select({ date: booking.date, startTime: state.startTime, endTime: state.endTime })).catch(() => {});

  $('ed-venue').addEventListener('change', () => {
    state.venueId = $('ed-venue').value; state.startTime = ''; state.endTime = '';
    picker.setVenue(state.venueId); capHint(); loadReqAvail(); refresh();
  });
  ['ed-title', 'ed-type', 'ed-purpose', 'ed-att', 'ed-dept', 'ed-remarks'].forEach((id) => $(id).addEventListener('input', () => { capHint(); refresh(); }));
  if (isOv) {
    $('ed-auto').addEventListener('change', () => { $('ed-picker').classList.toggle('hidden', $('ed-auto').checked); refresh(); });
    el.querySelectorAll('input[name="ed-mode"]').forEach((r) => r.addEventListener('change', () => {
      $('ed-fields').classList.toggle('hidden', modeNow() === 'cancel'); refresh();
    }));
    $('ed-take-on').addEventListener('change', () => $('ed-take-box').classList.toggle('hidden', !$('ed-take-on').checked));
  }
  renderReqs(); loadReqAvail(); capHint(); refresh();

  // ---- submit
  $('ed-submit').addEventListener('click', async () => {
    showErr('');
    const reason = $('ed-reason').value.trim();
    if (isOv && !reason) return showErr('A reason is required for an emergency override.');
    const btn = $('ed-submit');
    let payload;
    if (modeNow() === 'cancel') {
      payload = { mode: 'cancel', reason };
      if ($('ed-take-on')?.checked) { payload.takeOver = true; payload.takePurpose = $('ed-take-purpose').value.trim(); payload.takeAttendees = Number($('ed-take-att').value) || 1; }
    } else {
      const cur = current();
      const auto = isOv && $('ed-auto').checked;
      if (!auto && !state.startTime) return showErr('Pick a date and a start and end time.');
      if (!cur.purpose.trim()) return showErr('Purpose is required.');
      if (!(Number(cur.attendees) >= 1)) return showErr('Attendees must be at least 1.');
      payload = {
        title: cur.title.trim(), eventType: cur.eventType, purpose: cur.purpose.trim(), attendees: Number(cur.attendees),
        departmentId: Number($('ed-dept').value) || undefined, venueId: Number(state.venueId),
        additionalRequirements: cur.additionalRequirements.trim(),
        requirements: [...chosen.entries()].map(([optionId, quantity]) => ({ optionId: Number(optionId), quantity })),
        ...(auto ? { autoSlot: true } : { date: state.date, startTime: state.startTime, endTime: state.endTime }),
        reason, note: reason,
      };
      if (isOv) {
        payload.mode = 'edit';
        if ($('ed-take-on')?.checked && !$('ed-take').classList.contains('hidden')) {
          payload.takeOver = true; payload.takePurpose = $('ed-take-purpose').value.trim(); payload.takeAttendees = Number($('ed-take-att').value) || 1;
        }
      }
      if (!auto && !diffBooking(booking, cur).length && !isOv) {
        // A revision may be resubmitted unchanged; the record will say so.
      } else if (!auto && !diffBooking(booking, cur).length) {
        return showErr('Nothing was changed. Edit a detail, or choose "Cancel the booking".');
      }
    }
    btn.disabled = true;
    try {
      const res = await submit(payload);
      closeModal();
      toast(isOv ? 'Override applied and documented.' : 'Request resubmitted. Your changes were recorded.', 'success');
      onDone?.(res);
    } catch (err) {
      btn.disabled = false;
      showErr(err.message || 'Something went wrong.');
    }
  });
  return el;
}
