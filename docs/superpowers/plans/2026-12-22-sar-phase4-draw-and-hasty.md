# SAR Phase 4: Hand Drawing, Snapping and Hasty Search Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The coordinator draws a sector, or a hasty-search line along a path or stream, straight on the live map with points that snap to roads, paths, water and neighbouring sectors, then gives it to a team.

**Architecture:** A hand-drawn sector owns a hidden search area (`mission_search_areas.is_solo`). A hasty search is a sector with `tactic = 'hasty'`, the line in `path` and a 25 m zone each side in `geo`, so status, acknowledgement, notifications and coverage work unchanged. Snapping is a pure browser function over OpenStreetMap lines served by the existing `mission-osm.php`.

**Tech Stack:** PHP 8.2, MySQL, Leaflet 1.9.4, Bootstrap 5, PHPUnit, `node --test`.

## Global Constraints

- Spec: `docs/superpowers/specs/2026-12-22-sar-sectors-design.md`, section "Φάση 4" (and the "Γρήγορη" lines of "Φάση 2").
- Snap distance: 20 px on screen. Only points snap, never the segment between them.
- Hasty zone: 25 m each side of the line. Hasty speed 3 km/h, a setting.
- Roads and water are downloaded only for the area being drawn on and kept in the cache; the bulk download does not change (Theodore, 2026-12-22).
- Drawing and hasty ship together in one release (Theodore, 2026-12-22).
- Without Overpass and without cache, drawing works with no snapping.
- Every user-visible string goes in `includes/lang/war-room.php`, Greek and English (settings page labels are Greek only, like their neighbours).
- PHP: `C:\xampp\php\php.exe`. Tests: `C:\xampp\php\php.exe vendor/bin/phpunit` and `node --test tests/js/*.test.js`. Baseline: 2661 PHP, 736 JS. `BaroFloorTest::testTheMedianIgnoresADoorSlam` can fail on a clock tick; rerun it.
- PHP tests read war-room.php through `\WarRoomSource::full()` only.
- Version 3.549.0 (or the next free one), migration 235. No push or deploy without Theodore's go-ahead. No AI attribution in commits.

## Choices this plan makes where the spec is silent

1. Saving a drawing opens the assign window at once; closing it leaves the sector unassigned.
2. A line starts at the first point tapped. To walk it the other way, delete and draw again.
3. A hasty sector cannot be split and cannot be turned into a sweep or village; a drawn polygon cannot be turned into hasty.
4. Deleting the last sector of a hidden area deletes the area.
5. Snapping needs zoom 14 or closer.
6. A switchback tighter than 50 m makes the 25 m zone overlap itself; coverage may under-count there.

## File Structure

| File | Responsibility |
|---|---|
| `assets/js/sector-draw.js` (new) | Pure geometry: snap a point, path length, progress along a path |
| `assets/js/war-room-sector-draw.js` (new) | Drawing mode on the live map: taps, bar, snap data, save |
| `includes/functions-sector-tactic.php` | Point validation, line zone, hasty tactic, config |
| `includes/functions-warroom.php` | Create a hand-drawn sector, loaders, assignment rule, solo area cleanup |
| `includes/osm.php` | `roads` and `water` groups in a new `ground` bundle |
| `mission-sector.php` | `create_free` action, delete cleanup |
| `war-room.php` | Entry points, line on the map, hidden areas, assign window, order popup |
| `assets/js/war-room-sector-screen.js` | Line on the team screen |

---

### Task 1: Snapping and path geometry (pure JS)

**Files:**
- Create: `assets/js/sector-draw.js`, `tests/js/sector-draw.test.js`

**Interfaces:**
- Consumes: `metersPerDegreeLat(lat)`, `metersPerDegreeLng(lat)` from `war-room-utils.js`.
- Produces: `sectorSnap(lat, lng, {points, lines}, maxM) → {lat, lng, kind: 'vertex'|'line'|null}`; `sectorPathLength(path) → metres`; `sectorPathProgress(path, lat, lng) → {distanceM, remainingM} | null`.

- [ ] **Step 1: Write the failing test** (`tests/js/sector-draw.test.js`)

```js
'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {metersPerDegreeLat, metersPerDegreeLng} = require('../../assets/js/war-room-utils.js');
const {sectorSnap, sectorPathLength, sectorPathProgress} = require('../../assets/js/sector-draw.js');

// A point x metres east and y metres north of a spot on Crete.
const at = (x, y) => [35 + y / metersPerDegreeLat(35), 25 + x / metersPerDegreeLng(35)];
const xy = p => [(p.lng - 25) * metersPerDegreeLng(35), (p.lat - 35) * metersPerDegreeLat(35)];
const near = (actual, expected, tol = 0.5) => assert.ok(Math.abs(actual - expected) <= tol, `${actual} vs ${expected}`);

test('a tap near a road lands on it', () => {
    const got = sectorSnap(...at(50, 8), {points: [], lines: [[at(0, 0), at(100, 0)]]}, 20);
    assert.equal(got.kind, 'line');
    near(xy(got)[0], 50); near(xy(got)[1], 0);
});

test('a neighbouring corner wins over a nearer line', () => {
    const got = sectorSnap(...at(50, 3), {points: [at(60, 3)], lines: [[at(0, 0), at(100, 0)]]}, 20);
    assert.equal(got.kind, 'vertex');
    near(xy(got)[0], 60); near(xy(got)[1], 3);
});

test('nothing within reach leaves the tap where it was', () => {
    const tap = at(50, 40);
    const got = sectorSnap(...tap, {points: [at(0, 0)], lines: [[at(0, 0), at(100, 0)]]}, 20);
    assert.deepEqual(got, {lat: tap[0], lng: tap[1], kind: null});
});

test('length and progress along a line with a corner', () => {
    const path = [at(0, 0), at(100, 0), at(100, 100)];
    near(sectorPathLength(path), 200);
    const got = sectorPathProgress(path, ...at(40, 10));
    near(got.distanceM, 10); near(got.remainingM, 160);
    assert.equal(sectorPathProgress([at(0, 0)], ...at(0, 0)), null);
});
```

- [ ] **Step 2:** Run `node --test tests/js/sector-draw.test.js`. Expected: FAIL, `Cannot find module`.

- [ ] **Step 3: Implement** (`assets/js/sector-draw.js`)

```js
/*
 * Geometry for drawing sectors and hasty-search lines by hand (SAR phase 4). Pure functions.
 */
const drawUtils = typeof module !== 'undefined' && module.exports
    ? require('./war-room-utils.js')
    : {metersPerDegreeLat, metersPerDegreeLng};

// Metres east/north of (lat, lng).
function sectorDrawPlane(lat, lng) {
    const kx = drawUtils.metersPerDegreeLng(lat), ky = drawUtils.metersPerDegreeLat(lat);
    return {
        xy: p => [(p[1] - lng) * kx, (p[0] - lat) * ky],
        at: (x, y) => ({lat: lat + y / ky, lng: lng + x / kx}),
    };
}

// The point of segment a-b nearest the origin: [x, y, distance, fraction along the segment].
function sectorDrawNearest([ax, ay], [bx, by]) {
    const dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy;
    const u = l2 ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / l2)) : 0;
    const x = ax + u * dx, y = ay + u * dy;
    return [x, y, Math.hypot(x, y), u];
}

// Corners first: two sectors that share one leave no gap between them. Then the nearest line.
function sectorSnap(lat, lng, targets, maxM) {
    const plane = sectorDrawPlane(lat, lng);
    let best = null;
    (targets.points || []).forEach(p => {
        const d = Math.hypot(...plane.xy(p));
        if (d <= maxM && (!best || d < best.d)) best = {d, lat: p[0], lng: p[1], kind: 'vertex'};
    });
    if (!best) {
        (targets.lines || []).forEach(line => {
            for (let i = 1; i < line.length; i++) {
                const [x, y, d] = sectorDrawNearest(plane.xy(line[i - 1]), plane.xy(line[i]));
                if (d <= maxM && (!best || d < best.d)) best = {d, ...plane.at(x, y), kind: 'line'};
            }
        });
    }
    return best ? {lat: best.lat, lng: best.lng, kind: best.kind} : {lat, lng, kind: null};
}

function sectorPathLength(path) {
    let sum = 0;
    for (let i = 1; i < path.length; i++) {
        const plane = sectorDrawPlane(path[i - 1][0], path[i - 1][1]);
        sum += Math.hypot(...plane.xy(path[i]));
    }
    return sum;
}

// How far off the line somebody is, and how much of it is still ahead of them.
function sectorPathProgress(path, lat, lng) {
    if (!path || path.length < 2) return null;
    const plane = sectorDrawPlane(lat, lng);
    let best = null, done = 0;
    for (let i = 1; i < path.length; i++) {
        const a = plane.xy(path[i - 1]), b = plane.xy(path[i]);
        const len = Math.hypot(b[0] - a[0], b[1] - a[1]);
        const [, , d, u] = sectorDrawNearest(a, b);
        if (!best || d < best.distanceM) best = {distanceM: d, walkedM: done + u * len};
        done += len;
    }
    return {distanceM: best.distanceM, remainingM: done - best.walkedM};
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {sectorSnap, sectorPathLength, sectorPathProgress};
}
```

- [ ] **Step 4:** Run `node --test tests/js/*.test.js`. Expected: 740 pass, 0 fail.
- [ ] **Step 5:** `git add -A && git commit -m "feat: snapping and path geometry for hand-drawn sectors"`

---

### Task 2: Roads and water from OpenStreetMap

**Files:**
- Modify: `includes/osm.php` (`OSM_GROUPS`, `OSM_BUNDLES`, `osmGroupStatements`, `osmParseAll`)
- Test: `tests/OsmParseTest.php`

**Interfaces:**
- Produces: groups `roads` (category `road`) and `water` (category `water`), bundle `ground`. Items `{t, id, c, p: [[lat, lng], …]}`.

- [ ] **Step 1: Write the failing test** (add to `OsmParseTest`)

```php
    public function testRoadsAndWaterAreABundleOfTheirOwn(): void
    {
        $this->assertSame('ground', osmBundleOf('roads'));
        $this->assertSame('ground', osmBundleOf('water'));
        $this->assertNotContains('roads', OSM_BUNDLES['core'], 'the bulk download stays as it was');

        $line = [['lat' => 35.2, 'lon' => 24.8], ['lat' => 35.21, 'lon' => 24.81]];
        $all = osmParseAll(json_encode(['elements' => [
            ['type' => 'way', 'id' => 1, 'geometry' => $line, 'tags' => ['highway' => 'residential']],
            ['type' => 'way', 'id' => 2, 'geometry' => $line, 'tags' => ['waterway' => 'stream']],
            ['type' => 'node', 'id' => 3, 'lat' => 35.2, 'lon' => 24.8, 'tags' => ['highway' => 'trailhead']],
        ]]));
        $this->assertSame([1], array_column($all['roads'], 'id'));
        $this->assertSame([2], array_column($all['water'], 'id'));
        $this->assertSame([3], array_column($all['points'], 'id'));
    }
```

- [ ] **Step 2:** Run `C:\xampp\php\php.exe vendor/bin/phpunit --filter OsmParseTest`. Expected: FAIL, `null is identical to 'ground'`.

- [ ] **Step 3: Implement** in `includes/osm.php`

```php
const OSM_GROUPS = ['points', 'paths', 'tracks', 'cliffs', 'roads', 'water'];
```

```php
const OSM_BUNDLES = [
    'core'   => ['points', 'paths', 'cliffs'],
    'tracks' => ['tracks'],
    // What a hand-drawn sector snaps to (SAR phase 4). Asked only while drawing, never in the bulk download.
    'ground' => ['roads', 'water'],
];
```

Next to `OSM_MAX_ITEMS`:

```php
const OSM_ROAD_TYPES = ['trunk', 'primary', 'secondary', 'tertiary', 'unclassified', 'residential', 'living_street', 'service', 'pedestrian', 'footway', 'steps', 'bridleway'];
```

In `osmGroupStatements`, before the closing brace of the `switch`:

```php
        case 'roads':
            return ['way["highway"~"^(' . implode('|', OSM_ROAD_TYPES) . ')$"]' . $bb, 'out geom tags;'];
        case 'water':
            return ['way["waterway"~"^(river|stream|canal|ditch|drain)$"]' . $bb, 'out geom tags;'];
```

In `osmParseAll`, replace the two lines that define `$groupOfLine` and `$out`:

```php
    $groupOfLine = ['path' => 'paths', 'track' => 'tracks', 'cliff' => 'cliffs', 'road' => 'roads', 'water' => 'water'];
    $out = ['points' => [], 'paths' => [], 'tracks' => [], 'cliffs' => [], 'roads' => [], 'water' => []];
```

and after the line that sets `$lineCategory = 'cliff'`:

```php
        if ($lineCategory === null && $type === 'w' && isset($tags['waterway'])) $lineCategory = 'water';
        if ($lineCategory === null && $type === 'w' && in_array($highway, OSM_ROAD_TYPES, true)) $lineCategory = 'road';
```

- [ ] **Step 4:** Run `C:\xampp\php\php.exe vendor/bin/phpunit --filter Osm`. Expected: PASS (all Osm test classes).
- [ ] **Step 5:** `git add -A && git commit -m "feat: roads and water from OpenStreetMap for snapping"`

---

### Task 3: Columns, line zone and the hand-drawn sector (server)

**Files:**
- Modify: `includes/migrations.php`, `sql/schema.sql`, `config.php` (`DB_SCHEMA_VERSION` 235), `includes/functions-sector-tactic.php`, `includes/functions-warroom.php`, `mission-sector.php`, `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Produces: `sectorPointsInput(string $json, int $min): ?array`; `sectorLineZone(array $path, float $halfM = SECTOR_HASTY_HALF_M): array`; `createFreeMissionSector(array $mission, int $userId, array $input): array` with `$input = ['label','shape' => 'area'|'line','points' => json]`, returns `['ok'=>true,'id'=>int]`; `deleteSoloSearchArea(int $areaId): void`; sector payload `path: array|null`; area payload `is_solo: bool`; config key `hastySpeedKmh`; POST `action=create_free`.

- [ ] **Step 1: Write the failing tests.** In `testInput` change `['hasty', '10']` out of the rejected list (remove that pair) and add:

```php
        $this->assertSame(['ok' => true, 'tactic' => 'hasty', 'spacing_m' => null], sectorTacticInput('hasty', '10'));
```

Add before `private function user()`:

```php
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
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, color) VALUES (?, 'A', 1, '#ff0000')", [$mid]);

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
```

`createFreeMissionSector` must therefore not open its own transaction when one is already open (see step 3).

- [ ] **Step 2:** Run `C:\xampp\php\php.exe vendor/bin/phpunit --filter SectorTacticTest`. Expected: FAIL, `Call to undefined function sectorPointsInput()`.

- [ ] **Step 3: Implement.**

`includes/migrations.php`, after the version 234 entry:

```php
        [
            'version'     => 235,
            'description' => 'Search sectors drawn by hand: mission_search_sectors.path (the line of a hasty search) and mission_search_areas.is_solo (an area that only holds one hand-drawn sector).',
            'up' => function () {
                if (!dbColumnExists('mission_search_sectors', 'path')) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN path MEDIUMTEXT NULL DEFAULT NULL");
                }
                if (!dbColumnExists('mission_search_areas', 'is_solo')) {
                    dbExecute("ALTER TABLE mission_search_areas ADD COLUMN is_solo TINYINT(1) NOT NULL DEFAULT 0");
                }
            },
        ],
```

`sql/schema.sql`, after the lane columns line:

```sql
ALTER TABLE `mission_search_sectors`  ADD COLUMN `path` MEDIUMTEXT NULL DEFAULT NULL;
ALTER TABLE `mission_search_areas`    ADD COLUMN `is_solo` TINYINT(1) NOT NULL DEFAULT 0;
```

`config.php`: `define('DB_SCHEMA_VERSION', 235);`

`includes/functions-sector-tactic.php`:

```php
const SECTOR_TACTICS = ['sweep', 'village', 'hasty'];
const SECTOR_HASTY_HALF_M = 25;
const SECTOR_DRAW_MAX_POINTS = 200;
```

(the first line replaces the existing constant), then:

```php
/** A shape posted as JSON [[lat, lng], ...], or null when it is not one. */
function sectorPointsInput(string $json, int $min): ?array {
    $raw = json_decode($json, true);
    if (!is_array($raw) || count($raw) < $min || count($raw) > SECTOR_DRAW_MAX_POINTS) {
        return null;
    }
    $points = [];
    foreach ($raw as $p) {
        if (!is_array($p) || !isset($p[0], $p[1]) || !is_numeric($p[0]) || !is_numeric($p[1])) {
            return null;
        }
        [$lat, $lng] = [(float) $p[0], (float) $p[1]];
        if (abs($lat) > 90 || abs($lng) > 180 || ($lat === 0.0 && $lng === 0.0)) {
            return null;
        }
        $points[] = [$lat, $lng];
    }
    return $points;
}

/** The ground within $halfM of a line, as one polygon: up the left side, back down the right. */
function sectorLineZone(array $path, float $halfM = SECTOR_HASTY_HALF_M): array {
    $ky = 111320.0;
    $kx = $ky * cos(deg2rad($path[0][0]));
    $xy = [];
    foreach ($path as [$lat, $lng]) {
        $p = [($lng - $path[0][1]) * $kx, ($lat - $path[0][0]) * $ky];
        if (!$xy || $p !== end($xy)) {
            $xy[] = $p;
        }
    }
    if (count($xy) < 2) {
        return [];
    }
    $normals = [];
    for ($i = 1; $i < count($xy); $i++) {
        [$dx, $dy] = [$xy[$i][0] - $xy[$i - 1][0], $xy[$i][1] - $xy[$i - 1][1]];
        $len = hypot($dx, $dy);
        $normals[] = [-$dy / $len, $dx / $len];
    }
    $left = [];
    $right = [];
    foreach ($xy as $i => [$x, $y]) {
        $a = $normals[max(0, $i - 1)];
        $b = $normals[min($i, count($normals) - 1)];
        [$mx, $my] = [$a[0] + $b[0], $a[1] + $b[1]];
        $len = hypot($mx, $my);
        [$mx, $my] = $len > 1e-6 ? [$mx / $len, $my / $len] : $b;
        // Longer at a corner so the sides stay 25 m away, but never more than twice.
        $s = $halfM / max(0.5, $mx * $b[0] + $my * $b[1]);
        $at = fn(float $px, float $py): array => [round($path[0][0] + $py / $ky, 7), round($path[0][1] + $px / $kx, 7)];
        $left[] = $at($x + $mx * $s, $y + $my * $s);
        $right[] = $at($x - $mx * $s, $y - $my * $s);
    }
    return array_merge($left, array_reverse($right));
}
```

In `sectorTacticInstruction`, before `return null;`:

```php
    if ($tactic === 'hasty') {
        return t('sector.tactic.hasty_instruction', [], $lang);
    }
```

In `sectorSearchConfig`, after `sweepSpeedKmh`:

```php
        'hastySpeedKmh' => max(0.5, min(8.0, (float) getSetting('war_room_hasty_speed_kmh', '3') ?: 3.0)),
```

`includes/functions-warroom.php`, after `createMissionSector()`:

```php
/**
 * A sector or a hasty-search line drawn straight on the map (SAR phase 4). It gets an area of its own,
 * hidden everywhere (is_solo), so that everything that expects a sector to lie in an area still holds.
 * No team yet: the assign window gives it one.
 */
function createFreeMissionSector(array $mission, int $userId, array $input): array {
    $missionId = (int) $mission['id'];
    $label = mb_substr(trim((string) ($input['label'] ?? '')), 0, 255);
    if ($label === '') {
        return ['ok' => false, 'error' => t('sector.invalid_label')];
    }
    $isLine = ($input['shape'] ?? '') === 'line';
    $points = sectorPointsInput((string) ($input['points'] ?? ''), $isLine ? 2 : 3);
    $geo = $points === null ? [] : ($isLine ? sectorLineZone($points) : $points);
    if (count($geo) < 3) {
        return ['ok' => false, 'error' => t($isLine ? 'sector.draw.need_two' : 'dispatch.polygon_needs_3_points')];
    }

    $own = !db()->inTransaction();
    if ($own) db()->beginTransaction();
    try {
        $areaId = dbInsert(
            "INSERT INTO mission_search_areas (mission_id, label, geo, is_solo, created_by, created_at) VALUES (?, ?, ?, 1, ?, NOW())",
            [$missionId, $label, json_encode($geo), $userId]
        );
        $sectorId = (int) dbInsert(
            "INSERT INTO mission_search_sectors (mission_id, area_id, label, geo, tactic, path, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, 'not_started', ?, NOW())",
            [$missionId, $areaId, $label, json_encode($geo), $isLine ? 'hasty' : null, $isLine ? json_encode($points) : null, $userId]
        );
        logAudit('create_mission_sector', 'mission_search_sectors', $sectorId, null, ['mission_id' => $missionId, 'drawn' => $isLine ? 'line' : 'area']);
        if ($own) db()->commit();
    } catch (Throwable $e) {
        if ($own) db()->rollBack();
        throw $e;
    }
    return ['ok' => true, 'id' => $sectorId];
}

/** A hidden area lives only as long as its sector. */
function deleteSoloSearchArea(int $areaId): void {
    dbExecute(
        "DELETE FROM mission_search_areas WHERE id = ? AND is_solo = 1
         AND NOT EXISTS (SELECT 1 FROM mission_search_sectors WHERE area_id = ?)",
        [$areaId, $areaId]
    );
}
```

In `assignMissionSector`: add `path` to the first SELECT, and after the team check:

```php
    // A drawn line is searched as a line; a piece of ground is not.
    if ($newTeamId && $tactic !== null && $tactic['tactic'] !== null && ($tactic['tactic'] === 'hasty') !== ($sector['path'] !== null)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
```

In `loadMissionSectorsForUser`: add `s.path` to the SELECT and to the returned row:

```php
            'path'                   => $row['path'] !== null ? json_decode($row['path'], true) : null,
```

In `loadMissionSearchAreasForUser`: add `a.is_solo` to the SELECT and `'is_solo' => (bool) $row['is_solo'],` to the returned row.

So that hidden areas do not show up as areas elsewhere, add `AND is_solo = 0` (with the `a.` prefix where the query uses it) to the area queries in: `includes/functions-warroom.php` (timeline, "δημιούργησε την περιοχή έρευνας"), `mission-history.php` (`$areaCreatedRows`), `mission-archive.php` (areas list), `exports/export-mission-geo.php` (`$areaRows`), `includes/functions-scenario.php` (`$areaLabels`).

`mission-sector.php`, next to the `create` action:

```php
if ($action === 'create_free') {
    $result = createFreeMissionSector($mission, (int) $userId, [
        'label'  => post('label'),
        'shape'  => post('shape'),
        'points' => post('points'),
    ]);
    if (!$result['ok']) {
        echo json_encode($result);
        exit;
    }
    echo json_encode($result + loadSectorPollPayload($missionId, $userId, $canManageWarRoom, $isApprovedParticipant));
    exit;
}
```

Put it right after the `create` block, which is below the command-only guard (`if (!$canManageWarRoom)`, about line 256). In the `delete` action, select `id, area_id` and after the DELETE add `deleteSoloSearchArea((int) $row['area_id']);`.

`includes/lang/war-room.php`, after `sector.tactic.village_instruction` (Greek / English):

```php
        'sector.tactic.hasty' => 'Γρήγορη',
        'sector.tactic.hasty_instruction' => 'Περπατήστε τη διαδρομή από την αρχή ως το τέλος της. Κοιτάξτε και τις δύο πλευρές. Φωνάξτε το όνομα, σταματήστε, ακούστε.',
        'sector.draw.need_two' => 'Η διαδρομή θέλει τουλάχιστον 2 σημεία.',
```

```php
        'sector.tactic.hasty' => 'Hasty',
        'sector.tactic.hasty_instruction' => 'Walk the route from start to end. Look both sides. Call the name, stop, listen.',
        'sector.draw.need_two' => 'A route needs at least 2 points.',
```

- [ ] **Step 4:** Run the full PHPUnit suite. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: hand-drawn sectors and hasty-search lines on the server"`

---

### Task 4: Drawing on the live map

**Files:**
- Create: `assets/js/war-room-sector-draw.js`
- Modify: `war-room.php` (script tags, sectors card, context menu, contextmenu guard, CSS), `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Consumes: `sectorSnap`, `sectorPathLength` (Task 1); `create_free` (Task 3); page globals `map`, `sectors`, `csrfToken`, `WR_MISSION_ID`, `osmRequest(body)`, `openSectorAssignModal(id)`, `sectorRefreshAfter`, `formatAreaSquareMeters`, `polygonAreaSquareMeters`, `formatDistanceMeters`, `measureDisarm`, `setActiveTool`, `activeTool`, `t`, `escapeHtml`.
- Produces: `sectorDrawStart(shape: 'area'|'line', firstPoint?: {lat,lng})`, `sectorDrawStop()`, global `sectorDraw` (null when not drawing).

- [ ] **Step 1: Write the failing test**

```php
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
```

- [ ] **Step 2:** Run `--filter SectorTacticTest`. Expected: FAIL.

- [ ] **Step 3: Create `assets/js/war-room-sector-draw.js`**

```js
/*
 * «Σχεδίασε τομέα» and «Γρήγορη έρευνα»: drawing straight on the live map (SAR phase 4).
 * Each tap within 20 px of a road, path, stream or neighbouring corner lands on it.
 */
let sectorDraw = null;

const SECTOR_SNAP_PX = 20;
const SECTOR_SNAP_MIN_ZOOM = 14;
const SECTOR_SNAP_KINDS = ['path', 'track', 'road', 'water'];

function sectorDrawStart(shape, firstPoint) {
    if (!map) return;
    sectorDrawStop();
    measureDisarm();
    if (activeTool) setActiveTool(activeTool);
    map.closePopup();
    const st = sectorDraw = {shape, points: [], lines: new Map(), snap: 'loading', layer: L.layerGroup().addTo(map), saving: false};

    const Bar = L.Control.extend({
        options: {position: 'bottomleft'},
        onAdd: function () {
            const div = L.DomUtil.create('div', 'leaflet-control wr-draw-bar');
            L.DomEvent.disableClickPropagation(div);
            L.DomEvent.disableScrollPropagation(div);
            const count = (sectors || []).filter(s => !!s.path === (shape === 'line')).length + 1;
            const name = t(shape === 'line' ? 'sector.draw.default_line' : 'sector.draw.default_area', {n: count});
            div.innerHTML = `<div class="small fw-semibold mb-1">${escapeHtml(t(shape === 'line' ? 'sector.draw.hint_line' : 'sector.draw.hint_area'))}</div>
                <div class="small text-muted mb-1" data-draw="status"></div>
                <input type="text" class="form-control form-control-sm mb-1" maxlength="255" data-draw="name" value="${escapeHtml(name)}">
                <div class="d-flex gap-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-draw="undo">${escapeHtml(t('sector.draw.undo'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-draw="cancel">${escapeHtml(t('sector.draw.cancel'))}</button>
                    <button type="button" class="btn btn-sm btn-success flex-grow-1" data-draw="save" disabled>${escapeHtml(t('sector.draw.save'))}</button>
                </div>`;
            div.addEventListener('click', ev => {
                const act = ev.target.closest('button')?.dataset.draw;
                if (act === 'cancel') sectorDrawStop();
                else if (act === 'undo') { st.points.pop(); sectorDrawRender(); }
                else if (act === 'save') sectorDrawSave();
            });
            return div;
        },
    });
    st.bar = new Bar().addTo(map);
    map.getContainer().classList.add('wr-sector-drawing');
    map.doubleClickZoom.disable();
    map.on('click', sectorDrawClick);
    map.on('moveend', sectorDrawLoadSnap);
    map.on('popupopen', sectorDrawNoPopup);
    if (firstPoint) sectorDrawAdd(firstPoint.lat, firstPoint.lng);
    sectorDrawRender();
    sectorDrawLoadSnap();
}

function sectorDrawStop() {
    const st = sectorDraw;
    if (!st) return;
    sectorDraw = null;
    map.off('click', sectorDrawClick);
    map.off('moveend', sectorDrawLoadSnap);
    map.off('popupopen', sectorDrawNoPopup);
    map.removeControl(st.bar);
    map.removeLayer(st.layer);
    map.getContainer().classList.remove('wr-sector-drawing');
    map.doubleClickZoom.enable();
}

function sectorDrawNoPopup(e) { map.closePopup(e.popup); }

function sectorDrawClick(e) {
    const st = sectorDraw;
    if (!st || st.saving) return;
    // Tapping the first corner again closes the shape.
    if (st.shape === 'area' && st.points.length >= 3
        && map.latLngToContainerPoint(st.points[0]).distanceTo(map.latLngToContainerPoint(e.latlng)) < 16) {
        sectorDrawSave();
        return;
    }
    sectorDrawAdd(e.latlng.lat, e.latlng.lng);
    sectorDrawRender();
}

function sectorDrawTargets() {
    const points = [];
    (sectors || []).forEach(s => (s.path || s.geo || []).forEach(p => points.push(p)));
    return {points, lines: [...sectorDraw.lines.values()]};
}

function sectorDrawAdd(lat, lng) {
    const reach = map.distance(map.containerPointToLatLng([0, 0]), map.containerPointToLatLng([SECTOR_SNAP_PX, 0]));
    const p = sectorSnap(lat, lng, sectorDrawTargets(), reach);
    sectorDraw.points.push([p.lat, p.lng]);
}

function sectorDrawRender() {
    const st = sectorDraw;
    if (!st) return;
    st.layer.clearLayers();
    const style = {color: '#0dcaf0', weight: 4, interactive: false};
    if (st.shape === 'area' && st.points.length >= 3) L.polygon(st.points, {...style, fillOpacity: 0.2}).addTo(st.layer);
    else if (st.points.length >= 2) L.polyline(st.points, style).addTo(st.layer);
    st.points.forEach((p, i) => L.circleMarker(p, {radius: i ? 5 : 8, color: '#fff', weight: 2, fillColor: '#0dcaf0', fillOpacity: 1, interactive: false}).addTo(st.layer));
    const bar = st.bar.getContainer();
    bar.querySelector('[data-draw="save"]').disabled = st.saving || st.points.length < (st.shape === 'line' ? 2 : 3);
    const size = st.shape === 'line'
        ? (st.points.length >= 2 ? formatDistanceMeters(sectorPathLength(st.points)) : '')
        : (st.points.length >= 3 ? formatAreaSquareMeters(polygonAreaSquareMeters(st.points)) : '');
    bar.querySelector('[data-draw="status"]').textContent = [t('sector.draw.snap_' + st.snap), size].filter(Boolean).join(' · ');
}

// Roads, paths and water of the ground on screen. The server asks Overpass for one piece at a time,
// so it is asked again while some are still pending. No answer = drawing goes on without snapping.
async function sectorDrawLoadSnap() {
    const st = sectorDraw;
    if (!st) return;
    if (map.getZoom() < SECTOR_SNAP_MIN_ZOOM) { st.snap = 'zoom'; sectorDrawRender(); return; }
    const ticket = st.ticket = (st.ticket || 0) + 1;
    const b = map.getBounds();
    const body = {south: b.getSouth(), north: b.getNorth(), west: b.getWest(), east: b.getEast(), groups: 'paths,tracks,roads,water'};
    st.snap = 'loading';
    sectorDrawRender();
    let data = null;
    for (let attempt = 0; attempt < 6; attempt++) {
        try { data = await osmRequest(body); } catch (e) { data = null; }
        if (sectorDraw !== st || st.ticket !== ticket) return;
        if (!data || !data.ok) break;
        (data.items || []).forEach(it => { if (it.p && SECTOR_SNAP_KINDS.includes(it.c)) st.lines.set(it.t + it.id, it.p); });
        if (!(data.pending || []).length) break;
        await new Promise(r => setTimeout(r, 1500));
        if (sectorDraw !== st || st.ticket !== ticket) return;
    }
    st.snap = st.lines.size ? 'on' : 'off';
    sectorDrawRender();
}

function sectorDrawSave() {
    const st = sectorDraw;
    if (!st || st.saving || st.points.length < (st.shape === 'line' ? 2 : 3)) return;
    const input = st.bar.getContainer().querySelector('[data-draw="name"]');
    const label = input.value.trim();
    if (!label) { alert(t('sector.invalid_label')); return; }
    st.saving = true;
    sectorDrawRender();
    const data = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action: 'create_free', label, shape: st.shape, points: JSON.stringify(st.points)});
    const failed = message => { st.saving = false; sectorDrawRender(); alert(message || t('common.send_failed')); };
    fetch('mission-sector.php', {method: 'POST', body: data}).then(r => r.json()).then(result => {
        if (!result.ok) { failed(result.error); return; }
        sectorDrawStop();
        sectorRefreshAfter(result.sectors, result.areas);
        openSectorAssignModal(result.id);
    }).catch(() => failed());
}

document.addEventListener('keydown', e => {
    if (e.key === 'Escape' && sectorDraw && !document.querySelector('.modal.show')) sectorDrawStop();
});
document.getElementById('sectorDrawAreaBtn')?.addEventListener('click', () => sectorDrawFromCard('area'));
document.getElementById('sectorDrawLineBtn')?.addEventListener('click', () => sectorDrawFromCard('line'));

function sectorDrawFromCard(shape) {
    document.getElementById('mapCard')?.scrollIntoView({behavior: 'smooth', block: 'start'});
    sectorDrawStart(shape);
}
```

`war-room.php`:

1. Script tags: `sector-draw.js` right after `sector-lanes.js`, and `war-room-sector-draw.js` right after `war-room-sector-screen.js`, both in the same `?v=<?= APP_VERSION ?>.<?= (int) @filemtime(...) ?>` form.
2. In the sectors card, above the «Νέα περιοχή» button:

```php
                <button type="button" class="btn btn-success w-100 fw-semibold mb-2" id="sectorDrawAreaBtn">
                    <i class="bi bi-pencil-square me-1"></i><?= t('sector.draw.area_btn') ?>
                </button>
                <button type="button" class="btn btn-outline-success w-100 fw-semibold mb-2" id="sectorDrawLineBtn">
                    <i class="bi bi-signpost-split me-1"></i><?= t('sector.draw.line_btn') ?>
                </button>
```

3. In `openMapContextMenu`, after the `cmd-post` line: `item('cmd-sector', 'bi-pencil-square', t('sector.draw.area_btn')),` and in the action chain: `else if (action === 'cmd-sector') sectorDrawStart('area', point);`
4. First condition of `map.on('contextmenu', …)`: add `|| (typeof sectorDraw !== 'undefined' && sectorDraw)`.
5. CSS, before the `.wr-sector` rules:

```css
    /* Drawing a sector: taps go to the map, not to what is drawn on it. */
    .wr-sector-drawing { cursor: crosshair; }
    .wr-sector-drawing .leaflet-interactive { pointer-events: none !important; }
    .wr-draw-bar { background: #fff; padding: 8px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0, 0, 0, .3); width: 280px; }
```

Strings (Greek / English), after `sector.draw.need_two`:

```php
        'sector.draw.area_btn' => 'Σχεδίασε τομέα',
        'sector.draw.line_btn' => 'Γρήγορη έρευνα (διαδρομή)',
        'sector.draw.hint_area' => 'Πατήστε τις γωνίες του τομέα. Ξαναπατήστε την πρώτη για να κλείσει.',
        'sector.draw.hint_line' => 'Πατήστε από την αρχή της διαδρομής ως το τέλος.',
        'sector.draw.default_area' => 'Τομέας {n}',
        'sector.draw.default_line' => 'Διαδρομή {n}',
        'sector.draw.undo' => 'Αναίρεση',
        'sector.draw.cancel' => 'Ακύρωση',
        'sector.draw.save' => 'Αποθήκευση',
        'sector.draw.snap_loading' => 'Φορτώνω δρόμους και ρέματα…',
        'sector.draw.snap_on' => 'Κούμπωμα ενεργό',
        'sector.draw.snap_off' => 'Χωρίς κούμπωμα',
        'sector.draw.snap_zoom' => 'Κάντε ζουμ για κούμπωμα',
```

```php
        'sector.draw.area_btn' => 'Draw a sector',
        'sector.draw.line_btn' => 'Hasty search (route)',
        'sector.draw.hint_area' => 'Tap the corners of the sector. Tap the first again to close it.',
        'sector.draw.hint_line' => 'Tap from the start of the route to its end.',
        'sector.draw.default_area' => 'Sector {n}',
        'sector.draw.default_line' => 'Route {n}',
        'sector.draw.undo' => 'Undo',
        'sector.draw.cancel' => 'Cancel',
        'sector.draw.save' => 'Save',
        'sector.draw.snap_loading' => 'Loading roads and streams…',
        'sector.draw.snap_on' => 'Snapping on',
        'sector.draw.snap_off' => 'No snapping',
        'sector.draw.snap_zoom' => 'Zoom in to snap',
```

- [ ] **Step 4:** Run `C:\xampp\php\php.exe -l war-room.php`, `node --check assets/js/war-room-sector-draw.js`, both test suites. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: draw sectors and hasty routes on the live map"`

---

### Task 5: The line on the map, hidden areas, assign window, settings

**Files:**
- Modify: `war-room.php`, `assets/js/war-room-console.js`, `settings.php`, `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Consumes: `item.path`, `area.is_solo`, `SECTOR_SEARCH.hastySpeedKmh`, `sectorPathLength`.

- [ ] **Step 1: Write the failing test**

```php
    public function testAHastyRouteShowsAsALineAndHiddenAreasStayHidden(): void
    {
        $page = \WarRoomSource::full();
        foreach (['id="sectorAssignTacticRow"', 'SECTOR_SEARCH.hastySpeedKmh', '.filter(a => !a.is_solo)', 'L.polyline(item.path'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $this->assertStringContainsString('war_room_hasty_speed_kmh', file_get_contents(__DIR__ . '/../settings.php'));
    }
```

- [ ] **Step 2:** Run `--filter SectorTacticTest`. Expected: FAIL.

- [ ] **Step 3: Implement.**

Hidden areas in `war-room.php`:
- `renderAreaLayer`: `items.forEach(item => {` → `items.filter(a => !a.is_solo).forEach(item => {`
- `renderSearchAreasReference`: `areas.forEach` → `areas.filter(a => !a.is_solo).forEach`
- `renderSectorsList`: keep the body of the `areas.map` callback as it is and change only the start of the statement, from `list.innerHTML = areas.map(area => {` to:

```js
    // A sector drawn by hand stands on its own: its area is only bookkeeping and gets no header.
    const soloRows = items.filter(s => areas.some(a => a.id === s.area_id && a.is_solo)).map(sectorListRowHtml).join('');
    list.innerHTML = soloRows + areas.filter(a => !a.is_solo).map(area => {
```

- `renderMySectors`: `areaTag` uses `area && !area.is_solo`.
- `mapSectorsAt` and the `markMapPickable` title of a sector, and `opModelFromSector`'s `text`: add `&& !area.is_solo` (`!pickArea.is_solo`) to the condition that appends the area name.
- `saveFieldSnapshot`: the `areas:` line gets `.filter(a => !a.is_solo)` before `.filter(a => myAreaIds…)`.
- `sectorDelete`: after filtering `sectors`, add `areas = areas.filter(a => !a.is_solo || sectors.some(s => s.area_id === a.id));`
- The «clear all» confirm count: `areas: areas.filter(a => !a.is_solo).length`.

`assets/js/war-room-console.js`: `const allAreas = page.areas();` → `const allAreas = page.areas().filter(a => !a.is_solo);`

The line, in `renderSectorLayer`, between the closing brace of `if (String(item.id) !== String(openSectorId)) {…}` and `item.buildings.forEach`:

```js
        // A hasty route: the line on top of its 25 m zone, with a dot where it starts.
        if (item.path) {
            const lineColor = SECTOR_STATUS_HEX[item.status] || '#6c757d';
            L.polyline(item.path, {pane: 'sectorPane', color: lineColor, weight: 4, interactive: false}).addTo(sectorLayer);
            L.circleMarker(item.path[0], {pane: 'sectorPane', radius: 6, color: '#fff', weight: 2, fillColor: lineColor, fillOpacity: 1, interactive: false}).addTo(sectorLayer);
        }
```

Split button (both in `sectorListRowHtml` and in the popup): condition gets `&& !item.path`.

Assign window:
- Markup: give the tactic `btn-group` `id="sectorAssignTacticRow"`.
- `openSectorAssignModal`: the size line becomes

```js
    document.getElementById('sectorAssignSize').textContent = item.path
        ? t('sector.assign.route_length', {d: formatDistanceMeters(sectorPathLength(item.path))})
        : t('sector.area_size', {size: formatAreaSquareMeters(polygonAreaSquareMeters(item.geo))});
```

- `sectorAssignRefresh`: after `const item …; if (!item) return;`:

```js
    const route = !!item.path;
    const teamId = document.getElementById('sectorAssignTeam').value;
    const sweep = !route && document.getElementById('sectorTacticSweep').checked;
    document.getElementById('sectorAssignTacticRow').classList.toggle('d-none', route);
```

(replacing the existing `teamId` and `sweep` lines). The estimate becomes:

```js
    const minutes = route ? Math.round(sectorPathLength(item.path) / (SECTOR_SEARCH.hastySpeedKmh * 1000) * 60)
        : sweep ? sectorSweepMinutes(area, people, Number(document.getElementById('sectorAssignSpacing').value), SECTOR_SEARCH.sweepSpeedKmh) : null;
    const duration = minutes === null ? '' : t('sector.assign.duration', {h: Math.floor(minutes / 60), m: minutes % 60});
    document.getElementById('sectorAssignEstimate').textContent = route ? t('sector.assign.estimate_route', {time: duration})
        : !sweep ? '' : minutes === null ? t('sector.assign.no_members') : t('sector.assign.estimate', {time: duration, n: people});
```

and the warning is hidden for a route: `warn.classList.toggle('d-none', route || area <= SECTOR_SEARCH.warnM2);`
- Send handler: `data.append('tactic', …)` becomes

```js
        const route = !!sectors.find(s => String(s.id) === String(sectorAssignId))?.path;
        const sweep = !route && document.getElementById('sectorTacticSweep').checked;
        data.append('travel_mode', document.querySelector('#sectorAssignTravel select').value);
        data.append('tactic', route ? 'hasty' : sweep ? 'sweep' : 'village');
```

Strings: `'sector.assign.route_length' => 'Μήκος διαδρομής: {d}'`, `'sector.assign.estimate_route' => 'Εκτίμηση: {time}'` / `'Route length: {d}'`, `'Estimate: {time}'`.

`settings.php`, next to every `war_room_sweep_speed_kmh`: default `'war_room_hasty_speed_kmh' => '3',`; add the key to the saved-fields list; validation

```php
                    if ($field === 'war_room_hasty_speed_kmh') {
                        $value = (string) max(0.5, min(8.0, (float) str_replace(',', '.', (string) $value) ?: 3.0));
                    }
```

and the field:

```php
                    <div class="mb-3">
                        <label class="form-label">Ταχύτητα γρήγορης έρευνας (χλμ/ώρα)</label>
                        <input type="number" class="form-control" style="max-width:160px;" name="war_room_hasty_speed_kmh"
                               value="<?= h($settings['war_room_hasty_speed_kmh'] ?? '3') ?>" min="0.5" max="8" step="0.1">
                        <small class="text-muted">Για την εκτίμηση χρόνου διαδρομής. Προεπιλογή 3.</small>
                    </div>
```

- [ ] **Step 4:** `php -l` on the two PHP files, both test suites. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: hasty routes on the map and in the assign window"`

---

### Task 6: The route on the team's phone

**Files:**
- Modify: `assets/js/war-room-sector-screen.js`, `war-room.php` (`opModelFromSector`), `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Consumes: `item.path`, `sectorPathProgress` (Task 1).

- [ ] **Step 1: Write the failing test**

```php
    public function testTheTeamFollowsTheRoute(): void
    {
        $js = file_get_contents(__DIR__ . '/../assets/js/war-room-sector-screen.js');
        $this->assertStringContainsString('sectorPathProgress(item.path', $js);
        $this->assertStringContainsString('L.polyline(item.path', $js);
        $this->assertStringContainsString('lat: sector.path[0][0]', \WarRoomSource::full());
    }
```

- [ ] **Step 2:** Run `--filter SectorTacticTest`. Expected: FAIL.

- [ ] **Step 3: Implement.** In `sectorScreenDraw`, replace the `let now; … ` chain with:

```js
    let now;
    const along = item.path && fix ? sectorPathProgress(item.path, fix.latitude, fix.longitude) : null;
    if (!fix) {
        now = t('sector.screen.no_fix');
    } else if (along) {
        // The same 25 m each side the zone is made of.
        now = along.distanceM > 25
            ? t('sector.screen.off_route', {d: formatDistanceMeters(along.distanceM)})
            : t('sector.screen.on_route', {d: formatDistanceMeters(along.remainingM)});
    } else if (!inside) {
        const nav = polygonNavPoint(item.geo);
        now = t('sector.screen.outside', {d: formatDistanceMeters(L.latLng(fix.latitude, fix.longitude).distanceTo([nav.lat, nav.lng]))});
    } else if (near) {
        now = t('sector.screen.lane', {n: near.lane.n, total: result.count, dir: t('sector.dir.' + sectorDirKey(near.lane.bearing)), d: formatDistanceMeters(near.distanceM)});
    } else {
        now = t('sector.screen.inside');
    }
```

and after the lanes are drawn inside `if (sig !== st.sig) {…}`:

```js
        if (item.path) {
            L.polyline(item.path, {color: '#0dcaf0', weight: 6, interactive: false}).addTo(st.lines);
            L.circleMarker(item.path[0], {radius: 9, color: '#fff', weight: 3, fillColor: '#198754', fillOpacity: 1, interactive: false}).addTo(st.lines);
        }
```

add `item.path` to the `sig` array.

`opModelFromSector`: `const nav = opPolygonNav(sector.geo);` becomes

```js
    // A route is walked from its start, so that is where the team is sent.
    const nav = sector.path ? {lat: sector.path[0][0], lng: sector.path[0][1]} : opPolygonNav(sector.geo);
```

The navigation button of the sector popup (`polygonNavigationBtnHtml(item.geo, …)`) gets `item.path ? navigationPairHtml(item.path[0][0], item.path[0][1], 'block') : polygonNavigationBtnHtml(item.geo, {block: true})`.

Strings: `'sector.screen.on_route' => 'Στη διαδρομή · μένουν {d}'`, `'sector.screen.off_route' => 'Εκτός διαδρομής, {d} από αυτήν.'` / `'On the route · {d} to go'`, `'Off the route, {d} from it.'`.

- [ ] **Step 4:** `node --check`, both test suites. Expected: PASS.
- [ ] **Step 5:** `git add -A && git commit -m "feat: hasty route on the team screen"`

---

### Task 7: Browser check and release notes

- [ ] **Step 1:** Copy the files changed since v3.548.0 (not `tests/`, not `docs/`) to `C:\Users\user\Desktop\volunteerops`.
- [ ] **Step 2:** On http://localhost/volunteer-ops/ with a temporary admin, two temporary members enrolled in `mission_action_room_participants`, a mission, a team of two:
  1. «Σχεδίασε τομέα», zoom ≥14: the bar reports snapping; a tap near a road lands on it; a tap on an existing sector does not open its popup.
  2. Undo, Cancel and Escape work; after Cancel the map behaves as before.
  3. Save opens the assign window; assigning a sweep works; no area header and no red area outline appear.
  4. «Γρήγορη έρευνα» along a path: the line and its zone show; the window shows length and estimate, no tactic buttons.
  5. Phone, 375 px: the order popup offers navigation to the start; the sector screen shows the line, «Στη διαδρομή» and «Εκτός διαδρομής» (set `sectorScreenState.fix` by hand); the finish form has no spacing question.
  6. Right-click → «Σχεδίασε τομέα» starts with that point.
  7. Delete a drawn sector: nothing is left on the map or in the list, and no area row in the database.
  8. With `osm_layer_enabled` off, drawing still saves.
  9. Console: no new errors.
- [ ] **Step 3:** Delete the temporary data and users.
- [ ] **Step 4:** Version 3.549.0 in `config.php` and `sw.js`, and in `CHANGELOG.md` (drop "(Latest)" from the previous entry):

```markdown
### v3.549.0 - 2026-12-22 (Latest)
- Feature: «Σχεδίασε τομέα» draws a sector straight on the live map. Points snap to roads, paths, streams and neighbouring sectors.
- Feature: hasty search. Draw a route along a path or stream, give it to a team; they see the line, where it starts and how much is left.
- New setting: hasty search speed (3 km/h).
- Database: migration 235 adds two columns; it runs on the first page load.
```

- [ ] **Step 5:** Full tests, `git add -A && git commit -m "v3.549.0: hand-drawn sectors and hasty search"`.
