/*
  Migration 18: remove "Stock is counted" (Shared / Separately in each venue)
  Safe to re-run. Keeps every requirement option and every booking.

  Why: a venue now starts with NO equipment, and you list what each room really has in its own
  "Facilities / equipment" field. Requirement options are the extra items people can REQUEST
  (projector, microphones, catering ...). They share ONE stock pool across all venues.

  What changes in your data
    * Options that were "Separately in each venue" (built-in gear such as chairs or a TV) are set to
      UNLIMITED stock, because counting them as one pool for the whole organisation would wrongly
      refuse bookings. The list of changed options is shown below so you can review it.
      Tip: for built-in gear, type it into the venue's Facilities instead, and set the option to Inactive
      if people should not be able to request it.
    * Options that were "Shared" keep their stock exactly as it was.
    * The StockScope column (and its constraints) is dropped.
*/
USE VenueBooking;
GO

SET NOCOUNT ON;

IF COL_LENGTH(N'dbo.RequirementOptions', N'StockScope') IS NOT NULL
BEGIN
  /* 1. Show what is about to change */
  PRINT 'Options that were counted separately in each venue (stock will become unlimited):';
  EXEC(N'SELECT OptionId, Name, TotalStock AS OldStockPerVenue FROM dbo.RequirementOptions WHERE StockScope = N''PerVenue'' ORDER BY Name');

  /* 2. Built-in gear becomes unlimited rather than a (wrong) organisation-wide pool */
  EXEC(N'UPDATE dbo.RequirementOptions SET TotalStock = NULL WHERE StockScope = N''PerVenue''');

  /* 3. Drop the constraints that mention the column, then the column itself */
  DECLARE @sql NVARCHAR(MAX) = N'';
  SELECT @sql += N'ALTER TABLE dbo.RequirementOptions DROP CONSTRAINT ' + QUOTENAME(dc.name) + N';' + CHAR(10)
  FROM sys.default_constraints dc
  JOIN sys.columns c ON c.object_id = dc.parent_object_id AND c.column_id = dc.parent_column_id
  WHERE dc.parent_object_id = OBJECT_ID(N'dbo.RequirementOptions') AND c.name = N'StockScope';

  SELECT @sql += N'ALTER TABLE dbo.RequirementOptions DROP CONSTRAINT ' + QUOTENAME(cc.name) + N';' + CHAR(10)
  FROM sys.check_constraints cc
  WHERE cc.parent_object_id = OBJECT_ID(N'dbo.RequirementOptions') AND cc.definition LIKE N'%StockScope%';

  SET @sql += N'ALTER TABLE dbo.RequirementOptions DROP COLUMN StockScope;';
  EXEC sys.sp_executesql @sql;

  PRINT 'StockScope removed.';
END
ELSE
  PRINT 'StockScope is already removed. Nothing to do.';
GO

PRINT 'Migration 18_remove_stock_scope completed successfully.';
GO
