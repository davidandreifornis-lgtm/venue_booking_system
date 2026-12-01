# SETUP GUIDE — Venue Booking System

## 1. Extract
Unzip the delivered archive. You should have a folder `venue_booking_system/` containing:
- `backend/`
- `pages/`, `js/`, `components/`, `assets/`
- `database/`
- documentation (CHANGELOG.md, TEST_REPORT.md, this file, etc.)

## 2. Environment
- Windows Server / IIS (or any PHP 8.1+ host) + SQL Server 2019+.
- PHP extensions: sqlsrv / pdo_sqlsrv, mbstring, json, openssl.
- Recommended: IIS with URL Rewrite and FastCGI.

## 3. Database
1. Create an empty database (e.g. `VenueBooking`).
2. Run the scripts in order (or the full reset for a clean install):
   - `database/00_FULL_RESET.sql` (optional – wipes and recreates everything)
   - or the numbered scripts `01_schema.sql` … `16_workflow_alignment.sql`
3. Seed data creates demo users (passwords are strong hashes; see seed files or ROLE_RESTRUCTURE_NOTES.md).
   Typical logins after seed / migration:
   - admin / (see seed)
   - hr (now Reviewing Officer)
   - manager
   - employee

## 4. Configuration
1. Copy `backend/config/config.local.example.php` → `backend/config/config.local.php` (if used) or set environment variables:
   - `VBS_DB_HOST`, `VBS_DB_NAME`, `VBS_DB_USER`, `VBS_DB_PASS`
2. Edit `backend/config/database.php` / `config.php` only if necessary. Prefer environment variables.
3. SMTP settings (optional) can be set via the Settings page once logged in as Administrator, or directly in the settings table.

## 5. Web server
- Point the site root at the project folder (or the parent that contains `pages/` and `backend/`).
- Ensure `backend/api/` is reachable (e.g. `/backend/api/` or via rewrite rules).
- `pages/*.html` are the frontend entry points; `js/app.js` bootstraps the shell.

## 6. First login & smoke test
1. Open `pages/login.html`.
2. Log in as each role.
3. Create a booking as Employee → validate as Manager → decide as Reviewing Officer.
4. Create a booking as Manager → it should go straight to Reviewing Officer.
5. Create a booking as Reviewing Officer / Admin → it must appear in the pending queue and **cannot** be approved by the same user.
6. Test reschedule proposal → accept / decline as the requester.
7. Confirm calendar, dashboards, and booking details show consistent statuses and actions.

## 7. Optional
- Install Composer dependencies if any are declared (`composer install` in project root).
- Schedule a periodic job that calls the expiry / auto-complete endpoints if those features are enabled in Settings.

## Support files
- `ROLE_RESTRUCTURE_NOTES.md` — role migration details
- `CHANGELOG.md` — what was fixed in this delivery
- `TEST_REPORT.md` — verification status
- `BUGFIXES.md` / `CHANGES.md` — earlier history
