<?php

require_once __DIR__ . '/Database.php';

/**
 * Documents every change made to a booking as a whole (requester revision or emergency override).
 *
 * One revision = who, when, why, status before/after (dbo.BookingRevisions)
 * with one row per changed field: label, old value, new value (dbo.BookingRevisionChanges).
 *
 * A "snapshot" is the small, comparable picture of a booking this class works with. Build one from a booking
 * array (BookingService::getById shape) with snapshot(), or from values that were just written with
 * snapshotFromValues(). diff() compares two snapshots and returns the human-readable list of changes.
 */
class BookingChangeService
{
    public const TYPE_REVISION = 'Revision';
    public const TYPE_OVERRIDE = 'Override';

    /** Order the changes are listed in everywhere (details, notifications, PDF). */
    private const FIELDS = [
        'title'     => 'Event title',
        'eventType' => 'Category',
        'purpose'   => 'Purpose',
        'attendees' => 'Attendees',
        'department' => 'Department',
        'venue'     => 'Venue',
        'date'      => 'Date',
        'time'      => 'Time',
        'equipment' => 'Equipment / services',
        'remarks'   => 'Special requirements',
    ];

    // ------------------------------------------------------------------ snapshots

    /** Snapshot of a booking array as returned by BookingService::getById(). */
    public static function snapshot(array $b): array
    {
        return self::snapshotFromValues([
            'title'      => $b['title'] ?? null,
            'eventType'  => $b['eventType'] ?? null,
            'purpose'    => $b['purpose'] ?? null,
            'attendees'  => $b['attendees'] ?? null,
            'department' => $b['department'] ?? null,
            'venue'      => $b['venueName'] ?? ($b['venue'] ?? null),
            'date'       => $b['date'] ?? null,
            'startTime'  => $b['startTime'] ?? null,
            'endTime'    => $b['endTime'] ?? null,
            'requirements' => $b['requirements'] ?? [],
            'remarks'    => $b['additionalRequirements'] ?? null,
        ]);
    }

    /**
     * Snapshot from plain values.
     * @param array{title?:?string,eventType?:?string,purpose?:?string,attendees?:mixed,department?:?string,venue?:?string,date?:?string,startTime?:?string,endTime?:?string,requirements?:array,remarks?:?string} $v
     *        requirements: list of ['name'=>..., 'quantity'=>...] or [optionId, name, qty]
     */
    public static function snapshotFromValues(array $v): array
    {
        $date = isset($v['date']) && $v['date'] !== '' ? substr((string)$v['date'], 0, 10) : null;
        $start = isset($v['startTime']) && $v['startTime'] !== '' ? substr((string)$v['startTime'], 0, 5) : null;
        $end = isset($v['endTime']) && $v['endTime'] !== '' ? substr((string)$v['endTime'], 0, 5) : null;

        $items = [];
        foreach (($v['requirements'] ?? []) as $r) {
            if (isset($r['name'])) {
                $name = (string)$r['name'];
                $qty = (int)($r['quantity'] ?? 1);
            } else {
                $name = (string)($r[1] ?? '');
                $qty = (int)($r[2] ?? 1);
            }
            if ($name !== '') {
                $items[$name] = $qty > 1 ? $name . ' ×' . $qty : $name;
            }
        }
        ksort($items, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'title'      => self::text($v['title'] ?? null),
            'eventType'  => self::text($v['eventType'] ?? null),
            'purpose'    => self::text($v['purpose'] ?? null),
            'attendees'  => isset($v['attendees']) && $v['attendees'] !== '' ? (string)(int)$v['attendees'] : null,
            'department' => self::text($v['department'] ?? null),
            'venue'      => self::text($v['venue'] ?? null),
            'date'       => $date !== null ? self::longDate($date) : null,
            'time'       => ($start !== null && $end !== null) ? self::time12($start) . ' – ' . self::time12($end) : null,
            'equipment'  => $items ? implode(', ', $items) : null,
            'remarks'    => self::text($v['remarks'] ?? null),
        ];
    }

    // ------------------------------------------------------------------ diff

    /**
     * Fields whose value differs, in a fixed order.
     * @return list<array{key:string,label:string,old:?string,new:?string}>
     */
    public static function diff(array $before, array $after): array
    {
        $out = [];
        foreach (self::FIELDS as $key => $label) {
            $o = $before[$key] ?? null;
            $n = $after[$key] ?? null;
            if ($o === $n) {
                continue;
            }
            $out[] = ['key' => $key, 'label' => $label, 'old' => $o, 'new' => $n];
        }
        return $out;
    }

    /** True when the venue, date or time part of the change list is non-empty. */
    public static function touchesSlot(array $changes): bool
    {
        foreach ($changes as $c) {
            if (in_array($c['key'], ['venue', 'date', 'time'], true)) {
                return true;
            }
        }
        return false;
    }

    /** One short line for history rows and notifications: "Venue: A → B; Date: …". */
    public static function summarize(array $changes, int $maxLen = 600): string
    {
        if (!$changes) {
            return 'no field was changed';
        }
        $parts = [];
        foreach ($changes as $c) {
            if (in_array($c['key'], ['purpose', 'remarks'], true)) {
                $parts[] = $c['label'] . ' updated';
                continue;
            }
            $parts[] = $c['label'] . ': ' . self::shown($c['old'], 60) . ' → ' . self::shown($c['new'], 60);
        }
        $s = implode('; ', $parts);
        if (function_exists('mb_strlen') && mb_strlen($s) > $maxLen) {
            return mb_substr($s, 0, $maxLen - 1) . '…';
        }
        return strlen($s) > $maxLen ? substr($s, 0, $maxLen - 3) . '...' : $s;
    }

    /** Just the field names: "Venue, Date, Time". */
    public static function labels(array $changes): string
    {
        return implode(', ', array_map(static fn($c) => $c['label'], $changes));
    }

    // ------------------------------------------------------------------ storage

    /** True once migration 19 has been applied (cached per request). */
    public static function available(?PDO $pdo = null): bool
    {
        static $ok = null;
        if ($ok !== null) {
            return $ok;
        }
        try {
            $pdo = $pdo ?: Database::pdo();
            $ok = (bool)$pdo->query("SELECT OBJECT_ID(N'dbo.BookingRevisions', N'U')")->fetchColumn()
                && (bool)$pdo->query("SELECT OBJECT_ID(N'dbo.BookingRevisionChanges', N'U')")->fetchColumn();
        } catch (Throwable $e) {
            $ok = false;
        }
        return $ok;
    }

    /**
     * Write one revision and its field changes. Call inside the caller's transaction so the edit and its
     * documentation are saved together. Returns the new RevisionId, or null if migration 19 is missing
     * (the one-line status-history entry still records the change).
     */
    public static function record(
        PDO $pdo,
        int $bookingId,
        string $type,
        string $action,
        array $user,
        ?string $reason,
        ?string $statusBefore,
        ?string $statusAfter,
        array $changes
    ): ?int {
        if (!self::available($pdo)) {
            return null;
        }
        $reason = $reason !== null && trim($reason) !== '' ? self::clip(trim($reason), 1000) : null;
        $ins = $pdo->prepare(
            'INSERT INTO dbo.BookingRevisions
               (BookingId, RevisionType, Action, ChangedByUserId, ChangedByRole, Reason, StatusBefore, StatusAfter, ChangeCount)
             OUTPUT INSERTED.RevisionId
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $bookingId, $type, $action, $user['id'] ?? null, $user['role'] ?? null,
            $reason, $statusBefore, $statusAfter, count($changes),
        ]);
        $revId = (int)$ins->fetchColumn();

        $row = $pdo->prepare(
            'INSERT INTO dbo.BookingRevisionChanges (RevisionId, FieldKey, FieldLabel, OldValue, NewValue) VALUES (?, ?, ?, ?, ?)'
        );
        foreach ($changes as $c) {
            $row->execute([
                $revId, $c['key'], $c['label'],
                $c['old'] !== null ? self::clip((string)$c['old'], 1000) : null,
                $c['new'] !== null ? self::clip((string)$c['new'], 1000) : null,
            ]);
        }
        return $revId;
    }

    /**
     * Every documented revision of a booking, oldest first, each with its field changes.
     * @return list<array<string,mixed>>
     */
    public static function forBooking(int $bookingId): array
    {
        return self::load('r.BookingId = ?', [$bookingId]);
    }

    /**
     * Revisions for all bookings with the given ids (used by the PDF report). Keyed by booking id.
     * @param int[] $bookingIds
     * @return array<int, list<array<string,mixed>>>
     */
    public static function forBookings(array $bookingIds): array
    {
        $bookingIds = array_values(array_unique(array_map('intval', $bookingIds)));
        if (!$bookingIds) {
            return [];
        }
        $out = [];
        foreach (array_chunk($bookingIds, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            foreach (self::load("r.BookingId IN ($ph)", $chunk) as $rev) {
                $out[$rev['bookingId']][] = $rev;
            }
        }
        return $out;
    }

    /** @return list<array<string,mixed>> */
    private static function load(string $where, array $bind): array
    {
        try {
            $pdo = Database::pdo();
            if (!self::available($pdo)) {
                return [];
            }
            $stmt = $pdo->prepare(
                "SELECT r.RevisionId, r.BookingId, r.RevisionType, r.Action, r.ChangedByUserId, r.ChangedByRole,
                        r.Reason, r.StatusBefore, r.StatusAfter, r.ChangeCount, r.CreatedAt, u.FullName AS ChangedByName
                 FROM dbo.BookingRevisions r
                 LEFT JOIN dbo.Users u ON u.UserId = r.ChangedByUserId
                 WHERE {$where}
                 ORDER BY r.CreatedAt ASC, r.RevisionId ASC"
            );
            $stmt->execute($bind);
            $revs = [];
            foreach ($stmt->fetchAll() as $r) {
                $revs[(int)$r['RevisionId']] = [
                    'id'           => (int)$r['RevisionId'],
                    'bookingId'    => (int)$r['BookingId'],
                    'type'         => $r['RevisionType'],
                    'action'       => $r['Action'],
                    'changedById'  => $r['ChangedByUserId'] !== null ? (int)$r['ChangedByUserId'] : null,
                    'changedBy'    => $r['ChangedByName'] ?: 'System',
                    'changedByRole' => $r['ChangedByRole'],
                    'reason'       => $r['Reason'],
                    'statusBefore' => $r['StatusBefore'],
                    'statusAfter'  => $r['StatusAfter'],
                    'changeCount'  => (int)$r['ChangeCount'],
                    'createdAt'    => self::stamp($r['CreatedAt'] ?? null),
                    'changes'      => [],
                ];
            }
            if (!$revs) {
                return [];
            }
            foreach (array_chunk(array_keys($revs), 500) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $cs = $pdo->prepare(
                    "SELECT RevisionId, FieldKey, FieldLabel, OldValue, NewValue
                     FROM dbo.BookingRevisionChanges WHERE RevisionId IN ($ph) ORDER BY ChangeId"
                );
                $cs->execute($chunk);
                foreach ($cs->fetchAll() as $c) {
                    $revs[(int)$c['RevisionId']]['changes'][] = [
                        'key'   => $c['FieldKey'],
                        'label' => $c['FieldLabel'],
                        'old'   => $c['OldValue'],
                        'new'   => $c['NewValue'],
                    ];
                }
            }
            return array_values($revs);
        } catch (Throwable $e) {
            error_log('BookingChangeService load failed: ' . $e->getMessage());
            return [];
        }
    }

    // ------------------------------------------------------------------ small helpers

    private static function text($v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim(preg_replace('/\s+/u', ' ', (string)$v) ?? (string)$v);
        return $s === '' ? null : $s;
    }

    private static function shown(?string $v, int $max): string
    {
        if ($v === null || $v === '') {
            return 'none';
        }
        if (function_exists('mb_strlen') && mb_strlen($v) > $max) {
            return mb_substr($v, 0, $max - 1) . '…';
        }
        return strlen($v) > $max ? substr($v, 0, $max - 3) . '...' : $v;
    }

    private static function clip(string $s, int $max): string
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
        }
        return strlen($s) > $max ? substr($s, 0, $max - 3) . '...' : $s;
    }

    /** "Sun, 20 Dec 2026" */
    private static function longDate(string $ymd): string
    {
        $t = strtotime($ymd . ' 12:00:00');
        return $t === false ? $ymd : date('D, j M Y', $t);
    }

    /** "13:30" -> "1:30 PM" */
    private static function time12(string $hhmm): string
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})/', $hhmm, $m)) {
            return $hhmm;
        }
        $h = (int)$m[1];
        $suffix = $h >= 12 ? 'PM' : 'AM';
        $h12 = $h % 12 === 0 ? 12 : $h % 12;
        return $h12 . ':' . $m[2] . ' ' . $suffix;
    }

    /** DB timestamps are UTC; return ISO-8601 with Z like the rest of the API. */
    private static function stamp($v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if ($v instanceof DateTimeInterface) {
            return $v->format('Y-m-d\TH:i:s') . 'Z';
        }
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/', (string)$v, $m)) {
            return $m[1] . 'T' . $m[2] . 'Z';
        }
        return (string)$v;
    }
}
