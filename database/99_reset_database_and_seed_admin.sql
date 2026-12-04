/*
  WIPE EVERYTHING + SEED ONE ADMIN
  ------------------------------------------------------------------------------------------
  Deletes ALL data from every table (bookings, history, notifications, users, departments,
  venues, equipment options, venue hours, settings, sessions, activity logs ...), restarts the
  auto-numbers, then creates the only login:

        email: admin        password: admin        role: Administrator

  The table structure stays (nothing is dropped). The four fixed roles are re-created because
  every user needs one. Settings are cleared; the app falls back to its built-in defaults.
  It runs as ONE transaction: if anything fails, nothing is changed.

  Run the whole script. Back up first: this cannot be undone.
  After signing in, change the password (Users > Edit).
*/
USE VenueBooking;
GO

SET NOCOUNT ON;
SET XACT_ABORT ON;

BEGIN TRANSACTION;

DECLARE @sql NVARCHAR(MAX);

/* 1. Switch off foreign-key / check constraints so rows can be deleted in any order */
SET @sql = N'';
SELECT @sql += N'ALTER TABLE ' + QUOTENAME(SCHEMA_NAME(t.schema_id)) + N'.' + QUOTENAME(t.name) + N' NOCHECK CONSTRAINT ALL;' + CHAR(10)
FROM sys.tables t
WHERE t.is_ms_shipped = 0;
EXEC sys.sp_executesql @sql;

/* 2. Delete every row in every table (Roles included; it is re-created in step 4) */
SET @sql = N'';
SELECT @sql += N'DELETE FROM ' + QUOTENAME(SCHEMA_NAME(t.schema_id)) + N'.' + QUOTENAME(t.name) + N';' + CHAR(10)
FROM sys.tables t
WHERE t.is_ms_shipped = 0;
EXEC sys.sp_executesql @sql;

/* 3. Restart auto-numbering (only on tables that have handed out a number before) */
SET @sql = N'';
SELECT @sql += N'DBCC CHECKIDENT (''' + QUOTENAME(SCHEMA_NAME(t.schema_id)) + N'.' + QUOTENAME(t.name) + N''', RESEED, 0) WITH NO_INFOMSGS;' + CHAR(10)
FROM sys.tables t
JOIN sys.identity_columns ic ON ic.object_id = t.object_id
WHERE t.is_ms_shipped = 0
  AND ic.last_value IS NOT NULL;
EXEC sys.sp_executesql @sql;

/* 4. The four fixed roles (ids are fixed in the app: 1=Employee 2=Manager 3=ReviewingOfficer 4=Administrator) */
INSERT INTO dbo.Roles (RoleId, RoleCode, RoleName) VALUES
  (1, N'Employee',         N'Employee'),
  (2, N'Manager',          N'Manager'),
  (3, N'ReviewingOfficer', N'Reviewing Officer'),
  (4, N'Administrator',    N'Administrator');

/* 5. Switch the constraints back on and re-validate them */
SET @sql = N'';
SELECT @sql += N'ALTER TABLE ' + QUOTENAME(SCHEMA_NAME(t.schema_id)) + N'.' + QUOTENAME(t.name) + N' WITH CHECK CHECK CONSTRAINT ALL;' + CHAR(10)
FROM sys.tables t
WHERE t.is_ms_shipped = 0;
EXEC sys.sp_executesql @sql;

/* 6. The default / fallback administrator.   email: admin    password: admin
      (PasswordHash is a bcrypt hash made with PHP password_hash(), exactly how the app stores passwords.) */
INSERT INTO dbo.Users (Email, PasswordHash, FullName, RoleId, DepartmentId, IsActive, FailedLogins, LockedUntil)
VALUES (N'admin', N'$2y$10$.azd2VbpyL1xlQilXoLzbOcjgeE0lfzVzGvJDo.FTsKb3poNUBSqK', N'System Administrator', 4, NULL, 1, 0, NULL);

COMMIT TRANSACTION;

/* 7. Check: exactly one user, everything else empty */
SELECT u.UserId, u.Email, u.FullName, r.RoleCode AS Role, u.IsActive
FROM dbo.Users u JOIN dbo.Roles r ON r.RoleId = u.RoleId;
SELECT (SELECT COUNT(*) FROM dbo.Bookings) AS Bookings, (SELECT COUNT(*) FROM dbo.Venues) AS Venues,
       (SELECT COUNT(*) FROM dbo.Departments) AS Departments, (SELECT COUNT(*) FROM dbo.Settings) AS Settings;
PRINT 'Done. Sign in with email: admin   password: admin   then change the password.';
GO
