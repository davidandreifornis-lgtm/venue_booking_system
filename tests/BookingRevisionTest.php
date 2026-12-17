<?php
declare(strict_types=1);

/**
 * Whole-booking editing and its documentation:
 *  - a requester can change EVERYTHING on a booking sent back for revision (not only date and time)
 *  - a Reviewing Officer can edit the WHOLE booking through an emergency override
 *  - every change (who, when, why, old -> new per field) is saved in dbo.BookingRevisions / BookingRevisionChanges
 * Needs database/19_booking_revisions.sql. Run against a *_Test database (see tests/README.md).
 */
final class BookingRevisionTest extends VbsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (!BookingChangeService::available($this->pdo)) {
            $this->markTestSkipped('Apply database/19_booking_revisions.sql first.');
        }
    }

    private function optionId(string $name): int
    {
        $s = $this->pdo->prepare('SELECT OptionId FROM dbo.RequirementOptions WHERE Name = ?');
        $s->execute([$name]);
        $id = $s->fetchColumn();
        if ($id) {
            return (int)$id;
        }
        $i = $this->pdo->prepare('INSERT INTO dbo.RequirementOptions (Name, MaxQuantity) OUTPUT INSERTED.OptionId VALUES (?, 5)');
        $i->execute([$name]);
        return (int)$i->fetchColumn();
    }

    public function test_requester_revision_changes_every_field_and_documents_each_one(): void
    {
        $d1 = $this->mkDept('RV Dept 1a');
        $d2 = $this->mkDept('RV Dept 1b');
        $mgr = $this->mkUser('Manager', 'rv1.mgr', $d1);
        $emp = $this->mkUser('Employee', 'rv1.emp', $d1);
        $this->mkUser('ReviewingOfficer', 'rv1.ro');
        $v1 = $this->mkVenue('RV Hall 1a', 20);
        $v2 = $this->mkVenue('RV Hall 1b', 40);
        $date = $this->date(20);
        $newDate = $this->date(21);
        $id = $this->insertBooking($v1, $emp['id'], $date, '09:00', '10:00', 'Revision Requested', $d1, $mgr['id']);

        $res = BookingService::resubmit($emp, $id, [
            'title' => 'New title', 'eventType' => 'Training', 'purpose' => 'Completely new purpose', 'attendees' => 12,
            'departmentId' => $d2, 'venueId' => $v2, 'date' => $newDate, 'startTime' => '13:00', 'endTime' => '15:00',
            'additionalRequirements' => 'Need a ramp', 'requirements' => [['optionId' => $this->optionId('VBT Projector'), 'quantity' => 2]],
            'note' => 'Applied the manager comments',
        ]);

        $log = BookingChangeService::forBooking($id);
        $this->assertCount(1, $log);
        $this->assertSame('Revision', $log[0]['type']);
        $this->assertSame('Applied the manager comments', $log[0]['reason']);
        $keys = array_column($log[0]['changes'], 'key');
        foreach (['purpose', 'attendees', 'department', 'venue', 'date', 'time', 'equipment', 'remarks', 'eventType'] as $k) {
            $this->assertContains($k, $keys, "The change to '$k' must be documented.");
        }
        $venueChange = array_values(array_filter($log[0]['changes'], fn($c) => $c['key'] === 'venue'))[0];
        $this->assertStringContainsString('RV Hall 1b', (string)$venueChange['new']);
        $this->assertSame($v2, (int)$this->row($id)['VenueId']);
        $this->assertSame($d2, (int)$this->row($id)['DepartmentId']);
        $this->assertContains($res['status'], ['Pending Manager Validation', 'Pending HR Decision']);
        $saved = BookingService::getById($id)['requirements'];
        $this->assertSame('VBT Projector', $saved[0]['name']);
        $this->assertSame(2, (int)$saved[0]['quantity']);
    }

    public function test_resubmitting_without_changes_is_still_recorded(): void
    {
        $d = $this->mkDept('RV Dept 2');
        $mgr = $this->mkUser('Manager', 'rv2.mgr', $d);
        $emp = $this->mkUser('Employee', 'rv2.emp', $d);
        $this->mkUser('ReviewingOfficer', 'rv2.ro');
        $v = $this->mkVenue('RV Hall 2');
        $id = $this->insertBooking($v, $emp['id'], $this->date(20), '09:00', '10:00', 'Revision Requested', $d, $mgr['id']);

        BookingService::resubmit($emp, $id, ['note' => 'Nothing needed fixing']);

        $log = BookingChangeService::forBooking($id);
        $this->assertCount(1, $log);
        $this->assertSame(0, $log[0]['changeCount']);
    }

    public function test_override_edits_the_whole_booking_and_documents_it(): void
    {
        $d = $this->mkDept('RV Dept 3');
        $emp = $this->mkUser('Employee', 'rv3.emp', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'rv3.ro');
        $v = $this->mkVenue('RV Hall 3', 30);
        $date = $this->date(20);
        $id = $this->insertBooking($v, $emp['id'], $date, '10:00', '11:00', 'Approved', $d);

        BookingService::emergencyOverride($ro, $id, [
            'mode' => 'edit', 'reason' => 'Board meeting needs the exact time',
            'title' => 'Moved by the board', 'purpose' => 'Updated purpose', 'attendees' => 9,
            'venueId' => $v, 'date' => $date, 'startTime' => '14:00', 'endTime' => '15:00',
            'additionalRequirements' => 'Bring extension cords',
        ]);

        $row = $this->row($id);
        $this->assertSame('Rescheduled', $row['Status']);
        $this->assertSame('Updated purpose', $row['Purpose']);
        $this->assertSame(9, (int)$row['Attendees']);
        $log = BookingChangeService::forBooking($id);
        $this->assertCount(1, $log);
        $this->assertSame('Override', $log[0]['type']);
        $this->assertSame('Moved', $log[0]['action']);
        $this->assertSame('Board meeting needs the exact time', $log[0]['reason']);
        $this->assertGreaterThanOrEqual(4, $log[0]['changeCount']);
        $this->assertSame($ro['id'], $log[0]['changedById']);
    }

    public function test_override_that_only_changes_details_keeps_the_original_approval(): void
    {
        $d = $this->mkDept('RV Dept 4');
        $emp = $this->mkUser('Employee', 'rv4.emp', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'rv4.ro');
        $v = $this->mkVenue('RV Hall 4', 30);
        $id = $this->insertBooking($v, $emp['id'], $this->date(20), '10:00', '11:00', 'Approved', $d);

        BookingService::emergencyOverride($ro, $id, ['mode' => 'edit', 'reason' => 'Correct the head count', 'attendees' => 18]);

        $this->assertSame('Approved', $this->statusOf($id), 'A detail-only edit must not reschedule the booking.');
        $this->assertSame(18, (int)$this->row($id)['Attendees']);
        $this->assertSame(['attendees'], array_column(BookingChangeService::forBooking($id)[0]['changes'], 'key'));
    }

    public function test_override_with_no_difference_is_refused_and_cancel_is_documented(): void
    {
        $d = $this->mkDept('RV Dept 5');
        $emp = $this->mkUser('Employee', 'rv5.emp', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'rv5.ro');
        $v = $this->mkVenue('RV Hall 5');
        $id = $this->insertBooking($v, $emp['id'], $this->date(20), '10:00', '11:00', 'Approved', $d);

        $this->assertRejected(fn() => BookingService::emergencyOverride($ro, $id, ['mode' => 'edit', 'reason' => 'x', 'attendees' => 5]), [422]);

        BookingService::emergencyOverride($ro, $id, ['mode' => 'cancel', 'reason' => 'Urgent maintenance']);
        $log = BookingChangeService::forBooking($id);
        $this->assertCount(1, $log);
        $this->assertSame('Cancelled', $log[0]['action']);
        $this->assertSame('Urgent maintenance', $log[0]['reason']);
    }

    public function test_diff_only_lists_what_really_changed(): void
    {
        $before = BookingChangeService::snapshotFromValues([
            'title' => 'A', 'venue' => 'Hall', 'date' => '2030-01-05', 'startTime' => '09:00:00', 'endTime' => '10:00:00',
            'attendees' => 5, 'requirements' => [['name' => 'Projector', 'quantity' => 1]],
        ]);
        $after = BookingChangeService::snapshotFromValues([
            'title' => 'A ', 'venue' => 'Hall', 'date' => '2030-01-05', 'startTime' => '09:00', 'endTime' => '11:00',
            'attendees' => '5', 'requirements' => [['name' => 'Projector', 'quantity' => 2]],
        ]);
        $keys = array_column(BookingChangeService::diff($before, $after), 'key');
        $this->assertSame(['time', 'equipment'], $keys);
    }
}
