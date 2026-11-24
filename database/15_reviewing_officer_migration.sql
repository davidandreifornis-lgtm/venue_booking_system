/*
  Migration: Replace HR and FinalValidator with Reviewing Officer
  Safe to re-run. Preserves all existing data, bookings, and approval history.
  Run after existing schema/seed on existing installations.
*/
USE VenueBooking;
GO

SET NOCOUNT ON;

-- 1. Rename HR role to ReviewingOfficer (keep RoleId 3 for continuity)
IF EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleCode = N'HR')
BEGIN
  UPDATE dbo.Roles
  SET RoleCode = N'ReviewingOfficer', RoleName = N'Reviewing Officer'
  WHERE RoleCode = N'HR';
  PRINT 'Updated HR role to ReviewingOfficer';
END
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleCode = N'ReviewingOfficer')
BEGIN
  IF NOT EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleId = 3)
    INSERT INTO dbo.Roles (RoleId, RoleCode, RoleName) VALUES (3, N'ReviewingOfficer', N'Reviewing Officer');
  ELSE
    INSERT INTO dbo.Roles (RoleCode, RoleName) VALUES (N'ReviewingOfficer', N'Reviewing Officer');
  PRINT 'Inserted ReviewingOfficer role';
END
GO

-- 2. Migrate any FinalValidator users to ReviewingOfficer
DECLARE @RO_Id INT = (SELECT TOP 1 RoleId FROM dbo.Roles WHERE RoleCode = N'ReviewingOfficer');
IF @RO_Id IS NOT NULL
BEGIN
  UPDATE u
  SET u.RoleId = @RO_Id
  FROM dbo.Users u
  INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
  WHERE r.RoleCode = N'FinalValidator';
  IF @@ROWCOUNT > 0 PRINT 'Migrated FinalValidator users to ReviewingOfficer';
END
GO

-- 3. Remove or soft-deprecate FinalValidator role definition
IF EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleCode = N'FinalValidator')
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM dbo.Users u INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId WHERE r.RoleCode = N'FinalValidator'
  )
    DELETE FROM dbo.Roles WHERE RoleCode = N'FinalValidator';
  ELSE
    UPDATE dbo.Roles SET RoleName = N'Final Validator (migrated to Reviewing Officer)' WHERE RoleCode = N'FinalValidator';
END
GO

-- 4. Update demo user display names (keep emails for login compatibility)
UPDATE dbo.Users SET FullName = N'Reviewing Officer'
WHERE Email IN (N'hr@company.local', N'hr') AND (FullName LIKE N'%HR%' OR FullName LIKE N'%Officer%');
GO

PRINT 'Migration 15_reviewing_officer_migration completed successfully.';
GO
