/*
  DEMO DATA + DEMO LOGINS
  ------------------------------------------------------------------------------------------
  Adds sample departments, the four venues, equipment options, demo users for every role, and a
  set of sample bookings in every status (with history and notifications) so each page has
  something to show. All names and bookings are FICTIONAL.

  RUN ORDER (existing database):  16, 17, 18 migrations -> (optional) 99_reset_database_and_seed_admin.sql -> this script.
  Fresh database from 00_FULL_RESET.sql: just run this script.

  Safe to run again: departments, venues, options and users are only added if missing, and the
  sample bookings are only added when the Bookings table is empty.
  Runs as ONE transaction: if anything fails, nothing is changed.

  DEMO LOGINS  (the login box takes these as "email"):
      admin             admin           Administrator   (created only if missing)
      officer1/officer2 Officer#2026    Reviewing Officer
      mgr.<dept>        Manager#2026    Manager         (accounting, logistics, production, qa, qc, ict)
      emp.<name>        Employee#2026   Employee        (full list printed at the end)
  Dates are relative to today, so the demo always looks current. Do not use these logins in production.
*/
USE VenueBooking;
GO

SET NOCOUNT ON;
SET XACT_ABORT ON;

IF COL_LENGTH(N'dbo.Bookings', N'EventTitle') IS NULL OR COL_LENGTH(N'dbo.Venues', N'Description') IS NULL
BEGIN
  RAISERROR(N'Run database/17_booking_experience.sql first (adds the event title and venue description columns).', 16, 1);
  RETURN;
END
IF (SELECT COUNT(*) FROM dbo.Roles WHERE RoleId IN (1,2,3,4)) <> 4
BEGIN
  RAISERROR(N'The four roles are missing. Run 02_seed.sql (or 99_reset_database_and_seed_admin.sql) first.', 16, 1);
  RETURN;
END

DECLARE @HOff NVARCHAR(255) = N'$2y$10$Gv4FYcHcJbOtGnq6QDKMTekAst8qx7Y9UfqGWGyiQdujCMAEyFJmu';  -- Officer#2026
DECLARE @HMgr NVARCHAR(255) = N'$2y$10$XM39t0jZKGij1kXoQh1a7.CUUyRcENBO7O0pD.UZQzjtYXD4ilThS';  -- Manager#2026
DECLARE @HEmp NVARCHAR(255) = N'$2y$10$c2mZAoAfhDFjBDRjMC1YW.q/.uuvF6W/OzOJXT3x83ZTxYVTewpTS';  -- Employee#2026
DECLARE @HAdmin NVARCHAR(255) = N'$2y$10$.azd2VbpyL1xlQilXoLzbOcjgeE0lfzVzGvJDo.FTsKb3poNUBSqK'; -- admin
DECLARE @today DATE = CAST(GETDATE() AS DATE);

BEGIN TRY
BEGIN TRANSACTION;

/* ---------- Departments (duplicates in the list collapsed; PROD is inactive) ---------- */
INSERT INTO dbo.Departments (Name, IsActive)
SELECT v.Name, v.IsActive FROM (VALUES
  (N'ACCT', 1),
  (N'ACCOUNTING', 1),
  (N'BD', 1),
  (N'EMD', 1),
  (N'BMS', 1),
  (N'LOGISTICS', 1),
  (N'PRODUCTION', 1),
  (N'PROD', 0),
  (N'PURCHASING', 1),
  (N'QA', 1),
  (N'QC', 1),
  (N'RAD', 1),
  (N'VALIDATION', 1),
  (N'TSV', 1),
  (N'SIR', 1),
  (N'ICT', 1)
) AS v (Name, IsActive)
WHERE NOT EXISTS (SELECT 1 FROM dbo.Departments d WHERE d.Name = v.Name);

/* ---------- Venues (Meeting Room 1 has no equipment on purpose) ---------- */
INSERT INTO dbo.Venues (Name, Location, Capacity, Equipment, Description, Status)
SELECT v.Name, v.Location, v.Capacity, v.Equipment, v.Description, N'Available' FROM (VALUES
  (N'Meeting Room 1', N'Main building, ground floor', 8, NULL, N'Small room for quick meetings and interviews.'),
  (N'Meeting Room 2', N'Main building, ground floor', 12, N'Whiteboard', N'Mid-size meeting room with a whiteboard.'),
  (N'Meeting Room 3', N'Main building, 2nd floor', 20, N'TV screen, Whiteboard', N'Larger meeting room with a TV screen for presentations.'),
  (N'Training Room', N'Annex building', 40, N'Projector, Whiteboard, Sound system', N'Classroom-style room for trainings and workshops.')
) AS v (Name, Location, Capacity, Equipment, Description)
WHERE NOT EXISTS (SELECT 1 FROM dbo.Venues x WHERE x.Name = v.Name);

/* ---------- Equipment people can request (stock is one pool shared by every venue) ---------- */
INSERT INTO dbo.RequirementOptions (Name, Description, MaxQuantity, SortOrder, TotalStock)
SELECT v.Name, v.Description, v.MaxQuantity, v.SortOrder, v.TotalStock FROM (VALUES
  (N'Projector', N'Portable projector with cable', 1, 1, 3),
  (N'Microphone', N'Wireless microphone', 4, 2, 6),
  (N'Video conferencing kit', N'Camera and speaker for online meetings', 1, 3, 2),
  (N'Extra chairs', N'Additional chairs set up in the room', 30, 4, NULL),
  (N'Catering', N'Snacks / refreshments (arranged by the requester)', 1, 5, NULL)
) AS v (Name, Description, MaxQuantity, SortOrder, TotalStock)
WHERE NOT EXISTS (SELECT 1 FROM dbo.RequirementOptions x WHERE x.Name = v.Name);

/* ---------- Users ---------- */
IF NOT EXISTS (SELECT 1 FROM dbo.Users WHERE Email = N'admin')
  INSERT INTO dbo.Users (Email, PasswordHash, FullName, RoleId, DepartmentId, IsActive)
  VALUES (N'admin', @HAdmin, N'System Administrator', 4, NULL, 1);

INSERT INTO dbo.Users (Email, PasswordHash, FullName, RoleId, DepartmentId, IsActive)
SELECT u.Email, u.PwHash, u.FullName, u.RoleId, d.DepartmentId, u.IsActive FROM (VALUES
  (N'officer1', @HOff, N'Rhea Villanueva', 3, N'SIR', 1),
  (N'officer2', @HOff, N'Marco Dela Cruz', 3, N'RAD', 1),
  (N'mgr.accounting', @HMgr, N'Teresa Navarro', 2, N'ACCOUNTING', 1),
  (N'mgr.logistics', @HMgr, N'Paolo Mercado', 2, N'LOGISTICS', 1),
  (N'mgr.production', @HMgr, N'Liza Fernandez', 2, N'PRODUCTION', 1),
  (N'mgr.qa', @HMgr, N'Ernesto Ramos', 2, N'QA', 1),
  (N'mgr.qc', @HMgr, N'Cynthia Aquino', 2, N'QC', 1),
  (N'mgr.ict', @HMgr, N'Daniel Lim', 2, N'ICT', 1),
  (N'emp.accounting1', @HEmp, N'Joanna Reyes', 1, N'ACCOUNTING', 1),
  (N'emp.accounting2', @HEmp, N'Kevin Tan', 1, N'ACCOUNTING', 1),
  (N'emp.logistics1', @HEmp, N'Miguel Cruz', 1, N'LOGISTICS', 1),
  (N'emp.logistics2', @HEmp, N'Bianca Ong', 1, N'LOGISTICS', 1),
  (N'emp.production1', @HEmp, N'Carlo Bautista', 1, N'PRODUCTION', 1),
  (N'emp.qa1', @HEmp, N'Anna Lopez', 1, N'QA', 1),
  (N'emp.qa2', @HEmp, N'Ramon Garcia', 1, N'QA', 1),
  (N'emp.qc1', @HEmp, N'Nina Castillo', 1, N'QC', 1),
  (N'emp.ict1', @HEmp, N'Paul Mendoza', 1, N'ICT', 1),
  (N'emp.purchasing1', @HEmp, N'Grace Torres', 1, N'PURCHASING', 1),
  (N'emp.bd1', @HEmp, N'Victor Santiago', 1, N'BD', 1),
  (N'emp.validation1', @HEmp, N'Hannah Flores', 1, N'VALIDATION', 1),
  (N'emp.former', @HEmp, N'Leo Domingo', 1, N'EMD', 0)
) AS u (Email, PwHash, FullName, RoleId, Dept, IsActive)
LEFT JOIN dbo.Departments d ON d.Name = u.Dept
WHERE NOT EXISTS (SELECT 1 FROM dbo.Users x WHERE x.Email = u.Email);

/* ---------- Department managers (departments NOT listed here have no manager, so employee requests go straight to a Reviewing Officer) ---------- */
UPDATE d SET ManagerUserId = u.UserId, UpdatedAt = SYSUTCDATETIME()
FROM dbo.Departments d
JOIN (VALUES
  (N'ACCOUNTING', N'mgr.accounting'),
  (N'LOGISTICS', N'mgr.logistics'),
  (N'PRODUCTION', N'mgr.production'),
  (N'QA', N'mgr.qa'),
  (N'QC', N'mgr.qc'),
  (N'ICT', N'mgr.ict')
) AS m (Dept, Email) ON m.Dept = d.Name
JOIN dbo.Users u ON u.Email = m.Email;

/* ---------- Sample bookings (only into an empty Bookings table) ---------- */
IF NOT EXISTS (SELECT 1 FROM dbo.Bookings)
BEGIN
  CREATE TABLE #Demo (
    N INT NOT NULL PRIMARY KEY, Venue NVARCHAR(150), Requester NVARCHAR(255), DayOff INT, St CHAR(5), En CHAR(5),
    Status NVARCHAR(64), Title NVARCHAR(200), Purpose NVARCHAR(500), EventType NVARCHAR(100), Att INT, HrsAgo INT,
    ValBy NVARCHAR(255) NULL, ValHrs INT NULL, DecBy NVARCHAR(255) NULL, DecHrs INT NULL, CanBy NVARCHAR(255) NULL, CanHrs INT NULL,
    HrNotes NVARCHAR(1000) NULL, CancelReason NVARCHAR(1000) NULL, DeclineReason NVARCHAR(1000) NULL, Addl NVARCHAR(1000) NULL,
    Bypass NVARCHAR(500) NULL, ReachHrs INT NULL, BeforeStatus NVARCHAR(64) NULL,
    PropVenue NVARCHAR(150) NULL, PropOff INT NULL, PropSt CHAR(5) NULL, PropEn CHAR(5) NULL, PropNotes NVARCHAR(1000) NULL,
    Ref NVARCHAR(32) NULL);

  INSERT INTO #Demo (N, Venue, Requester, DayOff, St, En, Status, Title, Purpose, EventType, Att, HrsAgo) VALUES
    (1, N'Meeting Room 2', N'emp.qa1', -9, N'09:00', N'10:30', N'Completed', N'QA monthly review', N'Monthly review of QA metrics and open deviations', N'Meeting', 8, 260),
    (2, N'Training Room', N'emp.production1', -6, N'13:00', N'16:00', N'Completed', N'Safety refresher training', N'Annual safety refresher for line operators', N'Training', 25, 300),
    (3, N'Meeting Room 1', N'mgr.ict', -3, N'10:00', N'11:00', N'Completed', N'ICT weekly sync', N'Weekly infrastructure and support sync', N'Meeting', 6, 160),
    (4, N'Meeting Room 3', N'emp.accounting1', 2, N'14:00', N'15:30', N'Approved', N'Quarterly audit preparation', N'Prepare documents for the quarterly audit', N'Meeting', 12, 120),
    (5, N'Training Room', N'emp.logistics1', 3, N'09:00', N'12:00', N'Approved', N'Warehouse onboarding session', N'Onboarding for new warehouse staff', N'Training', 30, 96),
    (6, N'Meeting Room 2', N'emp.qc1', 5, N'10:00', N'11:00', N'Rescheduled', N'QC lab results briefing', N'Briefing on the latest lab results', N'Meeting', 10, 150),
    (7, N'Meeting Room 1', N'emp.accounting2', 4, N'09:00', N'10:00', N'Pending Manager Validation', N'Payroll cut-off meeting', N'Confirm payroll cut-off and approvals', N'Meeting', 6, 6),
    (8, N'Meeting Room 2', N'emp.qa2', 6, N'13:30', N'15:00', N'Pending Manager Validation', N'Deviation report discussion', N'Discuss open deviation reports with the QA team', N'Meeting', 9, 72),
    (9, N'Training Room', N'emp.logistics2', 7, N'13:00', N'17:00', N'Pending HR Decision', N'Driver safety training', N'Defensive driving and safety refresher for drivers', N'Training', 28, 30),
    (10, N'Meeting Room 3', N'mgr.qa', 8, N'09:00', N'10:00', N'Pending HR Decision', N'QA team planning', N'Plan next quarter audits for the QA team', N'Meeting', 8, 10),
    (11, N'Meeting Room 1', N'emp.purchasing1', 9, N'15:00', N'16:00', N'Pending HR Decision', N'Vendor evaluation', N'Evaluate shortlisted suppliers', N'Meeting', 5, 28),
    (12, N'Meeting Room 1', N'emp.bd1', 3, N'13:00', N'14:00', N'Declined', N'Client proposal review', N'Internal review before the client presentation', N'Meeting', 6, 55),
    (13, N'Meeting Room 3', N'emp.ict1', 5, N'11:00', N'12:00', N'Rejected by Manager', N'Vendor demo', N'Demo of a monitoring tool by a vendor', N'Meeting', 4, 50),
    (14, N'Meeting Room 3', N'emp.accounting1', 10, N'16:00', N'17:00', N'Reschedule Proposed', N'Year-end closing briefing', N'Briefing on year-end closing steps', N'Meeting', 14, 70),
    (15, N'Meeting Room 2', N'emp.logistics1', 4, N'16:00', N'17:00', N'Cancelled', N'Team huddle', N'Weekly team huddle', N'Meeting', 7, 100),
    (16, N'Meeting Room 1', N'emp.validation1', 11, N'11:00', N'12:00', N'Revision Requested', N'Method validation review', N'Review of the analytical method validation results', N'Meeting', 8, 40),
    (17, N'Meeting Room 2', N'officer1', 8, N'11:30', N'12:30', N'Pending HR Decision', N'Reviewing Officer planning', N'Quarterly planning for the review process', N'Meeting', 4, 8),
    (18, N'Meeting Room 2', N'admin', 9, N'15:00', N'16:00', N'Pending HR Decision', N'System administration review', N'Review of system settings and user accounts', N'Meeting', 3, 5);
  UPDATE #Demo SET ValBy = N'mgr.qa', ValHrs = 250, DecBy = N'officer1', DecHrs = 240, ReachHrs = 250 WHERE N = 1;
  UPDATE #Demo SET ValBy = N'mgr.production', ValHrs = 290, DecBy = N'officer2', DecHrs = 280, ReachHrs = 290 WHERE N = 2;
  UPDATE #Demo SET DecBy = N'officer2', DecHrs = 150, ReachHrs = 160 WHERE N = 3;
  UPDATE #Demo SET ValBy = N'mgr.accounting', ValHrs = 110, DecBy = N'officer1', DecHrs = 100, Addl = N'Please set up a laptop-friendly layout.', ReachHrs = 110 WHERE N = 4;
  UPDATE #Demo SET ValBy = N'mgr.logistics', ValHrs = 90, DecBy = N'officer2', DecHrs = 80, ReachHrs = 90 WHERE N = 5;
  UPDATE #Demo SET ValBy = N'mgr.qc', ValHrs = 140, DecBy = N'officer1', DecHrs = 120, ReachHrs = 140 WHERE N = 6;
  UPDATE #Demo SET ValBy = N'mgr.logistics', ValHrs = 20, ReachHrs = 20 WHERE N = 9;
  UPDATE #Demo SET ReachHrs = 10 WHERE N = 10;
  UPDATE #Demo SET Bypass = N'No active department manager is assigned; manager validation was bypassed and the request went straight to the Reviewing Officer.', ReachHrs = 28 WHERE N = 11;
  UPDATE #Demo SET DecBy = N'officer1', DecHrs = 40, DeclineReason = N'The room is reserved for an external audit at that time. Please choose another slot.', ReachHrs = 55 WHERE N = 12;
  UPDATE #Demo SET DecBy = N'mgr.ict', DecHrs = 44, DeclineReason = N'Please use an online meeting for vendor demos.' WHERE N = 13;
  UPDATE #Demo SET ValBy = N'mgr.accounting', ValHrs = 60, DecBy = N'officer2', DecHrs = 30, BeforeStatus = N'Pending HR Decision', PropVenue = N'Training Room', PropOff = 12, PropSt = N'14:00', PropEn = N'16:00', PropNotes = N'This room is needed for a longer session that day. A larger room is free later in the week.', ReachHrs = 60 WHERE N = 14;
  UPDATE #Demo SET ValBy = N'mgr.logistics', ValHrs = 95, DecBy = N'officer1', DecHrs = 85, CanBy = N'emp.logistics1', CanHrs = 20, CancelReason = N'Meeting moved online.', ReachHrs = 95 WHERE N = 15;
  UPDATE #Demo SET Bypass = N'No active department manager is assigned; manager validation was bypassed and the request went straight to the Reviewing Officer.', ReachHrs = 40, HrNotes = N'Please state how many people from other departments will attend.' WHERE N = 16;
  UPDATE #Demo SET ReachHrs = 8 WHERE N = 17;
  UPDATE #Demo SET ReachHrs = 5 WHERE N = 18;
  UPDATE #Demo SET Ref = N'VB-' + CAST(YEAR(@today) AS NVARCHAR(4)) + N'-' + RIGHT(N'0000' + CAST(N AS NVARCHAR(4)), 4);

  /* weekdays only: a weekend date moves to the next Monday (future) or the previous Friday (past) */
  INSERT INTO dbo.Bookings
    (ReferenceCode, VenueId, RequesterUserId, DepartmentId, DepartmentManagerId, BookingDate, StartTime, EndTime, EventTitle, Purpose, EventType,
     Attendees, AdditionalRequirements, Status, HrNotes, CancelReason, DeclineReason, ValidatedAt, ValidatedByUserId, DecidedAt, DecidedByUserId,
     CancelledAt, CancelledByUserId, StatusBeforeProposal, ReachedHrAt, BypassReason, CreatedAt, UpdatedAt)
  SELECT d.Ref, v.VenueId, ru.UserId, ru.DepartmentId, CASE WHEN ru.RoleId = 1 THEN dep.ManagerUserId END,
         e.EvDate, CAST(d.St AS TIME(0)), CAST(d.En AS TIME(0)), d.Title, d.Purpose, d.EventType,
         d.Att, d.Addl, d.Status, d.HrNotes, d.CancelReason, d.DeclineReason,
         CASE WHEN d.ValHrs IS NULL THEN NULL ELSE DATEADD(HOUR, -d.ValHrs, SYSUTCDATETIME()) END, vb.UserId,
         CASE WHEN d.DecHrs IS NULL THEN NULL ELSE DATEADD(HOUR, -d.DecHrs, SYSUTCDATETIME()) END, db.UserId,
         CASE WHEN d.CanHrs IS NULL THEN NULL ELSE DATEADD(HOUR, -d.CanHrs, SYSUTCDATETIME()) END, cb.UserId,
         d.BeforeStatus, CASE WHEN d.ReachHrs IS NULL THEN NULL ELSE DATEADD(HOUR, -d.ReachHrs, SYSUTCDATETIME()) END, d.Bypass,
         DATEADD(HOUR, -d.HrsAgo, SYSUTCDATETIME()),
         DATEADD(HOUR, -(SELECT MIN(x) FROM (VALUES (d.HrsAgo), (d.ValHrs), (d.DecHrs), (d.CanHrs)) AS t (x)), SYSUTCDATETIME())
  FROM #Demo d
  JOIN dbo.Venues v ON v.Name = d.Venue
  JOIN dbo.Users ru ON ru.Email = d.Requester
  LEFT JOIN dbo.Departments dep ON dep.DepartmentId = ru.DepartmentId
  LEFT JOIN dbo.Users vb ON vb.Email = d.ValBy
  LEFT JOIN dbo.Users db ON db.Email = d.DecBy
  LEFT JOIN dbo.Users cb ON cb.Email = d.CanBy
  CROSS APPLY (SELECT DATEADD(DAY, d.DayOff, @today) AS RawDate) r
  CROSS APPLY (SELECT DATEDIFF(DAY, CONVERT(DATE, '19000101'), r.RawDate) % 7 AS Wd) w
  CROSS APPLY (SELECT DATEADD(DAY, CASE WHEN w.Wd = 5 THEN (CASE WHEN d.DayOff < 0 THEN -1 ELSE 2 END) WHEN w.Wd = 6 THEN (CASE WHEN d.DayOff < 0 THEN -2 ELSE 1 END) ELSE 0 END, r.RawDate) AS EvDate) e;

  /* the proposed schedule of the "Reschedule Proposed" sample */
  UPDATE b SET ProposedVenueId = pv.VenueId, ProposedDate = pe.EvDate, ProposedStartTime = CAST(d.PropSt AS TIME(0)),
               ProposedEndTime = CAST(d.PropEn AS TIME(0)), ProposalNotes = d.PropNotes
  FROM dbo.Bookings b
  JOIN #Demo d ON d.Ref = b.ReferenceCode AND d.PropVenue IS NOT NULL
  JOIN dbo.Venues pv ON pv.Name = d.PropVenue
  CROSS APPLY (SELECT DATEADD(DAY, d.PropOff, @today) AS RawDate) pr
  CROSS APPLY (SELECT DATEDIFF(DAY, CONVERT(DATE, '19000101'), pr.RawDate) % 7 AS Wd) pw
  CROSS APPLY (SELECT DATEADD(DAY, CASE WHEN pw.Wd = 5 THEN 2 WHEN pw.Wd = 6 THEN 1 ELSE 0 END, pr.RawDate) AS EvDate) pe;

  /* status history (the timeline on the booking page) */
  CREATE TABLE #Hist (N INT, Seq INT, FromS NVARCHAR(64) NULL, ToS NVARCHAR(64), ByEmail NVARCHAR(255) NULL, HrsAgo INT, Reason NVARCHAR(1000) NULL);
  INSERT INTO #Hist (N, Seq, FromS, ToS, ByEmail, HrsAgo, Reason) VALUES
    (1, 1, NULL, N'Pending Manager Validation', N'emp.qa1', 260, N'Submitted'),
    (1, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.qa', 250, N'Validated'),
    (1, 3, N'Pending HR Decision', N'Approved', N'officer1', 240, N'Approved'),
    (1, 4, N'Approved', N'Completed', NULL, 200, N'Event took place'),
    (2, 1, NULL, N'Pending Manager Validation', N'emp.production1', 300, N'Submitted'),
    (2, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.production', 290, N'Validated'),
    (2, 3, N'Pending HR Decision', N'Approved', N'officer2', 280, N'Approved'),
    (2, 4, N'Approved', N'Completed', NULL, 120, N'Event took place'),
    (3, 1, NULL, N'Pending HR Decision', N'mgr.ict', 160, N'Submitted by Manager (manager stage skipped)'),
    (3, 2, N'Pending HR Decision', N'Approved', N'officer2', 150, N'Approved'),
    (3, 3, N'Approved', N'Completed', NULL, 60, N'Event took place'),
    (4, 1, NULL, N'Pending Manager Validation', N'emp.accounting1', 120, N'Submitted'),
    (4, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.accounting', 110, N'Validated'),
    (4, 3, N'Pending HR Decision', N'Approved', N'officer1', 100, N'Approved'),
    (5, 1, NULL, N'Pending Manager Validation', N'emp.logistics1', 96, N'Submitted'),
    (5, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.logistics', 90, N'Validated'),
    (5, 3, N'Pending HR Decision', N'Approved', N'officer2', 80, N'Approved'),
    (6, 1, NULL, N'Pending Manager Validation', N'emp.qc1', 150, N'Submitted'),
    (6, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.qc', 140, N'Validated'),
    (6, 3, N'Pending HR Decision', N'Approved', N'officer1', 120, N'Approved'),
    (6, 4, N'Approved', N'Reschedule Proposed', N'officer1', 100, N'Room needed for an external audit earlier that week.'),
    (6, 5, N'Reschedule Proposed', N'Rescheduled', N'emp.qc1', 90, N'Requester accepted the proposed schedule.'),
    (7, 1, NULL, N'Pending Manager Validation', N'emp.accounting2', 6, N'Submitted'),
    (8, 1, NULL, N'Pending Manager Validation', N'emp.qa2', 72, N'Submitted'),
    (9, 1, NULL, N'Pending Manager Validation', N'emp.logistics2', 30, N'Submitted'),
    (9, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.logistics', 20, N'Validated'),
    (10, 1, NULL, N'Pending HR Decision', N'mgr.qa', 10, N'Submitted by Manager (manager stage skipped)'),
    (11, 1, NULL, N'Pending HR Decision', N'emp.purchasing1', 28, N'Submitted - no active department manager; escalated to Reviewing Officer'),
    (12, 1, NULL, N'Pending HR Decision', N'emp.bd1', 55, N'Submitted - no active department manager; escalated to Reviewing Officer'),
    (12, 2, N'Pending HR Decision', N'Declined', N'officer1', 40, N'The room is reserved for an external audit at that time. Please choose another slot.'),
    (13, 1, NULL, N'Pending Manager Validation', N'emp.ict1', 50, N'Submitted'),
    (13, 2, N'Pending Manager Validation', N'Rejected by Manager', N'mgr.ict', 44, N'Please use an online meeting for vendor demos.'),
    (14, 1, NULL, N'Pending Manager Validation', N'emp.accounting1', 70, N'Submitted'),
    (14, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.accounting', 60, N'Validated'),
    (14, 3, N'Pending HR Decision', N'Reschedule Proposed', N'officer2', 30, N'This room is needed for a longer session that day. A larger room is free later in the week.'),
    (15, 1, NULL, N'Pending Manager Validation', N'emp.logistics1', 100, N'Submitted'),
    (15, 2, N'Pending Manager Validation', N'Pending HR Decision', N'mgr.logistics', 95, N'Validated'),
    (15, 3, N'Pending HR Decision', N'Approved', N'officer1', 85, N'Approved'),
    (15, 4, N'Approved', N'Cancelled', N'emp.logistics1', 20, N'Meeting moved online.'),
    (16, 1, NULL, N'Pending HR Decision', N'emp.validation1', 40, N'Submitted - no active department manager; escalated to Reviewing Officer'),
    (16, 2, N'Pending HR Decision', N'Revision Requested', N'officer2', 20, N'Please state how many people from other departments will attend.'),
    (17, 1, NULL, N'Pending HR Decision', N'officer1', 8, N'Submitted by Reviewing Officer'),
    (18, 1, NULL, N'Pending HR Decision', N'admin', 5, N'Submitted by Administrator');
  INSERT INTO dbo.BookingStatusHistory (BookingId, FromStatus, ToStatus, ChangedByUserId, Reason, ChangedAt)
  SELECT b.BookingId, h.FromS, h.ToS, u.UserId, h.Reason, DATEADD(HOUR, -h.HrsAgo, SYSUTCDATETIME())
  FROM #Hist h
  JOIN #Demo d ON d.N = h.N
  JOIN dbo.Bookings b ON b.ReferenceCode = d.Ref
  LEFT JOIN dbo.Users u ON u.Email = h.ByEmail
  ORDER BY h.N, h.Seq;

  /* requested equipment */
  INSERT INTO dbo.BookingRequirements (BookingId, OptionId, OptionName, Quantity)
  SELECT b.BookingId, o.OptionId, o.Name, r.Qty
  FROM (VALUES
    (4, N'Projector', 1),
    (5, N'Projector', 1),
    (5, N'Microphone', 2),
    (2, N'Microphone', 2),
    (9, N'Projector', 1),
    (14, N'Projector', 1),
    (7, N'Video conferencing kit', 1)
  ) AS r (BookN, OptionName, Qty)
  JOIN #Demo d ON d.N = r.BookN
  JOIN dbo.Bookings b ON b.ReferenceCode = d.Ref
  JOIN dbo.RequirementOptions o ON o.Name = r.OptionName;

  /* notifications (so the bell has something in it) */
  INSERT INTO dbo.Notifications (UserId, Title, Body, LinkUrl, IsRead, CreatedAt)
  SELECT u.UserId, nt.Title, N'Request ' + d.Ref + N' (' + d.Title + N').', N'booking-details.html?id=' + CAST(b.BookingId AS NVARCHAR(12)), nt.IsRead,
         DATEADD(HOUR, -nt.HrsAgo, SYSUTCDATETIME())
  FROM (VALUES
    (N'mgr.accounting', 7, N'Booking needs your validation', 6, 0),
    (N'mgr.qa', 8, N'Booking needs your validation', 72, 0),
    (N'officer1', 9, N'Booking ready for final decision', 20, 0),
    (N'officer2', 9, N'Booking ready for final decision', 20, 0),
    (N'officer1', 10, N'Booking ready for final decision', 10, 0),
    (N'officer2', 10, N'Booking ready for final decision', 10, 1),
    (N'officer1', 11, N'Booking ready for final decision', 28, 0),
    (N'officer2', 11, N'Booking ready for final decision', 28, 0),
    (N'officer2', 17, N'Booking ready for final decision', 8, 0),
    (N'officer1', 18, N'Booking ready for final decision', 5, 0),
    (N'officer2', 18, N'Booking ready for final decision', 5, 0),
    (N'emp.qa1', 1, N'Booking approved', 240, 1),
    (N'emp.accounting1', 4, N'Booking approved', 100, 1),
    (N'emp.logistics1', 5, N'Booking approved', 80, 0),
    (N'emp.qc1', 6, N'Booking rescheduled', 90, 1),
    (N'emp.logistics2', 9, N'Booking validated by your manager', 20, 1),
    (N'emp.bd1', 12, N'Booking declined', 40, 0),
    (N'emp.ict1', 13, N'Booking rejected by your manager', 44, 0),
    (N'emp.accounting1', 14, N'New schedule proposed for your booking', 30, 0),
    (N'emp.validation1', 16, N'Revision requested', 20, 0)
  ) AS nt (ToEmail, BookN, Title, HrsAgo, IsRead)
  JOIN dbo.Users u ON u.Email = nt.ToEmail
  JOIN #Demo d ON d.N = nt.BookN
  JOIN dbo.Bookings b ON b.ReferenceCode = d.Ref;

  DROP TABLE #Hist;
  DROP TABLE #Demo;
END
ELSE
  PRINT 'Bookings already exist, so no sample bookings were added.';

COMMIT TRANSACTION;
END TRY
BEGIN CATCH
  IF @@TRANCOUNT > 0 ROLLBACK TRANSACTION;
  DECLARE @err NVARCHAR(2000) = ERROR_MESSAGE();
  RAISERROR(N'Demo data was NOT added (everything was rolled back): %s', 16, 1, @err);
END CATCH;

/* ---------- Summary ---------- */
SELECT (SELECT COUNT(*) FROM dbo.Departments) AS Departments, (SELECT COUNT(*) FROM dbo.Venues) AS Venues,
       (SELECT COUNT(*) FROM dbo.Users) AS Users, (SELECT COUNT(*) FROM dbo.Bookings) AS Bookings,
       (SELECT COUNT(*) FROM dbo.Notifications) AS Notifications;

SELECT u.Email AS Login,
       CASE u.RoleId WHEN 4 THEN N'admin' WHEN 3 THEN N'Officer#2026' WHEN 2 THEN N'Manager#2026' ELSE N'Employee#2026' END AS DemoPassword,
       r.RoleName AS Role, d.Name AS Department, CASE WHEN u.IsActive = 1 THEN N'Active' ELSE N'Inactive (cannot sign in)' END AS Status
FROM dbo.Users u JOIN dbo.Roles r ON r.RoleId = u.RoleId LEFT JOIN dbo.Departments d ON d.DepartmentId = u.DepartmentId
ORDER BY u.RoleId DESC, u.Email;
PRINT 'Demo data added. See the second result for the demo logins.';
GO
