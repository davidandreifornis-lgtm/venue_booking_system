// TEST-ONLY fixtures and a fake backend for the UI smoke test. Nothing here ships as app behaviour.
// It answers the same routes as backend/api/index.php with representative data so the real page code can run.

const pad = (n) => String(n).padStart(2, '0');
export const iso = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
export const plusDays = (n) => { const d = new Date(); d.setDate(d.getDate() + n); return d; };
/** the next date (>= +offset days) that is a given weekday (0=Sun) */
export const nextWeekday = (dow, offset = 2) => { let d = plusDays(offset); while (d.getDay() !== dow) d.setDate(d.getDate() + 1); return iso(d); };

export const USERS = {
  employee: { id: 11, name: 'Ana Employee', email: 'ana@co.test', role: 'Employee', departmentId: 1, department: 'Finance', managedDepartments: [] },
  manager: { id: 12, name: 'Mia Manager', email: 'mia@co.test', role: 'Manager', departmentId: 1, department: 'Finance', managedDepartments: [{ id: 1, name: 'Finance' }] },
  officer: { id: 13, name: 'Rey Officer', email: 'rey@co.test', role: 'ReviewingOfficer', departmentId: 2, department: 'Operations', managedDepartments: [] },
  officer2: { id: 14, name: 'Sol Officer', email: 'sol@co.test', role: 'ReviewingOfficer', departmentId: 2, department: 'Operations', managedDepartments: [] },
  admin: { id: 15, name: 'Ada Admin', email: 'ada@co.test', role: 'Administrator', departmentId: 3, department: 'ICT', managedDepartments: [] },
};

const hist = (id, from, to, by, hoursAgo, reason = '') => ({ historyId: id, fromStatus: from, toStatus: to, changedByName: by, changedAt: new Date(Date.now() - hoursAgo * 36e5).toISOString().slice(0, 19), reason });

function mkBooking(i, o = {}) {
  const date = o.date || iso(plusDays(3 + (i % 20)));
  return {
    id: i, ref: `VB-2030-${String(i).padStart(4, '0')}`, requesterId: o.requesterId ?? 11, requesterName: o.requesterName ?? 'Ana Employee',
    department: o.department ?? 'Finance', departmentId: 1, departmentManager: 'Mia Manager', departmentManagerId: 12,
    venueId: o.venueId ?? 1, venueName: o.venueName ?? 'Boardroom', date, startTime: o.startTime ?? '09:00', endTime: o.endTime ?? '10:00',
    status: o.status ?? 'Pending Manager Validation', purpose: o.purpose ?? `Purpose ${i}`, title: o.title === undefined ? `Event ${i}` : o.title,
    eventType: 'Meeting', attendees: 8, additionalRequirements: null, requirements: [],
    createdAt: new Date(Date.now() - (o.hoursAgo ?? 5) * 36e5).toISOString().slice(0, 19), updatedAt: new Date(Date.now() - 2 * 36e5).toISOString().slice(0, 19),
    stageEnteredAt: new Date(Date.now() - (o.hoursAgo ?? 5) * 36e5).toISOString().slice(0, 19),
    statusHistory: o.history ?? [hist(1, null, o.status ?? 'Pending Manager Validation', o.requesterName ?? 'Ana Employee', (o.hoursAgo ?? 5), 'Submitted')],
    ...o.extra,
  };
}

export function makeState() {
  const bookings = [];
  const add = (o) => { const b = mkBooking(bookings.length + 1, o); bookings.push(b); return b; };
  // a spread of states, mostly the employee's own
  add({ status: 'Pending Manager Validation', hoursAgo: 80 });
  add({ status: 'Pending Manager Validation', hoursAgo: 3, requesterId: 16, requesterName: 'Bo Other', startTime: '11:00', endTime: '12:00' });
  add({ status: 'Pending HR Decision', hoursAgo: 60, history: [hist(1, null, 'Pending Manager Validation', 'Ana Employee', 70), hist(2, 'Pending Manager Validation', 'Pending HR Decision', 'Mia Manager', 60, 'Looks fine')] });
  add({ status: 'Approved', hoursAgo: 90, history: [hist(1, null, 'Pending Manager Validation', 'Ana Employee', 100), hist(2, 'Pending Manager Validation', 'Pending HR Decision', 'Mia Manager', 95), hist(3, 'Pending HR Decision', 'Approved', 'Rey Officer', 90, 'Go ahead')], extra: { decidedBy: 'Rey Officer', decidedAt: new Date().toISOString().slice(0, 19) } });
  add({ status: 'Declined', hoursAgo: 120, history: [hist(1, null, 'Pending HR Decision', 'Ana Employee', 130), hist(2, 'Pending HR Decision', 'Declined', 'Sol Officer', 120, 'Room closed')] });
  add({ status: 'Reschedule Proposed', hoursAgo: 40, extra: { proposedDate: iso(plusDays(9)), proposedStartTime: '14:00', proposedEndTime: '15:00', proposalNotes: 'Room needed' },
    history: [hist(1, null, 'Pending HR Decision', 'Ana Employee', 50), hist(2, 'Pending HR Decision', 'Reschedule Proposed', 'Rey Officer', 40, 'Room needed')] });
  add({ status: 'Rescheduled' });
  add({ status: 'Cancelled', extra: { cancelReason: 'Plans changed' } });
  add({ status: 'Completed', date: iso(plusDays(-4)) });
  add({ status: 'Pending HR Decision', hoursAgo: 6, requesterId: 13, requesterName: 'Rey Officer', department: 'Operations', startTime: '13:00', endTime: '14:00', title: 'Officer own event',
    history: [hist(1, null, 'Pending HR Decision', 'Rey Officer', 6, 'Submitted by Reviewing Officer')] });
  add({ status: 'Revision Requested', extra: { managerNotes: 'Please add attendees' } });
  for (let i = 0; i < 14; i++) add({ status: i % 3 ? 'Approved' : 'Pending HR Decision', requesterId: 17, requesterName: 'Cy Staff', venueName: 'Training Room', venueId: 2, startTime: '15:00', endTime: '16:00' });
  return {
    bookings, calls: [],
    venues: [
      { id: 1, name: 'Boardroom', location: 'Floor 2', capacity: 12, description: 'Quiet room with a long table.', equipment: 'Projector, Whiteboard', facilities: ['Projector', 'Whiteboard'], status: 'Available', isActive: true },
      { id: 2, name: 'Training Room', location: 'Floor 1', capacity: 40, description: null, equipment: 'Projector', facilities: ['Projector'], status: 'Available', isActive: true },
      { id: 3, name: 'Old Hall', location: 'Annex', capacity: 100, description: null, equipment: null, facilities: [], status: 'Maintenance', isActive: true },
      { id: 4, name: 'Retired Room', location: 'Annex', capacity: 5, description: null, equipment: null, facilities: [], status: 'Unavailable', isActive: false },
    ],
    users: Object.values(USERS).map((u) => ({ ...u, isActive: true })),
    departments: [{ id: 1, name: 'Finance', managerId: 12, managerName: 'Mia Manager', isActive: true }, { id: 2, name: 'Operations', managerId: null, managerName: null, isActive: true }, { id: 3, name: 'ICT', isActive: true }],
    options: [{ id: 1, name: 'Projector', description: 'HD projector', maxQuantity: 1, sortOrder: 1, isActive: true, totalStock: 3, usedInBookings: 2 }, { id: 2, name: 'Microphone', description: '', maxQuantity: 4, sortOrder: 2, isActive: true, totalStock: null, usedInBookings: 0 }],
    notifications: [
      { id: 1, title: 'Request validated', body: 'VB-2030-0003 was validated.', link: 'booking-details.html?id=3', isRead: false, createdAt: new Date().toISOString().slice(0, 19) },
      { id: 2, title: 'Booking approved', body: 'VB-2030-0004 was approved.', link: 'booking-details.html?id=4', isRead: true, createdAt: new Date().toISOString().slice(0, 19) },
    ],
  };
}

const json = (status, body) => ({ ok: status >= 200 && status < 300, status, json: async () => body });

/** Fake of GET /bookings/:id `actions` (what the real backend computes from roles and independence). */
function actionsFor(user, b) {
  const own = b.requesterId === user.id;
  const final = ['Pending HR Decision', 'Manager Validated'].includes(b.status);
  const decider = ['ReviewingOfficer'].includes(user.role) && !own;
  return {
    isOwner: own,
    canValidate: user.role === 'Manager' && !own && b.status === 'Pending Manager Validation',
    canDecide: final && decider,
    canPropose: decider && ['Pending HR Decision', 'Approved', 'Rescheduled'].includes(b.status),
    canOverride: !own && ['Administrator', 'ReviewingOfficer'].includes(user.role) && ['Approved', 'Rescheduled', 'Reschedule Proposed'].includes(b.status),
    canCancel: (own || user.role === 'Administrator') && !['Cancelled', 'Completed', 'Declined', 'Rejected by Manager', 'Expired'].includes(b.status),
    canRespondReschedule: own && b.status === 'Reschedule Proposed',
    canRevise: own && b.status === 'Revision Requested',
    noIndependentReviewer: false,
  };
}

export function makeFetch(state, user) {
  return async (url, opts = {}) => {
    const u = new URL(url, 'http://localhost');
    const path = u.searchParams.get('r') || '';
    const q = Object.fromEntries(u.searchParams.entries());
    const method = (opts.method || 'GET').toUpperCase();
    const body = opts.body ? JSON.parse(opts.body) : null;
    state.calls.push({ method, path, q, body });
    let m;
    if (path === '/auth/session') return json(200, user);
    if (path === '/bookings' && method === 'GET') {
      let list = state.bookings;
      if (q.scope === 'mine') list = list.filter((b) => b.requesterId === user.id);
      if (q.scope === 'awaiting') {
        list = list.filter((b) => b.requesterId !== user.id && (user.role === 'Manager' ? b.status === 'Pending Manager Validation' : ['ReviewingOfficer', 'Administrator'].includes(user.role) && b.status === 'Pending HR Decision'));
        if (user.role === 'Administrator') list = [];
      }
      if (q.venueId) list = list.filter((b) => String(b.venueId) === q.venueId);
      if (q.status) list = list.filter((b) => q.status.split(',').includes(b.status));
      if (q.view === 'calendar' && !q.status) list = list.filter((b) => !['Declined', 'Cancelled', 'Revision Requested'].includes(b.status));
      return json(200, list.map(({ statusHistory, ...rest }) => rest));
    }
    if (path === '/bookings' && method === 'POST') {
      const created = mkBooking(state.bookings.length + 1, { status: user.role === 'Employee' ? 'Pending Manager Validation' : 'Pending HR Decision', date: body.date, startTime: body.startTime, endTime: body.endTime, title: body.title, venueId: Number(body.venueId), venueName: state.venues.find((v) => v.id === Number(body.venueId))?.name, requesterId: user.id, requesterName: user.name });
      state.bookings.push(created);
      return json(201, created);
    }
    if ((m = path.match(/^\/bookings\/(\d+)$/)) && method === 'GET') {
      const b = state.bookings.find((x) => x.id === Number(m[1]));
      if (!b) return json(404, { message: 'Booking not found.' });
      if (user.role === 'Employee' && b.requesterId !== user.id) return json(403, { message: 'Forbidden.' });
      return json(200, { ...b, actions: actionsFor(user, b) });
    }
    if ((m = path.match(/^\/bookings\/(\d+)\/(queue|competing)$/))) return json(200, m[2] === 'queue' ? {} : { competing: [] });
    if ((m = path.match(/^\/bookings\/(\d+)\/(validate|approve|decline|reschedule|cancel|respond-reschedule|request-revision)$/))) return json(200, state.bookings.find((x) => x.id === Number(m[1])));
    if (path === '/venues' && method === 'GET') {
      let list = state.venues;
      if (!q.includeInactive) list = list.filter((v) => v.isActive);
      return json(200, list);
    }
    if ((m = path.match(/^\/venues\/(\d+)\/availability$/))) {
      const from = q.from; const to = q.to;
      const days = {}; const blocks = []; const pending = []; const blackouts = [];
      for (let d = new Date(from + 'T00:00:00'); iso(d) <= to; d.setDate(d.getDate() + 1)) {
        const key = iso(d);
        days[key] = d.getDay() === 0 ? { open: '08:00', close: '17:00', closed: true, reason: 'This venue is closed on this day of the week.' } : { open: '08:00', close: '17:00', closed: false, reason: null };
      }
      const wed = nextWeekday(3);
      if (wed >= from && wed <= to) {
        blocks.push({ date: wed, start: '10:00', end: '11:00', mine: false, kind: 'booking', title: 'Budget review', ref: 'VB-2030-0042' });
        pending.push({ date: wed, start: '14:00', end: '15:00', mine: false, kind: 'pending' });
        blackouts.push({ date: wed, start: '12:00', end: '13:00', reason: 'Cleaning', kind: 'blackout' });
      }
      return json(200, { config: { minDate: iso(plusDays(1)), maxDate: iso(plusDays(90)), today: iso(new Date()), leadDays: 1, bufferMinutes: 30, stepMinutes: 30, minDuration: 30, maxDuration: 480, opens: '08:00', closes: '17:00' }, blocks, pending, days, blackouts });
    }
    if (path === '/departments') return json(200, state.departments);
    if (path === '/requirement-options/availability') return json(200, []);
    if (path === '/requirement-options' && method === 'GET') return json(200, state.options);
    if ((m = path.match(/^\/requirement-options\/(\d+)\/remove$/)) && method === 'POST') {
      const o = state.options.find((x) => x.id === Number(m[1]));
      if (!o) return json(404, { message: 'Option not found.' });
      if (o.usedInBookings) return json(409, { message: `"${o.name}" has been requested in ${o.usedInBookings} bookings, so it cannot be deleted without erasing that history. Set it to Inactive instead.` });
      state.options = state.options.filter((x) => x.id !== o.id);
      return json(200, { ok: true, removed: o.name });
    }
    if ((m = path.match(/^\/requirement-options\/(\d+)$/)) && method === 'PUT') {
      const o = state.options.find((x) => x.id === Number(m[1]));
      Object.assign(o, body);
      return json(200, o);
    }
    if (path === '/users') return json(200, state.users);
    if (path === '/notifications') return json(200, q.unread === '1' ? state.notifications.filter((n) => !n.isRead) : state.notifications);
    if ((m = path.match(/^\/notifications\/(\d+)\/read$/))) { state.notifications.find((n) => n.id === Number(m[1])).isRead = true; return { ok: true, status: 204, json: async () => null }; }
    if (path === '/activity-logs') return json(200, [{ timestamp: '2030-01-01 10:00', actor: 'Ada Admin', action: 'venue.update', target: 'venue 1' }]);
    if (path === '/settings') return json(200, {});
    if (path === '/reports/daily') {
      if (q.from > q.to) return json(422, { message: 'Choose a valid period (From must not be after To).' });
      return json(200, state.report ? state.report(q) : []);
    }
    if (path.startsWith('/reports')) return json(200, []);
    return json(404, { message: `Unmocked route ${method} ${path}` });
  };
}
