<?php
/**
 * How much ground each search ring and sector holds, what of it cannot be walked, what was
 * searched and what is left (SAR phase 5a). Everything is counted on one grid, the coverage
 * heat's, so overlapping shapes are never counted twice.
 */

require_once __DIR__ . '/functions-coverage-heat.php';
require_once __DIR__ . '/lpb-rings.php';
require_once __DIR__ . '/osm.php';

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
