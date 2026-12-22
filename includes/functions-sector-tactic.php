<?php
/**
 * How a search sector is to be searched (SAR phase 2): the tactic, the gap between
 * searchers, what Verified Coverage measures it as, and the settings behind the window.
 */

const SECTOR_TACTICS = ['sweep', 'village'];
const SECTOR_SPACING_MAX_M = 50;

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
