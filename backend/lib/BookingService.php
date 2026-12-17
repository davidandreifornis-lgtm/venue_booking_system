<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Settings.php';
require_once __DIR__ . '/ActivityLog.php';
require_once __DIR__ . '/NotificationService.php';
require_once __DIR__ . '/RequirementOptions.php';
require_once __DIR__ . '/VenueScheduleService.php';
require_once __DIR__ . '/BookingWorkflow.php';
require_once __DIR__ . '/Permissions.php';
require_once __DIR__ . '/BookingChangeService.php';

class BookingService
{
    public const STATUS_PENDING_MANAGER = 'Pending Manager Validation';
    public const STATUS_MANAGER_VALIDATED = 'Manager Validated';
    public const STATUS_PENDING_HR = 'Pending HR Decision';
    public const STATUS_APPROVED = 'Approved';
    public const STATUS_DECLINED = 'Declined';
    public const STATUS_RESCHEDULED = 'Rescheduled';
    public const STATUS_CANCELLED = 'Cancelled';
    public const STATUS_COMPLETED = 'Completed';
    public const STATUS_REVISION = 'Revision Requested';
    public const STATUS_REJECTED_MANAGER = 'Rejected by Manager';
    public const STATUS_PROPOSED = 'Reschedule Proposed';
    public const STATUS_NO_SHOW = 'No-Show';
    public const STATUS_EXPIRED = 'Expired';

    /** How many days (from the original date) the auto-reschedule looks ahead for a free slot. */
    private const AUTO_SEARCH_DAYS = 7;

    /** Statuses that block venue time (overlap). */
    public static function blockingStatuses(bool $includePending = false): array
    {
        $s = [self::STATUS_APPROVED, self::STATUS_RESCHEDULED, self::STATUS_PROPOSED];
        if ($includePending) {
            $s[] = self::STATUS_PENDING_MANAGER;
            $s[] = self::STATUS_MANAGER_VALIDATED;
            $s[] = self::STATUS_PENDING_HR;
        }
        return $s;
    }


    /**
     * Can this Manager act on the given booking's department?
     * True when:
     *  - the booking is assigned to them as DepartmentManagerId, or
     *  - the booking's department is one they manage, or
     *  - the booking's department matches their primary departmentId.
     */
    public static function managerCanAccessBooking(array $user, array $booking): bool
    {
        if (($user['role'] ?? '') !== 'Manager') {
            return false;
        }
        $uid = (int)($user['id'] ?? 0);
        $bDept = isset($booking['departmentId']) ? (int)$booking['departmentId'] : 0;
        $bMgr  = isset($booking['departmentManagerId']) ? (int)$booking['departmentManagerId'] : 0;

        // Explicitly assigned as the booking's department manager
        if ($bMgr > 0 && $bMgr === $uid) {
            return true;
        }

        // Manages this department (from Auth::enrichUser)
        $managed = $user['managedDepartmentIds'] ?? [];
        if ($bDept > 0 && in_array($bDept, array_map('intval', $managed), true)) {
            return true;
        }

        // Fallback: primary department match (legacy single-dept managers)
        $userDept = isset($user['departmentId']) ? (int)$user['departmentId'] : 0;
        if ($bDept > 0 && $userDept > 0 && $bDept === $userDept) {
            return true;
        }

        return false;
    }


    public static function mapRow(array $r): array
    {
        return [
            'id' => (int)$r['BookingId'],
            'ref' => $r['ReferenceCode'],
            'venueId' => (int)$r['VenueId'],
            'venueName' => $r['VenueName'] ?? null,
            'venue' => $r['VenueName'] ?? null,
            'requesterId' => (int)$r['RequesterUserId'],
            'requesterName' => $r['RequesterName'] ?? null,
            'requester' => $r['RequesterName'] ?? null,
            'departmentId' => $r['DepartmentId'] !== null ? (int)$r['DepartmentId'] : null,
            'department' => $r['DepartmentName'] ?? null,
            'departmentManagerId' => $r['DepartmentManagerId'] !== null ? (int)$r['DepartmentManagerId'] : null,
            'departmentManager' => $r['ManagerName'] ?? null,
            'managerName' => $r['ManagerName'] ?? null,
            'date' => self::fmtDate($r['BookingDate']),
            'startTime' => self::fmtTime($r['StartTime']),
            'endTime' => self::fmtTime($r['EndTime']),
            'purpose' => $r['Purpose'],
            'title' => (isset($r['EventTitle']) && trim((string)$r['EventTitle']) !== '') ? $r['EventTitle'] : null,
            'eventType' => $r['EventType'],
            'attendees' => (int)$r['Attendees'],
            'additionalRequirements' => $r['AdditionalRequirements'],
            'status' => $r['Status'],
            'phase' => self::phaseOf($r),
            'managerNotes' => $r['ManagerNotes'],
            'revisionCount' => isset($r['RevisionCount']) ? (int)$r['RevisionCount'] : null,
            'reachedHrAt' => self::fmtStamp($r['ReachedHrAt'] ?? null),
            'bypassReason' => $r['BypassReason'] ?? null,
            'hrNotes' => $r['HrNotes'],
            'cancelReason' => $r['CancelReason'],
            'declineReason' => $r['DeclineReason'],
            'createdAt' => self::fmtStamp($r['CreatedAt'] ?? null),   // UTC, ISO-8601 with Z
            'updatedAt' => self::fmtStamp($r['UpdatedAt'] ?? null),
            'proposedVenueId' => isset($r['ProposedVenueId']) ? (int)$r['ProposedVenueId'] : null,
            'proposedDate' => !empty($r['ProposedDate']) ? self::fmtDate($r['ProposedDate']) : null,
            'proposedStartTime' => !empty($r['ProposedStartTime']) ? self::fmtTime($r['ProposedStartTime']) : null,
            'proposedEndTime' => !empty($r['ProposedEndTime']) ? self::fmtTime($r['ProposedEndTime']) : null,
            'proposalNotes' => $r['ProposalNotes'] ?? null,
            'validatedAt' => self::fmtStamp($r['ValidatedAt'] ?? null),
            'validatedBy' => $r['ValidatedByName'] ?? null,
            'decidedBy' => $r['DecidedByName'] ?? null,
            'decidedAt' => self::fmtStamp($r['DecidedAt'] ?? null),
            'managerValidatedAt' => self::fmtStamp($r['ValidatedAt'] ?? null),
            // When it entered HR's queue: manager validation time, or creation time for requests that skip the manager step.
            'hrQueuedAt' => self::fmtStamp(($r['ReachedHrAt'] ?? null) ?: (($r['ValidatedAt'] ?? null) ?: ($r['CreatedAt'] ?? null))),
            'stageEnteredAt' => self::fmtStamp($r['StageEnteredAt'] ?? null),
            'managerViewedAt' => self::fmtStamp($r['ManagerViewedAt'] ?? null),
            'hrViewedAt' => self::fmtStamp($r['HrViewedAt'] ?? null),
            'lastReminderAt' => self::fmtStamp($r['LastReminderAt'] ?? null),
            'reminderCount' => isset($r['ReminderCount']) ? (int)$r['ReminderCount'] : 0,
            'isOverdue' => !empty($r['IsOverdue']),
            'waitingDays' => self::waitingDays($r),
        ];
    }

    /** Whole days the request has been in its current waiting stage (UTC). */
    private static function waitingDays(array $r): ?int
    {
        $status = $r['Status'] ?? '';
        if (!in_array($status, BookingWorkflow::waitingStatuses(), true)) {
            return null;
        }
        $entered = $r['StageEnteredAt'] ?? $r['ReachedHrAt'] ?? $r['ValidatedAt'] ?? $r['CreatedAt'] ?? null;
        if ($entered === null || $entered === '') {
            return null;
        }
        try {
            $t = $entered instanceof DateTimeInterface
                ? $entered->getTimestamp()
                : strtotime((string)$entered);
            if ($t === false) {
                return null;
            }
            return (int) max(0, floor((time() - $t) / 86400));
        } catch (Throwable $e) {
            return null;
        }
    }

    /** 'live' while an approved meeting is happening, 'done' once it has ended, else null. */
    private static function phaseOf(array $r): ?string
    {
        if ($r['Status'] === self::STATUS_COMPLETED) {
            return 'done';
        }
        if ($r['Status'] !== self::STATUS_APPROVED && $r['Status'] !== self::STATUS_RESCHEDULED) {
            return null;
        }
        $d = self::fmtDate($r['BookingDate']);
        $now = time();
        $start = strtotime($d . ' ' . self::fmtTime($r['StartTime']));
        $end = strtotime($d . ' ' . self::fmtTime($r['EndTime']));
        if ($now >= $end) {
            return 'done';
        }
        return $now >= $start ? 'live' : null;
    }

    /** DB timestamps are UTC; return ISO-8601 with a Z so the browser converts to local time. Null stays null. */
    private static function fmtStamp($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d\TH:i:s') . 'Z';
        }
        $s = (string)$v;
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', $s, $m)) {
            return $m[1] . 'T' . $m[2] . 'Z';
        }
        return $s;
    }

    private static function fmtDate($v): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d');
        }
        return substr((string)$v, 0, 10);
    }

    private static function fmtTime($v): string
    {
        if ($v instanceof DateTimeInterface) {
            return $v->format('H:i');
        }
        $s = (string)$v;
        // SQL Server time may be HH:MM:SS.nnnnnnn
        if (preg_match('/^(\d{1,2}):(\d{2})/', $s, $m)) {
            return sprintf('%02d:%02d', (int)$m[1], (int)$m[2]);
        }
        return $s;
    }

    private static function baseSelect(): string
    {
        return "SELECT b.*,
                       v.Name AS VenueName,
                       u.FullName AS RequesterName,
                       d.Name AS DepartmentName,
                       m.FullName AS ManagerName,
                       dc.FullName AS DecidedByName,
                       vm.FullName AS ValidatedByName
                FROM dbo.Bookings b
                INNER JOIN dbo.Venues v ON v.VenueId = b.VenueId
                INNER JOIN dbo.Users u ON u.UserId = b.RequesterUserId
                LEFT JOIN dbo.Departments d ON d.DepartmentId = b.DepartmentId
                LEFT JOIN dbo.Users m ON m.UserId = b.DepartmentManagerId
                LEFT JOIN dbo.Users dc ON dc.UserId = b.DecidedByUserId
                LEFT JOIN dbo.Users vm ON vm.UserId = b.ValidatedByUserId";
    }

    public static function getById(int $id): ?array
    {
        self::completePast();
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(self::baseSelect() . ' WHERE b.BookingId = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $m = self::mapRow($row);
        $m['requirements'] = RequirementOptions::forBooking($id);
        $m['statusHistory'] = self::getStatusHistory($id);
        return $m;
    }

    /**
     * Full audit trail for a booking: every status change with actor and reason.
     * Used on the details page and for investigations.
     */
    public static function getStatusHistory(int $bookingId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT h.HistoryId, h.BookingId, h.FromStatus, h.ToStatus, h.Reason, h.ChangedAt,
                    h.ChangedByUserId, u.FullName AS ChangedByName, u.Email AS ChangedByEmail
             FROM dbo.BookingStatusHistory h
             LEFT JOIN dbo.Users u ON u.UserId = h.ChangedByUserId
             WHERE h.BookingId = ?
             ORDER BY h.ChangedAt ASC, h.HistoryId ASC"
        );
        $stmt->execute([$bookingId]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[] = [
                'id' => (int)$r['HistoryId'],
                'bookingId' => (int)$r['BookingId'],
                'fromStatus' => $r['FromStatus'],
                'toStatus' => $r['ToStatus'],
                'reason' => $r['Reason'],
                'changedAt' => self::fmtStamp($r['ChangedAt'] ?? null),
                'changedByUserId' => $r['ChangedByUserId'] !== null ? (int)$r['ChangedByUserId'] : null,
                'changedByName' => $r['ChangedByName'] ?: ($r['ChangedByUserId'] ? null : 'System'),
                'changedByEmail' => $r['ChangedByEmail'] ?? null,
                'isSystem' => $r['ChangedByUserId'] === null,
            ];
        }
        return $out;
    }

    /** Mark past approved bookings as Completed. */
    public static function completePast(): void
    {
        self::maybeRunScheduledJobs();
        if (Settings::get('auto_complete_enabled', '1') !== '1') {
            return;
        }
        self::runAutoComplete();
    }

    /** Approved/Rescheduled bookings whose end has passed (app timezone) become Completed. Returns how many. */
    private static function runAutoComplete(): int
    {
        $pdo = Database::pdo();
        $d = date('Y-m-d');
        $t = date('H:i:s');
        $st = [self::STATUS_APPROVED, self::STATUS_RESCHEDULED];
        $cond = "Status IN (?, ?) AND (BookingDate < ? OR (BookingDate = ? AND EndTime <= ?))";
        $bind = array_merge($st, [$d, $d, $t]);
        $pdo->prepare("INSERT INTO dbo.BookingStatusHistory (BookingId, FromStatus, ToStatus, ChangedByUserId, Reason)
                       SELECT BookingId, Status, 'Completed', NULL, 'Auto-completed after event' FROM dbo.Bookings WHERE $cond")->execute($bind);
        $upd = $pdo->prepare("UPDATE dbo.Bookings SET Status = 'Completed', UpdatedAt = SYSUTCDATETIME() WHERE $cond");
        $upd->execute($bind);
        return (int)$upd->rowCount();
    }

    /**
     * There is no cron job in a plain XAMPP/IIS install, so SLA jobs would never run on their own.
     * Piggy-back on normal traffic: at most once every 5 minutes (per server) and never twice in one request.
     * Prefer a real scheduler (Windows Task Scheduler / cron) calling POST /api/bookings/run-sla-jobs.
     */
    private static function maybeRunScheduledJobs(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        $stamp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'vbs_jobs_' . md5(__DIR__) . '.stamp';
        $last = @filemtime($stamp);
        if ($last !== false && (time() - $last) < 300) {
            return;
        }
        @touch($stamp);
        try {
            self::runSlaJobs();
        } catch (Throwable $e) {
            error_log('Scheduled SLA jobs failed: ' . $e->getMessage());
        }
    }

    /**
     * Full SLA / reminder / expiry pass. Safe to call from a scheduler every 15 minutes.
     * Returns counts of actions taken.
     */
    public static function runSlaJobs(): array
    {
        $out = [
            'manager_reminders' => 0,
            'manager_escalated' => 0,
            'hr_reminders' => 0,
            'hr_escalated' => 0,
            'revision_expired' => 0,
            'proposal_expired' => 0,
            'event_expired' => 0,
        ];
        try {
            $out['manager_reminders'] = self::sendStageReminders(self::STATUS_PENDING_MANAGER, 'Manager');
            $out['manager_escalated'] = self::escalateOverdueManagerValidations()['escalated'] ?? 0;
            $out['hr_reminders'] = self::sendStageReminders(self::STATUS_PENDING_HR, 'ReviewingOfficer');
            $out['hr_escalated'] = self::escalateOverdueHrDecisions()['escalated'] ?? 0;
            $out['revision_expired'] = self::expireStaleRevisions();
            $out['proposal_expired'] = self::expireStaleProposals();
            $out['event_expired'] = self::expirePastUndecided();
        } catch (Throwable $e) {
            error_log('runSlaJobs error: ' . $e->getMessage());
            $out['error'] = $e->getMessage();
        }
        return $out;
    }

    public static function listForUser(array $user, array $params = []): array
    {
        self::completePast();
        $pdo = Database::pdo();
        $where = ['1=1'];
        $bind = [];

        $scope = $params['scope'] ?? null;
        $status = $params['status'] ?? null;

        if ($user['role'] === 'Employee' || $scope === 'mine') {
            $where[] = 'b.RequesterUserId = ?';
            $bind[] = $user['id'];
        } elseif ($user['role'] === 'Manager') {
            // Manager sees bookings for any department they manage, or where they are the assigned DepartmentManagerId.
            $managed = array_map('intval', $user['managedDepartmentIds'] ?? []);
            $uid = (int)$user['id'];
            $parts = [];
            $parts[] = 'b.DepartmentManagerId = ?';
            $bind[] = $uid;
            if ($managed) {
                $ph = implode(',', array_fill(0, count($managed), '?'));
                $parts[] = "b.DepartmentId IN ($ph)";
                foreach ($managed as $d) {
                    $bind[] = $d;
                }
            }
            // Also include primary department if set and not already covered
            if (!empty($user['departmentId'])) {
                $primary = (int)$user['departmentId'];
                if (!in_array($primary, $managed, true)) {
                    $parts[] = 'b.DepartmentId = ?';
                    $bind[] = $primary;
                }
            }
            $where[] = '(' . implode(' OR ', $parts) . ')';
        }
        // ReviewingOfficer / Administrator: all unless scope=mine

        if (!empty($params['venueId'])) {
            $where[] = 'b.VenueId = ?';
            $bind[] = (int)$params['venueId'];
        }
        if (!empty($params['department'])) {
            $where[] = 'd.Name = ?';
            $bind[] = (string)$params['department'];
        }
        if (!empty($params['from'])) {
            $where[] = 'b.BookingDate >= ?';
            $bind[] = substr((string)$params['from'], 0, 10);
        }
        if (!empty($params['to'])) {
            $where[] = 'b.BookingDate <= ?';
            $bind[] = substr((string)$params['to'], 0, 10);
        }

        if ($scope === 'awaiting' && !$status) {
            $status = ($user['role'] ?? '') === 'Manager'
                ? self::STATUS_PENDING_MANAGER
                : implode(',', [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED]);
        }
        if (!$status && ($params['view'] ?? '') === 'calendar') {
            // Calendar default: everything still relevant (no declined / cancelled / revision).
            $status = implode(',', [
                self::STATUS_APPROVED, self::STATUS_RESCHEDULED, self::STATUS_PROPOSED, self::STATUS_COMPLETED,
                self::STATUS_PENDING_MANAGER, self::STATUS_MANAGER_VALIDATED, self::STATUS_PENDING_HR,
            ]);
        }
        if ($status) {
            $parts = array_map('trim', explode(',', $status));
            $ph = implode(',', array_fill(0, count($parts), '?'));
            $where[] = "b.Status IN ($ph)";
            foreach ($parts as $p) {
                $bind[] = $p;
            }
        }

        $sql = self::baseSelect() . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY b.BookingDate DESC, b.StartTime DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);
        $rows = array_map([self::class, 'mapRow'], $stmt->fetchAll());
        if ($scope === 'awaiting') {
            $rows = self::filterAwaiting($user, $rows);
        }
        if (in_array($user['role'] ?? '', ['ReviewingOfficer', 'Administrator'], true)) {
            $rows = self::annotateCompeting($rows);
        }
        return $rows;
    }

    /** Keep only the requests this user can act on right now (never their own, only their stage). */
    private static function filterAwaiting(array $user, array $rows): array
    {
        $uid = (int)$user['id'];
        $reviewers = self::finalValidatorUserIds();
        $admins = self::usersByRole('Administrator');
        return array_values(array_filter($rows, function (array $r) use ($user, $uid, $reviewers, $admins): bool {
            $req = (int)$r['requesterId'];
            if ($req === $uid) {
                return false;
            }
            if ($r['status'] === self::STATUS_PENDING_MANAGER) {
                return ($user['role'] ?? '') === 'Manager' && self::managerCanAccessBooking($user, $r);
            }
            if (in_array($r['status'], [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED], true)) {
                return in_array($uid, self::eligibleDeciderIds($req, $reviewers, $admins), true);
            }
            return false;
        }));
    }

    public static function validatePayload(array $payload, ?int $excludeBookingId = null, ?array $user = null): array
    {
        $errors = [];
        foreach (['venueId' => 'Venue', 'date' => 'Date', 'startTime' => 'Start time', 'endTime' => 'End time', 'purpose' => 'Purpose'] as $k => $label) {
            if (!isset($payload[$k]) || trim((string)$payload[$k]) === '') {
                $errors[$k] = "$label is required.";
            }
        }
        if ($errors) {
            return $errors;
        }

        $start = self::toMinutes($payload['startTime']);
        $end = self::toMinutes($payload['endTime']);
        if ($start === null || $end === null || $end <= $start) {
            $errors['endTime'] = 'End time must be after start time.';
        }

        $date = substr((string)$payload['date'], 0, 10);
        $today = date('Y-m-d');
        if ($date < $today) {
            $errors['date'] = 'Cannot book a past date.';
        }

        $lead = self::leadDaysFor($user);
        if ($lead > 0 && !isset($errors['date'])) {
            $earliest = date('Y-m-d', strtotime("today +{$lead} days"));
            if ($date < $earliest) {
                $errors['date'] = "Bookings must be made at least {$lead} day(s) in advance. Earliest available date: {$earliest}.";
            }
        }

        $window = (int)(Settings::get('booking_window_days', '90') ?: 90);
        $maxDate = date('Y-m-d', time() + $window * 86400);
        if ($date > $maxDate) {
            $errors['date'] = "Bookings cannot be more than {$window} days ahead.";
        }

        $ohStart = Settings::get('operating_hours_start', '08:00');
        $ohEnd = Settings::get('operating_hours_end', '17:00');
        if ($start !== null && $end !== null) {
            $os = self::toMinutes($ohStart);
            $oe = self::toMinutes($ohEnd);
            if ($os !== null && $start < $os) {
                $errors['startTime'] = "Start time must be on or after {$ohStart}.";
            }
            if ($oe !== null && $end > $oe) {
                $errors['endTime'] = "End time must be on or before {$ohEnd}.";
            }
            $dur = $end - $start;
            $minD = (int)(Settings::get('min_duration_minutes', '30') ?: 30);
            $maxD = (int)(Settings::get('max_duration_minutes', '480') ?: 480);
            if ($dur < $minD) {
                $errors['endTime'] = "Minimum duration is {$minD} minutes.";
            }
            if ($dur > $maxD) {
                $errors['endTime'] = "Maximum duration is {$maxD} minutes.";
            }
            $step = self::stepMinutes();
            if ($start % $step !== 0 || $end % $step !== 0) {
                $errors['startTime'] = $step === 60
                    ? 'Times must start and end on the hour.'
                    : 'Times must start and end on the hour or half hour.';
            }
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT VenueId, Capacity, Status, IsActive FROM dbo.Venues WHERE VenueId = ?');
        $stmt->execute([(int)$payload['venueId']]);
        $venue = $stmt->fetch();
        if (!$venue || !(int)$venue['IsActive']) {
            $errors['venueId'] = 'Venue is not available.';
        } elseif ($venue['Status'] !== 'Available') {
            $errors['venueId'] = 'Venue is not available for booking.';
        } elseif (isset($payload['attendees']) && (int)$payload['attendees'] > (int)$venue['Capacity']) {
            $cap = (int)$venue['Capacity'];
            $want = (int)$payload['attendees'];
            $errors['attendees'] = "Cannot proceed: {$want} attendees exceed this venue's capacity limit of {$cap}. Choose a larger venue or reduce the attendee count.";
        }

        if (!$errors) {
            
        // Per-venue hours / blackouts (additive; skipped if tables missing)
        if (!empty($payload['venueId']) && !empty($payload['date']) && !empty($payload['startTime']) && !empty($payload['endTime'])) {
            $schedErr = VenueScheduleService::validateSlot(
                (int)$payload['venueId'],
                substr((string)$payload['date'], 0, 10),
                substr((string)$payload['startTime'], 0, 5),
                substr((string)$payload['endTime'], 0, 5)
            );
            if ($schedErr) {
                $errors['schedule'] = $schedErr;
            }
        }
$conflict = self::findConflict(
                (int)$payload['venueId'],
                $date,
                $payload['startTime'],
                $payload['endTime'],
                $excludeBookingId
            );
            if ($conflict) {
                $errors['conflict'] = 'This venue is already booked, or too close to another booking, for the selected time (ref: ' . $conflict['ReferenceCode'] . ').';
            }
        }

        return $errors;
    }

    public static function findConflict(int $venueId, string $date, string $start, string $end, ?int $excludeId = null): ?array
    {
        $includePending = Settings::get('overlap_include_pending', '0') === '1';
        $statuses = self::blockingStatuses($includePending);
        $pdo = Database::pdo();

        $ph = implode(',', array_fill(0, count($statuses), '?'));
        $sql = "SELECT TOP 1 BookingId, ReferenceCode, StartTime, EndTime, Status
                FROM dbo.Bookings WITH (UPDLOCK, HOLDLOCK)
                WHERE VenueId = ?
                  AND BookingDate = ?
                  AND Status IN ($ph)
                  AND StartTime < ?
                  AND EndTime > ?";
        // Keep a buffer free before and after every booking.
        $buffer = self::bufferMinutes();
        $endPlusBuffer = self::shiftTime($end, $buffer);
        $startMinusBuffer = self::shiftTime($start, -$buffer);
        $bind = array_merge([$venueId, $date], $statuses, [$endPlusBuffer, $startMinusBuffer]);
        if ($excludeId) {
            $sql .= ' AND BookingId <> ?';
            $bind[] = $excludeId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($bind);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * The active Manager who validates requests for a department.
     * Priority:
     *   1. the department's official manager (Departments.ManagerUserId) when active and a Manager
     *   2. $payloadMgr (the id the form sent) when it points to an active Manager
     *   3. any active Manager whose Users.DepartmentId matches
     * With no department only rule 2 applies. Returns null when nobody qualifies.
     * @param mixed $deptId
     */
    private static function resolveDepartmentManager(PDO $pdo, $deptId, int $payloadMgr = 0): ?int
    {
        $mgrId = null;
        if ($deptId) {
            // 1) Official department manager (must be active Manager)
            $q = $pdo->prepare(
                "SELECT d.ManagerUserId
                 FROM dbo.Departments d
                 INNER JOIN dbo.Users u ON u.UserId = d.ManagerUserId
                 INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
                 WHERE d.DepartmentId = ? AND d.IsActive = 1
                   AND u.IsActive = 1 AND r.RoleCode = 'Manager'"
            );
            $q->execute([$deptId]);
            $official = (int)$q->fetchColumn() ?: null;
            if ($official) {
                $mgrId = $official;
            }

            // 2) Accept form value only if it points to an active Manager
            if (!$mgrId && $payloadMgr > 0) {
                $q = $pdo->prepare(
                    "SELECT u.UserId FROM dbo.Users u
                     INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
                     WHERE u.UserId = ? AND u.IsActive = 1 AND r.RoleCode = 'Manager'"
                );
                $q->execute([$payloadMgr]);
                $mgrId = (int)$q->fetchColumn() ?: null;
            }

            // 3) Fallback: any active Manager in that department
            if (!$mgrId) {
                $q = $pdo->prepare(
                    "SELECT TOP 1 u.UserId FROM dbo.Users u
                     INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
                     WHERE r.RoleCode = 'Manager' AND u.IsActive = 1 AND u.DepartmentId = ?
                     ORDER BY u.UserId"
                );
                $q->execute([$deptId]);
                $mgrId = (int)$q->fetchColumn() ?: null;
            }
        } elseif ($payloadMgr > 0) {
            // No department resolved, but form sent a manager id - still try to use it if valid
            $q = $pdo->prepare(
                "SELECT u.UserId FROM dbo.Users u
                 INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
                 WHERE u.UserId = ? AND u.IsActive = 1 AND r.RoleCode = 'Manager'"
            );
            $q->execute([$payloadMgr]);
            $mgrId = (int)$q->fetchColumn() ?: null;
        }
        return $mgrId;
    }

    public static function create(array $user, array $payload): array
    {
        $errors = self::validatePayload($payload, null, $user);
        if ($errors) {
            Response::error(reset($errors), 422, ['errors' => $errors]);
        }

        $reqItems = RequirementOptions::normalize($payload['requirements'] ?? []);
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            // Re-check conflict inside transaction
            $conflict = self::findConflict(
                (int)$payload['venueId'],
                substr($payload['date'], 0, 10),
                $payload['startTime'],
                $payload['endTime'],
                null
            );
            if ($conflict) {
                $pdo->rollBack();
                Response::error('This venue is already booked, or too close to another booking, for the selected time (ref: ' . $conflict['ReferenceCode'] . ').', 409);
            }

            $stockErr = RequirementOptions::checkStock($reqItems, (int)$payload['venueId'], substr($payload['date'], 0, 10), self::normalizeTime($payload['startTime']), self::normalizeTime($payload['endTime']), null);
            if ($stockErr) {
                $pdo->rollBack();
                Response::error($stockErr, 409);
            }
            $ref = self::nextReference($pdo);
            // Prefer department from payload (employee just chose one), else session profile.
            $deptId = isset($payload['departmentId']) && (int)$payload['departmentId'] > 0
                ? (int)$payload['departmentId']
                : ($user['departmentId'] ?? null);
            // If still empty but the user manages departments, use the first managed one.
            if (!$deptId && !empty($user['managedDepartmentIds'])) {
                $deptId = (int)$user['managedDepartmentIds'][0];
            }

            // Resolve DepartmentManagerId reliably (do not fully trust a missing/zero form value).
            // See resolveDepartmentManager() for the priority order.
            $payloadMgr = isset($payload['departmentManagerId']) ? (int)$payload['departmentManagerId'] : 0;
            $mgrId = self::resolveDepartmentManager($pdo, $deptId, $payloadMgr);

            // Never route a request to the requester as their own manager.
            if ($mgrId && (int)$mgrId === (int)$user['id']) {
                $mgrId = null;
            }
            // Who needs whose approval (strict independent approval — no self-approval):
            //   Employee      -> department Manager -> Reviewing Officer
            //                   (Employee with no active manager escalates straight to Reviewing Officer)
            //   Manager       -> Reviewing Officer (manager step skipped; cannot self-validate)
            //   ReviewingOfficer / Administrator -> Reviewing Officer stage
            //                   (must go through independent final decision; owner cannot decide own booking)
            // An optional written note (bypassReason / reason) is recorded when provided.
            $initial = self::STATUS_PENDING_MANAGER;
            $bypassReason = null;
            $reachedHrAt = null;
            if ($user['role'] === 'Manager') {
                $initial = self::STATUS_PENDING_HR;
                $mgrId = null;
                $reachedHrAt = true;
            } elseif (in_array($user['role'], ['ReviewingOfficer', 'Administrator'], true)) {
                // Independent approval required — do not auto-confirm own booking
                $mgrId = null;
                $initial = self::STATUS_PENDING_HR;
                $reachedHrAt = true;
                $note = trim((string)($payload['bypassReason'] ?? $payload['reason'] ?? ''));
                $bypassReason = $note !== '' ? $note : null;
            } elseif ($user['role'] === 'Employee' && !$mgrId) {
                // No active manager for department → escalate to Reviewing Officer immediately
                $initial = self::STATUS_PENDING_HR;
                $reachedHrAt = true;
                $bypassReason = 'No active department manager is assigned; manager validation was bypassed and the request went straight to the Reviewing Officer.';
            }

            // A request that goes straight to final review must have someone independent who can decide it.
            if ($initial === self::STATUS_PENDING_HR && !self::eligibleDeciderIds((int)$user['id'])) {
                $pdo->rollBack();
                Response::error('No independent Reviewing Officer is available to decide this request, so it was not submitted. Ask an Administrator to activate another Reviewing Officer.', 409);
            }

            // Prefer extended columns when migrations 12/13 have been applied
            $hasExt = self::hasColumn($pdo, 'Bookings', 'ReachedHrAt');
            $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
            if ($hasExt && $hasStage) {
                $stmt = $pdo->prepare(
                    "INSERT INTO dbo.Bookings
                      (ReferenceCode, VenueId, RequesterUserId, DepartmentId, DepartmentManagerId,
                       BookingDate, StartTime, EndTime, Purpose, EventType, Attendees,
                       AdditionalRequirements, Status, ReachedHrAt, BypassReason, StageEnteredAt)
                     OUTPUT INSERTED.BookingId
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?,
                             (CASE WHEN CAST(? AS INT) = 1 THEN SYSUTCDATETIME() ELSE NULL END),
                             ?, SYSUTCDATETIME())"
                );
                $stmt->execute([
                    $ref,
                    (int)$payload['venueId'],
                    $user['id'],
                    $deptId,
                    $mgrId ?: null,
                    substr($payload['date'], 0, 10),
                    self::normalizeTime($payload['startTime']),
                    self::normalizeTime($payload['endTime']),
                    trim($payload['purpose']),
                    $payload['eventType'] ?? null,
                    max(1, (int)($payload['attendees'] ?? 1)),
                    $payload['additionalRequirements'] ?? null,
                    $initial,
                    $reachedHrAt ? 1 : 0,
                    $bypassReason !== null ? self::clip($bypassReason, 500) : null,
                ]);
            } elseif ($hasExt) {
                $stmt = $pdo->prepare(
                    "INSERT INTO dbo.Bookings
                      (ReferenceCode, VenueId, RequesterUserId, DepartmentId, DepartmentManagerId,
                       BookingDate, StartTime, EndTime, Purpose, EventType, Attendees,
                       AdditionalRequirements, Status, ReachedHrAt, BypassReason)
                     OUTPUT INSERTED.BookingId
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, (CASE WHEN CAST(? AS INT) = 1 THEN SYSUTCDATETIME() ELSE NULL END), ?)"
                );
                $stmt->execute([
                    $ref,
                    (int)$payload['venueId'],
                    $user['id'],
                    $deptId,
                    $mgrId ?: null,
                    substr($payload['date'], 0, 10),
                    self::normalizeTime($payload['startTime']),
                    self::normalizeTime($payload['endTime']),
                    trim($payload['purpose']),
                    $payload['eventType'] ?? null,
                    max(1, (int)($payload['attendees'] ?? 1)),
                    $payload['additionalRequirements'] ?? null,
                    $initial,
                    $reachedHrAt ? 1 : 0,
                    $bypassReason !== null ? self::clip($bypassReason, 500) : null,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO dbo.Bookings
                      (ReferenceCode, VenueId, RequesterUserId, DepartmentId, DepartmentManagerId,
                       BookingDate, StartTime, EndTime, Purpose, EventType, Attendees,
                       AdditionalRequirements, Status)
                     OUTPUT INSERTED.BookingId
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    $ref,
                    (int)$payload['venueId'],
                    $user['id'],
                    $deptId,
                    $mgrId ?: null,
                    substr($payload['date'], 0, 10),
                    self::normalizeTime($payload['startTime']),
                    self::normalizeTime($payload['endTime']),
                    trim($payload['purpose']),
                    $payload['eventType'] ?? null,
                    max(1, (int)($payload['attendees'] ?? 1)),
                    $payload['additionalRequirements'] ?? null,
                    $initial,
                ]);
            }
            $id = (int)$stmt->fetchColumn();
            self::saveTitle($pdo, $id, $payload['title'] ?? null);

            RequirementOptions::attach($pdo, $id, $reqItems);
            $histMsg = 'Submitted';
            if ($initial === self::STATUS_PENDING_MANAGER && $mgrId) {
                $histMsg = 'Submitted — assigned to department manager (UserId ' . (int)$mgrId . ')';
            } elseif ($initial === self::STATUS_PENDING_HR && $user['role'] === 'Employee' && !$mgrId) {
                $histMsg = 'Submitted — no active department manager; escalated to Reviewing Officer';
            } elseif ($initial === self::STATUS_PENDING_HR && $user['role'] === 'Manager') {
                $histMsg = 'Submitted by Manager (manager stage skipped)';
            } elseif ($initial === self::STATUS_PENDING_HR && in_array($user['role'], ['ReviewingOfficer', 'Administrator'], true)) {
                $histMsg = 'Submitted by ' . $user['role'] . ' (requires independent Reviewing Officer decision)'
                    . ($bypassReason ? ': ' . $bypassReason : '');
            }
            self::history($pdo, $id, null, $initial, $user['id'], $histMsg);
            $pdo->commit();

            ActivityLog::write($user['id'], $user['email'], 'booking.create', 'booking', (string)$id, ['ref' => $ref]);

            if ($initial === self::STATUS_PENDING_HR) {
                self::notifyDeciders((int)$user['id'], 'Booking ready for final decision', 'Request ' . $ref . ' (' . $user['name'] . ') awaits the Reviewing Officer\'s decision.', 'booking-details.html?id=' . $id);
            }
            if ($mgrId) {
                NotificationService::notify(
                    $mgrId,
                    'New booking request',
                    $user['name'] . ' submitted request ' . $ref,
                    'booking-details.html?id=' . $id
                );
            }

            $created = self::getById($id);
            if ($initial === self::STATUS_APPROVED) {
                // A confirmed HR/Admin booking wins over requests still waiting for HR at an overlapping time:
                // they are moved to the nearest free slot (or declined) and their requesters are told.
                $resolved = self::resolveCompetitors($created, $user);
                if ($resolved) {
                    ActivityLog::write($user['id'], $user['email'], 'booking.auto_resolve', 'booking', (string)$id, ['results' => $resolved]);
                    $created['autoResolved'] = $resolved;
                }
            }
            return $created;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function validateByManager(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        if ($b['status'] !== self::STATUS_PENDING_MANAGER) {
            Response::error('Booking is not awaiting manager validation.', 409);
        }
        BookingWorkflow::assertTransition($b['status'], self::STATUS_PENDING_HR, 'validate');
        if ((int)$b['requesterId'] === (int)$user['id']) {
            Response::error('You cannot validate your own request.', 403);
        }
        // Only the Manager assigned to the request's department validates it (Administrators do not).
        if (($user['role'] ?? '') !== 'Manager' || !self::managerCanAccessBooking($user, $b)) {
            Response::error('Only the Manager of the requester\'s department can validate this request.', 403);
        }
        if (!self::eligibleDeciderIds((int)$b['requesterId'])) {
            Response::error('No Reviewing Officer is available to take the final decision, so this request cannot be forwarded yet. Ask an Administrator to activate a Reviewing Officer.', 409);
        }

        $pdo = Database::pdo();
        $hasReached = self::hasColumn($pdo, 'Bookings', 'ReachedHrAt');
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        if ($hasReached && $hasStage) {
            $pdo->prepare(
                "UPDATE dbo.Bookings SET Status = ?, ManagerNotes = ?, ValidatedAt = SYSUTCDATETIME(),
                    ValidatedByUserId = ?, ReachedHrAt = SYSUTCDATETIME(), StageEnteredAt = SYSUTCDATETIME(),
                    ReminderCount = 0, LastReminderAt = NULL, IsOverdue = 0,
                    UpdatedAt = SYSUTCDATETIME(),
                    RowVersion = ISNULL(RowVersion, 1) + 1 WHERE BookingId = ?"
            )->execute([
                self::STATUS_PENDING_HR,
                $payload['notes'] ?? null,
                $user['id'],
                $id,
            ]);
        } elseif ($hasReached) {
            $pdo->prepare(
                "UPDATE dbo.Bookings SET Status = ?, ManagerNotes = ?, ValidatedAt = SYSUTCDATETIME(),
                    ValidatedByUserId = ?, ReachedHrAt = SYSUTCDATETIME(), UpdatedAt = SYSUTCDATETIME(),
                    RowVersion = ISNULL(RowVersion, 1) + 1 WHERE BookingId = ?"
            )->execute([
                self::STATUS_PENDING_HR,
                $payload['notes'] ?? null,
                $user['id'],
                $id,
            ]);
        } else {
            $pdo->prepare(
                "UPDATE dbo.Bookings SET Status = ?, ManagerNotes = ?, ValidatedAt = SYSUTCDATETIME(),
                    ValidatedByUserId = ?, UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
            )->execute([
                self::STATUS_PENDING_HR,
                $payload['notes'] ?? null,
                $user['id'],
                $id,
            ]);
        }
        self::history($pdo, $id, self::STATUS_PENDING_MANAGER, self::STATUS_PENDING_HR, $user['id'], $payload['notes'] ?? null);

        ActivityLog::write($user['id'], $user['email'], 'booking.validate', 'booking', (string)$id, null);

        // HR gives the final verdict and the request validated first has priority. If a confirmed booking
        // already holds this slot, handle this late request now (move it or decline it) instead of leaving
        // it in HR's queue with a guaranteed conflict error.
        try {
            $held = self::findConfirmedConflict((int)$b['venueId'], $b['date'], $b['startTime'], $b['endTime'], $id);
            $holder = $held ? self::getById((int)$held['BookingId']) : null;
            if ($holder) {
                $taken = [];
                self::autoResolve($id, $holder, $user, $taken);
            }
        } catch (Throwable $e) {
            error_log('Auto-resolve on validate failed for booking ' . $id . ': ' . $e->getMessage());
        }

        $now = self::getById($id);
        if ($now && $now['status'] === self::STATUS_PENDING_HR) {
            NotificationService::notify(
                $b['requesterId'],
                'Request validated',
                'Your booking ' . $b['ref'] . ' was validated by your manager and sent to the Reviewing Officer for the final decision.',
                'booking-details.html?id=' . $id
            );
            self::notifyDeciders((int)$b['requesterId'], 'Booking ready for final decision', 'Request ' . $b['ref'] . ' was validated by the manager and awaits the Reviewing Officer\'s decision.', 'booking-details.html?id=' . $id);
        }

        return $now;
    }

    public static function approve(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        if (!in_array($b['status'], [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED], true)) {
            Response::error('Booking is not awaiting HR decision.', 409);
        }
        BookingWorkflow::assertTransition($b['status'], self::STATUS_APPROVED, 'approve');
        // Only an independent Reviewing Officer may approve (never the requester, never by role alone).
        self::requireDecider($user, $b, 'approve');

        $reqs = array_map(static fn($r) => [$r['optionId'], $r['name'], $r['quantity']], RequirementOptions::forBooking($id));

        // Check-and-confirm must be ONE atomic step: the lock taken by findConflict() only lasts while a
        // transaction is open, so without this two HR users could confirm the same slot at the same moment.
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $conflict = self::findConflict($b['venueId'], $b['date'], $b['startTime'], $b['endTime'], $id);
            if ($conflict) {
                $pdo->rollBack();
                Response::error('Cannot approve: venue conflict with ' . $conflict['ReferenceCode'] . '.', 409);
            }
            $stockErr = RequirementOptions::checkStock($reqs, (int)$b['venueId'], $b['date'], self::normalizeTime($b['startTime']), self::normalizeTime($b['endTime']), $id);
            if ($stockErr) {
                $pdo->rollBack();
                Response::error('Cannot approve: ' . $stockErr, 409);
            }
            $upd = $pdo->prepare(
                "UPDATE dbo.Bookings SET Status = ?, HrNotes = ?, DecidedAt = SYSUTCDATETIME(),
                    DecidedByUserId = ?, UpdatedAt = SYSUTCDATETIME()
                 WHERE BookingId = ? AND Status IN (?, ?)"
            );
            $upd->execute([self::STATUS_APPROVED, $payload['notes'] ?? null, $user['id'], $id, self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED]);
            if ($upd->rowCount() !== 1) {
                $pdo->rollBack();
                $who = self::getById($id);
                $msg = 'This request was already decided';
                if ($who && !empty($who['decidedBy'])) {
                    $msg .= ' by ' . $who['decidedBy'];
                }
                if ($who && !empty($who['status'])) {
                    $msg .= ' (now: ' . $who['status'] . ')';
                }
                Response::error($msg . '.', 409);
            }
            self::history($pdo, $id, $b['status'], self::STATUS_APPROVED, $user['id'], $payload['notes'] ?? null);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        ActivityLog::write($user['id'], $user['email'], 'booking.approve', 'booking', (string)$id, null);
        NotificationService::notify($b['requesterId'], 'Booking approved', 'Your booking ' . $b['ref'] . ' was approved.', 'booking-details.html?id=' . $id);

        // The other requests for this slot lose out: reschedule or decline them automatically.
        $approved = self::getById($id);
        $resolved = self::resolveCompetitors($approved, $user);
        if ($resolved) {
            ActivityLog::write($user['id'], $user['email'], 'booking.auto_resolve', 'booking', (string)$id, ['results' => $resolved]);
            $approved['autoResolved'] = $resolved;
        }
        return $approved;
    }

    public static function decline(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        $reason = trim((string)($payload['reason'] ?? $payload['notes'] ?? ''));
        if ($reason === '') {
            Response::error('A decline reason is required.', 422);
        }

        // Manager may reject at validation stage; HR at decision stage
        $allowed = [self::STATUS_PENDING_MANAGER, self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED];
        if (!in_array($b['status'], $allowed, true)) {
            Response::error('Booking cannot be declined in its current status.', 409);
        }

        if ((int)$b['requesterId'] === (int)$user['id']) {
            Response::error('You cannot decline your own request.', 403);
        }
        // Manager rejects at the manager-validation stage; the Reviewing Officer declines at final review.
        $atManagerStage = $b['status'] === self::STATUS_PENDING_MANAGER;
        if ($atManagerStage) {
            if (($user['role'] ?? '') !== 'Manager' || !self::managerCanAccessBooking($user, $b)) {
                Response::error('Only the Manager of the requester\'s department can reject a request at the manager-validation stage.', 403);
            }
        } else {
            self::requireDecider($user, $b, 'decline');
        }
        $newStatus = $atManagerStage ? self::STATUS_REJECTED_MANAGER : self::STATUS_DECLINED;
        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE dbo.Bookings SET Status = ?, DeclineReason = ?, HrNotes = COALESCE(?, HrNotes),
                ManagerNotes = CASE WHEN ? = 'Manager' THEN COALESCE(?, ManagerNotes) ELSE ManagerNotes END,
                DecidedAt = SYSUTCDATETIME(), DecidedByUserId = ?, UpdatedAt = SYSUTCDATETIME()
             WHERE BookingId = ?"
        )->execute([
            $newStatus,
            $reason,
            $payload['notes'] ?? $reason,
            $user['role'],
            $reason,
            $user['id'],
            $id,
        ]);
        self::history($pdo, $id, $b['status'], $newStatus, $user['id'], $reason);

        ActivityLog::write($user['id'], $user['email'], 'booking.decline', 'booking', (string)$id, ['reason' => $reason]);
        NotificationService::notify(
            $b['requesterId'],
            $atManagerStage ? 'Booking rejected by your manager' : 'Booking declined',
            'Your booking ' . $b['ref'] . ($atManagerStage ? ' was rejected by your department manager: ' : ' was declined by the Reviewing Officer: ') . $reason,
            'booking-details.html?id=' . $id
        );

        return self::getById($id);
    }

    /** HR/Admin proposes a new schedule. The original schedule is kept until the requester accepts. */
    public static function reschedule(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        if (!in_array($b['status'], [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED, self::STATUS_APPROVED, self::STATUS_RESCHEDULED], true)) {
            Response::error('Booking cannot be rescheduled in its current status.', 409);
        }
        self::requireDecider($user, $b, 'propose a new schedule for');
        $merged = array_merge($b, [
            'venueId' => $payload['venueId'] ?? $b['venueId'],
            'date' => $payload['date'] ?? $b['date'],
            'startTime' => $payload['startTime'] ?? $b['startTime'],
            'endTime' => $payload['endTime'] ?? $b['endTime'],
        ]);
        $errors = self::validatePayload($merged, $id);
        if ($errors) {
            Response::error(reset($errors), 422, ['errors' => $errors]);
        }
        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE dbo.Bookings SET ProposedVenueId = ?, ProposedDate = ?, ProposedStartTime = ?, ProposedEndTime = ?,
                ProposalNotes = ?, StatusBeforeProposal = ?, Status = ?, DecidedByUserId = ?, UpdatedAt = SYSUTCDATETIME()
             WHERE BookingId = ?"
        )->execute([
            (int)$merged['venueId'], substr($merged['date'], 0, 10),
            self::normalizeTime($merged['startTime']), self::normalizeTime($merged['endTime']),
            $payload['notes'] ?? null, $b['status'], self::STATUS_PROPOSED, $user['id'], $id,
        ]);
        $desc = 'Original: ' . $b['date'] . ' ' . $b['startTime'] . '-' . $b['endTime'] . ' (venue ' . $b['venueId'] . '); proposed: '
            . substr($merged['date'], 0, 10) . ' ' . $merged['startTime'] . '-' . $merged['endTime'] . ' (venue ' . $merged['venueId'] . '). ' . ($payload['notes'] ?? '');
        self::history($pdo, $id, $b['status'], self::STATUS_PROPOSED, $user['id'], $desc);
        ActivityLog::write($user['id'], $user['email'], 'booking.reschedule_proposed', 'booking', (string)$id, null);
        NotificationService::notify($b['requesterId'], 'Reschedule proposed', 'A new schedule was proposed for ' . $b['ref'] . '. Please respond.', 'booking-details.html?id=' . $id);
        return self::getById($id);
    }

    /** Requester accepts or rejects a proposal. */
    public static function respondReschedule(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        if ($b['requesterId'] !== $user['id']) {
            Response::error('Forbidden.', 403);
        }
        if ($b['status'] !== self::STATUS_PROPOSED) {
            Response::error('No reschedule proposal is pending.', 409);
        }
        $pdo = Database::pdo();
        $prev = $pdo->prepare('SELECT StatusBeforeProposal FROM dbo.Bookings WHERE BookingId = ?');
        $prev->execute([$id]);
        $prevStatus = $prev->fetchColumn() ?: self::STATUS_PENDING_HR;
        $accept = !empty($payload['accept']);

        if ($accept) {
            $pv = (int)$b['proposedVenueId'];
            $errors = self::validatePayload([
                'venueId' => $pv, 'date' => $b['proposedDate'], 'startTime' => $b['proposedStartTime'],
                'endTime' => $b['proposedEndTime'], 'purpose' => $b['purpose'], 'attendees' => $b['attendees'],
            ], $id);
            if ($errors) {
                Response::error('Proposal no longer available: ' . reset($errors), 409);
            }
            $pdo->beginTransaction();
            try {
                if (self::findConflict($pv, $b['proposedDate'], $b['proposedStartTime'], $b['proposedEndTime'], $id)) {
                    $pdo->rollBack();
                    Response::error('Proposal no longer available (conflict).', 409);
                }
                BookingWorkflow::assertTransition(self::STATUS_PROPOSED, self::STATUS_RESCHEDULED, 'accept the proposed schedule');
                $pdo->prepare(
                    "UPDATE dbo.Bookings SET VenueId = ?, BookingDate = ?, StartTime = ?, EndTime = ?, Status = ?,
                        DecidedAt = SYSUTCDATETIME(),
                        ProposedVenueId = NULL, ProposedDate = NULL, ProposedStartTime = NULL, ProposedEndTime = NULL,
                        StatusBeforeProposal = NULL, UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
                )->execute([$pv, $b['proposedDate'], self::normalizeTime($b['proposedStartTime']), self::normalizeTime($b['proposedEndTime']), self::STATUS_RESCHEDULED, $id]);
                // The original schedule is kept in the history; nothing is lost.
                self::history($pdo, $id, self::STATUS_PROPOSED, self::STATUS_RESCHEDULED, $user['id'],
                    'Requester accepted the proposed schedule. Original: ' . $b['date'] . ' ' . $b['startTime'] . '-' . $b['endTime']
                    . ' (venue ' . $b['venueId'] . '); new: ' . $b['proposedDate'] . ' ' . $b['proposedStartTime'] . '-' . $b['proposedEndTime'] . ' (venue ' . $pv . ').');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
        } else {
            // Reject proposal: requester chooses keep original (return to previous status) or withdraw.
            // Default is keep (do not auto-decline) — process improvement #6.
            $action = strtolower(trim((string)($payload['rejectAction'] ?? $payload['action'] ?? 'keep')));
            $reason = trim((string)($payload['reason'] ?? ''));
            if ($action === 'withdraw' || $action === 'decline' || $action === 'cancel') {
                $newStatus = self::STATUS_CANCELLED;
                if ($reason === '') {
                    $reason = 'Requester withdrew after rejecting reschedule proposal';
                }
                BookingWorkflow::assertTransition(self::STATUS_PROPOSED, $newStatus, 'withdraw after proposal');
                $pdo->prepare(
                    "UPDATE dbo.Bookings SET Status = ?, DeclineReason = ?, DecidedAt = SYSUTCDATETIME(),
                        ProposedVenueId = NULL, ProposedDate = NULL, ProposedStartTime = NULL, ProposedEndTime = NULL,
                        StatusBeforeProposal = NULL, UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
                )->execute([$newStatus, $reason, $id]);
                self::history($pdo, $id, self::STATUS_PROPOSED, $newStatus, $user['id'], $reason);
            } else {
                // keep original schedule and return to previous process stage
                $restore = $prevStatus ?: self::STATUS_PENDING_HR;
                if (!BookingWorkflow::canTransition(self::STATUS_PROPOSED, $restore)) {
                    $restore = self::STATUS_PENDING_HR;
                }
                // A request that was moved automatically because ANOTHER booking took its slot cannot go back to HR's
                // queue (it could never be approved): it is declined with a clear reason instead of getting stuck.
                $held = in_array($restore, [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED], true)
                    ? self::findConfirmedConflict((int)$b['venueId'], $b['date'], $b['startTime'], $b['endTime'], $id)
                    : null;
                if ($held) {
                    $declineWhy = self::clip('Proposal rejected and the original time is no longer available (' . $held['ReferenceCode'] . ' holds it).', 900);
                    $pdo->prepare(
                        "UPDATE dbo.Bookings SET Status = ?, DeclineReason = ?, HrNotes = ?, DecidedAt = SYSUTCDATETIME(),
                            ProposedVenueId = NULL, ProposedDate = NULL, ProposedStartTime = NULL, ProposedEndTime = NULL,
                            StatusBeforeProposal = NULL, UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
                    )->execute([self::STATUS_DECLINED, $declineWhy, $declineWhy, $id]);
                    self::history($pdo, $id, self::STATUS_PROPOSED, self::STATUS_DECLINED, $user['id'], $declineWhy);
                } else {
                    $pdo->prepare(
                        "UPDATE dbo.Bookings SET Status = ?, ProposedVenueId = NULL, ProposedDate = NULL, ProposedStartTime = NULL,
                            ProposedEndTime = NULL, StatusBeforeProposal = NULL, UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
                    )->execute([$restore, $id]);
                    self::history($pdo, $id, self::STATUS_PROPOSED, $restore, $user['id'],
                        $reason ?: 'Requester rejected proposal; original schedule retained and returned to queue');
                }
            }
        }
        ActivityLog::write($user['id'], $user['email'], 'booking.reschedule_response', 'booking', (string)$id, ['accept' => $accept]);
        // Tell whoever proposed the change, plus the Reviewing Officers who can decide this booking.
        $who = $pdo->prepare('SELECT DecidedByUserId FROM dbo.Bookings WHERE BookingId = ?');
        $who->execute([$id]);
        $proposer = (int)$who->fetchColumn();
        $audience = self::eligibleDeciderIds((int)$b['requesterId']);
        if ($proposer > 0 && $proposer !== (int)$user['id']) {
            $audience[] = $proposer;
        }
        foreach (array_unique($audience) as $uid) {
            NotificationService::notify(
                (int)$uid,
                'Reschedule ' . ($accept ? 'accepted' : 'declined'),
                $b['ref'] . ': the requester ' . ($accept ? 'accepted the new schedule.' : 'declined the new schedule; the original schedule is kept.'),
                'booking-details.html?id=' . $id
            );
        }
        return self::getById($id);
    }

    /** Manager asks the requester to revise. */
    public static function requestRevision(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        $allowedFrom = [self::STATUS_PENDING_MANAGER, self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED];
        if (!in_array($b['status'], $allowedFrom, true)) {
            Response::error('Booking cannot be sent for revision in its current status.', 409);
        }
        BookingWorkflow::assertTransition($b['status'], self::STATUS_REVISION, 'request revision');
        if ($b['requesterId'] === $user['id']) {
            Response::error('You cannot act on your own request.', 403);
        }
        if ($user['role'] === 'Manager') {
            if ($b['status'] !== self::STATUS_PENDING_MANAGER) {
                Response::error('Managers can only request revision while awaiting manager validation.', 403);
            }
            if (!$user['departmentId'] || !$b['departmentId'] || (int)$user['departmentId'] !== (int)$b['departmentId']) {
                Response::error('You can only review requests from your own department.', 403);
            }
        } else {
            // Final-review stage only, and only by an independent Reviewing Officer.
            if ($b['status'] === self::STATUS_PENDING_MANAGER) {
                Response::error('Only the department Manager can request a revision at the manager-validation stage.', 403);
            }
            self::requireDecider($user, $b, 'send back for revision');
        }
        $notes = trim((string)($payload['notes'] ?? $payload['reason'] ?? ''));
        if ($notes === '') {
            Response::error('Revision comments are required.', 422);
        }
        $pdo = Database::pdo();
        $maxRev = Settings::int('max_revisions', 2);
        if (self::hasColumn($pdo, 'Bookings', 'RevisionCount')) {
            $q = $pdo->prepare('SELECT RevisionCount FROM dbo.Bookings WHERE BookingId = ?');
            $q->execute([$id]);
            $curRev = (int)$q->fetchColumn();
            if ($curRev >= $maxRev) {
                Response::error("Maximum revisions ({$maxRev}) reached. Please approve or decline this request.", 409);
            }
            // Manager comments go to ManagerNotes, HR/Admin comments to HrNotes (column chosen here, not in SQL).
            $noteCol = ($user['role'] ?? '') === 'Manager' ? 'ManagerNotes' : 'HrNotes';
            $stageSql = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt')
                ? ', StageEnteredAt = SYSUTCDATETIME(), ReminderCount = 0, LastReminderAt = NULL, IsOverdue = 0'
                : '';
            $pdo->prepare(
                "UPDATE dbo.Bookings SET Status = ?, RevisionCount = RevisionCount + 1, {$noteCol} = ?,
                    UpdatedAt = SYSUTCDATETIME(){$stageSql} WHERE BookingId = ?"
            )->execute([self::STATUS_REVISION, $notes, $id]);
        } else {
            $stageSql = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt')
                ? ', StageEnteredAt = SYSUTCDATETIME()'
                : '';
            $pdo->prepare("UPDATE dbo.Bookings SET Status = ?, ManagerNotes = ?, UpdatedAt = SYSUTCDATETIME(){$stageSql} WHERE BookingId = ?")
                ->execute([self::STATUS_REVISION, $notes, $id]);
        }
        self::history($pdo, $id, $b['status'], self::STATUS_REVISION, $user['id'], $notes);
        ActivityLog::write($user['id'], $user['email'], 'booking.request_revision', 'booking', (string)$id, null);
        NotificationService::notify($b['requesterId'], 'Revision requested', 'Please revise ' . $b['ref'] . ': ' . $notes, 'booking-details.html?id=' . $id);
        return self::getById($id);
    }

    /**
     * Requester edits the WHOLE booking and resubmits it after a revision request.
     * Editable: title, category, purpose, attendees, department, venue, date, time, equipment and special requirements.
     * The same rules as a new request apply (capacity, hours, conflicts, stock, lead days).
     * Every change is documented: a status-history line, one dbo.BookingRevisions row and one row per changed field.
     */
    public static function resubmit(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        if ($b['requesterId'] !== $user['id']) {
            Response::error('Forbidden.', 403);
        }
        if ($b['status'] !== self::STATUS_REVISION) {
            Response::error('Only bookings with requested revisions can be edited.', 409);
        }

        // Merge edited fields onto the existing booking (unchanged fields keep original values).
        $editable = ['venueId', 'date', 'startTime', 'endTime', 'purpose', 'eventType', 'attendees', 'additionalRequirements'];
        $m = array_merge($b, array_intersect_key($payload, array_flip($editable)));
        $m['venueId'] = (int)($m['venueId'] ?? $b['venueId']);
        $m['attendees'] = max(1, (int)($m['attendees'] ?? $b['attendees'] ?? 1));
        $m['purpose'] = trim((string)($m['purpose'] ?? ''));
        $m['date'] = substr((string)($m['date'] ?? ''), 0, 10);
        $m['title'] = array_key_exists('title', $payload) ? self::clip(trim((string)$payload['title']), 200) : (string)($b['title'] ?? '');
        $note = self::clip(trim((string)($payload['note'] ?? $payload['reason'] ?? '')), 900);

        // Same rules as the original booking form (hours, capacity, lead days, schedule, etc.)
        $errors = self::validatePayload($m, $id, $user);
        if ($errors) {
            Response::error(reset($errors), 422, ['errors' => $errors]);
        }

        $conflict = self::findConflict(
            (int)$m['venueId'],
            $m['date'],
            self::normalizeTime($m['startTime']),
            self::normalizeTime($m['endTime']),
            $id
        );
        if ($conflict) {
            Response::error(
                'This venue is already booked, or too close to another booking, for the selected time (ref: ' . $conflict['ReferenceCode'] . ').',
                409,
                ['errors' => ['date' => 'Selected time conflicts with ' . $conflict['ReferenceCode'] . '.']]
            );
        }

        $pdo = Database::pdo();
        $reqItems = self::resolveRequirements($b, array_key_exists('requirements', $payload) ? $payload['requirements'] : null);
        $newStart = self::normalizeTime($m['startTime']);
        $newEnd = self::normalizeTime($m['endTime']);
        $stockErr = RequirementOptions::checkStock($reqItems, (int)$m['venueId'], $m['date'], $newStart, $newEnd, $id);
        if ($stockErr) {
            Response::error($stockErr, 409);
        }

        // Department (and therefore who validates it) may change too.
        $dept = self::departmentChange($pdo, $b, $payload);
        $deptId = $dept['id'];
        $role = (string)($user['role'] ?? '');
        $bypass = null;
        if ($role === 'Manager' || in_array($role, ['ReviewingOfficer', 'Administrator'], true)) {
            $mgrId = null;
            $next = self::STATUS_PENDING_HR;
        } else {
            $mgrId = $dept['changed']
                ? self::resolveDepartmentManager($pdo, $deptId, 0)
                : (self::resolveDepartmentManager($pdo, $deptId, (int)($b['departmentManagerId'] ?? 0)));
            if ($mgrId && (int)$mgrId === (int)$user['id']) {
                $mgrId = null;
            }
            if ($mgrId) {
                $next = self::STATUS_PENDING_MANAGER;
            } else {
                $next = self::STATUS_PENDING_HR;
                $bypass = 'No active department manager is assigned; manager validation was bypassed and the revised request went straight to the Reviewing Officer.';
            }
        }
        BookingWorkflow::assertTransition($b['status'], $next, 'resubmit');
        if ($next === self::STATUS_PENDING_HR && !self::eligibleDeciderIds((int)$user['id'])) {
            Response::error('No independent Reviewing Officer is available to decide this request, so it was not resubmitted. Ask an Administrator to activate another Reviewing Officer.', 409);
        }

        // What actually changes (before / after), computed from the values that are about to be written.
        $venueName = self::venueName($pdo, (int)$m['venueId']) ?? $b['venueName'];
        $before = BookingChangeService::snapshot($b);
        $after = BookingChangeService::snapshotFromValues([
            'title' => $m['title'], 'eventType' => $m['eventType'] ?? null, 'purpose' => $m['purpose'],
            'attendees' => $m['attendees'], 'department' => $dept['name'], 'venue' => $venueName,
            'date' => $m['date'], 'startTime' => $newStart, 'endTime' => $newEnd,
            'requirements' => $reqItems, 'remarks' => $m['additionalRequirements'] ?? null,
        ]);
        $changes = BookingChangeService::diff($before, $after);

        $sets = 'VenueId = ?, BookingDate = ?, StartTime = ?, EndTime = ?, Purpose = ?, EventType = ?, Attendees = ?,
                 AdditionalRequirements = ?, DepartmentId = ?, DepartmentManagerId = ?, Status = ?, UpdatedAt = SYSUTCDATETIME()';
        $params = [
            (int)$m['venueId'], $m['date'], $newStart, $newEnd, $m['purpose'], $m['eventType'] ?? null, $m['attendees'],
            isset($m['additionalRequirements']) && trim((string)$m['additionalRequirements']) !== '' ? (string)$m['additionalRequirements'] : null,
            $deptId, $mgrId ?: null, $next,
        ];
        if (self::hasColumn($pdo, 'Bookings', 'EventTitle')) {
            $sets .= ', EventTitle = ?';
            $params[] = $m['title'] !== '' ? $m['title'] : null;
        }
        if (self::hasColumn($pdo, 'Bookings', 'StageEnteredAt')) {
            $sets .= ', StageEnteredAt = SYSUTCDATETIME(), ReminderCount = 0, LastReminderAt = NULL, IsOverdue = 0, ManagerViewedAt = NULL, HrViewedAt = NULL';
            if ($next === self::STATUS_PENDING_HR && self::hasColumn($pdo, 'Bookings', 'ReachedHrAt')) {
                $sets .= ', ReachedHrAt = SYSUTCDATETIME()';
            }
        }
        if ($bypass !== null && self::hasColumn($pdo, 'Bookings', 'BypassReason')) {
            $sets .= ', BypassReason = ?';
            $params[] = $bypass;
        }

        $summary = $changes ? BookingChangeService::summarize($changes, 700) : 'details confirmed, nothing was changed';
        $reason = 'Revised and resubmitted: ' . $summary . ($note !== '' ? ' | Note to reviewer: ' . $note : '');

        $pdo->beginTransaction();
        try {
            // Re-check inside the transaction so two people cannot take the same time.
            if (self::findConflict((int)$m['venueId'], $m['date'], $newStart, $newEnd, $id)) {
                $pdo->rollBack();
                Response::error('This venue was just booked for that time. Choose another time.', 409);
            }
            $upd = $pdo->prepare("UPDATE dbo.Bookings SET {$sets} WHERE BookingId = ? AND Status = ?");
            $upd->execute(array_merge($params, [$id, self::STATUS_REVISION]));
            if ($upd->rowCount() !== 1) {
                $pdo->rollBack();
                Response::error('This booking was changed by someone else. Reload and try again.', 409);
            }
            if (array_key_exists('requirements', $payload)) {
                $pdo->prepare('DELETE FROM dbo.BookingRequirements WHERE BookingId = ?')->execute([$id]);
                RequirementOptions::attach($pdo, $id, $reqItems);
            }
            self::history($pdo, $id, self::STATUS_REVISION, $next, $user['id'], self::clip($reason, 1000));
            BookingChangeService::record($pdo, $id, BookingChangeService::TYPE_REVISION, 'Edited', $user, $note, self::STATUS_REVISION, $next, $changes);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        ActivityLog::write($user['id'], $user['email'], 'booking.resubmit', 'booking', (string)$id, [
            'ref' => $b['ref'],
            'changes' => $changes,
            'note' => $note !== '' ? $note : null,
            'nextStatus' => $next,
        ]);

        $what = $changes ? ' Changed: ' . BookingChangeService::labels($changes) . '.' : '';
        if ($mgrId && $next === self::STATUS_PENDING_MANAGER) {
            NotificationService::notify((int)$mgrId, 'Request resubmitted', self::clip($b['ref'] . ' was revised and is awaiting your validation.' . $what . ($note !== '' ? ' Note: ' . $note : ''), 900), 'booking-details.html?id=' . $id);
        }
        if ($next === self::STATUS_PENDING_HR) {
            self::notifyDeciders((int)$b['requesterId'], 'Request resubmitted', self::clip($b['ref'] . ' was revised and is awaiting final decision.' . $what . ($note !== '' ? ' Note: ' . $note : ''), 900), 'booking-details.html?id=' . $id);
        }
        return self::getById($id);
    }

    /**
     * The equipment list a booking should have after an edit, as [[optionId, name, qty], ...].
     * $requested = null keeps the current list. Items that are unchanged are kept as they are (even if the option has
     * since been switched off); only new or changed items are validated against the active options.
     */
    private static function resolveRequirements(array $b, $requested): array
    {
        $existing = [];
        foreach (($b['requirements'] ?? []) as $r) {
            $existing[(int)$r['optionId']] = [(int)$r['optionId'], $r['name'], (int)$r['quantity']];
        }
        if ($requested === null) {
            return array_values($existing);
        }
        $keep = [];
        $check = [];
        foreach ((array)$requested as $r) {
            $oid = (int)($r['optionId'] ?? 0);
            $qty = max(1, (int)($r['quantity'] ?? 1));
            if (isset($existing[$oid]) && $existing[$oid][2] === $qty) {
                $keep[$oid] = $existing[$oid];
            } else {
                $check[] = ['optionId' => $oid, 'quantity' => $qty];
            }
        }
        foreach (RequirementOptions::normalize($check) as $item) {
            $keep[$item[0]] = $item;
        }
        return array_values($keep);
    }

    /**
     * The department a booking should have after an edit.
     * @return array{id:?int,name:?string,changed:bool}
     */
    private static function departmentChange(PDO $pdo, array $b, array $payload): array
    {
        $current = isset($b['departmentId']) ? (int)$b['departmentId'] : null;
        $wanted = isset($payload['departmentId']) && (int)$payload['departmentId'] > 0 ? (int)$payload['departmentId'] : $current;
        if (!$wanted || $wanted === $current) {
            return ['id' => $current, 'name' => $b['department'] ?? null, 'changed' => false];
        }
        $q = $pdo->prepare('SELECT Name FROM dbo.Departments WHERE DepartmentId = ? AND IsActive = 1');
        $q->execute([$wanted]);
        $name = $q->fetchColumn();
        if ($name === false) {
            Response::error('The selected department is not available.', 422);
        }
        return ['id' => $wanted, 'name' => (string)$name, 'changed' => true];
    }

    private static function venueName(PDO $pdo, int $venueId): ?string
    {
        $q = $pdo->prepare('SELECT Name FROM dbo.Venues WHERE VenueId = ?');
        $q->execute([$venueId]);
        $n = $q->fetchColumn();
        return $n === false ? null : (string)$n;
    }

    public static function cancel(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        $reason = trim((string)($payload['reason'] ?? $payload['notes'] ?? ''));
        $isOwner = $b['requesterId'] === $user['id'];
        $isAdmin = $user['role'] === 'Administrator';

        if (!$isOwner && !$isAdmin) {
            Response::error('Forbidden.', 403);
        }

        $terminal = [self::STATUS_CANCELLED, self::STATUS_COMPLETED, self::STATUS_DECLINED, self::STATUS_REJECTED_MANAGER];
        if (in_array($b['status'], $terminal, true)) {
            Response::error('Booking is already closed.', 409);
        }

        if (in_array($b['status'], [self::STATUS_APPROVED, self::STATUS_RESCHEDULED], true) && $reason === '') {
            Response::error('A cancellation reason is required for approved bookings.', 422);
        }

        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE dbo.Bookings SET Status = ?, CancelReason = ?, CancelledAt = SYSUTCDATETIME(),
                CancelledByUserId = ?, UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
        )->execute([self::STATUS_CANCELLED, $reason ?: null, $user['id'], $id]);
        self::history($pdo, $id, $b['status'], self::STATUS_CANCELLED, $user['id'], $reason ?: null);

        ActivityLog::write($user['id'], $user['email'], 'booking.cancel', 'booking', (string)$id, null);
        $notify = [];
        if (in_array($b['status'], [self::STATUS_APPROVED, self::STATUS_RESCHEDULED, self::STATUS_PENDING_HR, self::STATUS_PROPOSED], true)) {
            $notify = self::eligibleDeciderIds((int)$b['requesterId']);
        }
        if ($b['departmentManagerId']) {
            $notify[] = $b['departmentManagerId'];
        }
        if (!$isOwner) {
            $notify[] = $b['requesterId'];
        }
        foreach (array_unique(array_diff($notify, [$user['id']])) as $uid) {
            NotificationService::notify((int)$uid, 'Booking cancelled', $b['ref'] . ' was cancelled.', 'booking-details.html?id=' . $id);
        }
        return self::getById($id);
    }

    // =====================================================================================
    // Competing requests + emergency override
    //
    // Business rules implemented here:
    //   * Several requests may be pending for the same slot - HR gives the final verdict.
    //   * When HR approves one, every other request that overlaps it and is waiting for HR is handled
    //     automatically: moved to the nearest free slot (setting conflict_auto_action = reschedule,
    //     declined if nothing is free) or simply declined (conflict_auto_action = decline).
    //   * A request whose manager validates it AFTER the slot is already confirmed is handled the same
    //     way straight away, so it never sits in HR's queue with a guaranteed conflict error.
    //   * HR/Admin can override an already-approved booking in an emergency (move it or cancel it).
    // =====================================================================================

    /** Handles every pending-HR request that overlaps the just-approved booking, oldest manager validation first. */
    private static function resolveCompetitors(array $winner, ?array $actor): array
    {
        $out = [];
        $taken = [];
        try {
            $ids = array_column(self::pendingCompetitors($winner), 'id');
        } catch (Throwable $e) {
            error_log('Competing-request lookup failed for booking ' . ($winner['id'] ?? '?') . ': ' . $e->getMessage());
            return [];
        }
        foreach ($ids as $loserId) {
            try {
                $r = self::autoResolve((int)$loserId, $winner, $actor, $taken);
                if ($r) {
                    $out[] = $r;
                }
            } catch (Throwable $e) {
                // One failure must never undo the approval or stop the remaining requests being handled.
                error_log('Auto-resolve failed for booking ' . $loserId . ': ' . $e->getMessage());
            }
        }
        return $out;
    }

    /**
     * Handles ONE losing request. Returns a short result array, or null when nothing was changed
     * (already decided by someone else). $taken lists slots already offered to other losers in this pass,
     * so two requests are never sent to the same alternative.
     */
    private static function autoResolve(int $loserId, array $winner, ?array $actor, array &$taken): ?array
    {
        $b = self::getById($loserId);
        $open = [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED];
        if (!$b || !in_array($b['status'], $open, true)) {
            return null;
        }
        $pdo = Database::pdo();
        $actorId = isset($actor['id']) ? (int)$actor['id'] : null;
        $actorEmail = $actor['email'] ?? null;
        $link = 'booking-details.html?id=' . $loserId;
        $why = $winner['ref'] . ' was approved for the same venue at an overlapping time';
        $rescheduleMode = Settings::get('conflict_auto_action', 'reschedule') !== 'decline';

        if ($rescheduleMode) {
            $slot = self::findAlternativeSlot($b, $taken);
            if ($slot) {
                $note = self::clip('Automatic proposal: ' . $why . '. The nearest free slot is offered instead.', 900);
                $upd = $pdo->prepare(
                    "UPDATE dbo.Bookings SET ProposedVenueId = ?, ProposedDate = ?, ProposedStartTime = ?, ProposedEndTime = ?,
                        ProposalNotes = ?, StatusBeforeProposal = ?, Status = ?, DecidedByUserId = ?, UpdatedAt = SYSUTCDATETIME()
                     WHERE BookingId = ? AND Status IN (?, ?)"
                );
                $upd->execute([
                    (int)$b['venueId'], $slot['date'], self::normalizeTime($slot['start']), self::normalizeTime($slot['end']),
                    $note, $b['status'], self::STATUS_PROPOSED, $actorId, $loserId, $open[0], $open[1],
                ]);
                if ($upd->rowCount() !== 1) {
                    return null;
                }
                $desc = 'Automatic reschedule proposal (' . $why . '). Original: ' . $b['date'] . ' ' . $b['startTime'] . '-' . $b['endTime']
                    . '; proposed: ' . $slot['date'] . ' ' . $slot['start'] . '-' . $slot['end'] . '.';
                self::history($pdo, $loserId, $b['status'], self::STATUS_PROPOSED, $actorId, self::clip($desc, 900));
                $taken[] = ['venueId' => (int)$b['venueId'], 'date' => $slot['date'], 'start' => $slot['start'], 'end' => $slot['end']];
                NotificationService::notify(
                    $b['requesterId'],
                    'New time proposed for your booking',
                    $b['ref'] . ' could not keep its requested time because ' . $why . '. A free slot was proposed instead: '
                        . $slot['date'] . ' ' . $slot['start'] . '-' . $slot['end'] . '. Please open the request to accept or reject it.',
                    $link
                );
                if ($b['departmentManagerId'] && $b['departmentManagerId'] !== $actorId) {
                    NotificationService::notify($b['departmentManagerId'], 'Booking moved automatically', $b['ref'] . ' was offered ' . $slot['date'] . ' ' . $slot['start'] . '-' . $slot['end'] . ' because ' . $why . '.', $link);
                }
                ActivityLog::write($actorId, $actorEmail, 'booking.auto_reschedule', 'booking', (string)$loserId, [
                    'winner' => $winner['ref'], 'proposed' => $slot,
                ]);
                return ['id' => $loserId, 'ref' => $b['ref'], 'outcome' => 'rescheduled',
                        'date' => $slot['date'], 'startTime' => $slot['start'], 'endTime' => $slot['end']];
            }
        }

        $reason = 'Automatically declined: ' . $why . '.'
            . ($rescheduleMode ? ' No free alternative slot was found in the next ' . self::AUTO_SEARCH_DAYS . ' days.' : '');
        $reason = self::clip($reason, 900);
        $upd = $pdo->prepare(
            "UPDATE dbo.Bookings SET Status = ?, DeclineReason = ?, HrNotes = ?, DecidedAt = SYSUTCDATETIME(),
                DecidedByUserId = ?, UpdatedAt = SYSUTCDATETIME()
             WHERE BookingId = ? AND Status IN (?, ?)"
        );
        $upd->execute([self::STATUS_DECLINED, $reason, $reason, $actorId, $loserId, $open[0], $open[1]]);
        if ($upd->rowCount() !== 1) {
            return null;
        }
        self::history($pdo, $loserId, $b['status'], self::STATUS_DECLINED, $actorId, $reason);
        NotificationService::notify($b['requesterId'], 'Booking declined', $b['ref'] . ' was declined. ' . $reason, $link);
        if ($b['departmentManagerId'] && $b['departmentManagerId'] !== $actorId) {
            NotificationService::notify($b['departmentManagerId'], 'Booking declined automatically', $b['ref'] . ': ' . $reason, $link);
        }
        ActivityLog::write($actorId, $actorEmail, 'booking.auto_decline', 'booking', (string)$loserId, ['winner' => $winner['ref']]);
        return ['id' => $loserId, 'ref' => $b['ref'], 'outcome' => 'declined'];
    }

    /**
     * Nearest free slot for a booking: same venue and length, closest to the original start time on the same day,
     * then the following days. Every candidate must pass the normal booking rules (hours, capacity, venue status,
     * conflicts, equipment stock). $avoid lists extra ranges that must stay free (slots already offered to others).
     * Returns ['date' => 'Y-m-d', 'start' => 'HH:MM', 'end' => 'HH:MM'] or null.
     */
    private static function findAlternativeSlot(array $b, array $avoid = []): ?array
    {
        $step = self::stepMinutes();
        $buffer = self::bufferMinutes();
        $origStart = self::toMinutes($b['startTime']);
        $origEnd = self::toMinutes($b['endTime']);
        $open = self::toMinutes((string)Settings::get('operating_hours_start', '08:00'));
        $close = self::toMinutes((string)Settings::get('operating_hours_end', '17:00'));
        if ($origStart === null || $origEnd === null || $open === null || $close === null) {
            return null;
        }
        $dur = $origEnd - $origStart;
        if ($dur <= 0 || $dur > ($close - $open)) {
            return null;
        }

        $starts = [];
        $first = (int)(ceil($open / $step) * $step);
        for ($s = $first; $s + $dur <= $close; $s += $step) {
            $starts[] = $s;
        }
        // Closest to the original start first; on a tie prefer the later slot.
        usort($starts, static function (int $x, int $y) use ($origStart): int {
            $dx = abs($x - $origStart);
            $dy = abs($y - $origStart);
            return $dx === $dy ? $y <=> $x : $dx <=> $dy;
        });

        $fmt = static fn(int $m): string => sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
        $reqs = array_map(
            static fn($r) => [$r['optionId'], $r['name'], $r['quantity']],
            $b['requirements'] ?? RequirementOptions::forBooking((int)$b['id'])
        );

        for ($d = 0; $d < self::AUTO_SEARCH_DAYS; $d++) {
            $date = date('Y-m-d', strtotime($b['date'] . " +{$d} days"));
            foreach ($starts as $s) {
                $e = $s + $dur;
                $blocked = false;
                foreach ($avoid as $t) {
                    if ((int)$t['venueId'] === (int)$b['venueId'] && $t['date'] === $date) {
                        $ts = self::toMinutes($t['start']);
                        $te = self::toMinutes($t['end']);
                        if ($ts !== null && $te !== null && $s < $te + $buffer && $e > $ts - $buffer) {
                            $blocked = true;
                            break;
                        }
                    }
                }
                if ($blocked) {
                    continue;
                }
                $candidate = array_merge($b, ['date' => $date, 'startTime' => $fmt($s), 'endTime' => $fmt($e)]);
                if (self::validatePayload($candidate, (int)$b['id'])) {
                    continue; // fails hours / rules / venue status / conflict
                }
                if ($reqs && RequirementOptions::checkStock($reqs, (int)$b['venueId'], $date, self::normalizeTime($fmt($s)), self::normalizeTime($fmt($e)), (int)$b['id'])) {
                    continue; // equipment not available then
                }
                return ['date' => $date, 'start' => $fmt($s), 'end' => $fmt($e)];
            }
        }
        return null;
    }

    /** Other requests waiting for HR that overlap this booking (buffer included), earliest manager validation first. */
    private static function pendingCompetitors(array $b): array
    {
        $buffer = self::bufferMinutes();
        $stmt = Database::pdo()->prepare(
            "SELECT b.BookingId, b.ReferenceCode, COALESCE(b.ReachedHrAt, b.ValidatedAt, b.CreatedAt) AS QueuedAt, b.Status, u.FullName AS RequesterName
             FROM dbo.Bookings b
             INNER JOIN dbo.Users u ON u.UserId = b.RequesterUserId
             WHERE b.VenueId = ? AND b.BookingDate = ? AND b.BookingId <> ?
               AND b.Status IN (?, ?)
               AND b.StartTime < ? AND b.EndTime > ?
             ORDER BY COALESCE(b.ValidatedAt, b.CreatedAt), b.BookingId"
        );
        $stmt->execute([
            (int)$b['venueId'], $b['date'], (int)$b['id'],
            self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED,
            self::shiftTime($b['endTime'], $buffer), self::shiftTime($b['startTime'], -$buffer),
        ]);
        return array_map(static function ($r) {
            return [
                'id' => (int)$r['BookingId'],
                'ref' => $r['ReferenceCode'],
                'requesterName' => $r['RequesterName'],
                'status' => $r['Status'],
                'queuedAt' => self::fmtStamp($r['QueuedAt'] ?? null),
            ];
        }, $stmt->fetchAll());
    }

    /**
     * A booking that really holds its slot: Approved / Rescheduled, or an approved booking with an open reschedule
     * proposal. (A pending request that merely received a proposal does not count.) Buffer applies like findConflict().
     */
    private static function findConfirmedConflict(int $venueId, string $date, string $start, string $end, ?int $excludeId = null): ?array
    {
        $buffer = self::bufferMinutes();
        $sql = "SELECT TOP 1 BookingId, ReferenceCode, StartTime, EndTime, Status
                FROM dbo.Bookings
                WHERE VenueId = ? AND BookingDate = ?
                  AND (Status IN (?, ?) OR (Status = ? AND StatusBeforeProposal IN (?, ?)))
                  AND StartTime < ? AND EndTime > ?";
        $bind = [
            $venueId, $date,
            self::STATUS_APPROVED, self::STATUS_RESCHEDULED,
            self::STATUS_PROPOSED, self::STATUS_APPROVED, self::STATUS_RESCHEDULED,
            self::shiftTime($end, $buffer), self::shiftTime($start, -$buffer),
        ];
        if ($excludeId) {
            $sql .= ' AND BookingId <> ?';
            $bind[] = $excludeId;
        }
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($bind);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** For HR before they approve: which other requests would be affected, and who was validated first. */
    public static function competingFor(int $id): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        $list = self::pendingCompetitors($b);
        $mine = $b['hrQueuedAt'];
        foreach ($list as &$c) {
            $c['validatedFirst'] = $c['queuedAt'] !== null && ($mine === null || $c['queuedAt'] < $mine);
        }
        unset($c);
        $held = self::findConfirmedConflict((int)$b['venueId'], $b['date'], $b['startTime'], $b['endTime'], $id);
        return [
            'competing' => $list,
            'heldBy' => $held ? ['id' => (int)$held['BookingId'], 'ref' => $held['ReferenceCode']] : null,
            'action' => Settings::get('conflict_auto_action', 'reschedule') === 'decline' ? 'decline' : 'reschedule',
        ];
    }

    /**
     * Emergency: a Reviewing Officer / Administrator needs the venue now and an approved booking is in the way.
     *
     * mode = 'cancel' -> the booking is cancelled at once.
     * mode = 'edit'   -> (alias 'reschedule') the WHOLE booking can be changed at once, with no need for the requester to
     *                    accept: venue, date, time, title, category, purpose, attendees, department, equipment and special
     *                    requirements. Send only what should change, or everything; what actually differs is detected and
     *                    documented. Send autoSlot = true (or none of the fields) to move it to the nearest free slot.
     *
     * A written reason is mandatory; the requester and the department manager are notified; everything is logged:
     * a status-history line, one dbo.BookingRevisions row and one row per changed field.
     */
    public static function emergencyOverride(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        $reason = trim((string)($payload['reason'] ?? ''));
        if ($reason === '') {
            Response::error('A reason is required for an emergency override.', 422);
        }
        if (strlen($reason) > 500) {
            Response::error('Please keep the reason under 500 characters.', 422);
        }
        if ($b['requesterId'] === $user['id']) {
            Response::error('This is your own booking - cancel it instead of overriding it.', 403);
        }

        $pdo = Database::pdo();
        $holds = in_array($b['status'], [self::STATUS_APPROVED, self::STATUS_RESCHEDULED], true);
        $statusBeforeProposal = null;
        if ($b['status'] === self::STATUS_PROPOSED) {
            $q = $pdo->prepare('SELECT StatusBeforeProposal FROM dbo.Bookings WHERE BookingId = ?');
            $q->execute([$id]);
            $statusBeforeProposal = (string)$q->fetchColumn();
            $holds = in_array($statusBeforeProposal, [self::STATUS_APPROVED, self::STATUS_RESCHEDULED], true);
        }
        if (!$holds) {
            Response::error('Only confirmed (approved or rescheduled) bookings can be overridden. Use Decline for requests that are still pending.', 409);
        }
        if (($b['phase'] ?? null) === 'done') {
            Response::error('This booking has already ended.', 409);
        }

        $mode = in_array(($payload['mode'] ?? 'cancel'), ['reschedule', 'edit'], true) ? 'edit' : 'cancel';
        // Older clients described the officer's own booking with purpose / attendees. Those two names are now also
        // booking fields, so they only keep the old meaning when takePurpose is absent.
        $legacyTake = !empty($payload['takeOver']) && !isset($payload['takePurpose']);
        $edit = $payload;
        if ($legacyTake) {
            unset($edit['purpose'], $edit['attendees']);
        }
        $note = self::clip('Emergency override by ' . $user['role'] . ': ' . $reason, 900);
        $live = [self::STATUS_APPROVED, self::STATUS_RESCHEDULED, self::STATUS_PROPOSED];
        $link = 'booking-details.html?id=' . $id;
        $clearProposal = 'ProposedVenueId = NULL, ProposedDate = NULL, ProposedStartTime = NULL, ProposedEndTime = NULL, ProposalNotes = NULL, StatusBeforeProposal = NULL';

        // Optional: the officer also books the freed time for themselves in the same step, so nobody can grab the
        // slot between the override and the emergency booking (their bookings are confirmed immediately).
        $takePayload = null;
        if (!empty($payload['takeOver'])) {
            $takePurpose = trim((string)($legacyTake || $mode === 'cancel' ? ($payload['takePurpose'] ?? $payload['purpose'] ?? '') : ($payload['takePurpose'] ?? '')));
            if ($takePurpose === '') {
                Response::error('Describe what the venue is needed for (purpose) to book it for yourself.', 422);
            }
            $takePayload = [
                'venueId' => (int)$b['venueId'], 'date' => $b['date'], 'startTime' => $b['startTime'], 'endTime' => $b['endTime'],
                'purpose' => self::clip($takePurpose, 500), 'attendees' => max(1, (int)($payload['takeAttendees'] ?? ($legacyTake || $mode === 'cancel' ? ($payload['attendees'] ?? 1) : 1))),
                'requirements' => [],
            ];
            // The booking being overridden is ignored for the conflict check, because it is about to leave this slot.
            $preErrors = self::validatePayload($takePayload, $id, $user);
            if ($preErrors) {
                Response::error(reset($preErrors), 422, ['errors' => $preErrors]);
            }
        }

        // ------------------------------------------------------------------ cancel
        if ($mode === 'cancel') {
            $pdo->beginTransaction();
            try {
                $upd = $pdo->prepare(
                    "UPDATE dbo.Bookings SET Status = ?, CancelReason = ?, CancelledAt = SYSUTCDATETIME(), CancelledByUserId = ?,
                        HrNotes = ?, {$clearProposal}, UpdatedAt = SYSUTCDATETIME()
                     WHERE BookingId = ? AND Status IN (?, ?, ?)"
                );
                $upd->execute([
                    self::STATUS_CANCELLED, self::clip('Emergency override: ' . $reason, 900), $user['id'], $note,
                    $id, $live[0], $live[1], $live[2],
                ]);
                if ($upd->rowCount() !== 1) {
                    $pdo->rollBack();
                    Response::error('This booking was changed by someone else. Reload and try again.', 409);
                }
                self::history($pdo, $id, $b['status'], self::STATUS_CANCELLED, $user['id'], self::clip('EMERGENCY OVERRIDE - cancelled. Reason: ' . $reason, 900));
                BookingChangeService::record($pdo, $id, BookingChangeService::TYPE_OVERRIDE, 'Cancelled', $user, $reason, $b['status'], self::STATUS_CANCELLED, []);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $msg = $b['ref'] . ' was cancelled because the venue is needed urgently. Reason: ' . $reason;
            $title = 'Booking cancelled (emergency)';
            $logChanges = [];
        } else {
            // -------------------------------------------------------------- edit the whole booking
            $sched = array_filter(['date', 'startTime', 'endTime'], static fn($k) => isset($edit[$k]) && trim((string)$edit[$k]) !== '');
            if ($sched && count($sched) !== 3) {
                Response::error('Fill in the date, start and end time together, or leave all three out.', 422);
            }
            $fieldKeys = ['venueId', 'date', 'startTime', 'endTime', 'title', 'eventType', 'purpose', 'attendees', 'departmentId', 'additionalRequirements', 'requirements'];
            $given = array_intersect_key($edit, array_flip($fieldKeys));
            $auto = !empty($edit['autoSlot']) || !$given;   // nothing to edit = move to the nearest free slot (original behaviour)

            $new = [
                'venueId' => isset($edit['venueId']) && (int)$edit['venueId'] > 0 ? (int)$edit['venueId'] : (int)$b['venueId'],
                'date' => $sched ? substr((string)$edit['date'], 0, 10) : $b['date'],
                'startTime' => $sched ? substr((string)$edit['startTime'], 0, 5) : $b['startTime'],
                'endTime' => $sched ? substr((string)$edit['endTime'], 0, 5) : $b['endTime'],
                'title' => array_key_exists('title', $edit) ? self::clip(trim((string)$edit['title']), 200) : (string)($b['title'] ?? ''),
                'eventType' => array_key_exists('eventType', $edit) ? (trim((string)$edit['eventType']) ?: null) : ($b['eventType'] ?? null),
                'purpose' => array_key_exists('purpose', $edit) ? trim((string)$edit['purpose']) : (string)$b['purpose'],
                'attendees' => array_key_exists('attendees', $edit) ? max(1, (int)$edit['attendees']) : (int)$b['attendees'],
                'additionalRequirements' => array_key_exists('additionalRequirements', $edit)
                    ? (trim((string)$edit['additionalRequirements']) !== '' ? trim((string)$edit['additionalRequirements']) : null)
                    : ($b['additionalRequirements'] ?? null),
            ];
            if ($auto) {
                // Nearest free slot at the original venue, keeping well away from the time the officer is about to use.
                $found = self::findAlternativeSlot($b, [[
                    'venueId' => (int)$b['venueId'], 'date' => $b['date'], 'start' => $b['startTime'], 'end' => $b['endTime'],
                ]]);
                if (!$found) {
                    Response::error('No free slot was found in the next ' . self::AUTO_SEARCH_DAYS . ' days. Pick a time manually or cancel the booking.', 409);
                }
                $new['venueId'] = (int)$b['venueId'];
                $new['date'] = $found['date'];
                $new['startTime'] = $found['start'];
                $new['endTime'] = $found['end'];
            }

            $slotChanged = $new['venueId'] !== (int)$b['venueId'] || $new['date'] !== $b['date']
                || self::normalizeTime($new['startTime']) !== self::normalizeTime($b['startTime'])
                || self::normalizeTime($new['endTime']) !== self::normalizeTime($b['endTime']);

            if ($takePayload && !$slotChanged) {
                Response::error('To book this time for yourself, move the booking to another time or venue first (or cancel it).', 422);
            }
            if ($takePayload && $new['venueId'] === (int)$b['venueId'] && $new['date'] === $b['date']) {
                $ns = self::toMinutes($new['startTime']);
                $ne = self::toMinutes($new['endTime']);
                $os = self::toMinutes($b['startTime']);
                $oe = self::toMinutes($b['endTime']);
                $buf = self::bufferMinutes();
                if ($ns !== null && $ne !== null && $os !== null && $oe !== null && $ns < $oe + $buf && $ne > $os - $buf) {
                    Response::error('The new time overlaps the time you want to use yourself. Choose a different time.', 422);
                }
            }

            $merged = array_merge($b, $new);
            $errors = self::validatePayload($merged, $id);
            if (!$slotChanged) {
                // The slot is already held by this very booking; only check the parts of the edit that are new.
                foreach (['date', 'startTime', 'endTime', 'schedule', 'conflict'] as $k) {
                    unset($errors[$k]);
                }
            }
            if ($errors) {
                Response::error(reset($errors), 422, ['errors' => $errors]);
            }

            $reqItems = self::resolveRequirements($b, array_key_exists('requirements', $edit) ? $edit['requirements'] : null);
            $dept = self::departmentChange($pdo, $b, $edit);
            $mgrId = $b['departmentManagerId'] ?? null;
            if ($dept['changed']) {
                $mgrId = self::resolveDepartmentManager($pdo, $dept['id'], 0);
                if ($mgrId && (int)$mgrId === (int)$b['requesterId']) {
                    $mgrId = null;
                }
            }

            $venueName = $new['venueId'] === (int)$b['venueId'] ? $b['venueName'] : (self::venueName($pdo, $new['venueId']) ?? $b['venueName']);
            $before = BookingChangeService::snapshot($b);
            $after = BookingChangeService::snapshotFromValues([
                'title' => $new['title'], 'eventType' => $new['eventType'], 'purpose' => $new['purpose'], 'attendees' => $new['attendees'],
                'department' => $dept['name'], 'venue' => $venueName, 'date' => $new['date'],
                'startTime' => $new['startTime'], 'endTime' => $new['endTime'],
                'requirements' => $reqItems, 'remarks' => $new['additionalRequirements'],
            ]);
            $changes = BookingChangeService::diff($before, $after);
            if (!$changes) {
                Response::error('Nothing was changed. Edit at least one detail, or cancel the booking instead.', 422);
            }
            $slotChanged = BookingChangeService::touchesSlot($changes);
            $newStatus = $slotChanged
                ? self::STATUS_RESCHEDULED
                : ($b['status'] === self::STATUS_PROPOSED ? ($statusBeforeProposal ?: self::STATUS_APPROVED) : $b['status']);
            $summary = BookingChangeService::summarize($changes, 700);

            $pdo->beginTransaction();
            try {
                if ($slotChanged && self::findConflict($new['venueId'], $new['date'], $new['startTime'], $new['endTime'], $id)) {
                    $pdo->rollBack();
                    Response::error('The new time is no longer free. Choose another time.', 409);
                }
                $stockErr = RequirementOptions::checkStock($reqItems, $new['venueId'], $new['date'], self::normalizeTime($new['startTime']), self::normalizeTime($new['endTime']), $id);
                if ($stockErr) {
                    $pdo->rollBack();
                    Response::error(($slotChanged ? 'Cannot move there: ' : 'Cannot change the equipment: ') . $stockErr, 409);
                }
                $sets = 'VenueId = ?, BookingDate = ?, StartTime = ?, EndTime = ?, Purpose = ?, EventType = ?, Attendees = ?,
                         AdditionalRequirements = ?, DepartmentId = ?, DepartmentManagerId = ?, Status = ?';
                $params = [
                    $new['venueId'], $new['date'], self::normalizeTime($new['startTime']), self::normalizeTime($new['endTime']),
                    $new['purpose'], $new['eventType'], $new['attendees'], $new['additionalRequirements'],
                    $dept['id'], $mgrId ?: null, $newStatus,
                ];
                if ($slotChanged) {
                    // Moving the booking is a decision by the officer (as before). A smaller edit leaves the original
                    // approval (who / when / note) untouched; the change log below records the override.
                    $sets .= ', HrNotes = ?, DecidedAt = SYSUTCDATETIME(), DecidedByUserId = ?';
                    array_push($params, $note, $user['id']);
                }
                if (self::hasColumn($pdo, 'Bookings', 'EventTitle')) {
                    $sets .= ', EventTitle = ?';
                    $params[] = $new['title'] !== '' ? $new['title'] : null;
                }
                $upd = $pdo->prepare(
                    "UPDATE dbo.Bookings SET {$sets}, {$clearProposal}, UpdatedAt = SYSUTCDATETIME()
                     WHERE BookingId = ? AND Status IN (?, ?, ?)"
                );
                $upd->execute(array_merge($params, [$id, $live[0], $live[1], $live[2]]));
                if ($upd->rowCount() !== 1) {
                    $pdo->rollBack();
                    Response::error('This booking was changed by someone else. Reload and try again.', 409);
                }
                if (array_key_exists('requirements', $edit)) {
                    $pdo->prepare('DELETE FROM dbo.BookingRequirements WHERE BookingId = ?')->execute([$id]);
                    RequirementOptions::attach($pdo, $id, $reqItems);
                }
                self::history($pdo, $id, $b['status'], $newStatus, $user['id'],
                    self::clip('EMERGENCY OVERRIDE - ' . ($slotChanged ? 'moved / edited' : 'edited') . ': ' . $summary . ' | Reason: ' . $reason, 1000));
                BookingChangeService::record($pdo, $id, BookingChangeService::TYPE_OVERRIDE, $slotChanged ? 'Moved' : 'Edited', $user, $reason, $b['status'], $newStatus, $changes);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }
            $msg = $b['ref'] . ' was ' . ($slotChanged ? 'moved and updated' : 'updated') . ' because the venue is needed urgently. Changes: ' . $summary . ' Reason: ' . $reason;
            $title = $slotChanged ? 'Booking moved (emergency)' : 'Booking updated (emergency)';
            $logChanges = $changes;
        }

        ActivityLog::write($user['id'], $user['email'], 'booking.emergency_override', 'booking', (string)$id, [
            'ref' => $b['ref'], 'mode' => $mode, 'reason' => $reason, 'changes' => $logChanges,
        ]);
        NotificationService::notify($b['requesterId'], $title, self::clip($msg, 900), $link);
        if ($b['departmentManagerId'] && $b['departmentManagerId'] !== $user['id']) {
            NotificationService::notify($b['departmentManagerId'], $title, self::clip($msg, 900), $link);
        }

        $result = self::getById($id);
        if ($takePayload) {
            $mine = self::create($user, $takePayload + [
                'bypassReason' => self::clip('Emergency override of ' . $b['ref'] . ': ' . $reason, 500),
            ]);
            $result['takeOverBooking'] = ['id' => $mine['id'] ?? null, 'ref' => $mine['ref'] ?? null, 'status' => $mine['status'] ?? null];
        }
        return $result;
    }

    /** Adds 'competing' (other pending-HR requests that overlap) and 'firstInLine' to rows HR is about to decide on. */
    private static function annotateCompeting(array $rows): array
    {
        $open = [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED];
        $hasPending = false;
        foreach ($rows as $r) {
            if (in_array($r['status'], $open, true)) {
                $hasPending = true;
                break;
            }
        }
        if (!$hasPending) {
            return $rows;
        }
        $stmt = Database::pdo()->prepare(
            "SELECT BookingId, ReferenceCode, VenueId, BookingDate, StartTime, EndTime, COALESCE(ValidatedAt, CreatedAt) AS QueuedAt
             FROM dbo.Bookings WHERE Status IN (?, ?) AND BookingDate >= ?"
        );
        $stmt->execute([$open[0], $open[1], date('Y-m-d')]);
        $all = [];
        foreach ($stmt->fetchAll() as $o) {
            $all[] = [
                'id' => (int)$o['BookingId'], 'ref' => $o['ReferenceCode'], 'venueId' => (int)$o['VenueId'],
                'date' => self::fmtDate($o['BookingDate']),
                'start' => (int)self::toMinutes(self::fmtTime($o['StartTime'])),
                'end' => (int)self::toMinutes(self::fmtTime($o['EndTime'])),
                'queuedAt' => self::fmtStamp($o['QueuedAt'] ?? null),
            ];
        }
        $buffer = self::bufferMinutes();
        foreach ($rows as &$r) {
            if (!in_array($r['status'], $open, true)) {
                continue;
            }
            $rs = (int)self::toMinutes($r['startTime']);
            $re = (int)self::toMinutes($r['endTime']);
            $r['competing'] = [];
            $first = true;
            foreach ($all as $o) {
                if ($o['id'] === $r['id'] || $o['venueId'] !== $r['venueId'] || $o['date'] !== $r['date']) {
                    continue;
                }
                if ($o['start'] < $re + $buffer && $o['end'] > $rs - $buffer) {
                    $r['competing'][] = ['id' => $o['id'], 'ref' => $o['ref'], 'queuedAt' => $o['queuedAt']];
                    $earlier = $o['queuedAt'] !== null && ($r['hrQueuedAt'] === null || $o['queuedAt'] < $r['hrQueuedAt']);
                    $tie = $o['queuedAt'] === $r['hrQueuedAt'] && $o['id'] < $r['id'];
                    if ($earlier || $tie) {
                        $first = false;
                    }
                }
            }
            $r['firstInLine'] = $first;
        }
        unset($r);
        return $rows;
    }

    private static function clip(string $s, int $max): string
    {
        if (function_exists('mb_substr')) {
            return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
        }
        return strlen($s) > $max ? substr($s, 0, $max - 1) . '...' : $s;
    }

    /**
     * Append an audit row. Always store a clear reason so investigators can reconstruct the process.
     * $by = null means system/automated action.
     */
    private static function history(PDO $pdo, int $bookingId, ?string $from, string $to, ?int $by, ?string $reason): void
    {
        $reason = $reason !== null && $reason !== '' ? self::clip((string)$reason, 1000) : null;
        if ($reason === null) {
            if ($from === null) {
                $reason = "Created with status \"{$to}\"";
            } elseif ($by === null) {
                $reason = "System transition from \"{$from}\" to \"{$to}\"";
            } else {
                $reason = "Status changed from \"{$from}\" to \"{$to}\"";
            }
        }
        $pdo->prepare(
            "INSERT INTO dbo.BookingStatusHistory (BookingId, FromStatus, ToStatus, ChangedByUserId, Reason)
             VALUES (?, ?, ?, ?, ?)"
        )->execute([$bookingId, $from, $to, $by, $reason]);
    }

    private static function nextReference(PDO $pdo): string
    {
        $year = date('Y');
        $stmt = $pdo->query("SELECT ISNULL(MAX(CAST(RIGHT(ReferenceCode, 4) AS INT)), 0) FROM dbo.Bookings WITH (UPDLOCK, HOLDLOCK) WHERE ReferenceCode LIKE 'VB-{$year}-%'");
        $n = (int)$stmt->fetchColumn() + 1;
        return sprintf('VB-%s-%04d', $year, $n);
    }

    private static function toMinutes($t): ?int
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})/', (string)$t, $m)) {
            return null;
        }
        return (int)$m[1] * 60 + (int)$m[2];
    }

    /** Employees and Managers must book N days ahead; HR/Admin create official bookings and are exempt. */
    public static function leadDaysFor(?array $user): int
    {
        if (!$user || in_array($user['role'] ?? '', ['ReviewingOfficer', 'ReviewingOfficer', 'Administrator'], true)) {
            return 0;
        }
        return max(0, Settings::int('booking_lead_days', 2));
    }

    public static function bufferMinutes(): int
    {
        return max(0, Settings::int('booking_buffer_minutes', 30));
    }

    public static function stepMinutes(): int
    {
        $s = Settings::int('slot_step_minutes', 30);
        return $s === 60 ? 60 : 30;
    }

    /** "HH:MM[:SS]" shifted by $minutes, clamped to the same day, returned as HH:MM:SS. */
    private static function shiftTime(string $t, int $minutes): string
    {
        $m = self::toMinutes($t) ?? 0;
        $m = max(0, min(24 * 60 - 1, $m + $minutes));
        return sprintf('%02d:%02d:00', intdiv($m, 60), $m % 60);
    }

    /**
     * Calendar data for one venue: booking rules + the blocked time ranges.
     * Deliberately exposes no purpose / requester names (any employee can call it).
     */
    public static function availability(int $venueId, string $from, string $to, array $user, ?int $excludeBookingId = null): array
    {
        self::completePast();
        $re = '/^\d{4}-\d{2}-\d{2}$/';
        if (!preg_match($re, $from) || !preg_match($re, $to) || $to < $from) {
            Response::error('Invalid date range.', 422);
        }
        if ((strtotime($to) - strtotime($from)) > 62 * 86400) {
            Response::error('Date range too large (max 62 days).', 422);
        }

        $lead = self::leadDaysFor($user);
        $window = (int)(Settings::get('booking_window_days', '90') ?: 90);
        $config = [
            'minDate'       => date('Y-m-d', strtotime("today +{$lead} days")),
            'maxDate'       => date('Y-m-d', strtotime("today +{$window} days")),
            'today'         => date('Y-m-d'),
            'leadDays'      => $lead,
            'bufferMinutes' => self::bufferMinutes(),
            'stepMinutes'   => self::stepMinutes(),
            'minDuration'   => (int)(Settings::get('min_duration_minutes', '30') ?: 30),
            'maxDuration'   => (int)(Settings::get('max_duration_minutes', '480') ?: 480),
            'opens'         => Settings::get('operating_hours_start', '08:00'),
            'closes'        => Settings::get('operating_hours_end', '17:00'),
        ];

        $statuses = self::blockingStatuses(Settings::get('overlap_include_pending', '0') === '1');
        $ph = implode(',', array_fill(0, count($statuses), '?'));
        $pdo = Database::pdo();
        $titleCol = self::hasColumn($pdo, 'Bookings', 'EventTitle') ? 'EventTitle' : 'NULL';
        $stmt = $pdo->prepare(
            "SELECT BookingId, ReferenceCode, Purpose, {$titleCol} AS EventTitle, Status, BookingDate, StartTime, EndTime, RequesterUserId
             FROM dbo.Bookings
             WHERE VenueId = ? AND BookingDate BETWEEN ? AND ? AND Status IN ($ph)
             ORDER BY BookingDate, StartTime"
        );
        $stmt->execute(array_merge([$venueId, $from, $to], $statuses));
        // Everyone sees that a slot is taken; only the owner and people who can view all bookings see which booking.
        $seeAll = Permissions::can($user, 'booking.view_all');
        $blocks = [];
        foreach ($stmt->fetchAll() as $r) {
            $mine = (int)$r['RequesterUserId'] === (int)$user['id'];
            // While someone edits a booking, its own slot must not count as taken. Only the owner and people who may
            // see every booking can use this, so it cannot be used to probe other people's bookings.
            if ($excludeBookingId !== null && (int)$r['BookingId'] === $excludeBookingId && ($mine || $seeAll)) {
                continue;
            }
            $row = [
                'date'  => self::fmtDate($r['BookingDate']),
                'start' => self::fmtTime($r['StartTime']),
                'end'   => self::fmtTime($r['EndTime']),
                'mine'  => $mine,
                'kind'  => 'booking',
            ];
            if ($mine || $seeAll) {
                $row['id'] = (int)$r['BookingId'];
                $row['ref'] = $r['ReferenceCode'];
                $row['title'] = trim((string)($r['EventTitle'] ?? '')) !== '' ? $r['EventTitle'] : $r['Purpose'];
                $row['status'] = $r['Status'];
            }
            $blocks[] = $row;
        }

        // Pending requests do not hold a slot, but the requester should know someone else has asked for it.
        $pending = [];
        if (Settings::get('overlap_include_pending', '0') !== '1') {
            $ps = [self::STATUS_PENDING_MANAGER, self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED];
            $pph = implode(',', array_fill(0, count($ps), '?'));
            $pst = $pdo->prepare(
                "SELECT BookingDate, StartTime, EndTime, RequesterUserId FROM dbo.Bookings
                 WHERE VenueId = ? AND BookingDate BETWEEN ? AND ? AND Status IN ($pph) ORDER BY BookingDate, StartTime"
            );
            $pst->execute(array_merge([$venueId, $from, $to], $ps));
            foreach ($pst->fetchAll() as $r) {
                $pending[] = [
                    'date'  => self::fmtDate($r['BookingDate']),
                    'start' => self::fmtTime($r['StartTime']),
                    'end'   => self::fmtTime($r['EndTime']),
                    'mine'  => (int)$r['RequesterUserId'] === (int)$user['id'],
                    'kind'  => 'pending',
                ];
            }
        }

        // The venue's own operating hours / closed days / blocked periods (same rules the booking check enforces).
        $days = [];
        for ($d = $from; $d <= $to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $days[$d] = VenueScheduleService::dayRules($venueId, $d, substr((string)$config['opens'], 0, 5), substr((string)$config['closes'], 0, 5));
        }
        $blackouts = VenueScheduleService::blackoutBlocks($venueId, $from, $to);

        return ['config' => $config, 'blocks' => $blocks, 'pending' => $pending, 'days' => $days, 'blackouts' => $blackouts];
    }

    private static function normalizeTime(string $t): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', $t, $m)) {
            return sprintf('%02d:%02d:00', (int)$m[1], (int)$m[2]);
        }
        return $t;
    }

    /** User ids that should receive final-approval work (FinalValidator + HR roles, or appointed ids). */
    public static function finalValidatorUserIds(): array
    {
        require_once __DIR__ . '/Auth.php';
        // Union of FinalValidator and legacy HR role accounts (both retain decision rights)
        $ids = array_values(array_unique(array_merge(
            self::usersByRole('ReviewingOfficer'),
            self::usersByRole('ReviewingOfficer')
        )));
        // Also include any explicitly appointed user ids from settings
        $extra = Auth::finalValidatorIds();
        if ($extra) {
            $pdo = Database::pdo();
            $placeholders = implode(',', array_fill(0, count($extra), '?'));
            $st = $pdo->prepare("SELECT UserId FROM dbo.Users WHERE IsActive = 1 AND UserId IN ($placeholders)");
            $st->execute($extra);
            foreach (array_map('intval', array_column($st->fetchAll(), 'UserId')) as $uid) {
                if (!in_array($uid, $ids, true)) {
                    $ids[] = $uid;
                }
            }
        }
        return $ids;
    }

    /**
     * Who may take the FINAL decision on a booking requested by $requesterId.
     *  - Reviewing Officers (role, or user ids appointed in Settings), never the requester.
     *  - Administrators are NOT final deciders by default. Only when no other Reviewing Officer exists is another
     *    Administrator used as the independent-review fallback (still never the requester).
     * An empty list means nobody independent is available; callers must say so clearly instead of approving
     * silently or leaving the request stuck.
     */
    public static function eligibleDeciderIds(int $requesterId, ?array $reviewers = null, ?array $admins = null): array
    {
        $reviewers = $reviewers ?? self::finalValidatorUserIds();
        $ids = array_values(array_diff(array_map('intval', $reviewers), [$requesterId]));
        if ($ids) {
            return $ids;
        }
        $admins = $admins ?? self::usersByRole('Administrator');
        return array_values(array_diff(array_map('intval', $admins), [$requesterId]));
    }

    public static function canDecide(array $user, array $booking): bool
    {
        return in_array((int)$user['id'], self::eligibleDeciderIds((int)$booking['requesterId']), true);
    }

    /** Backend gate for approve / decline / reschedule at the final-review stage. */
    private static function requireDecider(array $user, array $booking, string $verb): void
    {
        if ((int)$booking['requesterId'] === (int)$user['id']) {
            Response::error("You cannot {$verb} your own request. An independent Reviewing Officer must decide.", 403);
        }
        if (!self::canDecide($user, $booking)) {
            Response::error("Only a Reviewing Officer can {$verb} a booking request.", 403);
        }
    }

    /** Tell everyone who may take the final decision (never the requester). */
    private static function notifyDeciders(int $requesterId, string $title, string $message, string $link): void
    {
        foreach (self::eligibleDeciderIds($requesterId) as $uid) {
            NotificationService::notify($uid, $title, $message, $link);
        }
    }

    /** What the logged-in user may do with this booking. The frontend renders buttons from this, not from guesses. */
    public static function actionsFor(array $user, array $b): array
    {
        $uid = (int)$user['id'];
        $isOwner = (int)$b['requesterId'] === $uid;
        $status = $b['status'];
        $atFinal = in_array($status, [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED], true);
        $deciders = self::eligibleDeciderIds((int)$b['requesterId']);
        $isDecider = in_array($uid, $deciders, true);
        return [
            'isOwner' => $isOwner,
            'canValidate' => ($user['role'] ?? '') === 'Manager' && !$isOwner
                && $status === self::STATUS_PENDING_MANAGER && self::managerCanAccessBooking($user, $b),
            'canDecide' => $atFinal && $isDecider,
            'canPropose' => $isDecider && in_array($status, [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED, self::STATUS_APPROVED, self::STATUS_RESCHEDULED], true),
            'canOverride' => !$isOwner && Permissions::can($user, 'booking.override')
                && in_array($status, [self::STATUS_APPROVED, self::STATUS_RESCHEDULED, self::STATUS_PROPOSED], true),
            // Same rule cancel() enforces: the requester or an Administrator, while the booking is still open.
            'canCancel' => ($isOwner || ($user['role'] ?? '') === 'Administrator')
                && !in_array($status, [self::STATUS_CANCELLED, self::STATUS_COMPLETED, self::STATUS_DECLINED, self::STATUS_REJECTED_MANAGER, 'Expired', 'No-Show'], true)
                && ($b['phase'] ?? null) !== 'done',
            'canRespondReschedule' => $isOwner && $status === self::STATUS_PROPOSED,
            'canRevise' => $isOwner && $status === self::STATUS_REVISION,
            'noIndependentReviewer' => $atFinal && !$deciders,
        ];
    }

    private static function usersByRole(string $roleCode): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT u.UserId FROM dbo.Users u INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
             WHERE r.RoleCode = ? AND u.IsActive = 1"
        );
        $stmt->execute([$roleCode]);
        return array_map('intval', array_column($stmt->fetchAll(), 'UserId'));
    }

    /** Save the optional event title (no-op until migration 17 has been applied). */
    private static function saveTitle(PDO $pdo, int $bookingId, $title): void
    {
        $title = trim((string)$title);
        if ($title === '' || !self::hasColumn($pdo, 'Bookings', 'EventTitle')) {
            return;
        }
        $pdo->prepare('UPDATE dbo.Bookings SET EventTitle = ? WHERE BookingId = ?')
            ->execute([self::clip($title, 200), $bookingId]);
    }

    /** True if dbo.$table has column $col (cached per request). */
    private static function hasColumn(PDO $pdo, string $table, string $col): bool
    {
        static $cache = [];
        $key = $table . '.' . $col;
        if (array_key_exists($key, $cache)) {
            return $cache[$key];
        }
        try {
            $stmt = $pdo->prepare("SELECT COL_LENGTH(N'dbo.{$table}', ?) AS c");
            $stmt->execute([$col]);
            $r = $stmt->fetch();
            $cache[$key] = $r && $r['c'] !== null;
        } catch (Throwable $e) {
            $cache[$key] = false;
        }
        return $cache[$key];
    }

    /**
     * Option B queue: order by ReachedHrAt (who reached HR first).
     * Pending does not hold the slot; first HR approval wins.
     */
    public static function queuePosition(int $bookingId, ?array $viewer = null): array
    {
        $b = self::getById($bookingId);
        if (!$b) {
            return ['position' => null, 'competitors' => []];
        }
        $isStaff = $viewer && in_array($viewer['role'] ?? '', ['ReviewingOfficer', 'ReviewingOfficer', 'Administrator'], true);
        if ($viewer && !$isStaff) {
            $ownDept = ($viewer['role'] ?? '') === 'Manager' && !empty($viewer['departmentId'])
                && (int)$viewer['departmentId'] === (int)$b['departmentId'];
            if ($b['requesterId'] !== $viewer['id'] && !$ownDept) {
                Response::error('Forbidden.', 403);
            }
        }
        $pdo = Database::pdo();
        $hasReached = self::hasColumn($pdo, 'Bookings', 'ReachedHrAt');
        $orderCol = $hasReached
            ? 'COALESCE(b.ReachedHrAt, b.ValidatedAt, b.CreatedAt)'
            : 'COALESCE(b.ValidatedAt, b.CreatedAt)';
        $sql = "SELECT b.BookingId, b.ReferenceCode, {$orderCol} AS QueuedAt, u.FullName AS RequesterName
                FROM dbo.Bookings b
                LEFT JOIN dbo.Users u ON u.UserId = b.RequesterUserId
                WHERE b.VenueId = ? AND b.BookingDate = ?
                  AND b.Status IN (?, ?)
                  AND b.StartTime < ? AND b.EndTime > ?
                ORDER BY {$orderCol} ASC, b.BookingId ASC";
        $stmt = $pdo->prepare($sql);
        $end = self::normalizeTime($b['endTime']);
        $start = self::normalizeTime($b['startTime']);
        $stmt->execute([
            (int)$b['venueId'], $b['date'],
            self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED,
            $end, $start,
        ]);
        $rows = $stmt->fetchAll();
        $competitors = [];
        $position = null;
        $i = 0;
        foreach ($rows as $r) {
            $i++;
            $item = [
                'id' => (int)$r['BookingId'],
                'ref' => $r['ReferenceCode'],
                'requester' => $r['RequesterName'],
                'reachedHrAt' => self::fmtStamp($r['QueuedAt'] ?? null),
                'position' => $i,
            ];
            if ((int)$r['BookingId'] === $bookingId) {
                $position = $i;
            }
            $competitors[] = $item;
        }
        if ($viewer && !$isStaff) {
            // Requesters see where they stand, never who else is asking for the room.
            $competitors = [];
        }
        return [
            'position' => $position,
            'totalInQueue' => count($rows),
            'competitors' => $competitors,
            'policy' => 'queue',
            'message' => $position
                ? "You are #{$position} of " . count($rows) . " for this slot (first to reach HR wins)."
                : 'Not in the HR decision queue for this slot.',
        ];
    }

    /** Move Approved/Rescheduled bookings whose end time has passed to Completed. */
    public static function completePastBookings(): array
    {
        if (Settings::get('auto_complete_enabled', '1') !== '1') {
            return ['completed' => 0, 'skipped' => true];
        }
        $n = self::runAutoComplete();
        if ($n > 0) {
            ActivityLog::write(null, null, 'booking.auto_complete', 'booking', null, ['count' => $n]);
        }
        return ['completed' => $n];
    }

    /** Mark past approved booking as No-Show (HR/Admin). */
    public static function markNoShow(array $user, int $id, array $payload): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        if (!in_array($b['status'], [self::STATUS_APPROVED, self::STATUS_RESCHEDULED, self::STATUS_COMPLETED], true)) {
            Response::error('Only approved or completed bookings can be marked no-show.', 409);
        }
        $startTs = strtotime($b['date'] . ' ' . $b['startTime']);
        if ($startTs === false || $startTs > time()) {
            Response::error('A booking can only be marked no-show after its start time has passed.', 409);
        }
        BookingWorkflow::assertTransition(
            $b['status'] === self::STATUS_COMPLETED ? self::STATUS_COMPLETED : self::STATUS_APPROVED,
            self::STATUS_NO_SHOW,
            'mark no-show'
        );
        // Allow Completed -> No-Show even if map is strict
        $reason = trim((string)($payload['reason'] ?? '')) ?: 'Marked as no-show';
        $pdo = Database::pdo();
        $pdo->prepare(
            "UPDATE dbo.Bookings SET Status = ?, HrNotes = COALESCE(?, HrNotes), UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ?"
        )->execute([self::STATUS_NO_SHOW, $reason, $id]);
        self::history($pdo, $id, $b['status'], self::STATUS_NO_SHOW, $user['id'], $reason);
        ActivityLog::write($user['id'], $user['email'], 'booking.no_show', 'booking', (string)$id, null);
        NotificationService::notify($b['requesterId'], 'Marked no-show', $b['ref'] . ' was marked as no-show.', 'booking-details.html?id=' . $id);
        return self::getById($id);
    }

    /**
     * Escalate Pending Manager requests older than manager_sla_days to Pending HR.
     * Uses StageEnteredAt (or CreatedAt fallback) so resubmitted requests get a fresh clock.
     * Urgent events (within urgent_event_days) use a 1-day SLA.
     */
    public static function escalateOverdueManagerValidations(): array
    {
        $days = Settings::int('manager_sla_days', 3);
        if ($days <= 0) {
            return ['escalated' => 0, 'disabled' => true];
        }
        $urgentDays = Settings::int('urgent_event_days', 3);
        $pdo = Database::pdo();
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        $hasReached = self::hasColumn($pdo, 'Bookings', 'ReachedHrAt');
        $hasOverdue = self::hasColumn($pdo, 'Bookings', 'IsOverdue');

        $clock = $hasStage
            ? 'COALESCE(StageEnteredAt, CreatedAt)'
            : 'CreatedAt';

        // Standard SLA
        $setParts = ['Status = ?', 'UpdatedAt = SYSUTCDATETIME()'];
        if ($hasReached) {
            $setParts[] = 'ReachedHrAt = SYSUTCDATETIME()';
        }
        if ($hasStage) {
            $setParts[] = 'StageEnteredAt = SYSUTCDATETIME()';
        }
        if ($hasOverdue) {
            $setParts[] = 'IsOverdue = 1';
        }
        // Clear manager viewed so HR stage starts clean; reminder counters reset
        if (self::hasColumn($pdo, 'Bookings', 'ReminderCount')) {
            $setParts[] = 'ReminderCount = 0';
            $setParts[] = 'LastReminderAt = NULL';
        }

        $sql = "UPDATE dbo.Bookings
                SET " . implode(', ', $setParts) . "
                OUTPUT INSERTED.BookingId, INSERTED.ReferenceCode, INSERTED.RequesterUserId, INSERTED.DepartmentManagerId
                WHERE Status = ?
                  AND {$clock} < DATEADD(DAY, -?, SYSUTCDATETIME())
                  AND (
                    BookingDate > DATEADD(DAY, ?, CAST(SYSUTCDATETIME() AS DATE))
                    OR {$clock} < DATEADD(DAY, -1, SYSUTCDATETIME())
                  )";
        // For urgent events (event within urgentDays), also escalate if stage older than 1 day
        // The OR above: if event is far away use full $days; if event is soon, 1-day floor already covered by the second clause when days>1.
        // Simpler approach: use effective days = 1 when event is soon.
        $sql = "UPDATE dbo.Bookings
                SET " . implode(', ', $setParts) . "
                OUTPUT INSERTED.BookingId, INSERTED.ReferenceCode, INSERTED.RequesterUserId, INSERTED.DepartmentManagerId
                WHERE Status = ?
                  AND (
                    ({$clock} < DATEADD(DAY, -?, SYSUTCDATETIME()) AND BookingDate > DATEADD(DAY, ?, CAST(SYSUTCDATETIME() AS DATE)))
                    OR
                    ({$clock} < DATEADD(DAY, -1, SYSUTCDATETIME()) AND BookingDate <= DATEADD(DAY, ?, CAST(SYSUTCDATETIME() AS DATE)))
                  )";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            self::STATUS_PENDING_HR,
            self::STATUS_PENDING_MANAGER,
            $days,
            $urgentDays,
            $urgentDays,
        ]);
        $rows = $stmt->fetchAll();
        $notifyManager = Settings::get('sla_notify_manager_on_escalation', '1') === '1';

        foreach ($rows as $r) {
            $bid = (int)$r['BookingId'];
            self::history($pdo, $bid, self::STATUS_PENDING_MANAGER, self::STATUS_PENDING_HR, null,
                "Auto-escalated to HR after manager SLA");
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Request escalated to HR',
                'Your booking ' . $r['ReferenceCode'] . ' was escalated because the manager did not act within the SLA.',
                'booking-details.html?id=' . $bid
            );
            if ($notifyManager && !empty($r['DepartmentManagerId'])) {
                NotificationService::notify(
                    (int)$r['DepartmentManagerId'],
                    'Request auto-escalated',
                    $r['ReferenceCode'] . ' was moved to HR because the manager SLA elapsed.',
                    'booking-details.html?id=' . $bid
                );
            }
            foreach (self::eligibleDeciderIds((int)$r['RequesterUserId']) as $hrId) {
                NotificationService::notify($hrId, 'Escalated booking', $r['ReferenceCode'] . ' awaits final decision (manager SLA).', 'booking-details.html?id=' . $bid);
            }
        }
        return ['escalated' => count($rows)];
    }

    /**
     * Escalate Pending HR requests older than hr_sla_days; notify Administrators.
     */
    public static function escalateOverdueHrDecisions(): array
    {
        $days = Settings::int('hr_sla_days', 3);
        if ($days <= 0) {
            return ['escalated' => 0, 'disabled' => true];
        }
        $pdo = Database::pdo();
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        $hasOverdue = self::hasColumn($pdo, 'Bookings', 'IsOverdue');
        $clock = $hasStage ? 'COALESCE(StageEnteredAt, ReachedHrAt, CreatedAt)' : 'COALESCE(ReachedHrAt, CreatedAt)';

        $setParts = ['UpdatedAt = SYSUTCDATETIME()'];
        if ($hasOverdue) {
            $setParts[] = 'IsOverdue = 1';
        }
        // We keep status as Pending HR but flag overdue and alert admins (no status change required).
        $sql = "UPDATE dbo.Bookings
                SET " . implode(', ', $setParts) . "
                OUTPUT INSERTED.BookingId, INSERTED.ReferenceCode, INSERTED.RequesterUserId
                WHERE Status IN (?, ?)
                  AND {$clock} < DATEADD(DAY, -?, SYSUTCDATETIME())
                  AND (" . ($hasOverdue ? 'IsOverdue = 0' : '1=1') . ")";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED, $days]);
        $rows = $stmt->fetchAll();

        $adminIds = self::usersByRole('Administrator');
        $hrIds = self::finalValidatorUserIds();
        foreach ($rows as $r) {
            $bid = (int)$r['BookingId'];
            self::history($pdo, $bid, self::STATUS_PENDING_HR, self::STATUS_PENDING_HR, null,
                "HR SLA exceeded ({$days} days) — escalated to Administrator attention");
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Request still awaiting HR',
                'Your booking ' . $r['ReferenceCode'] . ' has exceeded the HR decision SLA. Administrators have been notified.',
                'booking-details.html?id=' . $bid
            );
            foreach (array_diff(array_unique(array_merge($adminIds, $hrIds)), [(int)$r['RequesterUserId']]) as $uid) {
                NotificationService::notify(
                    (int)$uid,
                    'Overdue HR decision',
                    $r['ReferenceCode'] . ' has been waiting longer than the HR SLA.',
                    'booking-details.html?id=' . $bid
                );
            }
        }
        return ['escalated' => count($rows)];
    }

    /**
     * Send periodic reminders to the current stage owner.
     * Returns number of reminders sent.
     */
    private static function sendStageReminders(string $status, string $roleCode): int
    {
        $interval = Settings::int('reminder_interval_days', 1);
        if ($interval <= 0) {
            return 0;
        }
        $pdo = Database::pdo();
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        $hasRem = self::hasColumn($pdo, 'Bookings', 'LastReminderAt');
        if (!$hasRem) {
            return 0;
        }
        $clock = $hasStage ? 'COALESCE(StageEnteredAt, CreatedAt)' : 'CreatedAt';

        $sql = "SELECT BookingId, ReferenceCode, RequesterUserId, DepartmentManagerId, Status,
                       ManagerViewedAt, HrViewedAt, ReminderCount
                FROM dbo.Bookings
                WHERE Status = ?
                  AND {$clock} < DATEADD(DAY, -?, SYSUTCDATETIME())
                  AND (LastReminderAt IS NULL OR LastReminderAt < DATEADD(DAY, -?, SYSUTCDATETIME()))";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$status, $interval, $interval]);
        $rows = $stmt->fetchAll();
        $count = 0;
        foreach ($rows as $r) {
            $bid = (int)$r['BookingId'];
            $viewedNote = '';
            if ($roleCode === 'Manager' && empty($r['ManagerViewedAt'])) {
                $viewedNote = ' (not yet opened)';
            } elseif ($roleCode === 'ReviewingOfficer' && empty($r['HrViewedAt'])) {
                $viewedNote = ' (not yet opened)';
            } else {
                $viewedNote = ' (opened, awaiting decision)';
            }
            $targets = [];
            if ($roleCode === 'Manager' && !empty($r['DepartmentManagerId'])) {
                $targets[] = (int)$r['DepartmentManagerId'];
            } elseif ($roleCode === 'ReviewingOfficer') {
                $targets = self::eligibleDeciderIds((int)$r['RequesterUserId']);
            }
            foreach ($targets as $uid) {
                NotificationService::notify(
                    $uid,
                    'Reminder: action required',
                    $r['ReferenceCode'] . ' is still waiting for ' . $roleCode . $viewedNote . '.',
                    'booking-details.html?id=' . $bid
                );
            }
            // Also tell requester who it is waiting on
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Still waiting on ' . $roleCode,
                'Your booking ' . $r['ReferenceCode'] . ' is still awaiting a decision from ' . $roleCode . '.',
                'booking-details.html?id=' . $bid
            );
            $pdo->prepare(
                "UPDATE dbo.Bookings SET LastReminderAt = SYSUTCDATETIME(),
                    ReminderCount = ISNULL(ReminderCount, 0) + 1, UpdatedAt = SYSUTCDATETIME()
                 WHERE BookingId = ?"
            )->execute([$bid]);
            $count++;
        }
        return $count;
    }

    /**
     * Auto-cancel Revision Requested after revision_deadline_days and free the slot.
     */
    private static function expireStaleRevisions(): int
    {
        $days = Settings::int('revision_deadline_days', 3);
        if ($days <= 0) {
            return 0;
        }
        $pdo = Database::pdo();
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        $clock = $hasStage ? 'COALESCE(StageEnteredAt, UpdatedAt, CreatedAt)' : 'COALESCE(UpdatedAt, CreatedAt)';
        $sql = "UPDATE dbo.Bookings
                SET Status = ?, CancelReason = ?, CancelledAt = SYSUTCDATETIME(), UpdatedAt = SYSUTCDATETIME()
                OUTPUT INSERTED.BookingId, INSERTED.ReferenceCode, INSERTED.RequesterUserId, DELETED.Status AS FromStatus
                WHERE Status = ?
                  AND {$clock} < DATEADD(DAY, -?, SYSUTCDATETIME())";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            self::STATUS_CANCELLED,
            "Automatically cancelled: revision not submitted within {$days} days",
            self::STATUS_REVISION,
            $days,
        ]);
        $rows = $stmt->fetchAll();
        foreach ($rows as $r) {
            self::history($pdo, (int)$r['BookingId'], $r['FromStatus'] ?? self::STATUS_REVISION, self::STATUS_CANCELLED, null,
                "Revision deadline ({$days} days) elapsed");
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Request cancelled',
                $r['ReferenceCode'] . ' was cancelled because the revision was not submitted in time.',
                'booking-details.html?id=' . $r['BookingId']
            );
        }
        return count($rows);
    }

    /**
     * Auto-cancel unanswered Reschedule Proposed after proposal_deadline_days.
     */
    private static function expireStaleProposals(): int
    {
        $days = Settings::int('proposal_deadline_days', 3);
        if ($days <= 0) {
            return 0;
        }
        $pdo = Database::pdo();
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        $clock = $hasStage ? 'COALESCE(StageEnteredAt, UpdatedAt, CreatedAt)' : 'COALESCE(UpdatedAt, CreatedAt)';
        $sql = "UPDATE dbo.Bookings
                SET Status = ?, CancelReason = ?, CancelledAt = SYSUTCDATETIME(), UpdatedAt = SYSUTCDATETIME()
                OUTPUT INSERTED.BookingId, INSERTED.ReferenceCode, INSERTED.RequesterUserId, DELETED.Status AS FromStatus
                WHERE Status = ?
                  AND {$clock} < DATEADD(DAY, -?, SYSUTCDATETIME())";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            self::STATUS_CANCELLED,
            "Automatically cancelled: reschedule proposal not answered within {$days} days",
            self::STATUS_PROPOSED,
            $days,
        ]);
        $rows = $stmt->fetchAll();
        foreach ($rows as $r) {
            self::history($pdo, (int)$r['BookingId'], $r['FromStatus'] ?? self::STATUS_PROPOSED, self::STATUS_CANCELLED, null,
                "Proposal deadline ({$days} days) elapsed");
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Proposal expired',
                $r['ReferenceCode'] . ' was cancelled because the reschedule proposal was not answered in time. The slot has been freed.',
                'booking-details.html?id=' . $r['BookingId']
            );
            foreach (self::finalValidatorUserIds() as $hrId) {
                NotificationService::notify($hrId, 'Proposal expired', $r['ReferenceCode'] . ' cancelled (unanswered proposal).', 'booking-details.html?id=' . $r['BookingId']);
            }
        }
        return count($rows);
    }

    /**
     * Mark undecided bookings whose event date has already passed as Expired (never auto-approve).
     */
    private static function expirePastUndecided(): int
    {
        if (Settings::get('expire_undecided_enabled', '1') !== '1') {
            return 0;
        }
        $pdo = Database::pdo();
        $waiting = [
            self::STATUS_PENDING_MANAGER,
            self::STATUS_PENDING_HR,
            self::STATUS_MANAGER_VALIDATED,
            self::STATUS_REVISION,
            self::STATUS_PROPOSED,
        ];
        $placeholders = implode(',', array_fill(0, count($waiting), '?'));
        $sql = "UPDATE dbo.Bookings
                SET Status = ?, UpdatedAt = SYSUTCDATETIME()
                OUTPUT INSERTED.BookingId, INSERTED.ReferenceCode, INSERTED.RequesterUserId, DELETED.Status AS FromStatus
                WHERE Status IN ($placeholders)
                  AND BookingDate < CAST(SYSUTCDATETIME() AS DATE)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array_merge([self::STATUS_EXPIRED], $waiting));
        $rows = $stmt->fetchAll();
        foreach ($rows as $r) {
            self::history($pdo, (int)$r['BookingId'], $r['FromStatus'] ?? 'Unknown', self::STATUS_EXPIRED, null,
                'Event date passed while still undecided — marked Expired');
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Booking expired',
                $r['ReferenceCode'] . ' could not be decided before the event date. Please make other arrangements.',
                'booking-details.html?id=' . $r['BookingId']
            );
        }
        return count($rows);
    }

    /**
     * Record that the current stage owner opened the booking details.
     * Viewing never pauses the SLA clock.
     */
    public static function markViewed(array $user, int $id): array
    {
        $b = self::getById($id);
        if (!$b) {
            Response::error('Booking not found.', 404);
        }
        $pdo = Database::pdo();
        $role = $user['role'] ?? '';
        $status = $b['status'];

        if ($role === 'Manager'
            && in_array($status, [self::STATUS_PENDING_MANAGER, self::STATUS_REVISION], true)
            && self::hasColumn($pdo, 'Bookings', 'ManagerViewedAt')
        ) {
            // Only stamp if not already viewed (first open)
            $pdo->prepare(
                "UPDATE dbo.Bookings SET ManagerViewedAt = COALESCE(ManagerViewedAt, SYSUTCDATETIME()),
                    UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ? AND ManagerViewedAt IS NULL"
            )->execute([$id]);
        } elseif (in_array($role, ['ReviewingOfficer', 'ReviewingOfficer', 'Administrator'], true)
            && in_array($status, [self::STATUS_PENDING_HR, self::STATUS_MANAGER_VALIDATED], true)
            && self::hasColumn($pdo, 'Bookings', 'HrViewedAt')
        ) {
            $pdo->prepare(
                "UPDATE dbo.Bookings SET HrViewedAt = COALESCE(HrViewedAt, SYSUTCDATETIME()),
                    UpdatedAt = SYSUTCDATETIME() WHERE BookingId = ? AND HrViewedAt IS NULL"
            )->execute([$id]);
        }
        return self::getById($id);
    }

    /**
     * When a user is deactivated, reassign their open manager-queue items to HR
     * and clear DepartmentManagerId pointers that would block the process.
     */
    public static function onApproverDeactivated(int $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT BookingId, ReferenceCode, RequesterUserId FROM dbo.Bookings
             WHERE Status = ? AND (DepartmentManagerId = ? OR ValidatedByUserId = ?)"
        );
        $stmt->execute([self::STATUS_PENDING_MANAGER, $userId, $userId]);
        $rows = $stmt->fetchAll();
        $moved = 0;
        $hasStage = self::hasColumn($pdo, 'Bookings', 'StageEnteredAt');
        foreach ($rows as $r) {
            $id = (int)$r['BookingId'];
            $sets = 'Status = ?, DepartmentManagerId = NULL, UpdatedAt = SYSUTCDATETIME()';
            if (self::hasColumn($pdo, 'Bookings', 'ReachedHrAt')) {
                $sets .= ', ReachedHrAt = SYSUTCDATETIME()';
            }
            if ($hasStage) {
                $sets .= ', StageEnteredAt = SYSUTCDATETIME()';
            }
            $pdo->prepare("UPDATE dbo.Bookings SET {$sets} WHERE BookingId = ?")
                ->execute([self::STATUS_PENDING_HR, $id]);
            self::history($pdo, $id, self::STATUS_PENDING_MANAGER, self::STATUS_PENDING_HR, null,
                'Approver deactivated; escalated to HR');
            NotificationService::notify(
                (int)$r['RequesterUserId'],
                'Request reassigned',
                $r['ReferenceCode'] . ' was moved to HR because the assigned manager is no longer active.',
                'booking-details.html?id=' . $id
            );
            $moved++;
        }
        // Clear manager link on departments
        $pdo->prepare('UPDATE dbo.Departments SET ManagerUserId = NULL WHERE ManagerUserId = ?')->execute([$userId]);
        return ['reassigned' => $moved];
    }

}
