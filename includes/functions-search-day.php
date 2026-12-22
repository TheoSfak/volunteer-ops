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
