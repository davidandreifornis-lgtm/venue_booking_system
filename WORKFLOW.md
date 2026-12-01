# Booking workflow (as implemented)

Four roles only: **Administrator, Reviewing Officer, Manager, Employee.** (The old HR / Final Validator roles were
folded into Reviewing Officer by `database/15_reviewing_officer_migration.sql`.)

| Requester | Path |
|-----------|------|
| Employee | `Pending Manager Validation` → (Manager validates) → `Pending HR Decision` → (Reviewing Officer) → `Approved` / `Declined` |
| Employee, no active department manager | straight to `Pending HR Decision`; the skipped stage is recorded (`BypassReason` + history) |
| Manager | `Pending HR Decision` → Reviewing Officer. A Manager never validates or approves their own request |
| Reviewing Officer | `Pending HR Decision` → a **different** Reviewing Officer. Never automatic |
| Administrator | `Pending HR Decision` → a Reviewing Officer. Administrator rights do not bypass review |

`Pending HR Decision` is the stored value for "waiting for the Reviewing Officer" (the UI may call it
*Pending Review*). `Manager Validated` was a second name for the same stage and is retired (migration 16).

## Who may take the final decision
`BookingService::eligibleDeciderIds($requesterId)` is the single rule used by approve, decline, reschedule,
request-revision, notifications, reminders and the "Pending Requests" list:

1. active Reviewing Officers (role, or user ids appointed in Settings) **except the requester**;
2. only if there are none, another active Administrator (independent fallback), again never the requester;
3. if still nobody: the request is **not saved** (409, with a clear message) and, for a request that is already
   waiting, the details page shows a "no independent Reviewing Officer" notice. It is never approved silently
   and never left without explanation.

At the manager stage only the Manager of the requester's department can validate, reject or send back. Administrators
no longer validate.

## Rescheduling
Propose (Reviewing Officer, never on own booking) → availability/conflict checks → proposed schedule stored separately
→ `Reschedule Proposed` → requester:
* **accepts** → schedule applied, status `Rescheduled`, original schedule kept in the history text;
* **declines** → original schedule untouched, previous status restored (`Pending HR Decision` or `Approved`/`Rescheduled`).
  (Exception: if the original slot was taken meanwhile by an automatic move, the request is declined with a reason.)

## Details page
`GET /bookings/{id}` returns the booking plus `actions` (`canValidate`, `canDecide`, `canPropose`, `canOverride`,
`canRespondReschedule`, `canRevise`, `noIndependentReviewer`). The page builds its buttons only from these flags.

## Tests
`tests/WorkflowSpecTest.php` covers each path above. Run with `vendor/bin/phpunit` against a `*_Test` database.
