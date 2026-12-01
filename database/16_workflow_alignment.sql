/*
  Migration 16: workflow alignment
  Safe to re-run. Keeps every booking and all history.

  * "Manager Validated" and "Pending HR Decision" were two names for the same stage (waiting for the
    Reviewing Officer). Existing rows are folded into "Pending HR Decision" so there is one status per stage.
  * Open requests that are currently owned by their own requester at the final stage are not changed here;
    the application now routes them to an independent Reviewing Officer and tells the requester when none exists.
*/
USE VenueBooking;
GO

SET NOCOUNT ON;

IF OBJECT_ID(N'dbo.Bookings') IS NOT NULL
BEGIN
  DECLARE @Moved INT;

  UPDATE dbo.Bookings
  SET Status = N'Pending HR Decision',
      UpdatedAt = SYSUTCDATETIME()
  WHERE Status = N'Manager Validated';
  SET @Moved = @@ROWCOUNT;

  IF @Moved > 0 AND OBJECT_ID(N'dbo.BookingStatusHistory') IS NOT NULL
  BEGIN
    INSERT INTO dbo.BookingStatusHistory (BookingId, FromStatus, ToStatus, ChangedByUserId, Reason)
    SELECT b.BookingId, N'Manager Validated', N'Pending HR Decision', NULL,
           N'Status name consolidated: Manager Validated is now Pending HR Decision (awaiting Reviewing Officer).'
    FROM dbo.Bookings b
    WHERE b.Status = N'Pending HR Decision'
      AND NOT EXISTS (
        SELECT 1 FROM dbo.BookingStatusHistory h
        WHERE h.BookingId = b.BookingId
          AND h.FromStatus = N'Manager Validated' AND h.ToStatus = N'Pending HR Decision'
      )
      AND EXISTS (
        SELECT 1 FROM dbo.BookingStatusHistory h2
        WHERE h2.BookingId = b.BookingId AND h2.ToStatus = N'Manager Validated'
      );
  END

  PRINT CONCAT('Folded ', @Moved, ' "Manager Validated" booking(s) into "Pending HR Decision".');
END
GO

PRINT 'Migration 16_workflow_alignment completed successfully.';
GO
