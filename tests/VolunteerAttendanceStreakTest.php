<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class VolunteerAttendanceStreakTest extends TestCase
{
    private int $missionId;
    private int $shiftId;

    protected function setUp(): void
    {
        db()->beginTransaction();
        $typeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES (?, ?, ?, ?, ?)",
            ['Streak Test Mission', 'Ηράκλειο', date('Y-m-d H:i:s', strtotime('-3 months')), date('Y-m-d H:i:s', strtotime('-3 months +1 hour')), $typeId]
        );
        $this->shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$this->missionId, date('Y-m-d H:i:s', strtotime('-3 months')), date('Y-m-d H:i:s', strtotime('-3 months +1 hour'))]
        );
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(): int
    {
        return (int) dbInsert(
            "INSERT INTO users (name, email, password, role, is_active) VALUES (?, ?, 'x', 'VOLUNTEER', 1)",
            ['Streak Test User', 'streak-' . uniqid('', true) . '@example.invalid']
        );
    }

    /** Inserts an attended participation on a shift whose start_time is $monthsAgo calendar months before now. */
    private function attendMonthsAgo(int $userId, int $monthsAgo, bool $training = false): void
    {
        $start = date('Y-m-d H:i:s', strtotime("first day of -$monthsAgo months 10:00:00"));
        $end = date('Y-m-d H:i:s', strtotime("first day of -$monthsAgo months 11:00:00"));
        // The BEFORE INSERT trigger trg_pr_set_training copies missions.is_training onto
        // participation_requests.is_training, so the training flag must live on the mission.
        $missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, is_training) VALUES (?, ?, ?, ?, ?, ?)",
            ['Streak Mission -' . $monthsAgo, 'Ηράκλειο', $start, $end, (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1"), $training ? 1 : 0]
        );
        $shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$missionId, $start, $end]
        );
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status, attended, is_training) VALUES (?, ?, ?, 1, ?)",
            [$shiftId, $userId, PARTICIPATION_APPROVED, $training ? 1 : 0]
        );
    }

    public function testNoAttendanceEverIsZero(): void
    {
        $userId = $this->makeUser();
        $this->assertSame(0, volunteerAttendanceStreak($userId));
    }

    public function testThreeConsecutiveMonthsIncludingThisOne(): void
    {
        $userId = $this->makeUser();
        $this->attendMonthsAgo($userId, 0);
        $this->attendMonthsAgo($userId, 1);
        $this->attendMonthsAgo($userId, 2);
        $this->assertSame(3, volunteerAttendanceStreak($userId));
    }

    public function testGapTwoMonthsAgoStopsTheCountAtTwo(): void
    {
        $userId = $this->makeUser();
        $this->attendMonthsAgo($userId, 0);
        $this->attendMonthsAgo($userId, 1);
        // month -2 has nothing
        $this->attendMonthsAgo($userId, 3);
        $this->assertSame(2, volunteerAttendanceStreak($userId));
    }

    public function testIncompleteCurrentMonthDoesNotBreakOrStartTheStreak(): void
    {
        $userId = $this->makeUser();
        // Nothing this month yet, but last month and the one before both have attendance.
        $this->attendMonthsAgo($userId, 1);
        $this->attendMonthsAgo($userId, 2);
        $this->assertSame(2, volunteerAttendanceStreak($userId));
    }

    public function testTrainingParticipationsDoNotCount(): void
    {
        $userId = $this->makeUser();
        $this->attendMonthsAgo($userId, 0, true);
        $this->assertSame(0, volunteerAttendanceStreak($userId));
    }
}
