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
