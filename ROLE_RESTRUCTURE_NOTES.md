# Role Restructure: HR → Reviewing Officer

## Summary
- Replaced the **HR** role with **Reviewing Officer** (`RoleCode = ReviewingOfficer`).
- Consolidated **FinalValidator** into **Reviewing Officer**.
- The system now has exactly four main roles:
  1. Administrator
  2. Reviewing Officer
  3. Manager
  4. Employee

## Approval Workflow (unchanged sequence, updated actor)
Employee submits → Manager validates → **Reviewing Officer** performs final validation → Approved / Declined.

Status string `"Pending HR Decision"` is **preserved** for database compatibility and historical records. UI labels show "Pending Review" / "Reviewing Officer" where appropriate.

## Database
- New migration: `database/15_reviewing_officer_migration.sql` (safe for existing installs).
- `02_seed.sql` and `00_FULL_RESET.sql` updated for fresh installs (only 4 roles).
- Existing HR users keep the same RoleId (3) and login (hr / Hr@2026!xx); display name becomes Reviewing Officer.
- FinalValidator users are migrated to ReviewingOfficer.

## Key code changes
- `backend/lib/Permissions.php` — ReviewingOfficer permissions (former HR + FinalValidator).
- `backend/lib/Auth.php` — `isReviewingOfficer()` (legacy `isFinalValidator` alias kept).
- `backend/lib/BookingWorkflow.php` — currentApproverRole returns ReviewingOfficer.
- `backend/lib/BookingService.php` and API — role checks updated; status constants unchanged.
- Pages: `reviewing-officer-dashboard.html` (replaces hr-dashboard usage).
- Navigation, sidebar, login routing, booking details, pending requests, etc. updated.
- Labels updated throughout UI; historical approval records left intact.

## Manual steps after deploy
1. Run `15_reviewing_officer_migration.sql` on existing databases.
2. Clear browser cache / hard refresh so new JS and pages load.
3. Verify demo logins: admin, hr (now Reviewing Officer), manager, employee.
4. Test the full approval path as described in the original requirements.

## Tests performed (static)
- PHP role constants and permission maps updated.
- JS role routing and sidebar keys updated.
- SQL seed / migration syntax checked manually.
- Live SQL Server and end-to-end browser tests require a running environment (not available in this inspection session).

