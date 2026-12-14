<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The mission's QR Συμμετοχής (v3.524.0): scanning it signs the volunteer up
 * for one of the mission's shifts — pickMissionShiftForJoin() chooses it,
 * recordQrJoin() approves it on the spot if that shift still has room, or
 * leaves it PENDING otherwise. Pinned here:
 *
 *  1. pickMissionShiftForJoin() prefers the shift in progress right now, and
 *     skips a shift the volunteer already has a PENDING/APPROVED row on;
 *  2. recordQrJoin() approves when the shift has room, else leaves it PENDING;
 *  3. a shift/volunteer pair has at most one row (unique_participation):
 *     recordQrJoin() reactivates a leftover REJECTED/CANCELED row in place
 *     instead of inserting a second one, which the unique key would refuse;
 *  4. a second scan, once already PENDING/APPROVED, changes nothing;
 *  5. every text mission-join.php shows exists in Greek AND English.
 *
 * Runs inside a transaction that is always rolled back.
 */
final class QrJoinTest extends TestCase
{
    private int $userId;
    private int $missionId;

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->userId = (int) dbInsert(
            "INSERT INTO users (name, email, password) VALUES (?, ?, ?)",
            ['Qr Join Volunteer', 'qr-join-' . uniqid('', true) . '@example.invalid', 'x']
        );
        $typeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Qr Join Mission', 'Heraklion', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 86400), $typeId, STATUS_OPEN]
        );
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeShift(int $maxVolunteers = 5, int $offsetHours = 0): int
    {
        return (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time, max_volunteers) VALUES (?, ?, ?, ?)",
            [
                $this->missionId,
                date('Y-m-d H:i:s', time() - 3600 + $offsetHours * 3600),
                date('Y-m-d H:i:s', time() + 3600 + $offsetHours * 3600),
                $maxVolunteers,
            ]
        );
    }

    // ── 1. shift selection ──────────────────────────────────────────────────

    public function testPicksTheShiftInProgressNow(): void
    {
        $past = $this->makeShift(5, -10);
        $now = $this->makeShift(5, 0);
        $future = $this->makeShift(5, 10);

        $picked = pickMissionShiftForJoin($this->missionId, $this->userId);

        $this->assertSame($now, $picked['id']);
        $this->assertTrue($picked['has_room']);
    }

    public function testSkipsAShiftWithAnActiveParticipationAlready(): void
    {
        $shiftA = $this->makeShift();
        $shiftB = $this->makeShift(5, 1);
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)",
            [$shiftA, $this->userId, PARTICIPATION_APPROVED]
        );

        $picked = pickMissionShiftForJoin($this->missionId, $this->userId);

        $this->assertSame($shiftB, $picked['id']);
    }

    public function testNullWhenEveryShiftAlreadyHasAnActiveParticipation(): void
    {
        $shift = $this->makeShift();
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)",
            [$shift, $this->userId, PARTICIPATION_PENDING]
        );

        $this->assertNull(pickMissionShiftForJoin($this->missionId, $this->userId));
    }

    // ── 2. approve vs pending ────────────────────────────────────────────────

    public function testApprovesOnTheSpotWhenTheShiftHasRoom(): void
    {
        $shift = $this->makeShift(5);

        $result = recordQrJoin($shift, $this->userId, true);

        $this->assertTrue($result['created']);
        $this->assertSame(PARTICIPATION_APPROVED, $result['status']);
        $row = dbFetchOne("SELECT * FROM participation_requests WHERE id = ?", [$result['id']]);
        $this->assertSame($this->userId, (int) $row['decided_by']);
        $this->assertNotEmpty($row['decided_at']);
    }

    public function testLeavesItPendingWhenTheShiftIsFull(): void
    {
        $shift = $this->makeShift(1);

        $result = recordQrJoin($shift, $this->userId, false);

        $this->assertTrue($result['created']);
        $this->assertSame(PARTICIPATION_PENDING, $result['status']);
        $row = dbFetchOne("SELECT * FROM participation_requests WHERE id = ?", [$result['id']]);
        $this->assertNull($row['decided_by']);
        $this->assertNull($row['decided_at']);
    }

    // ── 3. reactivation instead of a duplicate row ──────────────────────────

    public function testReactivatesARejectedRowInPlaceInsteadOfInsertingASecondOne(): void
    {
        $shift = $this->makeShift(5);
        $oldPrId = (int) dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status, rejection_reason) VALUES (?, ?, ?, ?)",
            [$shift, $this->userId, PARTICIPATION_REJECTED, 'Δεν ταίριαζε η ημερομηνία']
        );

        $result = recordQrJoin($shift, $this->userId, true);

        $this->assertTrue($result['created']);
        $this->assertSame($oldPrId, $result['id'], 'the same row must be reactivated, not a second one inserted');
        $count = (int) dbFetchValue(
            "SELECT COUNT(*) FROM participation_requests WHERE shift_id = ? AND volunteer_id = ?",
            [$shift, $this->userId]
        );
        $this->assertSame(1, $count, 'unique_participation allows only one row per shift/volunteer pair');
        $row = dbFetchOne("SELECT * FROM participation_requests WHERE id = ?", [$oldPrId]);
        $this->assertSame(PARTICIPATION_APPROVED, $row['status']);
        $this->assertNull($row['rejection_reason']);
    }

    // ── 4. a second scan changes nothing ────────────────────────────────────

    public function testASecondScanOnceActiveChangesNothing(): void
    {
        $shift = $this->makeShift(5);
        $first = recordQrJoin($shift, $this->userId, true);

        $second = recordQrJoin($shift, $this->userId, true);

        $this->assertFalse($second['created']);
        $count = (int) dbFetchValue(
            "SELECT COUNT(*) FROM participation_requests WHERE shift_id = ? AND volunteer_id = ?",
            [$shift, $this->userId]
        );
        $this->assertSame(1, $count);
    }

    // ── 5. every text exists in both languages ──────────────────────────────

    public function testEveryTextTheJoinPageShowsExistsInGreekAndEnglish(): void
    {
        $strings = require __DIR__ . '/../includes/lang/war-room.php';
        $page = (string) file_get_contents(__DIR__ . '/../mission-join.php');

        preg_match_all("~'(join\\.[a-z_]+)'~", $page, $m);
        $keys = array_unique($m[1]);
        $this->assertGreaterThan(10, count($keys), 'the scan found too few keys to prove anything');

        foreach (['el', 'en'] as $lang) {
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $strings[$lang], "mission-join.php uses $key but '$lang' has no such text");
                $this->assertNotSame('', $strings[$lang][$key]);
            }
        }
        $greek = array_filter(array_keys($strings['el']), fn($k) => str_starts_with($k, 'join.'));
        $english = array_filter(array_keys($strings['en']), fn($k) => str_starts_with($k, 'join.'));
        $this->assertSame([], array_diff($greek, $english));
        $this->assertSame([], array_diff($english, $greek));
    }
}
