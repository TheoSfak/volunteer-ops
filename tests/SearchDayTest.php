<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/functions-ring-area.php';

use PHPUnit\Framework\TestCase;

final class SearchDayTest extends TestCase
{
    public function testTheDayChangesAtSixInTheMorning(): void
    {
        $this->assertSame('2026-12-21', searchDayOf(strtotime('2026-12-22 05:59:59')));
        $this->assertSame('2026-12-22', searchDayOf(strtotime('2026-12-22 06:00:00')));
    }

    public function testTheDayAsked(): void
    {
        $now = strtotime('2026-12-22 02:00:00');
        $this->assertSame('2026-12-21', searchDayInput('today', $now));
        $this->assertSame('2026-12-20', searchDayInput('yesterday', $now));
        $this->assertSame('2026-12-01', searchDayInput('2026-12-01', $now));
        foreach (['', 'all', 'x', '2026-13-40'] as $raw) {
            $this->assertNull(searchDayInput($raw, $now), $raw);
        }
        $this->assertSame(['', []], searchDaySql(null));
        $this->assertSame(['2026-12-21 06:00:00', '2026-12-22 06:00:00'], searchDaySql('2026-12-21')[1]);
    }

    /** A mission with one walker: 10 minutes on 20/12 and 10 minutes on 21/12, at two places. */
    public static function walkedMission(): array
    {
        $user = (int) dbInsert("INSERT INTO users (name, email, password, role, is_active) VALUES ('d6', 'd6-" . uniqid() . "@example.test', 'x', 'SYSTEM_ADMIN', 1)");
        $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $mid = (int) dbInsert("INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('d6', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)", [$type]);
        dbInsert("INSERT INTO mission_missing_persons (mission_id, full_name, subject_category, last_seen_lat, last_seen_lng) VALUES (?, 'x', 'elderly', 35.0, 25.0)", [$mid]);
        $shift = (int) dbInsert("INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, '2026-12-20 08:00:00', '2026-12-22 08:00:00')", [$mid]);
        foreach ([['2026-12-20 10:00:00', 35.0000], ['2026-12-20 10:10:00', 35.0000], ['2026-12-21 10:00:00', 35.0012], ['2026-12-21 10:10:00', 35.0012]] as [$at, $lat]) {
            dbInsert("INSERT INTO volunteer_pings (user_id, shift_id, lat, lng, accuracy_meters, created_at) VALUES (?, ?, ?, 25.0, 8, ?)", [$user, $shift, $lat, $at]);
        }
        return ['mission' => $mid, 'user' => $user];
    }

    public function testTheHeatOfOneDay(): void
    {
        db()->beginTransaction();
        try {
            $mid = self::walkedMission()['mission'];
            $all = computeMissionCoverageHeat($mid);
            $one = computeMissionCoverageHeat($mid, '2026-12-21');
            $this->assertSame(4, $all['fixes']);
            $this->assertSame(2, $one['fixes']);
            $this->assertLessThan(count($all['cells']), count($one['cells']));
            $this->assertNotSame($all['sig'], $one['sig']);
            $this->assertSame([], computeMissionCoverageHeat($mid, '2026-12-19')['cells']);
        } finally {
            db()->rollBack();
        }
    }

    public function testMarkedGroundAndTheFiguresOfOneDay(): void
    {
        db()->beginTransaction();
        try {
            ['mission' => $mid, 'user' => $user] = self::walkedMission();
            $mission = ['id' => $mid];
            $sum = fn(array $d, string $k) => array_sum(array_column($d['rows'], $k));

            $all = computeMissionRingArea($mid);
            $one = computeMissionRingArea($mid, '2026-12-21');
            $this->assertLessThan($sum($all, 'searched_m2'), $sum($one, 'searched_m2'));
            $this->assertSame($sum($all, 'left_m2'), $sum($one, 'left_m2'), 'what is left does not depend on the day looked at');

            $this->assertFalse(createSearchedArea($mission, $user, null, '[[35,25]]', null)['ok']);
            $this->assertFalse(createSearchedArea($mission, $user, 999999, '', null)['ok']);
            $made = createSearchedArea($mission, $user, null, '[[35.002,25.002],[35.002,25.004],[35.004,25.004]]', '2026-12-20');
            $this->assertTrue($made['ok']);

            $after = computeMissionRingArea($mid);
            $this->assertGreaterThan(0, $sum($after, 'manual_m2'));
            $this->assertSame($sum($all, 'left_m2') - $sum($after, 'manual_m2'), $sum($after, 'left_m2'));
            $this->assertSame($sum($all, 'searched_m2'), $sum($after, 'searched_m2'), 'a mark is not a GPS trail');
            $this->assertSame('20/12', $after['manual'][0]['day']);
            $this->assertSame(0, $sum(computeMissionRingArea($mid, '2026-12-21'), 'manual_m2'));
            $this->assertNotSame($all['sig'], $after['sig']);

            $this->assertFalse(deleteSearchedArea($mid + 999, $made['id']));
            $this->assertTrue(deleteSearchedArea($mid, $made['id']));
        } finally {
            db()->rollBack();
        }
    }

    public function testContinueTomorrowFreesTheTeamUntilTheSectorIsDone(): void
    {
        db()->beginTransaction();
        try {
            ['mission' => $mid, 'user' => $user] = self::walkedMission();
            $mission = ['id' => $mid, 'title' => 'd6', 'responsible_user_id' => null];
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'A', 1, ?)", [$mid, $user]);
            $area = (int) dbInsert("INSERT INTO mission_search_areas (mission_id, label, geo) VALUES (?, 'a', '[[35,25],[35.001,25],[35.001,25.001]]')", [$mid]);
            $sector = (int) dbInsert("INSERT INTO mission_search_sectors (mission_id, area_id, team_id, label, geo, status, acknowledged_at) VALUES (?, ?, ?, 's', '[[35,25],[35.001,25],[35.001,25.001]]', 'in_progress', NOW())", [$mid, $area, $team]);
            $load = fn() => loadMissionSectorsForUser($mid, $user, true, false)[0];

            $this->assertFalse($load()['continue']);
            $this->assertTrue(continueSectorTomorrow($mission, $user, $sector, true)['ok']);
            $item = $load();
            $this->assertTrue($item['continue']);
            $this->assertNull($item['team_id']);
            $this->assertSame('not_started', $item['status']);
            $this->assertNull($item['acknowledged_at']);

            dbInsert("INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, user_id, created_at) VALUES (?, 'in_progress', 'completed', ?, NOW())", [$sector, $user]);
            $this->assertFalse($load()['continue'], 'completed since: nothing left to continue');

            dbExecute("UPDATE mission_search_sectors SET status = 'completed' WHERE id = ?", [$sector]);
            $this->assertFalse(continueSectorTomorrow($mission, $user, $sector, true)['ok']);
            $this->assertTrue(continueSectorTomorrow($mission, $user, $sector, false)['ok']);
        } finally {
            db()->rollBack();
        }
    }

    public function testThePageHasTheDayAndMarkingControls(): void
    {
        $page = \WarRoomSource::full();
        // The markup itself, not only a mention of it.
        $this->assertStringContainsString('data-day="<?= $day ?>"', $page);
        // At the start of a line: inside the map-only block the team's own sector list cannot see it and the page breaks.
        $this->assertMatchesRegularExpression('/^function sectorContinueBadge\(/m', $page);
        foreach (['id="searchDayBox"', 'war-room-search-day.js', 'id="ringAreaManual"', 'id="ringAreaSearchedBtn"', 'id="searchSummaryLink"',
                  'sector-searched-btn', 'sector-continue-btn', 'item.continue'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $js = dirname(__DIR__) . '/assets/js';
        $this->assertStringContainsString("shape === 'searched'", file_get_contents("$js/war-room-sector-draw.js"));
        foreach (['war-room-ring-area.js', 'war-room-team-coverage.js', 'war-room-console-overlay.js'] as $file) {
            $this->assertStringContainsString('wrDayQuery()', file_get_contents("$js/$file"), $file);
        }
    }

    public function testTheSummaryOfADay(): void
    {
        require_once __DIR__ . '/../includes/functions-search-summary.php';
        db()->beginTransaction();
        try {
            ['mission' => $mid, 'user' => $user] = self::walkedMission();
            $area = (int) dbInsert("INSERT INTO mission_search_areas (mission_id, label, geo) VALUES (?, 'a', '[[35,25],[35.001,25],[35.001,25.001]]')", [$mid]);
            $sector = (int) dbInsert("INSERT INTO mission_search_sectors (mission_id, area_id, label, geo, status) VALUES (?, ?, 'S1', '[[35,25],[35.001,25],[35.001,25.001]]', 'completed')", [$mid, $area]);
            dbInsert("INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, user_id, note, created_at) VALUES (?, 'in_progress', 'completed', ?, 'nothing found', '2026-12-21 11:00:00')", [$sector, $user]);
            createImpassableArea(['id' => $mid], $user, 'fence', '[[35,25],[35,25.002],[35.002,25.002]]');

            $day = searchDaySummary($mid, '2026-12-21');
            $this->assertSame(['S1'], array_column($day['completed'], 'label'));
            $this->assertSame(['nothing found'], array_column($day['notes'], 'note'));
            $this->assertCount(1, $day['impassable']);
            $this->assertFalse($day['impassable'][0]['new'], 'marked today, not on the 21st');
            $this->assertNotEmpty($day['cells']);
            $this->assertSame([], searchDaySummary($mid, '2026-12-20')['completed']);
        } finally {
            db()->rollBack();
        }
    }
}
