# SAR Phase 5a: Ground Left per Ring and Impassable Ground Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The coordinator reads, per search ring, how much ground there is, how much cannot be walked, how much was searched and how much is left, and can mark ground as impassable.

**Architecture:** A new `includes/functions-ring-area.php` rasterises everything impassable onto the 20 m grid the coverage heat already uses, and counts it against the walked cells, per ring annulus and per sector. One endpoint, `mission-ring-area.php`, serves the figures and keeps the coordinator's impassable shapes; the page draws them from its own script.

**Tech Stack:** PHP 8.2, MySQL, Leaflet 1.9.4, Bootstrap 5, PHPUnit.

## Global Constraints

- Spec: `docs/superpowers/specs/2026-12-22-sar-sectors-design.md`, section "Φάση 5". This plan is 5a. Team reports from the field («Δεν περνιέται εδώ») are 5b. Slope shading is left out (Theodore, 2026-12-22).
- Unit: στρέμματα (1000 m²). `Μένει = Σύνολο − Άβατο − Ψάχτηκε`. The percentage is over what can be walked (`Σύνολο − Άβατο`).
- Each ring counts only its own annulus.
- `Ώρες ομάδας = Μένει ÷ (people × spacing × speed)`.
- Cliffs: 15 m each side. Impassable ground is never removed from view: it is drawn and listed as «ελέγχεται με άλλο μέσο».
- Command staff only. Volunteers see nothing new.
- Every user-visible string goes in `includes/lang/war-room.php`, Greek and English.
- PHP: `C:\xampp\php\php.exe`. Tests: `C:\xampp\php\php.exe vendor/bin/phpunit` and `node --test tests/js/*.test.js`. Baseline: 2667 PHP, 740 JS. `BaroFloorTest::testTheMedianIgnoresADoorSlam` can fail on a clock tick; rerun it.
- PHP tests read war-room.php through `\WarRoomSource::full()` only.
- Version 3.550.0, migration 236. No push or deploy without Theodore's go-ahead. No AI attribution in commits.

## Choices this plan makes where the spec is silent

1. Every restricted area counts as impassable (all three kinds); a restricted line counts 15 m each side.
2. The coordinator's shapes are a table of their own and raise no alarm, unlike restricted areas.
3. Water surfaces are a new OSM group, `lakes`, not part of `water`: tiles cached since 3.549.0 then fetch them by themselves. Only closed ways, not multipolygon relations, so a very large reservoir may need drawing by hand.
4. Cliffs and lakes are read from the cache; a button loads what is missing.
5. Team hours assume the average team size of the mission (5 when unknown), the medium spacing and the sweep speed, and say so under the table.
6. Past a 6 km outer ring the grid is 40 m instead of 20 m.
7. The table sits at the top of the sectors card and appears only when there are rings.
8. The AI assistant's ring percentage (`computeMissionRingCoverage`) is left as it is.

## File Structure

| File | Responsibility |
|---|---|
| `includes/functions-ring-area.php` (new) | Rasterising, per-ring and per-sector figures, impassable shapes |
| `mission-ring-area.php` (new) | Endpoint: figures (GET), add and remove a shape (POST) |
| `assets/js/war-room-ring-area.js` (new) | Table, list, map layer, OSM loading |
| `assets/js/war-room-sector-draw.js` | A third drawing shape, `block` |
| `includes/osm.php` | Group `lakes` |
| `war-room.php` | Table markup, script tag, line in the sector list |

---

### Task 1: Water surfaces from OpenStreetMap

**Files:**
- Modify: `includes/osm.php`
- Test: `tests/OsmParseTest.php`

**Interfaces:**
- Produces: group `lakes` in bundle `ground`; items `{t:'w', id, c:'lake', p:[[lat,lng],…]}`.

- [ ] **Step 1: Failing test** (add to `OsmParseTest`)

```php
    public function testAWaterSurfaceIsALakeAndAStreamIsNot(): void
    {
        $this->assertSame('ground', osmBundleOf('lakes'));
        $line = [['lat' => 35.2, 'lon' => 24.8], ['lat' => 35.21, 'lon' => 24.81], ['lat' => 35.2, 'lon' => 24.8]];
        $all = osmParseAll(json_encode(['elements' => [
            ['type' => 'way', 'id' => 1, 'geometry' => $line, 'tags' => ['natural' => 'water']],
            ['type' => 'way', 'id' => 2, 'geometry' => $line, 'tags' => ['waterway' => 'stream']],
        ]]));
        $this->assertSame([1], array_column($all['lakes'], 'id'));
        $this->assertSame([2], array_column($all['water'], 'id'));
    }
```

- [ ] **Step 2:** Run `--filter OsmParseTest`. Expected: FAIL, `null is identical to 'ground'`.

- [ ] **Step 3: Implement** in `includes/osm.php`:
  - `OSM_GROUPS`: append `'lakes'`.
  - `OSM_BUNDLES['ground']`: `['roads', 'water', 'lakes']`.
  - In `osmGroupStatements`, after `case 'water':`:

```php
        case 'lakes':
            return ['way["natural"="water"]' . $bb, 'out geom tags;'];
```

  - In `osmParseAll`: add `'lake' => 'lakes'` to `$groupOfLine` and `'lakes' => []` to `$out`; directly before the `waterway` line add:

```php
        if ($lineCategory === null && $type === 'w' && ($tags['natural'] ?? '') === 'water') $lineCategory = 'lake';
```

- [ ] **Step 4:** Run `--filter Osm`. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: water surfaces from OpenStreetMap"`

---

### Task 2: The figures (pure PHP)

**Files:**
- Create: `includes/functions-ring-area.php`, `tests/RingAreaTest.php`

**Interfaces:**
- Consumes: `coverageHeatCellDegrees(float $cellM, float $refLat)`, `sectorLineZone(array $path, float $halfM)`, `gpsDistanceMeters()`.
- Produces:
  - `ringFillPolygon(array &$set, array $geo, array $grid, array $clip): void` — `$grid = [$dLat, $dLng]`, `$clip = [minLat, maxLat, minLng, maxLng]`, keys `"i:j"`.
  - `ringFillLine(array &$set, array $path, float $halfM, array $grid, array $clip): void`
  - `ringAreaRows(array $radii, array $center, array $blocked, array $walked, array $grid, float $cellM, float $teamM2PerHour): array` — rows `{pct,total_m2,blocked_m2,searched_m2,left_m2,percent,team_hours}`.
  - `ringShapeStats(array $geo, array $blocked, array $walked, array $grid, float $cellM): array` — `{total_m2,blocked_m2,searched_m2,left_m2}`.

- [ ] **Step 1: Failing test** (`tests/RingAreaTest.php`)

```php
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
}
```

- [ ] **Step 2:** Run `--filter RingAreaTest`. Expected: FAIL, file not found.

- [ ] **Step 3: Implement** (`includes/functions-ring-area.php`)

```php
<?php
/**
 * How much ground each search ring and sector holds, what of it cannot be walked, what was
 * searched and what is left (SAR phase 5a). Everything is counted on one grid, the coverage
 * heat's, so overlapping shapes are never counted twice.
 */

require_once __DIR__ . '/functions-coverage-heat.php';

const RING_BLOCK_LINE_HALF_M = 15;
const RING_PERCENTILES = [25, 50, 75, 95];

/** Marks the cells whose centre lies in the polygon (scan line), inside $clip only. */
function ringFillPolygon(array &$set, array $geo, array $grid, array $clip): void {
    if (count($geo) < 3) return;
    [$dLat, $dLng] = $grid;
    $lats = array_column($geo, 0);
    $from = (int) ceil(max(min($lats), $clip[0]) / $dLat - 0.5);
    $to = (int) floor(min(max($lats), $clip[1]) / $dLat - 0.5);
    $n = count($geo);
    for ($i = $from; $i <= $to; $i++) {
        $lat = ($i + 0.5) * $dLat;
        $xs = [];
        for ($a = 0; $a < $n; $a++) {
            [$y1, $x1] = $geo[$a];
            [$y2, $x2] = $geo[($a + 1) % $n];
            if (($y1 > $lat) !== ($y2 > $lat)) {
                $xs[] = $x1 + ($lat - $y1) / ($y2 - $y1) * ($x2 - $x1);
            }
        }
        sort($xs);
        for ($k = 0; $k + 1 < count($xs); $k += 2) {
            $j1 = (int) ceil(max($xs[$k], $clip[2]) / $dLng - 0.5);
            $j2 = (int) floor(min($xs[$k + 1], $clip[3]) / $dLng - 0.5);
            for ($j = $j1; $j <= $j2; $j++) $set[$i . ':' . $j] = true;
        }
    }
}

/** A line as ground: $halfM each side, one stretch at a time so a bend cannot cancel itself out. */
function ringFillLine(array &$set, array $path, float $halfM, array $grid, array $clip): void {
    for ($i = 1; $i < count($path); $i++) {
        ringFillPolygon($set, sectorLineZone([$path[$i - 1], $path[$i]], $halfM), $grid, $clip);
    }
}

function ringAreaRows(array $radii, array $center, array $blocked, array $walked, array $grid, float $cellM, float $teamM2PerHour): array {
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

    $rows = [];
    $inner = 0;
    foreach ($radii as $r => $radius) {
        $total = (int) round(M_PI * ($radius ** 2 - $inner ** 2));
        $inner = $radius;
        $block = (int) min($total, $blockedPer[$r] * $cellM * $cellM);
        $done = (int) min($total - $block, $searchedPer[$r] * $cellM * $cellM);
        $left = $total - $block - $done;
        $walkable = $total - $block;
        $rows[] = [
            'pct' => RING_PERCENTILES[$r], 'total_m2' => $total, 'blocked_m2' => $block, 'searched_m2' => $done, 'left_m2' => $left,
            'percent' => $walkable > 0 ? (int) round($done / $walkable * 100) : 0,
            'team_hours' => $teamM2PerHour > 0 ? round($left / $teamM2PerHour, 1) : null,
        ];
    }
    return $rows;
}

function ringShapeStats(array $geo, array $blocked, array $walked, array $grid, float $cellM): array {
    $cells = [];
    ringFillPolygon($cells, $geo, $grid, [-90, 90, -180, 180]);
    $block = count(array_intersect_key($cells, $blocked));
    $done = count(array_intersect_key(array_diff_key($cells, $blocked), $walked));
    $m2 = (int) ($cellM * $cellM);
    return [
        'total_m2' => count($cells) * $m2, 'blocked_m2' => $block * $m2, 'searched_m2' => $done * $m2,
        'left_m2' => (count($cells) - $block - $done) * $m2,
    ];
}
```

- [ ] **Step 4:** Run `--filter RingAreaTest`. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: ground left per ring and sector"`

---

### Task 3: Impassable shapes, the mission's figures and the endpoint

**Files:**
- Modify: `includes/functions-ring-area.php`, `includes/migrations.php`, `sql/schema.sql`, `config.php` (`DB_SCHEMA_VERSION` 236), `includes/lang/war-room.php`
- Create: `mission-ring-area.php`
- Test: `tests/RingAreaTest.php`

**Interfaces:**
- Produces: `IMPASSABLE_REASONS`; `createImpassableArea(array $mission, int $userId, string $reason, string $pointsJson): array`; `deleteImpassableArea(int $missionId, int $id): bool`; `computeMissionRingArea(int $missionId): array` — `{sig, rows, sectors: {id: stats}, blocked: [{id,reason,geo,m2}], restricted: [{label,m2}], osm: {cliffs_m2,lakes_m2,missing: [[s,w,n,e]]}, assume: {people,spacing,speed}}`; `ringAreaSignature(int $missionId): string`.

- [ ] **Step 1: Failing test** (add to `RingAreaTest`)

```php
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
```

- [ ] **Step 2:** Run `--filter RingAreaTest`. Expected: FAIL, `Call to undefined function computeMissionRingArea()`.

- [ ] **Step 3: Implement.**

`includes/migrations.php`, after the version 235 entry:

```php
        [
            'version'     => 236,
            'description' => 'Ground the coordinator marks as impassable (mission_impassable_areas): counted out of the search rings, listed for drone or binoculars, raises no alarm.',
            'up' => function () {
                dbExecute(
                    "CREATE TABLE IF NOT EXISTS mission_impassable_areas (
                        id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        mission_id INT UNSIGNED NOT NULL,
                        reason VARCHAR(12) NOT NULL,
                        geo MEDIUMTEXT NOT NULL,
                        created_by INT UNSIGNED NULL,
                        created_at DATETIME NOT NULL,
                        KEY idx_mission (mission_id),
                        CONSTRAINT fk_impassable_mission FOREIGN KEY (mission_id) REFERENCES missions(id) ON DELETE CASCADE
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
                );
            },
        ],
```

Match the `id` type of `missions` as declared in `sql/schema.sql` (the foreign key fails otherwise), put the same `CREATE TABLE` in `sql/schema.sql`, and set `DB_SCHEMA_VERSION` to 236.

Append to `includes/functions-ring-area.php`:

```php
const IMPASSABLE_REASONS = ['cliff', 'fence', 'vegetation', 'water', 'other'];

function createImpassableArea(array $mission, int $userId, string $reason, string $pointsJson): array {
    $geo = sectorPointsInput($pointsJson, 3);
    if (!in_array($reason, IMPASSABLE_REASONS, true) || $geo === null) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    $id = (int) dbInsert(
        "INSERT INTO mission_impassable_areas (mission_id, reason, geo, created_by, created_at) VALUES (?, ?, ?, ?, NOW())",
        [(int) $mission['id'], $reason, json_encode($geo), $userId]
    );
    logAudit('create_impassable_area', 'mission_impassable_areas', $id, null, ['mission_id' => (int) $mission['id'], 'reason' => $reason]);
    return ['ok' => true, 'id' => $id];
}

function deleteImpassableArea(int $missionId, int $id): bool {
    if (!dbFetchValue("SELECT id FROM mission_impassable_areas WHERE id = ? AND mission_id = ?", [$id, $missionId])) {
        return false;
    }
    dbExecute("DELETE FROM mission_impassable_areas WHERE id = ?", [$id]);
    logAudit('delete_impassable_area', 'mission_impassable_areas', $id, null, ['mission_id' => $missionId]);
    return true;
}

/** The centre and the four radii, or null when there are no rings. */
function ringAreaRings(int $missionId): ?array {
    $p = loadMissingPersonForMission($missionId);
    if (!$p || $p['last_seen_lat'] === null || $p['last_seen_lng'] === null) return null;
    $radii = LPB_RING_TABLE[$p['subject_category'] ?? ''] ?? null;
    return $radii ? [[(float) $p['last_seen_lat'], (float) $p['last_seen_lng']], $radii] : null;
}

function ringAreaSignature(int $missionId): string {
    $rings = ringAreaRings($missionId);
    $rows = dbFetchOne(
        "SELECT (SELECT COALESCE(SUM(CRC32(CONCAT(id, reason, geo))), 0) FROM mission_impassable_areas WHERE mission_id = ?) AS i,
                (SELECT COALESCE(SUM(CRC32(CONCAT(id, shape, geo, label))), 0) FROM mission_restricted_areas WHERE mission_id = ?) AS r,
                (SELECT COUNT(*) FROM mission_team_members WHERE mission_id = ?) AS m,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(fetched_at), '')) FROM osm_feature_cache WHERE layer_group IN ('cliffs', 'lakes')) AS o",
        [$missionId, $missionId, $missionId]
    );
    return coverageHeatSignature($missionId) . '-' . dechex(crc32(json_encode([$rings, $rows])));
}

/** Cached cliffs and lakes of a box: [items by group, tiles still to load]. */
function ringAreaOsm(array $clip): array {
    $d = OSM_TILE_DIVISOR;
    $keys = [];
    for ($r = (int) floor($clip[0] * $d); $r <= (int) floor($clip[1] * $d); $r++) {
        for ($c = (int) floor($clip[2] * $d); $c <= (int) floor($clip[3] * $d); $c++) $keys[$r . '_' . $c] = [$r, $c];
    }
    if (!$keys || count($keys) > 200) return [['cliffs' => [], 'lakes' => []], []];
    $in = implode(',', array_fill(0, count($keys), '?'));
    $items = ['cliffs' => [], 'lakes' => []];
    $have = [];
    foreach (dbFetchAll(
        "SELECT tile_key, layer_group, payload, TIMESTAMPDIFF(SECOND, fetched_at, NOW()) AS age
         FROM osm_feature_cache WHERE layer_group IN ('cliffs', 'lakes') AND tile_key IN ($in)",
        array_keys($keys)
    ) as $row) {
        $list = json_decode((string) $row['payload'], true) ?: [];
        foreach ($list as $it) $items[$row['layer_group']][$it['t'] . $it['id']] = $it;
        // An empty row that is about to expire is the «try again later» marker of a failed load.
        if ($list || (int) $row['age'] < OSM_CACHE_TTL - OSM_RETRY_AFTER) $have[$row['tile_key']][$row['layer_group']] = true;
    }
    $missing = [];
    foreach ($keys as $key => [$r, $c]) {
        if (count($have[$key] ?? []) < 2) {
            // Just inside the tile, so the request maps to this tile alone.
            $missing[] = [($r + 0.01) / $d, ($c + 0.01) / $d, ($r + 0.99) / $d, ($c + 0.99) / $d];
        }
    }
    return [$items, $missing];
}

function computeMissionRingArea(int $missionId): array {
    $sig = ringAreaSignature($missionId);
    $rings = ringAreaRings($missionId);
    $sectors = [];
    foreach (dbFetchAll("SELECT id, geo FROM mission_search_sectors WHERE mission_id = ?", [$missionId]) as $s) {
        $geo = json_decode($s['geo'], true);
        if (is_array($geo) && count($geo) >= 3) $sectors[(int) $s['id']] = $geo;
    }
    $config = sectorSearchConfig();
    $people = (int) round((float) dbFetchValue(
        "SELECT AVG(n) FROM (SELECT COUNT(*) AS n FROM mission_team_members WHERE mission_id = ? GROUP BY team_id) t",
        [$missionId]
    )) ?: 5;
    $assume = ['people' => $people, 'spacing' => $config['spacing']['medium'], 'speed' => $config['sweepSpeedKmh']];
    $result = ['sig' => $sig, 'rows' => [], 'sectors' => [], 'blocked' => [], 'restricted' => [],
        'osm' => ['cliffs_m2' => 0, 'lakes_m2' => 0, 'missing' => []], 'assume' => $assume];
    if (!$rings && !$sectors) return $result;

    // The box everything is counted in: the outer ring and every sector.
    $lats = [];
    $lngs = [];
    if ($rings) {
        [$center, $radii] = $rings;
        $outer = max($radii);
        $dy = $outer / 111320;
        $dx = $outer / (111320 * cos(deg2rad($center[0])));
        array_push($lats, $center[0] - $dy, $center[0] + $dy);
        array_push($lngs, $center[1] - $dx, $center[1] + $dx);
    }
    foreach ($sectors as $geo) {
        array_push($lats, ...array_column($geo, 0));
        array_push($lngs, ...array_column($geo, 1));
    }
    $clip = [min($lats), max($lats), min($lngs), max($lngs)];
    $cellM = $rings && max($rings[1]) > 6000 ? 40 : 20;
    $grid = coverageHeatCellDegrees($cellM, ($clip[0] + $clip[1]) / 2);
    $cellArea = $cellM * $cellM;

    $blocked = [];
    $add = function (array $set) use (&$blocked, $cellArea): int {
        $blocked += $set;
        return count($set) * $cellArea;
    };
    foreach (dbFetchAll("SELECT id, reason, geo FROM mission_impassable_areas WHERE mission_id = ? ORDER BY id", [$missionId]) as $row) {
        $geo = json_decode($row['geo'], true);
        $set = [];
        ringFillPolygon($set, $geo, $grid, $clip);
        $result['blocked'][] = ['id' => (int) $row['id'], 'reason' => $row['reason'], 'geo' => $geo, 'm2' => $add($set)];
    }
    foreach (loadMissionRestrictedAreasForUser($missionId) as $area) {
        $set = [];
        if ($area['shape'] === 'line') ringFillLine($set, $area['geo'], RING_BLOCK_LINE_HALF_M, $grid, $clip);
        else ringFillPolygon($set, $area['geo'], $grid, $clip);
        if ($set) $result['restricted'][] = ['label' => $area['label'], 'm2' => $add($set)];
    }
    [$osm, $missing] = ringAreaOsm($clip);
    $cliffs = [];
    foreach ($osm['cliffs'] as $it) ringFillLine($cliffs, $it['p'] ?? [], RING_BLOCK_LINE_HALF_M, $grid, $clip);
    $lakes = [];
    foreach ($osm['lakes'] as $it) ringFillPolygon($lakes, $it['p'] ?? [], $grid, $clip);
    $result['osm'] = ['cliffs_m2' => $add($cliffs), 'lakes_m2' => $add($lakes), 'missing' => $missing];

    $ground = coverageHeatGround($missionId);
    $pings = dbFetchAll(
        "SELECT vp.user_id, vp.lat, vp.lng, vp.accuracy_meters, vp.created_at FROM volunteer_pings vp
         JOIN shifts s ON s.id = vp.shift_id
         WHERE s.mission_id = ? AND (vp.accuracy_meters IS NULL OR vp.accuracy_meters <= ?)
         ORDER BY vp.user_id, vp.created_at, vp.id",
        [$missionId, coverageHeatLoosestAccuracy($ground['terrains'])]
    );
    $walked = [];
    // No cap on the cells: a capped answer would grow them and overstate what was searched.
    foreach (coverageHeatCells($pings, $ground, $cellM, PHP_INT_MAX)['cells'] as [$lat, $lng]) {
        $walked[(int) floor($lat / $grid[0]) . ':' . (int) floor($lng / $grid[1])] = true;
    }

    if ($rings) {
        $perHour = $assume['people'] * $assume['spacing'] * $assume['speed'] * 1000;
        $result['rows'] = ringAreaRows($rings[1], $rings[0], $blocked, $walked, $grid, $cellM, $perHour);
    }
    foreach ($sectors as $id => $geo) {
        $result['sectors'][$id] = ringShapeStats($geo, $blocked, $walked, $grid, $cellM);
    }
    return $result;
}
```

At the top of the file, next to the coverage-heat line, add `require_once __DIR__ . '/lpb-rings.php';` and `require_once __DIR__ . '/osm.php';`. (`functions-sector-tactic.php` comes with the coverage heat.)

`mission-ring-area.php` (same gate as `mission-coverage-heat.php`):

```php
<?php
/**
 * VolunteerOps - Ground left per search ring (SAR phase 5a). Command staff only.
 * GET: the figures (`sig` = what the page already has). POST: add or remove an impassable shape.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/functions-ring-area.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$userId = (int) getCurrentUserId();
$missionId = (int) (isPost() ? post('mission_id') : get('mission_id'));
$mission = dbFetchOne(
    "SELECT id, status, show_in_ops, responsible_user_id FROM missions WHERE id = ? AND deleted_at IS NULL",
    [$missionId]
);
if (!$mission || $mission['status'] !== STATUS_OPEN || empty($mission['show_in_ops'])) {
    echo json_encode(['ok' => false, 'error' => t('common.mission_not_found_or_inactive')]);
    exit;
}
if (!canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId)) {
    echo json_encode(['ok' => false, 'error' => t('sector.no_manage_permission')]);
    exit;
}

if (isPost()) {
    if (!isValidCsrfToken($_SESSION['csrf_token'] ?? null, $_POST['csrf_token'] ?? null)) {
        echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
        exit;
    }
    if (post('action') === 'create') {
        $made = createImpassableArea($mission, $userId, (string) post('reason'), (string) post('points'));
        if (!$made['ok']) {
            echo json_encode($made);
            exit;
        }
    } elseif (post('action') !== 'delete' || !deleteImpassableArea($missionId, (int) post('id'))) {
        echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
        exit;
    }
}
session_write_close();

if (!isPost() && ringAreaSignature($missionId) === (string) get('sig')) {
    echo json_encode(['ok' => true, 'unchanged' => true]);
    exit;
}
echo json_encode(['ok' => true] + computeMissionRingArea($missionId));
```

Strings (Greek / English):

```php
        'ring_area.title' => 'Έδαφος ανά ζώνη (στρέμματα)',
        'ring_area.zone' => 'Ζώνη',
        'ring_area.total' => 'Σύνολο',
        'ring_area.blocked' => 'Άβατο',
        'ring_area.searched' => 'Ψάχτηκε',
        'ring_area.left' => 'Μένει',
        'ring_area.hours' => 'Ώρες ομάδας',
        'ring_area.assume' => 'Ώρες με {people} άτομα, {spacing} μ. απόσταση, {speed} χλμ/ώρα. Οι ζώνες είναι ενδεικτικές.',
        'ring_area.other_means' => 'Ελέγχεται με άλλο μέσο (drone, κιάλια, ειδική ομάδα)',
        'ring_area.osm_cliffs' => 'Γκρεμοί (OpenStreetMap)',
        'ring_area.osm_lakes' => 'Νερό (OpenStreetMap)',
        'ring_area.load_osm' => 'Φόρτωση γκρεμών και νερού',
        'ring_area.loading' => 'Φορτώνω… μένουν {n}',
        'ring_area.load_failed' => 'Το OpenStreetMap δεν απαντά. Δοκιμάστε αργότερα.',
        'ring_area.draw_btn' => 'Σημάδεψε άβατο',
        'ring_area.draw_hint' => 'Πατήστε τις γωνίες του άβατου. Ξαναπατήστε την πρώτη για να κλείσει.',
        'ring_area.reason_cliff' => 'Γκρεμός',
        'ring_area.reason_fence' => 'Περίφραξη ή ιδιοκτησία',
        'ring_area.reason_vegetation' => 'Πυκνή βλάστηση',
        'ring_area.reason_water' => 'Νερό',
        'ring_area.reason_other' => 'Άλλο',
        'ring_area.delete_confirm' => 'Να σβηστεί το άβατο «{reason}»;',
        'ring_area.sector_line' => 'Άβατο {blocked} · ψάχτηκε {searched} · μένει {left} στρ.',
```

```php
        'ring_area.title' => 'Ground per ring (στρέμματα, 1000 m²)',
        'ring_area.zone' => 'Ring',
        'ring_area.total' => 'Total',
        'ring_area.blocked' => 'Impassable',
        'ring_area.searched' => 'Searched',
        'ring_area.left' => 'Left',
        'ring_area.hours' => 'Team hours',
        'ring_area.assume' => 'Hours with {people} people, {spacing} m apart, {speed} km/h. The rings are indicative.',
        'ring_area.other_means' => 'Check by other means (drone, binoculars, specialist team)',
        'ring_area.osm_cliffs' => 'Cliffs (OpenStreetMap)',
        'ring_area.osm_lakes' => 'Water (OpenStreetMap)',
        'ring_area.load_osm' => 'Load cliffs and water',
        'ring_area.loading' => 'Loading… {n} left',
        'ring_area.load_failed' => 'OpenStreetMap is not answering. Try later.',
        'ring_area.draw_btn' => 'Mark impassable ground',
        'ring_area.draw_hint' => 'Tap the corners of the impassable ground. Tap the first again to close it.',
        'ring_area.reason_cliff' => 'Cliff',
        'ring_area.reason_fence' => 'Fence or property',
        'ring_area.reason_vegetation' => 'Thick vegetation',
        'ring_area.reason_water' => 'Water',
        'ring_area.reason_other' => 'Other',
        'ring_area.delete_confirm' => 'Delete the impassable ground "{reason}"?',
        'ring_area.sector_line' => 'Impassable {blocked} · searched {searched} · left {left} στρ.',
```

- [ ] **Step 4:** `C:\xampp\php\php.exe tests/migrate-fixture.php`, then the full PHPUnit suite. Expected: PASS. If a test lists tables that must be handled on mission delete, reset or backup, add the new table there.
- [ ] **Step 5:** `git add -A && git commit -m "feat: impassable ground and the ring figures endpoint"`

---

### Task 4: The table, the list and marking impassable ground

**Files:**
- Create: `assets/js/war-room-ring-area.js`
- Modify: `war-room.php` (markup, script tag, `sectorListRowHtml`), `assets/js/war-room-sector-draw.js`
- Test: `tests/RingAreaTest.php`

**Interfaces:**
- Consumes: `mission-ring-area.php`, `sectorDrawStart(shape)`, `osmRequest(body)`, globals `map`, `sectors`, `csrfToken`, `WR_MISSION_ID`, `jsLocale`, `t`, `escapeHtml`, `renderSectorsList(sectors)`.
- Produces: `ringAreaLoad(force?)`, `ringAreaApply(data)`, `ringAreaSectorLineHtml(id)`, drawing shape `'block'`.

- [ ] **Step 1: Failing test**

```php
    public function testThePageShowsTheTableAndCanMarkImpassableGround(): void
    {
        $page = \WarRoomSource::full();
        foreach (['id="ringAreaTable"', 'id="ringAreaDrawBtn"', 'assets/js/war-room-ring-area.js', 'ringAreaSectorLineHtml(item.id)'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $this->assertStringContainsString("shape === 'block'", file_get_contents(__DIR__ . '/../assets/js/war-room-sector-draw.js'));
    }
```

- [ ] **Step 2:** Run `--filter RingAreaTest`. Expected: FAIL.

- [ ] **Step 3: Create `assets/js/war-room-ring-area.js`**

```js
/*
 * «Έδαφος ανά ζώνη»: what each ring holds, what cannot be walked, what is left (SAR phase 5a).
 * Command only. The figures come from mission-ring-area.php.
 */
let ringAreaData = null, ringAreaLayer = null, ringAreaLoadingOsm = false;

const ringAreaStr = m2 => Math.round(m2 / 1000).toLocaleString(jsLocale);

function ringAreaLoad(force) {
    if (!document.getElementById('ringAreaBox') || document.hidden) return;
    const sig = !force && ringAreaData ? ringAreaData.sig : '';
    fetch('mission-ring-area.php?mission_id=' + WR_MISSION_ID + '&sig=' + encodeURIComponent(sig)).then(r => r.json())
        .then(data => { if (data.ok && !data.unchanged) ringAreaApply(data); }).catch(() => {});
}

function ringAreaApply(data) {
    ringAreaData = data;
    ringAreaRender();
    ringAreaRenderLayer();
    renderSectorsList(sectors);
}

function ringAreaSectorLineHtml(id) {
    const s = ringAreaData && ringAreaData.sectors[id];
    if (!s || !s.total_m2) return '';
    return `<div class="small text-muted">${escapeHtml(t('ring_area.sector_line', {blocked: ringAreaStr(s.blocked_m2), searched: ringAreaStr(s.searched_m2), left: ringAreaStr(s.left_m2)}))}</div>`;
}

function ringAreaRender() {
    const d = ringAreaData;
    const rings = document.getElementById('ringAreaRings');
    rings.classList.toggle('d-none', !d.rows.length);
    const head = ['zone', 'total', 'blocked', 'searched', 'left', 'hours'].map(k => `<th>${escapeHtml(t('ring_area.' + k))}</th>`).join('');
    const rows = d.rows.map(r => `<tr><th>${r.pct}%</th><td>${ringAreaStr(r.total_m2)}</td><td>${ringAreaStr(r.blocked_m2)}</td>
        <td>${ringAreaStr(r.searched_m2)} <span class="text-muted">${r.percent}%</span></td><td class="fw-semibold">${ringAreaStr(r.left_m2)}</td>
        <td>${r.team_hours === null ? '' : '~' + Math.ceil(r.team_hours)}</td></tr>`).join('');
    document.getElementById('ringAreaTable').innerHTML = d.rows.length
        ? `<table class="table table-sm small text-end mb-1"><thead><tr>${head}</tr></thead><tbody>${rows}</tbody></table>
           <div class="small text-muted mb-2">${escapeHtml(t('ring_area.assume', d.assume))}</div>` : '';

    const line = (label, m2, del) => `<li class="d-flex justify-content-between gap-2"><span>${escapeHtml(label)}</span><span class="text-nowrap">${ringAreaStr(m2)}${del}</span></li>`;
    const items = d.blocked.map(b => line(t('ring_area.reason_' + b.reason), b.m2,
        ` <button type="button" class="btn btn-link btn-sm text-danger p-0 ms-1" data-ring-del="${b.id}"><i class="bi bi-x-lg"></i></button>`))
        .concat(d.restricted.map(r => line(r.label, r.m2, '')))
        .concat(d.osm.cliffs_m2 ? [line(t('ring_area.osm_cliffs'), d.osm.cliffs_m2, '')] : [])
        .concat(d.osm.lakes_m2 ? [line(t('ring_area.osm_lakes'), d.osm.lakes_m2, '')] : []);
    document.getElementById('ringAreaOther').innerHTML = items.length
        ? `<div class="small fw-semibold">${escapeHtml(t('ring_area.other_means'))}</div><ul class="list-unstyled small mb-2">${items.join('')}</ul>` : '';
    const btn = document.getElementById('ringAreaOsmBtn');
    if (!ringAreaLoadingOsm) btn.classList.toggle('d-none', !d.osm.missing.length || !d.rows.length);
}

function ringAreaRenderLayer() {
    if (!map) return;
    if (!ringAreaLayer) ringAreaLayer = L.layerGroup().addTo(map);
    ringAreaLayer.clearLayers();
    ringAreaData.blocked.forEach(b => {
        L.polygon(b.geo, {color: '#495057', weight: 2, dashArray: '4 4', fillColor: '#495057', fillOpacity: 0.35})
            .bindTooltip(escapeHtml(t('ring_area.reason_' + b.reason)), {sticky: true}).addTo(ringAreaLayer);
    });
}

// One tile at a time: the server asks Overpass for one piece per request.
async function ringAreaLoadOsm() {
    if (ringAreaLoadingOsm || !ringAreaData) return;
    ringAreaLoadingOsm = true;
    const btn = document.getElementById('ringAreaOsmBtn');
    btn.disabled = true;
    const tiles = ringAreaData.osm.missing.slice();
    let failed = false;
    for (let i = 0; i < tiles.length && !failed; i++) {
        btn.textContent = t('ring_area.loading', {n: tiles.length - i});
        const [south, west, north, east] = tiles[i];
        for (let attempt = 0; attempt < 4; attempt++) {
            let data = null;
            try { data = await osmRequest({south, west, north, east, groups: 'cliffs,lakes'}); } catch (e) { data = null; }
            if (!data || !data.ok || data.unavailable) { failed = true; break; }
            if (!(data.pending || []).length) break;
            await new Promise(r => setTimeout(r, 1500));
        }
    }
    ringAreaLoadingOsm = false;
    btn.disabled = false;
    btn.textContent = t('ring_area.load_osm');
    if (failed) alert(t('ring_area.load_failed'));
    ringAreaLoad(true);
}

function ringAreaDelete(id) {
    const b = ringAreaData.blocked.find(x => x.id === id);
    if (!b || !confirm(t('ring_area.delete_confirm', {reason: t('ring_area.reason_' + b.reason)}))) return;
    const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action: 'delete', id});
    fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json())
        .then(data => { if (data.ok) ringAreaApply(data); else alert(data.error || t('common.send_failed')); })
        .catch(() => alert(t('common.send_failed')));
}

document.getElementById('ringAreaBox')?.addEventListener('click', event => {
    const del = event.target.closest('[data-ring-del]');
    if (del) ringAreaDelete(Number(del.dataset.ringDel));
    else if (event.target.closest('#ringAreaOsmBtn')) ringAreaLoadOsm();
    else if (event.target.closest('#ringAreaDrawBtn')) sectorDrawFromCard('block');
});
if (document.getElementById('ringAreaBox')) {
    setTimeout(ringAreaLoad, 3000);
    setInterval(ringAreaLoad, 60000);
}
```

`assets/js/war-room-sector-draw.js`:
- In the bar's `onAdd`, replace the hint key, the `count`/`name` lines and the `<input …>` with:

```js
            const block = shape === 'block';
            const count = (sectors || []).filter(s => !!s.path === (shape === 'line')).length + 1;
            const name = block ? '' : t(shape === 'line' ? 'sector.draw.default_line' : 'sector.draw.default_area', {n: count});
            const hint = block ? 'ring_area.draw_hint' : shape === 'line' ? 'sector.draw.hint_line' : 'sector.draw.hint_area';
            const field = block
                ? `<select class="form-select form-select-sm mb-1" data-draw="reason">${['cliff', 'fence', 'vegetation', 'water', 'other']
                    .map(r => `<option value="${r}">${escapeHtml(t('ring_area.reason_' + r))}</option>`).join('')}</select>`
                : `<input type="text" class="form-control form-control-sm mb-1" maxlength="255" data-draw="name" value="${escapeHtml(name)}">`;
```

using `${escapeHtml(t(hint))}` in the first line of the template and `${field}` where the input was.
- In `sectorDrawClick` and `sectorDrawRender`, `st.shape === 'area'` becomes `st.shape !== 'line'`.
- At the start of `sectorDrawSave`, after the guard:

```js
    if (st.shape === 'block') {
        const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action: 'create',
            reason: st.bar.getContainer().querySelector('[data-draw="reason"]').value, points: JSON.stringify(st.points)});
        st.saving = true;
        sectorDrawRender();
        const fail = message => { st.saving = false; sectorDrawRender(); alert(message || t('common.send_failed')); };
        fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json()).then(data => {
            if (!data.ok) { fail(data.error); return; }
            sectorDrawStop();
            ringAreaApply(data);
        }).catch(() => fail());
        return;
    }
```

`war-room.php`:
- Script tag for `war-room-ring-area.js` after `war-room-sector-draw.js`, same `?v=…filemtime` form.
- In the sectors card, directly under the `sector.note` paragraph:

```php
                <div id="ringAreaBox">
                    <div id="ringAreaRings" class="d-none">
                        <div class="small fw-semibold mb-1"><?= t('ring_area.title') ?></div>
                        <div id="ringAreaTable" class="table-responsive"></div>
                    </div>
                    <div id="ringAreaOther"></div>
                    <button type="button" class="btn btn-sm btn-outline-secondary w-100 mb-2 d-none" id="ringAreaOsmBtn"><?= t('ring_area.load_osm') ?></button>
                    <button type="button" class="btn btn-sm btn-outline-secondary w-100 mb-2" id="ringAreaDrawBtn"><i class="bi bi-slash-circle me-1"></i><?= t('ring_area.draw_btn') ?></button>
                </div>
```

- In `sectorListRowHtml`, directly after `${doneNote}`, add `${typeof ringAreaSectorLineHtml === 'function' ? ringAreaSectorLineHtml(item.id) : ''}`.
- `renderSectorsList` skips a redraw when its signature is unchanged: add `typeof ringAreaData !== 'undefined' && ringAreaData ? ringAreaData.sig : ''` to that signature, or the new line never appears.

- [ ] **Step 4:** `php -l war-room.php`, `node --check` on both scripts, both test suites. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: ground per ring table and impassable marking"`

---

### Task 5: Browser check and release notes

- [ ] **Step 1:** Copy the files changed since v3.549.0 (not `tests/`, not `docs/`) to `C:\Users\user\Desktop\volunteerops`.
- [ ] **Step 2:** On http://localhost/volunteer-ops/ with a temporary admin, a missing-person mission with last-seen point and category, `search_rings_enabled` on (note the previous value), a team and some seeded `volunteer_pings`:
  1. The table shows four rings; total − impassable − searched = left in each.
  2. «Σημάδεψε άβατο» draws a shape; the ring's impassable grows, the shape is listed and drawn; deleting it restores the figures.
  3. A restricted area adds to impassable and raises its alarm as before; the coordinator's shape raises none.
  4. «Φόρτωση γκρεμών και νερού» runs to the end, or says OpenStreetMap is not answering.
  5. Each sector row shows its line.
  6. Time the `mission-ring-area.php` answer for the 95 % ring; it should be under 3 s.
  7. A volunteer gets `ok:false` from the endpoint and sees no table.
  8. Console: no new errors.
- [ ] **Step 3:** Delete the temporary data, restore the setting.
- [ ] **Step 4:** Version 3.550.0 in `config.php` and `sw.js`, and in `CHANGELOG.md`:

```markdown
### v3.550.0 - 2026-12-22 (Latest)
- Feature: ground per search ring. The coordinator reads total, impassable, searched and left in στρέμματα, with a rough number of team hours, and the same line under each sector.
- Feature: «Σημάδεψε άβατο» marks ground that cannot be walked (cliff, fence, vegetation, water). It is counted out and listed for drone or binoculars. Restricted areas and the cliffs and water of OpenStreetMap count too.
- Database: migration 236 adds one table; it runs on the first page load.
```

- [ ] **Step 5:** Full tests, `git add -A && git commit -m "v3.550.0: ground per ring and impassable areas"`.
