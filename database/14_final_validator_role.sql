/* Additive: Final Validator role (safe to re-run). */
USE VenueBooking;
GO

IF NOT EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleCode = N'FinalValidator')
BEGIN
  -- Prefer RoleId 5; if taken, insert without forcing id
  IF NOT EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleId = 5)
    INSERT INTO dbo.Roles (RoleId, RoleCode, RoleName) VALUES (5, N'FinalValidator', N'Final Validator');
  ELSE
    INSERT INTO dbo.Roles (RoleCode, RoleName)
    SELECT N'FinalValidator', N'Final Validator'
    WHERE NOT EXISTS (SELECT 1 FROM dbo.Roles WHERE RoleCode = N'FinalValidator');
END
GO

-- Optional display rename for HR (code stays HR for compatibility)
UPDATE dbo.Roles SET RoleName = N'HR (legacy)' WHERE RoleCode = N'HR' AND RoleName = N'HR';
GO
