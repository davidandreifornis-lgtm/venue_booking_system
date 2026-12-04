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
}
