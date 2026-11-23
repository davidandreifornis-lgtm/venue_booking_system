<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/SimplePdf.php';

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

    /**
     * Build a PDF report for the selected period.
     * Uses symmetrical tables, short section descriptions, and line/bar charts.
     * @return array{filename:string,bytes:string}
     */
    public static function exportPdf(array $filters = []): array
    {
        $o = self::overview($filters);
        $pdf = new SimplePdf();
        $logo = dirname(__DIR__, 2) . '/assets/logo-ameuropharma.jpg';
        if (!is_file($logo)) {
            $logo = dirname(__DIR__, 2) . '/assets/logo-ameuropharma.png';
        }
        // Upper-left small logo (~90pt wide ≈ 1.25 inch)
        $pdf->addJpeg($logo, 48, 841.89 - 36, 90);
        $pdf->blank(8);
        $pdf->title('Venue Booking Report');
        $pdf->subtitle('AM-EUROPHARMA Corporation  |  Period: ' . $o['from'] . ' to ' . $o['to']);
        $pdf->subtitle('Generated: ' . gmdate('Y-m-d H:i') . ' UTC');
        $pdf->blank(8);

        // ── Summary KPIs (table) ────────────────────────────────────
        $pdf->heading('1. Summary');
        $pdf->description('Key request and utilisation metrics for the selected period.');
        $summaryRows = [
            ['Total requests', (string)$o['totalRequests'], 'All booking requests submitted'],
            ['Approved / completed', $o['approvedCount'] . '  (' . $o['approvalRate'] . '%)', 'Successfully confirmed bookings'],
            ['Declined', (string)$o['declinedCount'], 'Rejected by manager or HR'],
            ['Cancelled', (string)$o['cancelledCount'], 'Withdrawn by requester'],
            ['Still open', (string)$o['openCount'], 'Awaiting validation or decision'],
            ['Booked hours', $o['bookedHours'] . ' h', 'Approved / completed only'],
        ];
        if ($o['avgAttendees'] !== null) {
            $summaryRows[] = ['Avg. attendees', (string)$o['avgAttendees'], 'On approved bookings'];
        }
        $pdf->table(
            ['Metric', 'Value', 'Notes'],
            $summaryRows,
            [2.2, 1.4, 3.0]
        );
        $pdf->blank(6);

        // ── Approval turnaround ─────────────────────────────────────
        $t = $o['turnaround'];
        $pdf->heading('2. Approval turnaround');
        $pdf->description('Average hours from request creation through manager validation to final decision.');
        if (($t['sampleSize'] ?? 0) > 0) {
            $pdf->table(
                ['Stage', 'Avg. hours', 'Sample'],
                [
                    ['Created → Manager', (string)($t['avgHoursToManager'] ?? '—'), (string)$t['sampleSize']],
                    ['Manager → Final', (string)($t['avgHoursToFinal'] ?? '—'), (string)$t['sampleSize']],
                    ['Created → Final (end-to-end)', (string)($t['avgHoursTotal'] ?? '—'), (string)$t['sampleSize']],
                ],
                [3.0, 1.5, 1.2]
            );
        } else {
            $pdf->line('Not enough decided bookings in this period to compute turnaround.');
        }
        $pdf->blank(6);

        // ── Top venues (table + bar chart) ──────────────────────────
        $pdf->heading('3. Top venues by booked time');
        $pdf->description('Venues ranked by total approved hours. Higher bars indicate heavier utilisation.');
        if (!$o['topVenues']) {
            $pdf->line('(no approved bookings in this period)');
        } else {
            $venueRows = [];
            $barItems = [];
            foreach ($o['topVenues'] as $i => $v) {
                $venueRows[] = [
                    (string)($i + 1),
                    $v['venueName'],
                    $v['totalHours'] . ' h',
                    (string)$v['bookingCount'],
                    (string)$v['avgAttendees'],
                ];
                $barItems[] = ['label' => $v['venueName'], 'value' => $v['totalHours']];
            }
            $pdf->table(
                ['#', 'Venue', 'Hours', 'Bookings', 'Avg att.'],
                $venueRows,
                [0.5, 2.8, 1.0, 1.0, 1.0]
            );
            $pdf->blank(4);
            $pdf->barChart($barItems, 14, 5);
        }
        $pdf->blank(4);

        // ── Top departments (table + bar chart) ─────────────────────
        $pdf->heading('4. Top departments by approved bookings');
        $pdf->description('Departments that generated the most confirmed venue usage in the period.');
        if (!$o['topDepartments']) {
            $pdf->line('(none)');
        } else {
            $deptRows = [];
            $deptBars = [];
            foreach ($o['topDepartments'] as $i => $d) {
                $deptRows[] = [
                    (string)($i + 1),
                    $d['departmentName'],
                    (string)$d['count'],
                ];
                $deptBars[] = ['label' => $d['departmentName'], 'value' => $d['count']];
            }
            $pdf->table(
                ['#', 'Department', 'Approved bookings'],
                $deptRows,
                [0.5, 3.5, 2.0]
            );
            $pdf->blank(4);
            $pdf->barChart($deptBars, 15, 5);
        }
        $pdf->blank(4);

        // ── Status breakdown (table + bars) ─────────────────────────
        $pdf->heading('5. Status breakdown');
        $pdf->description('Distribution of all requests by workflow status for the selected dates.');
        if (!$o['statusSummary']) {
            $pdf->line('(none)');
        } else {
            $statusRows = [];
            $statusBars = [];
            $totalStatus = array_sum(array_column($o['statusSummary'], 'count')) ?: 1;
            foreach ($o['statusSummary'] as $s) {
                $pct = round(100 * $s['count'] / $totalStatus, 1);
                $statusRows[] = [$s['status'], (string)$s['count'], $pct . '%'];
                $statusBars[] = ['label' => $s['status'], 'value' => $s['count']];
            }
            $pdf->table(
                ['Status', 'Count', 'Share'],
                $statusRows,
                [3.5, 1.2, 1.2]
            );
            $pdf->blank(3);
            $pdf->barChart($statusBars, 14, 8);
        }
        $pdf->blank(4);

        // ── Peak start hours (line chart + table) ───────────────────
        $pdf->heading('6. Peak start hours');
        $pdf->description('Number of bookings that started at each hour of the day. The line shows demand concentration.');
        $peaks = $o['peakHours'] ?? [];
        if (!$peaks) {
            $pdf->line('(none)');
        } else {
            // chronological for the line chart
            $chrono = $peaks;
            usort($chrono, static fn($a, $b) => $a['hour'] <=> $b['hour']);
            $linePts = array_map(static fn($p) => [
                'label' => $p['label'],
                'value' => $p['bookingCount'],
            ], $chrono);
            // Compact height so chart + table fit on one page when possible
            $pdf->lineChart($linePts, 'Bookings', 95);

            // ranked table (top 8)
            usort($peaks, static fn($a, $b) => $b['bookingCount'] <=> $a['bookingCount']);
            $peakRows = [];
            foreach (array_slice($peaks, 0, 8) as $p) {
                $peakRows[] = [$p['label'], (string)$p['bookingCount']];
            }
            $pdf->table(
                ['Start hour', 'Bookings'],
                $peakRows,
                [2.0, 2.0]
            );
        }

        $pdf->blank(10);
        $pdf->subtitle('Confidential — for internal use only.');

        $bytes = $pdf->output();
        $filename = 'venue-report-' . $o['from'] . '_to_' . $o['to'] . '.pdf';
        return ['filename' => $filename, 'bytes' => $bytes];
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
