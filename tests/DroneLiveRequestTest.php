<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneLiveRequestTest extends TestCase
{
    private int $missionId;
    private int $shiftId;
    private int $adminId;
    private int $pilotId;
    private int $droneId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->adminId = $this->makeUser('Drone Admin');
        $this->pilotId = $this->makeUser('Drone Pilot');
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Drone Request Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$this->missionId, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 3600)]
        );
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)",
            [$this->shiftId, $this->pilotId, PARTICIPATION_APPROVED]
        );
        $this->droneId = (int) dbInsert("INSERT INTO drones (name, is_active, created_at) VALUES ('TESTDRONE', 1, NOW())");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(string $name): int
    {
        return (int) dbInsert("INSERT INTO users (name, email, password) VALUES (?, ?, ?)", [$name, 'dlr-' . uniqid('', true) . '@example.invalid', 'x']);
    }

    public function test_requesting_from_an_active_participant_creates_a_requested_session_and_an_order(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $result = createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        $this->assertTrue($result['ok']);
        $row = dbFetchOne(
            "SELECT status, pilot_user_id, requested_for_mission_id, order_id FROM drone_live_sessions WHERE drone_id = ? ORDER BY id DESC LIMIT 1",
            [$this->droneId]
        );
        $this->assertSame('requested', $row['status']);
        $this->assertSame($this->pilotId, (int) $row['pilot_user_id']);
        $this->assertSame($this->missionId, (int) $row['requested_for_mission_id']);
        $this->assertNotNull($row['order_id']);
    }

    public function test_requesting_from_someone_not_an_active_participant_is_refused(): void
    {
        $outsider = $this->makeUser('Not On Shift');
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $result = createDroneLiveRequest($mission, $this->adminId, $this->droneId, $outsider);

        $this->assertFalse($result['ok']);
    }

    public function test_a_second_request_closes_the_first_open_session_for_the_same_drone(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        $this->assertSame(
            1,
            (int) dbFetchValue("SELECT COUNT(*) FROM drone_live_sessions WHERE drone_id = ? AND status <> 'ended'", [$this->droneId])
        );
    }

    /**
     * Finding 2 (final whole-branch review): a drone's RTMP feed, once live,
     * keeps streaming with no accept step and no new track_published ever
     * firing again - unlike the phone flow's prior session, which always gets
     * a fresh one because the operator has to actively start a NEW stream.
     * Requesting an already-live drone must therefore be a no-op on its live
     * session, not an end-and-reinsert that would drop the tile back to
     * "waiting for pilot" while video is still actually flowing.
     */
    public function test_requesting_an_already_live_drone_leaves_its_session_untouched(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        $liveSessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );

        $result = createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        $this->assertTrue($result['ok']);
        $this->assertTrue($result['already_live'] ?? false);
        $row = dbFetchOne("SELECT id, status FROM drone_live_sessions WHERE drone_id = ? ORDER BY id DESC LIMIT 1", [$this->droneId]);
        $this->assertSame($liveSessionId, (int) $row['id'], 'the live row must not be ended-and-reinserted');
        $this->assertSame('live', $row['status']);
        $this->assertSame(
            1,
            (int) dbFetchValue("SELECT COUNT(*) FROM drone_live_sessions WHERE drone_id = ?", [$this->droneId]),
            'no new requested row should have been created'
        );
    }

    public function test_an_unanswered_drone_request_expires_like_a_phone_request_does(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);
        dbExecute(
            "UPDATE drone_live_sessions SET created_at = DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE drone_id = ?",
            [MISSION_LIVE_REQUEST_EXPIRY_SECONDS + 10, $this->droneId]
        );

        expireStaleLiveStreams($this->missionId);

        $this->assertSame('ended', dbFetchValue("SELECT status FROM drone_live_sessions WHERE drone_id = ? ORDER BY id DESC LIMIT 1", [$this->droneId]));
    }

    public function test_pilot_prefilter_reads_the_teams_drone_pilot_id_for_this_mission(): void
    {
        $teamId = (int) dbInsert(
            "INSERT INTO mission_teams (mission_id, codename, team_number, drone_pilot_id, created_by) VALUES (?, 'ALPHA', 1, ?, ?)",
            [$this->missionId, $this->pilotId, $this->adminId]
        );
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$teamId, $this->missionId, $this->pilotId]);

        $ids = missionDroneTeamPilotIds($this->missionId);

        $this->assertSame([$this->pilotId], $ids);
    }
}
