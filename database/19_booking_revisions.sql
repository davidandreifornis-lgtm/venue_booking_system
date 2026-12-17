/*
  Migration 19: booking revisions (full-edit documentation)
  Safe to re-run. Adds two tables; existing bookings and history are untouched.

  Every time a booking is edited as a whole - by the requester after a revision request, or by a
  Reviewing Officer / Administrator through an emergency override - ONE row is written to
  dbo.BookingRevisions (who, when, why, status before/after) and ONE row per changed field to
  dbo.BookingRevisionChanges (field, old value, new value).

  The status history (dbo.BookingStatusHistory) keeps a one-line summary; these tables keep the detail.
*/
USE VenueBooking;
GO

IF OBJECT_ID(N'dbo.BookingRevisions', N'U') IS NULL
BEGIN
  CREATE TABLE dbo.BookingRevisions (
    RevisionId      INT            IDENTITY(1,1) NOT NULL PRIMARY KEY,
    BookingId       INT            NOT NULL,
    RevisionType    NVARCHAR(20)   NOT NULL,            -- 'Revision' (requester) | 'Override' (Reviewing Officer / Administrator)
    Action          NVARCHAR(30)   NOT NULL,            -- 'Edited' | 'Moved' | 'Cancelled'
    ChangedByUserId INT            NULL,
    ChangedByRole   NVARCHAR(40)   NULL,
    Reason          NVARCHAR(1000) NULL,                -- why the change was made (required for an override)
    StatusBefore    NVARCHAR(64)   NULL,
    StatusAfter     NVARCHAR(64)   NULL,
    ChangeCount     INT            NOT NULL CONSTRAINT DF_BookingRevisions_Count DEFAULT (0),
    CreatedAt       DATETIME2(0)   NOT NULL CONSTRAINT DF_BookingRevisions_CreatedAt DEFAULT (SYSUTCDATETIME()),
    CONSTRAINT FK_BookingRevisions_Booking FOREIGN KEY (BookingId) REFERENCES dbo.Bookings(BookingId),
    CONSTRAINT FK_BookingRevisions_User FOREIGN KEY (ChangedByUserId) REFERENCES dbo.Users(UserId),
    CONSTRAINT CK_BookingRevisions_Type CHECK (RevisionType IN (N'Revision', N'Override'))
  );
END
GO

IF OBJECT_ID(N'dbo.BookingRevisionChanges', N'U') IS NULL
BEGIN
  CREATE TABLE dbo.BookingRevisionChanges (
    ChangeId    INT            IDENTITY(1,1) NOT NULL PRIMARY KEY,
    RevisionId  INT            NOT NULL,
    FieldKey    NVARCHAR(50)   NOT NULL,                -- venue, date, time, title, purpose, eventType, attendees, department, equipment, remarks
    FieldLabel  NVARCHAR(100)  NOT NULL,                -- what a person reads: "Venue", "Date", "Equipment / services"
    OldValue    NVARCHAR(1000) NULL,
    NewValue    NVARCHAR(1000) NULL,
    CONSTRAINT FK_BookingRevisionChanges_Revision FOREIGN KEY (RevisionId) REFERENCES dbo.BookingRevisions(RevisionId)
  );
END
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_BookingRevisions_Booking' AND object_id = OBJECT_ID(N'dbo.BookingRevisions'))
  CREATE NONCLUSTERED INDEX IX_BookingRevisions_Booking ON dbo.BookingRevisions (BookingId, CreatedAt);
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_BookingRevisionChanges_Revision' AND object_id = OBJECT_ID(N'dbo.BookingRevisionChanges'))
  CREATE NONCLUSTERED INDEX IX_BookingRevisionChanges_Revision ON dbo.BookingRevisionChanges (RevisionId);
GO

PRINT 'Migration 19_booking_revisions completed successfully.';
GO
