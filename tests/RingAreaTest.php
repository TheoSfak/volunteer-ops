<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/functions-ring-area.php';

use PHPUnit\Framework\TestCase;

final class RingAreaTest extends TestCase
{
    private const LAT = 35.0;
    private const LNG = 25.0;

    /** A square $side metres wide whose south-west corner is $x,$y metres from the centre. */
    private function square(float $x, float $y, float $side): array
    {
        $at = fn(float $e, float $n): array => [self::LAT + $n / 111320, self::LNG + $e / (111320 * cos(deg2rad(35.0)))];
        return [$at($x, $y), $at($x + $side, $y), $at($x + $side, $y + $side), $at($x, $y + $side)];
    }

    private function grid(): array
    {
        return coverageHeatCellDegrees(20, self::LAT);
    }

    private function clip(): array
    {
        return [34.9, 35.1, 24.9, 25.1];
    }

    public function testAShapeFillsItsOwnGroundOnceHoweverOftenItOverlaps(): void
    {
        $set = [];
        ringFillPolygon($set, $this->square(0, 0, 200), $this->grid(), $this->clip());
        $this->assertEqualsWithDelta(100, count($set), 15); // 40 000 m² in 400 m² cells
        $n = count($set);
        ringFillPolygon($set, $this->square(0, 0, 200), $this->grid(), $this->clip());
        $this->assertCount($n, $set);
    }

    public function testALineCountsFifteenMetresEachSide(): void
    {
        $set = [];
        [$a, $b] = $this->square(0, 0, 400);
        ringFillLine($set, [$a, $b], 15, $this->grid(), $this->clip());
        $this->assertEqualsWithDelta(400 * 30 / 400, count($set), 12);
    }

    public function testEachRingCountsOnlyItsOwnAnnulusAndNothingTwice(): void
    {
        $blocked = [];
        ringFillPolygon($blocked, $this->square(-40, -40, 80), $this->grid(), $this->clip());
        $walked = $blocked; // somebody stood on the blocked ground too
        ringFillPolygon($walked, $this->square(200, -40, 80), $this->grid(), $this->clip());

        $rows = ringAreaRows([100, 300, 600, 900], [self::LAT, self::LNG], $blocked, $walked, $this->grid(), 20, 75000);
        $this->assertSame([25, 50, 75, 95], array_column($rows, 'pct'));
        $this->assertEqualsWithDelta(M_PI * 100 ** 2, $rows[0]['total_m2'], 1);
        $this->assertEqualsWithDelta(M_PI * (300 ** 2 - 100 ** 2), $rows[1]['total_m2'], 1);
        $this->assertGreaterThan(0, $rows[0]['blocked_m2']);
        $this->assertSame(0, $rows[0]['searched_m2'], 'blocked ground is not also searched');
        $this->assertGreaterThan(0, $rows[1]['searched_m2']);
        foreach ($rows as $r) {
            $this->assertSame($r['total_m2'] - $r['blocked_m2'] - $r['searched_m2'], $r['left_m2']);
        }
        $this->assertEqualsWithDelta($rows[1]['left_m2'] / 75000, $rows[1]['team_hours'], 0.1);
    }

    public function testASectorsOwnFigures(): void
    {
        $blocked = [];
        ringFillPolygon($blocked, $this->square(0, 0, 100), $this->grid(), $this->clip());
        $s = ringShapeStats($this->square(0, 0, 200), $blocked, [], $this->grid(), 20);
        $this->assertEqualsWithDelta(40000, $s['total_m2'], 6000);
        $this->assertEqualsWithDelta(10000, $s['blocked_m2'], 3000);
        $this->assertSame($s['total_m2'] - $s['blocked_m2'], $s['left_m2']);
    }

    public function testTheMissionsFiguresFromItsOwnShapes(): void
    {
        db()->beginTransaction();
        try {
            $admin = (int) dbInsert("INSERT INTO users (name, email, password, role) VALUES ('Ring', 'ring-area@example.test', 'x', 'SYSTEM_ADMIN')", []);
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert("INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('Ring', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)", [$type]);
            dbInsert("INSERT INTO mission_missing_persons (mission_id, full_name, subject_category, last_seen_lat, last_seen_lng) VALUES (?, 'x', 'elderly', 35.0, 25.0)", [$mid]);

            $before = computeMissionRingArea($mid);
            $this->assertSame([25, 50, 75, 95], array_column($before['rows'], 'pct'));
            $this->assertSame(0, $before['rows'][0]['blocked_m2']);
            $this->assertNotEmpty($before['osm']['missing']);

            $this->assertFalse(createImpassableArea(['id' => $mid], $admin, 'nonsense', '[[35,25],[35,25.002],[35.002,25.002]]')['ok']);
            $made = createImpassableArea(['id' => $mid], $admin, 'fence', '[[35,25],[35,25.002],[35.002,25.002]]');
            $this->assertTrue($made['ok']);

            $after = computeMissionRingArea($mid);
            $this->assertGreaterThan(0, $after['rows'][0]['blocked_m2']);
            $this->assertSame('fence', $after['blocked'][0]['reason']);
            $this->assertNotSame($before['sig'], $after['sig']);

            $this->assertFalse(deleteImpassableArea($mid + 999, $made['id']));
            $this->assertTrue(deleteImpassableArea($mid, $made['id']));
        } finally {
            db()->rollBack();
        }
    }

    public function testThePageShowsTheTableAndCanMarkImpassableGround(): void
    {
        $page = \WarRoomSource::full();
        foreach (['id="ringAreaTable"', 'id="ringAreaDrawBtn"', 'assets/js/war-room-ring-area.js', 'ringAreaSectorLineHtml(item.id)'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $this->assertStringContainsString("shape === 'block'", file_get_contents(__DIR__ . '/../assets/js/war-room-sector-draw.js'));
    }

    public function testAReportCountsOnlyAfterApproval(): void
    {
        db()->beginTransaction();
        try {
            $user = (int) dbInsert("INSERT INTO users (name, email, password) VALUES ('rep', 'rep-5b@example.test', 'x')");
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert("INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('5b', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)", [$type]);
            dbInsert("INSERT INTO mission_missing_persons (mission_id, full_name, subject_category, last_seen_lat, last_seen_lng) VALUES (?, 'x', 'elderly', 35.0, 25.0)", [$mid]);
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'A', 1, ?)", [$mid, $user]);
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$team, $mid, $user]);
            $this->assertFalse(impassableMayReport($mid, $user), 'no sector yet');
            $area = (int) dbInsert("INSERT INTO mission_search_areas (mission_id, label, geo) VALUES (?, 'a', '[[35,25],[35.001,25],[35.001,25.001]]')", [$mid]);
            dbInsert("INSERT INTO mission_search_sectors (mission_id, area_id, team_id, label, geo) VALUES (?, ?, ?, 's', '[[35,25],[35.001,25],[35.001,25.001]]')", [$mid, $area, $team]);
            $this->assertTrue(impassableMayReport($mid, $user));
            $boss = (int) dbInsert("INSERT INTO users (name, email, password, role, is_active) VALUES ('boss', 'boss-5b@example.test', 'x', 'SYSTEM_ADMIN', 1)");
            $told = fn(int $id) => (int) dbFetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = ?", [$id]);

            $mission = ['id' => $mid, 'title' => '5b', 'responsible_user_id' => null];
            $in = impassableReportInput('cliff', '50', '35.0', '25.0');
            $made = createImpassableReport($mission, $user, $in, null, 'uuid-5b-0001');
            $this->assertTrue($made['ok'] && $made['new']);
            $again = createImpassableReport($mission, $user, $in, null, 'uuid-5b-0001');
            $this->assertFalse($again['new'], 'a replay is the same report');
            $this->assertSame($made['id'], $again['id']);
            $this->assertSame(1, $told($boss), 'command hears of a new report once');

            $sig = ringAreaSignature($mid);
            $this->assertSame(0, computeMissionRingArea($mid)['rows'][0]['blocked_m2']);
            $this->assertCount(1, impassablePendingReports($mid));
            $this->assertTrue(impassableShapesForUser($mid, $user)[0]['pending']);

            $this->assertTrue(reviewImpassableReport($mission, $boss, $made['id'], true));
            $this->assertSame(1, $told($user), 'the reporter hears the decision');
            $this->assertFalse(reviewImpassableReport($mission, $boss, $made['id'], false), 'already reviewed');
            $this->assertNotSame($sig, ringAreaSignature($mid));
            $blocked = computeMissionRingArea($mid)['rows'][0]['blocked_m2'];
            // 20 m cells under a 50 m circle: about 7.850 m2, give or take the cells on its edge.
            $this->assertEqualsWithDelta(M_PI * 2500, $blocked, 1600);
            $this->assertSame([], impassablePendingReports($mid));
        } finally {
            db()->rollBack();
        }
    }

    public function testBadReportInputIsRefused(): void
    {
        $this->assertNull(impassableReportInput('lava', 50, 35, 25));
        $this->assertNull(impassableReportInput('cliff', 30, 35, 25));
        $this->assertNull(impassableReportInput('cliff', 50, '', 25));
        $this->assertNull(impassableReportInput('cliff', 50, 0, 0));
    }

    public function testTheReportEndpointsAreWired(): void
    {
        $root = dirname(__DIR__);
        $this->assertContains('mission-impassable-report.php', WAR_ROOM_ACTION_SCRIPTS);
        $this->assertStringContainsString('createImpassableReport(', file_get_contents("$root/mission-impassable-report.php"));
        $this->assertStringContainsString('createImpassableReport(', file_get_contents("$root/mission-photo.php"));
        $this->assertStringContainsString('reviewImpassableReport(', file_get_contents("$root/mission-ring-area.php"));
    }

    public function testTheSectorScreenHasTheReportButton(): void
    {
        $page = \WarRoomSource::full();
        foreach (['data-block="open"', 'id="sectorBlockForm"', 'data-block="send"', 'war-room-impassable.js', 'id="ringAreaReports"'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
    }
}
