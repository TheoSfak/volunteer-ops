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
