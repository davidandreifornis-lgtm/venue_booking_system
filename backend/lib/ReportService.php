<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/SimplePdf.php';
require_once __DIR__ . '/BookingChangeService.php';
require_once __DIR__ . '/BrandingService.php';
require_once __DIR__ . '/VenueScheduleService.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/Response.php';

/**
 * Read-only reporting helpers. Never mutates data.
 */
class ReportService
{
    public static function utilization(array $filters = []): array
    {
        $pdo = Database::pdo();
        [$from, $to, $venueId, $deptId] = self::filters($filters);

        $sql = "
          SELECT
            v.VenueId, v.Name AS VenueName,
            d.DepartmentId, d.Name AS DepartmentName,
            COUNT(*) AS BookingCount,
            SUM(DATEDIFF(MINUTE, b.StartTime, b.EndTime)) AS TotalMinutes,
            AVG(CAST(b.Attendees AS FLOAT)) AS AvgAttendees
          FROM dbo.Bookings b
          INNER JOIN dbo.Venues v ON v.VenueId = b.VenueId
          LEFT JOIN dbo.Departments d ON d.DepartmentId = b.DepartmentId
          WHERE b.Status IN (N'Approved', N'Rescheduled', N'Completed')
            AND b.BookingDate >= ? AND b.BookingDate <= ?
        ";
        $bind = [$from, $to];
        if ($venueId) { $sql .= ' AND b.VenueId = ?'; $bind[] = $venueId; }
        if ($deptId) { $sql .= ' AND b.DepartmentId = ?'; $bind[] = $deptId; }
        $sql .= ' GROUP BY v.VenueId, v.Name, d.DepartmentId, d.Name ORDER BY TotalMinutes DESC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);
        $rows = array_map(static function ($r) {
            return [
                'venueId' => (int)$r['VenueId'],
                'venueName' => $r['VenueName'],
                'departmentId' => $r['DepartmentId'] !== null ? (int)$r['DepartmentId'] : null,
                'departmentName' => $r['DepartmentName'],
                'bookingCount' => (int)$r['BookingCount'],
                'totalMinutes' => (int)$r['TotalMinutes'],
                'totalHours' => round((int)$r['TotalMinutes'] / 60, 1),
                'avgAttendees' => round((float)$r['AvgAttendees'], 1),
            ];
        }, $stmt->fetchAll());

        return ['from' => $from, 'to' => $to, 'rows' => $rows];
    }

    public static function peakHours(array $filters = []): array
    {
        $pdo = Database::pdo();
        [$from, $to] = self::filters($filters);

        $sql = "
          SELECT DATEPART(HOUR, b.StartTime) AS HourOfDay, COUNT(*) AS BookingCount
          FROM dbo.Bookings b
          WHERE b.Status IN (N'Approved', N'Rescheduled', N'Completed')
            AND b.BookingDate >= ? AND b.BookingDate <= ?
          GROUP BY DATEPART(HOUR, b.StartTime)
          ORDER BY HourOfDay
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$from, $to]);
        $rows = array_map(static function ($r) {
            $h = (int)$r['HourOfDay'];
            return [
                'hour' => $h,
                'label' => sprintf('%02d:00', $h),
                'bookingCount' => (int)$r['BookingCount'],
            ];
        }, $stmt->fetchAll());
        return ['from' => $from, 'to' => $to, 'rows' => $rows];
    }

    public static function approvalTurnaround(array $filters = []): array
    {
        $pdo = Database::pdo();
        [$from, $to] = self::filters($filters);

        $sql = "
          SELECT
            AVG(CAST(DATEDIFF(HOUR, b.CreatedAt, b.ValidatedAt) AS FLOAT)) AS AvgHoursToManager,
            AVG(CAST(DATEDIFF(HOUR, COALESCE(b.ValidatedAt, b.CreatedAt), b.DecidedAt) AS FLOAT)) AS AvgHoursToFinal,
            AVG(CAST(DATEDIFF(HOUR, b.CreatedAt, b.DecidedAt) AS FLOAT)) AS AvgHoursTotal,
            COUNT(*) AS SampleSize
          FROM dbo.Bookings b
          WHERE b.DecidedAt IS NOT NULL
            AND b.BookingDate >= ? AND b.BookingDate <= ?
            AND b.Status IN (N'Approved', N'Declined', N'Rescheduled', N'Completed')
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$from, $to]);
        $r = $stmt->fetch() ?: [];
        return [
            'from' => $from,
            'to' => $to,
            'avgHoursToManager' => $r['AvgHoursToManager'] !== null ? round((float)$r['AvgHoursToManager'], 1) : null,
            'avgHoursToFinal' => $r['AvgHoursToFinal'] !== null ? round((float)$r['AvgHoursToFinal'], 1) : null,
            'avgHoursTotal' => $r['AvgHoursTotal'] !== null ? round((float)$r['AvgHoursTotal'], 1) : null,
            'sampleSize' => (int)($r['SampleSize'] ?? 0),
        ];
    }

    public static function statusSummary(array $filters = []): array
    {
        $pdo = Database::pdo();
        [$from, $to] = self::filters($filters);

        $sql = "
          SELECT b.Status, COUNT(*) AS Cnt
          FROM dbo.Bookings b
          WHERE b.BookingDate >= ? AND b.BookingDate <= ?
          GROUP BY b.Status
          ORDER BY Cnt DESC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$from, $to]);
        $rows = array_map(static function ($r) {
            return ['status' => $r['Status'], 'count' => (int)$r['Cnt']];
        }, $stmt->fetchAll());
        return ['from' => $from, 'to' => $to, 'rows' => $rows];
    }

    /** KPI dashboard for the period. */
    public static function overview(array $filters = []): array
    {
        $pdo = Database::pdo();
        [$from, $to] = self::filters($filters);

        $stmt = $pdo->prepare("
          SELECT
            COUNT(*) AS TotalRequests,
            SUM(CASE WHEN Status IN (N'Approved', N'Rescheduled', N'Completed') THEN 1 ELSE 0 END) AS ApprovedCount,
            SUM(CASE WHEN Status IN (N'Declined', N'Rejected by Manager') THEN 1 ELSE 0 END) AS DeclinedCount,
            SUM(CASE WHEN Status = N'Cancelled' THEN 1 ELSE 0 END) AS CancelledCount,
            SUM(CASE WHEN Status IN (N'Pending Manager Validation', N'Pending HR Decision', N'Manager Validated', N'Revision Requested', N'Reschedule Proposed') THEN 1 ELSE 0 END) AS OpenCount,
            AVG(CASE WHEN Status IN (N'Approved', N'Rescheduled', N'Completed') THEN CAST(Attendees AS FLOAT) END) AS AvgAttendees,
            SUM(CASE WHEN Status IN (N'Approved', N'Rescheduled', N'Completed') THEN DATEDIFF(MINUTE, StartTime, EndTime) ELSE 0 END) AS BookedMinutes
          FROM dbo.Bookings
          WHERE BookingDate >= ? AND BookingDate <= ?
        ");
        $stmt->execute([$from, $to]);
        $r = $stmt->fetch() ?: [];

        $topVenues = self::utilization($filters);
        $top = array_slice($topVenues['rows'], 0, 5);

        $deptSql = "
          SELECT TOP 5 d.Name AS DepartmentName, COUNT(*) AS Cnt
          FROM dbo.Bookings b
          LEFT JOIN dbo.Departments d ON d.DepartmentId = b.DepartmentId
          WHERE b.BookingDate >= ? AND b.BookingDate <= ?
            AND b.Status IN (N'Approved', N'Rescheduled', N'Completed')
          GROUP BY d.Name
          ORDER BY Cnt DESC
        ";
        $ds = $pdo->prepare($deptSql);
        $ds->execute([$from, $to]);
        $topDepts = array_map(static function ($row) {
            return [
                'departmentName' => $row['DepartmentName'] ?: 'Unassigned',
                'count' => (int)$row['Cnt'],
            ];
        }, $ds->fetchAll());

        $total = max(1, (int)($r['TotalRequests'] ?? 0));
        $approved = (int)($r['ApprovedCount'] ?? 0);

        return [
            'from' => $from,
            'to' => $to,
            'totalRequests' => (int)($r['TotalRequests'] ?? 0),
            'approvedCount' => $approved,
            'declinedCount' => (int)($r['DeclinedCount'] ?? 0),
            'cancelledCount' => (int)($r['CancelledCount'] ?? 0),
            'openCount' => (int)($r['OpenCount'] ?? 0),
            'approvalRate' => round(100 * $approved / $total, 1),
            'avgAttendees' => $r['AvgAttendees'] !== null ? round((float)$r['AvgAttendees'], 1) : null,
            'bookedHours' => round(((int)($r['BookedMinutes'] ?? 0)) / 60, 1),
            'topVenues' => $top,
            'topDepartments' => $topDepts,
            'turnaround' => self::approvalTurnaround($filters),
            'statusSummary' => self::statusSummary($filters)['rows'],
            'peakHours' => self::peakHours($filters)['rows'],
        ];
    }

    // =====================================================================================================
    // Management report (daily operational report): one data set shared by the Reports page and the PDF
    // =====================================================================================================

    private const GROUP_APPROVED = ['Approved', 'Rescheduled', 'Completed'];
    private const GROUP_DECLINED = ['Declined', 'Rejected by Manager'];
    /** Every request that is still unresolved ("pending" in the report). */
    private const GROUP_OPEN = ['Pending Manager Validation', 'Pending HR Decision', 'Manager Validated', 'Revision Requested', 'Reschedule Proposed'];
    /** Open requests that are competing for the venue slot (used for overlap detection). */
    private const GROUP_COMPETING = ['Pending Manager Validation', 'Manager Validated', 'Pending HR Decision'];

    /** Longest period one report may cover (keeps the report readable and the query light). */
    public const MAX_DAYS = 366;
    /** Rows shown per attention table. The totals are always counted in full. */
    private const CAP_PENDING = 12;
    private const CAP_CONFLICTS = 8;
    private const CAP_CHANGES = 8;

    /**
     * Build the PDF. Callers must already have checked the 'reports.view' permission.
     * @return array{filename:string,bytes:string}
     */
    public static function exportPdf(array $filters = [], ?array $user = null): array
    {
        $report = self::collect($filters, $user);
        $bytes = self::renderPdf($report);
        $m = $report['meta'];
        $name = 'venue-operational-report-' . $m['from'] . ($m['single'] ? '' : '_to_' . $m['to']) . '.pdf';
        return ['filename' => $name, 'bytes' => $bytes];
    }

    /** JSON for the Reports page. Same data as the PDF. */
    public static function daily(array $filters = [], ?array $user = null): array
    {
        return self::collect($filters, $user);
    }

    private static function validDate(string $d): bool
    {
        return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    /** Reads everything the report needs from the database, then hands it to buildReport(). */
    public static function collect(array $filters = [], ?array $user = null): array
    {
        $pdo = Database::pdo();
        // The management report defaults to a single day (today); a missing "to" means the same day as "from".
        $filters['from'] = trim((string)($filters['from'] ?? '')) ?: date('Y-m-d');
        $filters['to'] = trim((string)($filters['to'] ?? '')) ?: $filters['from'];
        [$from, $to, $venueId, $deptId] = self::filters($filters);
        if (!self::validDate((string)$from) || !self::validDate((string)$to) || $to < $from) {
            Response::error('Choose a valid period (From must not be after To).', 422);
        }
        if ((strtotime($to . ' 12:00:00') - strtotime($from . ' 12:00:00')) / 86400 >= self::MAX_DAYS) {
            Response::error('Choose a period of up to ' . self::MAX_DAYS . ' days.', 422);
        }

        // Columns added by later migrations may be missing on older databases.
        $have = [];
        foreach ($pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'Bookings'")->fetchAll() as $c) {
            $have[$c['COLUMN_NAME']] = true;
        }
        $opt = static fn(string $col) => isset($have[$col]) ? "b.{$col}" : "NULL AS {$col}";

        $sql = "SELECT b.BookingId, b.ReferenceCode, b.VenueId, b.Status, b.BookingDate, b.StartTime, b.EndTime,
                       b.CreatedAt, b.ValidatedAt, {$opt('ReachedHrAt')}, {$opt('IsOverdue')}, {$opt('StageEnteredAt')},
                       v.Name AS VenueName
                FROM dbo.Bookings b
                INNER JOIN dbo.Venues v ON v.VenueId = b.VenueId
                WHERE b.BookingDate >= ? AND b.BookingDate <= ?";
        $bind = [$from, $to];
        if ($venueId) { $sql .= ' AND b.VenueId = ?'; $bind[] = $venueId; }
        if ($deptId) { $sql .= ' AND b.DepartmentId = ?'; $bind[] = $deptId; }
        $sql .= ' ORDER BY b.BookingDate, b.StartTime, b.BookingId';
        $st = $pdo->prepare($sql);
        $st->execute($bind);
        $bookings = [];
        foreach ($st->fetchAll() as $r) {
            $bookings[] = [
                'id' => (int)$r['BookingId'], 'ref' => $r['ReferenceCode'], 'venueId' => (int)$r['VenueId'], 'venue' => $r['VenueName'],
                'status' => $r['Status'], 'date' => self::ymd($r['BookingDate']),
                'start' => self::hm($r['StartTime']), 'end' => self::hm($r['EndTime']),
                'createdAt' => self::str($r['CreatedAt']), 'validatedAt' => self::str($r['ValidatedAt']),
                'reachedHrAt' => self::str($r['ReachedHrAt']), 'stageAt' => self::str($r['StageEnteredAt']),
                'isOverdue' => !empty($r['IsOverdue']),
            ];
        }

        // Every registered venue (so unused ones are listed too). Deactivated venues only matter when they have bookings.
        $vsql = 'SELECT VenueId, Name, Status, IsActive, Capacity FROM dbo.Venues';
        $vbind = [];
        if ($venueId) { $vsql .= ' WHERE VenueId = ?'; $vbind[] = $venueId; }
        $vsql .= ' ORDER BY Name';
        $vs = $pdo->prepare($vsql);
        $vs->execute($vbind);
        $venues = [];
        foreach ($vs->fetchAll() as $r) {
            $venues[] = ['id' => (int)$r['VenueId'], 'name' => $r['Name'], 'status' => (string)$r['Status'], 'active' => !empty($r['IsActive'])];
        }
        $usedIds = array_flip(array_column($bookings, 'venueId'));
        $venues = array_values(array_filter($venues, static fn($v) => $v['active'] || isset($usedIds[$v['id']])));

        $venueName = null;
        $deptName = null;
        if ($venueId) {
            foreach ($venues as $v) { if ($v['id'] === $venueId) { $venueName = $v['name']; } }
            if ($venueName === null) { $q = $pdo->prepare('SELECT Name FROM dbo.Venues WHERE VenueId = ?'); $q->execute([$venueId]); $venueName = $q->fetchColumn() ?: null; }
        }
        if ($deptId) {
            $q = $pdo->prepare('SELECT Name FROM dbo.Departments WHERE DepartmentId = ?'); $q->execute([$deptId]); $deptName = $q->fetchColumn() ?: null;
        }

        $roleLabel = ['ReviewingOfficer' => 'Reviewing Officer', 'Administrator' => 'Administrator'][$user['role'] ?? ''] ?? ($user['role'] ?? '');
        $meta = [
            'from' => $from, 'to' => $to, 'venue' => $venueName, 'department' => $deptName,
            'tz' => (string)(date_default_timezone_get() ?: 'UTC'),
            'generatedAt' => time(), 'generatedBy' => $user['name'] ?? ($user['email'] ?? 'System'), 'role' => $roleLabel,
            'reportId' => 'VBR-' . date('Ymd-His'),
            'org' => 'AM-EUROPHARMA Corporation',
        ];

        return self::buildReport([
            'bookings' => $bookings,
            'venues' => $venues,
            'available' => self::availableMinutes($venues, $from, $to),
            'changes' => self::collectChanges($pdo, array_column($bookings, 'id')),
            'hours' => [
                'open' => (string)(Settings::get('operating_hours_start') ?: '08:00'),
                'close' => (string)(Settings::get('operating_hours_end') ?: '17:00'),
            ],
        ], $meta);
    }

    /** Operating minutes each venue offers in the period (per-venue hours, else the global hours). null = unknown. */
    private static function availableMinutes(array $venues, string $from, string $to): array
    {
        $dows = [];
        $end = strtotime($to . ' 12:00:00');
        for ($t = strtotime($from . ' 12:00:00'); $t !== false && $t <= $end; $t = strtotime('+1 day', $t)) {
            $d = (int)date('w', $t);               // 0 = Sunday, the same numbering VenueScheduleService uses
            $dows[$d] = ($dows[$d] ?? 0) + 1;
        }
        $out = [];
        foreach ($venues as $v) {
            try {
                $week = [];
                foreach (VenueScheduleService::getHours($v['id']) as $d) { $week[(int)$d['dayOfWeek']] = $d; }
            } catch (Throwable $e) {
                $out[$v['id']] = null;
                continue;
            }
            $min = 0;
            foreach ($dows as $dow => $n) {
                $d = $week[$dow] ?? null;
                if (!$d || !empty($d['isClosed'])) { continue; }
                $o = self::mins((string)$d['openTime']);
                $c = self::mins((string)$d['closeTime']);
                if ($o !== null && $c !== null && $c > $o) { $min += ($c - $o) * $n; }
            }
            $out[$v['id']] = $min;
        }
        return $out;
    }

    /**
     * Schedule-affecting changes for the given bookings: documented overrides and revisions (migration 19), the same
     * from older status-history lines, plus accepted reschedules and cancellations of approved bookings.
     * @param int[] $ids
     * @return list<array<string,mixed>>
     */
    private static function collectChanges(PDO $pdo, array $ids): array
    {
        if (!$ids) { return []; }
        $events = [];
        $documented = [];
        foreach (BookingChangeService::forBookings($ids) as $list) {
            foreach ($list as $rev) {
                $events[] = [
                    'bookingId' => $rev['bookingId'], 'type' => $rev['type'], 'action' => $rev['action'] ?? null, 'at' => $rev['createdAt'],
                    'reason' => $rev['reason'], 'changes' => $rev['changes'] ?? [], 'legacy' => false,
                ];
                $documented[$rev['bookingId']][] = self::ts($rev['createdAt']);
            }
        }
        $near = static function (array $times, ?int $t): bool {
            foreach ($times as $x) { if ($x && $t && abs($x - $t) <= 15) { return true; } }
            return false;
        };
        $derived = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $h = $pdo->prepare(
                "SELECT h.BookingId, h.FromStatus, h.ToStatus, h.Reason, h.ChangedAt
                 FROM dbo.BookingStatusHistory h WHERE h.BookingId IN ($ph) ORDER BY h.ChangedAt, h.HistoryId"
            );
            $h->execute($chunk);
            foreach ($h->fetchAll() as $x) {
                $reason = trim((string)($x['Reason'] ?? ''));
                $at = self::str($x['ChangedAt']);
                $bid = (int)$x['BookingId'];
                $isOverride = stripos($reason, 'EMERGENCY OVERRIDE') === 0;
                $isRevision = stripos($reason, 'Revised and resubmitted') === 0;
                if ($isOverride || $isRevision) {
                    if (!$near($documented[$bid] ?? [], self::ts($at))) {
                        $events[] = ['bookingId' => $bid, 'type' => $isOverride ? 'Override' : 'Revision', 'action' => null, 'at' => $at, 'reason' => $reason, 'changes' => [], 'legacy' => true];
                        $documented[$bid][] = self::ts($at);
                    }
                    continue;
                }
                if ($x['ToStatus'] === 'Rescheduled') {
                    $derived[] = ['bookingId' => $bid, 'type' => 'Rescheduled', 'action' => null, 'at' => $at, 'reason' => $reason, 'changes' => [], 'legacy' => false];
                } elseif ($x['ToStatus'] === 'Cancelled' && in_array($x['FromStatus'], ['Approved', 'Rescheduled'], true)) {
                    $derived[] = ['bookingId' => $bid, 'type' => 'Cancelled', 'action' => null, 'at' => $at, 'reason' => $reason, 'changes' => [], 'legacy' => false];
                }
            }
        }
        foreach ($derived as $d) {
            if (!$near($documented[$d['bookingId']] ?? [], self::ts($d['at']))) { $events[] = $d; }
        }
        return $events;
    }

    // ------------------------------------------------------------------ pure aggregation

    /**
     * Turns bookings, venues and changes into everything the page and the PDF show. No database access.
     * @param array $in   bookings, venues, available (venueId => operating minutes|null), changes, hours{open,close}, today?
     * @param array $meta from, to, generatedAt, generatedBy, ...
     */
    public static function buildReport(array $in, array $meta): array
    {
        $now = (int)($meta['generatedAt'] ?? time());
        $today = (string)($in['today'] ?? date('Y-m-d', $now));
        $bookings = $in['bookings'] ?? [];
        $avail = $in['available'] ?? [];
        $single = $meta['from'] === $meta['to'];
        $unit = $single ? 'day' : 'period';
        $when = $single ? 'on ' . self::dmyLong($meta['from']) : 'between ' . self::dmy($meta['from']) . ' and ' . self::dmy($meta['to']);
        $meta['single'] = $single;
        $meta['title'] = $single ? 'Daily Operational Report' : 'Operational Report';
        $meta['dateLabel'] = $single ? self::dmyLong($meta['from'], true) : self::dmy($meta['from']) . ' - ' . self::dmy($meta['to']);
        $meta['whenHeader'] = $single ? 'Time' : 'Date / Time';
        $meta['days'] = (int)round((strtotime($meta['to'] . ' 12:00:00') - strtotime($meta['from'] . ' 12:00:00')) / 86400) + 1;

        // ---- venues: every registered venue, bookings or not
        $V = [];
        foreach ($in['venues'] ?? [] as $v) {
            $V[$v['id']] = self::newVenue($v['id'], $v['name'], (string)($v['status'] ?? 'Available'), $v['active'] ?? true);
        }

        $n = ['total' => 0, 'approved' => 0, 'pending' => 0, 'rejected' => 0, 'cancelled' => 0, 'other' => 0];
        $open = [];
        foreach ($bookings as $b) {
            $s = $b['status'];
            $vid = $b['venueId'];
            $V[$vid] ??= self::newVenue($vid, $b['venue'], 'Available', true);
            $V[$vid]['total']++;
            $n['total']++;
            if (in_array($s, self::GROUP_APPROVED, true)) {
                $n['approved']++; $V[$vid]['approved']++;
                $a = self::mins($b['start']); $e = self::mins($b['end']);
                if ($a !== null && $e !== null && $e > $a) { $V[$vid]['iv'][$b['date']][] = [$a, $e]; }
            } elseif (in_array($s, self::GROUP_OPEN, true)) {
                $n['pending']++; $V[$vid]['pending']++; $open[] = $b;
            } elseif (in_array($s, self::GROUP_DECLINED, true)) {
                $n['rejected']++;
            } elseif ($s === 'Cancelled') {
                $n['cancelled']++;
            } else {
                $n['other']++;                 // Expired / No-Show
            }
        }

        $rows = [];
        $occupiedMin = 0;
        foreach ($V as $v) {
            $min = 0;
            foreach ($v['iv'] as $list) { $min += self::unionMinutes($list); }
            $occupiedMin += $min;
            $capacity = $avail[$v['id']] ?? null;
            $util = ($capacity && $min > 0) ? min(100.0, round(100 * $min / $capacity, 1)) : ($min === 0 ? 0.0 : null);
            $rows[] = [
                'id' => $v['id'], 'name' => $v['name'], 'note' => $v['note'],
                'total' => $v['total'], 'approved' => $v['approved'], 'pending' => $v['pending'],
                'minutes' => $min, 'hours' => round($min / 60, 1), 'utilization' => $util, 'level' => self::venueLevel($min, $util),
            ];
        }
        usort($rows, static fn($a, $b) => $b['minutes'] <=> $a['minutes'] ?: $b['approved'] <=> $a['approved'] ?: $b['total'] <=> $a['total'] ?: strcasecmp($a['name'], $b['name']));
        $venuesTotal = count($rows);
        $used = array_values(array_filter($rows, static fn($r) => $r['minutes'] > 0));
        $unused = array_values(array_filter($rows, static fn($r) => $r['total'] === 0));
        $nUsed = count($used);

        $nTop = $nUsed >= 6 ? 3 : (int)ceil($nUsed / 2);
        $busiest = array_slice($used, 0, $nTop);
        $least = array_slice(array_reverse(array_slice($used, $nTop)), 0, 2);
        $lbl = static fn(array $r) => $r['name'] . ' (' . self::fmtH($r['minutes']) . ' h, ' . $r['approved'] . ' approved)';
        $venueNotes = [
            'busiest' => $busiest ? implode('; ', array_map($lbl, $busiest)) : null,
            'least' => $least ? implode('; ', array_map($lbl, $least)) : null,
            'none' => $unused ? self::listNames(array_column($unused, 'name'), 8) : null,
        ];

        // ---- overview
        $decided = $n['approved'] + $n['rejected'];
        $closed = $n['rejected'] + $n['cancelled'];
        $rate = $decided ? round(100 * $n['approved'] / $decided) : null;
        $venuesWithRequests = count(array_filter($rows, static fn($r) => $r['total'] > 0));
        if ($n['total'] === 0) {
            $para = "No booking requests are recorded {$when}. All {$venuesTotal} registered venue" . ($venuesTotal === 1 ? ' is' : 's are') . ' free in this ' . $unit . '.';
        } else {
            $para = $n['total'] . ' booking request' . ($n['total'] === 1 ? ' was' : 's were') . " recorded {$when} across {$venuesWithRequests} venue" . ($venuesWithRequests === 1 ? '' : 's')
                . ': ' . $n['approved'] . ' approved, ' . $n['pending'] . ' pending and ' . $closed . ' rejected or cancelled'
                . ($n['other'] ? ', plus ' . $n['other'] . ' expired or no-show' : '') . '. ';
            $para .= $n['approved'] > 0
                ? 'Approved bookings occupy ' . self::fmtH($occupiedMin) . ' venue-hours, with ' . $nUsed . ' of ' . $venuesTotal . ' venue' . ($venuesTotal === 1 ? '' : 's') . ' in use.'
                : 'No booking has been approved, so no venue time is occupied.';
            if ($rate !== null) { $para .= " {$rate}% of decided requests were approved."; }
        }
        $overview = [
            'total' => $n['total'], 'approved' => $n['approved'], 'pending' => $n['pending'],
            'closed' => $closed, 'rejected' => $n['rejected'], 'cancelled' => $n['cancelled'], 'other' => $n['other'],
            'venuesUsed' => $nUsed, 'venuesTotal' => $venuesTotal,
            'occupiedHours' => round($occupiedMin / 60, 1), 'approvalRate' => $rate, 'summary' => $para,
        ];

        // ---- conflicts (needed by the activity table and the highlights)
        $conflicts = self::findConflicts($bookings);

        // ---- activity by time of day (bookings that are approved or still pending, counted by start time)
        $activity = self::buildActivity($bookings, $conflicts, $in['hours'] ?? [], $unit);

        // ---- highlights
        $sameYear = substr($meta['from'], 0, 4) === substr($meta['to'], 0, 4);
        $fmtWhen = static function (string $date, string $a, string $b) use ($single, $sameYear): string {
            $day = $single ? '' : (($sameYear ? date('j M', strtotime($date . ' 12:00:00')) : self::dmy($date)) . ', ');
            return $day . $a . ' - ' . $b;
        };
        $attention = self::buildAttention($open, $conflicts, $in['changes'] ?? [], $in['venues'] ?? [], $bookings, $now, $today, $fmtWhen);

        $report = [
            'meta' => $meta, 'overview' => $overview,
            'venues' => ['rows' => $rows, 'notes' => $venueNotes, 'legend' => 'Utilization = occupied hours / operating hours in the ' . $unit . '. High 60% and above, Moderate 30-59%, Low under 30%.'],
            'activity' => $activity, 'attention' => $attention,
        ];
        $report['conclusion'] = self::conclusion($report, $when);
        return $report;
    }

    private static function newVenue(int $id, string $name, string $status, $active): array
    {
        $note = '';
        if (!$active) { $note = 'inactive'; }
        elseif ($status !== '' && $status !== 'Available') { $note = strtolower($status); }
        return ['id' => $id, 'name' => $name, 'note' => $note, 'status' => $status, 'active' => (bool)$active, 'total' => 0, 'approved' => 0, 'pending' => 0, 'iv' => []];
    }

    /** Total minutes covered by a set of [start,end] intervals, counting overlaps once. */
    private static function unionMinutes(array $list): int
    {
        usort($list, static fn($a, $b) => $a[0] <=> $b[0]);
        $sum = 0;
        $curS = null;
        $curE = null;
        foreach ($list as [$s, $e]) {
            if ($curE === null || $s > $curE) {
                if ($curE !== null) { $sum += $curE - $curS; }
                [$curS, $curE] = [$s, $e];
            } else {
                $curE = max($curE, $e);
            }
        }
        return $curE === null ? 0 : $sum + ($curE - $curS);
    }

    private static function venueLevel(int $minutes, ?float $util): string
    {
        if ($minutes <= 0) { return 'Unused'; }
        if ($util === null) { return 'In use'; }
        return $util >= 60 ? 'High' : ($util >= 30 ? 'Moderate' : 'Low');
    }

    /**
     * Overlapping bookings at the same venue and date. "Confirmed" = both hold the slot; "Competing" = at least one
     * is still waiting for a decision. Requests that wait for the requester (revision / new time) are not compared.
     * @return list<array<string,mixed>>
     */
    private static function findConflicts(array $bookings): array
    {
        $groups = [];
        foreach ($bookings as $b) {
            if (!in_array($b['status'], array_merge(self::GROUP_APPROVED, self::GROUP_COMPETING), true)) { continue; }
            $s = self::mins($b['start']); $e = self::mins($b['end']);
            if ($s === null || $e === null || $e <= $s) { continue; }
            $groups[$b['venueId'] . '|' . $b['date']][] = $b + ['s' => $s, 'e' => $e];
        }
        $out = [];
        foreach ($groups as $list) {
            usort($list, static fn($a, $b) => $a['s'] <=> $b['s'] ?: $a['e'] <=> $b['e'] ?: $a['id'] <=> $b['id']);
            $c = count($list);
            for ($i = 0; $i < $c; $i++) {
                for ($j = $i + 1; $j < $c; $j++) {
                    if ($list[$j]['s'] >= $list[$i]['e']) { break; }      // sorted by start: nothing further overlaps $i
                    $a = $list[$i]; $b = $list[$j];
                    $confirmed = in_array($a['status'], self::GROUP_APPROVED, true) && in_array($b['status'], self::GROUP_APPROVED, true);
                    $out[] = [
                        'venueId' => $a['venueId'], 'venue' => $a['venue'], 'date' => $a['date'],
                        'from' => $b['s'], 'to' => min($a['e'], $b['e']),
                        'kind' => $confirmed ? 'Confirmed overlap' : 'Competing requests', 'confirmed' => $confirmed,
                        'a' => ['id' => $a['id'], 'ref' => $a['ref'], 'status' => $a['status']],
                        'b' => ['id' => $b['id'], 'ref' => $b['ref'], 'status' => $b['status']],
                    ];
                }
            }
        }
        usort($out, static fn($x, $y) => (int)$y['confirmed'] <=> (int)$x['confirmed'] ?: strcmp($x['date'], $y['date']) ?: $x['from'] <=> $y['from']);
        return $out;
    }

    private static function buildActivity(array $bookings, array $conflicts, array $hours, string $unit): array
    {
        $open = self::mins((string)($hours['open'] ?? '08:00')) ?? 480;
        $close = self::mins((string)($hours['close'] ?? '17:00')) ?? 1020;
        if ($close <= $open) { $open = 480; $close = 1020; }
        $from = intdiv($open, 60) * 60;
        $to = (int)(ceil($close / 60) * 60);
        $blank = ['bookings' => 0, 'approved' => 0, 'pending' => 0, 'overlaps' => 0];

        // Two-hour periods across the operating day, plus "before" / "after" rows that only appear when needed.
        $R = ['before' => ['label' => 'Before ' . self::minLabel($from), 'outside' => true] + $blank];
        $edges = [];
        for ($s = $from; $s < $to; $s += 120) {
            $e = min($s + 120, $to);
            $edges[] = [$s, $e];
            $R[$s] = ['label' => self::minLabel($s) . ' - ' . self::minLabel($e), 'outside' => false] + $blank;
        }
        $R['after'] = ['label' => 'After ' . self::minLabel($to), 'outside' => true] + $blank;
        $keyFor = static function (int $m) use ($edges, $from, $to): string|int {
            if ($m < $from) { return 'before'; }
            if ($m >= $to) { return 'after'; }
            foreach ($edges as [$s, $e]) { if ($m >= $s && $m < $e) { return $s; } }
            return 'after';
        };

        $total = 0;
        foreach ($bookings as $b) {
            $isA = in_array($b['status'], self::GROUP_APPROVED, true);
            if (!$isA && !in_array($b['status'], self::GROUP_OPEN, true)) { continue; }
            $m = self::mins($b['start']);
            if ($m === null) { continue; }
            $k = $keyFor($m);
            $R[$k]['bookings']++;
            $R[$k][$isA ? 'approved' : 'pending']++;
            $total++;
        }
        foreach ($conflicts as $c) {
            $R[$keyFor((int)$c['from'])]['overlaps']++;
        }

        $rows = [];
        foreach ($R as $k => $r) {
            if ($r['outside'] && !$r['bookings'] && !$r['overlaps']) { continue; }
            $rows[] = $r;
        }
        $max = 0;
        foreach ($rows as $r) { $max = max($max, $r['bookings']); }
        foreach ($rows as &$r) {
            $r['share'] = $total ? (int)round(100 * $r['bookings'] / $total) : 0;
            $r['level'] = $r['bookings'] === 0 ? 'None'
                : ($r['bookings'] === $max ? 'Peak' : ($r['bookings'] >= 0.66 * $max ? 'High' : ($r['bookings'] >= 0.34 * $max ? 'Moderate' : 'Low')));
        }
        unset($r);

        // ---- short interpretation
        $lines = [];
        if ($total === 0) {
            $lines[] = 'No approved or pending bookings fall in this ' . $unit . ', so there is no activity pattern to report.';
        } else {
            $peak = array_values(array_filter($rows, static fn($r) => $r['bookings'] === $max));
            $cnt = $max . ' booking' . ($max === 1 ? '' : 's');
            $lines[] = count($peak) === 1
                ? 'Busiest: ' . $peak[0]['label'] . ' (' . $cnt . ', ' . $peak[0]['share'] . "% of the {$unit}'s bookings)."
                : 'Busiest: ' . self::joinAnd(array_map(static fn($r) => $r['label'], array_slice($peak, 0, 3))) . ' (' . $cnt . ' each).';
            $window = array_values(array_filter($rows, static fn($r) => !$r['outside']));
            $quiet = array_values(array_filter($window, static fn($r) => $r['bookings'] === 0));
            if ($quiet && count($quiet) === count($window)) {
                $lines[] = 'Low activity: no booking starts within operating hours.';
            } elseif ($quiet) {
                $names = array_map(static fn($r) => $r['label'], array_slice($quiet, 0, 3));
                $more = count($quiet) - 3;
                $lines[] = 'Low activity: no bookings start in ' . self::joinAnd($names, 'or') . ($more > 0 ? ' or ' . $more . ' other period' . ($more === 1 ? '' : 's') : '') . '.';
            } elseif ($window) {
                $min = min(array_column($window, 'bookings'));
                $low = array_values(array_filter($window, static fn($r) => $r['bookings'] === $min));
                if ($min < $max) {
                    $lines[] = 'Low activity: ' . self::joinAnd(array_map(static fn($r) => $r['label'], array_slice($low, 0, 3)))
                        . ' (' . $min . ' booking' . ($min === 1 ? '' : 's') . (count($low) > 1 ? ' each' : '') . ').';
                }
            }
        }
        $nc = count($conflicts);
        if ($nc === 0) {
            $lines[] = 'Scheduling conflicts: none detected.';
        } else {
            $conf = count(array_filter($conflicts, static fn($c) => $c['confirmed']));
            $lines[] = 'Scheduling conflicts: ' . $nc . ' overlapping schedule' . ($nc === 1 ? '' : 's') . ' (' . $conf . ' between confirmed bookings, ' . ($nc - $conf) . ' involving a pending request). Details in section 4.';
        }
        return ['rows' => $total ? $rows : [], 'total' => $total, 'peak' => $max, 'summary' => $lines, 'overlaps' => $nc];
    }

    private static function buildAttention(array $open, array $conflicts, array $changes, array $venues, array $bookings, int $now, string $today, callable $fmtWhen): array
    {
        $byId = [];
        foreach ($bookings as $b) { $byId[$b['id']] = $b; }

        // ---- pending
        $overlapWith = [];
        foreach ($conflicts as $c) {
            $overlapWith[$c['a']['id']][] = $c['b']['ref'];
            $overlapWith[$c['b']['id']][] = $c['a']['ref'];
        }
        $pending = [];
        foreach ($open as $b) {
            $since = self::ts($b['stageAt'] ?: ($b['reachedHrAt'] ?: ($b['validatedAt'] ?: $b['createdAt'])));
            $wait = $since ? max(0, ($now - $since) / 3600) : null;
            $notes = [];
            if ($b['date'] < $today) { $notes[] = 'Event date has passed'; }
            if (!empty($overlapWith[$b['id']])) { $notes[] = 'Overlaps ' . implode(', ', array_slice(array_unique($overlapWith[$b['id']]), 0, 2)); }
            if ($b['isOverdue']) { $notes[] = 'Flagged overdue'; }
            $pending[] = [
                'id' => $b['id'], 'ref' => $b['ref'], 'venue' => $b['venue'], 'date' => $b['date'], 'start' => $b['start'], 'end' => $b['end'],
                'when' => $fmtWhen($b['date'], self::t12($b['start']), self::t12($b['end'])),
                'waitingOn' => self::stageLabel($b['status']), 'waitHours' => $wait, 'waiting' => self::waitLabel($wait),
                'passed' => $b['date'] < $today, 'overdue' => $b['isOverdue'], 'note' => implode('; ', $notes),
                'forApproval' => in_array($b['status'], self::GROUP_COMPETING, true),
            ];
        }
        usort($pending, static fn($a, $b) => ($b['waitHours'] ?? -1) <=> ($a['waitHours'] ?? -1) ?: strcmp($a['date'] . $a['start'], $b['date'] . $b['start']));
        $pTotal = count($pending);
        $over48 = count(array_filter($pending, static fn($p) => ($p['waitHours'] ?? 0) >= 48));
        $passed = count(array_filter($pending, static fn($p) => $p['passed']));
        $forApproval = count(array_filter($pending, static fn($p) => $p['forApproval']));
        $ps = [];
        if ($pTotal) {
            $ps[] = $forApproval . ' await' . ($forApproval === 1 ? 's' : '') . ' approval and ' . ($pTotal - $forApproval) . ' await' . (($pTotal - $forApproval) === 1 ? 's' : '') . ' the requester (revision or new time).';
            $extra = [];
            if ($over48) { $extra[] = $over48 . ' ha' . ($over48 === 1 ? 's' : 've') . ' waited more than 48 hours'; }
            if ($passed) { $extra[] = $passed . ' ha' . ($passed === 1 ? 's' : 've') . ' an event date that has already passed'; }
            if ($extra) { $ps[] = ucfirst(implode(' and ', $extra)) . '.'; }
        }

        // ---- conflicts
        $cRows = [];
        foreach (array_slice($conflicts, 0, self::CAP_CONFLICTS) as $c) {
            $cRows[] = [
                'venue' => $c['venue'], 'when' => $fmtWhen($c['date'], self::minLabel((int)$c['from']), self::minLabel((int)$c['to'])),
                'bookings' => $c['a']['ref'] . ' (' . self::shortStatus($c['a']['status']) . ') and ' . $c['b']['ref'] . ' (' . self::shortStatus($c['b']['status']) . ')',
                'kind' => $c['kind'], 'confirmed' => $c['confirmed'], 'a' => $c['a'], 'b' => $c['b'],
            ];
        }
        $cTotal = count($conflicts);
        $cConf = count(array_filter($conflicts, static fn($c) => $c['confirmed']));
        $cs = [];
        if ($cTotal) {
            $cs[] = $cConf
                ? $cConf . ' confirmed overlap' . ($cConf === 1 ? ' means' : 's mean') . ' two approved bookings hold the same venue time and should be resolved first.'
                : 'No two approved bookings overlap.';
            if ($cTotal - $cConf) { $cs[] = ($cTotal - $cConf) . ' pending request' . (($cTotal - $cConf) === 1 ? ' competes' : 's compete') . ' for an occupied or contested slot; approving one will trigger the automatic handling of the other.'; }
        }

        // ---- schedule changes
        $items = [];
        foreach ($changes as $ch) {
            $b = $byId[$ch['bookingId']] ?? null;
            if (!$b) { continue; }
            $isSlot = BookingChangeService::touchesSlot($ch['changes'] ?? []);
            if ($ch['type'] === 'Revision' && !$isSlot) { continue; }      // ordinary edits are not reported
            $label = ['Override' => 'Emergency override', 'Revision' => 'Revised schedule', 'Rescheduled' => 'Rescheduled', 'Cancelled' => 'Cancelled after approval'][$ch['type']] ?? $ch['type'];
            if (!empty($ch['changes'])) {
                $what = BookingChangeService::summarize($ch['changes'], 140);
            } elseif ($ch['type'] === 'Rescheduled') {
                $what = 'Now ' . $fmtWhen($b['date'], self::t12($b['start']), self::t12($b['end']));
            } elseif ($ch['type'] === 'Cancelled' || ($ch['action'] ?? '') === 'Cancelled') {
                $what = 'Approved booking cancelled';
            } else {
                $what = 'See booking history';
            }
            $items[] = ['id' => $b['id'], 'ref' => $b['ref'], 'venue' => $b['venue'], 'type' => $ch['type'], 'label' => $label, 'what' => $what, 'reason' => trim((string)($ch['reason'] ?? '')), 'at' => $ch['at']];
        }
        usort($items, static fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
        $chTotal = count($items);
        $cnt = [];
        foreach ($items as $i) { $cnt[$i['type']] = ($cnt[$i['type']] ?? 0) + 1; }
        $chs = [];
        if ($chTotal) {
            $parts = [];
            foreach (['Override' => 'emergency override', 'Rescheduled' => 'rescheduled', 'Cancelled' => 'cancelled after approval', 'Revision' => 'revised'] as $k => $w) {
                if (!empty($cnt[$k])) { $parts[] = $cnt[$k] . ' ' . $w . ($k === 'Override' && $cnt[$k] > 1 ? 's' : ''); }
            }
            $chs[] = $chTotal . ' significant schedule change' . ($chTotal === 1 ? '' : 's') . ': ' . implode(', ', $parts) . '.';
        }

        // ---- other issues supported by the data
        $other = [];
        foreach ($venues as $v) {
            $notAvail = !($v['active'] ?? true) || (($v['status'] ?? 'Available') !== 'Available' && ($v['status'] ?? '') !== '');
            if (!$notAvail) { continue; }
            $refs = [];
            foreach ($bookings as $b) {
                if ($b['venueId'] === $v['id'] && $b['date'] >= $today && (in_array($b['status'], self::GROUP_APPROVED, true) || in_array($b['status'], self::GROUP_OPEN, true))) { $refs[] = $b['ref']; }
            }
            if ($refs) {
                $other[] = $v['name'] . ' is currently ' . (!($v['active'] ?? true) ? 'inactive' : 'marked ' . strtolower((string)$v['status'])) . ' but has ' . count($refs) . ' upcoming booking' . (count($refs) === 1 ? '' : 's') . ' in this period (' . implode(', ', array_slice($refs, 0, 3)) . (count($refs) > 3 ? ', ...' : '') . ').';
            }
        }

        return [
            'pending' => ['rows' => array_slice($pending, 0, self::CAP_PENDING), 'total' => $pTotal, 'hidden' => max(0, $pTotal - self::CAP_PENDING), 'over48' => $over48, 'passed' => $passed, 'forApproval' => $forApproval, 'summary' => $ps],
            'conflicts' => ['rows' => $cRows, 'total' => $cTotal, 'confirmed' => $cConf, 'hidden' => max(0, $cTotal - self::CAP_CONFLICTS), 'summary' => $cs],
            'changes' => ['rows' => array_slice($items, 0, self::CAP_CHANGES), 'total' => $chTotal, 'hidden' => max(0, $chTotal - self::CAP_CHANGES), 'summary' => $chs],
            'other' => $other,
            'count' => $pTotal + $cTotal + $chTotal + count($other),
        ];
    }

    private static function conclusion(array $r, string $when): string
    {
        $o = $r['overview'];
        $a = $r['attention'];
        if ($o['total'] === 0) {
            return "No booking activity is recorded {$when}, so no management action is required.";
        }
        $needs = [];
        if ($a['pending']['total']) {
            $needs[] = $a['pending']['total'] . ' pending booking' . ($a['pending']['total'] === 1 ? '' : 's') . ($a['pending']['over48'] ? ' (' . $a['pending']['over48'] . ' waiting over 48 hours)' : '');
        }
        if ($a['conflicts']['total']) {
            $needs[] = $a['conflicts']['total'] . ' scheduling conflict' . ($a['conflicts']['total'] === 1 ? '' : 's') . ($a['conflicts']['confirmed'] ? ' (' . $a['conflicts']['confirmed'] . ' between confirmed bookings)' : '');
        }
        if ($a['changes']['total']) {
            $needs[] = 'review of ' . $a['changes']['total'] . ' significant schedule change' . ($a['changes']['total'] === 1 ? '' : 's');
        }
        if ($a['other']) {
            $needs[] = count($a['other']) . ' other issue' . (count($a['other']) === 1 ? '' : 's');
        }
        $s = $needs
            ? 'Management attention is needed on ' . self::joinAnd($needs) . '.'
            : 'No pending approvals, scheduling conflicts or significant schedule changes need management attention.';
        $rows = $r['venues']['rows'];
        $unused = count(array_filter($rows, static fn($x) => $x['total'] === 0));
        if ($o['venuesUsed'] > 0 && $rows) {
            $top = $rows[0];
            $s .= ' Venue use was led by ' . $top['name'] . ' (' . self::fmtH($top['minutes']) . ' occupied hours)';
            $s .= $unused ? '; ' . $unused . ' of ' . $o['venuesTotal'] . ' venue' . ($o['venuesTotal'] === 1 ? ' has' : 's have') . ' no bookings and could absorb additional demand.' : '.';
        } elseif ($unused && $unused === $o['venuesTotal']) {
            $s .= ' No venue has any booking.';
        }
        return $s;
    }

    // ------------------------------------------------------------------ PDF layout

    /**
     * The PDF follows the same order as the Reports page: title and date, overview, venue utilization, booking activity,
     * important highlights, conclusion. It runs to as many A4 pages as the data needs; tables repeat their header.
     */
    public static function renderPdf(array $r): string
    {
        $m = $r['meta'];
        $o = $r['overview'];
        $a = $r['attention'];
        $pdf = new SimplePdf();
        $pdf->setOrganization((string)($m['org'] ?? ''));
        $pdf->setLogoBytes(BrandingService::logoBytes());
        $pdf->setTitle($m['title'] . ' - ' . $m['dateLabel']);
        $pdf->setRunning($m['title'], $m['dateLabel']);
        $pdf->setFooter(($m['org'] ?? '') . '  -  Confidential, for management use  -  ' . $m['reportId']);

        $meta = [
            [$m['single'] ? 'Reporting date' : 'Reporting period', $m['dateLabel']],
            ['Generated', date('j M Y, g:i A', $m['generatedAt']) . ' (' . $m['tz'] . ')'],
            ['Prepared for', $m['generatedBy'] . ($m['role'] ? ' (' . $m['role'] . ')' : '')],
        ];
        $meta[] = ['Scope', ($m['venue'] ?: 'All venues') . ', ' . ($m['department'] ?: 'all departments')];
        $pdf->cover($m['title'], 'Venue booking management report', $meta);

        // ---- 1. overview
        $pdf->heading('1. ' . ($m['single'] ? 'Daily Overview' : 'Overview'));
        $pdf->kpiCards([
            ['label' => 'Total bookings', 'value' => $o['total'], 'tone' => 'info'],
            ['label' => 'Approved', 'value' => $o['approved'], 'tone' => 'good'],
            ['label' => 'Pending', 'value' => $o['pending'], 'tone' => $o['pending'] ? 'warn' : 'gray'],
            ['label' => 'Rejected/Cancelled', 'value' => $o['closed'], 'tone' => 'gray'],
            ['label' => 'Venues used', 'value' => $o['venuesUsed'], 'sub' => 'of ' . $o['venuesTotal'] . ' venue' . ($o['venuesTotal'] === 1 ? '' : 's'), 'tone' => 'info'],
        ], 5);
        $pdf->note('Summary', $o['summary'], 'gray');

        // ---- 2. venue utilization
        $nv = count($r['venues']['rows']);
        $pdf->heading('2. Venue Utilization Summary', 1, 36 + 19 + min($nv, 12) * 21 + 100);
        $rows = [];
        foreach ($r['venues']['rows'] as $v) {
            $label = $v['utilization'] !== null && $v['minutes'] > 0 ? $v['level'] . ' ' . (int)round($v['utilization']) . '%' : $v['level'];
            $rows[] = [
                $v['name'] . ($v['note'] ? ' (' . $v['note'] . ')' : ''), (string)$v['total'], (string)$v['approved'], (string)$v['pending'],
                self::fmtH($v['minutes']), ['t' => $label, 'pill' => self::levelPill($v['level'])],
            ];
        }
        $pdf->table(['Venue', 'Total Bookings', 'Approved', 'Pending', 'Occupied Hours', 'Utilization'], $rows, [3.3, 1.3, 1.0, 0.9, 1.4, 1.6], ['align' => ['L', 'R', 'R', 'R', 'R', 'C'], 'size' => 8.4, 'maxLines' => 2, 'pad' => 4, 'reserve' => 80]);
        $n = $r['venues']['notes'];
        $lines = [
            'Busiest: ' . ($n['busiest'] ?? 'no venue has approved bookings in this period.'),
        ];
        if ($n['least']) { $lines[] = 'Least utilized: ' . $n['least']; }
        $lines[] = 'Without bookings: ' . ($n['none'] ?? 'none, every venue has at least one booking.');
        $pdf->note('Utilization highlights', implode("\n", $lines), 'gray');
        $pdf->description($r['venues']['legend']);

        // ---- 3. booking activity
        $act = $r['activity'];
        $pdf->heading('3. Booking Activity Summary', 1, 36 + 19 + count($act['rows']) * 20 + 14 * count($act['summary']) + 34);
        if ($act['rows']) {
            $rows = [];
            foreach ($act['rows'] as $x) {
                $rows[] = [$x['label'], (string)$x['bookings'], (string)$x['approved'], (string)$x['pending'], (string)$x['overlaps'], ['t' => $x['level'], 'pill' => self::levelPill($x['level'], true)]];
            }
            $pdf->table(['Time Period (start time)', 'Bookings', 'Approved', 'Pending', 'Overlaps', 'Activity'], $rows, [3.2, 1.1, 1.1, 1.0, 1.0, 1.3], ['align' => ['L', 'R', 'R', 'R', 'R', 'C'], 'size' => 8.4, 'maxLines' => 1, 'pad' => 4, 'reserve' => 70]);
        }
        $pdf->note('Interpretation', implode("\n", $act['summary']), 'gray');

        // ---- 4. highlights
        $pdf->heading('4. Important Booking Highlights');
        if ($a['count'] === 0) {
            $pdf->note('Nothing to escalate', 'No pending bookings, scheduling conflicts, significant schedule changes or other issues need management attention.', 'good');
        }
        if ($a['pending']['total']) {
            $pdf->heading('Pending bookings (' . $a['pending']['total'] . ')', 2, 100);
            $rows = [];
            foreach ($a['pending']['rows'] as $p) {
                $rows[] = [['t' => $p['ref'], 'bold' => true], $p['venue'], $p['when'], $p['waitingOn'], $p['waiting'], $p['note']];
            }
            $pdf->table(['Booking', 'Venue', $m['whenHeader'], 'Waiting On', 'Waiting', 'Note'], $rows, [1.2, 1.8, 2.3, 1.6, 0.9, 2.3], ['size' => 7.8, 'maxLines' => 2, 'pad' => 3.5, 'reserve' => 66]);
            $text = implode(' ', $a['pending']['summary']);
            if ($a['pending']['hidden']) { $text .= ' The ' . count($a['pending']['rows']) . ' longest-waiting are listed; ' . $a['pending']['hidden'] . ' more are in the Pending Decisions list.'; }
            $pdf->note('Pending', $text, 'warn');
        }
        if ($a['conflicts']['total']) {
            $pdf->heading('Scheduling conflicts (' . $a['conflicts']['total'] . ')', 2, 100);
            $rows = [];
            foreach ($a['conflicts']['rows'] as $c) {
                $rows[] = [$c['venue'], $c['when'], $c['bookings'], ['t' => $c['kind'], 'pill' => $c['confirmed'] ? [[254, 226, 226], [153, 27, 27]] : [[254, 243, 199], [146, 64, 14]]]];
            }
            $pdf->table(['Venue', $m['single'] ? 'Overlap' : 'Date / Overlap', 'Bookings', 'Type'], $rows, [1.7, 2.0, 3.6, 1.9], ['size' => 7.8, 'maxLines' => 2, 'pad' => 3.5, 'align' => ['L', 'L', 'L', 'C'], 'reserve' => 66]);
            $text = implode(' ', $a['conflicts']['summary']);
            if ($a['conflicts']['hidden']) { $text .= ' ' . $a['conflicts']['hidden'] . ' more not shown.'; }
            $pdf->note('Conflicts', $text, $a['conflicts']['confirmed'] ? 'bad' : 'warn');
        }
        if ($a['changes']['total']) {
            $pdf->heading('Schedule changes (' . $a['changes']['total'] . ')', 2, 100);
            $rows = [];
            foreach ($a['changes']['rows'] as $c) {
                $rows[] = [['t' => $c['ref'], 'bold' => true], $c['label'], $c['what'], $c['reason'] !== '' ? $c['reason'] : '-'];
            }
            $pdf->table(['Booking', 'Change', 'Details', 'Reason'], $rows, [1.3, 1.7, 3.2, 2.9], ['size' => 7.8, 'maxLines' => 3, 'pad' => 3.5, 'reserve' => 66]);
            $text = implode(' ', $a['changes']['summary']);
            if ($a['changes']['hidden']) { $text .= ' The latest ' . count($a['changes']['rows']) . ' are listed; ' . $a['changes']['hidden'] . ' more are in the booking histories.'; }
            $pdf->note('Schedule changes', $text, 'gray');
        }
        if ($a['other']) {
            $pdf->callout('Other issues', $a['other'], 'warn');
        }

        // ---- 5. conclusion
        $pdf->heading('5. Management Conclusion', 1, 120);
        $pdf->note('Overall', $r['conclusion'], $a['count'] ? 'warn' : 'info');

        return $pdf->output();
    }

    /** Pill colours for the venue and activity level labels. */
    private static function levelPill(string $level, bool $activity = false): array
    {
        $map = [
            'High' => [[219, 234, 254], [30, 64, 175]], 'Peak' => [[219, 234, 254], [30, 64, 175]],
            'Moderate' => [[220, 252, 231], [22, 101, 52]],
            'Low' => [[254, 243, 199], [146, 64, 14]],
            'Unused' => [[241, 245, 249], [100, 116, 139]], 'None' => [[241, 245, 249], [100, 116, 139]],
            'In use' => [[241, 245, 249], [71, 85, 105]],
        ];
        if ($activity && $level === 'High') { return [[239, 246, 255], [37, 99, 235]]; }
        if ($activity && $level === 'Moderate') { return [[241, 245, 249], [71, 85, 105]]; }
        return $map[$level] ?? [[241, 245, 249], [71, 85, 105]];
    }

    // ------------------------------------------------------------------ small helpers

    private static function stageLabel(string $status): string
    {
        return [
            'Pending Manager Validation' => 'Manager', 'Pending HR Decision' => 'Reviewing Officer', 'Manager Validated' => 'Reviewing Officer',
            'Revision Requested' => 'Requester (revision)', 'Reschedule Proposed' => 'Requester (new time)',
        ][$status] ?? $status;
    }

    private static function shortStatus(string $status): string
    {
        return [
            'Approved' => 'approved', 'Rescheduled' => 'rescheduled', 'Completed' => 'completed',
            'Pending Manager Validation' => 'pending manager', 'Manager Validated' => 'pending review', 'Pending HR Decision' => 'pending review',
        ][$status] ?? strtolower($status);
    }

    private static function waitLabel(?float $h): string
    {
        if ($h === null) { return '-'; }
        if ($h < 1) { return 'Under 1 h'; }
        if ($h < 48) { return floor($h) . ' h'; }
        return floor($h / 24) . ' days';
    }

    /** 6.5 -> "6.5", 6.0 -> "6", from minutes. */
    private static function fmtH(int $minutes): string
    {
        $s = number_format($minutes / 60, 1, '.', '');
        return substr($s, -2) === '.0' ? substr($s, 0, -2) : $s;
    }

    /** "A, B and C" (or "or"). */
    private static function joinAnd(array $items, string $word = 'and'): string
    {
        $items = array_values($items);
        $n = count($items);
        if ($n <= 1) { return (string)($items[0] ?? ''); }
        return implode(', ', array_slice($items, 0, $n - 1)) . " {$word} " . $items[$n - 1];
    }

    private static function listNames(array $names, int $max): string
    {
        if (count($names) <= $max) { return self::joinAnd($names) . '.'; }
        return implode(', ', array_slice($names, 0, $max)) . ' and ' . (count($names) - $max) . ' more.';
    }

    /** Minutes since midnight -> "8:00 AM". */
    private static function minLabel(int $m): string
    {
        $h = intdiv($m, 60) % 24;
        return sprintf('%d:%02d %s', $h % 12 ?: 12, $m % 60, $h >= 12 ? 'PM' : 'AM');
    }

    private static function dmy(string $ymd): string
    {
        $t = strtotime($ymd . ' 12:00:00');
        return $t ? date('j M Y', $t) : $ymd;
    }

    private static function dmyLong(string $ymd, bool $weekday = false): string
    {
        $t = strtotime($ymd . ' 12:00:00');
        return $t ? date($weekday ? 'l, j F Y' : 'j F Y', $t) : $ymd;
    }

    private static function t12(string $hm): string
    {
        $m = self::mins($hm);
        return $m === null ? $hm : self::minLabel($m);
    }

    private static function ymd($v): string
    {
        return $v instanceof DateTimeInterface ? $v->format('Y-m-d') : substr((string)$v, 0, 10);
    }

    private static function hm($v): string
    {
        if ($v instanceof DateTimeInterface) { return $v->format('H:i'); }
        return preg_match('/^(\d{1,2}):(\d{2})/', (string)$v, $m) ? sprintf('%02d:%02d', (int)$m[1], (int)$m[2]) : (string)$v;
    }

    private static function mins(string $hm): ?int
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', $hm, $m) ? (int)$m[1] * 60 + (int)$m[2] : null;
    }

    private static function str($v): ?string
    {
        if ($v === null || $v === '') { return null; }
        return $v instanceof DateTimeInterface ? $v->format('Y-m-d H:i:s') : (string)$v;
    }

    /** Database timestamp (UTC, or ISO with Z) -> unix time. */
    private static function ts(?string $v): ?int
    {
        if ($v === null || $v === '') { return null; }
        $t = preg_match('/(Z|[+-]\d{2}:?\d{2})$/', $v) ? strtotime($v) : strtotime($v . ' UTC');
        return $t === false ? null : $t;
    }

    private static function filters(array $filters): array
    {
        $from = $filters['from'] ?? date('Y-m-01');
        $to   = $filters['to']   ?? date('Y-m-d');
        $venueId = isset($filters['venueId']) && $filters['venueId'] !== '' ? (int)$filters['venueId'] : null;
        $deptId  = isset($filters['departmentId']) && $filters['departmentId'] !== '' ? (int)$filters['departmentId'] : null;
        return [$from, $to, $venueId, $deptId];
    }
}
