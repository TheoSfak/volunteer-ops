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
