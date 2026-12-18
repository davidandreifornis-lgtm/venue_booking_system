// UI smoke test: runs each page's REAL scripts (bundled with esbuild) in jsdom against a mocked API.
// It proves pages boot, render and respond to clicks without runtime errors for the roles that use them.
// It does NOT exercise PHP or SQL Server. Run: (cd tests/js && npm install) && node smoke/run.mjs
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { makeState, makeFetch, USERS, nextWeekday, iso, plusDays } from './mock-api.mjs';
const SAMPLE = JSON.parse(fs.readFileSync(path.resolve(path.dirname(fileURLToPath(import.meta.url)), 'sample-report.json'), 'utf8'));
const SAMPLE_EMPTY = JSON.parse(fs.readFileSync(path.resolve(path.dirname(fileURLToPath(import.meta.url)), 'sample-report-empty.json'), 'utf8'));

const require = createRequire(import.meta.url);
const esbuild = require('esbuild');
const { JSDOM, VirtualConsole } = require('jsdom');
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');
const pagesDir = path.join(root, 'pages');

const results = [];
const check = (name, ok, detail = '') => { results.push({ name, ok: !!ok, detail }); if (!ok) console.log(`  FAIL  ${name}${detail ? ' — ' + detail : ''}`); };
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function waitFor(fn, ms = 3000) { const t = Date.now(); while (Date.now() - t < ms) { try { const v = fn(); if (v) return v; } catch (_) { /* keep waiting */ } await sleep(25); } return null; }

const bundleCache = new Map();
async function bundle(name) {
  if (bundleCache.has(name)) return bundleCache.get(name);
  const html = fs.readFileSync(path.join(pagesDir, `${name}.html`), 'utf8');
  const m = html.match(/<script type="module">([\s\S]*?)<\/script>/);
  if (!m) throw new Error(`${name}: no module script`);
  const out = await esbuild.build({
    stdin: { contents: m[1], resolveDir: pagesDir, loader: 'js', sourcefile: `${name}.html` },
    bundle: true, write: false, format: 'iife', logLevel: 'silent',
    define: { 'import.meta.url': '"http://localhost/venue_booking_system/js/api.js"' },
  });
  const code = out.outputFiles[0].text;
  bundleCache.set(name, { html, code });
  return { html, code };
}

async function open(name, userKey, { search = '', state = makeState() } = {}) {
  const { html, code } = await bundle(name);
  const errors = [];
  const vc = new VirtualConsole();
  vc.on('jsdomError', (e) => errors.push(`jsdomError: ${e.message}`));
  vc.on('error', (...a) => errors.push(`console.error: ${a.map(String).join(' ')}`));
  const dom = new JSDOM(html.replace(/<script[\s\S]*?<\/script>/g, ''), {
    url: `http://localhost/venue_booking_system/pages/${name}.html${search}`, runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole: vc,
  });
  const w = dom.window;
  w.fetch = makeFetch(state, USERS[userKey]);
  w.scrollTo = () => {}; w.HTMLElement.prototype.scrollIntoView = () => {};
  w.matchMedia = w.matchMedia || (() => ({ matches: false, addEventListener() {}, removeEventListener() {} }));
  w.addEventListener('error', (e) => errors.push(`window error: ${e.message}`));
  w.addEventListener('unhandledrejection', (e) => errors.push(`unhandled rejection: ${e.reason?.message || e.reason}`));
  w.eval(code);
  let done; const finished = new Promise((r) => { done = r; });
  const orig = w.__pageInit;
  w.__pageInit = async () => { try { await orig?.(); } finally { done(); } };
  await Promise.race([finished, sleep(6000)]);
  await sleep(60);
  const $ = (s) => w.document.querySelector(s);
  const $$ = (s) => [...w.document.querySelectorAll(s)];
  return { w, d: w.document, $, $$, state, errors, text: () => w.document.body.textContent.replace(/\s+/g, ' '), close: () => w.close() };
}
const clean = (p, label) => check(`${label}: no runtime errors`, p.errors.length === 0, p.errors.slice(0, 2).join(' | '));
const rows = (p) => p.$$('#app tbody tr, .page-body tbody tr').length;
const click = (el) => el?.dispatchEvent(new el.ownerDocument.defaultView.MouseEvent('click', { bubbles: true, cancelable: true }));
const setVal = (p, sel, v) => { const el = p.$(sel); el.value = v; el.dispatchEvent(new p.w.Event('input', { bubbles: true })); el.dispatchEvent(new p.w.Event('change', { bubbles: true })); };
const btnLabels = (p) => p.$$('#action-bar .btn').map((b) => b.textContent.trim());

console.log('Running UI smoke tests (mock API, jsdom)…');

// ------------------------------------------------------------------ shell + navigation per role
for (const [key, expected] of [['employee', ['Dashboard', 'New Booking', 'My Bookings', 'Calendar']], ['manager', ['Pending Requests']], ['officer', ['Pending Decisions', 'All Bookings']], ['admin', ['Users', 'Venues', 'Settings', 'Activity Logs']]]) {
  const page = { employee: 'employee-dashboard', manager: 'manager-dashboard', officer: 'reviewing-officer-dashboard', admin: 'admin-dashboard' }[key];
  const p = await open(page, key);
  const nav = p.$$('.sidebar-nav a').map((a) => a.textContent.trim().replace(/\d+$/, '').trim());
  check(`nav (${key}) has ${expected.join(', ')}`, expected.every((e) => nav.some((n) => n.startsWith(e))), nav.join(' | '));
  check(`header (${key}) shows name and role`, p.$('.topbar')?.textContent.includes(USERS[key].name) && p.$('.user-btn small').textContent.length > 3);
  check(`nav (${key}) marks the active page`, !!p.$('.sidebar-nav a.active'));
  clean(p, `${page} (${key})`); p.close();
}
{
  const p = await open('employee-dashboard', 'employee');
  check('employee dashboard has no report export', !p.$('#rx-btn'));
  const logo = p.$('.sidebar-top .brand-logo');
  check('sidebar: company logo is requested from the branding endpoint', !!logo && /branding%2Flogo/.test(logo.getAttribute('src') || ''));
  logo.dispatchEvent(new p.w.Event('load'));
  check('sidebar: logo replaces the icon (name stays) once it loads', p.$('.sidebar-top').classList.contains('has-logo') && !logo.hidden && !!p.$('.brand-name') && /Reservation system/.test(p.$('.sidebar-top').textContent));
  p.close();
}
{
  const p = await open('employee-dashboard', 'employee');
  check('employee nav has NO admin links', !p.$$('.sidebar-nav a').some((a) => /Users|Settings|Venues$|Activity/.test(a.textContent)));
  p.close();
}

// ------------------------------------------------------------------ dashboards
{
  const p = await open('employee-dashboard', 'employee');
  const vals = p.$$('.stat-card .value').map((e) => e.textContent);
  check('employee dashboard: 5 stat tiles with numbers', vals.length === 5 && vals.every((v) => /^\d+$/.test(v)), vals.join(','));
  check('employee dashboard: prominent Create booking button', !!p.$('a.btn-lg[href="booking-form.html"]'));
  check('employee dashboard: shows only own bookings (no other requesters)', !/Bo Other|Cy Staff/.test(p.text()));
  p.close();
}
{
  const p = await open('reviewing-officer-dashboard', 'officer');
  const first = p.$('.stat-card .value')?.textContent;
  check('officer dashboard: awaiting-decision count excludes own request (expected 6)', first === '6', `got ${first}`);
  check('officer dashboard: Generate report panel defaults to today (a one-day report)', !!p.$('#rx-btn') && /^\d{4}-\d{2}-\d{2}$/.test(p.$('#rx-from').value) && p.$('#rx-from').value === p.$('#rx-to').value);
  check('officer dashboard: panel links to the on-screen report', !!p.$('#report-export a[href="reports.html"]'));
  p.$('#rx-from').value = '2030-02-01'; p.$('#rx-to').value = '2030-01-01'; click(p.$('#rx-btn'));
  check('officer dashboard: export refuses a From date after the To date', !p.$('#rx-err').classList.contains('hidden') && /From/.test(p.$('#rx-err').textContent));
  check('officer nav has a Reports link', p.$$('.sidebar-nav a').some((a) => /Reports/i.test(a.textContent) && /reports\.html/.test(a.getAttribute('href'))));
  check('officer dashboard: lists a booking awaiting decision', /Event 3/.test(p.text()));
  check('officer dashboard: own booking is not in the awaiting list', !/Officer own event/.test(p.$$('.panel')[0]?.textContent || ''));
  p.close();
}
{
  const p = await open('manager-dashboard', 'manager');
  check('manager dashboard: 2 requests awaiting validation', p.$('.stat-card .value')?.textContent === '2', p.$('.stat-card .value')?.textContent);
  p.close();
}
{
  const p = await open('admin-dashboard', 'admin');
  check('admin dashboard: Generate report panel, and a Reports link in the nav', !!p.$('#rx-btn') && p.$$('.sidebar-nav a').some((x) => /reports\.html/.test(x.getAttribute('href') || '')));
  const labels = p.$$('.stat-card .label').map((e) => e.textContent);
  check('admin dashboard: total/pending/approved/declined/completed/venues/users tiles', ['Total bookings', 'Pending', 'Approved', 'Declined', 'Completed', 'Venues', 'Users'].every((l) => labels.includes(l)), labels.join(','));
  check('admin dashboard: booking trend chart rendered from data', !!p.$('.bars') || /No requests were submitted/.test(p.text()));
  check('admin dashboard: shortcuts present', p.$$('.quick-links a').length >= 5);
  p.close();
}

// ------------------------------------------------------------------ reports page
{
  const mk = (rep) => { const st = makeState(); st.report = rep; return st; };
  const p = await open('reports', 'officer', { state: mk((q) => ({ ...SAMPLE, _q: q })) });
  clean(p, 'reports (officer)');
  const heads = p.$$('#report .panel-head h2').map((h) => h.textContent.trim());
  check('reports: five sections in the agreed order', ['1. Daily Overview', '2. Venue Utilization Summary', '3. Booking Activity Summary', '4. Important Booking Highlights', '5. Management Conclusion'].every((h, i) => heads[i] === h), heads.join(' | '));
  check('reports: defaults to today for both dates', p.$('#from').value === p.$('#to').value && /^\d{4}-\d{2}-\d{2}$/.test(p.$('#from').value));
  check('reports: five summary cards (total, approved, pending, rejected/cancelled, venues used)', p.$$('.rp-stats .stat-card').length === 5 && p.$$('.rp-stats .value').map((v) => v.textContent).join(',') === '15,9,4,2,4', p.$$('.rp-stats .value').map((v) => v.textContent).join(','));
  check('reports: paragraph under the overview', /15 booking requests were recorded/.test(p.text()));
  const vt = p.$$('#report table')[0];
  check('reports: venue table has exactly the requested columns (+ utilization indicator)', [...vt.querySelectorAll('th')].map((t) => t.textContent).join('|') === 'Venue|Total Bookings|Approved|Pending|Occupied Hours|Utilization');
  check('reports: every venue is listed, including the ones with no bookings', vt.querySelectorAll('tbody tr').length === 8 && /Rooftop Terrace/.test(vt.textContent) && /Library Meeting Pod/.test(vt.textContent));
  check('reports: utilization indicator shown (High / Unused)', /High · 92%/.test(vt.textContent) && /Unused/.test(vt.textContent));
  check('reports: busiest / least / without-bookings text under the venue table', /Busiest:/.test(p.text()) && /Least utilized:/.test(p.text()) && /Without bookings:/.test(p.text()));
  check('reports: activity table + interpretation', /Time Period/.test(p.text()) && /10:00 AM - 12:00 PM/.test(p.text()) && /Scheduling conflicts: 2 overlapping/.test(p.text()));
  check('reports: highlights list pending, conflicts and schedule changes', /Pending bookings \(4\)/.test(p.text()) && /Scheduling conflicts \(2\)/.test(p.text()) && /Schedule changes \(3\)/.test(p.text()) && /Old Warehouse Hall is currently marked maintenance/.test(p.text()));
  check('reports: highlight bookings link to their detail page', !!p.$('#report a.ref[href="booking-details.html?id=107"]'));
  check('reports: ordinary bookings (e.g. BK-0101) are not repeated in highlights', !/BK-0101/.test(p.$$('#report section')[3].textContent));
  check('reports: no charts on the page', p.$$('canvas').length === 0);
  check('reports: conclusion shown', /Management attention is needed on 4 pending bookings/.test(p.text()));
  // date filter drives the request
  const seen = []; const f0 = p.w.fetch; p.w.fetch = (...a) => { seen.push(String(a[0])); return f0(...a); };
  setVal(p, '#from', '2030-03-04'); await sleep(120);
  check('reports: choosing a From date after To moves To along (one-day report)', p.$('#to').value === '2030-03-04');
  check('reports: changing the date requests that period', seen.some((u) => /reports%2Fdaily/.test(u) && /from=2030-03-04/.test(u) && /to=2030-03-04/.test(u)), seen.join(' ; '));
  setVal(p, '#to', '2030-03-01'); await sleep(80);
  check('reports: invalid range shows a message and does not request', !p.$('#error').classList.contains('hidden') && /From/.test(p.$('#error').textContent));
  click(p.$('#btn-yesterday')); await sleep(120);
  check('reports: Yesterday button sets a one-day period and clears the error', p.$('#from').value === p.$('#to').value && p.$('#error').classList.contains('hidden'));
  setVal(p, '#from', '2020-01-01'); setVal(p, '#to', '2030-03-01'); await sleep(80);
  check('reports: a period over 366 days is refused', /366/.test(p.$('#error').textContent));
  clean(p, 'reports after filter changes'); p.close();
}
{
  const st = makeState(); st.report = () => SAMPLE_EMPTY;
  const p = await open('reports', 'admin', { state: st });
  check('reports (empty day): all venues still listed with zero bookings', p.$$('#report table')[0].querySelectorAll('tbody tr').length === 8);
  check('reports (empty day): "all clear" instead of empty highlight tables', /All clear/.test(p.text()) && p.$$('#report section')[3].querySelectorAll('table').length === 0);
  check('reports (empty day): no activity table, explanation only', p.$$('#report section')[2].querySelectorAll('table').length === 0 && /no activity pattern/.test(p.text()));
  clean(p, 'reports (admin, empty)'); p.close();
}
{
  const p = await open('reports', 'employee');
  check('reports: employees are told they have no access', /Reports are for Reviewing Officers/.test(p.text()) && !p.$('#from'), p.errors.join('; '));
  p.close();
}

// ------------------------------------------------------------------ lists
{
  const p = await open('all-bookings', 'admin');
  check('all bookings: first page has 15 rows', rows(p) === 15, `rows=${rows(p)}`);
  check('all bookings: pager shows total', /of 25/.test(p.text()) || /of \d+/.test(p.$('.pager')?.textContent || ''), p.$('.pager')?.textContent);
  check('all bookings: status tiles present (All/Pending/Approved/Declined/Completed/Cancelled)', p.$$('#bl-stats .stat-card').length === 6);
  setVal(p, '#bl-q', 'Officer own');
  await sleep(50);
  check('all bookings: search narrows to the matching booking', rows(p) === 1, `rows=${rows(p)}`);
  click(p.$('#bl-clear')); await sleep(50);
  check('all bookings: clear filters restores the list', rows(p) === 15);
  click(p.$$('#bl-stats .stat-card')[3]); await sleep(50); // Declined tile
  check('all bookings: clicking a status tile filters (Declined = 1)', rows(p) === 1, `rows=${rows(p)}`);
  const more = p.$('tbody [data-more]');
  check('all bookings: each row has one See more button for its booking id (no separate Open)', !!more && /^\d+$/.test(more.dataset.more) && !p.$('tbody a[href^="booking-details.html?id="]'));
  click(more); await sleep(80);
  check('all bookings: See more modal still offers the full booking page', !!p.$('.modal-overlay a[href^="booking-details.html?id="]'));
  click(p.$('[data-dm-close]'));
  check('all bookings: Create booking button for admin', !!p.$('#create-btn'));
  clean(p, 'all-bookings'); p.close();
}
{
  const p = await open('all-bookings', 'admin', { search: '?group=approved' });
  check('all bookings: ?group=approved opens pre-filtered', p.$$('#bl-stats .is-active')[0]?.textContent.includes('Approved'));
  p.close();
}
{
  const p = await open('my-requests', 'employee');
  const mine = makeState().bookings.filter((b) => b.requesterId === 11).length;
  check(`my bookings: only the employee's own bookings (${mine})`, rows(p) === Math.min(15, mine), `rows=${rows(p)}`);
  check('my bookings: no requester column', !p.$$('thead th').some((th) => /Requester/.test(th.textContent)));
  clean(p, 'my-requests'); p.close();
}
{
  const p = await open('pending-requests', 'manager');
  check('pending (manager): 2 requests, none of them the manager\'s own', rows(p) === 2, `rows=${rows(p)}`);
  check('pending (manager): long-waiting request is highlighted', p.$$('tr.row-flag').length === 1);
  check('pending (manager): action says Review & validate', /Review & validate/.test(p.text()));
  check('pending (manager): oldest waiting first', /VB-2030-0001/.test(p.$('tbody tr')?.textContent || ''));
  clean(p, 'pending (manager)'); p.close();
}
{
  const p = await open('pending-requests', 'officer');
  check('pending (officer): own request is NOT listed', !/Officer own event/.test(p.text()));
  check('pending (officer): 6 requests awaiting the final decision', rows(p) === 6, `rows=${rows(p)}`);
  check('pending (officer): action says Review & decide', /Review & decide/.test(p.text()));
  p.close();
}
{
  const p = await open('pending-requests', 'admin');
  check('pending (admin): nothing listed while Reviewing Officers exist', rows(p) === 0 && /Nothing is waiting/.test(p.text()));
  p.close();
}

// ------------------------------------------------------------------ booking details
const detail = async (id, user) => open('booking-details', user, { search: `?id=${id}` });
{
  const p = await detail(6, 'employee');
  check('details (requester, proposal): Accept and Decline-proposal buttons', btnLabels(p).includes('Accept new schedule') && btnLabels(p).includes('Decline proposal'), btnLabels(p).join('|'));
  check('details: no approve/validate for the requester', !btnLabels(p).some((b) => /Approve|Validate/.test(b)));
  check('details: only People and History have See more', p.$$('[data-more]').map((b) => b.dataset.more).sort().join() === 'history,people' && !/View all details/.test(p.text()));
  check('details: event, schedule and proposal are shown without clicking', /Original/.test(p.text()) && /Proposed/.test(p.text()) && !!p.$('.dm-grid') && !p.$('.tl'));
  click(p.$('[data-more="history"]'));
  check('details: History See more opens only the history', !!p.$('.modal-overlay .tl') && !p.$('.modal-overlay [data-sec="overview"]') && !p.$('.modal-overlay [data-sec="people"]'));
  click(p.$('[data-dm-close]'));
  click(p.$('[data-more="people"]'));
  check('details: People See more opens only the people', !!p.$('.modal-overlay [data-sec="people"]') && !p.$('.modal-overlay .tl') && !p.$('.modal-overlay [data-sec="history"]'));
  click(p.$('[data-dm-close]'));
  check('details: approval progress stays on the page', !!p.$('.vsteps'));
  check('details: loading indicator is gone', !/Loading booking/.test(p.text()));
  check('details: event title in header', p.$('.detail-head h1').textContent.includes('Event 6'));
  clean(p, 'details (requester proposal)'); p.close();
}
{
  const p = await detail(3, 'officer');
  check('details (officer, other\'s request): Approve / Decline / Propose reschedule', ['Approve', 'Decline', 'Propose reschedule'].every((l) => btnLabels(p).includes(l)), btnLabels(p).join('|'));
  click(p.$('#act-reschedule')); await sleep(200);
  check('details: reschedule proposal opens the availability picker', !!p.d.querySelector('.modal-panel #rs-picker'));
  p.close();
}
{
  const p = await detail(10, 'officer');
  check('details (officer, OWN request): no Approve / Decline buttons', !btnLabels(p).some((b) => /Approve|Decline/.test(b)), btnLabels(p).join('|'));
  check('details (officer, OWN request): explains independent review', /cannot approve or decline your own/.test(p.text()));
  p.close();
}
{
  const p = await detail(1, 'manager');
  check('details (manager): Validate / Request revision / Reject', ['Validate', 'Request revision', 'Reject'].every((l) => btnLabels(p).includes(l)), btnLabels(p).join('|'));
  check('details (manager): no final Approve', !btnLabels(p).includes('Approve'));
  p.close();
}
{
  const p = await detail(3, 'admin');
  check('details (admin): cannot approve others\' bookings', !btnLabels(p).includes('Approve'));
  check('details (admin): can cancel', btnLabels(p).includes('Cancel booking'));
  p.close();
}
{
  const p = await detail(4, 'employee');
  check('details (approved, own): Cancel booking + weekly repeat', btnLabels(p).includes('Cancel booking') && /Repeat weekly/.test(p.text()));
  p.close();
}
{
  const p = await detail(5, 'employee');
  check('details (declined, own): Book again link', !!p.$('a[href^="booking-form.html?from="]'));
  check('details (declined): decline reason visible in history', /Room closed/.test(p.text()));
  p.close();
}
{
  const p = await detail(999, 'employee');
  check('details: missing booking shows a clear error, not an endless spinner', /Booking not found/.test(p.text()) && !/Loading booking/.test(p.text()));
  p.close();
}
{
  const p = await detail(2, 'employee');
  check('details: another user\'s booking shows a permission message', /do not have permission/.test(p.text()) && !/Loading booking/.test(p.text()));
  p.close();
}
{
  const p = await open('booking-details', 'employee');
  check('details: missing id shows a clear message', /No booking selected/.test(p.text()));
  p.close();
}

// ------------------------------------------------------------------ calendar
{
  const wed = nextWeekday(3);
  const state = makeState();
  state.bookings.push({ ...state.bookings[3], id: 99, ref: 'VB-2030-0099', date: wed, title: 'Calendar test event', venueId: 1, status: 'Approved' });
  const p = await open('calendar', 'employee', { state, search: `?venueId=1&date=${wed}` });
  check('calendar: month grid with 42 cells', p.$$('.cal-cell').length === 42);
  check('calendar: shows the booking in its day cell', /Calendar test event/.test(p.$(`.cal-cell[data-day="${wed}"]`)?.textContent || ''));
  click(p.$('[data-view="week"]')); await sleep(150);
  check('calendar: week view is a time grid with the event', !!p.$('.tgrid') && /Calendar test event/.test(p.$('.tgrid').textContent));
  check('calendar: closed days / blocked periods are shaded', p.$$('.tgrid-off').length > 0);
  click(p.$('[data-view="day"]')); await sleep(150);
  check('calendar: day view lists the day\'s bookings', /Bookings on/.test(p.text()));
  setVal(p, '#f-q', 'nonexistent-xyz'); await sleep(50);
  check('calendar: event search hides non-matching events', !/Calendar test event/.test(p.$('#cal-root').textContent));
  const calls = state.calls.filter((c) => c.path === '/bookings');
  check('calendar: loads bookings for the visible range and venue', calls.some((c) => c.q.venueId === '1' && c.q.from && c.q.to));
  clean(p, 'calendar'); p.close();
}

// ------------------------------------------------------------------ admin pages
{
  const p = await open('venues', 'admin');
  check('venues: lists all 4 venues including the deactivated one', rows(p) === 4, `rows=${rows(p)}`);
  check('venues: facilities and capacity shown', /Projector/.test(p.text()) && /Whiteboard/.test(p.text()));
  setVal(p, '#v-status', 'Inactive'); await sleep(50);
  check('venues: Inactive filter shows only the deactivated venue', rows(p) === 1 && /Retired Room/.test(p.text()));
  check('venues: inactive venue offers Activate', !!p.$('.btn-activate'));
  clean(p, 'venues'); p.close();
}
{
  const p = await open('users', 'admin');
  check('users: all 5 users listed with role + status', rows(p) === 5);
  check('users: employee shows assigned manager', /Mia Manager/.test(p.text()));
  setVal(p, '#u-role-f', 'Employee'); await sleep(50);
  check('users: role filter works', rows(p) === 1 && /Ana Employee/.test(p.text()));
  setVal(p, '#u-role-f', ''); setVal(p, '#u-q', 'sol'); await sleep(50);
  check('users: search by name works', rows(p) === 1 && /Sol Officer/.test(p.text()));
  clean(p, 'users'); p.close();
}
{
  const p = await open('notifications', 'employee');
  check('notifications: lists both with unread highlighted', p.$$('.notif').length === 2 && p.$$('.notif.unread').length === 1);
  check('notifications: message body shown', /was validated/.test(p.text()));
  click(p.$('.btn-read')); await sleep(80);
  check('notifications: mark read updates the list and calls the API', p.$$('.notif.unread').length === 0 && p.state.calls.some((c) => /\/notifications\/1\/read/.test(c.path)));
  clean(p, 'notifications'); p.close();
}
{
  const p = await open('venue-availability', 'officer');
  check('venue availability: 3 bookable venues with Book links', p.$$('.venue-card').length === 3 && p.$$('a[href^="booking-form.html?venueId="]').length >= 2);
  check('venue availability: free-today hint from real availability', /h free today|Fully booked today/.test(p.text()));
  clean(p, 'venue-availability'); p.close();
}
{
  // "Stock is counted" was removed: the option form must not offer it, and a venue with no equipment says so
  const p = await open('requirement-options', 'admin');
  click(p.$('#btn-add')); await sleep(150);
  const modal = p.$('.modal-panel');
  check('requirement option form: no "Stock is counted" field', !!modal && !/Stock is counted/.test(modal.textContent) && !modal.querySelector('[name="stockScope"]'));
  check('requirement option form keeps name, description, max quantity, stock, sort order, status',
    ['name', 'description', 'maxQuantity', 'totalStock', 'sortOrder', 'isActive'].every((n) => modal?.querySelector(`[name="${n}"]`)));
  p.close();
}
{
  // Deleting requirement options: unused -> deleted; used -> refused, then offered "Set to Inactive"
  const state = makeState();
  const p = await open('requirement-options', 'admin', { state });
  const rowOf = (name) => [...p.$$('tbody tr')].find((tr) => tr.textContent.includes(name));
  check('requirement options: every row has a Delete button', p.$$('.btn-delete').length === 2 && !!rowOf('Microphone').querySelector('.btn-delete'));
  const modalBtn = (sel) => p.$(`.modal-panel ${sel}`);

  click(rowOf('Microphone').querySelector('.btn-delete')); await sleep(80);
  check('delete: asks for confirmation naming the option', /Delete option/.test(p.$('.modal-panel')?.textContent || '') && /Microphone/.test(p.$('.modal-panel').textContent));
  click(modalBtn('[data-cancel]')); await sleep(40);
  check('delete: cancel changes nothing', !state.calls.some((c) => /remove/.test(c.path)) && !!rowOf('Microphone'));

  click(rowOf('Microphone').querySelector('.btn-delete')); await sleep(80);
  click(modalBtn('[data-ok]')); await sleep(250);
  check('delete: unused option is removed from the list', !rowOf('Microphone') && state.calls.some((c) => c.path === '/requirement-options/2/remove' && c.method === 'POST'));

  click(rowOf('Projector').querySelector('.btn-delete')); await sleep(80);
  click(modalBtn('[data-ok]')); await sleep(250);
  check('delete: used option is refused with the reason and offers Inactive', /in use/.test(p.$('.modal-panel')?.textContent || '') && /cannot be deleted/.test(p.$('.modal-panel').textContent) && /Set to Inactive/.test(p.$('.modal-panel').textContent));
  click(modalBtn('[data-ok]')); await sleep(250);
  const put = state.calls.find((c) => c.method === 'PUT' && c.path === '/requirement-options/1');
  check('delete: choosing Inactive updates the option instead (history kept)', !!put && put.body.isActive === false && put.body.name === 'Projector');
  check('delete: the used option is still listed, now Inactive', !!rowOf('Projector') && /Inactive/.test(rowOf('Projector').textContent));
  clean(p, 'requirement-options delete'); p.close();
}
{
  const state = makeState();
  state.venues.push({ id: 5, name: 'Empty Room', location: 'Annex', capacity: 6, description: null, equipment: null, facilities: [], status: 'Available', isActive: true });
  const p = await open('venues', 'admin', { state });
  const row = [...p.$$('tbody tr')].find((tr) => /Empty Room/.test(tr.textContent));
  check('venues: a venue with no equipment shows None', !!row && /None/.test(row.textContent));
  click([...p.$$('button')].find((b) => /Add venue/.test(b.textContent))); await sleep(150);
  check('venue form: explains a new venue has no equipment until listed', /no equipment/i.test(p.$('.modal-panel')?.textContent || ''));
  const eq = p.$('.modal-panel [name="equipment"]');
  check('venue form: equipment starts empty', !!eq && eq.value === '');
  p.close();
}
for (const [page, user] of [['activity-logs', 'admin'], ['departments', 'admin'], ['settings', 'admin'], ['requirement-options', 'admin']]) {
  const p = await open(page, user);
  check(`${page}: boots and renders the shell`, !!p.$('.sidebar') && !!p.$('.topbar'));
  // Unmocked secondary endpoints are allowed to 404; only real script errors count
  const bad = p.errors.filter((e) => !/Unmocked|Request failed|404/.test(e));
  check(`${page}: no script errors`, bad.length === 0, bad.slice(0, 2).join(' | '));
  p.close();
}

// ------------------------------------------------------------------ booking creation wizard (employee)
{
  const state = makeState();
  const p = await open('booking-form', 'employee', { state });
  const step = () => p.$('.wiz-steps .is-current .t')?.textContent;
  check('form: starts on Event step with 5 steps listed', step() === 'Event' && p.$$('.wiz-steps li').length === 5);
  check('form: department resolved without asking', /Finance/.test(p.$('#department-summary').textContent) && /Mia Manager/.test(p.$('#department-summary').textContent));
  check('form: summary panel explains the approval route', /department manager/.test(p.$('#summary').textContent));

  click(p.$('#btn-next')); await sleep(30);
  check('form: required fields block Next and show messages', step() === 'Event' && p.$$('.form-error:not(.hidden)').length >= 3, `errors=${p.$$('.form-error:not(.hidden)').length}`);

  setVal(p, '#title', 'Budget planning'); setVal(p, '#purpose', 'Plan the annual budget'); setVal(p, '#eventType', 'Meeting'); setVal(p, '#attendees', '8');
  click(p.$('#btn-next')); await sleep(300);
  check('form: valid Event step moves to Venue', step() === 'Venue');
  const cards = p.$$('.venue-card');
  check('form: venue cards (inactive venue hidden, maintenance shown but unavailable)', cards.length === 3 && /Under maintenance/.test(p.$('.venue-grid').textContent) && !/Retired Room/.test(p.$('.venue-grid').textContent));
  check('form: venue card shows capacity, facilities, description, fit', /Capacity 12/.test(cards[0].textContent) && /Projector/.test(cards[0].textContent) && /Quiet room/.test(cards[0].textContent) && /Fits your group/.test(cards[0].textContent));
  check('form: real free-time hint per venue', /h free in the next 7 days|Fully booked/.test(p.$('.venue-grid').textContent));

  click(p.$('#btn-next')); await sleep(30);
  check('form: Venue step cannot be skipped', step() === 'Venue' && !p.$('.form-error[data-for="venueId"]').classList.contains('hidden'));
  click(p.$$('.venue-card').find((c) => /Old Hall/.test(c.textContent))); await sleep(30);
  check('form: unavailable venue cannot be chosen', !p.$$('.venue-card.is-selected').length);
  click(p.$$('.venue-card').find((c) => /Boardroom/.test(c.textContent))); await sleep(500);
  check('form: choosing a venue selects it and updates the summary', p.$$('.venue-card.is-selected').length === 1 && /Boardroom/.test(p.$('#summary').textContent));

  click(p.$('#btn-next')); await sleep(50);
  check('form: Schedule step shows availability picker', step() === 'Schedule' && !!p.$('.mini-cal'));
  click(p.$('#btn-next')); await sleep(30);
  check('form: schedule is required before continuing', step() === 'Schedule');

  const wed = nextWeekday(3);
  if (!p.$(`[data-date="${wed}"]`)) { click(p.$('[data-nav="1"]')); await sleep(300); }
  const sunday = p.$$('.mini-cal button').find((b) => new Date(b.dataset.date + 'T00:00:00').getDay() === 0);
  check('form: closed days are disabled with a reason', !sunday || (sunday.disabled && /closed/i.test(sunday.title)));
  click(p.$(`[data-date="${wed}"]`)); await sleep(60);
  const slotBy = (t) => p.$(`[data-slot="${parseInt(t.slice(0, 2)) * 60 + parseInt(t.slice(3))}"]`);
  check('form: operating hours shown for the day', /Operating hours 8:00 AM – 5:00 PM|Operating hours 08:00/.test(p.$('.avail-head .hours').textContent), p.$('.avail-head .hours')?.textContent.trim().slice(0, 80));
  check('form: booked slot is disabled and labelled', slotBy('10:00').disabled && /Booked/.test(slotBy('10:00').getAttribute('aria-label')));
  check('form: blocked period is disabled and labelled', slotBy('12:00').disabled && /Unavailable/.test(slotBy('12:00').getAttribute('aria-label')));
  check('form: gap next to a booking is labelled (not colour only)', /Gap/.test(slotBy('09:30').getAttribute('aria-label')) || /Gap/.test(slotBy('11:00').getAttribute('aria-label')));
  check('form: pending request flagged but not blocking', slotBy('14:00').classList.contains('has-pending') && !slotBy('14:00').disabled);
  check('form: reservations listed with title and reference', /Budget review/.test(p.$('.res-list').textContent) && /VB-2030-0042/.test(p.$('.res-list').textContent));
  check('form: legend labels all states', ['Available', 'Booked', 'Your selection', 'Closed'].every((w) => p.$('.legend').textContent.includes(w)));

  click(slotBy('08:00')); await sleep(40);
  check('form: clicking a free slot selects start (default 1 hour)', /8:00 AM – 9:00 AM/.test(p.$('#summary').textContent) || /08:00/.test(p.$('#summary').textContent), p.$('#summary').textContent.slice(0, 200));
  click(p.$('#btn-next')); await sleep(300);
  check('form: Additional step lists equipment', step() === 'Additional' && /Projector/.test(p.$('#requirements-box').textContent));
  click(p.$$('.req-check')[0]); setVal(p, '#additionalRequirements', 'Need a U-shaped layout');
  click(p.$('#btn-next')); await sleep(60);
  check('form: Review step shows all details', step() === 'Review' && ['Budget planning', 'Boardroom', 'Plan the annual budget', 'Projector', 'U-shaped'].every((w) => p.$('#review').textContent.includes(w)), p.$('#review').textContent.slice(0, 200));
  check('form: Review shows requester and approval route', /Ana Employee/.test(p.$('#review').textContent) && /department manager/.test(p.$('#review').textContent));
  check('form: Edit link returns to a section', !!p.$('#review [data-edit="2"]'));
  check('form: submit button only on Review', !p.$('#btn-submit').classList.contains('hidden') && p.$('#btn-next').classList.contains('hidden'));

  p.$('#booking-form').dispatchEvent(new p.w.Event('submit', { bubbles: true, cancelable: true })); await sleep(300);
  const posts = state.calls.filter((c) => c.method === 'POST' && c.path === '/bookings');
  check('form: exactly one create request was sent', posts.length === 1, `posts=${posts.length}`);
  const body = posts[0]?.body || {};
  check('form: payload carries title, venue, date and times', body.title === 'Budget planning' && String(body.venueId) === '1' && body.date === wed && body.startTime === '08:00' && body.endTime === '09:00', JSON.stringify(body).slice(0, 200));
  check('form: payload carries purpose, category, attendees, department, equipment', body.purpose && body.eventType === 'Meeting' && String(body.attendees) === '8' && Number(body.departmentId) === 1 && body.requirements?.length === 1, JSON.stringify(body).slice(0, 300));
  check('form: confirmation screen with reference and next step', !p.$('#submit-success').classList.contains('hidden') && /VB-2030-/.test(p.$('#success-details').textContent) && /manager/.test(p.$('#success-next').textContent));
  check('form: confirmation links to the new booking', /booking-details\.html\?id=\d+/.test(p.$('#success-view').getAttribute('href')));
  clean(p, 'booking-form wizard'); p.close();
}
{
  // Reviewing Officer: the form explains independent review
  const p = await open('booking-form', 'officer');
  check('form (officer): explains a different Reviewing Officer decides', /different Reviewing Officer/.test(p.$('#summary').textContent));
  p.close();
}
{
  const p = await open('booking-form', 'manager');
  check('form (manager): explains it goes directly to the Reviewing Officer', /directly to a Reviewing Officer/.test(p.$('#summary').textContent));
  p.close();
}
{
  // conflict returned by the server on submit: person is sent back to the schedule with a clear message
  const state = makeState();
  const realFetch = makeFetch(state, USERS.employee);
  const p = await open('booking-form', 'employee', { state });
  p.w.fetch = async (url, opts) => (opts?.method === 'POST' && /r=%2Fbookings$/.test(url) ? { ok: false, status: 409, json: async () => ({ message: 'That time is already booked.' }) } : realFetch(url, opts));
  setVal(p, '#title', 'T'); setVal(p, '#purpose', 'P'); setVal(p, '#eventType', 'Meeting'); setVal(p, '#attendees', '4');
  click(p.$('#btn-next')); await sleep(300);
  click(p.$$('.venue-card')[0]); await sleep(400); click(p.$('#btn-next')); await sleep(60);
  const wed = nextWeekday(3);
  if (!p.$(`[data-date="${wed}"]`)) { click(p.$('[data-nav="1"]')); await sleep(300); }
  click(p.$(`[data-date="${wed}"]`)); await sleep(60);
  click(p.$(`[data-slot="${8 * 60}"]`)); await sleep(40);
  click(p.$('#btn-next')); await sleep(300); click(p.$('#btn-next')); await sleep(60);
  p.$('#booking-form').dispatchEvent(new p.w.Event('submit', { bubbles: true, cancelable: true })); await sleep(400);
  check('form: server conflict returns to Schedule and explains', p.$('.wiz-steps .is-current .t')?.textContent === 'Schedule' && /already booked/i.test(p.text()));
  check('form: submit stays usable after a failure', !p.$('#btn-submit').disabled && /Submit booking request/.test(p.$('#submit-label').textContent));
  p.close();
}

const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} smoke checks passed.`);
if (failed.length) { console.log('\nFAILED:\n' + failed.map((f) => ` - ${f.name}${f.detail ? ' — ' + f.detail : ''}`).join('\n')); process.exit(1); }
