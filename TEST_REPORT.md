# TEST REPORT — Venue Booking System

**Date:** 2026-12-01  
**Environment limitations:** No SQL Server instance and no full browser automation available in the build environment. PHP CLI syntax checks and static analysis were performed. End-to-end runtime verification requires a configured IIS + SQL Server environment.

## Tests executed (static / code-level)

### 1. Role & permission consistency
- [x] Permissions.php MAP contains exactly the four roles + Administrator privileges.
- [x] Auth::isReviewingOfficer recognises ReviewingOfficer, Administrator, and legacy HR/FinalValidator + configured user IDs.
- [x] Frontend isReviewingOfficer / canHrAct / canManagerAct aligned with backend.
- [x] Sidebar and app.js routing map ReviewingOfficer (and legacy HR) to reviewing-officer-dashboard.html.

### 2. Booking creation workflow
- [x] Employee → initial status = Pending Manager Validation (or Pending HR Decision if no manager).
- [x] Manager → initial status = Pending HR Decision, manager stage skipped, cannot self-validate.
- [x] ReviewingOfficer / Administrator → initial status = Pending HR Decision (independent approval required; previously auto-Approved).
- [x] Self-approval of own request is rejected with 403 in approve, decline, reschedule, validate.

### 3. Status strings
- [x] All frontend conditionals, filters, and dashboard queries use the exact backend string "Pending HR Decision".
- [x] Status badge MAP contains the correct keys.
- [x] BookingWorkflow TRANSITIONS remain the single source of truth for allowed transitions.

### 4. Action visibility on booking-details
- [x] Manager sees Validate / Request revision / Reject only on Pending Manager Validation and only when not the requester.
- [x] Reviewing Officer / Admin sees Approve / Decline / Reschedule only on Pending HR Decision / Manager Validated and only when not the requester.
- [x] Owner sees Accept / Decline proposal or Resubmit only on Reschedule Proposed / Revision Requested.
- [x] Emergency override available to non-owner Reviewing Officer / Admin on Approved / Rescheduled.

### 5. Reschedule flow (code path review)
- [x] Proposal stores alternative schedule without overwriting original.
- [x] Requester accept → updates schedule + re-validates availability + history entry.
- [x] Requester decline → returns to Pending HR Decision or allows withdrawal; original schedule preserved when still valid.
- [x] Self-proposal blocked.

### 6. Conflict & capacity
- [x] create() and approve() both call findConflict inside a transaction.
- [x] Capacity / stock check performed on create and on approve.
- [x] Concurrent approve protected by UPDATE ... WHERE Status IN (...) + rowCount check.

### 7. PHP syntax
- [x] `php -l` clean on BookingService.php, Auth.php, Permissions.php, BookingWorkflow.php, api/index.php.

## Features verified by code inspection (runtime confirmation required on target environment)
- Full Employee → Manager → Reviewing Officer path.
- Manager direct-to-Reviewing-Officer path.
- Independent decision for RO/Admin bookings.
- Dashboard counts and pending lists.
- Timeline history entries.
- Notification triggers on key transitions.
- Calendar and venue availability filters.

## Features that still need external services
- Actual e-mail delivery (MailService / SMTP).
- SQL Server connection and migration application.
- Browser end-to-end UI testing (click-through of all roles).
- Concurrent double-booking race under load (logic is present; needs load test).

## Known remaining limitations
- Per-venue operating hours / blackout dates exist in schema/settings but full UI + enforcement surface is partial.
- Configurable multi-stage approval rules table is present but not fully driven by admin UI.
- Automatic completion / no-show jobs require a scheduled task / cron equivalent.
- No full PHPUnit suite was executed (phpunit not present in environment).

## Recommendation for acceptance testing
1. Apply migrations (including 15_reviewing_officer_migration.sql).
2. Log in as employee, manager, reviewing officer (hr), admin using seed accounts.
3. Create bookings under each role and walk the full approval / reschedule / reject paths.
4. Confirm no self-approval is possible and that action buttons appear only for the correct actor.
