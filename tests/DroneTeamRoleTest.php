<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneTeamRoleTest extends TestCase
{
    private int $missionId;
    private int $teamId;
    private int $pilotId;
    private int $assistantId;
    private int $adminId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->adminId = $this->makeUser('DTR Admin');
        $this->pilotId = $this->makeUser('DTR Pilot');
        $this->assistantId = $this->makeUser('DTR Assistant');
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Drone Role Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->teamId = (int) dbInsert(
            "INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'ALPHA', 1, ?)",
            [$this->missionId, $this->adminId]
        );
        foreach ([$this->pilotId, $this->assistantId] as $id) {
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$this->teamId, $this->missionId, $id]);
        }
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(string $name): int
    {
        return (int) dbInsert("INSERT INTO users (name, email, password) VALUES (?, ?, ?)", [$name, 'dtr-' . uniqid('', true) . '@example.invalid', 'x']);
    }

    public function test_setting_drone_pilot_and_assistant_together_persists_both(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $error = updateMissionTeam($mission, $this->teamId, [
            'drone_pilot_id' => $this->pilotId,
            'drone_assistant_id' => $this->assistantId,
        ]);

        $this->assertNull($error);
        $team = dbFetchOne("SELECT drone_pilot_id, drone_assistant_id FROM mission_teams WHERE id = ?", [$this->teamId]);
        $this->assertSame($this->pilotId, (int) $team['drone_pilot_id']);
        $this->assertSame($this->assistantId, (int) $team['drone_assistant_id']);
    }

    public function test_a_pilot_who_is_not_a_team_member_is_refused(): void
    {
        $outsider = $this->makeUser('DTR Outsider');
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $error = updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => $outsider]);

        $this->assertNotNull($error);
    }

    public function test_clearing_the_pilot_sets_it_back_to_null(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => $this->pilotId]);

        updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => 0]);

        $this->assertNull(dbFetchValue("SELECT drone_pilot_id FROM mission_teams WHERE id = ?", [$this->teamId]));
    }

    public function test_mission_drone_roles_maps_user_to_pilot_or_assistant(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => $this->pilotId, 'drone_assistant_id' => $this->assistantId]);

        $roles = missionDroneRoles($this->missionId);

        $this->assertSame('pilot', $roles[$this->pilotId]);
        $this->assertSame('assistant', $roles[$this->assistantId]);
    }

    public function test_pilot_badge_is_empty_for_someone_with_no_role(): void
    {
        $this->assertSame('', dronePilotBadgeHtml($this->assistantId));
    }
}
