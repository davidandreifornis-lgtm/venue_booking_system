<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/SimplePdf.php';
require_once __DIR__ . '/BookingChangeService.php';
require_once __DIR__ . '/BrandingService.php';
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
    // Full PDF report for Reviewing Officers and Administrators
    // =====================================================================================================

    private const GROUP_APPROVED = ['Approved', 'Rescheduled', 'Completed'];
    private const GROUP_DECLINED = ['Declined', 'Rejected by Manager'];
    private const GROUP_OPEN = ['Pending Manager Validation', 'Pending HR Decision', 'Manager Validated', 'Revision Requested', 'Reschedule Proposed'];

    /**
     * Build the PDF. Callers must already have checked the 'reports.view' permission.
     * @return array{filename:string,bytes:string}
     */
    public static function exportPdf(array $filters = [], ?array $user = null): array
    {
        $report = self::collect($filters, $user);
        $bytes = self::renderPdf($report);
        $m = $report['meta'];
        return ['filename' => 'venue-booking-report-' . $m['from'] . '_to_' . $m['to'] . '.pdf', 'bytes' => $bytes];
    }

    /** Reads everything the report needs from the database, then hands it to buildReport(). */
    public static function collect(array $filters = [], ?array $user = null): array
    {
        $pdo = Database::pdo();
        [$from, $to, $venueId, $deptId] = self::filters($filters);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$to) || $to < $from) {
            Response::error('Choose a valid period (From must not be after To).', 422);
        }

        $have = [];
        foreach ($pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'Bookings'")->fetchAll() as $c) {
            $have[$c['COLUMN_NAME']] = true;
        }
        $opt = static fn(string $col, string $alias = null) => isset($have[$col]) ? "b.{$col}" . ($alias ? " AS {$alias}" : '') : 'NULL AS ' . ($alias ?: $col);

        $sql = "SELECT b.BookingId, b.ReferenceCode, b.Purpose, b.EventType, b.Attendees, b.Status, b.BookingDate, b.StartTime, b.EndTime,
                       b.CreatedAt, b.ValidatedAt, b.DecidedAt, b.DeclineReason, b.CancelReason, b.ManagerNotes, b.HrNotes,
                       {$opt('EventTitle')}, {$opt('ReachedHrAt')}, {$opt('RevisionCount')}, {$opt('ReminderCount')}, {$opt('IsOverdue')},
                       {$opt('BypassReason')}, {$opt('StageEnteredAt')},
                       v.Name AS VenueName, d.Name AS DepartmentName, u.FullName AS RequesterName,
                       dc.FullName AS DecidedByName, vm.FullName AS ValidatedByName
                FROM dbo.Bookings b
                INNER JOIN dbo.Venues v ON v.VenueId = b.VenueId
                INNER JOIN dbo.Users u ON u.UserId = b.RequesterUserId
                LEFT JOIN dbo.Departments d ON d.DepartmentId = b.DepartmentId
                LEFT JOIN dbo.Users dc ON dc.UserId = b.DecidedByUserId
                LEFT JOIN dbo.Users vm ON vm.UserId = b.ValidatedByUserId
                WHERE b.BookingDate >= ? AND b.BookingDate <= ?";
        $bind = [$from, $to];
        if ($venueId) { $sql .= ' AND b.VenueId = ?'; $bind[] = $venueId; }
        if ($deptId) { $sql .= ' AND b.DepartmentId = ?'; $bind[] = $deptId; }
        $sql .= ' ORDER BY b.BookingDate, b.StartTime, b.BookingId';
        $st = $pdo->prepare($sql);
        $st->execute($bind);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            $rows[] = [
                'id' => (int)$r['BookingId'], 'ref' => $r['ReferenceCode'],
                'title' => trim((string)($r['EventTitle'] ?? '')) !== '' ? $r['EventTitle'] : $r['Purpose'],
                'purpose' => $r['Purpose'], 'eventType' => $r['EventType'], 'attendees' => (int)$r['Attendees'],
                'status' => $r['Status'], 'date' => self::ymd($r['BookingDate']),
                'start' => self::hm($r['StartTime']), 'end' => self::hm($r['EndTime']),
                'venue' => $r['VenueName'], 'dept' => $r['DepartmentName'] ?: 'Unassigned', 'requester' => $r['RequesterName'],
                'createdAt' => self::str($r['CreatedAt']), 'validatedAt' => self::str($r['ValidatedAt']),
                'reachedHrAt' => self::str($r['ReachedHrAt']), 'decidedAt' => self::str($r['DecidedAt']),
                'stageAt' => self::str($r['StageEnteredAt']),
                'decidedBy' => $r['DecidedByName'], 'validatedBy' => $r['ValidatedByName'],
                'declineReason' => $r['DeclineReason'], 'cancelReason' => $r['CancelReason'],
                'managerNotes' => $r['ManagerNotes'], 'hrNotes' => $r['HrNotes'],
                'revisionCount' => (int)($r['RevisionCount'] ?? 0), 'reminderCount' => (int)($r['ReminderCount'] ?? 0),
                'isOverdue' => !empty($r['IsOverdue']), 'bypass' => $r['BypassReason'],
            ];
        }
        $ids = array_column($rows, 'id');

        // Documented edits (migration 19) plus older overrides / revisions that only exist as history lines.
        $revisions = BookingChangeService::forBookings($ids);
        $flat = [];
        foreach ($revisions as $list) {
            foreach ($list as $rev) {
                $flat[] = $rev;
            }
        }
        $reviewers = [];
        $legacy = [];
        $escalations = 0;
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $h = $pdo->prepare(
                "SELECT h.BookingId, h.FromStatus, h.ToStatus, h.Reason, h.ChangedAt, h.ChangedByUserId, u.FullName
                 FROM dbo.BookingStatusHistory h LEFT JOIN dbo.Users u ON u.UserId = h.ChangedByUserId
                 WHERE h.BookingId IN ($ph) ORDER BY h.ChangedAt, h.HistoryId"
            );
            $h->execute($chunk);
            foreach ($h->fetchAll() as $x) {
                $reason = (string)($x['Reason'] ?? '');
                if ($x['ChangedByUserId'] === null && stripos($reason, 'escalat') !== false) {
                    $escalations++;
                }
                if (in_array($x['ToStatus'], ['Approved', 'Declined'], true) && in_array($x['FromStatus'], ['Pending HR Decision', 'Manager Validated'], true)) {
                    $reviewers[] = ['bookingId' => (int)$x['BookingId'], 'name' => $x['FullName'] ?: 'Unknown', 'result' => $x['ToStatus'], 'at' => self::str($x['ChangedAt'])];
                }
                $isOv = stripos($reason, 'EMERGENCY OVERRIDE') === 0;
                $isRv = stripos($reason, 'Revised and resubmitted') === 0;
                if ($isOv || $isRv) {
                    $legacy[] = [
                        'bookingId' => (int)$x['BookingId'], 'type' => $isOv ? 'Override' : 'Revision',
                        'action' => 'Recorded in history', 'changedBy' => $x['FullName'] ?: 'System', 'changedById' => $x['ChangedByUserId'] !== null ? (int)$x['ChangedByUserId'] : null,
                        'changedByRole' => null, 'reason' => $reason, 'statusBefore' => $x['FromStatus'], 'statusAfter' => $x['ToStatus'],
                        'changeCount' => 0, 'createdAt' => self::str($x['ChangedAt']), 'changes' => [], 'legacy' => true,
                    ];
                }
            }
        }

        $venueName = null;
        $deptName = null;
        if ($venueId) {
            $q = $pdo->prepare('SELECT Name FROM dbo.Venues WHERE VenueId = ?'); $q->execute([$venueId]); $venueName = $q->fetchColumn() ?: null;
        }
        if ($deptId) {
            $q = $pdo->prepare('SELECT Name FROM dbo.Departments WHERE DepartmentId = ?'); $q->execute([$deptId]); $deptName = $q->fetchColumn() ?: null;
        }
        $roleLabel = ['ReviewingOfficer' => 'Reviewing Officer', 'Administrator' => 'Administrator'][$user['role'] ?? ''] ?? ($user['role'] ?? '');
        $tz = (string)(date_default_timezone_get() ?: 'UTC');
        $meta = [
            'from' => $from, 'to' => $to, 'venue' => $venueName, 'department' => $deptName, 'tz' => $tz,
            'generatedAt' => time(), 'generatedBy' => $user['name'] ?? ($user['email'] ?? 'System'), 'role' => $roleLabel,
            'reportId' => 'VBR-' . date('Ymd-His'),
            'documented' => BookingChangeService::available($pdo),
            'org' => 'AM-EUROPHARMA Corporation',
        ];
        return self::buildReport($rows, $flat, $legacy, $reviewers, $escalations, $meta);
    }

    /**
     * Pure aggregation (no database): turns booking rows into everything the PDF shows.
     * @param array $rows       bookings (see collect())
     * @param array $revisions  documented edits (BookingChangeService shape)
     * @param array $legacy     overrides / revisions known only from status history
     * @param array $decisions  [['bookingId','name','result','at'], ...] reviewer decisions
     */
    public static function buildReport(array $rows, array $revisions, array $legacy, array $decisions, int $escalations, array $meta): array
    {
        $now = $meta['generatedAt'] ?? time();
        $byId = [];
        foreach ($rows as $r) {
            $byId[$r['id']] = $r;
        }
        $total = count($rows);
        $n = ['approved' => 0, 'declined' => 0, 'cancelled' => 0, 'open' => 0, 'other' => 0];
        $statusCount = [];
        $venues = [];
        $depts = [];
        $types = [];
        $hours = array_fill(0, 24, 0);
        $weekdays = array_fill(0, 7, 0);
        $bookedMin = 0;
        $attSum = 0;
        $attN = 0;
        $toMgr = [];
        $atRev = [];
        $endToEnd = [];
        $closed = [];
        $waiting = [];
        $sla = ['overdue' => 0, 'reminders' => 0, 'managerSkipped' => 0, 'revisionRequested' => 0, 'escalations' => $escalations];

        foreach ($rows as $r) {
            $s = $r['status'];
            $statusCount[$s] = ($statusCount[$s] ?? 0) + 1;
            $mins = max(0, (self::mins($r['end']) ?? 0) - (self::mins($r['start']) ?? 0));
            $isOk = in_array($s, self::GROUP_APPROVED, true);
            $v = $r['venue'];
            $venues[$v] ??= ['name' => $v, 'bookings' => 0, 'minutes' => 0, 'att' => 0, 'requests' => 0];
            $venues[$v]['requests']++;
            $d = $r['dept'];
            $depts[$d] ??= ['name' => $d, 'requests' => 0, 'approved' => 0, 'declined' => 0, 'hours' => 0];
            $depts[$d]['requests']++;
            if ($isOk) {
                $n['approved']++;
                $bookedMin += $mins;
                $attSum += $r['attendees']; $attN++;
                $venues[$v]['bookings']++; $venues[$v]['minutes'] += $mins; $venues[$v]['att'] += $r['attendees'];
                $depts[$d]['approved']++; $depts[$d]['hours'] += $mins / 60;
                $h = (int)substr($r['start'], 0, 2);
                $hours[$h]++;
                $weekdays[(int)date('N', strtotime($r['date'] . ' 12:00:00')) - 1]++;
                $t = $r['eventType'] ?: 'Not specified';
                $types[$t] = ($types[$t] ?? 0) + 1;
            } elseif (in_array($s, self::GROUP_DECLINED, true)) {
                $n['declined']++; $depts[$d]['declined']++;
            } elseif ($s === 'Cancelled') {
                $n['cancelled']++;
            } elseif (in_array($s, self::GROUP_OPEN, true)) {
                $n['open']++;
            } else {
                $n['other']++;
            }
            if (in_array($s, array_merge(self::GROUP_DECLINED, ['Cancelled', 'Expired', 'No-Show']), true)) {
                $closed[] = $r;
            }
            if (in_array($s, self::GROUP_OPEN, true)) {
                $since = self::ts($r['stageAt'] ?: ($r['reachedHrAt'] ?: ($r['validatedAt'] ?: $r['createdAt'])));
                $r['waitHours'] = $since ? max(0, ($now - $since) / 3600) : null;
                $waiting[] = $r;
            }
            // turnaround (decided requests)
            $c = self::ts($r['createdAt']); $va = self::ts($r['validatedAt']); $de = self::ts($r['decidedAt']);
            if ($de && $c && in_array($s, array_merge(self::GROUP_APPROVED, ['Declined']), true)) {
                $endToEnd[] = ($de - $c) / 3600;
                if ($va) { $toMgr[] = ($va - $c) / 3600; }
                $hr = self::ts($r['reachedHrAt'] ?: ($r['validatedAt'] ?: $r['createdAt']));
                if ($hr) { $atRev[] = max(0, ($de - $hr) / 3600); }
            }
            if ($r['isOverdue']) { $sla['overdue']++; }
            $sla['reminders'] += $r['reminderCount'];
            if ($r['bypass'] && stripos((string)$r['bypass'], 'No active department manager') === 0) { $sla['managerSkipped']++; }
            if ($r['revisionCount'] > 0) { $sla['revisionRequested']++; }
        }

        $vList = array_values($venues);
        usort($vList, static fn($a, $b) => $b['minutes'] <=> $a['minutes'] ?: $b['requests'] <=> $a['requests']);
        foreach ($vList as &$v) {
            $v['hours'] = round($v['minutes'] / 60, 1);
            $v['share'] = $bookedMin ? round(100 * $v['minutes'] / $bookedMin, 1) : 0;
            $v['avgAtt'] = $v['bookings'] ? round($v['att'] / $v['bookings'], 1) : 0;
        }
        unset($v);
        $dList = array_values($depts);
        usort($dList, static fn($a, $b) => $b['requests'] <=> $a['requests']);
        foreach ($dList as &$d) {
            $dec = $d['approved'] + $d['declined'];
            $d['rate'] = $dec ? round(100 * $d['approved'] / $dec, 1) : null;
            $d['hours'] = round($d['hours'], 1);
        }
        unset($d);
        arsort($types);
        $peak = [];
        foreach ($hours as $h => $c) {
            if ($h >= 6 && $h <= 20 || $c > 0) { $peak[] = ['hour' => $h, 'label' => sprintf('%02d', $h), 'value' => $c]; }
        }
        $dayNames = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        $wd = [];
        foreach ($weekdays as $i => $c) { $wd[] = ['name' => $dayNames[$i], 'count' => $c]; }

        // reviewer workload
        $rv = [];
        foreach ($decisions as $x) {
            $b = $byId[$x['bookingId']] ?? null;
            $k = $x['name'];
            $rv[$k] ??= ['name' => $k, 'approved' => 0, 'declined' => 0, 'hours' => []];
            $x['result'] === 'Approved' ? $rv[$k]['approved']++ : $rv[$k]['declined']++;
            if ($b) {
                $from = self::ts($b['reachedHrAt'] ?: ($b['validatedAt'] ?: $b['createdAt'])); $at = self::ts($x['at']);
                if ($from && $at) { $rv[$k]['hours'][] = max(0, ($at - $from) / 3600); }
            }
        }
        $rvList = array_values($rv);
        foreach ($rvList as &$x) {
            $x['total'] = $x['approved'] + $x['declined'];
            $x['avgHours'] = $x['hours'] ? round(array_sum($x['hours']) / count($x['hours']), 1) : null;
        }
        unset($x);
        usort($rvList, static fn($a, $b) => $b['total'] <=> $a['total']);

        // edits: documented ones first, then older ones that only live in the history text
        $edits = [];
        $docKey = [];
        foreach ($revisions as $rev) {
            $docKey[$rev['bookingId']][] = [self::ts($rev['createdAt']), $rev['changedById'] ?? null];
            $edits[] = $rev;
        }
        foreach ($legacy as $lg) {
            $dup = false;
            foreach ($docKey[$lg['bookingId']] ?? [] as [$t, $uid]) {
                if ($t && abs($t - (self::ts($lg['createdAt']) ?? 0)) <= 15 && $uid === $lg['changedById']) { $dup = true; break; }
            }
            if (!$dup) { $edits[] = $lg; }
        }
        usort($edits, static fn($a, $b) => strcmp((string)$a['createdAt'], (string)$b['createdAt']));
        $edits = array_values(array_filter($edits, static fn($e) => isset($byId[$e['bookingId']])));
        $ovr = array_values(array_filter($edits, static fn($e) => $e['type'] === 'Override'));
        $rev = array_values(array_filter($edits, static fn($e) => $e['type'] === 'Revision'));
        $ovCancelled = count(array_filter($ovr, static fn($e) => ($e['action'] ?? '') === 'Cancelled' || stripos((string)($e['reason'] ?? ''), 'cancelled') !== false && !empty($e['legacy'])));

        usort($waiting, static fn($a, $b) => ($b['waitHours'] ?? 0) <=> ($a['waitHours'] ?? 0));
        $waitOver48 = count(array_filter($waiting, static fn($w) => ($w['waitHours'] ?? 0) >= 48));
        $declNoReason = count(array_filter($closed, static fn($c) => in_array($c['status'], self::GROUP_DECLINED, true) && trim((string)($c['declineReason'] ?: $c['managerNotes'] ?: $c['hrNotes'])) === ''));

        $avg = static fn(array $a) => $a ? round(array_sum($a) / count($a), 1) : null;
        $median = static function (array $a) {
            if (!$a) { return null; }
            sort($a); $m = intdiv(count($a), 2);
            return round(count($a) % 2 ? $a[$m] : ($a[$m - 1] + $a[$m]) / 2, 1);
        };
        $decided = $n['approved'] + $n['declined'];
        $rate = $decided ? round(100 * $n['approved'] / $decided, 1) : null;

        $report = [
            'meta' => $meta,
            'kpi' => [
                'total' => $total, 'approved' => $n['approved'], 'declined' => $n['declined'], 'cancelled' => $n['cancelled'],
                'open' => $n['open'], 'other' => $n['other'], 'approvalRate' => $rate,
                'bookedHours' => round($bookedMin / 60, 1), 'avgAttendees' => $attN ? round($attSum / $attN, 1) : null,
                'overrides' => count($ovr), 'revisions' => count($rev),
            ],
            'statusRows' => self::sortDesc($statusCount),
            'outcomes' => [
                ['label' => 'Approved / completed', 'value' => $n['approved'], 'color' => SimplePdf::GREEN],
                ['label' => 'Declined / rejected', 'value' => $n['declined'], 'color' => SimplePdf::RED],
                ['label' => 'Cancelled', 'value' => $n['cancelled'], 'color' => [100, 116, 139]],
                ['label' => 'Still open (pending)', 'value' => $n['open'], 'color' => SimplePdf::AMBER],
                ['label' => 'Expired / no-show', 'value' => $n['other'], 'color' => [148, 163, 184]],
            ],
            'turnaround' => [
                'sample' => count($endToEnd), 'toManager' => $avg($toMgr), 'atReviewer' => $avg($atRev), 'endToEnd' => $avg($endToEnd),
                'median' => $median($endToEnd), 'over48' => count(array_filter($endToEnd, static fn($h) => $h > 48)),
            ],
            'sla' => $sla,
            'reviewers' => $rvList,
            'venues' => $vList, 'departments' => $dList,
            'eventTypes' => array_map(static fn($k, $v) => ['name' => $k, 'count' => $v], array_keys($types), array_values($types)),
            'peakHours' => $peak, 'weekdays' => $wd,
            'waiting' => $waiting, 'waitOver48' => $waitOver48,
            'edits' => $edits, 'overrides' => $ovr, 'revisionsList' => $rev, 'overridesCancelled' => $ovCancelled,
            'closed' => $closed, 'declinedNoReason' => $declNoReason,
            'register' => $rows,
            'byId' => $byId,
        ];
        $report['highlights'] = self::highlights($report);
        return $report;
    }

    /** Plain-language findings, most important first. @return list<array{tone:string,text:string}> */
    private static function highlights(array $r): array
    {
        $k = $r['kpi'];
        $m = $r['meta'];
        $out = [];
        if ($k['total'] === 0) {
            return [['tone' => 'info', 'text' => 'No bookings have an event date between ' . self::dmy($m['from']) . ' and ' . self::dmy($m['to']) . '.']];
        }
        $out[] = ['tone' => 'info', 'text' => sprintf(
            '%d booking request%s for events in this period: %d approved or completed%s, %d declined or rejected, %d cancelled and %d still open.',
            $k['total'], $k['total'] === 1 ? '' : 's', $k['approved'], $k['approvalRate'] !== null ? " (approval rate {$k['approvalRate']}% of decided requests)" : '', $k['declined'], $k['cancelled'], $k['open']
        )];
        if ($r['venues'] && $r['venues'][0]['hours'] > 0) {
            $v = $r['venues'][0];
            $out[] = ['tone' => 'info', 'text' => "Busiest venue: {$v['name']} with {$v['hours']} booked hours over {$v['bookings']} booking" . ($v['bookings'] === 1 ? '' : 's') . " ({$v['share']}% of all booked hours). Total booked time: {$k['bookedHours']} hours."];
        }
        $peak = null;
        foreach ($r['peakHours'] as $p) { if (!$peak || $p['value'] > $peak['value']) { $peak = $p; } }
        $day = null;
        foreach ($r['weekdays'] as $w) { if (!$day || $w['count'] > $day['count']) { $day = $w; } }
        if ($peak && $peak['value'] > 0) {
            $out[] = ['tone' => 'info', 'text' => "Demand is highest for events starting at {$peak['label']}:00 ({$peak['value']} bookings)" . ($day && $day['count'] > 0 ? ", and {$day['name']} is the busiest day of the week ({$day['count']} bookings)." : '.')];
        }
        $t = $r['turnaround'];
        if ($t['sample'] > 0) {
            $tone = ($t['endToEnd'] ?? 0) > 48 ? 'warn' : 'good';
            $out[] = ['tone' => $tone, 'text' => "Requests were decided in {$t['endToEnd']} hours on average from submission (median {$t['median']} h); {$t['over48']} of {$t['sample']} took longer than 48 hours."];
        }
        if ($r['waiting']) {
            $o = $r['waiting'][0];
            $days = isset($o['waitHours']) ? floor($o['waitHours'] / 24) : 0;
            $out[] = ['tone' => $r['waitOver48'] ? 'warn' : 'info', 'text' => count($r['waiting']) . ' request' . (count($r['waiting']) === 1 ? ' is' : 's are') . ' still waiting' . ($r['waitOver48'] ? ", {$r['waitOver48']} of them for more than 2 days" : '') . ". Longest wait: {$o['ref']} ({$days} day" . ($days === 1 ? '' : 's') . ') - see section 5.'];
        }
        if ($k['overrides'] > 0) {
            $out[] = ['tone' => 'warn', 'text' => "{$k['overrides']} emergency override" . ($k['overrides'] === 1 ? ' was' : 's were') . ' applied to already-approved bookings' . ($r['overridesCancelled'] ? " ({$r['overridesCancelled']} cancelled, the rest moved or edited)" : '') . '. Each one is documented with its reason in section 6.'];
        }
        if ($k['revisions'] > 0) {
            $out[] = ['tone' => 'info', 'text' => "{$k['revisions']} request" . ($k['revisions'] === 1 ? ' was' : 's were') . ' edited and resubmitted by the requester after a revision request; the field-by-field changes are in section 6.'];
        }
        if ($r['declinedNoReason'] > 0) {
            $out[] = ['tone' => 'warn', 'text' => "{$r['declinedNoReason']} declined or rejected request" . ($r['declinedNoReason'] === 1 ? ' has' : 's have') . ' no written reason on record.'];
        } elseif ($k['declined'] > 0) {
            $out[] = ['tone' => 'good', 'text' => 'Every declined or rejected request has a written reason on record (section 7).'];
        }
        if ($r['sla']['managerSkipped'] > 0) {
            $out[] = ['tone' => 'info', 'text' => "{$r['sla']['managerSkipped']} request" . ($r['sla']['managerSkipped'] === 1 ? '' : 's') . ' skipped manager validation because the department had no active manager.'];
        }
        if (!$m['documented']) {
            $out[] = ['tone' => 'warn', 'text' => 'Field-level change records are not available yet: run database/19_booking_revisions.sql so future edits are documented in detail.'];
        }
        return $out;
    }

    // ------------------------------------------------------------------ PDF layout

    /**
     * One-page report. The layout is tried at full detail first and trimmed step by step (fewer bullets, fewer table
     * rows, no chart notes) until everything fits on a single A4 page.
     */
    public static function renderPdf(array $r): string
    {
        $pdf = null;
        $logo = BrandingService::logoBytes();   // read once, not once per layout attempt
        for ($level = 0; $level < count(self::LEVELS); $level++) {
            $pdf = self::layoutOnePage($r, $level, $logo);
            if ($pdf->pageCount() <= 1) {
                break;
            }
        }
        return $pdf->output(true);   // safety net: never more than one page
    }

    /** Detail per level: [bullets, edit rows, venue rows, department rows]. Chart explanations are always kept. */
    private const LEVELS = [[6, 4, 5, 4], [5, 4, 5, 4], [5, 3, 4, 3], [4, 3, 3, 3], [4, 2, 3, 2], [3, 1, 3, 2]];

    private static function layoutOnePage(array $r, int $level, string $logo): SimplePdf
    {
        [$maxBullets, $maxEdits, $maxVenues, $maxDepts] = self::LEVELS[$level];
        $pdf = new SimplePdf();
        $m = $r['meta'];
        $k = $r['kpi'];
        $pdf->setOrganization((string)($m['org'] ?? ''));
        $pdf->setLogoBytes($logo);
        $period = self::dmy($m['from']) . ' - ' . self::dmy($m['to']);
        $pdf->setFooter(($m['org'] ?? '') . '  -  Confidential, for Reviewing Officers and Administrators only  -  ' . $m['reportId']);

        $scope = ($m['venue'] ?: 'All venues') . ', ' . ($m['department'] ?: 'all departments');
        $pdf->cover('Venue Booking Report', 'Reviewing Officer & Administrator summary', [
            ['Period', $period], ['Scope', $scope],
            ['Prepared for', $m['generatedBy'] . ' (' . $m['role'] . ')'], ['Generated', date('j M Y, g:i A', $m['generatedAt']) . ' (' . $m['tz'] . ')'],
        ]);

        // ---- key figures
        $pdf->kpiCards([
            ['label' => 'Requests', 'value' => $k['total'], 'tone' => 'info'],
            ['label' => 'Approved', 'value' => $k['approved'], 'sub' => $k['approvalRate'] !== null ? $k['approvalRate'] . '% rate' : '', 'tone' => 'good'],
            ['label' => 'Declined', 'value' => $k['declined'], 'tone' => 'bad'],
            ['label' => 'Cancelled', 'value' => $k['cancelled'], 'tone' => 'gray'],
            ['label' => 'Still open', 'value' => $k['open'], 'sub' => $r['waitOver48'] ? $r['waitOver48'] . ' over 48 h' : '', 'tone' => $r['waitOver48'] ? 'warn' : 'gray'],
            ['label' => 'Hours booked', 'value' => $k['bookedHours'], 'tone' => 'info'],
        ], 6);

        // ---- highlights
        $pdf->callout('Highlights', array_slice($r['highlights'], 0, $maxBullets), 'info');

        // ---- two small charts side by side, each with a short explanation
        $bars = array_values(array_filter($r['outcomes'], static fn($o) => $o['value'] > 0 || in_array($o['label'], ['Approved / completed', 'Declined / rejected'], true)));
        $pts = array_map(static fn($p) => ['label' => $p['label'], 'value' => $p['value']], $r['peakHours']);
        $pdf->columns([
            function (SimplePdf $p) use ($r, $bars): void {
                $p->sectionTitle('Request outcomes');
                $p->barChart($bars, ['labelWidth' => 92, 'rowHeight' => 16, 'keep' => 0]);
                $p->note('How to read this', 'A longer bar means more requests. ' . self::outcomeFinding($r), 'gray');
            },
            function (SimplePdf $p) use ($r, $pts): void {
                $p->sectionTitle('When demand peaks (start hour)');
                $p->lineChart($pts, '', 86, 0);
                $p->note('How to read this', 'The red dot is the busiest hour. ' . self::demandFinding($r), 'gray');
            },
        ]);

        // ---- venues and departments side by side
        $pdf->columns([
            function (SimplePdf $p) use ($r, $maxVenues): void {
                $p->sectionTitle('Venue usage');
                $rows = [];
                foreach (array_slice($r['venues'], 0, $maxVenues) as $v) {
                    $rows[] = [$v['name'], (string)$v['requests'], (string)$v['hours'], $v['share'] . '%'];
                }
                $p->table(['Venue', 'Req.', 'Hours', 'Share'], $rows, [3.2, 0.9, 1, 1], ['align' => ['L', 'R', 'R', 'R'], 'size' => 7.8, 'maxLines' => 1, 'pad' => 3]);
            },
            function (SimplePdf $p) use ($r, $maxDepts): void {
                $p->sectionTitle('Departments');
                $rows = [];
                foreach (array_slice($r['departments'], 0, $maxDepts) as $d) {
                    $rows[] = [$d['name'], (string)$d['requests'], (string)$d['approved'], $d['rate'] !== null ? $d['rate'] . '%' : '-'];
                }
                $p->table(['Department', 'Req.', 'Appr.', 'Rate'], $rows, [3.2, 0.9, 0.9, 1], ['align' => ['L', 'R', 'R', 'R'], 'size' => 7.8, 'maxLines' => 1, 'pad' => 3]);
            },
        ]);

        // ---- overrides and revisions (latest first), with the reason
        $edits = array_reverse($r['edits']);
        $pdf->sectionTitle('Overrides and revisions' . ($edits ? ' (' . count($edits) . ')' : ''));
        if (!$edits) {
            $pdf->paragraph('None in this period.', ['font' => 'italic', 'color' => SimplePdf::MUTED, 'size' => 8.6, 'gap' => 2]);
        } else {
            $rows = [];
            foreach (array_slice($edits, 0, $maxEdits) as $e) {
                $b = $r['byId'][$e['bookingId']] ?? null;
                $what = !empty($e['changes']) ? BookingChangeService::summarize($e['changes'], 160)
                    : (($e['action'] ?? '') === 'Cancelled' ? 'Booking cancelled' : (!empty($e['legacy']) ? 'See booking history' : 'Resubmitted, nothing changed'));
                $when = self::ts($e['createdAt']);
                $rows[] = [$when ? date('j M', $when) : '-', $e['type'] === 'Override' ? 'Override' : 'Revision', $b['ref'] ?? '-', $e['changedBy'], $what, (string)($e['reason'] ?? '')];
            }
            $pdf->table(['Date', 'Type', 'Booking', 'By', 'What changed', 'Reason'], $rows, [0.8, 1, 1.5, 1.4, 3.6, 2.6], ['size' => 7.4, 'maxLines' => 2, 'pad' => 3]);
            if (count($edits) > $maxEdits) {
                $pdf->paragraph('+ ' . (count($edits) - $maxEdits) . ' more. Each booking page lists its full change record.', ['size' => 7.6, 'color' => SimplePdf::MUTED, 'font' => 'italic', 'gap' => 0]);
            }
        }
        return $pdf;
    }

    // ------------------------------------------------------------------ findings and small helpers

    private static function outcomeFinding(array $r): string
    {
        $k = $r['kpi'];
        if (!$k['total']) { return 'There were no requests in this period.'; }
        $top = $r['outcomes'][0];
        foreach ($r['outcomes'] as $o) { if ($o['value'] > $top['value']) { $top = $o; } }
        $s = "{$top['label']} is the largest group with {$top['value']} of {$k['total']} requests.";
        if ($k['open'] > 0) { $s .= " {$k['open']} request" . ($k['open'] === 1 ? ' has' : 's have') . ' not been decided yet.'; }
        return $s;
    }

    private static function venueFinding(array $r): string
    {
        $v = array_values(array_filter($r['venues'], static fn($x) => $x['hours'] > 0));
        if (!$v) { return 'No venue has booked time in this period.'; }
        $s = "{$v[0]['name']} leads with {$v[0]['hours']} hours ({$v[0]['share']}% of all booked time).";
        if (count($v) > 1) {
            $l = $v[count($v) - 1];
            $s .= " The least used venue with bookings is {$l['name']} at {$l['hours']} hours.";
        }
        return $s;
    }

    private static function demandFinding(array $r): string
    {
        $peak = null;
        foreach ($r['peakHours'] as $p) { if (!$peak || $p['value'] > $peak['value']) { $peak = $p; } }
        if (!$peak || !$peak['value']) { return 'There are no approved bookings to show a pattern for.'; }
        $day = null;
        foreach ($r['weekdays'] as $w) { if (!$day || $w['count'] > $day['count']) { $day = $w; } }
        return "Most bookings start at {$peak['label']}:00 ({$peak['value']}). {$day['name']} has the most bookings ({$day['count']}).";
    }

    private static function pill(string $status): array
    {
        $map = [
            'Approved' => [[220, 252, 231], [22, 101, 52]], 'Rescheduled' => [[219, 234, 254], [30, 64, 175]], 'Completed' => [[241, 245, 249], [71, 85, 105]],
            'Declined' => [[254, 226, 226], [153, 27, 27]], 'Rejected by Manager' => [[254, 226, 226], [153, 27, 27]], 'Cancelled' => [[241, 245, 249], [71, 85, 105]],
        ];
        $short = [
            'Pending HR Decision' => 'Pending review', 'Manager Validated' => 'Pending review', 'Pending Manager Validation' => 'Pending manager',
            'Rejected by Manager' => 'Rejected', 'Revision Requested' => 'Revision', 'Reschedule Proposed' => 'New time offered',
        ];
        return ['t' => $short[$status] ?? $status, 'pill' => $map[$status] ?? [[254, 243, 199], [146, 64, 14]]];
    }

    private static function stageLabel(string $status): string
    {
        return [
            'Pending Manager Validation' => 'Manager validation', 'Pending HR Decision' => 'Reviewing Officer', 'Manager Validated' => 'Reviewing Officer',
            'Revision Requested' => 'Requester (revision)', 'Reschedule Proposed' => 'Requester (new schedule)',
        ][$status] ?? $status;
    }

    private static function roleLabel(string $role): string
    {
        return ['ReviewingOfficer' => 'Reviewing Officer', 'Administrator' => 'Administrator', 'Employee' => 'Employee', 'Manager' => 'Manager'][$role] ?? $role;
    }

    private static function waitLabel(?float $h): string
    {
        if ($h === null) { return '-'; }
        if ($h < 1) { return 'Under 1 hour'; }
        if ($h < 48) { return floor($h) . ' h'; }
        return floor($h / 24) . ' days';
    }

    private static function hrs($v): string
    {
        return $v === null ? '-' : (string)$v;
    }

    /** @param array<string,int> $counts @return list<array{0:string,1:int}> */
    private static function sortDesc(array $counts): array
    {
        arsort($counts);
        $o = [];
        foreach ($counts as $k => $v) { $o[] = [(string)$k, $v]; }
        return $o;
    }

    private static function dmy(string $ymd): string
    {
        $t = strtotime($ymd . ' 12:00:00');
        return $t ? date('j M Y', $t) : $ymd;
    }

    private static function t12(string $hm): string
    {
        $t = strtotime('2000-01-01 ' . $hm);
        return $t ? ltrim(date('g:i A', $t), '0') : $hm;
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
