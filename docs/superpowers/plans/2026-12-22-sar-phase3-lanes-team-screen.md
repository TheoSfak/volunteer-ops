# SAR Phase 3: Lanes and Team Screen Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A sweeping team sees its sector cut into lanes on a full-screen map with its own position, finishes with a three-question form, and the coordinator sets the lane direction and sees GPS coverage in the sector list.

**Architecture:** Two new columns on `mission_search_sectors` (`lane_width_m`, `lane_bearing`), fixed at assignment time. Lanes are computed in the browser by a pure file, `assets/js/sector-lanes.js`, used by the assign window preview and by the team screen (`assets/js/war-room-sector-screen.js`). No lane is stored.

**Tech Stack:** PHP 8.2, MySQL, Leaflet 1.9.4, Bootstrap 5, PHPUnit, `node --test`.

## Global Constraints

- Spec: `docs/superpowers/specs/2026-12-22-sar-sectors-design.md`, section "Φάση 3".
- Lane width = people in the team × spacing. Stored at assignment; a change of members does not move lanes. No team, no lanes. Another team recalculates.
- Lanes are parallel, cut at the sector's edge, walked back and forth. Default direction follows the long side; the coordinator can turn it. A concave sector may give a lane two pieces.
- No numbered points on the team screen. No current lane number in the coordinator's table.
- Every user-visible string goes in `includes/lang/war-room.php`, Greek and English.
- PHP: `C:\xampp\php\php.exe`. Tests: `C:\xampp\php\php.exe vendor/bin/phpunit` and `node --test tests/js/*.test.js`. Baseline: 2655 PHP, 728 JS, all passing.
- Version 3.548.0 (or the next free one). No push or deploy without Theodore's go-ahead. No AI attribution in commits.

## Choices this plan makes where the spec is silent

Flag these to Theodore before or while implementing:

1. A village sector gets the team screen too, without lanes and without the "kept the spacing" question.
2. Turning the lanes is a changed order: the team confirms again and is notified.
3. A sector swept before this version has no lanes until it is assigned again.
4. Over 200 lanes, none are drawn and the window says so.
5. The finish form appears only for sectors that have a tactic; others finish as today.
6. The coordinator's coverage figure refreshes every 2 minutes.

## File Structure

| File | Responsibility |
|---|---|
| `assets/js/sector-lanes.js` (new) | Pure: lanes, nearest lane, compass word, preview SVG, finish note |
| `assets/js/war-room-sector-screen.js` (new) | The team's full-screen view and finish form |
| `includes/functions-sector-tactic.php` | Lane width and bearing rules |
| `includes/functions-warroom.php` | Store them on assignment, return them |
| `war-room.php` | Markup, CSS, assign window, list row |

---

### Task 1: Lane geometry

**Files:**
- Create: `assets/js/sector-lanes.js`
- Test: `tests/js/sector-lanes.test.js`

**Interfaces:**
- Consumes: `metersPerDegreeLat(lat)`, `metersPerDegreeLng(lat)` from `war-room-utils.js`.
- Produces:
  - `sectorLanes(geo, widthM, bearingDeg|null)` → `null` or `{bearing, count, tooMany, lanes: [{n, bearing, segments: [[[lat,lng],[lat,lng]], ...]}]}`
  - `sectorNearestLane(result, lat, lng)` → `{lane, distanceM}` or `null`
  - `sectorDirKey(bearingDeg)` → `'n'|'ne'|'e'|'se'|'s'|'sw'|'w'|'nw'`
  - `sectorLanesSvg(geo, result, size)` → SVG string
  - `sectorFinishNote({found, kept, missed}, tr)` → string, at most 500 characters

- [ ] **Step 1: Write the failing test** — `tests/js/sector-lanes.test.js`

```js
'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const {metersPerDegreeLat, metersPerDegreeLng} = require('../../assets/js/war-room-utils.js');
const {sectorLanes, sectorNearestLane, sectorDirKey, sectorLanesSvg, sectorFinishNote} = require('../../assets/js/sector-lanes.js');

// A polygon given in metres east/north of a point on Crete.
const at = (x, y) => [35 + y / metersPerDegreeLat(35), 25 + x / metersPerDegreeLng(35)];
const poly = pts => pts.map(([x, y]) => at(x, y));
const len = ([a, b]) => Math.hypot((b[1] - a[1]) * metersPerDegreeLng(35), (b[0] - a[0]) * metersPerDegreeLat(35));
const total = r => r.lanes.reduce((s, l) => s + l.segments.reduce((t, g) => t + len(g), 0), 0);
const tall = poly([[0, 0], [200, 0], [200, 600], [0, 600]]);

test('lanes follow the long side and go back and forth', () => {
    const r = sectorLanes(tall, 50, null);
    assert.equal(r.bearing, 0);
    assert.equal(r.lanes.length, 4);
    assert.deepEqual(r.lanes.map(l => l.bearing), [0, 180, 0, 180]);
    assert.ok(r.lanes[0].segments[0][0][0] < r.lanes[0].segments[0][1][0], 'first lane walks north');
    assert.ok(r.lanes[1].segments[0][0][0] > r.lanes[1].segments[0][1][0], 'second walks south');
    assert.ok(Math.abs(total(r) - 2400) < 10);
});

test('the coordinator can turn them', () => {
    const r = sectorLanes(tall, 50, 90);
    assert.equal(r.lanes.length, 12);
    assert.ok(Math.abs(len(r.lanes[0].segments[0]) - 200) < 2);
});

test('a concave sector gives a lane two pieces', () => {
    const u = poly([[0, 0], [300, 0], [300, 300], [200, 300], [200, 100], [100, 100], [100, 300], [0, 300]]);
    const r = sectorLanes(u, 100, 90);
    assert.deepEqual(r.lanes.map(l => l.segments.length), [2, 2, 1]);
});

test('a sector narrower than the lane gets one lane down the middle', () => {
    const r = sectorLanes(poly([[0, 0], [20, 0], [20, 300], [0, 300]]), 50, null);
    assert.equal(r.lanes.length, 1);
    assert.ok(Math.abs((r.lanes[0].segments[0][0][1] - 25) * metersPerDegreeLng(35) - 10) < 1);
});

test('too many lanes are counted, not drawn', () => {
    const r = sectorLanes(tall, 0.7, null);
    assert.equal(r.tooMany, true);
    assert.equal(r.count, 285);
    assert.deepEqual(r.lanes, []);
});

test('nothing to draw', () => {
    assert.equal(sectorLanes(tall, 0, null), null);
    assert.equal(sectorLanes(tall.slice(0, 2), 50, null), null);
});

test('nearest lane', () => {
    const r = sectorLanes(tall, 50, null);
    const near = sectorNearestLane(r, ...at(80, 300));
    assert.equal(near.lane.n, 2);
    assert.ok(Math.abs(near.distanceM - 5) < 0.5);
    assert.equal(sectorNearestLane({lanes: []}, ...at(0, 0)), null);
});

test('compass words, preview and finish note', () => {
    assert.deepEqual([0, 44, 90, 180, 270, 359].map(sectorDirKey), ['n', 'ne', 'e', 's', 'w', 'n']);
    const svg = sectorLanesSvg(tall, sectorLanes(tall, 50, null), 200);
    assert.equal((svg.match(/<line /g) || []).length, 4);
    const tr = (k, p) => k + (p ? ':' + p.text : '');
    assert.equal(sectorFinishNote({found: 'no', kept: 'yes', missed: ' the gully '}, tr),
        'sector.finish.note_nothing sector.finish.note_kept sector.finish.note_missed:the gully');
    assert.equal(sectorFinishNote({found: 'yes', kept: null, missed: ''}, tr), 'sector.finish.note_found');
    assert.equal(sectorFinishNote({missed: 'x'.repeat(900)}, tr).length, 500);
});
```

- [ ] **Step 2:** `node --test tests/js/sector-lanes.test.js` — expect FAIL, "Cannot find module".

- [ ] **Step 3: Write** `assets/js/sector-lanes.js`

```js
/*
 * Lanes of a search sector: the team stands in line, lane = people × spacing wide,
 * and walks it back and forth. Pure functions, computed wherever they are shown -
 * nothing about a single lane is stored (SAR phase 3).
 */
const laneUtils = typeof module !== 'undefined' && module.exports
    ? require('./war-room-utils.js')
    : {metersPerDegreeLat, metersPerDegreeLng};

const SECTOR_LANES_MAX = 200;
const SECTOR_DIR_KEYS = ['n', 'ne', 'e', 'se', 's', 'sw', 'w', 'nw'];

// Local metres (x east, y north) around the polygon.
function sectorPlane(geo) {
    const lat0 = geo.reduce((s, p) => s + p[0], 0) / geo.length;
    const lng0 = geo.reduce((s, p) => s + p[1], 0) / geo.length;
    const mLat = laneUtils.metersPerDegreeLat(lat0), mLng = laneUtils.metersPerDegreeLng(lat0);
    return {
        toXY: (lat, lng) => [(lng - lng0) * mLng, (lat - lat0) * mLat],
        toLatLng: (x, y) => [lat0 + y / mLat, lng0 + x / mLng],
    };
}

// s runs along the walking direction, c across it, to the walker's right.
function sectorToSC([x, y], bearingDeg) {
    const b = bearingDeg * Math.PI / 180;
    return [x * Math.sin(b) + y * Math.cos(b), x * Math.cos(b) - y * Math.sin(b)];
}
function sectorFromSC(s, c, bearingDeg) {
    const b = bearingDeg * Math.PI / 180;
    return [s * Math.sin(b) + c * Math.cos(b), s * Math.cos(b) - c * Math.sin(b)];
}

// The edge direction across which the sector is narrowest: the long side, and the fewest turns.
function sectorAutoBearing(xy) {
    let best = 0, bestSpan = Infinity;
    for (let i = 0; i < xy.length; i++) {
        const a = xy[i], z = xy[(i + 1) % xy.length];
        if (a[0] === z[0] && a[1] === z[1]) continue;
        const bearing = ((Math.round(Math.atan2(z[0] - a[0], z[1] - a[1]) * 180 / Math.PI) % 180) + 180) % 180;
        const cs = xy.map(p => sectorToSC(p, bearing)[1]);
        const span = Math.max(...cs) - Math.min(...cs);
        if (span < bestSpan - 0.5) { best = bearing; bestSpan = span; }
    }
    return best;
}

function sectorLanes(geo, widthM, bearingDeg) {
    if (!Array.isArray(geo) || geo.length < 3 || !(widthM > 0)) return null;
    const plane = sectorPlane(geo);
    const xy = geo.map(p => plane.toXY(p[0], p[1]));
    const bearing = bearingDeg === null || bearingDeg === undefined || bearingDeg === '' ? sectorAutoBearing(xy) : Number(bearingDeg);
    const sc = xy.map(p => sectorToSC(p, bearing));
    const cs = sc.map(p => p[1]);
    const cmin = Math.min(...cs), cmax = Math.max(...cs);
    // A sliver under a metre is not a lane of its own.
    const count = Math.max(1, Math.ceil((cmax - cmin - 1) / widthM));
    if (count > SECTOR_LANES_MAX) return {bearing, count, tooMany: true, lanes: []};
    const lanes = [];
    for (let i = 0; i < count; i++) {
        const from = cmin + i * widthM;
        const c = (from + (i === count - 1 ? cmax : from + widthM)) / 2;
        const cuts = [];
        sc.forEach(([s1, c1], j) => {
            const [s2, c2] = sc[(j + 1) % sc.length];
            if ((c1 <= c) !== (c2 <= c)) cuts.push(s1 + (c - c1) / (c2 - c1) * (s2 - s1));
        });
        cuts.sort((a, b) => a - b);
        const point = s => plane.toLatLng(...sectorFromSC(s, c, bearing));
        const segments = [];
        for (let k = 0; k + 1 < cuts.length; k += 2) segments.push([point(cuts[k]), point(cuts[k + 1])]);
        const back = i % 2 === 1;
        lanes.push({
            n: i + 1,
            bearing: back ? (bearing + 180) % 360 : bearing,
            segments: back ? segments.reverse().map(([a, b]) => [b, a]) : segments,
        });
    }
    return {bearing, count, tooMany: false, lanes};
}

function sectorNearestLane(result, lat, lng) {
    if (!result || !result.lanes.length) return null;
    const plane = sectorPlane([[lat, lng]]);
    let best = null;
    result.lanes.forEach(lane => lane.segments.forEach(([a, b]) => {
        const [ax, ay] = plane.toXY(a[0], a[1]), [bx, by] = plane.toXY(b[0], b[1]);
        const dx = bx - ax, dy = by - ay, l2 = dx * dx + dy * dy;
        const u = l2 ? Math.max(0, Math.min(1, -(ax * dx + ay * dy) / l2)) : 0;
        const d = Math.hypot(ax + u * dx, ay + u * dy);
        if (!best || d < best.distanceM) best = {lane, distanceM: d};
    }));
    return best;
}

function sectorDirKey(bearingDeg) {
    return SECTOR_DIR_KEYS[Math.round((((bearingDeg % 360) + 360) % 360) / 45) % 8];
}

// A small north-up drawing for the assign window; the first lane is the thick one.
function sectorLanesSvg(geo, result, size) {
    const plane = sectorPlane(geo);
    const xy = geo.map(p => plane.toXY(p[0], p[1]));
    const xs = xy.map(p => p[0]), ys = xy.map(p => p[1]);
    const minX = Math.min(...xs), maxY = Math.max(...ys);
    const w = Math.max(...xs) - minX, h = maxY - Math.min(...ys);
    const k = (size - 12) / Math.max(w, h, 1);
    const px = ([x, y]) => [(6 + (x - minX) * k).toFixed(1), (6 + (maxY - y) * k).toFixed(1)];
    const lines = ((result && result.lanes) || []).map(lane => lane.segments.map(([a, b]) => {
        const [x1, y1] = px(plane.toXY(a[0], a[1])), [x2, y2] = px(plane.toXY(b[0], b[1]));
        return `<line x1="${x1}" y1="${y1}" x2="${x2}" y2="${y2}" stroke="#0d6efd" stroke-width="${lane.n === 1 ? 3 : 1}"/>`;
    }).join('')).join('');
    return `<svg width="${(w * k + 12).toFixed(0)}" height="${(h * k + 12).toFixed(0)}" role="img">`
        + `<polygon points="${xy.map(p => px(p).join(',')).join(' ')}" fill="none" stroke="#6c757d" stroke-width="1.5"/>${lines}</svg>`;
}

// What «Τέλος τομέα» writes into the status history.
function sectorFinishNote(answers, tr) {
    const parts = [];
    if (answers.found) parts.push(tr(answers.found === 'yes' ? 'sector.finish.note_found' : 'sector.finish.note_nothing'));
    if (answers.kept) parts.push(tr(answers.kept === 'yes' ? 'sector.finish.note_kept' : 'sector.finish.note_not_kept'));
    const missed = String(answers.missed || '').trim();
    if (missed) parts.push(tr('sector.finish.note_missed', {text: missed}));
    return parts.join(' ').slice(0, 500);
}

if (typeof module !== 'undefined' && module.exports) {
    module.exports = {sectorLanes, sectorNearestLane, sectorDirKey, sectorLanesSvg, sectorFinishNote};
}
```

- [ ] **Step 4:** `node --test tests/js/*.test.js` — expect all pass (736).

- [ ] **Step 5:** `git add assets/js/sector-lanes.js tests/js/sector-lanes.test.js; git commit -m "feat: lane geometry for search sectors"`

---

### Task 2: Store lane width and direction

**Files:**
- Modify: `includes/functions-sector-tactic.php`, `includes/functions-warroom.php` (`assignMissionSector`, `loadMissionSectorsForUser`), `mission-sector.php` (`assign`), `includes/migrations.php`, `sql/schema.sql`, `config.php`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Produces: `sectorLaneWidth(?string $tactic, ?int $spacingM, int $people): ?int`; `sectorLaneBearingInput(string $raw): array` → `{ok, lane_bearing: ?int}`; optional key `lane_bearing` in the `$tactic` argument of `assignMissionSector`; sector items carry `lane_width_m: ?int`, `lane_bearing: ?int`.

- [ ] **Step 1: Failing tests** — add to `tests/SectorTacticTest.php`

```php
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
```

- [ ] **Step 2:** `C:\xampp\php\php.exe vendor/bin/phpunit tests/SectorTacticTest.php` — expect "undefined function sectorLaneWidth" and unknown column.

- [ ] **Step 3: Helpers** — append to `includes/functions-sector-tactic.php`

```php
/** A team in line abreast clears a strip this wide. null = no lanes to show. */
function sectorLaneWidth(?string $tactic, ?int $spacingM, int $people): ?int {
    return $tactic === 'sweep' && $spacingM > 0 && $people > 0 ? min(65535, $spacingM * $people) : null;
}

/** The lane direction chosen in the assign window: compass degrees 0-179, '' = along the long side. */
function sectorLaneBearingInput(string $raw): array {
    if ($raw === '') {
        return ['ok' => true, 'lane_bearing' => null];
    }
    if (!ctype_digit($raw) || (int) $raw > 179) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    return ['ok' => true, 'lane_bearing' => (int) $raw];
}
```

- [ ] **Step 4: Database.** `config.php`: `DB_SCHEMA_VERSION` 233 → 234. Append to `$migrations` in `includes/migrations.php`, before the closing `];`:

```php
        [
            'version'     => 234,
            'description' => 'Search sectors: lanes. lane_width_m (people x spacing, fixed when the order is given) and lane_bearing (compass degrees 0-179, NULL = along the long side).',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_sectors' AND COLUMN_NAME = 'lane_width_m'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN lane_width_m SMALLINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN lane_bearing SMALLINT UNSIGNED NULL DEFAULT NULL");
                }
            },
        ],
```

`sql/schema.sql`, after the `ADD COLUMN \`tactic\`` line:

```sql
ALTER TABLE `mission_search_sectors`  ADD COLUMN `lane_width_m` SMALLINT UNSIGNED NULL DEFAULT NULL, ADD COLUMN `lane_bearing` SMALLINT UNSIGNED NULL DEFAULT NULL;
```

Then `C:\xampp\php\php.exe tests/migrate-fixture.php` — expect "233 -> 234".

- [ ] **Step 5: Assignment.** In `assignMissionSector`, directly after the "How to search it" block and before `logAudit('assign_mission_sector'`:

```php
    // The lanes are fixed when the order is given: a member added later must not move them under the
    // feet of a team that is walking. Another team, another way or a missing width is a new calculation.
    $now = dbFetchOne("SELECT tactic, spacing_m, lane_width_m, lane_bearing FROM mission_search_sectors WHERE id = ?", [$sectorId]);
    $oldWidth = $now['lane_width_m'] !== null ? (int) $now['lane_width_m'] : null;
    $oldBearing = $now['lane_bearing'] !== null ? (int) $now['lane_bearing'] : null;
    $width = $oldWidth;
    if (!$newTeamId) {
        $width = null;
    } elseif ($newTeamId !== $oldTeamId || $tacticChanged || $oldWidth === null) {
        $people = (int) dbFetchValue("SELECT COUNT(*) FROM mission_team_members WHERE team_id = ?", [$newTeamId]);
        $width = sectorLaneWidth($now['tactic'], $now['spacing_m'] !== null ? (int) $now['spacing_m'] : null, $people);
    }
    $bearing = ($newTeamId && $tactic !== null && array_key_exists('lane_bearing', $tactic)) ? $tactic['lane_bearing'] : $oldBearing;
    if ($width !== $oldWidth || $bearing !== $oldBearing) {
        dbExecute("UPDATE mission_search_sectors SET lane_width_m = ?, lane_bearing = ? WHERE id = ?", [$width, $bearing, $sectorId]);
        $tacticChanged = $tacticChanged || (bool) $newTeamId;
    }
```

In `loadMissionSectorsForUser`: add `s.lane_width_m, s.lane_bearing` to the SELECT after `s.spacing_m`, and to the returned array after `'spacing_m'`:

```php
            'lane_width_m'           => $row['lane_width_m'] !== null ? (int) $row['lane_width_m'] : null,
            'lane_bearing'           => $row['lane_bearing'] !== null ? (int) $row['lane_bearing'] : null,
```

In `mission-sector.php`, `assign`, between the `$tactic` check and `$result = assignMissionSector(`:

```php
    if (isset($_POST['lane_bearing'])) {
        $bearing = sectorLaneBearingInput((string) post('lane_bearing'));
        if (!$bearing['ok']) {
            echo json_encode($bearing);
            exit;
        }
        $tactic['lane_bearing'] = $bearing['lane_bearing'];
    }
```

- [ ] **Step 6:** full PHPUnit — expect 2657, all pass. Commit `feat: lanes are fixed when a sector is assigned`.

---

### Task 3: Lane preview in the assign window

**Files:**
- Modify: `war-room.php` (script tag, modal, `openSectorAssignModal`, `sectorAssignRefresh`, send handler), `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

- [ ] **Step 1: Failing test**

```php
    public function testTheAssignWindowShowsTheLanes(): void
    {
        $page = \WarRoomSource::full();
        $this->assertStringContainsString('assets/js/sector-lanes.js', $page);
        $this->assertStringContainsString('id="sectorAssignLanes"', $page);
        $this->assertStringContainsString("data.append('lane_bearing'", $page);
    }
```

- [ ] **Step 2: Script tag**, directly after the `war-room-utils.js` tag:

```php
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/sector-lanes.js?v=<?= APP_VERSION ?>.<?= (int) @filemtime(__DIR__ . '/assets/js/sector-lanes.js') ?>"></script>
```

- [ ] **Step 3: Markup**, in `#sectorAssignModal` after the `#sectorAssignEstimate` div:

```php
                    <div id="sectorAssignLanesRow" class="mt-2 d-none">
                        <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                            <span class="small" id="sectorAssignLanesText"></span>
                            <div class="btn-group btn-group-sm">
                                <button type="button" class="btn btn-outline-secondary" data-lane-turn="-15" title="<?= h(t('sector.assign.turn_left')) ?>"><i class="bi bi-arrow-counterclockwise"></i></button>
                                <button type="button" class="btn btn-outline-secondary" data-lane-turn="auto"><?= t('sector.assign.turn_auto') ?></button>
                                <button type="button" class="btn btn-outline-secondary" data-lane-turn="15" title="<?= h(t('sector.assign.turn_right')) ?>"><i class="bi bi-arrow-clockwise"></i></button>
                            </div>
                        </div>
                        <div class="text-center" id="sectorAssignLanes"></div>
                    </div>
```

- [ ] **Step 4: Script.** Next to `let sectorAssignId = null;`:

```js
let sectorAssignBearing = null; // null = along the long side
let sectorAssignShownBearing = 0;
```

In `openSectorAssignModal`, before `sectorAssignRefresh();`: `sectorAssignBearing = item.lane_bearing;`

At the end of `sectorAssignRefresh`:

```js
    // The server keeps the width of an order already given to this team, so the preview does too.
    const spacing = Number(document.getElementById('sectorAssignSpacing').value);
    const kept = item.tactic === 'sweep' && item.spacing_m === spacing && String(item.team_id) === String(teamId) ? item.lane_width_m : null;
    const width = sweep && teamId ? kept || people * spacing : 0;
    const result = sectorLanes(item.geo, width, sectorAssignBearing);
    document.getElementById('sectorAssignLanesRow').classList.toggle('d-none', !result);
    if (!result) return;
    sectorAssignShownBearing = result.bearing;
    document.getElementById('sectorAssignLanesText').textContent = result.tooMany
        ? t('sector.assign.too_many_lanes', {n: result.count})
        : t('sector.assign.lanes', {n: result.count, w: width});
    document.getElementById('sectorAssignLanes').innerHTML = result.tooMany ? '' : sectorLanesSvg(item.geo, result, 220);
```

After the modal's `change` listener:

```js
document.getElementById('sectorAssignLanesRow')?.addEventListener('click', event => {
    const btn = event.target.closest('[data-lane-turn]');
    if (!btn) return;
    sectorAssignBearing = btn.dataset.laneTurn === 'auto' ? null
        : (sectorAssignShownBearing + Number(btn.dataset.laneTurn) + 180) % 180;
    sectorAssignRefresh();
});
```

In the send handler, after `if (sweep) data.append('spacing_m', …);`:

```js
        if (sweep) data.append('lane_bearing', sectorAssignBearing === null ? '' : sectorAssignBearing);
```

- [ ] **Step 5: Strings**, after `'sector.assign.too_big'`:

```php
        'sector.assign.lanes' => '{n} λωρίδες των {w} μ.',
        'sector.assign.too_many_lanes' => '{n} λωρίδες, πάρα πολλές για να σχεδιαστούν. Χωρίστε τον τομέα.',
        'sector.assign.turn_left' => 'Στρίψε τις λωρίδες αριστερά',
        'sector.assign.turn_right' => 'Στρίψε τις λωρίδες δεξιά',
        'sector.assign.turn_auto' => 'Κατά μήκος',
```

```php
        'sector.assign.lanes' => '{n} lanes of {w} m',
        'sector.assign.too_many_lanes' => '{n} lanes, too many to draw. Split the sector.',
        'sector.assign.turn_left' => 'Turn the lanes left',
        'sector.assign.turn_right' => 'Turn the lanes right',
        'sector.assign.turn_auto' => 'Long side',
```

- [ ] **Step 6:** both suites pass (2658 PHP). Commit `feat: lane preview and direction in the assign window`.

---

### Task 4: The team's sector screen

**Files:**
- Create: `assets/js/war-room-sector-screen.js`
- Modify: `war-room.php` (markup, CSS, script tag, `renderMySectors`, `sectorRefreshAfter`), `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Consumes: Task 1 functions; page globals `sectors`, `t`, `addMapBaseLayers`, `latestAutoPosition`, `pointInPolygon`, `polygonNavPoint`, `formatDistanceMeters`, `sectorActionLabel`, `sectorSelfAdvance`, `sectorAcknowledge`, `opGotoCard`, `opMinimize`, `opMode`.
- Produces: `sectorScreenOpen(id)`, `sectorScreenClose()`, `sectorScreenDraw()`; DOM `#sectorScreen`, `#sectorFinishForm`.

- [ ] **Step 1: Failing test**

```php
    public function testTheTeamHasASectorScreen(): void
    {
        $page = \WarRoomSource::full();
        $this->assertStringContainsString('assets/js/war-room-sector-screen.js', $page);
        $this->assertStringContainsString('id="sectorScreen"', $page);
        $this->assertStringContainsString('sector-screen-btn', $page);
        $js = (string) file_get_contents(__DIR__ . '/../assets/js/war-room-sector-screen.js');
        $this->assertStringContainsString('mission-sector-coverage.php?mission_id=', $js);
    }
```

- [ ] **Step 2: Markup**, immediately before `<div id="orderPopupRoot" class="wr-op-root">`:

```php
<div class="wr-sector" id="sectorScreen" hidden>
    <div class="wr-sector-head">
        <div class="flex-grow-1">
            <strong id="sectorScreenTitle"></strong>
            <div class="small" id="sectorScreenHow"></div>
        </div>
        <button type="button" class="btn-close btn-close-white" data-sector="close" aria-label="<?= h(t('common.close')) ?>"></button>
    </div>
    <div class="wr-sector-map" id="sectorScreenMap"></div>
    <div class="wr-sector-now" id="sectorScreenNow" role="status"></div>
    <div class="wr-sector-actions" id="sectorScreenActions">
        <button type="button" class="btn btn-outline-light" data-sector="clue"><i class="bi bi-search me-1"></i><?= t('sector.screen.clue') ?></button>
        <button type="button" class="btn btn-success" data-sector="step" id="sectorScreenStep"></button>
    </div>
    <form class="wr-sector-finish" id="sectorFinishForm" hidden>
        <fieldset><legend><?= t('sector.finish.found') ?></legend>
            <label class="me-3"><input type="radio" name="found" value="no" required> <?= t('sector.finish.found_no') ?></label>
            <label><input type="radio" name="found" value="yes" required> <?= t('sector.finish.found_yes') ?></label>
        </fieldset>
        <fieldset id="sectorFinishKept"><legend><?= t('sector.finish.kept') ?></legend>
            <label class="me-3"><input type="radio" name="kept" value="yes" required> <?= t('sector.finish.yes') ?></label>
            <label><input type="radio" name="kept" value="no" required> <?= t('sector.finish.no') ?></label>
        </fieldset>
        <label class="form-label mb-1" for="sectorFinishMissed"><?= t('sector.finish.missed') ?></label>
        <textarea class="form-control mb-2" id="sectorFinishMissed" name="missed" rows="2" maxlength="300"></textarea>
        <button type="submit" class="btn btn-success w-100" id="sectorFinishSend"><?= t('sector.finish.send') ?></button>
        <button type="button" class="btn btn-link text-light w-100" data-sector="back"><?= t('sector.finish.back') ?></button>
    </form>
</div>
```

**CSS**, after the `.wr-arrow { … }` rules:

```css
    /* The team's sector screen (assets/js/war-room-sector-screen.js). Under the order popups (1905), so a new order still shows. */
    .wr-sector { position: fixed; inset: 0; top: var(--app-clock-h, 0px); z-index: 1904; background: #111418; color: #fff; display: flex; flex-direction: column; }
    .wr-sector[hidden], .wr-sector-actions[hidden], .wr-sector-finish[hidden], .wr-sector-map[hidden] { display: none; }
    .wr-sector-head { display: flex; gap: 8px; align-items: flex-start; padding: 8px 12px; }
    .wr-sector-map { flex: 1; min-height: 0; }
    .wr-sector-now { padding: 8px 12px; font-weight: 600; text-align: center; }
    .wr-sector-actions { display: flex; gap: 8px; padding: 0 12px calc(env(safe-area-inset-bottom, 0px) + 12px); }
    .wr-sector-actions .btn { flex: 1; min-height: 48px; }
    .wr-sector-finish { flex: 1; overflow-y: auto; padding: 8px 12px calc(env(safe-area-inset-bottom, 0px) + 12px); }
    .wr-sector-finish legend { font-size: 1rem; font-weight: 600; margin-bottom: 4px; }
    .wr-sector-finish fieldset { margin-bottom: 12px; }
    body.wr-sector-open .wr-op-strip { display: none; }
```

- [ ] **Step 3: Write** `assets/js/war-room-sector-screen.js`

```js
/*
 * The team's sector screen (SAR phase 3): outline, lanes, own position, ground not yet covered,
 * and «Τέλος τομέα». No numbered points. Uses the page's globals; lanes come from sector-lanes.js.
 */
let sectorScreenState = null;

function sectorScreenItem(id) {
    return (sectors || []).find(s => String(s.id) === String(id)) || null;
}

function sectorScreenOpen(id) {
    const item = sectorScreenItem(id);
    const root = document.getElementById('sectorScreen');
    if (!item || !root || !item.geo) return;
    sectorScreenClose();
    const st = sectorScreenState = {id: item.id, fix: null, sig: null};
    root.hidden = false;
    document.body.classList.add('wr-sector-open');
    sectorScreenShowForm(false);
    st.map = L.map('sectorScreenMap');
    addMapBaseLayers(st.map, null);
    st.coverage = L.layerGroup().addTo(st.map);
    st.lines = L.layerGroup().addTo(st.map);
    st.me = L.layerGroup().addTo(st.map);
    st.map.fitBounds(L.latLngBounds(item.geo), {padding: [20, 20]});

    if (latestAutoPosition && latestAutoPosition.coords && Date.now() - latestAutoPosition.timestamp < 60000) st.fix = latestAutoPosition.coords;
    if (navigator.geolocation) {
        st.watchId = navigator.geolocation.watchPosition(pos => {
            if (sectorScreenState !== st) return;
            st.fix = pos.coords;
            sectorScreenDraw();
        }, () => {}, {enableHighAccuracy: true, maximumAge: 0, timeout: 20000});
    }
    if (navigator.wakeLock && navigator.wakeLock.request) {
        navigator.wakeLock.request('screen')
            .then(lock => { if (sectorScreenState === st) st.wakeLock = lock; else lock.release().catch(() => {}); })
            .catch(() => {});
    }
    st.timer = setInterval(sectorScreenDraw, 5000);
    st.coverageTimer = setInterval(sectorScreenCoverage, 60000);
    sectorScreenCoverage();
    sectorScreenDraw();
}

function sectorScreenClose() {
    const st = sectorScreenState;
    if (!st) return;
    sectorScreenState = null;
    if (st.watchId !== undefined) navigator.geolocation.clearWatch(st.watchId);
    if (st.wakeLock) st.wakeLock.release().catch(() => {});
    clearInterval(st.timer);
    clearInterval(st.coverageTimer);
    st.map.remove();
    document.getElementById('sectorScreen').hidden = true;
    document.body.classList.remove('wr-sector-open');
}

// Dark = not covered yet. The server answers a volunteer only for their own team's sector.
function sectorScreenCoverage() {
    const st = sectorScreenState;
    if (!st || document.hidden) return;
    fetch('mission-sector-coverage.php?mission_id=' + WR_MISSION_ID + '&sector_id=' + st.id).then(r => r.json()).then(result => {
        const cov = result.ok && result.coverage ? result.coverage[st.id] : null;
        if (sectorScreenState !== st || !cov) return;
        st.coverage.clearLayers();
        (cov.gap_cells || []).forEach(c => L.rectangle([[c[0], c[1]], [c[2], c[3]]],
            {stroke: false, fillColor: '#000', fillOpacity: 0.3, interactive: false}).addTo(st.coverage));
    }).catch(() => {}); // no signal: the last picture stays
}

function sectorScreenDraw() {
    const st = sectorScreenState;
    if (!st) return;
    const item = sectorScreenItem(st.id);
    // Finished, handed back or taken away: there is nothing left to walk.
    if (!item || !item.is_my_team || item.status === 'completed' || item.declined) { sectorScreenClose(); return; }

    const result = sectorLanes(item.geo, item.lane_width_m, item.lane_bearing);
    const fix = st.fix;
    const near = fix ? sectorNearestLane(result, fix.latitude, fix.longitude) : null;
    const inside = fix ? pointInPolygon(fix.latitude, fix.longitude, item.geo) : false;

    document.getElementById('sectorScreenTitle').textContent = item.label;
    const lane = near && inside ? near.lane : result && result.lanes[0];
    document.getElementById('sectorScreenHow').textContent = item.tactic === 'sweep'
        ? t(lane ? 'sector.screen.how_sweep' : 'sector.screen.how_sweep_nodir',
            {m: item.spacing_m, dir: lane ? t('sector.dir.' + sectorDirKey(lane.bearing)) : ''})
        : item.tactic_instruction || '';

    let now;
    if (!fix) {
        now = t('sector.screen.no_fix');
    } else if (!inside) {
        const nav = polygonNavPoint(item.geo);
        now = t('sector.screen.outside', {d: formatDistanceMeters(L.latLng(fix.latitude, fix.longitude).distanceTo([nav.lat, nav.lng]))});
    } else if (near) {
        now = t('sector.screen.lane', {n: near.lane.n, total: result.count, dir: t('sector.dir.' + sectorDirKey(near.lane.bearing)), d: formatDistanceMeters(near.distanceM)});
    } else {
        now = t('sector.screen.inside');
    }
    document.getElementById('sectorScreenNow').textContent = now;

    const sig = JSON.stringify([item.geo, item.lane_width_m, item.lane_bearing, near ? near.lane.n : null]);
    if (sig !== st.sig) {
        st.sig = sig;
        st.lines.clearLayers();
        L.polygon(item.geo, {color: '#ffc107', weight: 3, fill: false, interactive: false}).addTo(st.lines);
        ((result && result.lanes) || []).forEach(l => {
            const mine = near && l.n === near.lane.n;
            l.segments.forEach(seg => L.polyline(seg, {color: mine ? '#0dcaf0' : '#0d6efd', weight: mine ? 6 : 2, interactive: false}).addTo(st.lines));
        });
    }
    st.me.clearLayers();
    if (fix) {
        L.circle([fix.latitude, fix.longitude], {radius: fix.accuracy || 0, weight: 1, fillOpacity: 0.1, interactive: false}).addTo(st.me);
        L.circleMarker([fix.latitude, fix.longitude], {radius: 7, color: '#fff', weight: 2, fillColor: '#0d6efd', fillOpacity: 1}).addTo(st.me);
    }

    const step = document.getElementById('sectorScreenStep');
    step.hidden = !item.can_acknowledge && !item.can_self_report;
    step.disabled = false;
    step.textContent = item.can_acknowledge ? t('banner.ack_btn')
        : item.status === 'in_progress' ? t('sector.screen.finish') : sectorActionLabel(item.status);
}

function sectorScreenShowForm(show) {
    const form = document.getElementById('sectorFinishForm');
    form.hidden = !show;
    document.getElementById('sectorScreenMap').hidden = show;
    document.getElementById('sectorScreenNow').hidden = show;
    document.getElementById('sectorScreenActions').hidden = show;
}

document.getElementById('sectorScreen')?.addEventListener('click', event => {
    const btn = event.target.closest('[data-sector]');
    const st = sectorScreenState;
    if (!btn || !st) return;
    const act = btn.dataset.sector;
    if (act === 'close') { sectorScreenClose(); return; }
    if (act === 'back') { sectorScreenShowForm(false); st.map.invalidateSize(); return; }
    if (act === 'clue') {
        sectorScreenClose();
        opGotoCard('incidentFormCard');
        const body = document.getElementById('incidentFormCollapse');
        if (body) bootstrap.Collapse.getOrCreateInstance(body, {toggle: false}).show();
        return;
    }
    const item = sectorScreenItem(st.id);
    if (!item) return;
    if (item.can_acknowledge) sectorAcknowledge(item.id, btn);
    else if (item.can_self_report) sectorSelfAdvance(item.id, item.next_status, btn);
});

// The clue button has nowhere to go for somebody without the incident form.
if (!document.querySelector('[data-card-id="incidentFormCard"]')) {
    const clue = document.querySelector('#sectorScreen [data-sector="clue"]');
    if (clue) clue.hidden = true;
}
```

- [ ] **Step 4: Page hooks.** Script tag after `war-room-done-orders.js` (the screen needs page globals, so if those are declared in a later inline script, move the tag to after that script, next to `war-room-scenario.js`'s position):

```php
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/war-room-sector-screen.js?v=<?= APP_VERSION ?>.<?= (int) @filemtime(__DIR__ . '/assets/js/war-room-sector-screen.js') ?>"></script>
```

The file only registers listeners at load, and both are on DOM that precedes it; every page global is read at call time.

In `renderMySectors`, before `return \`<div class="border rounded p-2 mb-2…`:

```js
        const screenBtn = item.status !== 'completed' && !item.declined
            ? `<button type="button" class="btn btn-sm btn-dark w-100 mt-1 sector-screen-btn" data-id="${item.id}"><i class="bi bi-arrows-fullscreen me-1"></i>${t('sector.screen.open')}</button>`
            : '';
```

put `${screenBtn}` right after `${howHtml}` in the template, and add with the other listeners:

```js
    list.querySelectorAll('.sector-screen-btn').forEach(btn => btn.addEventListener('click', () => sectorScreenOpen(btn.dataset.id)));
```

At the end of `sectorRefreshAfter`: `if (typeof sectorScreenDraw === 'function') sectorScreenDraw();`

- [ ] **Step 5: Strings**, after the `sector.tactic.*` block:

```php
        'sector.screen.open' => 'Οθόνη τομέα',
        'sector.screen.clue' => 'Βρήκα στοιχείο',
        'sector.screen.finish' => 'Τέλος τομέα',
        'sector.screen.no_fix' => 'Περιμένουμε θέση GPS…',
        'sector.screen.outside' => 'Είστε εκτός τομέα, {d} από αυτόν.',
        'sector.screen.inside' => 'Είστε μέσα στον τομέα.',
        'sector.screen.lane' => 'Λωρίδα {n} από {total} · προς {dir} · {d} από τη γραμμή',
        'sector.screen.how_sweep' => 'Σταθείτε σε γραμμή, {m} μέτρα ο ένας από τον άλλο. Περπατήστε προς {dir}, όλοι μαζί. Κοιτάξτε δεξιά, αριστερά, πίσω και κάτω από θάμνους. Φωνάξτε το όνομα, σταματήστε, ακούστε.',
        'sector.screen.how_sweep_nodir' => 'Σταθείτε σε γραμμή, {m} μέτρα ο ένας από τον άλλο. Προχωρήστε όλοι μαζί. Κοιτάξτε δεξιά, αριστερά, πίσω και κάτω από θάμνους. Φωνάξτε το όνομα, σταματήστε, ακούστε.',
        'sector.dir.n' => 'βόρεια',
        'sector.dir.ne' => 'βορειοανατολικά',
        'sector.dir.e' => 'ανατολικά',
        'sector.dir.se' => 'νοτιοανατολικά',
        'sector.dir.s' => 'νότια',
        'sector.dir.sw' => 'νοτιοδυτικά',
        'sector.dir.w' => 'δυτικά',
        'sector.dir.nw' => 'βορειοδυτικά',
        'sector.finish.found' => 'Βρήκατε κάτι;',
        'sector.finish.found_no' => 'Τίποτα',
        'sector.finish.found_yes' => 'Ναι, βρήκαμε κάτι',
        'sector.finish.kept' => 'Κρατήσατε την απόσταση;',
        'sector.finish.yes' => 'Ναι',
        'sector.finish.no' => 'Όχι',
        'sector.finish.missed' => 'Τι δεν ψάχτηκε; (προαιρετικό)',
        'sector.finish.send' => 'Ολοκληρώθηκε',
        'sector.finish.back' => 'Πίσω στον χάρτη',
        'sector.finish.note_found' => 'Βρέθηκε κάτι.',
        'sector.finish.note_nothing' => 'Δεν βρέθηκε τίποτα.',
        'sector.finish.note_kept' => 'Η απόσταση κρατήθηκε.',
        'sector.finish.note_not_kept' => 'Η απόσταση δεν κρατήθηκε.',
        'sector.finish.note_missed' => 'Δεν ψάχτηκε: {text}',
```

```php
        'sector.screen.open' => 'Sector screen',
        'sector.screen.clue' => 'I found a clue',
        'sector.screen.finish' => 'Finish sector',
        'sector.screen.no_fix' => 'Waiting for a GPS position…',
        'sector.screen.outside' => 'You are outside the sector, {d} from it.',
        'sector.screen.inside' => 'You are inside the sector.',
        'sector.screen.lane' => 'Lane {n} of {total} · heading {dir} · {d} from the line',
        'sector.screen.how_sweep' => 'Stand in a line, {m} metres apart. Walk {dir}, all together. Look right, left, behind and under bushes. Call the name, stop, listen.',
        'sector.screen.how_sweep_nodir' => 'Stand in a line, {m} metres apart. Move on all together. Look right, left, behind and under bushes. Call the name, stop, listen.',
        'sector.dir.n' => 'north',
        'sector.dir.ne' => 'north-east',
        'sector.dir.e' => 'east',
        'sector.dir.se' => 'south-east',
        'sector.dir.s' => 'south',
        'sector.dir.sw' => 'south-west',
        'sector.dir.w' => 'west',
        'sector.dir.nw' => 'north-west',
        'sector.finish.found' => 'Did you find anything?',
        'sector.finish.found_no' => 'Nothing',
        'sector.finish.found_yes' => 'Yes, we found something',
        'sector.finish.kept' => 'Did you keep the spacing?',
        'sector.finish.yes' => 'Yes',
        'sector.finish.no' => 'No',
        'sector.finish.missed' => 'What was not searched? (optional)',
        'sector.finish.send' => 'Completed',
        'sector.finish.back' => 'Back to the map',
        'sector.finish.note_found' => 'Something was found.',
        'sector.finish.note_nothing' => 'Nothing was found.',
        'sector.finish.note_kept' => 'Spacing was kept.',
        'sector.finish.note_not_kept' => 'Spacing was not kept.',
        'sector.finish.note_missed' => 'Not searched: {text}',
```

- [ ] **Step 6:** both suites pass. Commit `feat: sector screen for the team`.

---

### Task 5: Finish form

**Files:**
- Modify: `war-room.php` (`sectorSelfAdvance`), `assets/js/war-room-sector-screen.js`
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Produces: `sectorFinishOpen(id, typedNote)`; `sectorSelfAdvance(id, status, btnEl, finishNote)`.

- [ ] **Step 1: Failing test**

```php
    public function testFinishingASweptSectorAsksWhatHappened(): void
    {
        $this->assertStringContainsString('sectorFinishOpen(', \WarRoomSource::full());
        $js = (string) file_get_contents(__DIR__ . '/../assets/js/war-room-sector-screen.js');
        $this->assertStringContainsString('function sectorFinishOpen(', $js);
        $this->assertStringContainsString("sectorSelfAdvance(st.id, 'completed'", $js);
    }
```

- [ ] **Step 2:** In `war-room.php`, change the head of `sectorSelfAdvance` so every «Ολοκληρώθηκε» a team presses (card, popup, list, order popup, sector screen) goes through the form:

```js
function sectorSelfAdvance(id, status, btnEl, finishNote) {
    const noteInput = btnEl ? btnEl.closest('.sector-advance-group')?.querySelector('.sector-advance-note') : null;
    const typed = noteInput ? noteInput.value.trim() : '';
    const sec = (sectors || []).find(s => String(s.id) === String(id));
    if (status === 'completed' && finishNote === undefined && sec && sec.is_my_team && sec.tactic && typeof sectorFinishOpen === 'function') {
        if (map) map.closePopup();
        sectorFinishOpen(id, typed);
        return;
    }
    if (btnEl) btnEl.disabled = true;
    const note = finishNote !== undefined ? finishNote : typed;
```

and delete the two old lines that declared `noteInput` and `note` further down (keep the comment about the optional note above the new `noteInput` line).

- [ ] **Step 3:** Append to `war-room-sector-screen.js`:

```js
// «Τέλος τομέα»: what was found, whether the line held, what was left out.
function sectorFinishOpen(id, typedNote) {
    if (!sectorScreenState || String(sectorScreenState.id) !== String(id)) sectorScreenOpen(id);
    const st = sectorScreenState;
    const item = st && sectorScreenItem(st.id);
    if (!item) return;
    // The order popup sits above this screen and would cover the form.
    if (opMode !== 'closed') opMinimize();
    const form = document.getElementById('sectorFinishForm');
    form.reset();
    form.elements.missed.value = typedNote || '';
    const sweep = item.tactic === 'sweep';
    document.getElementById('sectorFinishKept').hidden = !sweep;
    form.querySelectorAll('[name="kept"]').forEach(r => { r.required = sweep; });
    document.getElementById('sectorFinishSend').disabled = false;
    sectorScreenShowForm(true);
}

document.getElementById('sectorFinishForm')?.addEventListener('submit', event => {
    event.preventDefault();
    const st = sectorScreenState;
    if (!st) return;
    const data = new FormData(event.target);
    const note = sectorFinishNote({found: data.get('found'), kept: data.get('kept'), missed: data.get('missed')}, t);
    // Sent, or queued when there is no signal; either way the sector reads completed and the screen closes.
    sectorSelfAdvance(st.id, 'completed', document.getElementById('sectorFinishSend'), note);
});
```

`sectorStepOffline` re-renders without `sectorRefreshAfter`: add `if (typeof sectorScreenDraw === 'function') sectorScreenDraw();` before its `enqueueAction(` line.

- [ ] **Step 4:** both suites pass. Commit `feat: finish form for a swept sector`.

---

### Task 6: Coverage and notes in the coordinator's sector list

**Files:**
- Modify: `war-room.php`
- Test: `tests/SectorTacticTest.php`

- [ ] **Step 1: Failing test**

```php
    public function testTheSectorListShowsCoverageAndTheTeamsNote(): void
    {
        $page = \WarRoomSource::full();
        $this->assertStringContainsString('function sectorListCoverageRefresh(', $page);
        $this->assertStringContainsString("l.to_status === 'completed'", $page);
    }
```

- [ ] **Step 2:** Next to the declaration of `sectorCoverageById` (it must exist before the first `renderSectorsList` call):

```js
// The percentage in the sector list, without «Επαληθευμένη Κάλυψη» being switched on.
let sectorListCoverage = {};
function sectorListCoverageRefresh() {
    if (document.hidden || !sectors.some(s => s.can_manage && !['not_started', 'assigned'].includes(s.status))) return;
    fetch('mission-sector-coverage.php?mission_id=' + WR_MISSION_ID).then(r => r.json()).then(result => {
        if (result.ok) { sectorListCoverage = result.coverage || {}; renderSectorsList(sectors); }
    }).catch(() => {});
}
setTimeout(sectorListCoverageRefresh, 3000);
setInterval(sectorListCoverageRefresh, 120000);
```

- [ ] **Step 3:** In `renderSectorsList`, add `+ '|' + JSON.stringify(sectorListCoverage)` to `sig`. In `sectorListRowHtml`, before `return`:

```js
    const listCov = sectorListCoverage[item.id];
    const covBadge = sectorCoverageBadgeHtml(item) || (listCov && !['not_started', 'assigned'].includes(item.status)
        ? ` <span class="badge bg-light text-dark border" title="${escapeHtml(t('coverage.badge_tooltip'))}">🛰️ ${listCov.percent}%</span>` : '');
    const doneLog = item.status === 'completed' ? (item.status_log || []).filter(l => l.to_status === 'completed').pop() : null;
    const doneNote = doneLog && doneLog.note ? `<div class="small fst-italic">«${escapeHtml(doneLog.note)}»</div>` : '';
```

In the template replace `${sectorCoverageBadgeHtml(item)}` with `${covBadge}` and put `${doneNote}` before `${buildingsSummary}`.

- [ ] **Step 4:** both suites pass. Commit `feat: coverage and team note in the sector list`.

---

### Task 7: Browser check and release notes

- [ ] **Step 1:** Copy changed files to the local test site:

```powershell
git diff --name-only v3.547.0 HEAD | Where-Object { $_ -notmatch '^(tests|docs)/' -and (Test-Path $_) } | ForEach-Object { $to = Join-Path 'C:\Users\user\Desktop\volunteerops' $_; New-Item -ItemType Directory -Force (Split-Path $to) | Out-Null; Copy-Item $_ $to -Force }
```

- [ ] **Step 2:** With a temporary local admin and two members (enrolled in `mission_action_room_participants`), a mission, a team of two, an area and two sectors (one concave), all deleted afterwards:
  1. Assign window: preview with lane count; turn buttons change it; «Long side» restores; village hides it.
  2. Send: list row shows the sector; re-open keeps the direction.
  3. As a member at 375 px: card has «Sector screen»; outline, lanes and instruction show.
  4. With a stubbed position (`sectorScreenState.fix = {latitude, longitude, accuracy: 8}; sectorScreenDraw()`): inside highlights a lane and names direction and distance; outside gives the distance.
  5. «I found a clue» lands on the open incident form.
  6. «Ελήφθη», depart, arrive from the screen; «Finish sector» shows the form; an empty form does not send; a filled one completes, closes the screen, and the note appears in the coordinator's list.
  7. Finishing from the card and from the order popup opens the same form.
  8. A new order arriving while the screen is open shows above it.
  9. No new console errors (the old "fetching the script" one is known).

- [ ] **Step 3:** `APP_VERSION` `3.548.0`, `sw.js` `vo-v3.548.0`, and in `CHANGELOG.md` above v3.547.0 (move `(Latest)`):

```markdown
### v3.548.0 - 2026-12-22 (Latest)
- Feature: a sweeping team now sees its sector cut into lanes, as wide as the team in line. The sector screen shows the outline, the lanes, where you are, the ground not yet covered and what to do in plain words, with "I found a clue" and "Finish sector". Finishing asks what was found, whether the spacing was kept and what was left out. The coordinator sees the lanes before sending, can turn them, and reads GPS coverage and the team's note in the sector list.
```

- [ ] **Step 4:** full PHPUnit and `node --test`, then `git add -A; git commit -m "v3.548.0: sector lanes and team screen"`. No push or deploy without Theodore's go-ahead.
