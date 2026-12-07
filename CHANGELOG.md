# Changelog: UI/UX redesign and booking experience

## Latest additions
- **Delete requirement options** (Requirement Options page, Delete button). An option that nobody has requested is deleted.
  One that has been used in any booking cannot be deleted, because that would erase booking history; the page explains
  this and offers to set it to **Inactive** instead. Works on hosts that block HTTP DELETE (uses `POST .../remove`).
- **Fixed:** the venue form saved "Under maintenance", but the database only allows `Maintenance`, so saving that status
  would have failed. The stored value is now `Maintenance` and people still read "Under maintenance".
- **Demo data:** `database/98_demo_data.sql` adds your departments, the four venues, equipment options, demo logins for
  every role and 18 sample bookings in every status (with history and notifications).

## Earlier: "Stock is counted" removed (run `database/18_remove_stock_scope.sql`)
- The **Stock is counted** setting (Shared / Separately in each venue) is gone from Requirement Options, the API and the
  booking form. A venue now starts with **no equipment**; you list what each room really has in its **Facilities /
  equipment** field.
- Requirement options are the extras people can **request** when booking (projector, microphones, catering ...). Their
  stock is one pool shared by every venue, with the existing turnaround gap (`equipment_buffer_minutes`).
- Migration 18 drops the `StockScope` column. Options that used to be "Separately in each venue" are set to **unlimited**
  stock (listed when you run it) so they cannot wrongly block bookings.
- The short-lived "built-in options appear automatically under Facilities" idea was **not kept**; nothing is added to a
  venue unless you type it.

White-dominant, blue-accented interface with a much stronger booking flow. The PHP backend, SQL Server database,
authentication, roles, workflow rules and existing API endpoints are preserved. Backend changes are additive.

## Database (run `database/17_booking_experience.sql` once; `16_workflow_alignment.sql` first if not yet applied)
- `Bookings.EventTitle` (optional): short event name shown in lists, calendar and details (falls back to the purpose).
- `Venues.Description` (optional): shown on the venue cards in the booking form.
- Both columns are optional and the app keeps working if the migration has not been run (title and description are
  simply not stored). Fresh installs get them from `00_FULL_RESET.sql`.

## Design system
- New palette (white, `#F8FAFC`, blue `#2563EB` / `#1E40AF` / `#3B82F6`, light blues, slate text, `#E2E8F0` borders).
  Status colours: amber pending, green approved, red declined, blue rescheduled, gray completed/cancelled.
- Tokens in `assets/css/tokens.css`; one shared Tailwind theme (`assets/tailwind-config.js`) so legacy utility
  classes follow the same palette. Single sans-serif family (Inter, with system fallbacks). Removed the serif display
  font, the paper-noise overlay and the dark "ink" buttons.
- Compact density: smaller cards and radii (6 px), light shadows, tighter tables, no gradients.
- Every status shows as a labelled badge (never colour alone). Friendly labels (e.g. "Pending Review") are display
  only; stored status values are unchanged.

## Navigation and shell
- Compact grouped sidebar per role, active-state highlight, consistent icons, **collapsible** (remembered) on desktop,
  slide-in drawer on mobile.
- Clean top bar: page title, notifications bell with live **unread count**, user menu with name, email and role.
- Live "awaiting your action" count on the Pending Requests link for approvers.

## Booking creation (biggest change)
Replaced the single long form with a five-step guided flow and a live summary panel:
1. **Event**: title, purpose, category, attendees, requesting department (resolved automatically; asked once if unknown).
2. **Venue**: venue cards with capacity, location, description, facilities, status, "fits your group", and an
   at-a-glance "free hours in the next 7 days" computed from real bookings. Filter "fits my group", sort, and
   **compare up to 3 venues** side by side. Maintenance/inactive venues are clearly marked and cannot be chosen.
3. **Schedule**: month date picker plus a labelled **time-slot grid** (Available / Booked / Unavailable / Gap /
   Closed / Your selection / pending-request marker) with a legend, operating hours, closed days disabled with a reason,
   existing reservations listed (title and reference only for the owner and Reviewing Officers/Admins), and start/end
   selectors. Slots follow the server's rules (lead days, step, buffer, min/max duration, venue hours, blocked periods).
4. **Additional**: equipment with live stock for the chosen time, special requirements.
5. **Review**: full summary with Edit links per section, requester, and the approval route; submit only when every
   section is valid.
- Server conflicts on submit return the person to the Schedule step with the refreshed availability and a clear message.
- Deep links and shortcuts: `booking-form.html?venueId=…&date=…&start=…` (used by the calendar and venue pages) and
  **Book again** (`?from=ID`) copies an earlier booking's details so only the new time is needed.

## All Bookings / My Bookings
- Status tiles (also filters), search, status, date range, venue and department filters, Clear filters.
- Sortable, paginated, compact table with reference, event, requester, venue, date and time, status, last updated.
- Row click or View opens the correct Booking Details page. Clear empty and error states.

## Booking Details
- Header with reference, title, status, submitted date and **only the actions the backend permits** for the logged-in user.
- Main column: event, venue and schedule (original vs proposed side by side), requester, requirements and notes, history.
  Side column: status and pending action, assigned reviewer, **approval progress** (completed / current / pending /
  rejected / skipped with actor, time and remarks), important dates.
- New: **Cancel booking** (requester or Administrator), **Book again**.
- Propose reschedule now uses the live availability picker, so only a genuinely free slot can be proposed.
- Never stuck loading: 404, 403, network and server errors each show a specific message.

## Pending Requests
- Lists only what awaits the logged-in user (never their own booking), with stage and sort filters, event date range,
  search, **waiting time** and a highlight for requests waiting 48 hours or more.

## Calendar
- Month, week and day views; venue, department (admin/officer) and status filters; event search; today marker and
  now-line; closed hours and blocked periods shaded; click an empty time to start a booking there; click an event for
  details. Month view on phones shows compact markers.

## Dashboards (all real data, no placeholders)
- Employee: stats, prominent Create booking, needs-your-response, upcoming, recent activity.
- Manager: awaiting validation, validated, declined, department activity and upcoming.
- Reviewing Officer: awaiting final decision (excludes own requests), recent decisions, upcoming. **Fixed:** the
  dashboard asked for a status that does not exist, so it always showed zero.
- Administrator: totals, 6-month trend chart, recent activity, expired requests, system activity, shortcuts.

## Other pages
- **Venues:** table with description, facilities, status, search/filter, Hours, Schedule link, Deactivate and **Activate**
  (re-activation now restores the venue to bookable). Facilities and description are editable.
- **Users:** search plus role, department and status filters, **assigned manager** column, sortable and paginated.
- **Notifications:** message shown, unread highlighted, mark read, mark all read, unread filter. **Fixed:** the old page read
  a field that does not exist, so everything always looked unread.
- **Venue availability:** shows each venue's free time today, facilities and direct Book / Schedule links.
- **Login:** two-panel layout. Settings, Reports, Activity logs, Departments and Requirement options follow the new
  palette, fonts and components (head and styling unified; layouts otherwise unchanged).
- Responsive rules for tablet and mobile: collapsing grids, bottom-sheet modals, scrolling tables, single-column forms.

## Backend (additive)
- `GET /venues/:id/availability` now also returns per-day operating windows and closed days, blocked periods, pending
  requests (non-blocking) and, for owners and Reviewing Officers/Admins, which booking holds a slot.
- Booking payload: `title`, `validatedBy`, `decidedBy`, `decidedAt`. Venue payload: `description`, `equipment`, `facilities`.
- `actions.canCancel` flag mirrors the real cancel rule. Venue create/update store facilities; setting a venue to
  Available re-activates it.

## Removed
- Unused legacy `hr-dashboard.html`, the old booking calendar component, the old `js/calendar.js`, `noise.svg`.
