<?php
/**
 * How a search sector is to be searched (SAR phase 2): the tactic, the gap between
 * searchers, what Verified Coverage measures it as, and the settings behind the window.
 */

const SECTOR_TACTICS = ['sweep', 'village', 'hasty'];
const SECTOR_SPACING_MAX_M = 50;
const SECTOR_HASTY_HALF_M = 25;
const SECTOR_DRAW_MAX_POINTS = 200;

function sectorTacticInput(?string $tactic, ?string $spacing): array {
    if ($tactic === null || $tactic === '') {
        return ['ok' => true, 'tactic' => null, 'spacing_m' => null];
    }
    if (!in_array($tactic, SECTOR_TACTICS, true)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    if ($tactic !== 'sweep') {
        return ['ok' => true, 'tactic' => $tactic, 'spacing_m' => null];
    }
    $metres = ctype_digit((string) $spacing) ? (int) $spacing : 0;
    if ($metres < 1 || $metres > SECTOR_SPACING_MAX_M) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    return ['ok' => true, 'tactic' => 'sweep', 'spacing_m' => $metres];
}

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

/** The terrain coverage measures a sector as. Without a tactic, the area's own choice. */
function sectorCoverageTerrain(?string $tactic, ?string $areaTerrain): ?string {
    if ($tactic === 'village') {
        return 'urban';
    }
    if ($tactic === 'sweep') {
        // A mountain stays a mountain: rural's wider sweep radius would overstate the coverage.
        return $areaTerrain === 'mountain' ? 'mountain' : 'rural';
    }
    return $areaTerrain;
}

/** What the team is told to do, or null for a sector with no tactic. */
function sectorTacticInstruction(?string $tactic, $spacingM, ?string $lang = null): ?string {
    if ($tactic === 'sweep') {
        return t('sector.tactic.sweep_instruction', ['m' => (int) $spacingM], $lang);
    }
    if ($tactic === 'village') {
        return t('sector.tactic.village_instruction', [], $lang);
    }
    if ($tactic === 'hasty') {
        return t('sector.tactic.hasty_instruction', [], $lang);
    }
    return null;
}

function sectorSearchConfig(): array {
    $metres = fn(string $key, int $default): int => max(1, min(SECTOR_SPACING_MAX_M, (int) getSetting($key, (string) $default) ?: $default));
    return [
        'spacing' => [
            'clear'  => $metres('war_room_spacing_clear_m', 15),
            'medium' => $metres('war_room_spacing_medium_m', 10),
            'dense'  => $metres('war_room_spacing_dense_m', 5),
        ],
        'sweepSpeedKmh' => max(0.5, min(6.0, (float) getSetting('war_room_sweep_speed_kmh', '1.5') ?: 1.5)),
        'hastySpeedKmh' => max(0.5, min(8.0, (float) getSetting('war_room_hasty_speed_kmh', '3') ?: 3.0)),
        'warnM2'        => max(50, min(5000, (int) getSetting('war_room_sector_warn_stremmata', '490') ?: 490)) * 1000,
    ];
}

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
