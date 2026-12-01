# CHANGELOG — Venue Booking System (Complete Repair)

## 2026-12-01 — Full workflow alignment, role consistency, independent approval

### Critical workflow fixes
- **Booking creation (`BookingService::create`)**
  - Problem: ReviewingOfficer and Administrator bookings were auto-approved (bypassing independent review).
  - Change: All roles now require independent approval. Manager → Pending HR Decision. ReviewingOfficer / Administrator → Pending HR Decision. Employee → Pending Manager Validation (or escalate if no manager).
  - Expected: No self-approval path exists. Every booking goes through at least one independent reviewer.

- **Approve / Decline / Reschedule self-action guards**
  - Problem: Legacy code allowed RO/Admin to approve their own still-pending bookings.
  - Change: Hard forbid any user from approving, declining, or proposing reschedule on their own request.
  - Expected: "You cannot approve your own request. Another Reviewing Officer or Administrator must decide."

### Status consistency
- Frontend was using mixed "Pending Review Decision" / "Pending HR Decision".
- Standardized all frontend filters, conditions, dashboards, and action visibility on the backend status string **"Pending HR Decision"** (kept for DB/historical compatibility).
- UI labels display "Pending Review" / "Reviewing Officer" where user-facing.

### Role model (exactly 4 roles)
- Administrator, ReviewingOfficer, Manager, Employee.
- Legacy HR / FinalValidator still recognised in Auth::isReviewingOfficer and frontend for migration safety, but new code and seeds use only the four roles.
- Sidebar, routing, dashboards, and permission maps aligned.

### Frontend action visibility (`booking-details.html`)
- Problem: Actions bar (Approve / Decline / Reschedule / Validate) did not appear for authorized users because of status name mismatch and incomplete role checks.
- Change: Correct status list, complete isReviewingOfficer detection, explicit `!isOwner` guard on final decision actions, Manager cannot validate own request.
- Expected: Correct action buttons appear only for the authorized non-owner user on the correct status.

### Pending requests & dashboards
- Pending list and HR/Reviewing Officer dashboards now correctly filter and sort by "Pending HR Decision".
- Role checks cleaned (array includes for ReviewingOfficer / Administrator + legacy).

### Other
- History messages updated to reflect new independent-approval wording.
- Notification text references Reviewing Officer instead of HR where appropriate.
- Preserved existing emergency override, queue, competitor resolution, and reschedule proposal/accept/decline flows.

## Files primarily touched
- backend/lib/BookingService.php
- pages/booking-details.html
- pages/pending-requests.html
- pages/all-bookings.html
- pages/hr-dashboard.html / reviewing-officer-dashboard.html
- pages/employee-dashboard.html
- pages/calendar.html
- pages/booking-form.html
- components/sidebar.js / js/app.js (already largely aligned)

## Not changed (intentionally)
- Database status column values remain "Pending HR Decision" for compatibility.
- Existing migration 15_reviewing_officer_migration.sql still valid.
- Security hardening deferred per request (focus on functional correctness).
