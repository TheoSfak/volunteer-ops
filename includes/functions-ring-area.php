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

const IMPASSABLE_RADII = [25, 50, 100];

/** A reported point as ground: a 16-sided circle, so it counts like any drawn shape. */
function impassableCircle(float $lat, float $lng, int $radiusM): array {
    $mLng = 111320 * cos(deg2rad($lat));
    $points = [];
    for ($i = 0; $i < 16; $i++) {
        $a = 2 * M_PI * $i / 16;
        $points[] = [round($lat + $radiusM * cos($a) / 111320, 6), round($lng + $radiusM * sin($a) / $mLng, 6)];
    }
    return $points;
}

function impassableReportInput(string $reason, $radius, $lat, $lng): ?array {
    if (!in_array($reason, IMPASSABLE_REASONS, true) || !in_array((int) $radius, IMPASSABLE_RADII, true)) return null;
    if (!is_numeric($lat) || !is_numeric($lng)) return null;
    $lat = (float) $lat;
    $lng = (float) $lng;
    if (abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) return null;
    return ['reason' => $reason, 'radius' => (int) $radius, 'lat' => $lat, 'lng' => $lng];
}

/** A member of a team that was given a sector here. A queued report may land after the sector is done. */
function impassableMayReport(int $missionId, int $userId): bool {
    return (bool) dbFetchValue(
        "SELECT 1 FROM mission_team_members m
         JOIN mission_search_sectors s ON s.team_id = m.team_id AND s.mission_id = m.mission_id
         WHERE m.mission_id = ? AND m.user_id = ? LIMIT 1",
        [$missionId, $userId]
    );
}

function impassableNotify(array $mission, array $recipientIds, string $messageKey, string $reason, string $actorName): void {
    if (!$recipientIds) return;
    $url = rtrim(BASE_URL, '/') . '/war-room.php?id=' . (int) $mission['id'];
    $langs = getUserLanguages($recipientIds);
    foreach ($recipientIds as $id) {
        $lang = $langs[$id] ?? DEFAULT_LANGUAGE;
        sendNotification($id, t('ring_area.report_notify_title', ['mission' => $mission['title']], $lang),
            t($messageKey, ['name' => $actorName, 'reason' => t('ring_area.reason_' . $reason, [], $lang)], $lang),
            'info', 'mission_sector_status',
            ['url' => $url, 'tag' => 'impassable-' . (int) $mission['id'], 'bannerMission' => (int) $mission['id']]);
    }
}

/** Idempotent on the phone's uuid: a replayed upload or queue item is the same report. */
function createImpassableReport(array $mission, int $userId, array $input, ?int $photoId, string $uuid): array {
    $missionId = (int) $mission['id'];
    if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid)) return ['ok' => false, 'error' => t('common.invalid_request')];
    $find = fn() => dbFetchValue("SELECT id FROM mission_impassable_areas WHERE mission_id = ? AND created_by = ? AND client_uuid = ?", [$missionId, $userId, $uuid]);
    if ($id = $find()) return ['ok' => true, 'id' => (int) $id, 'new' => false];
    if (!impassableMayReport($missionId, $userId)) return ['ok' => false, 'error' => t('ring_area.report_no_sector')];
    [$createdAt] = resolveEventTimestamp();
    try {
        $id = (int) dbInsert(
            "INSERT INTO mission_impassable_areas (mission_id, reason, geo, created_by, created_at, status, lat, lng, radius_m, photo_id, client_uuid)
             VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?)",
            [$missionId, $input['reason'], json_encode(impassableCircle($input['lat'], $input['lng'], $input['radius'])), $userId, $createdAt,
             $input['lat'], $input['lng'], $input['radius'], $photoId, $uuid]
        );
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) return ['ok' => true, 'id' => (int) $find(), 'new' => false];
        throw $e;
    }
    logAudit('report_impassable_area', 'mission_impassable_areas', $id, null, ['mission_id' => $missionId, 'reason' => $input['reason']]);
    $responsible = !empty($mission['responsible_user_id']) ? (int) $mission['responsible_user_id'] : null;
    impassableNotify($mission, getMissionCommandStaffIds($missionId, $responsible, $userId), 'ring_area.report_notify_new',
        $input['reason'], (string) dbFetchValue("SELECT name FROM users WHERE id = ?", [$userId]));
    return ['ok' => true, 'id' => $id, 'new' => true];
}

function reviewImpassableReport(array $mission, int $actorId, int $id, bool $approve): bool {
    $row = dbFetchOne("SELECT reason, created_by FROM mission_impassable_areas WHERE id = ? AND mission_id = ? AND status = 'pending'", [$id, (int) $mission['id']]);
    if (!$row) return false;
    $done = dbExecute(
        "UPDATE mission_impassable_areas SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'",
        [$approve ? 'approved' : 'rejected', $actorId, $id]
    );
    if (!$done) return false;
    logAudit($approve ? 'approve_impassable_report' : 'reject_impassable_report', 'mission_impassable_areas', $id, null, ['mission_id' => (int) $mission['id']]);
    if ($row['created_by'] && (int) $row['created_by'] !== $actorId) {
        impassableNotify($mission, [(int) $row['created_by']], $approve ? 'ring_area.report_notify_approved' : 'ring_area.report_notify_rejected', $row['reason'], '');
    }
    return true;
}

function impassablePendingReports(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.reason, a.geo, a.lat, a.lng, a.radius_m, a.created_at, p.id AS photo_id, u.name AS user_name, mt.codename, mt.team_number
         FROM mission_impassable_areas a
         LEFT JOIN users u ON u.id = a.created_by
         LEFT JOIN mission_photos p ON p.id = a.photo_id
         LEFT JOIN mission_team_members m ON m.mission_id = a.mission_id AND m.user_id = a.created_by
         LEFT JOIN mission_teams mt ON mt.id = m.team_id
         WHERE a.mission_id = ? AND a.status = 'pending' ORDER BY a.created_at, a.id",
        [$missionId]
    );
    return array_map(fn($r) => [
        'id' => (int) $r['id'], 'reason' => $r['reason'], 'geo' => json_decode($r['geo'], true),
        'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'radius_m' => (int) $r['radius_m'],
        'photo_id' => $r['photo_id'] !== null ? (int) $r['photo_id'] : null, 'user_name' => (string) $r['user_name'],
        'team_label' => $r['team_number'] !== null ? teamLabel($r['codename'], $r['team_number']) : '',
        'time' => date('d/m H:i', strtotime($r['created_at'])),
    ], $rows);
}

/** What a team draws on its sector screen: everything approved, and its own team's reports still waiting. */
function impassableShapesForUser(int $missionId, int $userId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.reason, a.geo, a.status FROM mission_impassable_areas a
         WHERE a.mission_id = ? AND (a.status = 'approved' OR (a.status = 'pending' AND a.created_by IN (
             SELECT m2.user_id FROM mission_team_members m1
             JOIN mission_team_members m2 ON m2.team_id = m1.team_id
             WHERE m1.mission_id = ? AND m1.user_id = ?)))
         ORDER BY a.id",
        [$missionId, $missionId, $userId]
    );
    return array_map(fn($r) => ['id' => (int) $r['id'], 'reason' => $r['reason'], 'geo' => json_decode($r['geo'], true), 'pending' => $r['status'] === 'pending'], $rows);
}

/** The centre and the four radii, or null when there are no rings. */
function ringAreaRings(int $missionId): ?array {
    $p = loadMissingPersonForMission($missionId);
    if (!$p || $p['last_seen_lat'] === null || $p['last_seen_lng'] === null) return null;
    $radii = LPB_RING_TABLE[$p['subject_category'] ?? ''] ?? null;
    return $radii ? [[(float) $p['last_seen_lat'], (float) $p['last_seen_lng']], $radii] : null;
}

function ringAreaSignature(int $missionId, ?string $day = null): string {
    $rings = ringAreaRings($missionId);
    $rows = dbFetchOne(
        "SELECT (SELECT COALESCE(SUM(CRC32(CONCAT(id, reason, geo, status, COALESCE(photo_id, 0)))), 0) FROM mission_impassable_areas WHERE mission_id = ?) AS i,
                (SELECT COALESCE(SUM(CRC32(CONCAT(id, searched_day, geo))), 0) FROM mission_searched_areas WHERE mission_id = ?) AS h,
                (SELECT COALESCE(SUM(CRC32(CONCAT(id, shape, geo, label))), 0) FROM mission_restricted_areas WHERE mission_id = ?) AS r,
                (SELECT COUNT(*) FROM mission_team_members WHERE mission_id = ?) AS m,
                (SELECT CONCAT(COUNT(*), ':', COALESCE(MAX(fetched_at), '')) FROM osm_feature_cache WHERE layer_group IN ('cliffs', 'lakes')) AS o",
        [$missionId, $missionId, $missionId, $missionId]
    );
    // All days in the heat part: «left» moves with every fix, whichever day is looked at.
    return coverageHeatSignature($missionId) . '-' . dechex(crc32(json_encode([$rings, $rows]))) . '-' . ($day ?? 'all');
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

function computeMissionRingArea(int $missionId, ?string $day = null): array {
    $sig = ringAreaSignature($missionId, $day);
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
    $result = ['sig' => $sig, 'rows' => [], 'sectors' => [], 'blocked' => [], 'restricted' => [], 'manual' => [],
        'reports' => impassablePendingReports($missionId),
        'osm' => ['cliffs_m2' => 0, 'lakes_m2' => 0, 'missing' => []], 'assume' => $assume];
    $manualRows = dbFetchAll(
        "SELECT a.id, a.sector_id, a.geo, a.searched_day, s.label FROM mission_searched_areas a
         LEFT JOIN mission_search_sectors s ON s.id = a.sector_id WHERE a.mission_id = ? ORDER BY a.id",
        [$missionId]
    );
    if (!$rings && !$sectors && !$manualRows) return $result;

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
    foreach ($manualRows as $m) {
        $geo = json_decode($m['geo'], true);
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
    foreach (dbFetchAll("SELECT id, reason, geo FROM mission_impassable_areas WHERE mission_id = ? AND status = 'approved' ORDER BY id", [$missionId]) as $row) {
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
