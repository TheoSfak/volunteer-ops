# SAR Phase 6: Multi-day Search Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A search that runs over several days can be read by day, ended with a printable summary, and continued the next day; ground searched without GPS can be marked by the coordinator.

**Architecture:** A "search day" (06:00 to 06:00) filters the pings behind the heat layer, the team coverage layer and the ring figures. Manual "searched" shapes are a new table counted on the same 20 m grid, in their own column and colour. "Continue tomorrow" frees the sector from its team and flags it. A read-only summary page collects the day.

**Tech Stack:** PHP 8.2, MySQL, Leaflet 1.9.4, Bootstrap 5, PHPUnit, `node --test`.

## Global Constraints

- Spec: `docs/superpowers/specs/2026-12-22-sar-sectors-design.md`, «Φάση 6».
- The day changes at **06:00** (user's choice). A night search belongs to the evening it started.
- Manual marking: **a drawn shape or a whole sector** (user's choice), in a **different colour** from the GPS trail.
- «Συνέχεια αύριο» **flags the sector and frees the team** (user's choice).
- Every string in Greek and English (`includes/lang/war-room.php`, both blocks). JavaScript reads them with `t()`.
- Marking, continuing and the summary are command only (`canManageActionRoom()`); POSTs check CSRF.
- Version 3.552.0, `DB_SCHEMA_VERSION` 238, `sw.js` `vo-v3.552.0`, CHANGELOG entry.
- Commits carry **no** AI attribution lines.
- PHP: `C:\xampp\php\php.exe`. Test DB `volunteer_ops_test`, migrated with `tests/migrate-fixture.php`.

## Choices this plan makes where the spec is silent

1. **With «σήμερα» or «χθες» chosen, «Ψάχτηκε» and % show that day only; «Μένει» and «Ώρες» still count every day.** What is left to do does not depend on the day being looked at.
2. A manual mark takes the day being looked at («χθες» selected = yesterday's mark); with «όλες» or «σήμερα» it is today's.
3. The day selector sits at the top of the sectors card and drives the ring table, the sector lines, the team coverage layer and the console heat layer. It is remembered per tab and starts at «όλες» (today's behaviour).
4. The Verified Coverage gap view of a single sector (🛰️) is not filtered by day.
5. «Συνέχεια αύριο» sets the sector back to «Δεν έχει ξεκινήσει», so the next team gets a normal order with «Ελήφθη». The flag stays until the sector is completed.
6. The buttons are on the sector rows of the sectors card, not in the map popups.
7. The summary is a web page printed with the browser (as `mission-report-print.php`), not a server PDF. It also opens for a closed mission, from the same address.
8. Manual marks are not shown to teams.

## File Structure

| File | Responsibility |
|---|---|
| Create `includes/functions-search-day.php` | Day boundary, day filter SQL, «continue tomorrow» |
| Create `includes/functions-search-summary.php` | The data of the summary page |
| Create `mission-search-summary.php` | The printable page |
| Create `assets/js/war-room-search-day.js` | The day selector and `wrDayQuery()` |
| Modify `includes/functions-coverage-heat.php` | Heat and team coverage by day |
| Modify `includes/functions-ring-area.php` | Manual shapes; figures by day |
| Modify `includes/functions-warroom.php` | `continue` in the sector payload |
| Modify `mission-ring-area.php`, `mission-coverage-heat.php`, `mission-sector.php` | Endpoints |
| Modify `includes/migrations.php`, `sql/schema.sql` | Migration 238 |
| Modify `war-room.php`, `assets/js/war-room-{ring-area,sector-draw,team-coverage,console-overlay,sector-screen}.js` | UI |
| Create `tests/SearchDayTest.php` | All PHP tests of this phase |

---

### Task 1: The search day and the heat layers

**Files:**
- Create: `includes/functions-search-day.php`, `tests/SearchDayTest.php`
- Modify: `includes/functions-coverage-heat.php`, `mission-coverage-heat.php`, `includes/migrations.php`, `sql/schema.sql`, `config.php` (`DB_SCHEMA_VERSION` 238)

**Interfaces:**
- Produces: `searchDayOf(int $ts): string` (`Y-m-d`); `searchDayInput(string $raw, ?int $now = null): ?string` (null = every day); `searchDaySql(?string $day, string $col = 'vp.created_at'): array` (`[$sql, $params]`); `coverageHeatSignature(int $missionId, ?string $day = null)`, `coverageTeamSignature(...)`, `computeMissionCoverageHeat(...)`, `computeMissionTeamCoverage(...)` with the same second argument; table `mission_searched_areas`; columns `mission_search_sectors.continue_at`, `continue_by`.

- [ ] **Step 1: Write the failing test** — `tests/SearchDayTest.php`

```php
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
```

- [ ] **Step 2: Run it** — `C:\xampp\php\php.exe vendor/bin/phpunit tests/SearchDayTest.php`. Expected: FAIL, `Call to undefined function searchDayOf()`.

- [ ] **Step 3: Migration 238** — append to `$migrations` in `includes/migrations.php`:

```php
        [
            'version'     => 238,
            'description' => 'Multi-day search: ground marked as searched without GPS (mission_searched_areas) and sectors flagged to be continued.',
            'up' => function () {
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS mission_searched_areas (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        mission_id INT UNSIGNED NOT NULL,
                        sector_id INT UNSIGNED NULL,
                        geo MEDIUMTEXT NOT NULL,
                        searched_day DATE NOT NULL,
                        created_by INT UNSIGNED NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_mission (mission_id),
                        CONSTRAINT fk_searched_mission FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
                if (!dbColumnExists('mission_search_sectors', 'continue_at')) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN continue_at DATETIME NULL, ADD COLUMN continue_by INT UNSIGNED NULL");
                }
            },
        ],
```

Add the same `CREATE TABLE` and `ALTER TABLE` to `sql/schema.sql` right after the `mission_impassable_areas` block. Set `DB_SCHEMA_VERSION` to 238 in `config.php`.

- [ ] **Step 4: `includes/functions-search-day.php`**

```php
<?php
/**
 * The days of a long search (SAR phase 6). A search day runs from 06:00 to 06:00, so a night
 * search belongs to the evening it started.
 */

const SEARCH_DAY_START_HOUR = 6;

function searchDayOf(int $ts): string {
    return date('Y-m-d', (int) date('G', $ts) < SEARCH_DAY_START_HOUR ? strtotime('-1 day', $ts) : $ts);
}

/** 'today', 'yesterday' or a date; anything else (also '' and 'all') is every day = null. */
function searchDayInput(string $raw, ?int $now = null): ?string {
    $now ??= time();
    if ($raw === 'today') return searchDayOf($now);
    if ($raw === 'yesterday') return date('Y-m-d', strtotime('-1 day', strtotime(searchDayOf($now) . ' 12:00:00')));
    return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $raw : null;
}

/** The part of a WHERE that keeps one search day: [sql, params]. */
function searchDaySql(?string $day, string $col = 'vp.created_at'): array {
    if ($day === null) return ['', []];
    $from = sprintf('%s %02d:00:00', $day, SEARCH_DAY_START_HOUR);
    return [" AND $col >= ? AND $col < ?", [$from, date('Y-m-d H:i:s', strtotime($from . ' +1 day'))]];
}
```

- [ ] **Step 5: Day filter in `includes/functions-coverage-heat.php`**

Add `require_once __DIR__ . '/functions-search-day.php';` under the existing require. Then:

```php
function coverageHeatSignature(int $missionId, ?string $day = null): string
{
    [$daySql, $dayParams] = searchDaySql($day);
    $pings = dbFetchOne(
        "SELECT COUNT(*) AS c, COALESCE(MAX(vp.id), 0) AS m
         FROM volunteer_pings vp
         JOIN shifts s ON s.id = vp.shift_id
         WHERE s.mission_id = ? AND (vp.accuracy_meters IS NULL OR vp.accuracy_meters <= ?)$daySql",
        [$missionId, coverageHeatLoosestAccuracy(), ...$dayParams]
    );
```

and its last line:

```php
    return ((int) ($pings['c'] ?? 0)) . '-' . ((int) ($pings['m'] ?? 0)) . '-' . dechex(crc32($ground)) . ($day === null ? '' : '-d' . $day);
```

`coverageTeamSignature(int $missionId, ?string $day = null)` ends with `return coverageHeatSignature($missionId, $day) . '-t' . dechex(crc32($who));`.

`computeMissionCoverageHeat(int $missionId, ?string $day = null)` and `computeMissionTeamCoverage(int $missionId, ?string $day = null)`: take `$sig` with `$day`, add `[$daySql, $dayParams] = searchDaySql($day);`, put `$daySql` after the accuracy condition of the ping query (before `ORDER BY`) and spread `...$dayParams` at the end of its parameter list.

- [ ] **Step 6: `mission-coverage-heat.php`** — replace the three lines from `$byTeam` to the signature, and the final echo:

```php
$byTeam = (string) get('by') === 'team';
$day = searchDayInput((string) get('day'));
$sig = $byTeam ? coverageTeamSignature($missionId, $day) : coverageHeatSignature($missionId, $day);
```

```php
echo json_encode(['ok' => true] + ($byTeam ? computeMissionTeamCoverage($missionId, $day) : computeMissionCoverageHeat($missionId, $day)));
```

- [ ] **Step 7: Migrate the test DB and run** — `C:\xampp\php\php.exe tests/migrate-fixture.php`, then PHPUnit on `tests/SearchDayTest.php`. Expected: 3 tests PASS.

- [ ] **Step 8: Commit** — `git commit -m "feat: search days (06:00 to 06:00) for the heat layers"`

---

### Task 2: Ground marked as searched, and the figures by day

**Files:**
- Modify: `includes/functions-ring-area.php`, `mission-ring-area.php`
- Test: `tests/SearchDayTest.php`

**Interfaces:**
- Consumes: Task 1.
- Produces: `createSearchedArea(array $mission, int $userId, ?int $sectorId, string $pointsJson, ?string $day): array` (`['ok'=>true,'id'=>n]`); `deleteSearchedArea(int $missionId, int $id): bool`; `ringAreaSignature(int $missionId, ?string $day = null)`; `computeMissionRingArea(int $missionId, ?string $day = null)` whose `rows` and `sectors` also carry `manual_m2`, plus `manual` = list of `{id, sector_id, label, geo, m2, day}`.

- [ ] **Step 1: Failing test** — add to `SearchDayTest`:

```php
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
```

- [ ] **Step 2: Run** — expected FAIL, `Call to undefined function createSearchedArea()`.

- [ ] **Step 3: `includes/functions-ring-area.php`**

Replace `ringAreaRows()` and `ringShapeStats()`:

```php
/**
 * $walked and $manual are what the day looked at saw; $ever is all that was ever searched (null =
 * the same as what is shown). «Left» is always counted against $ever.
 */
function ringAreaRows(array $radii, array $center, array $blocked, array $walked, array $grid, float $cellM, float $teamM2PerHour, array $manual = [], ?array $ever = null): array {
    [$dLat, $dLng] = $grid;
    $mLng = 111320 * cos(deg2rad($center[0]));
    $count = function (array $set) use ($radii, $center, $dLat, $dLng, $mLng): array {
        $per = [0, 0, 0, 0];
        foreach ($set as $key => $_) {
            [$i, $j] = explode(':', $key);
            $d = hypot((($j + 0.5) * $dLng - $center[1]) * $mLng, (($i + 0.5) * $dLat - $center[0]) * 111320);
            foreach ($radii as $r => $radius) {
                if ($d <= $radius) { $per[$r]++; break; }
            }
        }
        return $per;
    };
    $blockedPer = $count($blocked);
    $searchedPer = $count(array_diff_key($walked, $blocked));
    $manualPer = $count(array_diff_key($manual, $blocked, $walked));
    $everPer = $count(array_diff_key($ever ?? $walked + $manual, $blocked));
    $cell = $cellM * $cellM;

    $rows = [];
    $inner = 0;
    foreach ($radii as $r => $radius) {
        $total = (int) round(M_PI * ($radius ** 2 - $inner ** 2));
        $inner = $radius;
        $block = (int) min($total, $blockedPer[$r] * $cell);
        $walkable = $total - $block;
        $done = (int) min($walkable, $searchedPer[$r] * $cell);
        $hand = (int) min($walkable - $done, $manualPer[$r] * $cell);
        $left = $walkable - (int) min($walkable, $everPer[$r] * $cell);
        $rows[] = [
            'pct' => RING_PERCENTILES[$r], 'total_m2' => $total, 'blocked_m2' => $block, 'searched_m2' => $done, 'manual_m2' => $hand, 'left_m2' => $left,
            'percent' => $walkable > 0 ? (int) round(($done + $hand) / $walkable * 100) : 0,
            'team_hours' => $teamM2PerHour > 0 ? round($left / $teamM2PerHour, 1) : null,
        ];
    }
    return $rows;
}

function ringShapeStats(array $geo, array $blocked, array $walked, array $grid, float $cellM, array $manual = [], ?array $ever = null): array {
    $cells = [];
    ringFillPolygon($cells, $geo, $grid, [-90, 90, -180, 180]);
    $open = array_diff_key($cells, $blocked);
    $m2 = (int) ($cellM * $cellM);
    return [
        'total_m2' => count($cells) * $m2,
        'blocked_m2' => (count($cells) - count($open)) * $m2,
        'searched_m2' => count(array_intersect_key($open, $walked)) * $m2,
        'manual_m2' => count(array_intersect_key(array_diff_key($open, $walked), $manual)) * $m2,
        'left_m2' => count(array_diff_key($open, $ever ?? $walked + $manual)) * $m2,
    ];
}
```

Add after `deleteImpassableArea()`:

```php
/** Ground the coordinator knows was searched although no phone recorded it: a whole sector or a drawn shape. */
function createSearchedArea(array $mission, int $userId, ?int $sectorId, string $pointsJson, ?string $day): array {
    $missionId = (int) $mission['id'];
    if ($sectorId) {
        $geo = json_decode((string) dbFetchValue("SELECT geo FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$sectorId, $missionId]), true);
    } else {
        $geo = sectorPointsInput($pointsJson, 3);
    }
    if (!is_array($geo) || count($geo) < 3) return ['ok' => false, 'error' => t('common.invalid_request')];
    $id = (int) dbInsert(
        "INSERT INTO mission_searched_areas (mission_id, sector_id, geo, searched_day, created_by, created_at) VALUES (?, ?, ?, ?, ?, NOW())",
        [$missionId, $sectorId ?: null, json_encode($geo), $day ?? searchDayOf(time()), $userId]
    );
    logAudit('mark_searched_area', 'mission_searched_areas', $id, null, ['mission_id' => $missionId, 'sector_id' => $sectorId]);
    return ['ok' => true, 'id' => $id];
}

function deleteSearchedArea(int $missionId, int $id): bool {
    if (!dbFetchValue("SELECT id FROM mission_searched_areas WHERE id = ? AND mission_id = ?", [$id, $missionId])) {
        return false;
    }
    dbExecute("DELETE FROM mission_searched_areas WHERE id = ?", [$id]);
    logAudit('unmark_searched_area', 'mission_searched_areas', $id, null, ['mission_id' => $missionId]);
    return true;
}
```

`ringAreaSignature(int $missionId, ?string $day = null)`: add to the `SELECT` list

```sql
(SELECT COALESCE(SUM(CRC32(CONCAT(id, searched_day, geo))), 0) FROM mission_searched_areas WHERE mission_id = ?) AS h,
```

placed first after `AS i,`, with a fourth `$missionId` in the parameters in that position (parameters become `[$missionId, $missionId, $missionId, $missionId]`), and end with

```php
    // All days in the heat part: «left» moves with every fix, whichever day is looked at.
    return coverageHeatSignature($missionId) . '-' . dechex(crc32(json_encode([$rings, $rows]))) . '-' . ($day ?? 'all');
```

In `computeMissionRingArea(int $missionId, ?string $day = null)`:

1. `$sig = ringAreaSignature($missionId, $day);`
2. Add `'manual' => [],` to `$result`, and before the early return:

```php
    $manualRows = dbFetchAll(
        "SELECT a.id, a.sector_id, a.geo, a.searched_day, s.label FROM mission_searched_areas a
         LEFT JOIN mission_search_sectors s ON s.id = a.sector_id WHERE a.mission_id = ? ORDER BY a.id",
        [$missionId]
    );
    if (!$rings && !$sectors && !$manualRows) return $result;
```

(replacing `if (!$rings && !$sectors) return $result;`).

3. In the box loop, also push every manual shape: `foreach ($manualRows as $m) { $geo = json_decode($m['geo'], true); array_push($lats, ...array_column($geo, 0)); array_push($lngs, ...array_column($geo, 1)); }`
4. Replace everything from `$ground = coverageHeatGround($missionId);` to the end of the function:

```php
    $ground = coverageHeatGround($missionId);
    $walkedOn = function (?string $d) use ($missionId, $ground, $cellM, $grid): array {
        [$daySql, $dayParams] = searchDaySql($d);
        $pings = dbFetchAll(
            "SELECT vp.user_id, vp.lat, vp.lng, vp.accuracy_meters, vp.created_at FROM volunteer_pings vp
             JOIN shifts s ON s.id = vp.shift_id
             WHERE s.mission_id = ? AND (vp.accuracy_meters IS NULL OR vp.accuracy_meters <= ?)$daySql
             ORDER BY vp.user_id, vp.created_at, vp.id",
            [$missionId, coverageHeatLoosestAccuracy($ground['terrains']), ...$dayParams]
        );
        $set = [];
        // No cap on the cells: a capped answer would grow them and overstate what was searched.
        foreach (coverageHeatCells($pings, $ground, $cellM, PHP_INT_MAX)['cells'] as [$lat, $lng]) {
            $set[(int) floor($lat / $grid[0]) . ':' . (int) floor($lng / $grid[1])] = true;
        }
        return $set;
    };
    $walked = $walkedOn($day);
    $everWalked = $day === null ? $walked : $walkedOn(null);

    $manualDay = [];
    $manualAll = [];
    foreach ($manualRows as $m) {
        $geo = json_decode($m['geo'], true);
        $set = [];
        ringFillPolygon($set, $geo, $grid, $clip);
        $manualAll += $set;
        if ($day !== null && $m['searched_day'] !== $day) continue;
        $manualDay += $set;
        $result['manual'][] = [
            'id' => (int) $m['id'], 'sector_id' => $m['sector_id'] !== null ? (int) $m['sector_id'] : null,
            'label' => (string) $m['label'], 'geo' => $geo, 'm2' => count($set) * $cellArea,
            'day' => date('d/m', strtotime($m['searched_day'])),
        ];
    }
    $ever = $everWalked + $manualAll;

    if ($rings) {
        $perHour = $assume['people'] * $assume['spacing'] * $assume['speed'] * 1000;
        $result['rows'] = ringAreaRows($rings[1], $rings[0], $blocked, $walked, $grid, $cellM, $perHour, $manualDay, $ever);
    }
    foreach ($sectors as $id => $geo) {
        $result['sectors'][$id] = ringShapeStats($geo, $blocked, $walked, $grid, $cellM, $manualDay, $ever);
    }
    return $result;
}
```

- [ ] **Step 4: `mission-ring-area.php`** — after the CSRF check add `$day = searchDayInput((string) (isPost() ? post('day') : get('day')));` right before `if (isPost()) {` (outside it). Add two branches before the `delete` branch:

```php
    } elseif (post('action') === 'searched') {
        $made = createSearchedArea($mission, $userId, (int) post('sector_id') ?: null, (string) post('points'), $day);
        if (!$made['ok']) {
            echo json_encode($made);
            exit;
        }
    } elseif (post('action') === 'searched_delete') {
        deleteSearchedArea($missionId, (int) post('id'));
```

and replace the tail:

```php
session_write_close();

$dayParam = (string) (isPost() ? post('day') : get('day'));
if (!isPost() && ringAreaSignature($missionId, $day) === (string) get('sig')) {
    echo json_encode(['ok' => true, 'unchanged' => true]);
    exit;
}
echo json_encode(['ok' => true, 'day_param' => $dayParam] + computeMissionRingArea($missionId, $day));
```

- [ ] **Step 5: Run** — `tests/SearchDayTest.php tests/RingAreaTest.php`. Expected: PASS.
- [ ] **Step 6: Commit** — `git commit -m "feat: mark ground searched without GPS; ring figures by day"`

---

### Task 3: «Συνέχεια αύριο»

**Files:**
- Modify: `includes/functions-search-day.php`, `includes/functions-warroom.php` (`loadMissionSectorsForUser`), `mission-sector.php`, `includes/lang/war-room.php`
- Test: `tests/SearchDayTest.php`

**Interfaces:**
- Consumes: `assignMissionSector()`, `withdrawnSectorLines()`, `notifyOrdersWithdrawn()`.
- Produces: `continueSectorTomorrow(array $mission, int $userId, int $sectorId, bool $on): array` (`['ok'=>true,'withdrawn'=>[...]]`); `sectorContinues(?string $at, array $log): bool`; sector payload key `continue` (bool); POST `mission-sector.php` `action=continue&id&on=1|0`.

- [ ] **Step 1: Failing test**

```php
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
```

- [ ] **Step 2: Run** — expected FAIL, undefined array key `continue`.

- [ ] **Step 3: Functions** — append to `includes/functions-search-day.php`:

```php
/** Still to be continued: flagged, and not completed since. $log = the sector's status log rows (to_status, ts). */
function sectorContinues(?string $at, array $log): bool {
    if ($at === null) return false;
    $from = strtotime($at);
    foreach ($log as $l) {
        if ($l['to_status'] === 'completed' && $l['ts'] >= $from) return false;
    }
    return true;
}

/**
 * «Συνέχεια αύριο»: the sector goes back to nobody, not started, so the next team gets a normal order
 * with «Ελήφθη»; the flag says it is partly searched.
 */
function continueSectorTomorrow(array $mission, int $userId, int $sectorId, bool $on): array {
    $missionId = (int) $mission['id'];
    $sector = dbFetchOne("SELECT id, team_id, status FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$sectorId, $missionId]);
    if (!$sector || ($on && $sector['status'] === 'completed')) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    if (!$on) {
        dbExecute("UPDATE mission_search_sectors SET continue_at = NULL, continue_by = NULL WHERE id = ?", [$sectorId]);
        logAudit('unset_sector_continue', 'mission_search_sectors', $sectorId, null, ['mission_id' => $missionId]);
        return ['ok' => true, 'withdrawn' => []];
    }
    // Read while the team still has it, and before the status says nobody was ever sent.
    $withdrawn = $sector['team_id'] ? withdrawnSectorLines($missionId, [$sectorId], $userId, true) : [];
    dbInsert(
        "INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, team_id, user_id, note, created_at) VALUES (?, ?, 'not_started', ?, ?, ?, NOW())",
        [$sectorId, $sector['status'], $sector['team_id'], $userId, t('search_day.continue_note', [], DEFAULT_LANGUAGE)]
    );
    dbExecute(
        "UPDATE mission_search_sectors SET status = 'not_started', status_updated_at = NOW(), status_updated_by = ?,
                acknowledged_at = NULL, acknowledged_by = NULL, continue_at = NOW(), continue_by = ? WHERE id = ?",
        [$userId, $userId, $sectorId]
    );
    $freed = assignMissionSector($mission, $userId, $sectorId, null, null, null);
    if (!$freed['ok']) return $freed;
    logAudit('set_sector_continue', 'mission_search_sectors', $sectorId, null, ['mission_id' => $missionId]);
    return ['ok' => true, 'withdrawn' => $withdrawn];
}
```

- [ ] **Step 4: Payload** — in `loadMissionSectorsForUser()` add `s.continue_at,` to the `SELECT` (after `s.path,`) and `'continue' => sectorContinues($row['continue_at'], $logBySector[$sectorId] ?? []),` after the `'declined'` entry. In `mission-sector.php`, before `if ($action === 'delete')`:

```php
if ($action === 'continue') {
    $result = continueSectorTomorrow($mission, (int) $userId, (int) post('id'), post('on') === '1');
    if (!$result['ok']) {
        echo json_encode($result);
        exit;
    }
    notifyOrdersWithdrawn($missionId, $mission['title'], $result['withdrawn'], 'mission_sector_assigned');
    echo json_encode(['ok' => true] + loadSectorPollPayload($missionId, $userId, $canManageWarRoom, $isApprovedParticipant));
    exit;
}
```

Before adding it, confirm the branch sits below the script's command-permission check, like `assign`.

- [ ] **Step 5: String** — `includes/lang/war-room.php`: el `'search_day.continue_note' => 'Συνέχεια αύριο',` en `'search_day.continue_note' => 'Continue tomorrow',`.

- [ ] **Step 6: Run** — `tests/SearchDayTest.php`. Expected: PASS.
- [ ] **Step 7: Commit** — `git commit -m "feat: continue a half-searched sector the next day"`

---

### Task 4: The screen

**Files:**
- Create: `assets/js/war-room-search-day.js`
- Modify: `war-room.php`, `assets/js/war-room-ring-area.js`, `assets/js/war-room-sector-draw.js`, `assets/js/war-room-team-coverage.js`, `assets/js/war-room-console-overlay.js`, `assets/js/war-room-sector-screen.js`, `includes/lang/war-room.php`
- Test: `tests/SearchDayTest.php`

**Interfaces:**
- Consumes: the endpoints of Tasks 1–3.
- Produces: globals `wrSearchDay` (`'all'|'today'|'yesterday'`), `wrDayQuery()` (`'&day=…'`), `wrDayLabel()` (`''` for all); document event `wr-day-changed`.

- [ ] **Step 1: Failing wiring test**

```php
    public function testThePageHasTheDayAndMarkingControls(): void
    {
        $page = \WarRoomSource::full();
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
```

- [ ] **Step 2: Strings** — el block:

```php
        'search_day.label' => 'Ημέρα',
        'search_day.today' => 'Σήμερα',
        'search_day.yesterday' => 'Χθες',
        'search_day.all' => 'Όλες',
        'search_day.hint' => 'Η ημέρα αλλάζει στις 06:00.',
        'search_day.manual' => 'χωρίς GPS',
        'search_day.manual_title' => 'Ψάχτηκε χωρίς GPS',
        'search_day.manual_btn' => 'Σημάδεψε «ψάχτηκε χωρίς GPS»',
        'search_day.manual_sector_btn' => 'Ψάχτηκε χωρίς GPS',
        'search_day.manual_draw_hint' => 'Πατήστε τις γωνίες του εδάφους που ψάχτηκε. Ξαναπατήστε την πρώτη για να κλείσει.',
        'search_day.manual_confirm' => 'Να σημειωθεί όλος ο τομέας «{label}» ως ψαγμένος χωρίς GPS;',
        'search_day.manual_shape' => 'Σχήμα στον χάρτη',
        'search_day.manual_delete_confirm' => 'Να σβηστεί η σήμανση «{label}»;',
        'search_day.continue_btn' => 'Συνέχεια αύριο',
        'search_day.continue_undo' => 'Αναίρεση «συνέχεια»',
        'search_day.continue_confirm' => 'Ο τομέας «{label}» θα μείνει ημιτελής και η ομάδα θα ελευθερωθεί. Συνέχεια;',
        'search_day.continue_badge' => 'Συνέχεια',
        'search_day.summary_btn' => 'Σύνοψη ημέρας',
```

en block: the same keys with `'Day'`, `'Today'`, `'Yesterday'`, `'All'`, `'The day changes at 06:00.'`, `'without GPS'`, `'Searched without GPS'`, `'Mark “searched without GPS”'`, `'Searched without GPS'`, `'Tap the corners of the ground that was searched. Tap the first again to close.'`, `'Mark the whole sector “{label}” as searched without GPS?'`, `'Shape on the map'`, `'Delete the mark “{label}”?'`, `'Continue tomorrow'`, `'Undo “continue”'`, `'Sector “{label}” stays unfinished and its team is freed. Continue?'`, `'To continue'`, `'Day summary'`.

- [ ] **Step 3: `assets/js/war-room-search-day.js`**

```js
/* Which day of a long search the map and the figures show (SAR phase 6). Command only. */
const WR_DAY_KEY = 'wr-search-day-' + (typeof WR_MISSION_ID !== 'undefined' ? WR_MISSION_ID : 0);
let wrSearchDay = 'all';
try { wrSearchDay = sessionStorage.getItem(WR_DAY_KEY) || 'all'; } catch (e) { /* starts on all */ }

function wrDayQuery() { return '&day=' + wrSearchDay; }
function wrDayLabel() { return wrSearchDay === 'all' ? '' : t('search_day.' + wrSearchDay); }

function wrDayPaint() {
    document.querySelectorAll('#searchDayBox [data-day]').forEach(b => {
        const on = b.dataset.day === wrSearchDay;
        b.classList.toggle('active', on);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    const link = document.getElementById('searchSummaryLink');
    if (link) link.href = 'mission-search-summary.php?mission_id=' + WR_MISSION_ID + wrDayQuery();
}

document.getElementById('searchDayBox')?.addEventListener('click', e => {
    const b = e.target.closest('[data-day]');
    if (!b || b.dataset.day === wrSearchDay) return;
    wrSearchDay = b.dataset.day;
    try { sessionStorage.setItem(WR_DAY_KEY, wrSearchDay); } catch (e2) { /* not remembered */ }
    wrDayPaint();
    if (typeof ringAreaLoad === 'function') ringAreaLoad(true);
    if (typeof wrCovLoad === 'function') { wrCovLoad(); wrCovUi(); }
    document.dispatchEvent(new CustomEvent('wr-day-changed'));
});
wrDayPaint();
```

Load it in `war-room.php` on the line before `war-room-team-coverage.js`, with the same `?v=APP_VERSION.filemtime` form.

- [ ] **Step 4: Card markup** — in `war-room.php`, first child of `#ringAreaBox`:

```php
                    <div class="d-flex align-items-center gap-2 mb-1" id="searchDayBox">
                        <span class="small fw-semibold"><?= t('search_day.label') ?></span>
                        <div class="btn-group btn-group-sm flex-grow-1" role="group">
                            <?php foreach (['today', 'yesterday', 'all'] as $day): ?>
                            <button type="button" class="btn btn-outline-primary" data-day="<?= $day ?>"><?= t('search_day.' . $day) ?></button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="small text-muted mb-1"><?= t('search_day.hint') ?></div>
                    <a class="btn btn-sm btn-outline-primary w-100 mb-2" id="searchSummaryLink" target="_blank" rel="noopener" href="mission-search-summary.php?mission_id=<?= (int) $mission['id'] ?>"><i class="bi bi-printer me-1"></i><?= t('search_day.summary_btn') ?></a>
```

after `#ringAreaOther`: `<div id="ringAreaManual"></div>`; and after `#ringAreaDrawBtn`:

```php
                    <button type="button" class="btn btn-sm btn-outline-secondary w-100 mb-2" id="ringAreaSearchedBtn"><i class="bi bi-check2-square me-1"></i><?= t('search_day.manual_btn') ?></button>
```

- [ ] **Step 5: `war-room-ring-area.js`**

- `ringAreaLoad`: the URL becomes `'mission-ring-area.php?mission_id=' + WR_MISSION_ID + wrDayQuery() + '&sig=' + encodeURIComponent(sig)`.
- `ringAreaApply`: first line `if (data.day_param && data.day_param !== wrSearchDay) return; // an answer for the day just left`.
- Every POST body (`ringAreaReview`, `ringAreaDelete`, and the two in `war-room-sector-draw.js`) gets `day: wrSearchDay`.
- `ringAreaSectorLineHtml`: append to the `escapeHtml(...)` text `+ (s.manual_m2 ? ' · ' + escapeHtml(t('search_day.manual')) + ' ' + ringAreaStr(s.manual_m2) : '')` inside the div.
- In the `rows` template, the «searched» cell becomes:

```js
<td>${ringAreaStr(r.searched_m2)} <span class="text-muted">${r.percent}%</span>${r.manual_m2 ? `<div style="color:#7048e8">+${ringAreaStr(r.manual_m2)} ${escapeHtml(t('search_day.manual'))}</div>` : ''}</td>
```

- At the end of `ringAreaRender()`:

```js
    const manual = d.manual || [];
    document.getElementById('ringAreaManual').innerHTML = manual.length
        ? `<div class="small fw-semibold" style="color:#7048e8">${escapeHtml(t('search_day.manual_title'))}</div><ul class="list-unstyled small mb-2">${manual.map(m =>
            line((m.label || t('search_day.manual_shape')) + ' · ' + m.day, m.m2,
                ` <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1" data-searched-del="${m.id}"><i class="bi bi-x-lg"></i></button>`)).join('')}</ul>` : '';
```

- In `ringAreaRenderLayer()`:

```js
    (ringAreaData.manual || []).forEach(m => {
        L.polygon(m.geo, {color: '#7048e8', weight: 2, dashArray: '2 6', fillColor: '#7048e8', fillOpacity: 0.25, interactive: false}).addTo(ringAreaLayer);
    });
```

- New functions, and two branches in the `#ringAreaBox` click handler (`[data-searched-del]` → `searchedDelete(Number(...))`, `#ringAreaSearchedBtn` → `sectorDrawFromCard('searched')`):

```js
function searchedPost(fields) {
    const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, day: wrSearchDay, ...fields});
    return fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json())
        .then(data => { if (data.ok) ringAreaApply(data); else alert(data.error || t('common.send_failed')); return !!data.ok; })
        .catch(() => { alert(t('common.send_failed')); return false; });
}

function searchedSector(id) {
    const item = sectors.find(s => String(s.id) === String(id));
    if (item && confirm(t('search_day.manual_confirm', {label: item.label}))) searchedPost({action: 'searched', sector_id: id});
}

function searchedDelete(id) {
    const m = (ringAreaData.manual || []).find(x => x.id === id);
    if (m && confirm(t('search_day.manual_delete_confirm', {label: m.label || t('search_day.manual_shape')}))) searchedPost({action: 'searched_delete', id});
}
```

- [ ] **Step 6: `war-room-sector-draw.js`** — add shape `searched`:

```js
            const block = shape === 'block';
            const searched = shape === 'searched';
            const count = (sectors || []).filter(s => !!s.path === (shape === 'line')).length + 1;
            const name = block || searched ? '' : t(shape === 'line' ? 'sector.draw.default_line' : 'sector.draw.default_area', {n: count});
            const hint = searched ? 'search_day.manual_draw_hint' : block ? 'ring_area.draw_hint' : shape === 'line' ? 'sector.draw.hint_line' : 'sector.draw.hint_area';
```

`const field = searched ? '' : block ? ... : ...;` and in `sectorDrawSave()`, before the `block` branch:

```js
    if (st.shape === 'searched') {
        st.saving = true;
        sectorDrawRender();
        // A refused save keeps the drawing, so it can be sent again.
        searchedPost({action: 'searched', points: JSON.stringify(st.points)}).then(ok => {
            if (ok) sectorDrawStop();
            else { st.saving = false; sectorDrawRender(); }
        });
        return;
    }
```

- [ ] **Step 7: Sector rows in `war-room.php`** — in `sectorListRowHtml`, inside `manageHtml` before the delete button:

```js
        ${typeof ringAreaData !== 'undefined' && ringAreaData ? `<button type="button" class="btn btn-sm btn-outline-secondary mt-1 sector-searched-btn" data-id="${item.id}">${t('search_day.manual_sector_btn')}</button>` : ''}
        ${item.continue ? `<button type="button" class="btn btn-sm btn-outline-secondary mt-1 sector-continue-btn" data-id="${item.id}" data-on="0">${t('search_day.continue_undo')}</button>`
            : (item.status !== 'completed' && item.status !== 'not_started' ? `<button type="button" class="btn btn-sm btn-outline-primary mt-1 sector-continue-btn" data-id="${item.id}" data-on="1">${t('search_day.continue_btn')}</button>` : '')}
```

Define once, next to `sectorListRowHtml`:

```js
const sectorContinueBadge = item => item.continue ? ` <span class="badge bg-primary">${t('search_day.continue_badge')}</span>` : '';
```

and put `${sectorContinueBadge(item)}` after the status badge in `sectorListRowHtml`, `renderMySectors` and the map popup. In `renderSectorsList` add:

```js
    list.querySelectorAll('.sector-searched-btn').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); searchedSector(btn.dataset.id); }));
    list.querySelectorAll('.sector-continue-btn').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); sectorContinue(btn.dataset.id, btn.dataset.on, btn); }));
```

and next to `sectorAdminSetStatus`:

```js
function sectorContinue(id, on, btnEl) {
    const item = sectors.find(s => String(s.id) === String(id));
    if (on === '1' && !confirm(t('search_day.continue_confirm', {label: item.label}))) return;
    btnEl.disabled = true;
    const data = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action: 'continue', id, on});
    fetch('mission-sector.php', {method: 'POST', body: data}).then(r => r.json()).then(result => {
        if (result.ok) sectorRefreshAfter(result.sectors, result.areas);
        else { alert(result.error || t('common.send_failed')); btnEl.disabled = false; }
    }).catch(e => actionRequestFailed(btnEl, e));
}
```

In `war-room-sector-screen.js`, after `sectorScreenHow` is set: `if (item.continue) document.getElementById('sectorScreenHow').textContent = t('search_day.continue_badge') + ' · ' + document.getElementById('sectorScreenHow').textContent;`

- [ ] **Step 8: The two heat layers**

- `war-room-team-coverage.js`, `wrCovLoad()`: add `+ (typeof wrDayQuery === 'function' ? wrDayQuery() : '')` to the URL; in `wrCovUi()` add `wrCovOn && typeof wrDayLabel === 'function' ? wrDayLabel() : ''` to the `sum` array.
- `war-room-console-overlay.js`, `heatLoad()`: the same URL addition; after `heatBtn`'s click listener add `document.addEventListener('wr-day-changed', () => heatLoad());`; in `paintHeatLegend()` set the title text to `$('.wrc-ov-heat-t', heatLegend).textContent = t('console.ov_heat_title') + (typeof wrDayLabel === 'function' && wrDayLabel() ? ' · ' + wrDayLabel() : '');`

- [ ] **Step 9: Verify** — `node --check` on the five JS files, `node --test tests/js/*.test.js`, PHPUnit on `SearchDayTest.php RingAreaTest.php`. Expected: all PASS (the summary page itself comes in Task 5; this test only checks its link).
- [ ] **Step 10: Commit** — `git commit -m "feat: day selector, searched-without-GPS and continue buttons"`

---

### Task 5: The end-of-day summary

**Files:**
- Create: `includes/functions-search-summary.php`, `mission-search-summary.php`
- Modify: `tests/GuestAccessTest.php` (`COMMAND_ONLY`), `includes/lang/war-room.php`
- Test: `tests/SearchDayTest.php`

**Interfaces:**
- Produces: `searchDaySummary(int $missionId, ?string $day): array` with keys `ring` (as `computeMissionRingArea`), `sectors` (`id,label,geo,status,team,continue`), `completed` (`label,team,time`), `continue` (`label`), `impassable` (`reason,geo,new`), `notes` (`time,sector,team,note`), `cells` (`[lat,lng,seconds]`), `cell_m`.

- [ ] **Step 1: Failing test**

```php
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
```

- [ ] **Step 2: Run** — expected FAIL, file not found.

- [ ] **Step 3: `includes/functions-search-summary.php`**

```php
<?php
/** What one search day came to (SAR phase 6): the data of mission-search-summary.php. */

require_once __DIR__ . '/functions-ring-area.php';

function searchDaySummary(int $missionId, ?string $day): array {
    [$logSql, $logParams] = searchDaySql($day, 'l.created_at');
    $log = dbFetchAll(
        "SELECT l.sector_id, l.to_status, l.note, l.created_at, s.label, s.status, mt.codename, mt.team_number
         FROM mission_sector_status_log l
         JOIN mission_search_sectors s ON s.id = l.sector_id
         LEFT JOIN mission_teams mt ON mt.id = l.team_id
         WHERE s.mission_id = ?$logSql ORDER BY l.created_at, l.id",
        [$missionId, ...$logParams]
    );
    $team = fn(array $r) => $r['team_number'] !== null ? teamLabel($r['codename'], $r['team_number']) : '';
    $completed = [];
    $notes = [];
    foreach ($log as $r) {
        $time = date('d/m H:i', strtotime($r['created_at']));
        if ($r['to_status'] === 'completed' && $r['status'] === 'completed') {
            $completed[$r['sector_id']] = ['label' => $r['label'], 'team' => $team($r), 'time' => $time];
        }
        if (trim((string) $r['note']) !== '') {
            $notes[] = ['time' => $time, 'sector' => $r['label'], 'team' => $team($r), 'note' => $r['note']];
        }
    }

    $sectors = [];
    foreach (loadMissionSectorsForUser($missionId, 0, false, false) as $s) {
        $sectors[] = ['id' => $s['id'], 'label' => $s['label'], 'geo' => $s['geo'], 'status' => $s['status'],
            'team' => $s['team_id'] ? $s['team_label'] : '', 'continue' => $s['continue']];
    }

    [$from, $to] = $day === null ? ['', '9999'] : searchDaySql($day)[1];
    $impassable = array_map(fn($r) => [
        'reason' => $r['reason'], 'geo' => json_decode($r['geo'], true),
        'new' => $day !== null && $r['created_at'] >= $from && $r['created_at'] < $to,
    ], dbFetchAll("SELECT reason, geo, created_at FROM mission_impassable_areas WHERE mission_id = ? AND status = 'approved' ORDER BY id", [$missionId]));

    $heat = computeMissionCoverageHeat($missionId, $day);
    return [
        'ring' => computeMissionRingArea($missionId, $day),
        'sectors' => $sectors,
        'completed' => array_values($completed),
        'continue' => array_values(array_filter($sectors, fn($s) => $s['continue'])),
        'impassable' => $impassable,
        'notes' => $notes,
        'cells' => $heat['cells'],
        'cell_m' => $heat['cell_m'],
    ];
}
```

- [ ] **Step 4: Strings** — el / en:

| key | el | en |
|---|---|---|
| `search_day.summary_title` | `Σύνοψη έρευνας` | `Search summary` |
| `search_day.summary_print` | `Εκτύπωση` | `Print` |
| `search_day.summary_all_days` | `Όλες οι ημέρες` | `All days` |
| `search_day.summary_zones` | `Ζώνες (στρέμματα)` | `Rings (στρέμματα, 1000 m²)` |
| `search_day.summary_completed` | `Τομείς που ολοκληρώθηκαν` | `Sectors completed` |
| `search_day.summary_continue` | `Για συνέχεια` | `To be continued` |
| `search_day.summary_impassable` | `Άβατα` | `Impassable ground` |
| `search_day.summary_new` | `νέο` | `new` |
| `search_day.summary_notes` | `Σημειώσεις ομάδων` | `Team notes` |
| `search_day.summary_none` | `Κανένα.` | `None.` |

- [ ] **Step 5: `mission-search-summary.php`**

```php
<?php
/**
 * VolunteerOps - What a search day came to, to print or keep (SAR phase 6). Command staff only,
 * open or closed mission. Printed with the browser, like mission-report-print.php.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/functions-search-summary.php';
requireLogin();

$missionId = (int) get('mission_id');
$mission = dbFetchOne("SELECT id, title, location, responsible_user_id FROM missions WHERE id = ? AND deleted_at IS NULL", [$missionId]);
if (!$mission || !canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, (int) getCurrentUserId())) {
    setFlash('error', t('sector.no_manage_permission'));
    redirect('dashboard.php');
}
session_write_close();

$day = searchDayInput((string) get('day'));
$data = searchDaySummary($missionId, $day);
$rings = ringAreaRings($missionId);
$str = fn(int $m2) => number_format($m2 / 1000, 0, ',', '.');
$list = function (array $lines) {
    if (!$lines) { echo '<p class="muted">' . h(t('search_day.summary_none')) . '</p>'; return; }
    echo '<ul>';
    foreach ($lines as $line) echo '<li>' . h($line) . '</li>';
    echo '</ul>';
};
?><!DOCTYPE html>
<html lang="<?= h(getUserLanguage((int) getCurrentUserId())) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h(t('search_day.summary_title') . ' - ' . $mission['title']) ?></title>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
<style>
    * { box-sizing: border-box; }
    body { font-family: Arial, Helvetica, sans-serif; font-size: 10pt; margin: 10mm; color: #1a1a1a; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    h1 { font-size: 15pt; margin: 0 0 2mm; } h2 { font-size: 11.5pt; margin: 5mm 0 2mm; }
    #map { height: 120mm; border: 1px solid #ccc; }
    table { border-collapse: collapse; width: 100%; } th, td { border: 1px solid #ccc; padding: 2px 6px; text-align: right; }
    .muted { color: #6c757d; } .manual { color: #7048e8; }
    @media print { .no-print { display: none; } body { margin: 0; } h2 { break-after: avoid; } }
</style>
</head>
<body>
<button type="button" class="no-print" onclick="window.print()"><?= h(t('search_day.summary_print')) ?></button>
<h1><?= h(t('search_day.summary_title')) ?>: <?= h($mission['title']) ?></h1>
<div class="muted"><?= h($day === null ? t('search_day.summary_all_days') : date('d/m/Y', strtotime($day)) . ' 06:00 – ' . date('d/m/Y', strtotime($day . ' +1 day')) . ' 06:00') ?><?= $mission['location'] ? ' · ' . h($mission['location']) : '' ?></div>
<div id="map"></div>

<?php if ($data['ring']['rows']): ?>
<h2><?= h(t('search_day.summary_zones')) ?></h2>
<table>
    <tr><?php foreach (['zone', 'total', 'blocked', 'searched', 'left', 'hours'] as $k): ?><th><?= h(t('ring_area.' . $k)) ?></th><?php endforeach; ?></tr>
    <?php foreach ($data['ring']['rows'] as $r): ?>
    <tr><th><?= $r['pct'] ?>%</th><td><?= $str($r['total_m2']) ?></td><td><?= $str($r['blocked_m2']) ?></td>
        <td><?= $str($r['searched_m2']) ?> (<?= $r['percent'] ?>%)<?php if ($r['manual_m2']): ?> <span class="manual">+<?= $str($r['manual_m2']) ?> <?= h(t('search_day.manual')) ?></span><?php endif; ?></td>
        <td><?= $str($r['left_m2']) ?></td><td><?= $r['team_hours'] === null ? '' : '~' . (int) ceil($r['team_hours']) ?></td></tr>
    <?php endforeach; ?>
</table>
<?php endif; ?>

<h2><?= h(t('search_day.summary_completed')) ?></h2>
<?php $list(array_map(fn($s) => implode(' · ', array_filter([$s['label'], $s['team'], $s['time']])), $data['completed'])); ?>
<h2><?= h(t('search_day.summary_continue')) ?></h2>
<?php $list(array_column($data['continue'], 'label')); ?>
<h2><?= h(t('search_day.summary_impassable')) ?></h2>
<?php $list(array_map(fn($i) => t('ring_area.reason_' . $i['reason']) . ($i['new'] ? ' (' . t('search_day.summary_new') . ')' : ''), $data['impassable'])); ?>
<?php if ($data['ring']['manual']): ?>
<h2 class="manual"><?= h(t('search_day.manual_title')) ?></h2>
<?php $list(array_map(fn($m) => ($m['label'] !== '' ? $m['label'] : t('search_day.manual_shape')) . ' · ' . $m['day'] . ' · ' . $str($m['m2']), $data['ring']['manual'])); ?>
<?php endif; ?>
<h2><?= h(t('search_day.summary_notes')) ?></h2>
<?php $list(array_map(fn($n) => implode(' · ', array_filter([$n['time'], $n['sector'], $n['team']])) . ': ' . $n['note'], $data['notes'])); ?>

<script>
const D = <?= json_encode(['cells' => $data['cells'], 'cellM' => $data['cell_m'], 'sectors' => $data['sectors'],
    'blocked' => array_column($data['impassable'], 'geo'), 'manual' => array_column($data['ring']['manual'], 'geo'), 'rings' => $rings],
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?>;
const map = L.map('map', {preferCanvas: true});
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {attribution: '© OpenStreetMap'}).addTo(map);
const bounds = L.latLngBounds([]);
const half = D.cellM / 2 / 111320;
D.cells.forEach(([lat, lng]) => {
    const w = half / Math.cos(lat * Math.PI / 180);
    L.rectangle([[lat - half, lng - w], [lat + half, lng + w]], {stroke: false, fillColor: '#0d6efd', fillOpacity: 0.35}).addTo(map);
    bounds.extend([lat, lng]);
});
D.manual.forEach(geo => { L.polygon(geo, {color: '#7048e8', weight: 2, dashArray: '2 6', fillOpacity: 0.25}).addTo(map); bounds.extend(geo); });
D.blocked.forEach(geo => L.polygon(geo, {color: '#495057', weight: 2, dashArray: '4 4', fillOpacity: 0.35}).addTo(map));
const colors = {completed: '#198754', in_progress: '#fd7e14', needs_recheck: '#dc3545'};
D.sectors.forEach(s => {
    const label = document.createElement('span');
    label.textContent = s.label;
    L.polygon(s.geo, {color: colors[s.status] || '#495057', weight: s.continue ? 4 : 2, fill: s.status === 'completed', fillOpacity: 0.12})
        .bindTooltip(label, {permanent: true, direction: 'center'}).addTo(map);
    bounds.extend(s.geo);
});
if (D.rings) {
    D.rings[1].forEach(r => L.circle(D.rings[0], {radius: r, color: '#6c757d', weight: 1, fill: false}).addTo(map));
    // The outer ring can be kilometres wide: fit to what was actually worked, else to the second ring.
    if (!bounds.isValid()) bounds.extend(L.latLng(D.rings[0]).toBounds(D.rings[1][1] * 2));
}
if (bounds.isValid()) map.fitBounds(bounds, {padding: [20, 20]}); else map.setView([37.97, 23.73], 7);
</script>
</body>
</html>
```

- [ ] **Step 6: `tests/GuestAccessTest.php`** — add to `COMMAND_ONLY`: `// The printable summary of a search day (SAR phase 6), linked from the sectors card.` / `'mission-search-summary.php',`.
- [ ] **Step 7: Run** — `tests/SearchDayTest.php tests/GuestAccessTest.php`. Expected: PASS.
- [ ] **Step 8: Commit** — `git commit -m "feat: printable end-of-day search summary"`

---

### Task 6: Version, full tests, browser

**Files:** `config.php`, `sw.js`, `CHANGELOG.md`

- [ ] **Step 1:** `APP_VERSION` 3.552.0, `CACHE_VERSION` `vo-v3.552.0`; CHANGELOG `### v3.552.0 - 2026-12-22 (Latest)` (remove «(Latest)» from 3.551.0): day selector (06:00), «ψάχτηκε χωρίς GPS», «συνέχεια αύριο», «Σύνοψη ημέρας», migration 238.
- [ ] **Step 2:** Full `C:\xampp\php\php.exe vendor/bin/phpunit` and `node --test tests/js/*.test.js`. Expected: all pass.
- [ ] **Step 3:** Copy the changed files to the XAMPP site `C:\Users\user\Desktop\volunteerops`, open a temporary QA mission with pings on two days, and check on desktop and 375 px: the selector changes table, team coverage and console heat; draw and delete a mark; mark a whole sector; «συνέχεια αύριο» frees the team and the team is told; the summary page and its print preview. Delete the QA data afterwards.
- [ ] **Step 4:** Commit `v3.552.0: multi-day search`. No push or PR without the user's go-ahead.
