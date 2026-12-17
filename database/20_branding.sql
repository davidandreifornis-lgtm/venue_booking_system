/*
  Migration 20: editable company logo
  Safe to re-run. Stores the logo an Administrator uploads (Settings -> Company logo) so it can be changed at any
  time without touching files on the server. The PDF report uses it. With no row, the default logo in /assets is used.
*/
USE VenueBooking;
GO

IF OBJECT_ID(N'dbo.BrandingAssets', N'U') IS NULL
BEGIN
  CREATE TABLE dbo.BrandingAssets (
    AssetKey        NVARCHAR(50)    NOT NULL PRIMARY KEY,          -- 'logo'
    ContentType     NVARCHAR(50)    NOT NULL,                      -- image/png | image/jpeg
    FileName        NVARCHAR(200)   NULL,
    Width           INT             NOT NULL,
    Height          INT             NOT NULL,
    Data            VARBINARY(MAX)  NOT NULL,
    UpdatedAt       DATETIME2(0)    NOT NULL CONSTRAINT DF_BrandingAssets_UpdatedAt DEFAULT (SYSUTCDATETIME()),
    UpdatedByUserId INT             NULL,
    CONSTRAINT FK_BrandingAssets_User FOREIGN KEY (UpdatedByUserId) REFERENCES dbo.Users(UserId)
  );
END
GO

PRINT 'Migration 20_branding completed successfully.';
GO
