# Test report: UI/UX redesign and booking experience

**Read this first.** The work was done in an environment with **no web browser, no PHP web server and no SQL Server**.
So everything below is split honestly into (A) what was actually executed and passed, and (B) what still needs a human
pass on your machine. Nothing in section B is claimed as verified.

## A. What was executed (all passing at hand-over)

| # | Check | How it was run | Result |
|---|-------|----------------|--------|
| 1 | PHP syntax, every backend and test file | `php -l` (PHP 8.3) on 31 files | clean |
| 2 | Front-end integrity: every page and module parses, every `import` resolves **and every imported name is really exported**, no page is truncated (`</html>`, matching `<script>` tags), no missing assets, no links to missing pages, sidebar links exist | `node tests/js/check-imports.mjs` (24 modules, 20 pages) | no problems |
| 3 | Availability logic (free / booked / blocked / buffer gap / closed / past / pending, duration choices, free-hours maths) | `node tests/js/availability.test.mjs` | 10 pass |
| 4 | Approval-progress logic (employee path, manager path, no-manager escalation, rejection, decline, reschedule, cancel) | `node tests/js/progress.test.mjs` | 9 pass |
| 5 | **UI smoke test**: each page's real scripts run in jsdom against a **mocked API** (test-only fixtures in `tests/js/smoke/`) | `cd tests/js && npm install && node smoke/run.mjs` | **155 / 155 pass** |
| 6 | Harness sanity (mutation test): deliberately broke a permission check, a list scope and a render path; the smoke test failed each time, then passed again after restoring | manual | 3 / 3 caught |
| 7 | Multi-day blocked-period splitting and day iteration (new PHP logic) | extracted and run with `php -r` | correct |

### What the smoke test (item 5) covers, by your section 15 list

**Login and navigation:** correct sidebar per role (Employee, Manager, Reviewing Officer, Administrator); employees have
no admin links; active link highlighted; header shows name and role; every page boots with no script errors.
*(The login form submit and logout were not driven; see B.)*

**Booking creation:** the full five-step flow as an Employee: required-field blocking with messages; department resolved
automatically; venue cards (capacity, facilities, description, fit, 7-day free time); maintenance venue cannot be chosen;
inactive venue hidden; availability picker shows booked, blocked, gap, pending and closed states with text labels, legend,
operating hours and reservation list; closed days disabled; slot selection; equipment list; review screen with all
details; **exactly one** create request sent with the correct payload (title, venue, date, times, purpose, category,
attendees, department, equipment); confirmation screen with reference and next step. A server **409 conflict** returns the
person to the Schedule step with the message. Manager and Reviewing Officer see the correct approval-route explanation.

**Booking management:** All Bookings page size, pager, search, status tiles as filters, Clear filters, `?group=` deep
link, rows link to the right booking id. My Bookings shows only the user's own. Details open the right record and never
remain on "Loading": missing booking (404) and permission (403) and missing id each show a specific message.

**Approval (UI side):** the details page shows only actions the (mock) backend flags: manager sees Validate / Request
revision / Reject; officer sees Approve / Decline / Propose reschedule on someone else's request but **none on their own**;
Administrator cannot approve others' bookings; requester sees Accept / Decline proposal. Pending Requests lists only what
awaits the user, never their own, oldest first, long waits highlighted.

**Rescheduling (UI side):** original vs proposed shown; proposal dialog opens the live availability picker; decline wording
keeps the original schedule.

**Other:** calendar month/week/day, closed/blocked shading, event search, range-limited loading; venues (inactive filter,
Activate); users (role filter, search, assigned manager); notifications (unread highlight, mark read calls the API);
dashboards (tiles computed from data, officer count excludes own request).

### Important limits of item 5
It proves the front-end code renders and behaves correctly **given** API responses shaped like the real ones. The mock
re-implements the permission flags, so it cannot prove the PHP computes them identically. That is what the PHP tests below
are for, but they were not run here.

## B. Not run here: please do these on your machine

1. **Apply migrations** `database/16_workflow_alignment.sql`, `database/17_booking_experience.sql` and `database/18_remove_stock_scope.sql` (existing databases, in that order).
2. **Run the PHP test suites** against a `*_Test` database: `vendor/bin/phpunit`. New or changed:
   `tests/WorkflowSpecTest.php` (approval rules, from the previous task) and `tests/BookingExperienceTest.php`
   (event title, availability details, pending requests, per-day windows, equipment stock shared across venues, no stock scope, new venue has no facilities, deleting options keeps booking history). These were written and linted but **not executed**.
3. **Real-browser pass** (Chrome or Edge, then a phone or devtools device mode). Widths worth checking: 1440, 1024, 768, 390.
   - [ ] Login works for all four roles and logout works; each role lands on its dashboard.
   - [ ] Sidebar collapse remembers its state; mobile drawer opens and closes.
   - [ ] **Employee** creates a booking end to end; the new booking appears in My Bookings and in the manager's queue.
   - [ ] **Manager** validates it; it moves to the Reviewing Officer queue; **Reviewing Officer** approves; requester is notified.
   - [ ] Manager, Reviewing Officer and Administrator each create a booking; none can approve their own.
   - [ ] Pick a time that someone else books meanwhile; submit shows the conflict and returns to the Schedule step.
   - [ ] Reschedule: propose, accept (status becomes Rescheduled), propose, decline (original schedule kept).
   - [ ] Booking history and the approval progress list the right people and times after each action.
   - [ ] Venue with operating hours and a blocked period: closed days and blocked slots appear unavailable in the form and calendar.
   - [ ] No horizontal scrolling of the page (tables may scroll inside their own box); modals fit on a phone.
   - [ ] Tab through the booking form with the keyboard; slot buttons announce their state.
4. **Visual review** of the pages that only received the new palette, fonts and components, not a redesign:
   Settings, Reports, Activity logs, Departments, Requirement options. They share the same head, tokens and components but
   were not looked at in a browser.

## C. Known limitations and incomplete items

- **Not visually verified** (no browser available): spacing, alignment and responsive behaviour are by CSS review and DOM
  tests, not screenshots. Expect to make small spacing tweaks.
- **Supporting documents:** the backend has no attachment support, so no upload field was added (nothing fake was shown).
- **Venue images:** venues store no images, so none are shown. A description needs migration 17.
- **Assigned reviewer:** the system has no per-officer assignment. The page shows "Any independent Reviewing Officer"
  until someone decides, then the actual decider.
- **Lists load fully and filter in the browser** (pagination is client-side). Fine for hundreds or low thousands of
  bookings; very large datasets would need server-side paging.
- **Calendar shows one venue at a time** (by design, so occupied and free time stays unambiguous).
- **Availability is a snapshot.** Someone can book the same slot after you load it; the server re-checks on submit and the
  form handles that case.
- **Requires internet** for Tailwind (CDN) and Google Fonts, as before. Offline, fonts fall back to system fonts and the
  Tailwind-based legacy pages lose utility styling.
- **Booking-trend chart** reflects the bookings the API returns for that role (a Manager sees their scope).
- Files still carrying legacy names for compatibility: stored status value `Pending HR Decision` (shown as "Pending Review").
