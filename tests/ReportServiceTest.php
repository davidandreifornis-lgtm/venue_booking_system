<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/backend/lib/ReportService.php';

/**
 * The management report (Reports page + PDF). ReportService::buildReport() is pure, so these tests feed it bookings
 * directly and need no booking data in the database.
 */
final class ReportServiceTest extends TestCase
{
    private function bk(int $id, int $venue, string $status, string $start, string $end, array $x = []): array
    {
        return $x + [
            'id' => $id, 'ref' => sprintf('BK-%04d', $id), 'venueId' => $venue, 'venue' => "Venue $venue", 'status' => $status, 'date' => '2030-03-04',
            'start' => $start, 'end' => $end, 'createdAt' => '2030-03-01 02:00:00', 'validatedAt' => null, 'reachedHrAt' => null, 'stageAt' => null, 'isOverdue' => false,
        ];
    }

    private function build(array $bookings, array $changes = [], int $venues = 4, ?string $to = null): array
    {
        $v = [];
        $avail = [];
        for ($i = 1; $i <= $venues; $i++) { $v[] = ['id' => $i, 'name' => "Venue $i", 'status' => 'Available', 'active' => true]; $avail[$i] = 540; }
        $meta = ['from' => '2030-03-04', 'to' => $to ?? '2030-03-04', 'venue' => null, 'department' => null, 'tz' => 'UTC', 'generatedAt' => strtotime('2030-03-04 12:00:00 UTC'),
                 'generatedBy' => 'Test', 'role' => 'Administrator', 'reportId' => 'T', 'org' => 'Org'];
        return ReportService::buildReport(['bookings' => $bookings, 'venues' => $v, 'available' => $avail, 'changes' => $changes,
            'hours' => ['open' => '08:00', 'close' => '17:00'], 'today' => '2030-03-04'], $meta);
    }

    public function test_overview_counts_each_status_group_once(): void
    {
        $r = $this->build([
            $this->bk(1, 1, 'Approved', '08:00', '09:00'), $this->bk(2, 1, 'Completed', '10:00', '11:00'),
            $this->bk(3, 2, 'Pending HR Decision', '09:00', '10:00'), $this->bk(4, 2, 'Revision Requested', '13:00', '14:00'),
            $this->bk(5, 3, 'Declined', '09:00', '10:00'), $this->bk(6, 3, 'Cancelled', '11:00', '12:00'), $this->bk(7, 3, 'Expired', '15:00', '16:00'),
        ]);
        $o = $r['overview'];
        $this->assertSame([7, 2, 2, 2, 1], [$o['total'], $o['approved'], $o['pending'], $o['closed'], $o['other']]);
        $this->assertSame($o['total'], $o['approved'] + $o['pending'] + $o['closed'] + $o['other']);
        $this->assertSame(1, $o['venuesUsed']);
    }

    public function test_every_venue_is_listed_including_those_without_bookings(): void
    {
        $r = $this->build([$this->bk(1, 1, 'Approved', '08:00', '10:00')]);
        $this->assertCount(4, $r['venues']['rows']);
        $names = array_column($r['venues']['rows'], 'name');
        $this->assertSame('Venue 1', $names[0]);
        $this->assertSame('Venue 2, Venue 3 and Venue 4.', $r['venues']['notes']['none']);
        foreach (array_slice($r['venues']['rows'], 1) as $row) {
            $this->assertSame([0, 0, 0, 0, 'Unused'], [$row['total'], $row['approved'], $row['pending'], $row['minutes'], $row['level']]);
        }
    }

    public function test_occupied_hours_use_approved_time_only_and_count_overlaps_once(): void
    {
        $r = $this->build([
            $this->bk(1, 1, 'Approved', '09:00', '11:00'), $this->bk(2, 1, 'Approved', '10:00', '12:00'),   // overlap: 09-12 = 3 h
            $this->bk(3, 1, 'Pending HR Decision', '13:00', '16:00'), $this->bk(4, 1, 'Declined', '16:00', '17:00'),
        ]);
        $v = $r['venues']['rows'][0];
        $this->assertSame(180, $v['minutes']);
        $this->assertSame(4, $v['total']);
        $this->assertSame(33.3, $v['utilization']);          // 180 of 540 operating minutes
        $this->assertSame('Moderate', $v['level']);
    }

    public function test_confirmed_overlap_and_competing_request_are_detected(): void
    {
        $r = $this->build([
            $this->bk(1, 1, 'Approved', '09:00', '11:00'), $this->bk(2, 1, 'Approved', '10:30', '12:00'),
            $this->bk(3, 2, 'Approved', '09:00', '10:00'), $this->bk(4, 2, 'Pending HR Decision', '09:30', '10:30'),
            $this->bk(5, 3, 'Approved', '09:00', '10:00'), $this->bk(6, 3, 'Approved', '10:00', '11:00'),      // back to back: no conflict
            $this->bk(7, 4, 'Approved', '09:00', '10:00'), $this->bk(8, 4, 'Revision Requested', '09:00', '10:00'), // waits for requester: ignored
        ]);
        $c = $r['attention']['conflicts'];
        $this->assertSame(2, $c['total']);
        $this->assertSame(1, $c['confirmed']);
        $this->assertTrue($c['rows'][0]['confirmed']);
        $this->assertSame(2, $r['activity']['overlaps']);
    }

    public function test_pending_list_flags_long_waits_and_passed_events(): void
    {
        $r = $this->build([
            $this->bk(1, 1, 'Pending HR Decision', '09:00', '10:00', ['date' => '2030-03-02', 'stageAt' => '2030-03-01 02:00:00']),
            $this->bk(2, 1, 'Pending Manager Validation', '13:00', '14:00', ['date' => '2030-03-10', 'stageAt' => '2030-03-04 10:00:00']),
            $this->bk(3, 1, 'Approved', '15:00', '16:00'),
        ], [], 4, '2030-03-10');
        $p = $r['attention']['pending'];
        $this->assertSame(2, $p['total']);
        $this->assertSame('BK-0001', $p['rows'][0]['ref']);        // longest wait first
        $this->assertSame(1, $p['over48']);
        $this->assertSame(1, $p['passed']);
        $this->assertStringContainsString('Event date has passed', $p['rows'][0]['note']);
        $this->assertSame(2, $p['forApproval']);
        $this->assertNotContains('BK-0003', array_column($p['rows'], 'ref'));   // ordinary approved bookings are not highlights
    }

    public function test_only_significant_schedule_changes_are_reported(): void
    {
        $r = $this->build([$this->bk(1, 1, 'Approved', '09:00', '10:00'), $this->bk(2, 1, 'Approved', '11:00', '12:00')], [
            ['bookingId' => 1, 'type' => 'Override', 'action' => 'Rescheduled', 'at' => '2030-03-03 01:00:00', 'reason' => 'Urgent', 'changes' => [], 'legacy' => false],
            ['bookingId' => 2, 'type' => 'Revision', 'action' => null, 'at' => '2030-03-03 02:00:00', 'reason' => 'typo', 'changes' => [['key' => 'purpose', 'label' => 'Purpose', 'old' => 'a', 'new' => 'b']], 'legacy' => false],
            ['bookingId' => 2, 'type' => 'Revision', 'action' => null, 'at' => '2030-03-03 03:00:00', 'reason' => 'moved', 'changes' => [['key' => 'time', 'label' => 'Time', 'old' => '1', 'new' => '2']], 'legacy' => false],
            ['bookingId' => 99, 'type' => 'Override', 'action' => null, 'at' => '2030-03-03 04:00:00', 'reason' => 'other day', 'changes' => [], 'legacy' => false],
        ]);
        $this->assertSame(2, $r['attention']['changes']['total']);
        $this->assertSame(['Revised schedule', 'Emergency override'], array_column($r['attention']['changes']['rows'], 'label'));
    }

    public function test_activity_table_finds_busiest_and_quiet_periods(): void
    {
        $r = $this->build([
            $this->bk(1, 1, 'Approved', '10:00', '11:00'), $this->bk(2, 2, 'Approved', '10:30', '11:30'), $this->bk(3, 3, 'Pending HR Decision', '11:00', '12:00'),
            $this->bk(4, 1, 'Approved', '14:00', '15:00'),
        ]);
        $a = $r['activity'];
        $this->assertSame(4, $a['total']);
        $peak = array_values(array_filter($a['rows'], fn($x) => $x['level'] === 'Peak'));
        $this->assertSame('10:00 AM - 12:00 PM', $peak[0]['label']);
        $this->assertSame(3, $peak[0]['bookings']);
        $this->assertStringContainsString('Busiest: 10:00 AM - 12:00 PM', $a['summary'][0]);
        $this->assertStringContainsString('no bookings start in 8:00 AM - 10:00 AM', $a['summary'][1]);
    }

    public function test_empty_period_still_produces_a_complete_report_and_pdf(): void
    {
        $r = $this->build([]);
        $this->assertSame(0, $r['overview']['total']);
        $this->assertCount(4, $r['venues']['rows']);
        $this->assertSame([], $r['activity']['rows']);
        $this->assertSame(0, $r['attention']['count']);
        $this->assertStringContainsString('no management action', $r['conclusion']);
        $this->assertStringStartsWith('%PDF', ReportService::renderPdf($r));
    }

    public function test_period_report_uses_period_wording_and_dates(): void
    {
        $r = $this->build([$this->bk(1, 1, 'Pending HR Decision', '09:00', '10:00', ['stageAt' => '2030-03-01 02:00:00'])], [], 4, '2030-03-08');
        $this->assertSame('Operational Report', $r['meta']['title']);
        $this->assertSame('Date / Time', $r['meta']['whenHeader']);
        $this->assertStringContainsString('4 Mar', $r['attention']['pending']['rows'][0]['when']);
    }

    public function test_pdf_runs_to_several_pages_when_the_data_needs_it(): void
    {
        $b = [];
        for ($i = 1; $i <= 40; $i++) { $b[] = $this->bk($i, 1 + $i % 4, 'Pending HR Decision', '09:00', '10:00', ['stageAt' => '2030-03-01 02:00:00']); }
        $pdf = ReportService::renderPdf($this->build($b, [], 60));
        $this->assertGreaterThanOrEqual(2, preg_match_all('#/Type /Page #', $pdf));
    }
}
