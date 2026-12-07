<?php
declare(strict_types=1);

/**
 * Server-side support for the redesigned booking experience:
 *  - the optional event title (migration 17) is stored and returned
 *  - the availability endpoint tells the picker who holds a slot, what is only pending, and the day's window
 * Run against a *_Test database (see tests/README.md).
 */
final class BookingExperienceTest extends VbsTestCase
{
    private function hasColumn(string $table, string $col): bool
    {
        $s = $this->pdo->prepare("SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID(?) AND name = ?");
        $s->execute(['dbo.' . $table, $col]);
        return (int)$s->fetchColumn() > 0;
    }

    public function test_event_title_is_saved_and_returned(): void
    {
        if (!$this->hasColumn('Bookings', 'EventTitle')) {
            $this->markTestSkipped('Apply database/17_booking_experience.sql first.');
        }
        $d = $this->mkDept('BX Dept 1');
        $emp = $this->mkUser('Employee', 'bx1.emp', $d);
        $this->mkUser('ReviewingOfficer', 'bx1.ro');
        $v = $this->mkVenue('BX Hall 1');
        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00', ['title' => 'Budget planning']));
        $this->assertSame('Budget planning', $b['title']);
        $this->assertSame('Budget planning', BookingService::getById($b['id'])['title']);
    }

    public function test_a_booking_without_a_title_still_works(): void
    {
        $d = $this->mkDept('BX Dept 2');
        $emp = $this->mkUser('Employee', 'bx2.emp', $d);
        $this->mkUser('ReviewingOfficer', 'bx2.ro');
        $v = $this->mkVenue('BX Hall 2');
        $b = BookingService::create($emp, $this->payload($v, $this->date(), '09:00', '10:00'));
        $this->assertNull($b['title']);
    }

    public function test_availability_shows_who_holds_a_slot_only_to_the_owner_and_reviewers(): void
    {
        $d = $this->mkDept('BX Dept 3');
        $owner = $this->mkUser('Employee', 'bx3.owner', $d);
        $other = $this->mkUser('Employee', 'bx3.other', $d);
        $ro = $this->mkUser('ReviewingOfficer', 'bx3.ro');
        $v = $this->mkVenue('BX Hall 3');
        $date = $this->date();
        $id = $this->insertBooking($v, $owner['id'], $date, '10:00', '11:00', 'Approved', $d);

        $find = fn(array $u) => array_values(array_filter(
            BookingService::availability($v, $date, $date, $u)['blocks'],
            fn($b) => $b['start'] === '10:00'
        ))[0] ?? null;

        $seenByOther = $find($other);
        $this->assertNotNull($seenByOther, 'Everyone must see that the slot is taken.');
        $this->assertArrayNotHasKey('ref', $seenByOther, 'Other employees must not learn which booking holds it.');
        $this->assertFalse($seenByOther['mine']);

        $seenByOwner = $find($owner);
        $this->assertTrue($seenByOwner['mine']);
        $this->assertSame($id, $seenByOwner['id']);
        $this->assertArrayHasKey('ref', $seenByOwner);

        $this->assertArrayHasKey('ref', $find($ro), 'Reviewing Officers can see all bookings.');
    }

    public function test_availability_reports_pending_requests_without_blocking(): void
    {
        $d = $this->mkDept('BX Dept 4');
        $emp = $this->mkUser('Employee', 'bx4.emp', $d);
        $other = $this->mkUser('Employee', 'bx4.other', $d);
        $v = $this->mkVenue('BX Hall 4');
        $date = $this->date();
        $this->insertBooking($v, $emp['id'], $date, '13:00', '14:00', 'Pending HR Decision', $d);

        $a = BookingService::availability($v, $date, $date, $other);
        $this->assertSame([], array_values(array_filter($a['blocks'], fn($b) => $b['start'] === '13:00')), 'A pending request does not hold the slot.');
        $p = array_values(array_filter($a['pending'], fn($b) => $b['start'] === '13:00'));
        $this->assertCount(1, $p, 'But the person must be told someone already asked for it.');
        $this->assertSame('pending', $p[0]['kind']);
    }

    public function test_availability_returns_the_operating_window_for_every_day(): void
    {
        $emp = $this->mkUser('Employee', 'bx5.emp');
        $v = $this->mkVenue('BX Hall 5');
        $from = $this->date(3);
        $to = $this->date(5);
        $a = BookingService::availability($v, $from, $to, $emp);
        $this->assertCount(3, $a['days']);
        foreach ($a['days'] as $day) {
            $this->assertArrayHasKey('open', $day);
            $this->assertArrayHasKey('close', $day);
            $this->assertArrayHasKey('closed', $day);
        }
        $this->assertArrayHasKey('blackouts', $a);
    }

    // ---------------------------------------------------------------- equipment stock is one shared pool

    public function test_equipment_stock_is_one_pool_shared_by_every_venue(): void
    {
        $d = $this->mkDept('BX Dept 6');
        $emp = $this->mkUser('Employee', 'bx6.emp', $d);
        $a = $this->mkVenue('BX Hall 6A');
        $b = $this->mkVenue('BX Hall 6B');
        $date = $this->date();
        $opt = RequirementOptions::save(null, ['name' => 'BX Projector', 'maxQuantity' => 2, 'totalStock' => 2]);

        // An approved booking in hall A holds both projectors from 09:00 to 10:00.
        $held = $this->insertBooking($a, $emp['id'], $date, '09:00', '10:00', 'Approved', $d);
        RequirementOptions::attach($this->pdo, $held, [[$opt['id'], 'BX Projector', 2]]);

        $free = fn(string $start, string $end) => array_values(array_filter(
            RequirementOptions::availability($b, $date, $start, $end),
            fn($r) => $r['optionId'] === $opt['id']
        ))[0]['available'];

        $this->assertSame(0, $free('09:00', '10:00'), 'Hall B cannot use projectors that hall A already holds.');
        $this->assertSame(2, $free('13:00', '14:00'), 'Free again well after the turnaround gap.');
    }

    public function test_requirement_options_no_longer_have_a_stock_scope(): void
    {
        $o = RequirementOptions::save(null, ['name' => 'BX Whiteboard', 'maxQuantity' => 1, 'stockScope' => 'PerVenue']);
        $this->assertArrayNotHasKey('stockScope', $o, 'The "Stock is counted" setting was removed; an old client sending it is ignored.');
    }

    public function test_a_new_venue_has_no_facilities_until_they_are_listed(): void
    {
        $v = $this->mkVenue('BX Empty Room');
        $row = $this->pdo->prepare('SELECT Equipment FROM dbo.Venues WHERE VenueId = ?');
        $row->execute([$v]);
        $this->assertContains($row->fetchColumn(), [null, '']);
    }

    // ---------------------------------------------------------------- deleting requirement options

    public function test_an_option_nobody_requested_can_be_deleted(): void
    {
        $o = RequirementOptions::save(null, ['name' => 'BX Deletable', 'maxQuantity' => 1]);
        $this->assertSame('BX Deletable', RequirementOptions::remove((int)$o['id']));
        $left = $this->pdo->prepare('SELECT COUNT(*) FROM dbo.RequirementOptions WHERE OptionId = ?');
        $left->execute([$o['id']]);
        $this->assertSame(0, (int)$left->fetchColumn());
    }

    public function test_an_option_used_in_a_booking_cannot_be_deleted_so_history_is_kept(): void
    {
        $d = $this->mkDept('BX Dept 7');
        $emp = $this->mkUser('Employee', 'bx7.emp', $d);
        $v = $this->mkVenue('BX Hall 7');
        $o = RequirementOptions::save(null, ['name' => 'BX Used Option', 'maxQuantity' => 2, 'totalStock' => 5]);
        $b = $this->insertBooking($v, $emp['id'], $this->date(), '09:00', '10:00', 'Approved', $d);
        RequirementOptions::attach($this->pdo, $b, [[$o['id'], 'BX Used Option', 1]]);

        $this->assertRejected(fn() => RequirementOptions::remove((int)$o['id']), [409]);
        $kept = $this->pdo->prepare('SELECT COUNT(*) FROM dbo.RequirementOptions WHERE OptionId = ?');
        $kept->execute([$o['id']]);
        $this->assertSame(1, (int)$kept->fetchColumn(), 'The option and the booking history must both survive.');
    }

    public function test_deleting_an_option_that_does_not_exist_is_a_404(): void
    {
        $this->assertRejected(fn() => RequirementOptions::remove(99999999), [404]);
    }
}
