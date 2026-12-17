<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneLiveStreamRowTest extends TestCase
{
    private int $missionId;
    private int $droneId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Drone Row Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->droneId = (int) dbInsert("INSERT INTO drones (name, is_active, created_at) VALUES ('TESTDRONE', 1, NOW())");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    public function test_a_live_drone_appears_regardless_of_which_mission_requested_it(): void
    {
        dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );

        $rows = loadActiveLiveStreamsForMissionWithDrones($this->missionId);

        $droneRows = array_values(array_filter($rows, fn($r) => !empty($r['is_drone'])));
        $this->assertCount(1, $droneRows);
        $this->assertSame('live', $droneRows[0]['status']);
        $this->assertSame($this->droneId, (int) $droneRows[0]['drone_id']);
    }

    public function test_an_ended_drone_session_produces_no_row(): void
    {
        dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, ended_at, created_at) VALUES (?, 'ended', NOW(), NOW(), NOW())",
            [$this->droneId]
        );

        $rows = loadActiveLiveStreamsForMissionWithDrones($this->missionId);

        $this->assertCount(0, array_filter($rows, fn($r) => !empty($r['is_drone'])));
    }

    /**
     * Finding 3 (final whole-branch review): a drone's stale 'requested' row
     * used to be expired only within the context of the ONE mission that made
     * the request (expireStaleLiveStreams($requestingMissionId)). If that
     * mission is never polled again, the row would sit forever as a "waiting"
     * tile in every OTHER open mission's Action Room. This proves the fix by
     * using a SECOND, entirely different mission than the one that made the
     * request — not the requesting mission's own polling — to expire it.
     */
    public function test_a_stale_requested_row_expires_when_a_different_mission_polls(): void
    {
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $otherMissionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Other Mission (not the requester)', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->assertNotSame($this->missionId, $otherMissionId);

        $sessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, requested_for_mission_id, status, created_at)
             VALUES (?, ?, 'requested', DATE_SUB(NOW(), INTERVAL ? SECOND))",
            [$this->droneId, $this->missionId, MISSION_LIVE_REQUEST_EXPIRY_SECONDS + 10]
        );

        // Poll from $otherMissionId, NOT $this->missionId (the requesting one).
        $rows = loadActiveLiveStreamsForMissionWithDrones($otherMissionId);

        $this->assertCount(0, array_filter($rows, fn($r) => !empty($r['is_drone'])), 'the stale request must not appear as a tile anywhere');
        $this->assertSame('ended', dbFetchValue("SELECT status FROM drone_live_sessions WHERE id = ?", [$sessionId]));
        $this->assertSame('timeout', dbFetchValue("SELECT end_reason FROM drone_live_sessions WHERE id = ?", [$sessionId]));
    }
}
