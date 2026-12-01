<?php
declare(strict_types=1);

/**
 * The approval workflow exactly as specified:
 *
 *   Employee  -> Manager validation -> Reviewing Officer decision -> Approved / Declined
 *   Manager   -> Reviewing Officer decision
 *   Reviewing Officer / Administrator -> an INDEPENDENT Reviewing Officer decision (never self, never automatic)
 *
 * Run against a *_Test database (see tests/README.md).
 */
final class WorkflowSpecTest extends VbsTestCase
{
    private function historyTo(int $bookingId): array
    {
        $s = $this->pdo->prepare('SELECT ToStatus FROM dbo.BookingStatusHistory WHERE BookingId = ? ORDER BY HistoryId');
        $s->execute([$bookingId]);
        return $s->fetchAll(PDO::FETCH_COLUMN);
    }

    private function notified(int $userId, int $bookingId): bool
    {
        $s = $this->pdo->prepare('SELECT COUNT(*) FROM dbo.Notifications WHERE UserId = ? AND LinkUrl LIKE ?');
        $s->execute([$userId, '%id=' . $bookingId]);
        return (int)$s->fetchColumn() > 0;
    }

    /**
     * Runs $fn with the seeded Reviewing Officers / Administrators switched off and no appointed validators,
     * so the test controls exactly who can decide. Everything is restored afterwards.
     */
    private function withOnlyTestReviewers(callable $fn): void
    {
        $seeded = $this->pdo->query(
            "SELECT u.UserId FROM dbo.Users u JOIN dbo.Roles r ON r.RoleId = u.RoleId
             WHERE r.RoleCode IN ('ReviewingOfficer','Administrator') AND u.IsActive = 1 AND u.Email NOT LIKE 'vbt.%'"
        )->fetchAll(PDO::FETCH_COLUMN);
        $appointed = Settings::get('final_validator_user_ids', '');
        try {
            foreach ($seeded as $id) {
                $this->pdo->exec('UPDATE dbo.Users SET IsActive = 0 WHERE UserId = ' . (int)$id);
            }
            Settings::set('final_validator_user_ids', '');
            $fn();
        } finally {
            foreach ($seeded as $id) {
                $this->pdo->exec('UPDATE dbo.Users SET IsActive = 1 WHERE UserId = ' . (int)$id);
            }
            Settings::set('final_validator_user_ids', (string)$appointed);
        }
    }

    // ---------------------------------------------------------------- A. Employee workflow

    public function test_employee_request_goes_manager_then_reviewing_officer_then_approved(): void
    {
        $d = $this->mkDept('WF Dept 1');
        $emp = $this->mkUser('Employee', 'wf1.emp', $d);
        $mgr = $this->mkUser('Manager', 'wf1.mgr', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf1.ro');
        $v = $this->mkVenue('WF Hall 1');

        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00'));
        $this->assertSame('Pending Manager Validation', $b['status']);
        $this->assertSame($mgr['id'], $b['departmentManagerId']);
        $this->assertTrue($this->notified($mgr['id'], $b['id']), 'The assigned Manager must be notified.');

        // Nobody but the department Manager can act at this stage - not even the Reviewing Officer.
        $this->assertRejected(fn() => BookingService::approve($ro, $b['id'], []), [403, 409]);
        $this->assertRejected(fn() => BookingService::decline($ro, $b['id'], ['reason' => 'x']), [403]);
        $this->assertRejected(fn() => BookingService::approve($emp, $b['id'], []), [403, 409]);

        $v2 = BookingService::validateByManager($mgr, $b['id'], ['notes' => 'ok']);
        $this->assertSame('Pending HR Decision', $v2['status']);
        $this->assertTrue($this->notified($ro['id'], $b['id']), 'The Reviewing Officer must be notified.');

        $done = BookingService::approve($ro, $b['id'], ['notes' => 'go ahead']);
        $this->assertSame('Approved', $done['status']);
        $this->assertTrue($this->notified($emp['id'], $b['id']), 'The requester must be notified of the decision.');
        $this->assertSame(
            ['Pending Manager Validation', 'Pending HR Decision', 'Approved'],
            $this->historyTo($b['id']),
            'Every step must be in the audit trail.'
        );
    }

    public function test_manager_rejection_stops_the_process_and_tells_the_employee(): void
    {
        $d = $this->mkDept('WF Dept 2');
        $emp = $this->mkUser('Employee', 'wf2.emp', $d);
        $mgr = $this->mkUser('Manager', 'wf2.mgr', $d);
        $v = $this->mkVenue('WF Hall 2');
        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00'));

        $r = BookingService::decline($mgr, $b['id'], ['reason' => 'Not needed']);
        $this->assertSame('Rejected by Manager', $r['status']);
        $this->assertTrue($this->notified($emp['id'], $b['id']));
        $this->assertNull(BookingService::findConflict($v, $this->date(), '09:00', '10:00', null), 'A rejected request must not hold the slot.');
    }

    public function test_employee_without_a_manager_is_escalated_and_the_bypass_is_recorded(): void
    {
        $d = $this->mkDept('WF Dept 3');
        $emp = $this->mkUser('Employee', 'wf3.emp', $d);
        $v = $this->mkVenue('WF Hall 3');
        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00'));

        $this->assertSame('Pending HR Decision', $b['status']);
        $this->assertNotEmpty($b['bypassReason'], 'The skipped manager stage must be recorded.');
    }

    // ---------------------------------------------------------------- B. Manager workflow

    public function test_manager_booking_goes_straight_to_the_reviewing_officer(): void
    {
        $d = $this->mkDept('WF Dept 4');
        $mgr = $this->mkUser('Manager', 'wf4.mgr', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf4.ro');
        $v = $this->mkVenue('WF Hall 4');
        $b = BookingService::create($mgr, $this->payload($v, $this->date(), '09:00', '10:00'));

        $this->assertSame('Pending HR Decision', $b['status']);
        $this->assertRejected(fn() => BookingService::validateByManager($mgr, $b['id'], []), [403, 409]);
        $this->assertRejected(fn() => BookingService::approve($mgr, $b['id'], []), [403]);
        $this->assertSame('Approved', BookingService::approve($ro, $b['id'], [])['status']);
    }

    // ---------------------------------------------------------------- C/D. Reviewing Officer + Administrator workflow

    public function test_reviewing_officer_booking_needs_another_reviewing_officer(): void
    {
        $ro = $this->mkUser('ReviewingOfficer', 'wf5.ro');
        $ro2 = $this->mkUser('ReviewingOfficer', 'wf5.ro2');
        $v = $this->mkVenue('WF Hall 5');
        $b = BookingService::create($ro, $this->payload($v, $this->date(), '09:00', '10:00'));

        $this->assertSame('Pending HR Decision', $b['status'], 'Never auto-approved.');
        $this->assertRejected(fn() => BookingService::approve($ro, $b['id'], []), [403]);
        $this->assertRejected(fn() => BookingService::decline($ro, $b['id'], ['reason' => 'x']), [403]);
        $this->assertRejected(fn() => BookingService::reschedule($ro, $b['id'], ['date' => $this->date(), 'startTime' => '11:00', 'endTime' => '12:00']), [403]);
        $this->assertFalse($this->notified($ro['id'], $b['id']), 'The requester is not asked to decide their own booking.');
        $this->assertTrue($this->notified($ro2['id'], $b['id']), 'The independent Reviewing Officer must be asked.');

        $this->assertSame('Approved', BookingService::approve($ro2, $b['id'], [])['status']);
    }

    public function test_administrator_privileges_do_not_bypass_the_workflow(): void
    {
        $admin = $this->mkUser('Administrator', 'wf6.admin');
        $emp = $this->mkUser('Employee', 'wf6.emp');
        $ro = $this->mkUser('ReviewingOfficer', 'wf6.ro');
        $v = $this->mkVenue('WF Hall 6');

        $own = BookingService::create($admin, $this->payload($v, $this->date(), '09:00', '10:00'));
        $this->assertSame('Pending HR Decision', $own['status']);
        $this->assertRejected(fn() => BookingService::approve($admin, $own['id'], []), [403]);

        // While Reviewing Officers exist, the Administrator is not the decision-maker for other people's bookings either.
        $theirs = $this->insertBooking($v, $emp['id'], $this->date(), '13:00', '14:00', 'Pending HR Decision');
        $this->assertRejected(fn() => BookingService::approve($admin, $theirs, []), [403]);
        $this->assertSame('Pending HR Decision', $this->statusOf($theirs));

        $this->assertSame('Approved', BookingService::approve($ro, $own['id'], [])['status']);
    }

    public function test_no_independent_reviewer_is_reported_clearly_instead_of_approving_or_getting_stuck(): void
    {
        $this->withOnlyTestReviewers(function (): void {
            $ro = $this->mkUser('ReviewingOfficer', 'wf7.ro');
            $v = $this->mkVenue('WF Hall 7');

            $r = $this->api(fn() => BookingService::create($ro, $this->payload($v, $this->date(), '09:00', '10:00')));
            $this->assertSame(409, $r->status);
            $this->assertStringContainsString('independent', strtolower($r->getMessage()));
            $this->assertSame(0, (int)$this->pdo->query("SELECT COUNT(*) FROM dbo.Bookings WHERE VenueId = $v")->fetchColumn(), 'Nothing must be saved.');
        });
    }

    public function test_another_administrator_is_the_fallback_when_no_other_reviewing_officer_exists(): void
    {
        $this->withOnlyTestReviewers(function (): void {
            $ro = $this->mkUser('ReviewingOfficer', 'wf8.ro');
            $admin = $this->mkUser('Administrator', 'wf8.admin');
            $v = $this->mkVenue('WF Hall 8');

            $b = BookingService::create($ro, $this->payload($v, $this->date(), '09:00', '10:00'));
            $this->assertSame('Pending HR Decision', $b['status']);
            $this->assertTrue($this->notified($admin['id'], $b['id']));
            $this->assertSame('Approved', BookingService::approve($admin, $b['id'], [])['status']);
        });
    }

    // ---------------------------------------------------------------- E. Rescheduling

    public function test_accepting_a_proposal_applies_it_as_rescheduled_and_keeps_the_original_in_history(): void
    {
        $d = $this->mkDept('WF Dept 9');
        $emp = $this->mkUser('Employee', 'wf9.emp', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf9.ro');
        $v = $this->mkVenue('WF Hall 9');
        $date = $this->date();
        $b = $this->insertBooking($v, $emp['id'], $date, '10:00', '11:00', 'Pending HR Decision', $d);

        $p = BookingService::reschedule($ro, $b, ['date' => $date, 'startTime' => '14:00', 'endTime' => '15:00', 'notes' => 'Room needed']);
        $this->assertSame('Reschedule Proposed', $p['status']);
        $this->assertSame('10:00', $p['startTime'], 'The original schedule must not change while the proposal is open.');
        $this->assertSame('14:00', $p['proposedStartTime']);
        $this->assertTrue($this->notified($emp['id'], $b));

        $r = BookingService::respondReschedule($emp, $b, ['accept' => true]);
        $this->assertSame('Rescheduled', $r['status']);
        $this->assertSame('14:00', $r['startTime']);
        $this->assertTrue($this->notified($ro['id'], $b), 'The proposer must hear the answer.');

        $hist = $this->pdo->prepare("SELECT Reason FROM dbo.BookingStatusHistory WHERE BookingId = ? AND ToStatus = 'Rescheduled'");
        $hist->execute([$b]);
        $this->assertStringContainsString('10:00', (string)$hist->fetchColumn(), 'The original schedule must stay on record.');
    }

    public function test_declining_a_proposal_keeps_the_original_schedule_and_previous_status(): void
    {
        $d = $this->mkDept('WF Dept 10');
        $emp = $this->mkUser('Employee', 'wf10.emp', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf10.ro');
        $v = $this->mkVenue('WF Hall 10');
        $date = $this->date();

        // From the review queue ...
        $q = $this->insertBooking($v, $emp['id'], $date, '10:00', '11:00', 'Pending HR Decision', $d);
        BookingService::reschedule($ro, $q, ['date' => $date, 'startTime' => '14:00', 'endTime' => '15:00']);
        $r = BookingService::respondReschedule($emp, $q, ['accept' => false]);
        $this->assertSame('Pending HR Decision', $r['status']);
        $this->assertSame('10:00', $r['startTime']);
        $this->assertNull($r['proposedDate']);

        // ... and from a confirmed booking.
        $a = $this->insertBooking($v, $emp['id'], $date, '08:00', '09:00', 'Approved', $d);
        BookingService::reschedule($ro, $a, ['date' => $date, 'startTime' => '16:00', 'endTime' => '17:00']);
        $r2 = BookingService::respondReschedule($emp, $a, ['accept' => false]);
        $this->assertSame('Approved', $r2['status']);
        $this->assertSame('08:00', $r2['startTime']);
    }

    public function test_a_proposal_into_an_occupied_slot_is_refused(): void
    {
        $d = $this->mkDept('WF Dept 11');
        $emp = $this->mkUser('Employee', 'wf11.emp', $d);
        $other = $this->mkUser('Employee', 'wf11.other', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf11.ro');
        $v = $this->mkVenue('WF Hall 11');
        $date = $this->date();
        $b = $this->insertBooking($v, $emp['id'], $date, '10:00', '11:00', 'Pending HR Decision', $d);
        $this->insertBooking($v, $other['id'], $date, '14:00', '15:00', 'Approved', $d);

        $this->assertRejected(fn() => BookingService::reschedule($ro, $b, ['date' => $date, 'startTime' => '14:00', 'endTime' => '15:00']), [409, 422]);
        $this->assertSame('Pending HR Decision', $this->statusOf($b));
    }

    // ---------------------------------------------------------------- F. Lists and permissions

    public function test_pending_requests_only_list_what_awaits_the_logged_in_user(): void
    {
        $d = $this->mkDept('WF Dept 12');
        $emp = $this->mkUser('Employee', 'wf12.emp', $d);
        $mgr = $this->mkUser('Manager', 'wf12.mgr', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf12.ro');
        $ro2 = $this->mkUser('ReviewingOfficer', 'wf12.ro2');
        $admin = $this->mkUser('Administrator', 'wf12.admin');
        $v = $this->mkVenue('WF Hall 12');
        $date = $this->date();

        $atManager = $this->insertBooking($v, $emp['id'], $date, '09:00', '10:00', 'Pending Manager Validation', $d, $mgr['id']);
        $atFinal = $this->insertBooking($v, $emp['id'], $date, '10:00', '11:00', 'Pending HR Decision', $d);
        $roOwn = $this->insertBooking($v, $ro['id'], $date, '11:00', '12:00', 'Pending HR Decision');

        $ids = fn(array $u) => array_column(BookingService::listForUser($u, ['scope' => 'awaiting', 'venueId' => $v]), 'id');

        $this->assertSame([$atManager], $ids($mgr));
        $this->assertEqualsCanonicalizing([$atFinal], $ids($ro), 'A Reviewing Officer never sees their own booking as awaiting their action.');
        $this->assertEqualsCanonicalizing([$atFinal, $roOwn], $ids($ro2));
        $this->assertSame([], $ids($admin), 'The Administrator only decides as a fallback.');
        $this->assertSame([], $ids($emp));
    }

    public function test_the_details_page_gets_the_actions_the_user_may_take(): void
    {
        $d = $this->mkDept('WF Dept 13');
        $emp = $this->mkUser('Employee', 'wf13.emp', $d);
        $mgr = $this->mkUser('Manager', 'wf13.mgr', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'wf13.ro');
        $v = $this->mkVenue('WF Hall 13');

        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00'));
        $this->assertTrue(BookingService::actionsFor($mgr, $b)['canValidate']);
        $this->assertFalse(BookingService::actionsFor($ro, $b)['canDecide'], 'Not yet - it is still with the Manager.');
        $this->assertFalse(BookingService::actionsFor($emp, $b)['canValidate']);

        $b = BookingService::validateByManager($mgr, $b['id'], []);
        $this->assertTrue(BookingService::actionsFor($ro, $b)['canDecide']);
        $this->assertFalse(BookingService::actionsFor($mgr, $b)['canDecide']);
        $this->assertFalse(BookingService::actionsFor($emp, $b)['canDecide']);
    }

    public function test_no_booking_ever_uses_the_retired_manager_validated_status(): void
    {
        $d = $this->mkDept('WF Dept 14');
        $emp = $this->mkUser('Employee', 'wf14.emp', $d);
        $mgr = $this->mkUser('Manager', 'wf14.mgr', $d);
        $this->mkUser('ReviewingOfficer', 'wf14.ro');
        $v = $this->mkVenue('WF Hall 14');
        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00'));
        BookingService::validateByManager($mgr, $b['id'], []);
        $this->assertNotContains('Manager Validated', $this->historyTo($b['id']));
    }
}
