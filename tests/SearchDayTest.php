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
}
