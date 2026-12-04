/*
  Migration 17: booking experience
  Safe to re-run. Adds two optional columns; existing bookings and venues are untouched.
    Bookings.EventTitle   - short event name shown in lists, calendar and details (falls back to Purpose when empty)
    Venues.Description    - what the venue is like (shown on the venue cards in the booking form)
*/
USE VenueBooking;
GO

IF COL_LENGTH(N'dbo.Bookings', N'EventTitle') IS NULL
  ALTER TABLE dbo.Bookings ADD EventTitle NVARCHAR(200) NULL;
GO

IF COL_LENGTH(N'dbo.Venues', N'Description') IS NULL
  ALTER TABLE dbo.Venues ADD Description NVARCHAR(500) NULL;
GO

PRINT 'Migration 17_booking_experience completed successfully.';
GO
