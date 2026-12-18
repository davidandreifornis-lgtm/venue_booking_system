# Update: management-oriented Reports (daily operational report)

The Reports module is now a concise report for management, driven by the date filter (one day by default, or any period up to 366 days).
The Reports page and the PDF use the same data (`ReportService::collect()`), so they always agree.

1. **Daily Overview**: total / approved / pending / rejected-cancelled / venues used, with a short paragraph.
2. **Venue Utilization Summary**: every registered venue (zero-booking venues included; deactivated ones only if they have bookings in the period). Venue, Total, Approved, Pending, Occupied Hours, plus a utilization indicator (occupied hours / operating hours: High 60%+, Moderate 30-59%, Low, Unused). Busiest, least utilized and no-booking venues are named underneath.
3. **Booking Activity Summary**: two-hour periods by start time (Bookings, Approved, Pending, Overlaps, Activity) with a short interpretation.
4. **Important Booking Highlights**: only items needing attention: pending bookings (longest wait first, flags for >48 h, passed event dates, SLA-overdue), overlapping schedules (confirmed overlaps vs competing requests), significant schedule changes (emergency overrides, accepted reschedules, cancellations of approved bookings, revisions that moved venue/date/time) and venues marked unavailable that still have upcoming bookings.
5. **Management Conclusion**, and a PDF with the same structure that runs to as many pages as needed.

Definitions: *Approved* = Approved / Rescheduled / Completed. *Pending* = every unresolved request (manager, reviewing officer, revision requested, reschedule proposed). Bookings are counted by event date. Occupied hours count approved bookings only, overlaps counted once.

Changes: `GET /reports/daily` (new), `/reports/export-pdf` rebuilt, `pages/reports.html` rebuilt (no charts), Reports link added to the Reviewing Officer and Administrator navigation (this replaces the earlier "no Reports tab" decision), dashboard "Generate report" panel now defaults to today and links to the page. The older JSON endpoints (`/reports/overview`, `utilization`, `peak-hours`, ...) are unchanged. Tests: `tests/ReportServiceTest.php` (pure, no booking data needed) and new Reports checks in `tests/js/smoke`.

---

# Update: full-booking edits, documented changes, one-page PDF report, editable logo, "See more" modals

**Apply `database/19_booking_revisions.sql` and `database/20_branding.sql` once** (safe to re-run; new installs get both through `00_FULL_RESET.sql`).
Until it is applied everything still works; the one-line history entry is still written, but the field-by-field
records are not.

## 1. Revision and emergency override now edit the whole booking
* **Revision (requester):** *Edit & resubmit* now opens the full booking: title, category, purpose, attendees,
  department, venue, date/time (with the live availability picker), equipment with quantities and special
  requirements. The same validation as a new request applies. If the department changes, the booking is re-routed
  to the right manager. Resubmitting also fixes a routing gap: Reviewing Officer / Administrator requesters now go
  straight to the final decision instead of waiting at a manager stage that does not exist for them.
* **Override (Reviewing Officer / Administrator):** *Emergency override* can now **edit or move** the whole booking
  (same fields as above) or **cancel** it. Send only what changes. The original "nearest free slot" behaviour is
  still there (`autoSlot`, or send no fields). A detail-only edit (e.g. head count) keeps the booking's status and
  its original approval; changing venue/date/time marks it *Rescheduled* as before. Taking the freed time for yourself
  still works (`takeOver`, now with `takePurpose` / `takeAttendees`; the old `purpose` / `attendees` names still work
  for older clients).
* While editing, the booking's own time slot and equipment count as free (`exclude=<bookingId>` on the venue and
  equipment availability endpoints; honoured only for the booking's owner or people who can see all bookings).

## 2. Every change is documented
* New tables `BookingRevisions` (who, role, when, why, status before/after) and `BookingRevisionChanges` (field,
  old value, new value). One row per edit, one row per changed field, saved in the same transaction as the edit.
* `GET /bookings/{id}` returns them as `changeLog`. Status history gets a readable line, and the requester,
  manager and Reviewing Officers are notified with the list of changes and the reason.
* Cancelling by override and resubmitting without changes are recorded too.

## 3. PDF report: one page, Reviewing Officer and Administrator only
There is no Reports tab any more. The **Reviewing Officer and Administrator dashboards** have a **Generate report** panel at the top of the side column: pick a
period (this month by default) and press **Generate report (PDF)** (`GET /reports/export-pdf`, permission `reports.view`, which only
those two roles have). The report is **one A4 page**: key figures, auto-written highlights,
two small charts side by side (request outcomes, demand by start hour) each with a "how to read this" explanation,
venue and department tables, and the latest overrides and revisions with their reason and what changed. If a period
has more than fits, the layout trims bullets and table rows step by step; it never runs onto a second page. Full
per-booking change records stay on each booking page. The export is written to the activity log.

## 4. Editable company logo
**Settings -> Company logo** (Administrator): preview, **Upload new logo** (PNG or JPEG, up to 2 MB, 16-4000 px) and
**Use the default logo**. The logo is stored in the database (`BrandingAssets`, migration 20), so changing it never
needs file access on the server. The next report uses it straight away. Transparent and palette PNGs are flattened
onto white automatically (no extra PHP extension needed). With no upload, `assets/logo-ameuropharma.jpg` is used.
The same logo is also shown at the **top left of the sidebar**, in place of the small icon next to "Venue Booking /
Reservation system", and on the **sign-in page** (the icon stays if no logo loads). `GET /branding/logo` is public so the sign-in page can show it; it uses an ETag so
a new upload appears on the next page load.
API: `GET /branding/logo`, `GET /branding/logo/info`, `PUT /branding/logo`, `DELETE /branding/logo`.

## 5. Booking page: less clutter
Event, schedule, equipment, comments and edits are shown directly on the page. Only **People** and **History** have a
**See more** button, and each opens a modal with just that section (not the whole booking). Booking lists have a single
**See more** per row (no separate Open button; the modal links to the full booking page). Pending requests,
Notifications and Activity logs keep one short line per row with **See more**.

## Also fixed along the way
* The old Reports page showed "Chart is not defined" (it never loaded Chart.js, already the case before). The page is now
  removed together with its sidebar entries; the dashboards' export panel replaces it.
* **Logo (and any image or PDF from the API) arrived corrupted:** `backend/lib/Auth.php` started with a blank line, which
  was sent before every response. Harmless for JSON, but it made the logo image undecodable in the browser, so it never
  showed. The blank line is removed. `tests/js/assets.test.mjs` guards against this and the missing-library problem.
* Activity logs page read `details` but the API sends `detail`, so the Details column was always empty.

## Known, not changed
* Deleting a user who has acted on a booking tries to clear `BookingHistory.ChangedByUserId`; the table is called
  `BookingStatusHistory`, so that foreign key is not cleared. The new revision table *is* handled.
* The activity-log category filter buttons are not applied by the API.

## Tests
* `node tests/js/detail.test.mjs` (new), `node tests/js/check-imports.mjs`, the smoke test (164 checks).
* `tests/BookingRevisionTest.php` (new, needs the SQL Server test database; not run here).

---

# Changes in this update

## New behaviour

### 1. Competing requests are handled automatically
Several requests may wait for HR at the same time. **HR still gives the final verdict.** When HR approves one:

* every other request that overlaps it (buffer included) and is waiting for HR is handled automatically, oldest
  "reached HR" first;
* **Moved** (default): the request gets the nearest free slot (same venue, same length, closest to the original
  time on the same day, then the following 7 days). It goes to the requester as a *Reschedule Proposed*; they
  accept (booking confirmed at the new time) or reject (booking declined). If no slot is free it is **declined**
  with an explanation.
* **Declined**: the request is declined straight away.

Admin chooses between the two in **Settings → Booking rules → "When HR approves a booking, competing requests…"**
(setting `conflict_auto_action`).

A request whose manager validates it *after* the slot is already confirmed is handled the same way immediately,
instead of waiting in HR's queue with a guaranteed conflict error.

"First manager-approved goes first": HR's pending list is now sorted by the time each request reached HR
(manager validation time, or creation time for Manager-made requests), shows a **Reached HR** column and a
**Same-time requests** column ("Competes with VB-…, reached HR first"). The Approve dialog lists exactly which
requests will be handled and warns when another request reached HR before this one. HR can still approve either.

### 2. Emergency override of an approved booking (HR and Administrator)
On the booking page, an approved / rescheduled booking now has an **Emergency override** button:

* **Move it to another time** – you pick date/start/end, or leave them empty for the nearest free slot. The move
  is immediate (the requester does not have to accept) and the old slot is free right away.
* **Cancel it** – immediate.

A written reason is mandatory. The requester and the department manager are notified, the reason is stored in
the booking history and activity log (`booking.emergency_override`), and you cannot override your own booking.
After overriding, HR can book the freed slot directly as usual.

## Fixes made along the way
* `BookingService::approve()` is now one atomic step (conflict check + stock check + status change in a
  transaction, guarded by the current status). Two HR users can no longer confirm the same slot, or decide the
  same request, at the same instant.
* Booking page: the requester's **Accept / Reject new schedule** and **Edit & resubmit** buttons were never
  shown (the Actions panel only appeared for HR/Manager). They now appear, which the automatic reschedule needs.
* Booking page now shows the cancellation reason.

## Files changed / added
Backend: `backend/lib/BookingService.php`, `backend/lib/Permissions.php` (new `booking.override`),
`backend/lib/Settings.php`, `backend/api/index.php` (routes `POST /bookings/{id}/emergency-override`,
`GET /bookings/{id}/competing`, new setting validation).
Frontend: `js/api.js`, `pages/booking-details.html`, `pages/pending-requests.html`, `pages/settings.html`.
Database: `database/10_conflict_rules.sql` (optional – only adds the setting row; the app falls back to
`reschedule` without it). No table changes.
Tests: `tests/ConflictResolutionTest.php` (11 tests), `tests/README.md` (script list).

## How to install the update
1. Copy these files over your project (or unzip over it). Nothing else in your project was touched.
2. Optional: run `database/10_conflict_rules.sql` in SSMS.
3. Hard-refresh the browser (Ctrl+F5) so the updated scripts load.

## Not changed (still open from FINDINGS.md)
The database password in `backend/config/*.php` and git history, debug mode, public health endpoints, demo
accounts, the Manager `scope=all` listing, unescaped `purpose` on the employee dashboard, email delivery,
reports and backup procedure were **not** part of this request and are unchanged.

## Verification status
This update was written without PHP or SQL Server available, so **none of it has been executed**. The JavaScript
was syntax-checked with Node and the PHP was checked for balanced structure only. Run
`vendor/bin/phpunit tests/ConflictResolutionTest.php` against your `_Test` database before deploying.

## Nice-to-have features (2026-10-20)

All additions are **additive**. Existing create / approve / validate / settings flows are unchanged unless the new tables exist and the related setting is enabled.

### 1. E-mail notifications
- `MailService` + extended `NotificationService`
- Settings: `email_enabled`, `email_from`, `email_smtp_*`
- Columns on `Notifications`: EmailStatus, EmailError, EmailSentAt
- Failures are written to the activity log (`email_failed`)

### 2. Reports & analytics
- New page `pages/reports.html` (HR + Administrator)
- API: `/reports/utilization`, `/reports/peak-hours`, `/reports/turnaround`, `/reports/status-summary`
- Permission: `reports.view`

### 3. Per-venue operating hours & blackouts
- Tables `VenueOperatingHours`, `VenueBlackouts`
- API: `/venues/{id}/hours`, `/venues/{id}/blackouts`, `DELETE /blackouts/{id}`
- `VenueScheduleService::validateSlot` is called from `BookingService::validatePayload` (skipped if tables missing)

### 4. Recurring bookings (weekly)
- Columns on `Bookings`: RecurrenceParentId, RecurrenceRule, IsRecurrenceInstance
- `RecurrenceService::expandSeries` + `POST /bookings/{id}/expand-recurrence`
- Rule example: `FREQ=WEEKLY;BYDAY=TU,TH;COUNT=8`

### 5. Calendar polish
- iCal export: `GET /calendar/ical?from=&to=`
- Find free rooms: `GET /venues/find-free?date=&start=&end=&capacity=`

### 6. Settings audit
- `Settings::set` now writes `settings.change` to the activity log with before/after values

### 7. Mobile UX
- Expanded `@media` rules in `shell.css` and `components.css` for sidebar, tables, modals, forms

### 8. Configurable approval rules (schema ready)
- Table `ApprovalRules` + setting `approval_rules_enabled` (default 0 = keep current hard-coded map)
- Seeded with Manager / HR / Admin rules matching existing behaviour

### Database
Run `database/11_nice_to_have.sql` after the existing 01–10 scripts.

## Process-flow hardening (2026-10-20)

Run `database/12_process_flow.sql` after 11.

### Slot policy = Option B (queue)
- Pending requests do **not** hold the venue.
- First request to **reach HR** (manager validation time, or create time for Manager-made requests) wins when HR approves.
- `GET /bookings/{id}/queue` returns position and competitors for transparency.
- Ordering uses `ReachedHrAt` (set when entering Pending HR).

### State machine
- `BookingWorkflow` defines allowed transitions; mutating actions call `assertTransition`.

### Manager stage
- Managers may only validate **their own department**.
- No active department manager → create goes straight to **Pending HR**.
- `manager_sla_days` (default 3): `POST /bookings/escalate-manager-sla` moves overdue Pending Manager → Pending HR.

### HR/Admin direct bookings
- (Reverted) HR/Admin bookings are confirmed immediately again; a note is optional.

### Revision
- HR/Admin can request revision from Pending HR (not only Manager from Pending Manager).
- `max_revisions` (default 2) blocks further revision requests.

### Reschedule reject
- Default is **keep** original schedule and return to previous status (not auto-decline).
- Pass `rejectAction: "withdraw"` to cancel instead.

### Lifecycle
- `POST /bookings/complete-past` → Approved/Rescheduled past end time become **Completed**.
- `POST /bookings/{id}/no-show` → **No-Show** (HR/Admin).
- User deactivate reassigns open Pending Manager items to HR and clears department manager link.

### Approve race
- Clearer error when another HR already decided (includes status / actor when available).

## Bug-fix pass (see BUGFIXES.md)
Reports page rebuilt, un-savable settings fixed, e-mail/SMTP hardened, queue/iCal permissions, recurrence safety,
UTC/local timestamp mix-up, stuck auto-proposals, and an emergency "book it for me now" option. Run
`database/10`, `11`, `12` if you have not, then the tests.
