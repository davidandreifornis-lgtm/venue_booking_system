/**
 * Availability picker: month date picker + labelled time-slot grid for ONE venue.
 *
 * Data comes from GET /venues/:id/availability (the same rules the backend enforces: lead days, buffer,
 * step, duration limits, venue hours, closed days, blocked periods, other reservations). This UI only helps
 * people pick a valid slot; the backend re-validates everything when the request is submitted.
 *
 * Pure helpers (toMin, toHHMM, fmtDuration, computeSlots, durationChoices, freeHoursInRange) are exported so they
 * can be unit-tested without a browser.
 */

import { getVenueAvailability } from '../js/api.js';
import { escapeHtml, formatTime } from '../js/utils.js';

const pad = (n) => String(n).padStart(2, '0');
export const toMin = (t) => {
  const [h, m] = String(t).split(':');
  return Number(h) * 60 + Number(m || 0);
};
export const toHHMM = (m) => `${pad(Math.floor(m / 60))}:${pad(m % 60)}`;
const ymd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
const parseYmd = (s) => new Date(Number(s.slice(0, 4)), Number(s.slice(5, 7)) - 1, Number(s.slice(8, 10)));
const fmtMin = (m) => formatTime(toHHMM(m));

/** 30 -> "30 min", 60 -> "1 hr", 90 -> "1 hr 30 min" */
export function fmtDuration(min) {
  const h = Math.floor(min / 60);
  const r = min % 60;
  if (!h) return `${r} min`;
  return r ? `${h} hr ${r} min` : `${h} hr${h > 1 ? 's' : ''}`;
}

const overlaps = (s1, e1, s2, e2) => s1 < e2 && e1 > s2;

/**
 * One row per time step for a day.
 *   state: 'free' | 'booked' | 'blackout' | 'buffer' | 'off' (outside hours / closed) | 'past'
 *   maxEnd: the latest minute a booking that STARTS on this row may end.
 *   pending: another request (not yet approved) wants this slot; informational, does not block.
 *
 * @param cfg        availability.config
 * @param day        { open, close, closed } venue window for the day (falls back to cfg.opens/closes)
 * @param bookings   [{start,end}] reservations that hold the slot
 * @param blackouts  [{start,end}] blocked periods (no buffer applies)
 * @param pending    [{start,end}] informational
 */
export function computeSlots(cfg, day, bookings = [], blackouts = [], pending = [], { isToday = false, nowMin = 0 } = {}) {
  const step = cfg.stepMinutes;
  const buf = cfg.bufferMinutes;
  const gridOpen = toMin(cfg.opens);
  const gridClose = toMin(cfg.closes);
  const open = day?.open ? Math.max(gridOpen, toMin(day.open)) : gridOpen;
  const close = day?.close ? Math.min(gridClose, toMin(day.close)) : gridClose;
  const closedAllDay = !!day?.closed || open >= close;
  const minD = Math.ceil(cfg.minDuration / step) * step;

  const bk = bookings.map((b) => ({ s: toMin(b.start), e: toMin(b.end) })).sort((a, b) => a.s - b.s);
  const bo = blackouts.map((b) => ({ s: toMin(b.start), e: toMin(b.end) })).sort((a, b) => a.s - b.s);
  const pd = pending.map((b) => ({ s: toMin(b.start), e: toMin(b.end) }));

  const rows = [];
  for (let t = gridOpen; t < gridClose; t += step) {
    const end = t + step;
    const hasPending = pd.some((p) => overlaps(t, end, p.s, p.e));
    if (closedAllDay || t < open || end > close) { rows.push({ t, end, state: 'off', maxEnd: t, pending: false }); continue; }
    if (bo.some((b) => overlaps(t, end, b.s, b.e))) { rows.push({ t, end, state: 'blackout', maxEnd: t, pending: false }); continue; }
    if (bk.some((b) => overlaps(t, end, b.s, b.e))) { rows.push({ t, end, state: 'booked', maxEnd: t, pending: false }); continue; }
    if (isToday && t <= nowMin) { rows.push({ t, end, state: 'past', maxEnd: t, pending: false }); continue; }

    const prevEnd = Math.max(-Infinity, ...bk.filter((b) => b.e <= t).map((b) => b.e));
    const nextBk = bk.find((b) => b.s > t);
    const nextBo = bo.find((b) => b.s > t);
    const maxEnd = Math.min(close, nextBk ? nextBk.s - buf : close, nextBo ? nextBo.s : close);
    const startable = t >= prevEnd + buf && maxEnd - t >= minD;
    rows.push({ t, end, state: startable ? 'free' : 'buffer', maxEnd, pending: hasPending });
  }
  return rows;
}

/** Allowed durations (minutes) for a start minute, given the latest permitted end. */
export function durationChoices(cfg, startMin, maxEnd) {
  const step = cfg.stepMinutes;
  const first = Math.ceil(cfg.minDuration / step) * step;
  const out = [];
  for (let d = first; d <= cfg.maxDuration && startMin + d <= maxEnd; d += step) out.push(d);
  return out;
}

/** Free (bookable) hours across a set of days, for the "how busy is this venue" hint on venue cards. */
export function freeHoursInRange(cfg, days, blocks, from, to) {
  let free = 0;
  for (let d = parseYmd(from); ymd(d) <= to; d.setDate(d.getDate() + 1)) {
    const key = ymd(d);
    const rule = days?.[key];
    if (rule?.closed) continue;
    const rows = computeSlots(cfg, rule, (blocks || []).filter((b) => b.date === key), [], []);
    free += rows.filter((r) => r.state === 'free').length * cfg.stepMinutes;
  }
  return Math.round((free / 60) * 10) / 10;
}

export function mountAvailabilityPicker(root, { onChange, onError, excludeId = null } = {}) {
  const st = {
    venueId: null,
    cfg: null,
    month: null, // first day of the visible month
    days: {}, // date -> venue window
    blocks: {}, // date -> [bookings]
    pending: {}, // date -> [pending]
    blackouts: {}, // date -> [blackouts]
    loaded: new Set(),
    date: null,
    start: null,
    end: null,
    loading: false,
    error: '',
    msg: '',
    seq: 0,
  };

  const monthKey = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}`;
  const today = () => ymd(new Date());

  async function loadMonth(m, force = false) {
    if (!st.venueId) return;
    const key = monthKey(m);
    if (!force && st.loaded.has(key)) return;
    const from = ymd(new Date(m.getFullYear(), m.getMonth(), 1));
    const to = ymd(new Date(m.getFullYear(), m.getMonth() + 1, 0));
    const seq = ++st.seq;
    st.loading = true;
    st.error = '';
    render();
    try {
      const data = await getVenueAvailability(st.venueId, from, to, excludeId);
      if (seq !== st.seq) return; // venue changed while loading
      st.cfg = data.config;
      for (const k of Object.keys(st.blocks)) if (k.startsWith(key)) delete st.blocks[k];
      for (const k of Object.keys(st.pending)) if (k.startsWith(key)) delete st.pending[k];
      for (const k of Object.keys(st.blackouts)) if (k.startsWith(key)) delete st.blackouts[k];
      (data.blocks || []).forEach((b) => (st.blocks[b.date] ||= []).push(b));
      (data.pending || []).forEach((b) => (st.pending[b.date] ||= []).push(b));
      (data.blackouts || []).forEach((b) => (st.blackouts[b.date] ||= []).push(b));
      Object.assign(st.days, data.days || {});
      st.loaded.add(key);
    } catch (err) {
      if (seq !== st.seq) return;
      st.error = err.message || 'Could not load availability.';
      onError?.(err);
    } finally {
      if (seq === st.seq) st.loading = false;
    }
  }

  function dayInfo(date) {
    const rule = st.days[date] || { open: st.cfg?.opens, close: st.cfg?.closes, closed: false };
    return rule;
  }

  function rowsFor(date) {
    if (!st.cfg || !date) return [];
    const isToday = date === st.cfg.today;
    const now = new Date();
    return computeSlots(
      st.cfg,
      dayInfo(date),
      st.blocks[date] || [],
      st.blackouts[date] || [],
      st.pending[date] || [],
      { isToday, nowMin: now.getHours() * 60 + now.getMinutes() }
    );
  }

  function dateProblem(date) {
    const c = st.cfg;
    if (!c) return '';
    if (date < c.minDate) {
      return c.leadDays > 0
        ? `Bookings need at least ${c.leadDays} day${c.leadDays > 1 ? 's' : ''} notice. The earliest date is ${fmtDate(c.minDate)}.`
        : 'This date has already passed.';
    }
    if (date > c.maxDate) return `Bookings can only be made up to ${fmtDate(c.maxDate)}.`;
    const d = dayInfo(date);
    if (d.closed) return d.reason || 'The venue is closed on this day.';
    return '';
  }

  const fmtDate = (s) => parseYmd(s).toLocaleDateString(undefined, { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' });

  function emit() {
    const complete = !!(st.date && st.start != null && st.end != null);
    onChange?.({
      date: st.date || '',
      startTime: complete ? toHHMM(st.start) : '',
      endTime: complete ? toHHMM(st.end) : '',
      complete,
    });
  }

  function clearTimes() { st.start = null; st.end = null; st.msg = ''; }

  function pickDate(date) {
    st.date = date;
    clearTimes();
    emit();
    render();
  }

  function clickSlot(t) {
    const rows = rowsFor(st.date);
    const row = rows.find((r) => r.t === t);
    if (!row) return;
    st.msg = '';
    const hasStart = st.start != null && st.end != null;
    // Extend/shrink: clicking a later slot after a start sets the end (if the whole range is bookable).
    if (hasStart && t >= st.start && t === st.start) { clearTimes(); emit(); render(); return; }
    if (st.start != null && t >= st.start && row.state !== 'off') {
      const startRow = rows.find((r) => r.t === st.start);
      const end = t + st.cfg.stepMinutes;
      const between = rows.filter((r) => r.t >= st.start && r.t < end);
      // Every step in the range must be bookable (free, or a short tail the start row already allows).
      const clean = between.every((r) => r.state === 'free' || r.state === 'buffer');
      if (end <= startRow.maxEnd && clean && end - st.start <= st.cfg.maxDuration && end - st.start >= st.cfg.minDuration) {
        st.end = end; emit(); render(); return;
      }
      if (end - st.start > st.cfg.maxDuration) {
        st.msg = `The longest booking is ${fmtDuration(st.cfg.maxDuration)}.`;
        render(); return;
      }
      if (row.state !== 'free') {
        st.msg = 'Part of that range is not available. Pick a shorter time.';
        render(); return;
      }
    }
    if (row.state !== 'free') return;
    // New start: default to 1 hour (or the longest that fits)
    const choices = durationChoices(st.cfg, t, row.maxEnd);
    if (!choices.length) { st.msg = 'No valid duration starts at this time.'; render(); return; }
    const preferred = choices.includes(60) ? 60 : choices[0];
    st.start = t;
    st.end = t + preferred;
    emit();
    render();
  }

  function render() {
    if (!st.venueId) {
      root.innerHTML = '<div class="notice info">Choose a venue first to see when it is available.</div>';
      return;
    }
    if (st.error) {
      root.innerHTML = `<div class="notice error">${escapeHtml(st.error)} <button type="button" class="btn btn-outline btn-sm" data-retry style="margin-left:auto">Retry</button></div>`;
      root.querySelector('[data-retry]')?.addEventListener('click', () => refresh());
      return;
    }
    if (!st.cfg) {
      root.innerHTML = '<div class="loading-row"><span class="spinner"></span> Loading availability…</div>';
      return;
    }
    const m = st.month;
    const first = new Date(m.getFullYear(), m.getMonth(), 1);
    const lead = first.getDay();
    const dim = new Date(m.getFullYear(), m.getMonth() + 1, 0).getDate();
    let cells = '';
    for (let i = 0; i < lead; i++) cells += '<td></td>';
    for (let d = 1; d <= dim; d++) {
      const date = ymd(new Date(m.getFullYear(), m.getMonth(), d));
      const problem = dateProblem(date);
      const info = dayInfo(date);
      const cls = [
        date === st.date ? 'is-selected' : '',
        date === st.cfg.today ? 'is-today' : '',
        (st.blocks[date] || []).length ? 'has-res' : '',
      ].filter(Boolean).join(' ');
      const label = `${fmtDate(date)}${problem ? ' — ' + problem : ''}${info.closed ? ' (closed)' : ''}`;
      cells += `<td><button type="button" class="${cls}" data-date="${date}" ${problem ? 'disabled' : ''} title="${escapeHtml(label)}" aria-label="${escapeHtml(label)}">${d}</button></td>`;
      if ((lead + d) % 7 === 0 && d < dim) cells += '</tr><tr>';
    }
    const monthTitle = first.toLocaleDateString(undefined, { month: 'long', year: 'numeric' });
    const prevDisabled = ymd(new Date(m.getFullYear(), m.getMonth(), 0)) < st.cfg.today;
    const nextDisabled = ymd(new Date(m.getFullYear(), m.getMonth() + 1, 1)) > st.cfg.maxDate;

    let dayHtml = '<div class="notice info">Select a date to see the available times.</div>';
    if (st.date) dayHtml = renderDay();

    root.innerHTML = `
      <div class="avail-split">
        <div class="avail">
          <div class="avail-head">
            <button type="button" class="icon-btn" data-nav="-1" ${prevDisabled ? 'disabled' : ''} aria-label="Previous month">‹</button>
            <span class="day" style="font-size:.85rem">${escapeHtml(monthTitle)}</span>
            <button type="button" class="icon-btn" data-nav="1" ${nextDisabled ? 'disabled' : ''} aria-label="Next month">›</button>
          </div>
          <div class="avail-body" style="padding:8px">
            <table class="mini-cal" role="grid" aria-label="${escapeHtml(monthTitle)}">
              <thead><tr>${['S', 'M', 'T', 'W', 'T', 'F', 'S'].map((d) => `<th scope="col">${d}</th>`).join('')}</tr></thead>
              <tbody><tr>${cells}</tr></tbody>
            </table>
            <p class="form-hint" style="margin-top:6px"><span style="display:inline-block;width:6px;height:6px;border-radius:50%;background:var(--warning);margin-right:4px"></span>Has reservations</p>
            ${st.loading ? '<p class="form-hint"><span class="spinner" style="width:12px;height:12px"></span> Updating…</p>' : ''}
          </div>
        </div>
        <div>${dayHtml}</div>
      </div>`;

    root.querySelectorAll('[data-date]').forEach((b) => b.addEventListener('click', () => pickDate(b.getAttribute('data-date'))));
    root.querySelectorAll('[data-nav]').forEach((b) => b.addEventListener('click', async () => {
      st.month = new Date(st.month.getFullYear(), st.month.getMonth() + Number(b.getAttribute('data-nav')), 1);
      await loadMonth(st.month);
      render();
    }));
    root.querySelectorAll('[data-slot]').forEach((b) => b.addEventListener('click', () => clickSlot(Number(b.getAttribute('data-slot')))));
    root.querySelector('[data-start]')?.addEventListener('change', (e) => {
      const t = Number(e.target.value);
      st.start = null; st.end = null;
      if (t) clickSlot(t);
      else { emit(); render(); }
    });
    root.querySelector('[data-end]')?.addEventListener('change', (e) => {
      st.end = Number(e.target.value); st.msg = ''; emit(); render();
    });
  }

  function renderDay() {
    const date = st.date;
    const c = st.cfg;
    const info = dayInfo(date);
    const problem = dateProblem(date);
    const head = `
      <div class="avail-head">
        <span class="day">${escapeHtml(fmtDate(date))}</span>
        <span class="hours">${info.closed ? 'Closed' : `Operating hours ${escapeHtml(fmtMin(toMin(info.open || c.opens)))} – ${escapeHtml(fmtMin(toMin(info.close || c.closes)))}`}
          · ${escapeHtml(fmtDuration(c.minDuration))} min, ${escapeHtml(fmtDuration(c.maxDuration))} max${c.bufferMinutes ? ` · ${c.bufferMinutes} min gap between bookings` : ''}</span>
      </div>`;
    if (problem) {
      return `<div class="avail">${head}<div class="avail-body"><div class="notice warn">${escapeHtml(problem)}</div></div></div>`;
    }
    const rows = rowsFor(date);
    const slotLabel = { free: 'Available', booked: 'Booked', blackout: 'Unavailable', buffer: 'Gap', off: 'Closed', past: 'Passed' };
    const slots = rows.map((r) => {
      const inRange = st.start != null && st.end != null && r.t >= st.start && r.t < st.end;
      const cls = [
        'slot',
        r.state === 'free' ? '' : `is-${r.state === 'past' ? 'off' : r.state}`,
        inRange ? (r.t === st.start ? 'is-start' : r.t + c.stepMinutes === st.end ? 'is-end' : 'is-range') : '',
        r.pending && r.state === 'free' ? 'has-pending' : '',
      ].filter(Boolean).join(' ');
      const sel = inRange ? (r.t === st.start ? 'Start' : r.t + c.stepMinutes === st.end ? 'End' : 'Selected') : slotLabel[r.state];
      const clickable = r.state === 'free' || (st.start != null && r.t >= st.start && r.state !== 'off' && r.state !== 'booked' && r.state !== 'blackout');
      const title = `${fmtMin(r.t)} – ${fmtMin(r.end)}: ${sel}${r.pending && r.state === 'free' ? ' (a pending request also asks for this time)' : ''}`;
      return `<button type="button" class="${cls}" data-slot="${r.t}" ${clickable ? '' : 'disabled'} title="${escapeHtml(title)}" aria-label="${escapeHtml(title)}" aria-pressed="${inRange}">${escapeHtml(fmtMin(r.t))}<small>${escapeHtml(sel)}</small></button>`;
    }).join('');

    // Start / end selectors (precise alternative to clicking)
    const freeStarts = rows.filter((r) => r.state === 'free');
    const startRow = st.start != null ? rows.find((r) => r.t === st.start) : null;
    const startOpts = '<option value="">Start time…</option>' + freeStarts.map((r) => `<option value="${r.t}" ${r.t === st.start ? 'selected' : ''}>${escapeHtml(fmtMin(r.t))}</option>`).join('');
    const endChoices = startRow ? durationChoices(c, st.start, startRow.maxEnd) : [];
    const endOpts = '<option value="">End time…</option>' + endChoices.map((d) => `<option value="${st.start + d}" ${st.start + d === st.end ? 'selected' : ''}>${escapeHtml(fmtMin(st.start + d))} (${escapeHtml(fmtDuration(d))})</option>`).join('');

    const list = [
      ...(st.blocks[date] || []).map((b) => ({ ...b, k: 'booking' })),
      ...(st.blackouts[date] || []).map((b) => ({ ...b, k: 'blackout' })),
      ...(st.pending[date] || []).map((b) => ({ ...b, k: 'pending' })),
    ].sort((a, b) => toMin(a.start) - toMin(b.start));
    const resHtml = list.length ? `
      <ul class="res-list" aria-label="Reservations on this day">
        ${list.map((b) => {
          const time = `${fmtMin(toMin(b.start))} – ${b.end === '24:00' ? 'end of day' : fmtMin(toMin(b.end))}`;
          if (b.k === 'blackout') return `<li><b>${time}</b> <span class="tag red">Unavailable</span> <span class="muted">${escapeHtml(b.reason || '')}</span></li>`;
          if (b.k === 'pending') return `<li><b>${time}</b> <span class="tag amber">Pending request</span> <span class="muted">${b.mine ? 'Yours — ' : ''}not confirmed yet; it does not block this slot</span></li>`;
          return `<li><b>${time}</b> <span class="tag red">Reserved</span>${b.mine ? ' <span class="tag blue">Yours</span>' : ''} <span class="muted">${escapeHtml(b.title || '')}${b.ref ? ' · ' + escapeHtml(b.ref) : ''}</span></li>`;
        }).join('')}
      </ul>` : '<p class="form-hint" style="margin-top:8px">No other reservations on this day.</p>';

    const free = freeStarts.length;
    const summary = st.start != null && st.end != null
      ? `<div class="notice ok" style="margin-top:10px"><b>${escapeHtml(fmtMin(st.start))} – ${escapeHtml(fmtMin(st.end))}</b> (${escapeHtml(fmtDuration(st.end - st.start))}) selected.</div>`
      : `<div class="notice info" style="margin-top:10px">${free ? 'Click an available time to start, then click a later time to set the end — or use the selectors.' : 'No free times remain on this day. Try another date.'}</div>`;

    return `
      <div class="avail">
        ${head}
        <div class="avail-body">
          <div class="slots" role="group" aria-label="Time slots">${slots}</div>
          <div class="legend" aria-hidden="false">
            <span><i class="lg-free"></i>Available</span>
            <span><i class="lg-booked"></i>Booked / unavailable</span>
            <span><i class="lg-sel"></i>Your selection</span>
            <span><i class="lg-buffer"></i>Gap between bookings</span>
            <span><i class="lg-off"></i>Closed / outside hours</span>
            <span><i class="lg-pending"></i>Pending request (not blocking)</span>
          </div>
          <div class="form-grid" style="margin-top:12px;max-width:420px">
            <label><span class="form-label">Start</span><select class="form-control" data-start>${startOpts}</select></label>
            <label><span class="form-label">End</span><select class="form-control" data-end ${startRow ? '' : 'disabled'}>${endOpts}</select></label>
          </div>
          ${st.msg ? `<div class="notice warn" style="margin-top:10px" role="alert">${escapeHtml(st.msg)}</div>` : ''}
          ${summary}
          ${resHtml}
        </div>
      </div>`;
  }

  async function setVenue(venueId, { keepDate = false } = {}) {
    const next = venueId ? Number(venueId) : null;
    st.seq++;
    st.venueId = next;
    st.cfg = null; st.days = {}; st.blocks = {}; st.pending = {}; st.blackouts = {}; st.loaded = new Set();
    st.error = '';
    const prevDate = keepDate ? st.date : null;
    st.date = null; clearTimes();
    emit();
    if (!next) return render();
    st.month = new Date();
    render();
    await loadMonth(st.month);
    if (st.cfg) {
      // jump to the first month that has a bookable date if the current one has none
      st.month = new Date(parseYmd(st.cfg.minDate).getFullYear(), parseYmd(st.cfg.minDate).getMonth(), 1);
      await loadMonth(st.month);
      if (prevDate) st.date = prevDate;
    }
    render();
  }

  async function refresh() {
    st.loaded = new Set();
    if (st.month) await loadMonth(st.month, true);
    // keep the chosen date but drop times that became invalid
    if (st.date && st.start != null) {
      const row = rowsFor(st.date).find((r) => r.t === st.start);
      if (!row || row.state !== 'free') { clearTimes(); emit(); }
    }
    render();
  }

  /** Programmatic selection (used when prefilling from a link). */
  async function select({ date, startTime, endTime }) {
    if (!st.venueId || !date) return;
    const d = parseYmd(date);
    st.month = new Date(d.getFullYear(), d.getMonth(), 1);
    await loadMonth(st.month);
    if (dateProblem(date)) { render(); return; }
    st.date = date; clearTimes();
    if (startTime) {
      const t = toMin(startTime);
      const row = rowsFor(date).find((r) => r.t === t);
      if (row?.state === 'free') {
        st.start = t;
        const e = endTime ? toMin(endTime) : t + 60;
        st.end = durationChoices(st.cfg, t, row.maxEnd).map((x) => t + x).includes(e) ? e : t + (durationChoices(st.cfg, t, row.maxEnd)[0] || 0);
      }
    }
    emit();
    render();
  }

  render();
  return {
    setVenue,
    refresh,
    select,
    getSelection: () => ({ date: st.date, start: st.start, end: st.end }),
    getConfig: () => st.cfg,
  };
}
