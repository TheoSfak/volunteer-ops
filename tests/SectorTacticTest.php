<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** How a sector is to be searched: validation, what coverage measures it as, what the team is told. */
final class SectorTacticTest extends TestCase
{
    public function testInput(): void
    {
        $this->assertSame(['ok' => true, 'tactic' => 'hasty', 'spacing_m' => null], sectorTacticInput('hasty', '10'));
        $this->assertSame(['ok' => true, 'tactic' => null, 'spacing_m' => null], sectorTacticInput(null, null));
        $this->assertSame(['ok' => true, 'tactic' => null, 'spacing_m' => null], sectorTacticInput('', '10'));
        $this->assertSame(['ok' => true, 'tactic' => 'village', 'spacing_m' => null], sectorTacticInput('village', '10'));
        $this->assertSame(['ok' => true, 'tactic' => 'sweep', 'spacing_m' => 10], sectorTacticInput('sweep', '10'));
        foreach ([['sweep', ''], ['sweep', '0'], ['sweep', '51'], ['sweep', 'x'], ['nonsense', null]] as [$t, $s]) {
            $this->assertFalse(sectorTacticInput($t, $s)['ok'], "$t/$s");
        }
    }

    public function testCoverageTerrain(): void
    {
        $this->assertSame('urban', sectorCoverageTerrain('village', 'mountain'));
        $this->assertSame('urban', sectorCoverageTerrain('village', null));
        $this->assertSame('rural', sectorCoverageTerrain('sweep', 'urban'));
        $this->assertSame('rural', sectorCoverageTerrain('sweep', null));
        $this->assertSame('mountain', sectorCoverageTerrain('sweep', 'mountain'));
        $this->assertSame('urban', sectorCoverageTerrain(null, 'urban'));
        $this->assertNull(sectorCoverageTerrain(null, null));
    }

    public function testInstruction(): void
    {
        $this->assertNull(sectorTacticInstruction(null, null));
        $this->assertStringContainsString('10', (string) sectorTacticInstruction('sweep', 10, 'el'));
        $this->assertSame(t('sector.tactic.village_instruction', [], 'en'), sectorTacticInstruction('village', null, 'en'));
    }

    public function testDefaultConfig(): void
    {
        $c = sectorSearchConfig();
        $this->assertSame(['clear', 'medium', 'dense'], array_keys($c['spacing']));
        $this->assertGreaterThan(0, $c['sweepSpeedKmh']);
        $this->assertGreaterThan(0, $c['warnM2']);
    }

    public function testAssigningWithATacticStoresItAndTellsTheTeamAgainWhenItChanges(): void
    {
        db()->beginTransaction();
        try {
            $admin = $this->user();
            $member = $this->user();
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert(
                "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('Tactic', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)",
                [$type]
            );
            $mission = ['id' => $mid, 'title' => 'Tactic'];
            $shift = (int) dbInsert("INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, NOW(), NOW() + INTERVAL 1 HOUR)", [$mid]);
            dbInsert("INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)", [$shift, $member, PARTICIPATION_APPROVED]);
            dbInsert("INSERT INTO mission_action_room_participants (mission_id, user_id) VALUES (?, ?)", [$mid, $member]);
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'ΑΛΦΑ', 1, ?)", [$mid, $admin]);
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$team, $mid, $member]);
            $area = (int) dbInsert(
                "INSERT INTO mission_search_areas (mission_id, label, geo, created_by, created_at) VALUES (?, 'Π', ?, ?, NOW())",
                [$mid, json_encode([[35.0, 24.8], [35.0, 25.0], [35.2, 25.0]]), $admin]
            );
            $id = createMissionSector($mission, $admin, ['label' => 'Α', 'area_id' => (string) $area, 'geo' => json_encode([[35.0, 24.8], [35.0, 24.9], [35.1, 24.9]])])['id'];
            $notes = fn(): int => (int) dbFetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND data LIKE ?", [$member, '%"sectorId":' . $id . '}%']);

            assignMissionSector($mission, $admin, $id, $team, null, sectorTacticInput('sweep', '10'));
            $row = dbFetchOne("SELECT tactic, spacing_m, status FROM mission_search_sectors WHERE id = ?", [$id]);
            $this->assertSame(['sweep', 10, 'assigned'], [$row['tactic'], (int) $row['spacing_m'], $row['status']]);
            $this->assertSame(1, $notes());
            $message = (string) dbFetchValue("SELECT message FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$member]);
            $this->assertStringContainsString(sectorTacticInstruction('sweep', 10), $message);

            // Acknowledged, then the order changes: it has to be confirmed again.
            dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ?", [$member, $id]);
            assignMissionSector($mission, $admin, $id, $team, null, sectorTacticInput('sweep', '10'));
            $this->assertSame(1, $notes(), 'the same order again is not news');
            assignMissionSector($mission, $admin, $id, $team, null, sectorTacticInput('village', null));
            $this->assertSame(2, $notes());
            $this->assertNull(dbFetchValue("SELECT acknowledged_at FROM mission_search_sectors WHERE id = ?", [$id]));

            // No tactic sent (scenario, console): what was chosen stays.
            assignMissionSector($mission, $admin, $id, $team, null);
            $this->assertSame('village', dbFetchValue("SELECT tactic FROM mission_search_sectors WHERE id = ?", [$id]));

            $loaded = loadMissionSectorsForUser($mid, $admin, true, false)[0];
            $this->assertSame('village', $loaded['tactic']);
            $this->assertSame(t('sector.tactic.village'), $loaded['tactic_label']);
            $this->assertSame(t('sector.tactic.village_instruction'), $loaded['tactic_instruction']);
        } finally {
            db()->rollBack();
        }
    }

    public function testTheSettingsPageCarriesTheFiveValues(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../settings.php');
        foreach (['war_room_spacing_clear_m', 'war_room_spacing_medium_m', 'war_room_spacing_dense_m', 'war_room_sweep_speed_kmh', 'war_room_sector_warn_stremmata'] as $key) {
            // default, saved-field list, form control
            $this->assertGreaterThanOrEqual(3, substr_count($src, $key), $key);
        }
    }

    public function testTheTeamSeesTheInstructionAndAPostCanBeSentFromTheMap(): void
    {
        $page = \WarRoomSource::full();
        $this->assertGreaterThanOrEqual(2, substr_count($page, 'escapeHtml(item.tactic_instruction)'));
        $this->assertStringContainsString("item('cmd-post'", $page);
        $this->assertStringContainsString('function mapCommandPost(', $page);
    }

    public function testThePageKnowsHowManyPeopleEachTeamHas(): void
    {
        // Without it the assign window has no time estimate.
        $page = \WarRoomSource::full();
        $this->assertStringContainsString("'people' => count(\$t['members'])", $page);
        $this->assertStringContainsString('tm.people = (fresh.members || []).length', $page);
    }

    public function testLaneRules(): void
    {
        $this->assertSame(50, sectorLaneWidth('sweep', 10, 5));
        $this->assertNull(sectorLaneWidth('sweep', 10, 0));
        $this->assertNull(sectorLaneWidth('village', null, 5));
        $this->assertNull(sectorLaneWidth(null, null, 5));
        $this->assertSame(['ok' => true, 'lane_bearing' => null], sectorLaneBearingInput(''));
        $this->assertSame(['ok' => true, 'lane_bearing' => 0], sectorLaneBearingInput('0'));
        $this->assertSame(['ok' => true, 'lane_bearing' => 179], sectorLaneBearingInput('179'));
        foreach (['180', '-1', 'x', '1.5'] as $bad) {
            $this->assertFalse(sectorLaneBearingInput($bad)['ok'], $bad);
        }
    }

    public function testLanesAreFixedWhenTheOrderIsGiven(): void
    {
        db()->beginTransaction();
        try {
            $admin = $this->user();
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert(
                "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('Lanes', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)",
                [$type]
            );
            $mission = ['id' => $mid, 'title' => 'Lanes'];
            $team = fn(int $n, int $people): int => $this->team($mid, $admin, $n, $people);
            $five = $team(1, 5);
            $two = $team(2, 2);
            $area = (int) dbInsert(
                "INSERT INTO mission_search_areas (mission_id, label, geo, created_by, created_at) VALUES (?, 'Π', ?, ?, NOW())",
                [$mid, json_encode([[35.0, 24.8], [35.0, 25.0], [35.2, 25.0]]), $admin]
            );
            $id = createMissionSector($mission, $admin, ['label' => 'Α', 'area_id' => (string) $area, 'geo' => json_encode([[35.0, 24.8], [35.0, 24.9], [35.1, 24.9]])])['id'];
            $lanes = function () use ($id): array {
                $r = dbFetchOne("SELECT lane_width_m, lane_bearing FROM mission_search_sectors WHERE id = ?", [$id]);
                return [$r['lane_width_m'] === null ? null : (int) $r['lane_width_m'], $r['lane_bearing'] === null ? null : (int) $r['lane_bearing']];
            };
            $sweep = sectorTacticInput('sweep', '10');

            assignMissionSector($mission, $admin, $id, $five, null, $sweep);
            $this->assertSame([50, null], $lanes());
            // A sixth person joins: the order already given keeps its lanes.
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$five, $mid, $this->user()]);
            assignMissionSector($mission, $admin, $id, $five, null, $sweep);
            $this->assertSame([50, null], $lanes());

            dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ?", [$admin, $id]);
            assignMissionSector($mission, $admin, $id, $five, null, $sweep + ['lane_bearing' => 90]);
            $this->assertSame([50, 90], $lanes());
            $this->assertNull(dbFetchValue("SELECT acknowledged_at FROM mission_search_sectors WHERE id = ?", [$id]), 'turned lanes are a new order');

            // Another team, a caller that knows nothing of lanes: its own width, same direction.
            assignMissionSector($mission, $admin, $id, $two, null);
            $this->assertSame([20, 90], $lanes());
            assignMissionSector($mission, $admin, $id, null, null);
            $this->assertNull($lanes()[0]);

            assignMissionSector($mission, $admin, $id, $two, null, $sweep + ['lane_bearing' => null]);
            $loaded = loadMissionSectorsForUser($mid, $admin, true, false)[0];
            $this->assertSame([20, null], [$loaded['lane_width_m'], $loaded['lane_bearing']]);
        } finally {
            db()->rollBack();
        }
    }

    private function team(int $missionId, int $admin, int $number, int $people): int
    {
        $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'ΑΛΦΑ', ?, ?)", [$missionId, $number, $admin]);
        for ($i = 0; $i < $people; $i++) {
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$team, $missionId, $this->user()]);
        }
        return $team;
    }

    public function testTheAssignWindowShowsTheLanes(): void
    {
        $page = \WarRoomSource::full();
        $this->assertStringContainsString('assets/js/sector-lanes.js', $page);
        $this->assertStringContainsString('id="sectorAssignLanes"', $page);
        $this->assertStringContainsString("data.append('lane_bearing'", $page);
    }

    public function testTheTeamHasASectorScreen(): void
    {
        $page = \WarRoomSource::full();
        $this->assertStringContainsString('assets/js/war-room-sector-screen.js', $page);
        $this->assertStringContainsString('id="sectorScreen"', $page);
        $this->assertStringContainsString('sector-screen-btn', $page);
        $js = (string) file_get_contents(__DIR__ . '/../assets/js/war-room-sector-screen.js');
        $this->assertStringContainsString('mission-sector-coverage.php?mission_id=', $js);
    }

    public function testFinishingASweptSectorAsksWhatHappened(): void
    {
        $this->assertStringContainsString('sectorFinishOpen(', \WarRoomSource::full());
        $js = (string) file_get_contents(__DIR__ . '/../assets/js/war-room-sector-screen.js');
        $this->assertStringContainsString('function sectorFinishOpen(', $js);
        $this->assertStringContainsString("sectorSelfAdvance(st.id, 'completed'", $js);
    }

    public function testTheSectorListShowsCoverageAndTheTeamsNote(): void
    {
        $page = \WarRoomSource::full();
        $this->assertStringContainsString('function sectorListCoverageRefresh(', $page);
        $this->assertStringContainsString("l.to_status === 'completed'", $page);
    }

    public function testPointsAndTheZoneAroundALine(): void
    {
        $this->assertNull(sectorPointsInput('[[35,25]]', 2));
        $this->assertNull(sectorPointsInput('[[0,0],[35,25]]', 2));
        $this->assertNull(sectorPointsInput('nonsense', 2));
        $this->assertCount(2, sectorPointsInput('[[35,25],[35,25.001]]', 2));

        // A 100 m line going east: the zone is 25 m north and 25 m south of it.
        $east = 100 / (111320 * cos(deg2rad(35)));
        $zone = sectorLineZone([[35.0, 25.0], [35.0, 25.0 + $east]]);
        $this->assertCount(4, $zone);
        $lats = array_column($zone, 0);
        $this->assertEqualsWithDelta(50, (max($lats) - min($lats)) * 111320, 0.5);
    }

    public function testAHandDrawnSectorAndAHastyLine(): void
    {
        db()->beginTransaction();
        try {
            $admin = $this->user();
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert(
                "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('Draw', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)",
                [$type]
            );
            $mission = ['id' => $mid, 'title' => 'Draw'];
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, color, created_by) VALUES (?, 'A', 1, '#ff0000', ?)", [$mid, $admin]);

            $area = createFreeMissionSector($mission, $admin, ['label' => 'S1', 'shape' => 'area', 'points' => '[[35,25],[35,25.001],[35.001,25.001]]']);
            $line = createFreeMissionSector($mission, $admin, ['label' => 'R1', 'shape' => 'line', 'points' => '[[35.01,25],[35.01,25.002]]']);
            $this->assertTrue($area['ok'] && $line['ok']);
            $this->assertFalse(createFreeMissionSector($mission, $admin, ['label' => 'x', 'shape' => 'area', 'points' => '[[35,25],[35,25.001]]'])['ok']);

            $rows = array_column(loadMissionSectorsForUser($mid, $admin, true, false), null, 'id');
            $this->assertNull($rows[$area['id']]['path']);
            $this->assertSame('hasty', $rows[$line['id']]['tactic']);
            $this->assertCount(2, $rows[$line['id']]['path']);
            $this->assertCount(4, $rows[$line['id']]['geo']);
            $this->assertSame([true, true], array_column(loadMissionSearchAreasForUser($mid, true), 'is_solo'));

            // The line stays a line and the ground stays ground.
            $this->assertFalse(assignMissionSector($mission, $admin, $line['id'], $team, null, sectorTacticInput('sweep', '10'))['ok']);
            $this->assertFalse(assignMissionSector($mission, $admin, $area['id'], $team, null, sectorTacticInput('hasty', null))['ok']);
            $this->assertTrue(assignMissionSector($mission, $admin, $line['id'], $team, null, sectorTacticInput('hasty', null))['ok']);

            $areaId = $rows[$line['id']]['area_id'];
            dbExecute("DELETE FROM mission_search_sectors WHERE id = ?", [$line['id']]);
            deleteSoloSearchArea($areaId);
            $this->assertFalse((bool) dbFetchValue("SELECT 1 FROM mission_search_areas WHERE id = ?", [$areaId]));
        } finally {
            db()->rollBack();
        }
    }

    public function testTheCoordinatorCanDrawOnTheMap(): void
    {
        $page = \WarRoomSource::full();
        foreach (['assets/js/sector-draw.js', 'assets/js/war-room-sector-draw.js', 'id="sectorDrawAreaBtn"', 'id="sectorDrawLineBtn"', "item('cmd-sector'"] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $js = file_get_contents(__DIR__ . '/../assets/js/war-room-sector-draw.js');
        foreach (["action: 'create_free'", 'sectorSnap(', "groups: 'paths,tracks,roads,water'", 'openSectorAssignModal('] as $needle) {
            $this->assertStringContainsString($needle, $js);
        }
    }

    public function testAHastyRouteShowsAsALineAndHiddenAreasStayHidden(): void
    {
        $page = \WarRoomSource::full();
        foreach (['id="sectorAssignTacticRow"', 'SECTOR_SEARCH.hastySpeedKmh', '.filter(a => !a.is_solo)', 'L.polyline(item.path'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $this->assertStringContainsString('war_room_hasty_speed_kmh', file_get_contents(__DIR__ . '/../settings.php'));
    }

    public function testTheTeamFollowsTheRoute(): void
    {
        $js = file_get_contents(__DIR__ . '/../assets/js/war-room-sector-screen.js');
        $this->assertStringContainsString('sectorPathProgress(item.path', $js);
        $this->assertStringContainsString('L.polyline(item.path', $js);
        $this->assertStringContainsString('lat: sector.path[0][0]', \WarRoomSource::full());
    }

    private function user(): int
    {
        return (int) dbInsert("INSERT INTO users (name, email, password) VALUES ('Tactic', ?, 'x')", ['tac-' . uniqid('', true) . '@example.invalid']);
    }
}
