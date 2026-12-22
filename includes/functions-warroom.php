<?php
/**
 * VolunteerOps - War Room (Action Room) Helper Functions
 * Split out of includes/functions.php: mission dispatch/routes/trails/photos,
 * command-staff notifications, GPS/ETA math, incident & SOS handling, and the
 * Action Room scoring/narrative-generation used by reports.php's Action Room
 * tab. Loaded by bootstrap.php right after includes/functions.php, since a
 * few of these (loadBroadcastPhotosForMission, computeDispatchEta,
 * gpsDistanceMeters, createMissionOrderAndNotify) are also called from
 * includes/migrations.php.
 */

require_once __DIR__ . '/functions-sector-tactic.php';

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/**
 * War Room: the caller's team for a mission, or null if unassigned. Used to
 * snapshot team_id at order/receipt/ack creation time (mission_dispatch_acks,
 * mission_dispatch_receipts, mission_order_recipients) so later team
 * reassignment doesn't retroactively change historical reports.
 */
function getUserTeamIdForMission(int $missionId, int $userId): ?int {
    $teamId = dbFetchValue(
        "SELECT team_id FROM mission_team_members WHERE mission_id = ? AND user_id = ? LIMIT 1",
        [$missionId, $userId]
    );
    return $teamId ? (int) $teamId : null;
}

/**
 * How a team moves (v3.357.0). Chosen when the team is made and changeable in
 * its edit window; every team is on foot until somebody says otherwise.
 *
 * It decides four things, and only these:
 *   · the icon the team's positions wear on the live map;
 *   · how fast a position may imply the team travelled before it is refused as
 *     a glitch (recordVolunteerPing());
 *   · whether the arrival time at a dispatch point is worked out on foot or by
 *     road (computeDispatchEta());
 *   · which of the two routed figures the assistant and «ποια ομάδα είναι πιο
 *     κοντά» lead with.
 * Nothing about the team's orders, members or permissions depends on it.
 */
const TEAM_TRANSPORTS = ['foot', 'motorbike', 'car'];

/** Anything that is not one of the three known values is "on foot". */
function normalizeTeamTransport($value): string {
    return in_array($value, TEAM_TRANSPORTS, true) ? $value : 'foot';
}

/** A motorbike and a car are routed, timed and speed-checked the same way. */
function teamTransportIsVehicle($transport): bool {
    return normalizeTeamTransport($transport) !== 'foot';
}

/**
 * How the team this person is on moves, or "foot" for somebody on no team —
 * and for any failure to find out (a database that has not run migration 178
 * yet must not make a position fail to be stored).
 */
function teamTransportForUser(int $missionId, int $userId): string {
    try {
        $value = dbFetchValue(
            "SELECT mt.transport FROM mission_team_members mtm
               JOIN mission_teams mt ON mt.id = mtm.team_id
              WHERE mtm.mission_id = ? AND mtm.user_id = ? LIMIT 1",
            [$missionId, $userId]
        );
    } catch (Throwable $e) {
        return 'foot';
    }
    return normalizeTeamTransport($value);
}

/**
 * How a team was told to go to one particular place (v3.438.0): on foot or
 * with a vehicle. Chosen by whoever gives the order, in the window that sends
 * it, and kept on that order (mission_dispatch_points / mission_search_sectors /
 * mission_routes .travel_mode). It decides which router answers (walking or
 * driving) and the icon on the destination arc; the team's own transport stays
 * what it was and is only the starting suggestion in the form.
 *
 * Anything else, and NULL, means "whatever the team's transport says": that is
 * every order made before this existed, and every one made through a window
 * that does not ask.
 */
const TRAVEL_MODES = ['foot', 'vehicle'];

function normalizeTravelMode($value): ?string {
    return in_array($value, TRAVEL_MODES, true) ? $value : null;
}

/** The mode an order is worked out in: its own choice, else the team's transport. */
function travelModeFor($orderMode, $teamTransport): string {
    return normalizeTravelMode($orderMode) ?? (teamTransportIsVehicle($teamTransport) ? 'vehicle' : 'foot');
}

/** Same, for the team itself. */
function teamTransportForTeam(int $teamId): string {
    try {
        $value = dbFetchValue("SELECT transport FROM mission_teams WHERE id = ?", [$teamId]);
    } catch (Throwable $e) {
        return 'foot';
    }
    return normalizeTeamTransport($value);
}

/**
 * The icons, Tabler outline (MIT) so the stroke style matches everywhere it is
 * drawn: forms, the teams panel and the map all read this one list, and the
 * page hands it to its script as JSON, so there is no second copy to drift.
 * Each value is the inner markup of a 24x24 viewBox.
 */
function teamTransportIconPaths(): array {
    return [
        'foot' =>
            '<path d="M13 4m-1 0a1 1 0 1 0 2 0a1 1 0 1 0 -2 0"/><path d="M7 21l3 -4"/>'
            . '<path d="M16 21l-2 -4l-3 -3l1 -6"/><path d="M6 12l2 -3l4 -1l3 3l3 1"/>',
        'motorbike' =>
            '<path d="M5 16m-3 0a3 3 0 1 0 6 0a3 3 0 1 0 -6 0"/><path d="M19 16m-3 0a3 3 0 1 0 6 0a3 3 0 1 0 -6 0"/>'
            . '<path d="M7.5 14h5l4 -4h-10.5m1.5 4l4 -4"/><path d="M13 6h2l1.5 3l2 4"/>',
        'car' =>
            '<path d="M7 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/><path d="M17 17m-2 0a2 2 0 1 0 4 0a2 2 0 1 0 -4 0"/>'
            . '<path d="M5 17h-2v-6l2 -5h9l4 5h1a2 2 0 0 1 2 2v4h-2m-4 0h-6m-6 -6h15m-6 0v-5"/>',
    ];
}

/** One icon as a ready <svg>, coloured by the surrounding text colour. */
function teamTransportIconSvg($transport, int $size = 18): string {
    $paths = teamTransportIconPaths();
    $inner = $paths[normalizeTeamTransport($transport)];
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24"'
        . ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"'
        . ' aria-hidden="true" style="vertical-align:-0.2em">' . $inner . '</svg>';
}

/**
 * Who actually takes part in the Action Room on this mission — the people
 * whose GPS is tracked, who appear in the coordinator's recipient lists, and
 * who count in the operational reports.
 *
 * Being approved on the mission is a DIFFERENT question and stays in
 * participation_requests. Ten volunteers go out as two teams of five and one
 * phone per team carries the operation: the other eight are on duty, on the
 * roster, on the attendance sheet and on their certificate, and they are not
 * in here. Membership is ticked per person on the «Ομάδες» page, or with the
 * GPS switch on the participants card (which also reaches someone on no team
 * at all, and is how a phone is handed over mid-operation).
 *
 * Cached per request because almost every list on the page asks this, and
 * they all ask it about the same mission. Any write goes through
 * setActionRoomParticipation()/replaceTeamActionRoomParticipants() below,
 * which drop the entry — nothing else may write this table.
 */
function actionRoomParticipantIds(int $missionId, bool $forget = false): array {
    static $cache = [];
    if ($forget) {
        unset($cache[$missionId]);
        return [];
    }
    if (!isset($cache[$missionId])) {
        $cache[$missionId] = array_map('intval', array_column(
            dbFetchAll("SELECT user_id FROM mission_action_room_participants WHERE mission_id = ?", [$missionId]),
            'user_id'
        ));
    }
    return $cache[$missionId];
}

/**
 * Cache invalidation for the above. Called by every writer here; a caller
 * that has just changed the table itself must call it too, or the rest of
 * the request keeps answering from the list as it was before the write.
 */
function forgetActionRoomParticipantIds(int $missionId): void {
    actionRoomParticipantIds($missionId, true);
}

function isActionRoomParticipant(int $missionId, int $userId): bool {
    return in_array($userId, actionRoomParticipantIds($missionId), true);
}

/**
 * Keep only the rows of $rows whose $key column names an Action Room
 * participant. The one place the filter is spelled out, so a list that gains
 * a new source later cannot quietly drift from the rest.
 */
function filterToActionRoomParticipants(array $rows, int $missionId, string $key = 'volunteer_id'): array {
    $allowed = actionRoomParticipantIds($missionId);
    return array_values(array_filter($rows, fn($row) => in_array((int) ($row[$key] ?? 0), $allowed, true)));
}

/**
 * Tick or untick one person, mid-operation. Returns true when the table
 * actually changed, so the caller only writes an audit line for a real change
 * (the participants card posts the state it wants, not a toggle, so a double
 * tap from a phone on a slow connection arrives twice).
 */
function setActionRoomParticipation(int $missionId, int $userId, bool $takesPart, int $byUserId): bool {
    if ($takesPart) {
        $changed = dbExecute(
            "INSERT IGNORE INTO mission_action_room_participants (mission_id, user_id, added_by) VALUES (?, ?, ?)",
            [$missionId, $userId, $byUserId]
        );
    } else {
        $changed = dbExecute(
            "DELETE FROM mission_action_room_participants WHERE mission_id = ? AND user_id = ?",
            [$missionId, $userId]
        );
    }
    forgetActionRoomParticipantIds($missionId);
    return (bool) $changed;
}

/**
 * Every value mission_action_room_participants.last_gps_error accepts, and so
 * the whitelist recordVolunteerGpsErrorReason() applies. The last four come
 * only from the Android app, which can see what a web page cannot: a fix from
 * a mock provider, the phone's location switch, battery saver cutting GPS
 * with the screen off, and the volunteer pressing «Διακοπή GPS» on the app's
 * notification (v3.330.0).
 */
const VOLUNTEER_GPS_ERROR_REASONS = [
    'denied', 'unavailable', 'timeout', 'imprecise', 'implausible', 'unknown',
    'mock', 'location_off', 'power_save', 'stopped_by_user',
];

/**
 * The reasons a CLIENT may report by name (mission-gps-error.php's `reason`,
 * mobile-gps-error.php). 'implausible' and 'mock' are deliberately absent:
 * those are the server's own verdicts on a fix it received, and a client
 * claiming them would only be painting a warning nobody measured.
 */
const VOLUNTEER_GPS_CLIENT_REASONS = ['denied', 'unavailable', 'timeout', 'imprecise', 'location_off', 'power_save', 'stopped_by_user'];

/**
 * How specific each reason is. recordVolunteerGpsErrorReason() never lets a
 * reason overwrite a RECENT one of a higher tier — see there.
 *   1  a symptom: no position came, cause unknown;
 *   2  a cause a browser can see (permission refused) or the server's own
 *      verdict on a fix it received;
 *   3  a cause only the Android app can see on the phone itself.
 */
const VOLUNTEER_GPS_REASON_TIERS = [
    'unavailable' => 1, 'timeout' => 1, 'unknown' => 1,
    'denied' => 2, 'imprecise' => 2, 'implausible' => 2,
    'mock' => 3, 'location_off' => 3, 'power_save' => 3, 'stopped_by_user' => 3,
];

/**
 * What the Android app's background service should be doing for one shift.
 * Its alert poll (mobile-alerts.php) asks every 30 seconds, because nothing
 * else ever told it to stop: the server refused the fixes of a volunteer
 * whose GPS tick was removed, or whose mission had closed, and the phone kept
 * its GPS on and kept sending them — until the volunteer next opened the app.
 *
 *   'track' — approved on an open Action Room mission and taking part;
 *   'pause' — approved on it but without the GPS tick. GPS off, service kept,
 *             because a coordinator can tick them again mid-mission (a phone
 *             handover) and the phone must follow without being touched;
 *   'stop'  — no approved participation on an open mission any more: the
 *             service ends, notification and all. The page starts it again
 *             if they are ever back.
 *
 * The same two checks recordVolunteerPing() refuses a fix on, so the phone
 * never keeps producing fixes the server would only turn away.
 */
function nativeTrackingInstruction(int $userId, int $shiftId): string {
    $missionId = dbFetchValue(
        "SELECT s.mission_id FROM participation_requests pr
           JOIN shifts s ON pr.shift_id = s.id
           JOIN missions m ON s.mission_id = m.id
          WHERE pr.shift_id = ? AND pr.volunteer_id = ? AND pr.status = ?
            AND m.status = ? AND m.show_in_ops = 1 AND m.deleted_at IS NULL
          LIMIT 1",
        [$shiftId, $userId, PARTICIPATION_APPROVED, STATUS_OPEN]
    );
    if (!$missionId) {
        return 'stop';
    }
    return isActionRoomParticipant((int) $missionId, $userId) ? 'track' : 'pause';
}

/**
 * A fix older than this when it reaches the server is history, not a
 * position. Only the Android app's offline queue can produce one (it holds
 * the last 8 fixes through a signal outage), and only after a long outage.
 */
const WAR_ROOM_MAX_FIX_AGE_SECONDS = 1800;

/**
 * A client's fix_age_ms, as sent. Both ping endpoints read it the same way:
 * anything that is not a number means "not reported" (null), never zero, so
 * an old client and a garbled value both fall back to arrival-time stamping
 * instead of claiming the fix is brand new. Capped at a day only so that a
 * garbage value cannot overflow an int; recordVolunteerPing() applies the
 * real limit.
 */
function parseFixAgeMs($raw): ?int {
    if ($raw === null || $raw === '' || is_bool($raw) || !is_numeric($raw)) {
        return null;
    }
    return (int) min(max((float) $raw, 0.0), 86400000.0);
}

/**
 * A client's reported speed (m/s). GNSS measures speed from the Doppler shift
 * of the satellite signals, which is far more precise than the difference of
 * two positions that are each metres out — a phone standing still reads ~0
 * even while its position wanders 20m. Null when absent, negative or absurd.
 */
function parseSpeedMps($raw): ?float {
    if ($raw === null || $raw === '' || is_bool($raw) || !is_numeric($raw) || (float) $raw < 0) {
        return null;
    }
    return round(min((float) $raw, 150.0), 2);
}

/**
 * What the GPS receiver saw for a fix, as the Android app reports it (v3.337.0,
 * VopsGnssMonitor.java): satellites used, mean signal strength of the four
 * strongest (C/N0, dB-Hz), whether a second frequency was among them. Each
 * field is null when absent or out of range — "not reported" is never
 * guessed into a value. Returns ['used' => ?int, 'cn0' => ?float, 'dual' => ?int].
 */
function parseGnssFields(array $body): array {
    $used = $body['gnss_used'] ?? null;
    $cn0  = $body['gnss_cn0'] ?? null;
    $dual = $body['gnss_dual'] ?? null;
    return [
        'used' => (is_numeric($used) && (int) $used >= 0 && (int) $used <= 255) ? (int) $used : null,
        'cn0'  => (is_numeric($cn0) && (float) $cn0 >= 0 && (float) $cn0 < 100) ? round((float) $cn0, 1) : null,
        'dual' => ($dual === 0 || $dual === 1 || $dual === '0' || $dual === '1' || is_bool($dual)) ? (int) (bool) $dual : null,
    ];
}

/**
 * The air pressure a phone's barometer read (hPa), as the Android app reports
 * it (v3.426.0, VopsBaroMonitor.java). Rejected, never clamped, when it is
 * absent or outside what air can be at the surface of the Earth: a clamped
 * 1100 would look like a real reading and place somebody 700 m underground.
 * 300 to 1100 hPa covers the Dead Sea shore and a Himalayan base camp alike.
 */
function parsePressureHpa($raw): ?float {
    if ($raw === null || $raw === '' || is_bool($raw) || !is_numeric($raw)) {
        return null;
    }
    $hpa = (float) $raw;
    if (!is_finite($hpa) || $hpa < 300.0 || $hpa > 1100.0) {
        return null;
    }
    return round($hpa, 2);
}

/**
 * Whether the phone says it has a barometer: 1 yes, 0 no, null = not said
 * (every app older than v3.426.0), which must stay "not known" and never turn
 * into "no sensor".
 */
function parseHasBarometer($raw): ?int {
    if ($raw === 1 || $raw === '1' || $raw === true) {
        return 1;
    }
    if ($raw === 0 || $raw === '0' || $raw === false) {
        return 0;
    }
    return null;
}

/**
 * Keep one air-pressure reading of a phone (v3.426.0). Deliberately NOT part of
 * recordVolunteerPing(): indoors a GPS fix is refused as an implausible jump or
 * stops altogether, and that is exactly when the floor is wanted, so the
 * reading is stored whether or not the fix beside it survives. The same gates
 * decide WHO may write one - an approved participant of an open mission who
 * takes part in the Action Room - and the same half hour decides how old a
 * reading may be. The row is stamped with when the reading was TAKEN
 * ($fixAgeMs, measured on the device), so a reading that waited out a signal
 * outage lands at its own time.
 *
 * Best-effort: a missing table (before migration 199) or a lock must never
 * turn a ping into an error. Returns whether a row was stored.
 */
function recordVolunteerPressure(array $user, int $shiftId, ?float $hpa, ?int $fixAgeMs = null): bool {
    if ($hpa === null) {
        return false;
    }
    $userId = (int) $user['id'];
    $fixAgeSeconds = $fixAgeMs === null ? 0 : (int) round(max(0, $fixAgeMs) / 1000);
    if ($fixAgeSeconds > WAR_ROOM_MAX_FIX_AGE_SECONDS) {
        return false;
    }
    try {
        $missionId = (int) dbFetchValue(
            "SELECT s.mission_id FROM participation_requests pr
             JOIN shifts s ON pr.shift_id = s.id
             JOIN missions m ON s.mission_id = m.id
             WHERE pr.shift_id = ? AND pr.volunteer_id = ? AND pr.status = ?
               AND m.status = ? AND m.show_in_ops = 1 AND m.deleted_at IS NULL",
            [$shiftId, $userId, PARTICIPATION_APPROVED, STATUS_OPEN]
        );
        if ($missionId <= 0 || !isActionRoomParticipant($missionId, $userId)) {
            return false;
        }
        dbInsert(
            "INSERT INTO volunteer_pressure (mission_id, user_id, hpa, created_at)
             VALUES (?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
            [$missionId, $userId, $hpa, $fixAgeSeconds]
        );
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * One step of the position filter: a Kalman filter with a constant-position
 * model, run once per accepted fix at write time (v3.321.0, reworked in
 * v3.322.1 after a real walk).
 *
 * Why at all: a volunteer standing still reports a position that wanders
 * 10-40m from fix to fix on a poor sky, and every consumer (the pin, "nearest
 * team", the distances, the assistant) reads the latest stored fix. Averaging
 * successive fixes shrinks that noise; the whole art is not to average across
 * real movement, which drags the pin behind somebody walking. What decides
 * between the two is how much the person may have moved since the last
 * estimate (the process noise):
 *
 *   · the fixes themselves (gpsFixesShowMovement()): a run of fixes heading
 *     steadily one way is somebody moving, however slowly;
 *   · the device's own Doppler speed when it gives one — under 0.3 m/s and no
 *     steady run is standing still, so only a slow drift is allowed and the
 *     fixes are averaged; anything else lets the new fix through almost as-is;
 *   · without a speed or a run, the jump itself: within two combined sigmas
 *     it is read as noise around a standing person, beyond that as movement.
 *
 * v3.322.1, from a real walk on yphresies.gr: a Xiaomi walking slowly along a
 * street reported ~0.2 m/s, under the old 0.3 "standing" line, and the
 * estimate fell up to 8.5m behind fixes that were on the road — the pin sat
 * inside a house. Hence the run test above, and a hard rule on top of it: the
 * estimate is never placed farther from the device's own fix than HALF the
 * accuracy the device claims. Smoothing may refine a position inside the
 * phone's own uncertainty; it may never overrule the phone. (Replay of that
 * walk: tests/fixtures/gps-live-walk-relative.json.)
 *
 * A jump beyond three sigmas resets to the new fix outright, as does a gap
 * longer than the staleness line or a first fix. The reported accuracy never
 * claims more than a halving of the device's own: real GNSS error is
 * correlated in time (reflections off the same wall), so averaging buys less
 * than the textbook square root.
 *
 * $prev is the previous ESTIMATE ['lat','lng','acc'] or null; $dtSeconds the
 * time between the two fixes; $recentRaw the device's own earlier fixes,
 * newest first, each ['lat','lng','acc','age'] with age in seconds before
 * this fix. Returns ['lat','lng','acc'].
 */
function gpsFilterStep(?array $prev, float $lat, float $lng, float $accuracy, ?float $speedMps, int $dtSeconds, int $staleSeconds, array $recentRaw = []): array {
    $r = max($accuracy, 3.0) ** 2;
    $reset = ['lat' => $lat, 'lng' => $lng, 'acc' => round(max($accuracy, 2.0), 2)];
    if ($prev === null || $prev['acc'] === null || $dtSeconds <= 0 || $dtSeconds >= $staleSeconds) {
        return $reset;
    }
    // Local flat-earth metres around the previous estimate — exact enough over
    // the tens of metres this ever averages across.
    $mPerDegLat = 111320.0;
    $mPerDegLng = 111320.0 * cos(deg2rad($prev['lat']));
    $dn = ($lat - $prev['lat']) * $mPerDegLat;
    $de = ($lng - $prev['lng']) * $mPerDegLng;
    $jump = sqrt($dn * $dn + $de * $de);
    $pPrev = max((float) $prev['acc'], 2.0) ** 2;
    $moving = gpsFixesShowMovement($lat, $lng, $accuracy, $recentRaw);

    if ($speedMps !== null) {
        $v = ($speedMps < 0.3 && !$moving) ? 0.15 : max($speedMps, $moving ? 1.0 : 0.0) + 0.5;
    } else {
        $v = (!$moving && $jump <= 2 * sqrt($pPrev + $r)) ? 0.3 : 1.5;
    }
    $p = $pPrev + ($v * $dtSeconds) ** 2;
    if ($jump * $jump > 9 * ($p + $r)) {
        return $reset;
    }
    $k = $p / ($p + $r);
    // Never farther from the device's fix than half its stated accuracy. The
    // estimate sits (1-k) x jump from the fix, so this raises k just enough.
    $cap = 0.5 * max($accuracy, 3.0);
    if ((1 - $k) * $jump > $cap) {
        $k = 1 - $cap / $jump;
    }
    $pNew = (1 - $k) * $p;
    // The halving is measured against the accuracy the phone has TYPICALLY
    // been giving (median of this fix and its recent ones), not this fix
    // alone (v3.328.0): one ±21m fix after minutes of ±3m ones set the
    // estimate's own uncertainty to 10m, and that let the next bad fixes drag
    // it a couple of metres each. A steady ±20m stream still reads ±10m.
    $accs = [max($accuracy, 3.0)];
    foreach ($recentRaw as $f) {
        if (isset($f['acc'], $f['age']) && $f['age'] >= 0 && $f['age'] < $staleSeconds) {
            $accs[] = max((float) $f['acc'], 3.0);
        }
    }
    sort($accs);
    $typicalAcc = $accs[intdiv(count($accs) - 1, 2)];
    return [
        'lat' => $prev['lat'] + $k * $dn / $mPerDegLat,
        'lng' => $prev['lng'] + $k * $de / $mPerDegLng,
        'acc' => round(max(sqrt($pNew), 0.5 * $typicalAcc, 2.0), 2),
    ];
}

/**
 * Whether the device's own recent fixes show the person moving: the newer
 * half of the last ~90 seconds of fixes sits clearly apart from the older
 * half, AND they got there by heading one way rather than scattering. Both,
 * because either alone misfires: a standing phone on a poor sky can put two
 * averages 15m apart by chance, but its fixes zig-zag; a slow walker's
 * fixes step a few metres at a time, always in roughly the same direction.
 * Needs three fixes; with fewer there is nothing to judge and the answer is
 * no — the Doppler speed and the jump test still apply.
 *
 * Each half counts its fixes by the accuracy the phone gave them, and must
 * move by more than that half's own typical accuracy (v3.328.0). Before, one
 * ±21m fix after five minutes of ±3m ones outweighed them all: the halves'
 * plain averages moved 5m, the ±3m of the rest set the bar, and the filter
 * followed the bad fix 7m — a pin that jumps when its owner stands still
 * (the real Xiaomi recording, t=799). With equal accuracies nothing changes.
 */
function gpsFixesShowMovement(float $lat, float $lng, float $accuracy, array $recentRaw): bool {
    $pts = [['lat' => $lat, 'lng' => $lng, 'acc' => $accuracy]];
    foreach ($recentRaw as $f) {
        if (count($pts) >= 5 || !isset($f['age']) || $f['age'] > 90 || $f['age'] < 0) break;
        $pts[] = $f;
    }
    $n = count($pts);
    if ($n < 3) {
        return false;
    }
    $mLat = 111320.0;
    $mLng = 111320.0 * cos(deg2rad($lat));
    $xy = array_map(fn($p) => [((float) $p['lat'] - $lat) * $mLat, ((float) $p['lng'] - $lng) * $mLng], $pts);
    $half = intdiv($n, 2);
    // Where a half says the person was (inverse-variance weighted mean) and
    // how sure it is of that (the accuracy of a typical fix in it). Floored
    // at 3m like the filter itself, so a phone claiming 0.5m cannot outvote
    // everything else.
    $mean = function (array $idx) use ($xy, $pts, $accuracy) {
        $sw = $sN = $sE = 0.0;
        foreach ($idx as $i) {
            $w = 1 / max((float) ($pts[$i]['acc'] ?? $accuracy), 3.0) ** 2;
            $sw += $w;
            $sN += $w * $xy[$i][0];
            $sE += $w * $xy[$i][1];
        }
        return [$sN / $sw, $sE / $sw, sqrt(count($idx) / $sw)];
    };
    [$aN, $aE, $aAcc] = $mean(range(0, $half - 1));      // newer half
    [$bN, $bE, $bAcc] = $mean(range($n - $half, $n - 1)); // older half
    $net = hypot($aN - $bN, $aE - $bE);
    $path = 0.0;
    for ($i = 1; $i < $n; $i++) {
        $path += hypot($xy[$i][0] - $xy[$i - 1][0], $xy[$i][1] - $xy[$i - 1][1]);
    }
    $straight = $path > 0 ? hypot($xy[0][0] - $xy[$n - 1][0], $xy[0][1] - $xy[$n - 1][1]) / $path : 0.0;
    return $net > max(3.0, 0.8 * max($aAcc, $bAcc)) && $straight > 0.5;
}

/**
 * Most fixes the Android app may send in one request when it empties the
 * backlog it kept through a signal outage (v3.322.0). Its own batches are 50;
 * the cap only bounds what a malformed or hostile body can make one PHP
 * request do.
 */
const NATIVE_PING_BATCH_MAX = 100;

/**
 * One fix from the Android app's JSON body, recorded. Shared by the single
 * and the batch shape of mobile-ping-location.php so the two can never read a
 * field differently. The field names are the plugin's (locationToJson() in
 * BackgroundGeolocationService.java).
 */
function recordNativePingFromJson(array $user, int $shiftId, array $body): array {
    // The air pressure first, and on its own (v3.426.0): the fix below may be
    // refused as an implausible jump or not come at all once the person is
    // inside a building, and the floor is wanted exactly then. An item with a
    // reading and no coordinates is the app's own "no fix for a while, here is
    // the pressure" tick; it is answered ok so the phone does not keep it.
    $pressure = parsePressureHpa($body['pressure_hpa'] ?? null);
    $stored = $pressure !== null
        && recordVolunteerPressure($user, $shiftId, $pressure, parseFixAgeMs($body['fix_age_ms'] ?? null));
    if ($pressure !== null && !isset($body['latitude']) && !isset($body['longitude'])) {
        return ['ok' => true, 'pressure_only' => true, 'stored' => $stored];
    }

    $accuracy = (isset($body['accuracy']) && is_numeric($body['accuracy']))
        ? min((float) $body['accuracy'], 5000.0)
        : null;
    // Same reject-not-clamp rule as ping-location.php: an out-of-range
    // battery value is garbage, and a clamp could fake a critical reading.
    $rawBattery = $body['battery_level'] ?? null;
    $battery = (is_numeric($rawBattery) && (int) $rawBattery >= 0 && (int) $rawBattery <= 100)
        ? (int) $rawBattery
        : null;
    return recordVolunteerPing(
        $user, $shiftId,
        (float) ($body['latitude'] ?? 0), (float) ($body['longitude'] ?? 0),
        $accuracy, $battery,
        'auto', // only ever the passive background watcher, never the manual button
        'native',
        parseFixAgeMs($body['fix_age_ms'] ?? null),
        // Location.isFromMockProvider(). Only a real boolean true counts: a
        // missing or odd value must not turn an older build's pings away.
        ($body['simulated'] ?? false) === true,
        parseSpeedMps($body['speed'] ?? null),
        parseGnssFields($body)
    );
}

/**
 * A backlog the Android app kept through a signal outage, recorded in the
 * order sent — oldest first, which is what lets every fix through: the write
 * path skips a fix older than the newest one already stored, so a newer fix
 * arriving first would have cost the whole backlog. Each is judged exactly
 * as if it had arrived on its own, at its own fix time.
 */
function recordNativePingBatch(array $user, int $shiftId, array $items): array {
    $results = [];
    foreach (array_slice(array_values($items), 0, NATIVE_PING_BATCH_MAX) as $item) {
        $results[] = is_array($item)
            ? recordNativePingFromJson($user, $shiftId, $item)
            : ['ok' => false, 'error' => 'Malformed fix'];
    }
    return $results;
}

/**
 * Most positions one browser request may carry when the page empties the
 * backlog it kept while it could not send (v3.425.0). The page's own batches
 * are 50; the cap only bounds what a malformed or hostile body can make one
 * PHP request do.
 */
const BROWSER_PING_BATCH_MAX = 100;

/**
 * Positions a browser tab or an iPhone kept while it had no signal, recorded
 * through the same path as one that arrived on its own: each is judged at its
 * OWN fix time (fix_age_ms), exactly as recordNativePingBatch() does for the
 * Android app. Same order rule too - the write path skips a fix older than the
 * newest one already stored - so the batch is sorted oldest first here rather
 * than trusting the sender to have kept the order.
 *
 * Each item: lat, lng, accuracy, battery_level, fix_age_ms, speed, source
 * ('manual' for a tap on the button, anything else is the passive capture).
 */
function recordBrowserPingBatch(array $user, int $shiftId, array $items): array {
    $items = array_slice(array_values($items), 0, BROWSER_PING_BATCH_MAX);
    $ageOf = fn($item) => is_array($item) ? (parseFixAgeMs($item['fix_age_ms'] ?? null) ?? 0) : 0;
    // Oldest first = largest age first (usort is stable from PHP 8.0, so two
    // fixes of the same age keep the order they were sent in).
    usort($items, fn($a, $b) => $ageOf($b) <=> $ageOf($a));
    $results = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            $results[] = ['ok' => false, 'error' => 'Malformed fix'];
            continue;
        }
        $accuracy = (isset($item['accuracy']) && is_numeric($item['accuracy']))
            ? min((float) $item['accuracy'], 5000.0)
            : null;
        // Reject, not clamp: see ping-location.php for why a battery value
        // outside 0-100 is dropped rather than capped.
        $rawBattery = $item['battery_level'] ?? null;
        $battery = (is_numeric($rawBattery) && (int) $rawBattery >= 0 && (int) $rawBattery <= 100)
            ? (int) $rawBattery
            : null;
        $results[] = recordVolunteerPing(
            $user, $shiftId,
            (float) ($item['lat'] ?? 0), (float) ($item['lng'] ?? 0),
            $accuracy, $battery,
            ($item['source'] ?? '') === 'manual' ? 'manual' : 'auto',
            'browser',
            parseFixAgeMs($item['fix_age_ms'] ?? null),
            false,
            parseSpeedMps($item['speed'] ?? null)
        );
    }
    return $results;
}

/**
 * Count a refused fix for the GPS quality report. The refused position is
 * never stored — that is what refusing it means — so without this nothing
 * could ever say that one phone was turned away forty times and another
 * never. Best-effort: a missing table (before migration 163) or a lock must
 * never turn a refusal into an error.
 *
 * v3.338.0: with $fix, the refusal is also kept on its own in
 * volunteer_ping_refusal_log — when the fix was taken, where, how accurate
 * the phone said it was. A count cannot say WHEN, so a gap in a trail could
 * not be told apart from a phone that sent nothing (the 27/09/2026 Almyros
 * gorge walk: 14 minutes of movement without a position, and no way to know
 * which it was). $fix = ['lat','lng','acc','via','speed','gnss','age_s',
 * 'implied_kmh'], any of them null.
 */
function recordVolunteerPingRefusal(int $missionId, int $userId, string $reason, ?array $fix = null): void {
    try {
        dbExecute(
            "INSERT INTO volunteer_ping_refusals (mission_id, user_id, reason, refused_count, last_refused_at)
             VALUES (?, ?, ?, 1, NOW())
             ON DUPLICATE KEY UPDATE refused_count = refused_count + 1, last_refused_at = NOW()",
            [$missionId, $userId, $reason]
        );
    } catch (Exception $e) {
        // Non-critical.
    }
    if ($fix === null) {
        return;
    }
    // Clamped to what the columns hold, so an absurd reading (a jump across
    // the world in one second) is still logged rather than lost to a range
    // error in strict mode.
    $clamp = fn($v, float $max) => $v === null ? null : min((float) $v, $max);
    try {
        dbExecute(
            "INSERT INTO volunteer_ping_refusal_log
                    (mission_id, user_id, reason, via, lat, lng, accuracy_m, speed_mps, implied_kmh, gnss_used, gnss_cn0, fix_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
            [$missionId, $userId, $reason,
             in_array($fix['via'] ?? null, ['browser', 'native'], true) ? $fix['via'] : null,
             $fix['lat'] ?? null, $fix['lng'] ?? null,
             $clamp($fix['acc'] ?? null, 999999.0), $clamp($fix['speed'] ?? null, 9999.0),
             $clamp($fix['implied_kmh'] ?? null, 9999999.0),
             $fix['gnss']['used'] ?? null, $fix['gnss']['cn0'] ?? null,
             max(0, (int) ($fix['age_s'] ?? 0))]
        );
    } catch (Exception $e) {
        // Non-critical, and absent before migration 171.
    }
}

/**
 * A client's reported accuracy radius (metres) for a position it attached to
 * an SOS, a photo, an incident or a voice message. Null when absent or not a
 * positive number — "not reported" must never read as "perfectly accurate".
 * Capped at 5 km, the same ceiling the ping endpoints apply, and never kept
 * without the coordinates it describes.
 */
function parseAccuracyMeters($raw, ?float $lat): ?float {
    if ($lat === null || $raw === null || $raw === '' || !is_numeric($raw) || (float) $raw <= 0) {
        return null;
    }
    return round(min((float) $raw, 5000.0), 2);
}

/**
 * The four things a browser's Geolocation API can fail with, keyed by the
 * PositionError code it reports. Spelled out once, server-side, because the
 * client is not trusted to name them: anything else that arrives is stored as
 * 'unknown' rather than rejected, since "their phone failed and we could not
 * tell how" is still worth more to a coordinator than silence.
 */
function volunteerGpsErrorFromCode(int $code): string {
    return [1 => 'denied', 2 => 'unavailable', 3 => 'timeout'][$code] ?? 'unknown';
}

/**
 * Record why a volunteer's device stopped producing positions. Writes onto
 * their Action Room participation row — the absence of a ping is exactly what
 * this explains, so there is no volunteer_pings row to hang it on, and
 * (mission_id, user_id) is already the scope of the question.
 *
 * Returns false when they do not take part in this mission's Action Room,
 * which is the same gate recordVolunteerPing() applies: somebody who is not
 * being tracked has no GPS failure worth reporting, and letting the row be
 * written anyway would put a red warning on a roster line that is deliberately
 * blank.
 */
function recordVolunteerGpsError(int $missionId, int $userId, int $code): bool {
    return recordVolunteerGpsErrorReason($missionId, $userId, volunteerGpsErrorFromCode($code));
}

/**
 * The same thing by reason rather than by PositionError code, for the cases
 * the device never reported as an error at all.
 *
 * Those are the ones that need it most. A phone set to "approximate location"
 * does not fail — it succeeds and hands back a fix that is a kilometre wide,
 * which the accuracy gate then refuses on every single ping. Without this the
 * volunteer's roster line would simply go quiet, indistinguishable from
 * somebody resting, while their screen told them to walk into the open, which
 * would not have helped: the fault is the permission, not the sky.
 *
 * An unknown reason is stored as 'unknown' rather than refused, same as the
 * code path — the enum is what the database will accept, and a value it has
 * never heard of would throw away the report instead of the label.
 */
function recordVolunteerGpsErrorReason(int $missionId, int $userId, string $reason): bool {
    if (!isActionRoomParticipant($missionId, $userId)) {
        return false;
    }
    if (!in_array($reason, VOLUNTEER_GPS_ERROR_REASONS, true)) {
        $reason = 'unknown';
    }
    // A less specific reason never overwrites a recent more specific one
    // (VOLUNTEER_GPS_REASON_TIERS). With the phone's location switched off,
    // the page's own capture keeps reporting "no position" or "denied" — true,
    // but the RESULT of the switch, and letting it win made the roster flip
    // between the cause and the symptom every cadence and settle on the less
    // useful one (seen on the emulator: the app's "location off" replaced by
    // the page's "denied" 40 seconds later). Five minutes is longer than the
    // Android service's repeat (VopsGpsHealth.REPORT_REPEAT_MS, 4 minutes), so
    // a cause that still holds is refreshed before it can lapse, and one that
    // has been fixed stops blocking soon after. Any accepted fix clears either
    // at once (clearVolunteerGpsError()).
    $tier = VOLUNTEER_GPS_REASON_TIERS[$reason];
    $higher = array_keys(array_filter(VOLUNTEER_GPS_REASON_TIERS, fn($t) => $t > $tier));
    if ($higher) {
        $placeholders = implode(',', array_fill(0, count($higher), '?'));
        dbExecute(
            "UPDATE mission_action_room_participants
                SET last_gps_error = ?, last_gps_error_at = NOW()
              WHERE mission_id = ? AND user_id = ?
                -- IS NOT NULL first: with no flag stored, NULL IN (...) is
                -- NULL, NOT NULL is NULL, and the row would never be written.
                AND NOT (last_gps_error IS NOT NULL
                         AND last_gps_error IN ($placeholders)
                         AND last_gps_error_at > DATE_SUB(NOW(), INTERVAL 5 MINUTE))",
            array_merge([$reason, $missionId, $userId], $higher)
        );
        // Received either way; when the more specific reason was kept, the
        // roster already says more than this report would have.
        return true;
    }
    return (bool) dbExecute(
        "UPDATE mission_action_room_participants
            SET last_gps_error = ?, last_gps_error_at = NOW()
          WHERE mission_id = ? AND user_id = ?",
        [$reason, $missionId, $userId]
    );
}

/**
 * Drop a volunteer's outstanding GPS failure. Called from the ping write path
 * the moment a fix does arrive, so the warning can never outlive the problem
 * it describes — somebody who stepped out of a gorge must not still be flagged
 * as unreachable an hour later.
 *
 * The `IS NOT NULL` is what keeps this cheap enough to run on every single
 * ping: MySQL finds the row by primary key and writes nothing at all in the
 * overwhelmingly common case where there was no error to clear.
 */
function clearVolunteerGpsError(int $missionId, int $userId): void {
    dbExecute(
        "UPDATE mission_action_room_participants
            SET last_gps_error = NULL, last_gps_error_at = NULL
          WHERE mission_id = ? AND user_id = ? AND last_gps_error IS NOT NULL",
        [$missionId, $userId]
    );
}

/**
 * Who an Action Room notification may go to: approved on the mission AND
 * taking part in the Action Room, optionally narrowed to one team and always
 * minus the person who caused the event.
 *
 * The one resolver for "notify the field", replacing five near-identical
 * copies of the same SELECT (dispatch points and areas, sector assignment,
 * sector status change, points of interest) which each had to learn the GPS
 * tick separately. Deliberately NOT shift-time-scoped: unlike an order, these
 * are informational and the callers never scoped them that way either —
 * changing that here would quietly alter who hears about a hazard.
 */
function actionRoomNotifyRecipientIds(int $missionId, ?int $teamId = null, int $excludeUserId = 0): array {
    $sql = "SELECT DISTINCT pr.volunteer_id AS user_id
            FROM participation_requests pr
            JOIN shifts s ON s.id = pr.shift_id
            JOIN mission_action_room_participants arp
                 ON arp.mission_id = s.mission_id AND arp.user_id = pr.volunteer_id
            WHERE s.mission_id = ? AND pr.status = ?";
    $params = [$missionId, PARTICIPATION_APPROVED];
    if ($teamId) {
        $sql .= " AND pr.volunteer_id IN (SELECT user_id FROM mission_team_members WHERE team_id = ?)";
        $params[] = $teamId;
    }
    $ids = array_map('intval', array_column(dbFetchAll($sql, $params), 'user_id'));
    return array_values(array_diff($ids, array_filter([$excludeUserId])));
}

/**
 * Apply a set of GPS ticks to a team: every member this save names is set to
 * exactly what its checkbox said. Deliberately scoped to the members being
 * saved — dropping somebody from a team does NOT untick them, because a
 * volunteer moved out of a team is usually being moved INTO another one in
 * the same breath, and losing their position mid-move is the one thing the
 * single-save team move (v3.248.0) exists to prevent. Untick is always an
 * explicit act, either here or on the participants card.
 *
 * Returns the ids whose state actually changed, for the audit line.
 */
function applyTeamActionRoomTicks(int $missionId, array $memberIds, array $tickedIds, int $byUserId): array {
    $changed = [];
    foreach ($memberIds as $memberId) {
        $memberId = (int) $memberId;
        if (setActionRoomParticipation($missionId, $memberId, in_array($memberId, $tickedIds, true), $byUserId)) {
            $changed[] = $memberId;
        }
    }
    return $changed;
}

/**
 * External/guest accounts (users.is_external) are locked to Action Room for
 * only the mission(s) an admin has approved them on — this is that scope,
 * derived from the same participation_requests rows normal volunteers use
 * (an admin approves them via mission-view.php's "manual_add_volunteer",
 * no separate binding needed). Most-recently-started mission first.
 */
function getExternalGuestMissionIds(int $userId): array {
    $rows = dbFetchAll(
        "SELECT DISTINCT s.mission_id, MAX(s.start_time) as last_start
         FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON m.id = s.mission_id AND m.deleted_at IS NULL
         WHERE pr.volunteer_id = ? AND pr.status = ?
         GROUP BY s.mission_id
         ORDER BY last_start DESC",
        [$userId, PARTICIPATION_APPROVED]
    );
    return array_map('intval', array_column($rows, 'mission_id'));
}

/**
 * The missions getExternalGuestMissionIds() returns that are LIVE right now:
 * open and on the Action Room board. That function deliberately lists every
 * mission the guest was ever approved on, because missions.php shows the
 * history — but it is also what bootstrap.php counted to decide whether a guest
 * can be sent straight into the operation, so a partner team that had been on
 * one earlier exercise was never taken to the live one again: it landed on the
 * list and had to find the mission itself, on a phone, in the field.
 */
function getExternalGuestLiveMissionIds(int $userId): array {
    $rows = dbFetchAll(
        "SELECT DISTINCT s.mission_id, MAX(s.start_time) as last_start
         FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON m.id = s.mission_id AND m.deleted_at IS NULL
         WHERE pr.volunteer_id = ? AND pr.status = ? AND m.status = ? AND m.show_in_ops = 1
         GROUP BY s.mission_id
         ORDER BY last_start DESC",
        [$userId, PARTICIPATION_APPROVED, STATUS_OPEN]
    );
    return array_map('intval', array_column($rows, 'mission_id'));
}

/**
 * Where bootstrap.php sends a partner-org guest who asked for a page that is
 * not theirs. Exactly one live mission: straight into it. Several live: the
 * list, because choosing for them would be a guess. None live: the one mission
 * they have, if they have only one (war-room.php then explains it has ended),
 * and the list otherwise. Pure, so the rule can be tested without a request.
 */
function externalGuestLandingUrl(array $allMissionIds, array $liveMissionIds): string {
    if (count($liveMissionIds) === 1) {
        return 'war-room.php?id=' . (int) $liveMissionIds[0];
    }
    if (count($liveMissionIds) === 0 && count($allMissionIds) === 1) {
        return 'war-room.php?id=' . (int) $allMissionIds[0];
    }
    return 'missions.php';
}

/**
 * Whether a mission visitor's one mission still lets them in: open, and not
 * deleted. bootstrap.php signs a visitor out and deletes the account when this
 * is false. It used to read missions.status alone, so a deleted mission whose
 * status was still OPEN kept the visitor signed in, with nothing to show them.
 */
function missionVisitorMissionIsOpen(int $missionId): bool {
    if ($missionId <= 0) {
        return false;
    }
    return dbFetchValue("SELECT status FROM missions WHERE id = ? AND deleted_at IS NULL", [$missionId]) === STATUS_OPEN;
}

/**
 * Records a volunteer's attendance from the shift's QR code (checkin.php):
 * present, the shift's own hours, confirmed now by the volunteer themselves.
 * It only ever fills an EMPTY confirmation — the WHERE clause, not a read made
 * beforehand, is what makes a second scan, or a scan racing the shift leader's
 * own attendance check, change nothing instead of overwriting an absence an
 * administrator marked. True when this call recorded it.
 */
function recordQrCheckin(int $participationId, int $userId): bool {
    return dbExecute(
        "UPDATE participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         SET pr.attended = 1,
             pr.actual_hours = COALESCE(pr.actual_hours, ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
             pr.actual_start_time = COALESCE(pr.actual_start_time, TIME(s.start_time)),
             pr.actual_end_time = COALESCE(pr.actual_end_time, TIME(s.end_time)),
             pr.attendance_confirmed_at = NOW(),
             pr.attendance_confirmed_by = ?,
             pr.updated_at = NOW()
         WHERE pr.id = ? AND pr.attendance_confirmed_at IS NULL",
        [$userId, $participationId]
    ) > 0;
}

/**
 * For a mission-level QR scan (one code for every shift of the mission,
 * checkin.php): which of the mission's shifts the scanning volunteer should
 * be checked into, among the ones they are APPROVED on. Prefers a shift
 * currently in progress; failing that, among shifts not yet confirmed, the
 * one closest in time to now; if every shift is already confirmed, the
 * overall closest. Null when the volunteer is approved on none of them.
 */
function pickMissionShiftForCheckin(int $missionId, int $userId): ?array {
    $candidates = dbFetchAll(
        "SELECT s.id, s.start_time, s.end_time, pr.attendance_confirmed_at
         FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?
         ORDER BY s.start_time ASC",
        [$missionId, $userId, PARTICIPATION_APPROVED]
    );
    if (!$candidates) {
        return null;
    }

    $now = time();
    $pending = array_values(array_filter($candidates, fn($c) => empty($c['attendance_confirmed_at'])));
    $pool = $pending ?: $candidates;

    foreach ($pool as $c) {
        if (strtotime($c['start_time']) <= $now && $now <= strtotime($c['end_time'])) {
            return $c;
        }
    }
    usort($pool, fn($a, $b) => abs(strtotime($a['start_time']) - $now) <=> abs(strtotime($b['start_time']) - $now));
    return $pool[0];
}

/**
 * For a mission-level QR Συμμετοχής scan (mission-join.php): which shift of
 * the mission to sign the scanning volunteer up for, among the ones they have
 * no active (PENDING/APPROVED) participation on yet. Prefers a shift
 * currently in progress with room left; failing that, among shifts with room,
 * the one closest in time to now; if none has room, the overall closest (the
 * join still happens — recordQrJoin leaves it PENDING instead of approving
 * it). The returned row carries 'has_room'. Null when the volunteer already
 * has an active participation on every shift of the mission, or it has none.
 */
function pickMissionShiftForJoin(int $missionId, int $userId): ?array {
    $candidates = dbFetchAll(
        "SELECT s.id, s.start_time, s.end_time, s.max_volunteers,
                (SELECT COUNT(*) FROM participation_requests pr2
                 WHERE pr2.shift_id = s.id AND pr2.status = ?) AS approved_count
         FROM shifts s
         WHERE s.mission_id = ?
           AND NOT EXISTS (
               SELECT 1 FROM participation_requests pr
               WHERE pr.shift_id = s.id AND pr.volunteer_id = ? AND pr.status IN (?, ?)
           )
         ORDER BY s.start_time ASC",
        [PARTICIPATION_APPROVED, $missionId, $userId, PARTICIPATION_PENDING, PARTICIPATION_APPROVED]
    );
    if (!$candidates) {
        return null;
    }

    $now = time();
    $withRoom = array_values(array_filter($candidates, fn($c) => (int) $c['approved_count'] < (int) $c['max_volunteers']));
    $pool = $withRoom ?: $candidates;

    $best = null;
    foreach ($pool as $c) {
        if (strtotime($c['start_time']) <= $now && $now <= strtotime($c['end_time'])) {
            $best = $c;
            break;
        }
    }
    if (!$best) {
        usort($pool, fn($a, $b) => abs(strtotime($a['start_time']) - $now) <=> abs(strtotime($b['start_time']) - $now));
        $best = $pool[0];
    }
    $best['has_room'] = (int) $best['approved_count'] < (int) $best['max_volunteers'];
    return $best;
}

/**
 * Records a volunteer's self sign-up from the mission's QR Συμμετοχής
 * (mission-join.php): a participation request on the given shift, approved
 * on the spot (decided_by/decided_at set to the volunteer's own scan) when
 * $hasRoom, left PENDING for an admin otherwise — same two states a manual
 * apply + admin approval would reach, just in one step. A shift and
 * volunteer have at most one row between them (unique_participation), so a
 * REJECTED/CANCELED leftover from an earlier round is reactivated in place —
 * same idiom mission-view.php's manual_add_volunteer uses — rather than
 * inserted again. False only means the volunteer already had an active
 * (PENDING/APPROVED) participation on this shift — a race with another
 * tab/scan, or they joined some other way first.
 */
function recordQrJoin(int $shiftId, int $userId, bool $hasRoom): array {
    $existing = dbFetchOne(
        "SELECT id, status FROM participation_requests WHERE shift_id = ? AND volunteer_id = ?",
        [$shiftId, $userId]
    );
    if ($existing && in_array($existing['status'], [PARTICIPATION_PENDING, PARTICIPATION_APPROVED], true)) {
        return ['created' => false, 'status' => null, 'id' => null];
    }

    $status = $hasRoom ? PARTICIPATION_APPROVED : PARTICIPATION_PENDING;
    $decidedBy = $status === PARTICIPATION_APPROVED ? $userId : null;
    $decidedAt = $status === PARTICIPATION_APPROVED ? date('Y-m-d H:i:s') : null;

    if ($existing) {
        dbExecute(
            "UPDATE participation_requests
             SET status = ?, rejection_reason = NULL, decided_by = ?, decided_at = ?, updated_at = NOW()
             WHERE id = ?",
            [$status, $decidedBy, $decidedAt, $existing['id']]
        );
        $prId = (int) $existing['id'];
    } else {
        $prId = (int) dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status, decided_by, decided_at, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, NOW(), NOW())",
            [$shiftId, $userId, $status, $decidedBy, $decidedAt]
        );
    }
    return ['created' => true, 'status' => $status, 'id' => $prId];
}

/**
 * Records an attendance an administrator marks by hand ("Παρουσία" on the shift
 * page, the operations dashboard's quick mark): present, the hours given or else
 * the shift's own, confirmed now by the administrator. It stamps the confirmation
 * the same way the attendance page and the QR scan do. Without that stamp the
 * dashboard went on counting the volunteer as "χωρίς επιβεβαίωση", the shift page
 * showed no «Έλεγχος παρουσίας» time, and a later QR scan overwrote the entry as
 * if the volunteer had checked in themselves. The shift id is part of the lookup,
 * so a forged participation id from another shift changes nothing, and only an
 * APPROVED sign-up can be marked. True when this call changed a row.
 */
function recordManualAttendance(int $participationId, int $shiftId, int $adminId, ?float $hours = null): bool {
    return dbExecute(
        "UPDATE participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         SET pr.attended = 1,
             pr.actual_hours = COALESCE(?, ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
             pr.attendance_confirmed_at = NOW(),
             pr.attendance_confirmed_by = ?,
             pr.updated_at = NOW()
         WHERE pr.id = ? AND pr.shift_id = ? AND pr.status = ?",
        [$hours, $adminId, $participationId, $shiftId, PARTICIPATION_APPROVED]
    ) > 0;
}

/**
 * The people a mission's participation certificates can go to: every active
 * user, the mission's own approved participants first, and among those the ones
 * whose attendance is recorded (attended = 1: the QR scan or an administrator's
 * attendance check) before the ones who were only approved. `is_participant` is
 * the approved sign-up; `has_checked_in` is the recorded presence. The page used
 * to show one «Συμμετείχε» badge for the first, so somebody approved who never
 * turned up looked the same as somebody who did.
 */
function missionCertificatePickList(int $missionId): array {
    return dbFetchAll(
        "SELECT u.id, u.name, u.email, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                (mp.volunteer_id IS NOT NULL) AS is_participant,
                COALESCE(mp.checked_in, 0) AS has_checked_in
         FROM users u
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN (
             SELECT pr.volunteer_id, MAX(pr.attended = 1) AS checked_in
             FROM participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             WHERE s.mission_id = ? AND pr.status = ?
             GROUP BY pr.volunteer_id
         ) mp ON mp.volunteer_id = u.id
         WHERE u.is_active = 1
         ORDER BY has_checked_in DESC, is_participant DESC, u.name",
        [$missionId, PARTICIPATION_APPROVED]
    );
}

/**
 * The shift a QR visitor is approved on when they register: the one running
 * now, else the next to start, else the one that started last. visitor-join.php
 * used to take the latest-starting shift unconditionally, which on a mission
 * with a second shift later in the day put the visitor on a shift that had not
 * begun — and "everybody on duty" (activeMissionRecipientIds()) is defined by
 * the shift window, so every broadcast and request skipped them until then.
 * $now is a parameter so a test does not depend on the clock.
 */
function missionVisitorShiftId(int $missionId, ?string $now = null): ?int {
    $now = $now ?? date('Y-m-d H:i:s');
    $id = dbFetchValue(
        "SELECT id FROM shifts WHERE mission_id = ?
         ORDER BY (start_time <= ? AND end_time > ?) DESC,
                  (start_time > ?) DESC,
                  CASE WHEN start_time > ? THEN start_time END ASC,
                  start_time DESC,
                  id DESC
         LIMIT 1",
        [$missionId, $now, $now, $now, $now]
    );
    return $id ? (int) $id : null;
}

/**
 * Takes a mission visitor off the operation. Signing the account out is not
 * the same as removing the person: the participation, the GPS tick and the team
 * place all stayed, so a removed visitor kept filling the roster and every
 * recipient list, and every order sent afterwards waited on somebody who could
 * no longer answer. Orders they had already answered stay as history; the ones
 * they had not are taken off, so the acknowledgement panel and the assistant
 * stop waiting for them. A team they led is left without a leader — a state the
 * schema allows (leader_id is SET NULL when the user goes) — rather than handing
 * the lead to whoever is next on the list, which is command's decision.
 * Returns false when $visitorId is not a visitor of this mission.
 */
function removeMissionVisitor(int $missionId, int $visitorId, int $byUserId): bool {
    $affected = dbExecute(
        "UPDATE users SET deleted_at = NOW(), deleted_by = ?, is_active = 0, updated_at = NOW()
         WHERE id = ? AND is_mission_visitor = 1 AND mission_visitor_mission_id = ?",
        [$byUserId, $visitorId, $missionId]
    );
    if (!$affected) {
        return false;
    }
    dbExecute(
        "UPDATE participation_requests pr
           JOIN shifts s ON s.id = pr.shift_id
            SET pr.status = ?, pr.updated_at = NOW()
          WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status IN (?, ?)",
        [PARTICIPATION_CANCELED_BY_ADMIN, $missionId, $visitorId, PARTICIPATION_PENDING, PARTICIPATION_APPROVED]
    );
    dbExecute("UPDATE mission_teams SET leader_id = NULL, updated_at = NOW() WHERE mission_id = ? AND leader_id = ?", [$missionId, $visitorId]);
    dbExecute("DELETE FROM mission_team_members WHERE mission_id = ? AND user_id = ?", [$missionId, $visitorId]);
    setActionRoomParticipation($missionId, $visitorId, false, $byUserId);
    dbExecute(
        "DELETE r FROM mission_order_recipients r
           JOIN mission_orders o ON o.id = r.order_id
          WHERE o.mission_id = ? AND r.user_id = ? AND r.acknowledged_at IS NULL",
        [$missionId, $visitorId]
    );
    return true;
}

/**
 * Where war-room.php sends somebody it will not open the Action Room for, and
 * whether that person must be signed out on the way. $default is where anyone
 * else goes; a mission visitor cannot be sent there. bootstrap.php allows a
 * visitor exactly the Action Room's own scripts and answers anything else with
 * a redirect back to war-room.php, so "to the dashboard" or "to the mission
 * page" from war-room.php was a loop the browser gave up on with
 * ERR_TOO_MANY_REDIRECTS — after a mission was taken off the board, or the
 * visitor was taken off its roster, the visitor had nowhere to go at all.
 * They are signed out and shown the page that says why instead. $reason is
 * 'ended' (the mission is gone or closed), 'paused' (open but off the board) or
 * 'removed' (no longer on the roster). Pure; returns [url, signOut].
 */
function actionRoomRefusalExit(string $reason, string $default, bool $isMissionVisitor): array {
    if (!$isMissionVisitor) {
        return [$default, false];
    }
    $code = in_array($reason, ['paused', 'removed'], true) ? $reason : '1';
    return ['visitor-join.php?ended=' . $code, true];
}

/**
 * War Room: every approved participant of $missionId who is on shift RIGHT NOW
 * and takes part in the Action Room — what "a volunteer this order can actually
 * reach" means everywhere, and deliberately the ONE definition of it (moved here
 * from war-room.php so it can be tested). The two broadcasts (global_message /
 * end_mission_broadcast) used to run their own query without the shift-time
 * clause, so they went to every approved participant of the whole mission —
 * including tomorrow's shift and yesterday's. Those people cannot acknowledge
 * an order they were never on duty for, which left their
 * mission_order_recipients rows NULL forever and kept the coordinator's «Τι μου
 * ξέφυγε» panel permanently showing an obligation that nobody could ever clear.
 *
 * The same argument is why the GPS tick is joined in here and not bolted onto
 * each caller: a volunteer without it has no Action Room on their phone to
 * receive the order in. And it is why an account that has been switched off or
 * deleted is left out: it can never answer either.
 */
function activeMissionRecipientIds(int $missionId): array {
    $activeRecipients = dbFetchAll(
        "SELECT DISTINCT pr.volunteer_id
         FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         JOIN users u ON u.id = pr.volunteer_id AND u.is_active = 1 AND u.deleted_at IS NULL
         JOIN mission_action_room_participants arp
              ON arp.mission_id = s.mission_id AND arp.user_id = pr.volunteer_id
         WHERE s.mission_id = ? AND pr.status = ?
           AND s.start_time <= NOW() AND s.end_time > NOW()",
        [$missionId, PARTICIPATION_APPROVED]
    );
    return array_map('intval', array_column($activeRecipients, 'volunteer_id'));
}

// Team color palette, same index basis as war-room.php's own MISSION_TEAM_CODENAMES
// (team N gets codename[N % 26] and color[N % 8] — colors cycle every 8 teams
// since a colorblind-safe categorical palette only stays distinguishable up to
// ~8 slots; ordering was picked, and validated with the dataviz skill's
// scripts/validate_palette.js, to lead with red for Alpha / green for Bravo as
// requested, then fill the rest by worst-adjacent-pair CVD separation).
// Moved here from war-room.php once loadMissionDispatchesForUser() below also
// needed the same [bg, fg] pair, for the dispatch map's permanent team-label
// pills — same palette team badges/pins/trail lines already use.
if (!defined('MISSION_TEAM_COLORS')) {
    define('MISSION_TEAM_COLORS', ['#e34948','#008300','#4a3aa7','#eda100','#2a78d6','#e87ba4','#1baf7a','#eb6834']);
}
if (!defined('MISSION_TEAM_COLOR_TEXT')) {
    define('MISSION_TEAM_COLOR_TEXT', ['#008300' => '#fff', '#4a3aa7' => '#fff']);
}
/** Returns [background, text] hex pair for a team badge; null color falls back to the old bg-dark look. */
function teamBadgeColors(?string $color): array {
    if (!$color) return ['#212529', '#fff'];
    return [$color, MISSION_TEAM_COLOR_TEXT[$color] ?? '#000'];
}

/**
 * <img> for a real flag graphic — deliberately never an emoji and never a
 * bare "GR"/"GB" text code: Windows/Chrome renders flag emoji as literal
 * two-letter text instead of a picture, which is the whole reason this
 * exists. Self-hosted SVGs under assets/flags/{code}.svg (sourced from the
 * MIT-licensed lipis/flag-icons project), not a CDN. Returns '' if there's
 * no code to show.
 */
function flagHtml(?string $countryCode): string {
    if (!$countryCode || !preg_match('/^[A-Za-z]{2}$/', $countryCode)) {
        return '';
    }
    $cc = strtolower($countryCode);
    return '<img class="flag-icon" src="' . BASE_URL . '/assets/flags/' . $cc . '.svg" alt="">';
}

/**
 * Which row of mission_dispatch_progress a person's «Ξεκινάω / Έφτασα /
 * Ολοκληρώθηκε» belongs to. A dispatch moves as a team — the first member to
 * press moves the whole team on, same as sectors and routes — so it is the
 * team, and only a volunteer with no team counts on their own.
 */
function dispatchProgressScopeKey(?int $teamId, int $userId): string {
    return $teamId ? 't' . $teamId : 'u' . $userId;
}

/**
 * Keep a record of a dispatch command takes back (v3.364.1). Deleting the
 * dispatch removes its rows, and the activity timeline is built from those rows,
 * so without this a withdrawal left nothing: not that it was taken back, and not
 * even that it had been sent. Call it BEFORE the DELETE.
 */
function logDispatchWithdrawal(int $dispatchId, int $missionId, int $userId): void {
    $row = dbFetchOne(
        "SELECT type, label, team_id, created_at, created_by FROM mission_dispatch_points WHERE id = ? AND mission_id = ?",
        [$dispatchId, $missionId]
    );
    if (!$row) {
        return;
    }
    dbInsert(
        "INSERT INTO mission_dispatch_withdrawals (mission_id, dispatch_type, label, team_id, sent_at, sent_by, withdrawn_at, withdrawn_by)
         VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)",
        [$missionId, $row['type'], $row['label'], $row['team_id'], $row['created_at'], $row['created_by'], $userId]
    );
}

/**
 * Records one team step on a dispatch and returns the steps THIS call was the
 * first to record, in order — e.g. ['depart', 'arrive'] when a team pressed
 * «Έφτασα» without ever pressing «Ξεκινάω». Earlier steps are backfilled rather
 * than refused (the same choice Route Orders make): a team that forgot the
 * first button has still arrived.
 *
 * Each step is one conditional UPDATE, so of two members pressing together
 * exactly one gets the row back — which is what keeps the coordinator from
 * hearing the same arrival once per member.
 *
 * @param string $step 'depart' | 'arrive' | 'complete'
 */
function recordDispatchProgress(int $dispatchId, ?int $teamId, int $userId, string $step): array {
    $scopeKey = dispatchProgressScopeKey($teamId, $userId);
    dbExecute(
        "INSERT IGNORE INTO mission_dispatch_progress (dispatch_id, team_id, scope_key) VALUES (?, ?, ?)",
        [$dispatchId, $teamId, $scopeKey]
    );
    $columns = ['depart' => 'departed', 'arrive' => 'arrived', 'complete' => 'completed'];
    $recorded = [];
    foreach ($columns as $name => $column) {
        $changed = dbExecute(
            "UPDATE mission_dispatch_progress SET {$column}_at = NOW(), {$column}_by = ?
             WHERE dispatch_id = ? AND scope_key = ? AND {$column}_at IS NULL",
            [$userId, $dispatchId, $scopeKey]
        );
        if ($changed) {
            $recorded[] = $name;
        }
        if ($name === $step) {
            break;
        }
    }
    // A team that has finished its order may be the one a waiting phase of the scenario was waiting for (v3.461.0): this is the
    // only place a point's «Ολοκληρώθηκε» is written, so every way of pressing it (the page, the app's button) comes through here.
    // The hook never gets in the way of the completion itself.
    if (in_array('complete', $recorded, true)) {
        $finishedMission = scenarioMissionOfDispatch($dispatchId);
        if ($finishedMission > 0) {
            scenarioAfterOrderFinished($finishedMission);
        }
    }
    return $recorded;
}

/**
 * Every team's depart/arrive/complete for the given dispatches, keyed
 * [dispatch_id][scope_key]. Times are 'H:i' for display and raw for sorting.
 */
function loadDispatchProgress(array $dispatchIds): array {
    if (empty($dispatchIds)) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($dispatchIds), '?'));
    $rows = dbFetchAll(
        "SELECT p.dispatch_id, p.team_id, p.scope_key, p.departed_at, p.arrived_at, p.completed_at, p.completed_note,
                mt.codename, mt.team_number, su.name AS solo_name
         FROM mission_dispatch_progress p
         LEFT JOIN mission_teams mt ON mt.id = p.team_id
         LEFT JOIN users su ON p.scope_key LIKE 'u%' AND su.id = CAST(SUBSTRING(p.scope_key, 2) AS UNSIGNED)
         WHERE p.dispatch_id IN ($placeholders)
         ORDER BY p.id",
        $dispatchIds
    );
    $hm = fn($ts) => $ts ? date('H:i', strtotime($ts)) : null;
    $byDispatch = [];
    foreach ($rows as $row) {
        $byDispatch[(int) $row['dispatch_id']][$row['scope_key']] = [
            'label'     => $row['codename'] !== null ? teamLabel($row['codename'], $row['team_number']) : ($row['solo_name'] ?? '—'),
            'departed'  => $hm($row['departed_at']),
            'arrived'   => $hm($row['arrived_at']),
            'completed' => $hm($row['completed_at']),
            'note'      => $row['completed_note'] !== null && $row['completed_note'] !== '' ? $row['completed_note'] : null,
            'arrived_raw' => $row['arrived_at'],
            // When the team finished, as a unix time: the live map fades an order a few
            // minutes after this (v3.439.0), counted by the browser against its own clock,
            // so nothing in the payload may slide with the time of the request.
            'completed_ts' => $row['completed_at'] ? (int) strtotime($row['completed_at']) : null,
            // The same for the first two steps (v3.441.0): the time machine of «Πορεία Ομάδων»
            // shows an order as it stood at a moment of the past, step by step.
            'departed_ts' => $row['departed_at'] ? (int) strtotime($row['departed_at']) : null,
            'arrived_ts'  => $row['arrived_at'] ? (int) strtotime($row['arrived_at']) : null,
        ];
    }
    return $byDispatch;
}

/**
 * The teams an order sent to EVERY team waits for (v3.442.0), as progress scope keys ('t<id>'): every team
 * of the mission that has at least one member (an empty team cannot finish anything). Such an order is
 * finished when all of them have; until then it stays live with how many have («2/3»), and a team that
 * said «Δεν μπορώ» keeps it live as well, since that is still something to act on.
 *
 * @return string[]
 */
function missionBroadcastScopes(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT mt.id FROM mission_teams mt
         WHERE mt.mission_id = ?
           AND EXISTS (SELECT 1 FROM mission_team_members m WHERE m.team_id = mt.id)
         ORDER BY mt.id",
        [$missionId]
    );
    return array_map(fn($r) => 't' . (int) $r['id'], $rows);
}

/**
 * How an order sent to every team stands: the scopes it waits for, how many of them have finished it,
 * and - only once ALL have - the moment the last one did.
 *
 * @param string[] $scopes missionBroadcastScopes()
 * @param array    $progress one dispatch's lines from loadDispatchProgress(), keyed by scope
 * @return array{done: int, ts: ?int, display: ?string}
 */
function broadcastFinish(array $scopes, array $progress): array {
    $done = 0;
    $last = null;
    $lastDisplay = null;
    foreach ($scopes as $scope) {
        $ts = $progress[$scope]['completed_ts'] ?? null;
        if (!$ts) {
            continue;
        }
        $done++;
        if ($last === null || $ts >= $last) {
            $last = $ts;
            $lastDisplay = $progress[$scope]['completed'] ?? null;
        }
    }
    $all = $scopes !== [] && $done === count($scopes);
    return ['done' => $done, 'ts' => $all ? $last : null, 'display' => $all ? $lastDisplay : null];
}

/**
 * War Room: load dispatch points/areas visible to $userId, each augmented with
 * its receipt (mission_dispatch_receipts, "Ελήφθη") and arrival (mission_dispatch_acks,
 * "Άφιξη") acknowledgements — shared by war-room.php (live map, twice) and
 * mission-dispatch.php (AJAX poll) so all three stay in sync.
 *
 * Since v3.325.0 it also carries the team's own progress (Ξεκινάω → Έφτασα →
 * Ολοκληρώθηκε, see recordDispatchProgress). Arrival is a TEAM fact now: once
 * one member has reported it, nobody else on that team is offered the button.
 * A dispatch from before that release has arrivals in mission_dispatch_acks
 * but no progress row; those still count as the team having arrived.
 */
function loadMissionDispatchesForUser(int $missionId, int $userId, bool $canManageWarRoom, bool $isApprovedParticipant): array {
    $rows = dbFetchAll(
        "SELECT d.id, d.team_id, d.type, d.geo, d.label, d.ring_index, d.incident_id, d.map_point_id, d.travel_mode, d.created_at, mt.codename, mt.team_number, mt.color
         FROM mission_dispatch_points d
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         WHERE d.mission_id = ?
           AND (d.team_id IS NULL OR ? = 1 OR d.team_id IN (
                SELECT team_id FROM mission_team_members WHERE user_id = ?
           ))
         ORDER BY d.created_at",
        [$missionId, $canManageWarRoom ? 1 : 0, $userId]
    );
    if (empty($rows)) {
        return [];
    }

    $dispatchIds = array_map('intval', array_column($rows, 'id'));
    $placeholders = implode(',', array_fill(0, count($dispatchIds), '?'));
    $ackRows = dbFetchAll(
        "SELECT a.dispatch_id, a.team_id, a.user_id, a.created_at, u.name AS user_name,
                u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                mt.codename, mt.team_number
         FROM mission_dispatch_acks a
         JOIN users u ON u.id = a.user_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN mission_teams mt ON mt.id = a.team_id
         WHERE a.dispatch_id IN ($placeholders)
         ORDER BY a.created_at",
        $dispatchIds
    );
    $acksByDispatch = [];
    foreach ($ackRows as $ack) {
        [$homeBg, $homeFg] = teamBadgeColors($ack['home_team_color']);
        $acksByDispatch[(int) $ack['dispatch_id']][] = [
            'team_label'         => $ack['team_id'] ? teamLabel($ack['codename'], $ack['team_number']) : null,
            'user_name'          => $ack['user_name'],
            'is_external'        => (bool) $ack['is_external'],
            'guest_org_name'     => $ack['guest_org_name'],
            'home_team_name'     => $ack['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $ack['guest_country_code'],
            'user_id'            => (int) $ack['user_id'],
            'team_id'            => $ack['team_id'] ? (int) $ack['team_id'] : null,
            'time'               => date('H:i', strtotime($ack['created_at'])),
        ];
    }

    $receiptRows = dbFetchAll(
        "SELECT r.dispatch_id, r.user_id, r.created_at
         FROM mission_dispatch_receipts r
         WHERE r.dispatch_id IN ($placeholders)",
        $dispatchIds
    );
    $receiptsByDispatch = [];
    foreach ($receiptRows as $receipt) {
        $receiptsByDispatch[(int) $receipt['dispatch_id']][(int) $receipt['user_id']] = date('H:i', strtotime($receipt['created_at']));
    }

    $myTeamId = getUserTeamIdForMission($missionId, $userId);
    $progressByDispatch = loadDispatchProgress($dispatchIds);
    // Only worked out when some order here goes to every team (v3.442.0).
    $broadcastScopes = array_filter($rows, fn($r) => $r['team_id'] === null) ? missionBroadcastScopes($missionId) : [];
    $myScopeKey = dispatchProgressScopeKey($myTeamId, $userId);
    $declines = loadActiveOrderDeclines($missionId);

    // The casualty a dispatch was sent to (v3.344.0). Everyone this query
    // returned the dispatch to is someone it was sent to (or command), so the
    // name and phone go out unmasked: the team is going to that person and
    // may need to call them. Notes stay command-only, as everywhere else.
    $incidentIds = array_values(array_unique(array_filter(array_map('intval', array_column($rows, 'incident_id')))));
    $incidentsById = [];
    if ($incidentIds) {
        $incidentPlaceholders = implode(',', array_fill(0, count($incidentIds), '?'));
        foreach (dbFetchAll(
            "SELECT id, incident_type, severity, is_unknown_patient, patient_name, estimated_age, gender, phone,
                    resolved_at, outcome, outcome_location
             FROM mission_incidents WHERE id IN ($incidentPlaceholders)",
            $incidentIds
        ) as $incident) {
            $isUnknown = (bool) $incident['is_unknown_patient'];
            $incidentsById[(int) $incident['id']] = [
                'id'                 => (int) $incident['id'],
                'type_label'         => incidentTypeLabel($incident['incident_type']),
                'severity'           => $incident['severity'],
                'severity_label'     => incidentSeverityLabel($incident['severity']),
                'is_unknown_patient' => $isUnknown,
                'patient_name'       => $isUnknown ? null : $incident['patient_name'],
                'phone'              => $isUnknown ? null : $incident['phone'],
                'estimated_age'      => $incident['estimated_age'],
                'gender_label'       => $incident['gender'] ? incidentGenderLabel($incident['gender']) : null,
                'resolved'           => $incident['resolved_at'] !== null,
                'outcome_label'      => $incident['outcome'] ? incidentOutcomeLabel($incident['outcome']) : null,
                'outcome_location'   => $incident['outcome'] === 'transported' ? $incident['outcome_location'] : null,
            ];
        }
    }

    // The training cases staged on these orders, with this volunteer's own state for each (v3.505.0).
    $caseCards = trainingCaseCardsForDispatches($dispatchIds, $userId);

    return array_map(function ($row) use ($canManageWarRoom, $isApprovedParticipant, $userId, $myTeamId, $acksByDispatch, $receiptsByDispatch, $progressByDispatch, $myScopeKey, $declines, $incidentsById, $broadcastScopes, $caseCards) {
        $dispatchId = (int) $row['id'];
        $teamId = $row['team_id'] ? (int) $row['team_id'] : null;
        $acks = $acksByDispatch[$dispatchId] ?? [];
        $eligible = $teamId === null || $teamId === $myTeamId;

        $progress = $progressByDispatch[$dispatchId] ?? [];
        $broadcast = $teamId === null ? broadcastFinish($broadcastScopes, $progress) : ['done' => 0, 'ts' => null, 'display' => null];
        $mine = $progress[$myScopeKey] ?? ['departed' => null, 'arrived' => null, 'completed' => null];
        // My team's arrival. A dispatch from before v3.325.0 has none in the
        // progress table, only per-person rows — any one of those from my team
        // (or from me, with no team) still means we arrived.
        $teamArrived = $mine['arrived'];
        if (!$teamArrived) {
            foreach ($acks as $ack) {
                $sameScope = $myTeamId ? $ack['team_id'] === $myTeamId : $ack['user_id'] === $userId;
                if ($sameScope) {
                    $teamArrived = $ack['time'];
                    break;
                }
            }
        }
        $myReceipt = $receiptsByDispatch[$dispatchId][$userId] ?? null;
        [$teamColorBg, $teamColorFg] = teamBadgeColors($teamId ? $row['color'] : null);
        $geo = json_decode($row['geo'], true);

        // ETA only makes sense for a single point sent to one specific team —
        // a polygon zone has no one destination, and a broadcast to "all
        // teams" (team_id null) has no one team's position to measure from.
        // Nor once that team is there: "ETA ~22 λεπτά" under "έφτασε 21:37"
        // is the pin contradicting itself.
        $targetTeamArrived = $teamId !== null && (
            !empty($progress['t' . $teamId]['arrived'])
            || !empty($progress['t' . $teamId]['completed'])   // finished is more than arrived: no time left to guess (v3.439.0)
            || in_array($teamId, array_column($acks, 'team_id'), true)
        );
        // Nor for a team that said «Δεν μπορώ»: it is not on its way.
        $targetTeamDeclined = $teamId !== null && isset($declines['dispatch:' . $dispatchId]['t' . $teamId]);
        $eta = ($row['type'] === 'point' && $teamId !== null && !$targetTeamArrived && !$targetTeamDeclined)
            ? computeDispatchEta($dispatchId, $teamId, (float) $geo['lat'], (float) $geo['lng'], $row['travel_mode'])
            : null;

        return [
            'id'          => $dispatchId,
            'type'        => $row['type'],
            'geo'         => $geo,
            // When it was sent, as a unix time (v3.441.0): the time machine hides an order that did
            // not exist yet at the moment being looked at.
            'sent_ts'     => (int) strtotime($row['created_at']),
            'eta'         => $eta,
            // Foot or vehicle, as the order was given (null = the team's own transport).
            'travel_mode' => normalizeTravelMode($row['travel_mode']),
            'label'       => $row['label'],
            'ring_index'  => $row['ring_index'] !== null ? (int) $row['ring_index'] : null,
            'incident'    => $row['incident_id'] !== null ? ($incidentsById[(int) $row['incident_id']] ?? null) : null,
            // The imported map point this was made from, if any (v3.364.0): the
            // map shows that point's own pin rather than a second one.
            'map_point_id' => $row['map_point_id'] !== null ? (int) $row['map_point_id'] : null,
            'team_id'     => $teamId,
            'team_label'  => $teamId ? teamLabel($row['codename'], $row['team_number']) : t('common.all_teams'),
            'team_color_bg' => $teamColorBg,
            'team_color_fg' => $teamColorFg,
            'can_delete'  => $canManageWarRoom,
            'acks'        => array_map(fn($a) => [
                'team_label' => $a['team_label'] ?? '—', 'user_name' => $a['user_name'],
                'is_external' => $a['is_external'], 'guest_org_name' => $a['guest_org_name'],
                'home_team_name' => $a['home_team_name'], 'home_team_color_bg' => $a['home_team_color_bg'], 'home_team_color_fg' => $a['home_team_color_fg'],
                'guest_country_code' => $a['guest_country_code'], 'time' => $a['time'],
            ], $acks),
            // «Ελήφθη» is per person; the three steps after it belong to the
            // team, so my_ack/my_departed/my_completed are my TEAM's times.
            'my_receipt'   => $myReceipt,
            'can_receive'  => $isApprovedParticipant && !$myReceipt && $eligible,
            'my_departed'  => $mine['departed'],
            'can_depart'   => $isApprovedParticipant && $eligible && !$mine['departed'] && !$teamArrived && !$mine['completed'],
            'my_ack'       => $teamArrived,
            'can_ack'      => $isApprovedParticipant && $eligible && !$teamArrived && !$mine['completed'],
            // A staged training case rides on this order (v3.505.0): the volunteer's own card for it. `available` is the TEAM's find, or for a
            // point order its arrival (or finishing) - the same facts the gate of training-case.php checks; the document itself is fetched once
            // by that endpoint, not carried by the poll.
            'case'         => isset($caseCards[$dispatchId])
                ? array_merge($caseCards[$dispatchId], [
                    'can_play' => $isApprovedParticipant && $eligible,
                    // The victim's spot only goes to someone who may play it (v3.506.0); it is used by the phone's own GPS check and is never drawn for a hidden case.
                    'spot' => $isApprovedParticipant && $eligible ? $caseCards[$dispatchId]['spot'] : null,
                    // Open: my team has found the victim, or (a point order, whose victim is shown) has arrived or finished it.
                    'available' => $isApprovedParticipant && $eligible && ($caseCards[$dispatchId]['found']
                        || (!$caseCards[$dispatchId]['hidden'] && (bool) ($teamArrived || $mine['completed']))),
                ])
                : null,
            'my_completed' => $mine['completed'],
            // When the team this was sent to finished it (v3.439.0): the map fades it a few minutes
            // later. Always null for an order sent to every team, since no single team finishes that
            // one, so it stays live; null too for a team that only said «Δεν μπορώ».
            'completed_ts'      => $teamId !== null ? ($progress['t' . $teamId]['completed_ts'] ?? null) : $broadcast['ts'],
            'completed_display' => $teamId !== null ? ($progress['t' . $teamId]['completed'] ?? null) : $broadcast['display'],
            // An order sent to EVERY team (v3.442.0): the teams it waits for and how many have finished
            // it («2/3» on the map). It is finished, and fades, only when all of them have.
            'all_scopes'        => $teamId === null ? $broadcastScopes : null,
            'teams_done'        => $teamId === null ? $broadcast['done'] : null,
            'can_complete' => $isApprovedParticipant && $eligible && !$mine['completed'],
            // «Δεν μπορώ» is my TEAM's answer too, like the three steps.
            'my_declined'  => $declines['dispatch:' . $dispatchId][$myScopeKey] ?? null,
            'can_decline'  => $isApprovedParticipant && $eligible && !$mine['completed'],
            // Every team's progress, for the coordinator's view of the pin.
            // The note a team left on completing (v3.409.0) goes only to
            // command and to that team itself: on a dispatch to every team the
            // other teams see each other's steps, not what was written.
            'progress'     => array_values(array_map(fn($p, $scope) => [
                'label' => $p['label'], 'departed' => $p['departed'], 'arrived' => $p['arrived'], 'completed' => $p['completed'],
                // Which team this line is (t<id>, or u<id> for a volunteer with none) and the three
                // steps as unix times, for the time machine (v3.441.0).
                'scope' => $scope, 'departed_ts' => $p['departed_ts'], 'arrived_ts' => $p['arrived_ts'], 'completed_ts' => $p['completed_ts'],
                'note'  => ($canManageWarRoom || $scope === $myScopeKey) ? ($p['note'] ?? null) : null,
            ], $progress, array_keys($progress))),
            // And every team that said it cannot, with why.
            'declines'     => array_values($declines['dispatch:' . $dispatchId] ?? []),
        ];
    }, $rows);
}

/**
 * War Room search-area coverage tracking — the outer polygon an admin draws
 * first, representing a whole search zone, which then gets divided into
 * sectors (see loadMissionSectorsForUser() below). Deliberately UNIVERSAL
 * visibility, same rationale as sectors: everyone needs to see the whole
 * coverage picture. No status of its own — sector_count/completed_count is
 * always computed fresh from its sectors here, never stored on the area row,
 * so it can never go stale.
 */
function loadMissionSearchAreasForUser(int $missionId, bool $canManageWarRoom): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.label, a.geo, a.ring_index, a.terrain, a.is_solo, a.created_at, cu.name AS created_by_name
         FROM mission_search_areas a
         LEFT JOIN users cu ON cu.id = a.created_by
         WHERE a.mission_id = ?
         ORDER BY a.created_at, a.id",
        [$missionId]
    );
    if (empty($rows)) {
        return [];
    }

    $areaIds = array_map(fn($r) => (int) $r['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($areaIds), '?'));

    // Rollup, batched — no N+1, same discipline as the buildings/floors
    // batching in loadMissionSectorsForUser() below.
    $rollupRows = dbFetchAll(
        "SELECT area_id, COUNT(*) AS total, SUM(status = 'completed') AS completed_count
         FROM mission_search_sectors WHERE area_id IN ($placeholders) GROUP BY area_id",
        $areaIds
    );
    $rollupByArea = [];
    foreach ($rollupRows as $r) {
        $rollupByArea[(int) $r['area_id']] = ['total' => (int) $r['total'], 'completed_count' => (int) $r['completed_count']];
    }

    return array_map(function ($row) use ($canManageWarRoom, $rollupByArea) {
        $areaId = (int) $row['id'];
        $rollup = $rollupByArea[$areaId] ?? ['total' => 0, 'completed_count' => 0];
        return [
            'id'              => $areaId,
            'label'           => $row['label'],
            'geo'             => json_decode($row['geo'], true),
            'ring_index'      => $row['ring_index'] !== null ? (int) $row['ring_index'] : null,
            // 'rural' | 'mountain' | 'urban', or null = not chosen. What
            // Verified Coverage measures this area's sectors as.
            'terrain'         => $row['terrain'],
            'is_solo'         => (bool) $row['is_solo'],
            'sector_count'    => $rollup['total'],
            'completed_count' => $rollup['completed_count'],
            'can_manage'      => $canManageWarRoom,
            'created_at'      => date('d/m H:i', strtotime($row['created_at'])),
            'created_by_name' => $row['created_by_name'],
        ];
    }, $rows);
}

/**
 * War Room search-sector coverage tracking — polygon sub-divisions of a
 * search area (see loadMissionSearchAreasForUser() above), optionally
 * assigned to a team, tracked through a
 * not_started/assigned/en_route/in_progress/completed/needs_recheck
 * lifecycle (self-report additionally gated on acknowledged_at while still
 * 'assigned' — see $needsAcknowledgeFirst below), with an optional
 * per-building/per-floor checklist for urban sectors.
 *
 * Deliberately UNIVERSAL visibility (no team_id filter at all), unlike
 * loadMissionDispatchesForUser() above — the whole point of this feature is
 * that every team can see what's already covered so nobody re-searches it.
 * Team-scoping only applies to the self-report action in mission-sector.php,
 * never to what gets returned here.
 */
function loadMissionSectorsForUser(int $missionId, int $userId, bool $canManageWarRoom, bool $isApprovedParticipant): array {
    $rows = dbFetchAll(
        "SELECT s.id, s.area_id, s.team_id, s.label, s.geo, s.status, s.status_updated_at,
                su.name AS status_updated_by_name, s.acknowledged_at, au.name AS acknowledged_by_name,
                s.created_at, cu.name AS created_by_name, s.travel_mode, s.tactic, s.spacing_m, s.lane_width_m, s.lane_bearing, s.path,
                mt.codename, mt.team_number, mt.color, s.continue_at
         FROM mission_search_sectors s
         LEFT JOIN mission_teams mt ON mt.id = s.team_id
         LEFT JOIN users su ON su.id = s.status_updated_by
         LEFT JOIN users au ON au.id = s.acknowledged_by
         LEFT JOIN users cu ON cu.id = s.created_by
         WHERE s.mission_id = ?
         -- id breaks the tie: a generated grid inserts every one of its
         -- sectors in a single statement, so they all share one created_at
         -- and MySQL is free to return Α36 first. Insert order is label
         -- order, so this is what makes the list read Α1, Α2, Α3.
         ORDER BY s.created_at, s.id",
        [$missionId]
    );
    if (empty($rows)) {
        return [];
    }

    $sectorIds = array_map(fn($r) => (int) $r['id'], $rows);
    $placeholders = implode(',', array_fill(0, count($sectorIds), '?'));

    // Buildings + floors, batched via IN(...) — no per-sector/per-building
    // loop queries, matching this session's own running discipline about
    // N+1s on the 15s poll path (see $loadPins' LEAD() rewrite).
    $buildingRows = dbFetchAll(
        "SELECT id, sector_id, label, lat, lng, floor_count FROM mission_sector_buildings
         WHERE sector_id IN ($placeholders) ORDER BY id",
        $sectorIds
    );
    $buildingsBySector = [];
    $buildingIds = [];
    foreach ($buildingRows as $b) {
        $buildingsBySector[(int) $b['sector_id']][] = $b;
        $buildingIds[] = (int) $b['id'];
    }

    $floorsByBuilding = [];
    if (!empty($buildingIds)) {
        $bPlaceholders = implode(',', array_fill(0, count($buildingIds), '?'));
        $floorRows = dbFetchAll(
            "SELECT f.id, f.building_id, f.floor_number, f.is_required, f.checked_at, f.note,
                    cb.name AS checked_by_name
             FROM mission_sector_building_floors f
             LEFT JOIN users cb ON cb.id = f.checked_by
             WHERE f.building_id IN ($bPlaceholders)
             ORDER BY f.building_id, f.floor_number",
            $buildingIds
        );
        foreach ($floorRows as $f) {
            $floorsByBuilding[(int) $f['building_id']][] = [
                'id'              => (int) $f['id'],
                'floor_number'    => (int) $f['floor_number'],
                'is_required'     => (bool) $f['is_required'],
                'checked_at'      => $f['checked_at'] ? date('d/m H:i', strtotime($f['checked_at'])) : null,
                'checked_by_name' => $f['checked_by_name'],
                'note'            => $f['note'],
            ];
        }
    }

    // Status change log, also batched.
    $logRows = dbFetchAll(
        "SELECT l.sector_id, l.from_status, l.to_status, l.note, l.created_at, u.name AS user_name,
                mt.codename, mt.team_number
         FROM mission_sector_status_log l
         LEFT JOIN users u ON u.id = l.user_id
         LEFT JOIN mission_teams mt ON mt.id = l.team_id
         WHERE l.sector_id IN ($placeholders)
         ORDER BY l.sector_id, l.created_at",
        $sectorIds
    );
    $logBySector = [];
    foreach ($logRows as $l) {
        $logBySector[(int) $l['sector_id']][] = [
            'from_status' => $l['from_status'],
            'to_status'   => $l['to_status'],
            'note'        => $l['note'],
            'user_name'   => $l['user_name'],
            'team_label'  => $l['codename'] ? teamLabel($l['codename'], $l['team_number']) : null,
            'time'        => date('d/m H:i', strtotime($l['created_at'])),
            // The same moment as a unix time (v3.441.0): what the time machine of «Πορεία Ομάδων»
            // reads to tell what state the sector was in at any moment of the past.
            'ts'          => (int) strtotime($l['created_at']),
        ];
    }

    $myTeamId = getUserTeamIdForMission($missionId, $userId);
    $declines = loadActiveOrderDeclines($missionId);

    return array_map(function ($row) use ($canManageWarRoom, $isApprovedParticipant, $myTeamId, $buildingsBySector, $floorsByBuilding, $logBySector, $declines) {
        $sectorId = (int) $row['id'];
        $teamId = $row['team_id'] ? (int) $row['team_id'] : null;
        $isMyTeam = $teamId !== null && $teamId === $myTeamId;
        [$teamColorBg, $teamColorFg] = teamBadgeColors($teamId ? $row['color'] : null);

        $buildings = array_map(function ($b) use ($floorsByBuilding) {
            $floors = $floorsByBuilding[(int) $b['id']] ?? [];
            $requiredFloors = array_values(array_filter($floors, fn($f) => $f['is_required']));
            // Vacuously "done" if this building has no required floors at
            // all (e.g. shown on the map for awareness only) — nothing
            // needed from it, so it must never block the sector's own
            // "everything's checked" rollup below.
            $allRequiredChecked = empty($requiredFloors)
                || array_reduce($requiredFloors, fn($carry, $f) => $carry && $f['checked_at'] !== null, true);
            return [
                'id'                    => (int) $b['id'],
                'label'                 => $b['label'],
                'lat'                   => (float) $b['lat'],
                'lng'                   => (float) $b['lng'],
                'floor_count'           => (int) $b['floor_count'],
                'floors'                => $floors,
                'all_required_checked'  => $allRequiredChecked,
            ];
        }, $buildingsBySector[$sectorId] ?? []);

        // Only meaningful when the sector actually has buildings — an
        // empty-buildings sector (no urban checklist at all) stays false
        // here, but the client only ever reads this alongside buildings.length
        // > 0, so it never wrongly reads as "not yet done."
        $allBuildingsComplete = !empty($buildings)
            && array_reduce($buildings, fn($carry, $b) => $carry && $b['all_required_checked'], true);

        $nextStatus = sectorSelfReportNextStatus($row['status']);
        // A freshly-assigned, not-yet-acknowledged sector must be acknowledged
        // before the team can advance it further — same two-step shape as
        // Route Orders' separate ack-then-depart (mission_order_recipients
        // .acknowledged_at gating mission_route_progress.departed_at).
        $needsAcknowledgeFirst = $row['status'] === 'assigned' && !$row['acknowledged_at'];

        return [
            'id'                     => $sectorId,
            'area_id'                => (int) $row['area_id'],
            'label'                  => $row['label'],
            'geo'                    => json_decode($row['geo'], true),
            'status'                 => $row['status'],
            'status_label'           => sectorStatusLabel($row['status']),
            'status_color'           => SECTOR_STATUS_COLORS[$row['status']] ?? 'secondary',
            'status_updated_at'      => $row['status_updated_at'] ? date('d/m H:i', strtotime($row['status_updated_at'])) : null,
            // A finished sector's time as a unix time (v3.439.0): the live map keeps it bright for a
            // few minutes and then only outlines it. Null for every other status, so a sector sent
            // back for a recheck is a live one again at once.
            'completed_ts'           => $row['status'] === 'completed' && $row['status_updated_at'] ? (int) strtotime($row['status_updated_at']) : null,
            'status_updated_by_name' => $row['status_updated_by_name'],
            'acknowledged_at'        => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
            'acknowledged_by_name'   => $row['acknowledged_by_name'],
            'team_id'                => $teamId,
            // Foot or vehicle, as the sector was given (null = the team's own transport).
            'travel_mode'            => normalizeTravelMode($row['travel_mode']),
            'path'                   => $row['path'] !== null ? json_decode($row['path'], true) : null,
            'tactic'                 => $row['tactic'],
            'spacing_m'              => $row['spacing_m'] !== null ? (int) $row['spacing_m'] : null,
            'lane_width_m'           => $row['lane_width_m'] !== null ? (int) $row['lane_width_m'] : null,
            'lane_bearing'           => $row['lane_bearing'] !== null ? (int) $row['lane_bearing'] : null,
            'tactic_label'           => $row['tactic'] ? t('sector.tactic.' . $row['tactic']) : null,
            'tactic_instruction'     => sectorTacticInstruction($row['tactic'], $row['spacing_m']),
            'team_label'             => $teamId ? teamLabel($row['codename'], $row['team_number']) : t('sector.unassigned_option'),
            'team_color_bg'          => $teamColorBg,
            'team_color_fg'          => $teamColorFg,
            'is_my_team'             => $isMyTeam,
            'can_manage'             => $canManageWarRoom,
            'can_acknowledge'        => $isApprovedParticipant && $isMyTeam && $needsAcknowledgeFirst,
            'can_self_report'        => $isApprovedParticipant && $isMyTeam && $nextStatus !== null && !$needsAcknowledgeFirst,
            // «Δεν μπορώ» from the team it is assigned to. Keyed by that team,
            // so handing the sector to another team leaves them undeclined.
            'declined'               => $teamId !== null ? ($declines['sector:' . $sectorId]['t' . $teamId] ?? null) : null,
            'can_decline'            => $isApprovedParticipant && $isMyTeam && $row['status'] !== 'completed',
            'continue'               => sectorContinues($row['continue_at'], $logBySector[$sectorId] ?? []),
            'next_status'            => $nextStatus,
            'next_status_label'      => $nextStatus ? sectorStatusLabel($nextStatus) : null,
            'buildings'              => $buildings,
            'all_buildings_complete' => $allBuildingsComplete,
            'status_log'             => $logBySector[$sectorId] ?? [],
            'created_at'             => date('d/m H:i', strtotime($row['created_at'])),
            'created_ts'             => (int) strtotime($row['created_at']),
            'created_by_name'        => $row['created_by_name'],
        ];
    }, $rows);
}

/**
 * Self-report status progression for search sectors — shared by
 * loadMissionSectorsForUser() above (to compute next_status/can_self_report)
 * and mission-sector.php's `status` action (to validate what a non-admin
 * submitted), so the button shown and the action actually allowed can never
 * drift apart. Admin overrides are NOT restricted to this adjacency — this
 * function only governs the self-report path.
 */
function sectorSelfReportNextStatus(string $currentStatus): ?string {
    return [
        'assigned'      => 'en_route',
        'en_route'      => 'in_progress',
        'in_progress'   => 'completed',
        'completed'     => 'needs_recheck',
        'needs_recheck' => 'in_progress',
    ][$currentStatus] ?? null;
}

/**
 * Notify "the other side" of a sector status change — command staff when a
 * field team self-reported, or the assigned team when command staff made
 * the change — so whoever DIDN'T cause it finds out. $newStatus is passed
 * explicitly rather than read off a $sector row that may already be stale
 * by the time this runs.
 *
 * Moved here from mission-sector.php (v3.382.0) so the GPS can report a sector
 * the same way the team's button does. $via is ARRIVAL_AUTO_VIA when the GPS
 * made the change: command is told so, because it is a measurement and not a
 * report.
 */
function notifySectorStatusChanged(int $missionId, string $missionTitle, ?int $responsibleUserId, array $sector, string $newStatus, int $actorId, bool $actorIsAdmin, string $actorName = '', ?string $via = null): void {
    if ($actorIsAdmin) {
        if (!$sector['team_id']) {
            return;
        }
        $recipientIds = actionRoomNotifyRecipientIds($missionId, (int) $sector['team_id'], $actorId);
    } else {
        $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $actorId);
    }
    if (empty($recipientIds)) {
        return;
    }

    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $message = t('sector.status_changed_notify_message', [
            'label'  => $sector['label'],
            'status' => sectorStatusLabel($newStatus, $lang),
            'name'   => $actorName,
        ], $lang);
        if ($via === ARRIVAL_AUTO_VIA) {
            $message .= t('arrival.auto_suffix', [], $lang);
        }
        $pushData = [
            'url' => $warRoomUrl,
            'tag' => 'sector-status-mission-' . $missionId,
            'bannerMission' => $missionId,
        ];
        // Command sending a finished sector back for a recheck is a new order
        // to the team, not news about one — so it opens as the order popup,
        // like the assignment did (see war-room.php's banners). Every other
        // status change stays a ticker line.
        if ($actorIsAdmin && $newStatus === 'needs_recheck') {
            $pushData['sectorId'] = (int) $sector['id'];
        }
        sendNotification($recipientId, t('sector.status_changed_notify_title', ['mission' => $missionTitle], $lang), $message, 'info', 'mission_sector_status', $pushData);
    }
}

/**
 * A team standing in its sector: «Έφτασα — Έναρξη Έρευνας» recorded by the
 * GPS (v3.382.0). The self-report path of mission-sector.php's `status`
 * action — an optimistic UPDATE that pins the status moved FROM, a row in
 * mission_sector_status_log, the audit row, «Δεν μπορώ» resolved, and command
 * told — for a team member, with the one difference that a team which never
 * pressed «Αναχώρηση» still has arrived: assigned -> en_route is written first,
 * the way recordDispatchProgress() backfills a departure. Only the final step
 * is announced to command; the backfilled one is not news.
 *
 * Only a sector the team has RECEIVED (the page refuses to advance one that is
 * still waiting for «Ελήφθη») and that is assigned or on its way. A sector
 * sent back for a recheck is resumed by the team, and one already being
 * searched or finished has nothing left to arrive at.
 *
 * Returns whether THIS call moved it, so only the person whose fix did is told.
 */
function recordSectorArrivalByGps(array $mission, int $sectorId, int $userId, string $userName, string $via = ARRIVAL_AUTO_VIA): bool {
    $missionId = (int) $mission['id'];
    $sector = dbFetchOne(
        "SELECT id, team_id, status, acknowledged_at, label FROM mission_search_sectors WHERE id = ? AND mission_id = ?",
        [$sectorId, $missionId]
    );
    if (!$sector || !$sector['team_id'] || (int) $sector['team_id'] !== getUserTeamIdForMission($missionId, $userId)) {
        return false;
    }
    $steps = [];
    if ($sector['status'] === 'assigned' && $sector['acknowledged_at']) {
        $steps = [['assigned', 'en_route'], ['en_route', 'in_progress']];
    } elseif ($sector['status'] === 'en_route') {
        $steps = [['en_route', 'in_progress']];
    }
    $moved = false;
    foreach ($steps as [$from, $to]) {
        // The same guard as the page: two people (or a person and a coordinator)
        // moving it at once cannot both win.
        $updated = dbExecute(
            "UPDATE mission_search_sectors SET status = ?, status_updated_at = NOW(), status_updated_by = ? WHERE id = ? AND status = ?",
            [$to, $userId, $sectorId, $from]
        );
        if ($updated === 0) {
            return false;
        }
        dbInsert(
            "INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, team_id, user_id, note, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
            [$sectorId, $from, $to, $sector['team_id'], $userId, t('sector.auto_note', [], DEFAULT_LANGUAGE)]
        );
        logAudit('update_mission_sector_status', 'mission_search_sectors', $sectorId, null, [
            'mission_id' => $missionId, 'from' => $from, 'to' => $to,
        ] + receiptAuditExtra($userId, $via));
        $moved = true;
    }
    if (!$moved) {
        return false;
    }
    // «Δεν μπορώ» on this sector: the team moving it on itself means they could after all.
    resolveOrderDeclineOnProgress('sector', $sectorId, 't' . (int) $sector['team_id'], $userId);
    notifySectorStatusChanged(
        $missionId, $mission['title'], $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null,
        $sector, 'in_progress', $userId, false, $userName, $via
    );
    return true;
}

/**
 * War Room "Εντολή Πορείας": load routes visible to $userId — every route of
 * the mission for command staff (the live admin panel needs the full
 * picture, including closed ones), or just their own team's route(s) for an
 * ordinary participant. Shared by war-room.php (initial render) and
 * mission-route.php (AJAX poll + the return value of every mutating action),
 * same "one loader, every caller" pattern as loadMissionDispatchesForUser()
 * above. See includes/migrations.php v105 for the underlying table shapes.
 */
function loadRoutesForUser(int $missionId, int $userId, bool $canManageWarRoom): array {
    $myTeamId = getUserTeamIdForMission($missionId, $userId);

    $params = [$missionId];
    $teamFilter = '';
    if (!$canManageWarRoom) {
        // Visibility (and, in mission-route.php, authorization to act) is
        // purely mission_route_members — a route may only involve a subset
        // of its nominal team (see migration v109), so filtering on
        // r.team_id alone would show/hide the wrong set of routes for a
        // subset assignment. No $myTeamId-based early return above either:
        // a teamless participant could in principle still be an
        // individually assigned route member.
        $teamFilter = ' AND EXISTS (SELECT 1 FROM mission_route_members rm WHERE rm.route_id = r.id AND rm.user_id = ?)';
        $params[] = $userId;
    }

    $routes = dbFetchAll(
        "SELECT r.id, r.team_id, r.order_id, r.title, r.is_closed_loop, r.ring_index, r.travel_mode, r.created_at, r.completed_at, r.cancelled_at, r.cancel_reason,
                mt.codename, mt.team_number, mt.color, cu.name AS created_by_name
         FROM mission_routes r
         LEFT JOIN mission_teams mt ON mt.id = r.team_id
         JOIN users cu ON cu.id = r.created_by
         WHERE r.mission_id = ?$teamFilter
         ORDER BY r.created_at DESC",
        $params
    );
    if (empty($routes)) {
        return [];
    }

    $routeIds = array_map(fn($r) => (int) $r['id'], $routes);
    $placeholders = implode(',', array_fill(0, count($routeIds), '?'));

    $waypointRows = dbFetchAll(
        "SELECT w.id, w.route_id, w.seq, w.lat, w.lng, w.label, w.instructions, w.dwell_minutes,
                w.require_photo, w.require_video, w.require_note,
                p.departed_at, du.name AS departed_by_name,
                p.arrived_at, au.name AS arrived_by_name, p.arrived_distance_m, p.arrived_accuracy_m,
                p.completed_at, cu2.name AS completed_by_name,
                p.skipped_at, su.name AS skipped_by_name, p.skip_reason, p.note, p.out_of_sequence,
                p.cant_at, p.cant_reason, p.cant_note, ctu.name AS cant_by_name,
                p.unlocked_at, ulu.name AS unlocked_by_name
         FROM mission_route_waypoints w
         LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
         LEFT JOIN users du ON du.id = p.departed_by
         LEFT JOIN users au ON au.id = p.arrived_by
         LEFT JOIN users cu2 ON cu2.id = p.completed_by
         LEFT JOIN users su ON su.id = p.skipped_by
         LEFT JOIN users ctu ON ctu.id = p.cant_by
         LEFT JOIN users ulu ON ulu.id = p.unlocked_by
         WHERE w.route_id IN ($placeholders)
         ORDER BY w.route_id, w.seq",
        $routeIds
    );

    // One photo thumbnail AND one video thumbnail per waypoint, tracked in
    // separate slots — a waypoint can require both at once (independent
    // checkboxes in the composer), so collapsing them into a single "latest
    // upload" slot would make whichever came first disappear from the card
    // the moment the second one was sent. ORDER BY created_at ASC so the
    // foreach's natural overwrite deterministically keeps the latest of each
    // type (last-wins is only meaningful if the scan order is fixed).
    //
    // Bound against WAYPOINT ids, not $routeIds/$placeholders (route ids) —
    // route_waypoint_id is a waypoint id column, so binding route ids here
    // silently returned the wrong rows (or none) for every waypoint whose id
    // didn't happen to also be a valid route id for this mission. Confirmed
    // live: a route with 5 waypoints only ever showed a photo for whichever
    // one's id coincided with a route id (here, seq-1's id 8 == a route id
    // 8), every other waypoint's already-uploaded photo silently never
    // rendered. Present since this query was introduced (v3.124.0).
    $photosByWaypoint = [];
    $videosByWaypoint = [];
    $waypointIds = array_map(fn($w) => (int) $w['id'], $waypointRows);
    if (!empty($waypointIds)) {
        $wpPlaceholders = implode(',', array_fill(0, count($waypointIds), '?'));
        foreach (dbFetchAll(
            "SELECT route_waypoint_id, id, media_type, thumb_stored_name, created_at FROM mission_photos WHERE route_waypoint_id IN ($wpPlaceholders) ORDER BY created_at ASC",
            $waypointIds
        ) as $ph) {
            $entry = ['id' => (int) $ph['id'], 'has_thumb' => $ph['thumb_stored_name'] !== null, 'time' => date('d/m H:i', strtotime($ph['created_at']))];
            if ($ph['media_type'] === 'video') {
                $videosByWaypoint[(int) $ph['route_waypoint_id']] = $entry;
            } else {
                $photosByWaypoint[(int) $ph['route_waypoint_id']] = $entry;
            }
        }
    }

    // Route members: who this specific route actually applies to (a subset
    // of the nominal team, or the whole team — see migration v109). Drives
    // both is_route_member (actionability, replacing the old is_my_team
    // gate) and members (so command staff can see "this route only involves
    // Γ, Δ" instead of assuming the whole team is out).
    $membersByRoute = [];
    foreach (dbFetchAll(
        "SELECT rm.route_id, rm.user_id, u.name FROM mission_route_members rm
         JOIN users u ON u.id = rm.user_id
         WHERE rm.route_id IN ($placeholders)
         ORDER BY u.name",
        $routeIds
    ) as $rm) {
        $membersByRoute[(int) $rm['route_id']][] = ['id' => (int) $rm['user_id'], 'name' => $rm['name']];
    }

    // Viewer's own acknowledgment of each route's underlying order — gates
    // the waypoint UI behind an explicit "Ελήφθη" press client-side (see
    // mission-order.php's acknowledge action, which is what actually stamps
    // this). Keyed by order_id, not route_id: that's the real column
    // mission_order_recipients is keyed on, and this is the viewer's own
    // status, not a shared/team-wide one.
    $ackByOrderId = [];
    $orderIds = array_values(array_filter(array_map(fn($r) => $r['order_id'] ? (int) $r['order_id'] : null, $routes)));
    if (!empty($orderIds)) {
        $orderPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
        foreach (dbFetchAll(
            "SELECT order_id, acknowledged_at FROM mission_order_recipients WHERE order_id IN ($orderPlaceholders) AND user_id = ?",
            [...$orderIds, $userId]
        ) as $row) {
            $ackByOrderId[(int) $row['order_id']] = (bool) $row['acknowledged_at'];
        }
    }

    $waypointsByRoute = [];
    foreach ($waypointRows as $w) {
        $waypointId = (int) $w['id'];
        $waypointsByRoute[(int) $w['route_id']][] = [
            'id'                    => $waypointId,
            'seq'                   => (int) $w['seq'],
            'lat'                   => (float) $w['lat'],
            'lng'                   => (float) $w['lng'],
            'label'                 => $w['label'],
            'instructions'          => $w['instructions'],
            'dwell_minutes'         => $w['dwell_minutes'] !== null ? (int) $w['dwell_minutes'] : null,
            'require_photo'         => (bool) $w['require_photo'],
            'require_video'         => (bool) $w['require_video'],
            'require_note'          => (bool) $w['require_note'],
            // *_at is ISO 8601 (parses reliably with JS `new Date()` cross-browser,
            // unlike MySQL's raw "Y-m-d H:i:s") for the live dwell-time countdown;
            // *_at_display is the pre-formatted H:i string every other loader here
            // already returns, for plain display.
            'departed_at'           => $w['departed_at'] ? date('c', strtotime($w['departed_at'])) : null,
            'departed_at_display'   => $w['departed_at'] ? date('H:i', strtotime($w['departed_at'])) : null,
            'departed_by_name'      => $w['departed_by_name'],
            'arrived_at'            => $w['arrived_at'] ? date('c', strtotime($w['arrived_at'])) : null,
            'arrived_at_display'    => $w['arrived_at'] ? date('H:i', strtotime($w['arrived_at'])) : null,
            'arrived_by_name'       => $w['arrived_by_name'],
            'arrived_distance_m'    => $w['arrived_distance_m'] !== null ? (int) $w['arrived_distance_m'] : null,
            'arrived_accuracy_m'    => $w['arrived_accuracy_m'] !== null ? (float) $w['arrived_accuracy_m'] : null,
            'completed_at'          => $w['completed_at'] ? date('c', strtotime($w['completed_at'])) : null,
            'completed_at_display'  => $w['completed_at'] ? date('H:i', strtotime($w['completed_at'])) : null,
            'completed_by_name'     => $w['completed_by_name'],
            // Every screen tests wp.skipped_at to tell a closed point from an
            // open one, and until v3.350.0 only the _display twin was sent:
            // a point command skipped stayed the team's "current" point, with
            // buttons the server then refused.
            'skipped_at'            => $w['skipped_at'] ? date('c', strtotime($w['skipped_at'])) : null,
            'skipped_at_display'    => $w['skipped_at'] ? date('H:i', strtotime($w['skipped_at'])) : null,
            'skipped_by_name'       => $w['skipped_by_name'],
            'skip_reason'           => $w['skip_reason'],
            'note'                  => $w['note'],
            'out_of_sequence'       => (bool) $w['out_of_sequence'],
            'photo'                 => $photosByWaypoint[$waypointId] ?? null,
            'video'                 => $videosByWaypoint[$waypointId] ?? null,
            // «Δεν μπορώ» at this point, and command's «Ξεκλείδωμα» (v3.350.0).
            // The reason is a code; the page translates it.
            'cant'                  => $w['cant_at'] ? [
                'reason' => $w['cant_reason'],
                'note'   => $w['cant_note'],
                'by'     => $w['cant_by_name'],
                'at'     => date('H:i', strtotime($w['cant_at'])),
            ] : null,
            'unlocked'              => $w['unlocked_at'] ? [
                'by' => $w['unlocked_by_name'],
                'at' => date('H:i', strtotime($w['unlocked_at'])),
            ] : null,
        ];
    }

    $declines = loadActiveOrderDeclines($missionId);

    return array_map(function ($r) use ($waypointsByRoute, $membersByRoute, $ackByOrderId, $canManageWarRoom, $myTeamId, $userId, $declines) {
        $routeId = (int) $r['id'];
        $teamId = $r['team_id'] ? (int) $r['team_id'] : null;
        $orderId = $r['order_id'] ? (int) $r['order_id'] : null;
        [$teamColorBg, $teamColorFg] = teamBadgeColors($teamId ? $r['color'] : null);
        $members = $membersByRoute[$routeId] ?? [];
        $isRouteMember = in_array($userId, array_column($members, 'id'), true);
        $isOpen = !$r['cancelled_at'] && !$r['completed_at'];
        return [
            'id'                    => $routeId,
            'team_id'               => $teamId,
            'order_id'              => $orderId,
            // Whether THIS viewer has acknowledged the route's order — a
            // route created before this feature shipped (order_id somehow
            // null, shouldn't happen post-migration but defensive regardless)
            // reads as already-acknowledged so the gate never gets stuck
            // with no way through.
            'my_acknowledged_at'    => $orderId ? ($ackByOrderId[$orderId] ?? false) : true,
            // No single nominal team (cross-team route, migration v110) —
            // the member names ($members, already loaded above) stand in
            // for a team label instead of a generic "mixed" placeholder.
            'team_label'            => $teamId ? teamLabel($r['codename'], $r['team_number']) : implode(', ', array_column($members, 'name')),
            'team_color_bg'         => $teamColorBg,
            'team_color_fg'         => $teamColorFg,
            'title'                 => $r['title'],
            'is_closed_loop'        => (bool) $r['is_closed_loop'],
            'ring_index'            => $r['ring_index'] !== null ? (int) $r['ring_index'] : null,
            // Foot or vehicle, as the route was given (null = the team's own transport).
            'travel_mode'           => normalizeTravelMode($r['travel_mode']),
            'status'                => $r['cancelled_at'] ? 'cancelled' : ($r['completed_at'] ? 'completed' : 'active'),
            'created_at_display'    => date('d/m H:i', strtotime($r['created_at'])),
            // Unix times of when it was given and when it was called off (v3.441.0), for the time
            // machine: a route called off since was a live one before.
            'created_ts'            => (int) strtotime($r['created_at']),
            'cancelled_ts'          => $r['cancelled_at'] ? (int) strtotime($r['cancelled_at']) : null,
            'created_by_name'       => $r['created_by_name'],
            'completed_at_display'  => $r['completed_at'] ? date('d/m H:i', strtotime($r['completed_at'])) : null,
            // As a unix time (v3.439.0), for the live map's «ολοκληρωμένα» fade.
            'completed_ts'          => $r['completed_at'] ? (int) strtotime($r['completed_at']) : null,
            'cancelled_at_display'  => $r['cancelled_at'] ? date('d/m H:i', strtotime($r['cancelled_at'])) : null,
            'cancel_reason'         => $r['cancel_reason'],
            'can_manage'            => $canManageWarRoom,
            // Kept for team-badge context, but no longer read for
            // actionability anywhere (see is_route_member below).
            'is_my_team'            => $teamId !== null && $teamId === $myTeamId,
            // The real authorization/visibility signal for "is this route
            // mine to act on" — mission_route_members, not team membership.
            'is_route_member'       => $isRouteMember,
            // «Δεν μπορώ» — the whole route group's answer (scope 'all').
            'declined'              => $declines['route:' . $routeId]['all'] ?? null,
            'can_decline'           => $isRouteMember && $isOpen,
            'members'               => $members,
            'waypoints'             => $waypointsByRoute[$routeId] ?? [],
        ];
    }, $routes);
}

/**
 * War Room "Πορεία Ομάδων": full historical GPS trail per volunteer for a
 * mission (not just the latest ping like the live map's $loadPins), grouped
 * by user_id (not user+shift — a volunteer has at most one team per mission
 * per uniq_mission_user, so merging pings across their shift assignments
 * into one continuous trail is correct). $teamId = 0 means all teams; the
 * mtm.mission_id = s.mission_id join condition makes a team_id from another
 * mission safely match nothing, no separate ownership check needed.
 * Auto-captured pings (source='auto') are excluded unless $includeAuto is
 * true — admin-only opt-in filter, off by default everywhere else.
 *
 * NOT filtered by who has the GPS tick NOW (v3.336.3). It used to join
 * mission_action_room_participants, so removing somebody's tick erased their
 * whole route: a phone handed over mid-search lost the path its first carrier
 * walked — the record of which ground was already covered — and after the
 * end-of-mission untick the trail, the replay and the geo export all came
 * back empty. Nothing here can leak an untracked person's position: every
 * stored fix was taken while its owner was ticked, because
 * recordVolunteerPing() refuses the rest at the door. The LIVE views (pins,
 * team positions, recipients) still follow the current tick.
 */
function loadMissionTrailForMission(int $missionId, int $teamId, bool $includeAuto): array {
    // Capped PER USER (3000 most recent points each — ~6 days of continuous
    // 180s auto-pinging for a single volunteer, far past any realistic
    // single mission's length), not by one shared LIMIT across every row —
    // a flat LIMIT here, ordered by user_id first, meant that once total
    // pings for the mission exceeded the cap, whichever volunteers happened
    // to have the numerically highest user_id lost part or all of their
    // trail while everyone else kept theirs in full, for no reason
    // connected to anything about their actual participation.
    $rows = dbFetchAll(
        "SELECT user_id, lat, lng, accuracy_meters, created_at, source, via, raw_accuracy_m, gnss_used, gnss_cn0, name, team_id, team_color, team_transport FROM (
            SELECT vp.user_id, vp.lat, vp.lng, vp.accuracy_meters, vp.created_at, vp.source,
                    vp.via, vp.raw_accuracy_m, vp.gnss_used, vp.gnss_cn0,
                    u.name, mtm.team_id, mt.color AS team_color, mt.transport AS team_transport,
                    ROW_NUMBER() OVER (PARTITION BY vp.user_id ORDER BY vp.created_at DESC) AS rn
             FROM volunteer_pings vp
             JOIN shifts s ON s.id = vp.shift_id
             JOIN users u ON u.id = vp.user_id
             LEFT JOIN mission_team_members mtm ON mtm.mission_id = s.mission_id AND mtm.user_id = vp.user_id
             LEFT JOIN mission_teams mt ON mt.id = mtm.team_id
             WHERE s.mission_id = ?
               AND (? = 0 OR mtm.team_id = ?)
               AND (vp.source = 'manual' OR ? = 1)
         ) ranked
         WHERE rn <= 3000
         ORDER BY user_id, created_at",
        [$missionId, $teamId, $teamId, $includeAuto ? 1 : 0]
    );

    // Heart rate for the same window, one value per user per minute, so each
    // trail point can carry what the volunteer's pulse was doing where they
    // were standing. Loaded once for the whole mission rather than per point —
    // see loadVitalsBucketedForMission() for why it is bucketed. Empty array
    // when the feature is off, which makes every lookup below a miss and every
    // point vitals-free, with no extra branch needed here.
    $vitalsByMinute = loadVitalsBucketedForMission($missionId);

    $trailsByUser = [];
    foreach ($rows as $row) {
        $userId = (int) $row['user_id'];
        if (!isset($trailsByUser[$userId])) {
            $trailsByUser[$userId] = [
                'user_id'    => $userId,
                'name'       => $row['name'],
                'team_color' => $row['team_color'],
                'transport'  => normalizeTeamTransport($row['team_transport']),
                'points'     => [],
            ];
        }
        // Flat safety ceiling per trail, not a real pagination control — this
        // codebase has no window-function usage anywhere, so trimming here in
        // PHP (keep the most recent points) matches its existing style.
        if (count($trailsByUser[$userId]['points']) >= 1000) {
            array_shift($trailsByUser[$userId]['points']);
        }
        // The ping's own minute first, then the two either side. A ping and a
        // heart-rate sample are produced by two independent timers that never
        // line up, so a ping landing at 10:03:59 routinely has its nearest
        // reading in the 10:04 bucket — insisting on an exact bucket match
        // would drop roughly one point in three for no reason a viewer could
        // understand. One minute of tolerance is well inside the resolution
        // this overlay claims.
        $pingTs = strtotime($row['created_at']);
        $vitals = $vitalsByMinute[$userId][vitalsBucketKey($pingTs)]
            ?? $vitalsByMinute[$userId][vitalsBucketKey($pingTs - 60)]
            ?? $vitalsByMinute[$userId][vitalsBucketKey($pingTs + 60)]
            ?? null;

        $trailsByUser[$userId]['points'][] = [
            'lat'    => (float) $row['lat'],
            'lng'    => (float) $row['lng'],
            // The Geolocation API's own uncertainty radius for this fix, in
            // metres. Stored since v103 and already used server-side to
            // decide "is this person moving or is that just noise"
            // (war-room.php's $requiredMeters), but never shown to anybody —
            // so a 150m network fix and a 6m GNSS fix drew the same confident
            // dot and no coordinator could tell them apart. Null for older
            // rows and for browsers that report no accuracy at all.
            'acc'    => $row['accuracy_meters'] === null ? null : (float) $row['accuracy_meters'],
            'bpm'    => $vitals ? $vitals['bpm'] : null,
            'hr_zone' => $vitals ? $vitals['zone'] : null,
            // 'd/m H:i' (not the live dot's bare 'H:i') — a trail is often
            // reviewed on a different day than it was recorded. Formatted
            // server-side since PHP/MySQL are both synced to Europe/Athens;
            // sending raw created_at for client-side Date parsing would use
            // the viewer's own browser timezone instead.
            'time'   => date('d/m H:i', strtotime($row['created_at'])),
            'source' => $row['source'],
            // Unix epoch seconds, alongside (not instead of) the pre-formatted
            // 'time' above — added for the replay scrubber's timeline math
            // (comparing/sorting points, positioning a slider), where a plain
            // integer sidesteps the exact browser-timezone concern 'time'
            // itself already exists to avoid; every consumer of 'time' is
            // untouched.
            'ts'     => strtotime($row['created_at']),
            // v3.338.0, for reviewing a route afterwards: 'acc' above is the
            // filter's estimate, which bottoms out near 3 m whatever the
            // phone said; these are what the device itself reported — its
            // own ± (null on rows older than v163, whose lat/lng were raw
            // and whose 'acc' is therefore already the device's), which
            // client produced the fix, and what the receiver saw (Android
            // app 1.0.20 / 1.1.19 on, null otherwise).
            'raw_acc' => $row['raw_accuracy_m'] === null ? null : (float) $row['raw_accuracy_m'],
            'via'     => $row['via'],
            'sats'    => $row['gnss_used'] === null ? null : (int) $row['gnss_used'],
            'cn0'     => $row['gnss_cn0'] === null ? null : (float) $row['gnss_cn0'],
        ];
    }

    return array_values($trailsByUser);
}

/**
 * War Room: load field photos/videos for a mission, newest first. Visibility is
 * "everyone with War Room access sees everything" (unlike dispatches, which
 * are team-scoped) — so this is a flat query, no per-user filtering.
 */
function loadMissionPhotosForUser(int $missionId, int $currentUserId, bool $canManageWarRoom, int $limit = 30): array {
    $rows = dbFetchAll(
        "SELECT p.id, p.user_id, p.media_type, p.thumb_stored_name, p.lat, p.lng, p.accuracy_m, p.created_at, p.poi_id, p.poi_note, p.file_purged_at,
                u.name AS user_name, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                mt.codename, mt.team_number
         FROM mission_photos p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN mission_team_members mtm ON mtm.user_id = p.user_id AND mtm.mission_id = p.mission_id
         LEFT JOIN mission_teams mt ON mt.id = mtm.team_id
         WHERE p.mission_id = ? AND p.order_id IS NULL
         ORDER BY p.created_at DESC
         LIMIT ?",
        [$missionId, $limit]
    );

    return array_map(function ($row) use ($canManageWarRoom, $currentUserId) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        return [
            'id'                 => (int) $row['id'],
            'media_type'         => $row['media_type'],
            'has_thumb'          => $row['thumb_stored_name'] !== null,
            // The video file was removed by the retention sweep (purgeExpiredMissionVideos()).
            'purged'             => $row['file_purged_at'] !== null,
            'user_name'          => $row['user_name'],
            'user_id'            => (int) $row['user_id'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => $row['codename'] ? teamLabel($row['codename'], $row['team_number']) : null,
            'time'               => date('d/m H:i', strtotime($row['created_at'])),
            'lat'                => $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng'                => $row['lng'] !== null ? (float) $row['lng'] : null,
            'accuracy_m'         => $row['accuracy_m'] !== null ? (int) round((float) $row['accuracy_m']) : null,
            'can_delete'         => $canManageWarRoom || (int) $row['user_id'] === $currentUserId,
            'is_poi'             => $row['poi_id'] !== null,
            'poi_note'           => $row['poi_note'],
        ];
    }, $rows);
}

/**
 * How many days a mission's VIDEOS are kept after the mission closes (setting
 * mission_video_retention_days, default 30; 0 switches the sweep off). Photos
 * are not subject to it. See purgeExpiredMissionVideos().
 */
function missionVideoRetentionDays(): int {
    return max(0, min(3650, (int) getSetting('mission_video_retention_days', '30')));
}

/**
 * Retention sweep for mission videos, run from the daily cron
 * (cron_media_purge.php): once a mission is CLOSED or COMPLETED and
 * missionVideoRetentionDays() days have passed, the video FILES are deleted.
 * Photos stay. The row, the poster frame (thumb_stored_name) and the note stay
 * too, with file_purged_at set, so the archive can still say that a video
 * existed, who took it and when — and so it is not looked at again tomorrow.
 *
 * "Since the mission closed" is missions.updated_at: closing a mission always
 * sets it to NOW(), and there is no closed_at column (the status is changed in
 * eight places). updated_at is therefore never EARLIER than the real closing
 * time, so this can only delete late, never early — editing a finished mission
 * restarts its clock.
 *
 * Deletes at most $limit files per run so a long-neglected install cannot spend
 * the whole cron on it; the next run carries on. A file that cannot be removed
 * is NOT marked as purged, so it is retried.
 *
 * @param string|null $dir  where the files live; tests pass a temp directory
 * @param int|null    $days retention override; null = the setting. 0 = off.
 * @return array{days:int, deleted:int, already_gone:int, failed:int}
 */
function purgeExpiredMissionVideos(?string $dir = null, int $limit = 200, ?int $days = null): array {
    $days   = $days ?? missionVideoRetentionDays();
    $result = ['days' => $days, 'deleted' => 0, 'already_gone' => 0, 'failed' => 0];
    if ($days === 0) {
        return $result;
    }
    $dir = rtrim($dir ?? (__DIR__ . '/../uploads/mission-photos'), '/\\') . '/';

    $rows = dbFetchAll(
        "SELECT p.id, p.stored_name
         FROM mission_photos p
         JOIN missions m ON m.id = p.mission_id
         WHERE p.media_type = 'video' AND p.file_purged_at IS NULL
           AND m.status IN (?, ?) AND m.updated_at < DATE_SUB(NOW(), INTERVAL ? DAY)
         ORDER BY p.id
         LIMIT ?",
        [STATUS_CLOSED, STATUS_COMPLETED, $days, max(1, $limit)]
    );
    foreach ($rows as $row) {
        // basename(): the column is written by the app, but a path that is
        // ever anything else must not be able to leave this directory.
        $name = basename((string) $row['stored_name']);
        $path = $dir . $name;
        if ($name === '' || !is_file($path)) {
            $result['already_gone']++;
        } elseif (@unlink($path)) {
            $result['deleted']++;
        } else {
            $result['failed']++;
            continue;
        }
        dbExecute("UPDATE mission_photos SET file_purged_at = NOW() WHERE id = ?", [(int) $row['id']]);
    }
    return $result;
}

/** How long a generated mission highlight video is kept before the daily sweep deletes it. 0 = off. */
function missionHighlightVideoRetentionDays(): int {
    return max(0, min(3650, (int) getSetting('mission_highlight_video_retention_days', '30')));
}

/**
 * Retention sweep for mission highlight videos, run from the daily cron
 * (cron_media_purge.php): once missionHighlightVideoRetentionDays() days have
 * passed since a video was generated, its FILE and ROW are both deleted.
 *
 * Unlike purgeExpiredMissionVideos() (raw field videos), there is no gallery
 * value in keeping a dead row around here — one video per mission, replaced
 * on every regenerate — so this deletes outright rather than flagging.
 *
 * @param string|null $dir  where the files live; tests pass a temp directory
 * @param int|null    $days retention override; null = the setting. 0 = off.
 * @return array{days:int, deleted:int, already_gone:int, failed:int}
 */
function purgeExpiredMissionHighlightVideos(?string $dir = null, int $limit = 200, ?int $days = null): array {
    $days   = $days ?? missionHighlightVideoRetentionDays();
    $result = ['days' => $days, 'deleted' => 0, 'already_gone' => 0, 'failed' => 0];
    if ($days === 0) {
        return $result;
    }
    $dir = rtrim($dir ?? (__DIR__ . '/../uploads/mission-highlight-videos'), '/\\') . '/';

    $rows = dbFetchAll(
        "SELECT id, stored_name FROM mission_highlight_videos
         WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
         ORDER BY id LIMIT ?",
        [$days, max(1, $limit)]
    );
    foreach ($rows as $row) {
        // basename(): the column is written by the app, but a path that is
        // ever anything else must not be able to leave this directory.
        $name = basename((string) $row['stored_name']);
        $path = $dir . $name;
        if ($name === '' || !is_file($path)) {
            $result['already_gone']++;
        } elseif (@unlink($path)) {
            $result['deleted']++;
        } else {
            $result['failed']++;
            continue;
        }
        dbExecute("DELETE FROM mission_highlight_videos WHERE id = ?", [(int) $row['id']]);
    }
    return $result;
}

/**
 * Replaces this mission's highlight video with a newly generated one: deletes
 * the previous file (if any) and row, then inserts the new row. The UNIQUE KEY
 * on mission_id makes "one per mission" structural, not just a convention this
 * function happens to follow.
 */
function saveMissionHighlightVideo(int $missionId, int $createdBy, string $storedName, string $orientation, ?string $musicTrackId): int {
    $dir = __DIR__ . '/../uploads/mission-highlight-videos/';
    $old = dbFetchOne("SELECT stored_name FROM mission_highlight_videos WHERE mission_id = ?", [$missionId]);
    if ($old) {
        $oldPath = $dir . basename((string) $old['stored_name']);
        if (is_file($oldPath)) {
            @unlink($oldPath);
        }
        dbExecute("DELETE FROM mission_highlight_videos WHERE mission_id = ?", [$missionId]);
    }
    return (int) dbInsert(
        "INSERT INTO mission_highlight_videos (mission_id, stored_name, orientation, music_track_id, created_by)
         VALUES (?, ?, ?, ?, ?)",
        [$missionId, $storedName, $orientation, $musicTrackId, $createdBy]
    );
}

/** The current highlight video row for a mission, with the creator's name, or null if none exists yet. */
function loadMissionHighlightVideo(int $missionId): ?array {
    $row = dbFetchOne(
        "SELECT v.id, v.stored_name, v.orientation, v.music_track_id, v.created_at, u.name AS created_by_name
         FROM mission_highlight_videos v
         LEFT JOIN users u ON u.id = v.created_by
         WHERE v.mission_id = ?",
        [$missionId]
    );
    return $row ?: null;
}

/**
 * Every photo and video of a mission for the archive (command staff), oldest
 * first — all of them, unlike loadMissionPhotosForUser()'s newest-30 live
 * gallery, and including the ones sent in answer to an order or taken at a
 * route point. A video whose file the retention sweep has removed comes back
 * with 'purged' => true; one still waiting carries the date it will go.
 */
function loadMissionMediaForArchive(int $missionId): array {
    $mission = dbFetchOne("SELECT status, updated_at FROM missions WHERE id = ?", [$missionId]);
    $days = missionVideoRetentionDays();
    $expiresTs = ($mission && $days > 0 && in_array($mission['status'], [STATUS_CLOSED, STATUS_COMPLETED], true))
        ? strtotime($mission['updated_at'] . " +{$days} days") : null;

    $rows = dbFetchAll(
        "SELECT p.id, p.media_type, p.thumb_stored_name, p.lat, p.lng, p.accuracy_m, p.created_at, p.poi_id, p.poi_note,
                p.order_id, p.route_waypoint_id, p.file_purged_at, u.name AS user_name,
                mt.codename, mt.team_number, o.task_text, w.seq AS waypoint_seq, w.label AS waypoint_label
         FROM mission_photos p
         JOIN users u ON u.id = p.user_id
         LEFT JOIN mission_team_members mtm ON mtm.user_id = p.user_id AND mtm.mission_id = p.mission_id
         LEFT JOIN mission_teams mt ON mt.id = mtm.team_id
         LEFT JOIN mission_orders o ON o.id = p.order_id
         LEFT JOIN mission_route_waypoints w ON w.id = p.route_waypoint_id
         WHERE p.mission_id = ?
         ORDER BY p.created_at ASC, p.id ASC",
        [$missionId]
    );

    return array_map(function ($row) use ($expiresTs) {
        $isVideo = $row['media_type'] === 'video';
        $purged  = $isVideo && $row['file_purged_at'] !== null;
        // What the item was a response to, in a few words.
        $context = null;
        if ($row['route_waypoint_id'] !== null) {
            $context = trim('#' . (int) $row['waypoint_seq'] . ' ' . (string) $row['waypoint_label']);
        } elseif ($row['order_id'] !== null) {
            $context = trim((string) $row['task_text']);
        } elseif ($row['poi_id'] !== null) {
            $context = trim((string) $row['poi_note']);
        }
        return [
            'id'          => (int) $row['id'],
            'media_type'  => $row['media_type'],
            'has_thumb'   => $row['thumb_stored_name'] !== null,
            'purged'      => $purged,
            'expires'     => ($isVideo && !$purged && $expiresTs) ? date('d/m/Y', $expiresTs) : null,
            'user_name'   => $row['user_name'],
            'team_label'  => $row['codename'] ? teamLabel($row['codename'], $row['team_number']) : null,
            'time'        => date('d/m H:i', strtotime($row['created_at'])),
            'lat'         => $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng'         => $row['lng'] !== null ? (float) $row['lng'] : null,
            'context'     => $context !== '' ? $context : null,
            'is_poi'      => $row['poi_id'] !== null,
        ];
    }, $rows);
}

/**
 * Action Room: the small JPEG behind every photo drawn as a tile — the media
 * gallery, the POI and route strips, the broadcast card, and mission-stats'
 * own gallery and map popups.
 *
 * Those tiles are between 50 and 120 pixels, and every one of them used to
 * download the full stored image: 1920px on its long edge, because that is
 * what compressPhotoForUpload() produces. A 30-item gallery was ~12MB of
 * photograph to draw 30 stamps, re-decoded by the browser on every render.
 *
 * Generated on first request rather than at upload time, deliberately:
 *   - it backfills every photo already on disk, with no migration to run, and
 *   - the work lands on a coordinator's browser rather than on the volunteer's
 *     phone mid-upload, on whatever signal the field has.
 * The cost is paid once per photo, by whoever views it first.
 *
 * Returns the absolute path of a usable thumbnail, or null. Null is not an
 * error — it means "serve the original instead", and every failure path
 * returns it: no GD, an unreadable or corrupt file, an image large enough to
 * be a decompression bomb, a full disk. A thumbnail is an optimisation, and it
 * must never be able to make a photo unviewable.
 */
function ensureMissionPhotoThumbnail(array $photo): ?string {
    $dir = __DIR__ . '/../uploads/mission-photos/';
    $staleName = (string) ($photo['thumb_stored_name'] ?? '');

    if ($staleName !== '') {
        $existing = $dir . basename($staleName);
        if (is_file($existing) && is_readable($existing)) {
            return $existing;
        }
    }

    // A video's thumbnail is the poster frame its uploader captured
    // client-side (see mission-photo.php's 'upload' action). There is no frame
    // to extract server-side without ffmpeg, so a video that arrived without
    // one simply has no thumbnail, exactly as before.
    if (($photo['media_type'] ?? '') !== 'photo' || !function_exists('imagecreatefromstring')) {
        return null;
    }

    $sourcePath = $dir . basename((string) ($photo['stored_name'] ?? ''));
    if (!is_file($sourcePath) || !is_readable($sourcePath)) {
        return null;
    }

    // Dimensions read before decoding, not after: imagecreatefromstring()
    // allocates 4 bytes per pixel, so a 50MP image is 200MB of memory and
    // would take the whole request down with it. Nothing that large is a field
    // photo — the client caps its uploads at 1920px on the long edge.
    $info = @getimagesize($sourcePath);
    if ($info === false || $info[0] < 1 || $info[1] < 1 || ($info[0] * $info[1]) > 50000000) {
        return null;
    }

    $source = @imagecreatefromstring((string) file_get_contents($sourcePath));
    if (!$source instanceof GdImage) {
        return null;
    }

    $scale = min(1, MISSION_PHOTO_THUMB_LONG_EDGE / max($info[0], $info[1]));
    $width = max(1, (int) round($info[0] * $scale));
    $height = max(1, (int) round($info[1] * $scale));

    $thumb = imagecreatetruecolor($width, $height);
    // Flattened onto white first: the output is JPEG, which has no alpha
    // channel, so a transparent PNG source would otherwise come out black.
    imagefilledrectangle($thumb, 0, 0, $width, $height, imagecolorallocate($thumb, 255, 255, 255));
    imagecopyresampled($thumb, $source, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
    imagedestroy($source);

    // A browser honours a JPEG's EXIF orientation tag when it renders it
    // (image-orientation: from-image has been the CSS default for years); GD
    // does not. Without this, a photo from a phone that records orientation
    // instead of rotating pixels shows upright everywhere in the app and
    // sideways in its own thumbnail. Applied to the thumbnail rather than the
    // source because it is 16x smaller; rotation only swaps the two sides, so
    // the result still fits inside the same long-edge box.
    $orientation = 1;
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($sourcePath);
        if (!empty($exif['Orientation'])) {
            $orientation = (int) $exif['Orientation'];
        }
    }
    if (in_array($orientation, [2, 5, 7], true)) {
        imageflip($thumb, IMG_FLIP_HORIZONTAL);
    } elseif ($orientation === 4) {
        imageflip($thumb, IMG_FLIP_VERTICAL);
    }
    // imagerotate() turns counter-clockwise, the EXIF table is clockwise.
    $angle = [3 => 180, 5 => 90, 6 => -90, 7 => -90, 8 => 90][$orientation] ?? 0;
    if ($angle !== 0) {
        $rotated = imagerotate($thumb, $angle, 0);
        if ($rotated instanceof GdImage) {
            imagedestroy($thumb);
            $thumb = $rotated;
        }
    }

    $thumbName = 'mphoto_' . (int) ($photo['mission_id'] ?? 0) . '_' . time()
        . '_' . bin2hex(random_bytes(4)) . '_thumb.jpg';
    $tempPath = $dir . $thumbName . '.tmp';
    $written = @imagejpeg($thumb, $tempPath, MISSION_PHOTO_THUMB_QUALITY);
    imagedestroy($thumb);
    if (!$written) {
        @unlink($tempPath);
        return null;
    }
    // Renamed into place rather than written there, so a second request for
    // the same photo can never read a half-written JPEG. The name is unique,
    // so the rename never overwrites anything.
    if (!@rename($tempPath, $dir . $thumbName)) {
        @unlink($tempPath);
        return null;
    }

    // The row already named a thumbnail, it was just missing from disk (a
    // restore that skipped uploads/, a manual cleanup). Replace it outright —
    // the compare-and-set below would refuse, and the photo would then
    // regenerate a thumbnail it could never record, on every single view.
    if ($staleName !== '') {
        dbExecute(
            "UPDATE mission_photos SET thumb_stored_name = ? WHERE id = ?",
            [$thumbName, (int) $photo['id']]
        );
        return $dir . $thumbName;
    }

    // Compare-and-set, because two coordinators opening the Action Room in the
    // same second both generate one. The loser deletes its own file and uses
    // the winner's, so the row and the disk never disagree and no orphan is
    // left behind.
    $claimed = dbExecute(
        "UPDATE mission_photos SET thumb_stored_name = ? WHERE id = ? AND thumb_stored_name IS NULL",
        [$thumbName, (int) $photo['id']]
    );
    if ($claimed === 0) {
        @unlink($dir . $thumbName);
        $winner = (string) dbFetchValue(
            "SELECT thumb_stored_name FROM mission_photos WHERE id = ?",
            [(int) $photo['id']]
        );
        $winnerPath = $winner !== '' ? $dir . basename($winner) : '';
        return ($winnerPath !== '' && is_file($winnerPath)) ? $winnerPath : null;
    }

    return $dir . $thumbName;
}

/**
 * War Room: load reference photos attached to a Καθολικό Μήνυμα (global
 * broadcast message) — the coordinator-to-field direction, opposite of
 * loadMissionPhotosForUser()'s field-to-coordinator gallery, and always
 * shown in its own card so the two are never confused for one another.
 * Visible to every command-staff/approved-participant viewer alike (no
 * per-viewer filtering, same reasoning as the broadcast itself going to
 * everyone); can_delete is simply $canManageWarRoom since only command
 * staff can ever create one of these in the first place.
 */
/**
 * Live streams for a mission that are not finished yet — both 'requested'
 * (asked, not yet accepted) and 'live' (publishing). Command staff need to see
 * the pending ones too, otherwise a request that is never accepted looks
 * identical to a request that was never sent.
 *
 * seconds_left is computed in SQL against started_at so the server, not the
 * browser clock, decides when MISSION_LIVE_MAX_SECONDS has run out.
 */
function loadActiveLiveStreamsForMission(int $missionId): array {
    return dbFetchAll(
        "SELECT ls.id, ls.user_id, ls.status, ls.started_at,
                u.name, u.is_external, u.guest_country_code,
                vt.name AS home_team_name, vt.color AS home_team_color,
                GREATEST(0, ? - TIMESTAMPDIFF(SECOND, ls.started_at, NOW())) AS seconds_left
         FROM mission_live_streams ls
         JOIN users u ON u.id = ls.user_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         WHERE ls.mission_id = ? AND ls.status <> 'ended'
         ORDER BY ls.id ASC",
        [MISSION_LIVE_MAX_SECONDS, $missionId]
    );
}

/**
 * loadActiveLiveStreamsForMission() plus one synthetic row per drone that is
 * currently live or requested, REGARDLESS of mission_id — a drone's video is
 * not mission-scoped (design doc §2's accepted trade-off: one physical drone
 * is in one place, so whichever mission is open sees it). The synthetic row
 * is shaped to match renderLiveStreams()'s JS expectations for the fields it
 * actually reads (id, status, name, started_at, seconds_left), plus
 * is_drone/drone_id for the two fields the JS needs to route differently.
 */
function loadActiveLiveStreamsForMissionWithDrones(int $missionId): array {
    $rows = loadActiveLiveStreamsForMission($missionId);

    // A drone's 'requested' row shows as a "waiting for pilot" tile in EVERY
    // open mission's Action Room (it isn't mission-scoped), but
    // expireStaleLiveStreams() only ever expires one within the context of
    // the ONE mission that made the request. If that mission closes, is
    // deleted (requested_for_mission_id -> NULL), or is simply never polled
    // again, the row would otherwise sit forever as a tile in every OTHER
    // open mission. Expiring it HERE instead — deliberately NOT scoped to
    // $missionId — means it expires the moment ANY mission's Action Room
    // polls, within the same MISSION_LIVE_REQUEST_EXPIRY_SECONDS window, using
    // the same 'timeout' end_reason expireStaleLiveStreams() already uses.
    dbExecute(
        "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'timeout'
         WHERE status = 'requested'
           AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)",
        [MISSION_LIVE_REQUEST_EXPIRY_SECONDS]
    );

    $droneRows = dbFetchAll(
        "SELECT dls.id, dls.drone_id, dls.status, dls.started_at, d.name
         FROM drone_live_sessions dls
         JOIN drones d ON d.id = dls.drone_id
         WHERE dls.status <> 'ended'
         ORDER BY dls.id ASC"
    );
    foreach ($droneRows as $row) {
        $rows[] = [
            'id'           => 'drone-' . $row['id'],
            'user_id'      => 'drone' . $row['drone_id'],
            'drone_id'     => (int) $row['drone_id'],
            'is_drone'     => true,
            'status'       => $row['status'],
            'started_at'   => $row['started_at'],
            'name'         => $row['name'],
            'is_external'  => 0,
            'guest_country_code' => null,
            'home_team_name'  => null,
            'home_team_color' => null,
            'seconds_left' => null, // a drone's feed has no MISSION_LIVE_MAX_SECONDS cap
        ];
    }
    return $rows;
}

/**
 * The caller's own live stream row for this mission, if one is open. Drives
 * the volunteer-facing card: a pending request they can accept, or a session
 * already running (after a page reload, say).
 */
function loadMyLiveStreamForUser(int $missionId, int $userId): ?array {
    $row = dbFetchOne(
        "SELECT id, status, started_at,
                GREATEST(0, ? - TIMESTAMPDIFF(SECOND, started_at, NOW())) AS seconds_left
         FROM mission_live_streams
         WHERE mission_id = ? AND user_id = ? AND status <> 'ended'
         ORDER BY id DESC LIMIT 1",
        [MISSION_LIVE_MAX_SECONDS, $missionId, $userId]
    );
    return $row ?: null;
}

/**
 * Close live streams that have outrun their limits. Called from the Action
 * Room's own request cycle rather than from cron: this must hold even on an
 * install where nobody ever set cron up, and the only moment it actually
 * matters is while someone is looking at the board.
 *
 * The cap is enforced HERE, not by the browser countdown — that one is
 * decoration. A frozen tab, a tampered clock or a closed laptop must not be
 * able to extend a live camera pointed at a person.
 */
function expireStaleLiveStreams(int $missionId): void {
    $expired = dbFetchAll(
        "SELECT id, user_id FROM mission_live_streams
         WHERE mission_id = ? AND status = 'live' AND started_at IS NOT NULL
           AND TIMESTAMPDIFF(SECOND, started_at, NOW()) >= ?",
        [$missionId, MISSION_LIVE_MAX_SECONDS]
    );
    foreach ($expired as $row) {
        livekitRemoveParticipant($missionId, livekitIdentity((int) $row['user_id'], 'publisher'));
        dbExecute(
            "UPDATE mission_live_streams SET status = 'ended', ended_at = NOW(), end_reason = 'timeout'
             WHERE id = ? AND status <> 'ended'",
            [$row['id']]
        );
    }

    // Asked but never answered. Nothing to disconnect — no session was ever
    // created — so this is a plain database close.
    dbExecute(
        "UPDATE mission_live_streams SET status = 'ended', ended_at = NOW(), end_reason = 'timeout'
         WHERE mission_id = ? AND status = 'requested'
           AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)",
        [$missionId, MISSION_LIVE_REQUEST_EXPIRY_SECONDS]
    );

    // Same "asked but never answered" rule, for a drone request made from
    // this mission. A drone session that went LIVE is never touched here —
    // only mission-live-webhook.php (or an explicit stop) ends a live one,
    // since this function has no way to know whether the feed is still
    // flowing and must not guess.
    dbExecute(
        "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'timeout'
         WHERE requested_for_mission_id = ? AND status = 'requested'
           AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)",
        [$missionId, MISSION_LIVE_REQUEST_EXPIRY_SECONDS]
    );
}

/**
 * End every open stream for a mission — used when the mission itself closes.
 * A mission that is over must not leave a camera running.
 */
function endAllLiveStreamsForMission(int $missionId, ?int $byUserId = null): int {
    $open = dbFetchAll(
        "SELECT id, user_id, status FROM mission_live_streams WHERE mission_id = ? AND status <> 'ended'",
        [$missionId]
    );
    foreach ($open as $row) {
        if ($row['status'] === 'live') {
            livekitRemoveParticipant($missionId, livekitIdentity((int) $row['user_id'], 'publisher'));
        }
    }
    if ($open) {
        dbExecute(
            "UPDATE mission_live_streams SET status = 'ended', ended_at = NOW(),
                    end_reason = 'mission_closed', ended_by = ?
             WHERE mission_id = ? AND status <> 'ended'",
            [$byUserId, $missionId]
        );
    }
    return count($open);
}

function loadBroadcastPhotosForMission(int $missionId, bool $canManageWarRoom, int $limit = 15): array {
    $rows = dbFetchAll(
        "SELECT p.id, p.created_at, u.name AS user_name, o.task_text AS caption
         FROM mission_photos p
         JOIN mission_orders o ON o.id = p.order_id
         JOIN users u ON u.id = p.user_id
         WHERE p.mission_id = ? AND p.order_id IS NOT NULL
         ORDER BY p.created_at DESC
         LIMIT ?",
        [$missionId, $limit]
    );

    return array_map(fn($row) => [
        'id'         => (int) $row['id'],
        'user_name'  => $row['user_name'],
        'caption'    => $row['caption'],
        'time'       => date('d/m H:i', strtotime($row['created_at'])),
        'can_delete' => $canManageWarRoom,
    ], $rows);
}

/**
 * Action Room: load every shared battle-map annotation (freehand/arrow/text)
 * for a mission. Unlike dispatch points, there's no per-team targeting or
 * per-viewer ack state — every approved participant sees every annotation,
 * and only command staff can create/delete (enforced entirely by whether the
 * drawing toolbar renders at all, not by a per-row flag here).
 */
function loadMissionAnnotationsForMission(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.type, a.geo, a.label, u.name AS created_by_name, a.created_at
         FROM mission_annotations a
         JOIN users u ON u.id = a.created_by
         WHERE a.mission_id = ?
         ORDER BY a.created_at",
        [$missionId]
    );
    return array_map(fn($row) => [
        'id'              => (int) $row['id'],
        'type'            => $row['type'],
        'geo'             => json_decode($row['geo'], true),
        'label'           => $row['label'],
        'created_by_name' => $row['created_by_name'],
        'time'            => date('H:i', strtotime($row['created_at'])),
    ], $rows);
}

/**
 * War Room: load $userId's own personal orders for a mission — the "Οι
 * Εντολές μου" self-service checklist. Covers every order_type that targets
 * one specific recipient and is meaningful to track as "still owed": task,
 * the field-request types (location/photo/video/live), and charge_phone.
 *
 * charge_phone and speak have no fulfilment event of their own — nothing in
 * the app can observe a phone being plugged in, or a person hearing a
 * sentence — so for those two types acknowledging IS completing, and
 * war-room.php's renderer branches on that. Treating them like the rest
 * would leave a row nothing could ever clear.
 *
 * A voice announcement belongs in this card even though it is broadcast-ish,
 * unlike 'message' below, for one reason: it is the only order whose content
 * can be missed entirely and leave no trace. Sound plays once, into whatever
 * the volunteer's surroundings happen to be, and a browser that has not yet
 * seen a tap may refuse to play it at all. The row is where they read it and
 * press play again.
 *
 * 'task' is the only type ever manually completed by the recipient
 * (mission-order.php action=complete) — location/photo/video instead
 * auto-fulfill themselves the moment the real action happens
 * (ping-location.php / mission-photo.php), so the renderer must branch on
 * order_type to know whether a "Ολοκληρώθηκε" button makes sense at all.
 * 'label' is computed here (not client-side) so every consumer — the live
 * war-room.php renderer AND offline.html's cached-snapshot view, which has
 * no access to war-room.php's own t() dictionary — can just display it
 * without each needing its own order_type-to-text mapping.
 *
 * Shared by war-room.php (full render + ajax poll), like
 * loadMissionPhotosForUser above.
 */
function loadMyTaskOrdersForUser(int $missionId, int $userId): array {
    // 'message' and 'return_to_base' are broadcasts: they announce something
    // rather than ask this person for anything. They were once excluded here
    // for that reason, because a row that could never be cleared would hold
    // the volunteer's orders badge on for the rest of the mission — but the
    // exclusion turned out to be the more serious bug of the two. Their ONLY
    // acknowledgement path was the live scrolling banner, and that banner
    // replays nothing: war-room.php starts each page load at MAX(notification
    // id), so a broadcast sent while the volunteer's tab was closed could
    // never be acknowledged by them at all, and the coordinator's «Τι μου
    // ξέφυγε» panel showed it unanswered forever.
    //
    // They are listed now, and the badge problem is solved where it actually
    // belongs: war-room.php treats them as "acknowledgement IS completion"
    // (the same ackCompletes rule 'charge_phone' and 'speak' already use), so
    // the row clears the moment the volunteer presses «Ελήφθη».
    //
    // Anything NEW that asks the volunteer to act belongs in this list —
    // 'live' was added late and missed it, so a request arrived by push with
    // no trace in the volunteer's orders card.
    //
    // 'route' belongs in that card too but not in this query: it lives in
    // mission_routes with its own waypoint UI, so war-room.php folds it in
    // client-side as a summary row — same for assigned sectors, and for
    // dispatch points/areas, which are not mission_orders rows at all.
    $rows = dbFetchAll(
        "SELECT o.id AS order_id, o.order_type, o.task_text, o.created_at, r.acknowledged_at, r.fulfilled_at
         FROM mission_order_recipients r
         JOIN mission_orders o ON o.id = r.order_id
         WHERE o.mission_id = ? AND r.user_id = ? AND o.order_type IN ('task', 'speak', 'location', 'photo', 'video', 'live', 'charge_phone', 'message', 'return_to_base')
         ORDER BY o.created_at DESC",
        [$missionId, $userId]
    );
    $declines = loadActiveOrderDeclines($missionId);

    return array_map(function ($row) use ($declines, $userId) {
        // 'speak' and 'message' join 'task' here: all three store what the
        // coordinator actually typed, and for an announcement the text IS the
        // order — a row reading "Voice Announcement" would hide the one thing
        // the volunteer needs to re-read when the words went past them.
        // war-room.php escapes all three.
        //
        // The fallback is not defensive padding: a photo-only broadcast is a
        // real and supported case (global_message accepts a photo with no
        // text), and it stores NULL in task_text. Without this it would render
        // as an empty row with an acknowledge button and nothing above it.
        $freeText = in_array($row['order_type'], ['task', 'speak', 'message'], true)
            ? trim((string) $row['task_text'])
            : '';
        return [
            'order_id'        => (int) $row['order_id'],
            'order_type'      => $row['order_type'],
            'task_text'       => $row['task_text'],
            'label'           => $freeText !== '' ? $freeText : t('order.' . $row['order_type'] . '.title'),
            'sent_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'acknowledged_at' => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
            'fulfilled_at'    => $row['fulfilled_at'] ? date('d/m H:i', strtotime($row['fulfilled_at'])) : null,
            // «Δεν μπορώ» (orderDeclineTarget()): offered on the orders that
            // ask for action, until they are done.
            'can_decline'     => in_array($row['order_type'], ORDER_DECLINE_ORDER_TYPES, true) && !$row['fulfilled_at'],
            'declined'        => $declines['order:' . (int) $row['order_id']]['u' . $userId] ?? null,
        ];
    }, $rows);
}

/**
 * How many of each kind of order the acknowledgement panel tracks at once.
 *
 * Deliberately a hard cap rather than a time window. A window would have to be
 * expressed relative to now(), and every value in this payload is hashed to
 * decide whether the 5s poll needs to re-send 51KB (see war-room.php's
 * $payloadHash) — a sliding cutoff changes the hash on a tick where nothing
 * actually happened, which quietly turns the whole caching layer off. Newest-N
 * depends only on real events, so a quiet mission re-sends nothing at all.
 *
 * Nothing is lost when an unanswered order falls off the end: «Τι μου ξέφυγε»
 * (buildMissionAssistantPanel) lists every order nobody has confirmed, with no
 * cap and no dismissal, and that is the right place for a backlog. This panel
 * is for what is happening now.
 */
const ACK_TRACKER_MAX_PER_KIND = 12;

/**
 * Order types that get an acknowledgement card — every type a volunteer can
 * press «Ελήφθη» on.
 *
 * 'location', 'photo' and 'video' were left out at first, on the argument that
 * a request for data is answered by the data: the GPS pin lands on the map, the
 * photo lands in the gallery, and a tickbox saying the volunteer saw the
 * request adds a weaker second answer to a question already answered better.
 *
 * That argument confuses two different questions. "Has the photo arrived?" is
 * indeed answered by the photo. "Has anyone picked this up?" is not, and it is
 * the more urgent of the two — it is the one a coordinator asks in the first
 * minute, while the gallery is still empty and there is nothing to distinguish
 * a volunteer who is climbing to a vantage point from one whose phone is face
 * down in a pack. The card answers that question and keeps answering it until
 * the data lands. They are in.
 */
const ACK_TRACKER_ORDER_TYPES = [
    'task', 'speak', 'message', 'return_to_base', 'route', 'live', 'charge_phone',
    'location', 'photo', 'video',
];

/**
 * Order types whose card carries a second, per-person stage after «Ελήφθη»:
 * the thing actually being done. A task is done when its recipient presses
 * «Ολοκληρώθηκε»; the other four when the location, photo, video or stream
 * lands (fulfilled_at, stamped by whatever received it).
 *
 * Every other tracked type has no such event — nothing can observe a sentence
 * being heard or a phone being plugged in — so for those, as in «Οι Εντολές
 * μου», the acknowledgement IS the completion. A route has stages of its own
 * (its points) and does not use this.
 */
const ACK_TRACKER_FULFIL_TYPES = ['task', 'location', 'photo', 'video', 'live'];

/**
 * Every order/sector/dispatch this mission is currently waiting on, each with
 * the full list of people it went to and whether each of them has confirmed.
 *
 * This is what replaced the «Ελήφθη» scrolling banners. The banner could only
 * ever say "someone confirmed", one row at a time, expiring after 60 seconds;
 * the question a coordinator actually has is the opposite one — who has NOT
 * confirmed — and no amount of scrolling text can answer it, because the people
 * who are silent generate no events.
 *
 * Command staff only. Every query here reads other people's names across the
 * whole mission; a volunteer's tab must neither pay for it nor receive it.
 *
 * Three sources, because "an order" is three different tables in this app:
 *   · mission_orders + mission_order_recipients — tasks, announcements,
 *     broadcasts, battery alerts, live-video requests, and route orders (a
 *     route is a mission_orders row of type 'route' plus its own waypoints).
 *   · mission_search_sectors — one acknowledged_at for the whole sector, not
 *     one per person, so its card carries a single row naming the team. That
 *     is honest about what was actually recorded; inventing a tick for every
 *     member because one of them pressed the button would not be.
 *   · mission_dispatch_points + mission_dispatch_receipts — receipts only.
 *     mission_dispatch_acks is arrival («Έφτασα»), a different event that
 *     keeps its banner.
 *
 * Every card also carries the order's stages after «Ελήφθη», so the same card
 * follows the order to its end: a route's points one by one, a sector's
 * Καθ' οδόν → Σε εξέλιξη → Ολοκληρώθηκε, a dispatch's per-team steps, and for
 * a task or a request for data, who has actually done it. 'finished' says
 * whether there is anything left to wait for — the page reopens a card after
 * a refresh until it is, not merely until everyone has pressed «Ελήφθη».
 * A «Δεν μπορώ» finishes its share: the order is back with command, which got
 * its own loud alert and acts with the existing tools.
 */
function loadAckTrackerCardsForMission(int $missionId): array {
    $cards = [];
    // «Δεν μπορώ»: a person (or a team) who answered that way has answered, so
    // their box shows ✗ rather than staying empty, and the card lists why.
    $declines = loadActiveOrderDeclines($missionId);

    // ── Orders (incl. routes) ───────────────────────────────────────────────
    $placeholders = implode(',', array_fill(0, count(ACK_TRACKER_ORDER_TYPES), '?'));
    $orderSelect = "SELECT o.id, o.order_type, o.task_text, UNIX_TIMESTAMP(o.created_at) AS ts,
                cu.name AS by_name, rt.title AS route_title, rt.id AS route_id,
                UNIX_TIMESTAMP(rt.completed_at) AS route_completed_ts,
                UNIX_TIMESTAMP(rt.cancelled_at) AS route_cancelled_ts
         FROM mission_orders o
         JOIN users cu ON cu.id = o.created_by
         LEFT JOIN mission_routes rt ON rt.order_id = o.id";
    $orders = dbFetchAll(
        "{$orderSelect}
         WHERE o.mission_id = ? AND o.order_type IN ({$placeholders})
         ORDER BY o.created_at DESC, o.id DESC
         LIMIT " . ACK_TRACKER_MAX_PER_KIND,
        array_merge([$missionId], ACK_TRACKER_ORDER_TYPES)
    );
    // A route still being walked stays in the payload however many orders
    // have gone out since. A patrol runs for an hour; twelve location requests
    // and messages go by in ten minutes, and a card that has fallen out of the
    // payload stays on screen FROZEN at whatever point it had reached — the
    // coordinator would be reading «Σημείο 1» while the team is at point 4.
    // Still a newest-N cap, so the payload stays independent of now().
    $openRoutes = dbFetchAll(
        "{$orderSelect}
         WHERE o.mission_id = ? AND o.order_type = 'route'
           AND rt.id IS NOT NULL AND rt.completed_at IS NULL AND rt.cancelled_at IS NULL
         ORDER BY o.created_at DESC, o.id DESC
         LIMIT " . ACK_TRACKER_MAX_PER_KIND,
        [$missionId]
    );
    $loadedOrderIds = array_flip(array_map(fn($o) => (int) $o['id'], $orders));
    foreach ($openRoutes as $openRoute) {
        if (!isset($loadedOrderIds[(int) $openRoute['id']])) {
            $orders[] = $openRoute;
        }
    }

    if ($orders) {
        $orderIds = array_map(fn($o) => (int) $o['id'], $orders);
        $idPlaceholders = implode(',', array_fill(0, count($orderIds), '?'));
        // One query for every card's recipients rather than one per card:
        // this runs on every 5s poll of every open command-staff tab, and the
        // Action Room has already had one connection-exhaustion incident.
        $recipientRows = dbFetchAll(
            "SELECT r.order_id, r.user_id, u.name, mt.codename, mt.team_number,
                    UNIX_TIMESTAMP(r.acknowledged_at) AS ack_ts,
                    UNIX_TIMESTAMP(r.fulfilled_at) AS done_ts
             FROM mission_order_recipients r
             JOIN users u ON u.id = r.user_id
             LEFT JOIN mission_teams mt ON mt.id = r.team_id
             WHERE r.order_id IN ({$idPlaceholders})
             ORDER BY u.name ASC",
            $orderIds
        );
        $routeIdByOrder = [];
        $orderTypeById = [];
        foreach ($orders as $order) {
            $orderTypeById[(int) $order['id']] = $order['order_type'];
            if ($order['route_id'] !== null) {
                $routeIdByOrder[(int) $order['id']] = (int) $order['route_id'];
            }
        }
        $byOrder = [];
        foreach ($recipientRows as $row) {
            $orderId = (int) $row['order_id'];
            // A route is declined by its whole group (scope 'all'); any other
            // order by the one person.
            $declined = isset($routeIdByOrder[$orderId])
                ? isset($declines['route:' . $routeIdByOrder[$orderId]]['all'])
                : isset($declines['order:' . $orderId]['u' . (int) $row['user_id']]);
            $byOrder[$orderId][] = [
                'name'     => $row['name'],
                'team'     => $row['codename'] !== null ? teamLabel($row['codename'], $row['team_number']) : null,
                'ack_ts'   => $row['ack_ts'] !== null ? (int) $row['ack_ts'] : null,
                // Only where it means "did it". A route stamps fulfilled_at on
                // every recipient when the ROUTE closes, which its points
                // already show; the ack-only types never stamp it at all.
                'done_ts'  => $row['done_ts'] !== null && in_array($orderTypeById[$orderId] ?? '', ACK_TRACKER_FULFIL_TYPES, true)
                    ? (int) $row['done_ts'] : null,
                'declined' => $declined,
            ];
        }

        // Every point of every route on the list, in order, with how far the
        // team has got at each. Progress is TEAM state (first member to report
        // moves everyone), so it is one row per point, not a box per person.
        $pointsByRoute = [];
        if ($routeIdByOrder) {
            $routeIds = array_values(array_unique($routeIdByOrder));
            $routePlaceholders = implode(',', array_fill(0, count($routeIds), '?'));
            $pointRows = dbFetchAll(
                "SELECT w.route_id, w.seq, w.label,
                        UNIX_TIMESTAMP(p.departed_at) AS departed, UNIX_TIMESTAMP(p.arrived_at) AS arrived,
                        UNIX_TIMESTAMP(p.completed_at) AS completed, UNIX_TIMESTAMP(p.skipped_at) AS skipped,
                        UNIX_TIMESTAMP(p.cant_at) AS cant, UNIX_TIMESTAMP(p.unlocked_at) AS unlocked
                 FROM mission_route_waypoints w
                 LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
                 WHERE w.route_id IN ({$routePlaceholders})
                 ORDER BY w.route_id, w.seq",
                $routeIds
            );
            $asTs = fn($v) => $v !== null ? (int) $v : null;
            foreach ($pointRows as $row) {
                $pointsByRoute[(int) $row['route_id']][] = [
                    'seq'       => (int) $row['seq'],
                    'label'     => $row['label'] !== null && trim((string) $row['label']) !== ''
                        ? $row['label']
                        : t('route.waypoint_fallback_label', ['seq' => (int) $row['seq']]),
                    'departed'  => $asTs($row['departed']),
                    'arrived'   => $asTs($row['arrived']),
                    'completed' => $asTs($row['completed']),
                    'skipped'   => $asTs($row['skipped']),
                    // «Δεν μπορώ» at the point, and command's «Ξεκλείδωμα».
                    'cant'      => $asTs($row['cant']),
                    'unlocked'  => $asTs($row['unlocked']),
                ];
            }
        }

        foreach ($orders as $order) {
            $people = $byOrder[(int) $order['id']] ?? [];
            // An order with no recipient rows at all is not a card. It can
            // happen legitimately — a broadcast sent when nobody was on shift
            // — and a card listing nobody would be a permanently 0/0 box the
            // admin can only close by hand.
            if (!$people) {
                continue;
            }
            // Same rule loadMyTaskOrdersForUser uses: for the three types
            // where the coordinator typed the words, the words ARE the order,
            // and a card reading "Voice Announcement" would hide the one thing
            // worth reading. A route shows its own title for the same reason.
            $freeText = in_array($order['order_type'], ['task', 'speak', 'message'], true)
                ? trim((string) $order['task_text'])
                : ($order['order_type'] === 'route' ? trim((string) $order['route_title']) : '');

            $route = null;
            if ($order['route_id'] !== null) {
                $routeCompleted = $order['route_completed_ts'] !== null ? (int) $order['route_completed_ts'] : null;
                $routeCancelled = $order['route_cancelled_ts'] !== null ? (int) $order['route_cancelled_ts'] : null;
                $route = [
                    'points'    => $pointsByRoute[(int) $order['route_id']] ?? [],
                    'completed' => $routeCompleted,
                    'cancelled' => $routeCancelled,
                ];
                $finished = $routeCompleted !== null || $routeCancelled !== null
                    || isset($declines['route:' . (int) $order['route_id']]['all']);
            } elseif (in_array($order['order_type'], ACK_TRACKER_FULFIL_TYPES, true)) {
                $finished = !array_filter($people, fn($p) => $p['done_ts'] === null && !$p['declined']);
            } else {
                // Acknowledging IS completing for these (and for a route order
                // whose route row has since been deleted: nothing left to walk).
                $finished = !array_filter($people, fn($p) => $p['ack_ts'] === null && !$p['declined']);
            }

            $cards[] = [
                'key'     => 'order:' . (int) $order['id'],
                'kind'    => $order['order_type'],
                'title'   => t('order.' . $order['order_type'] . '.card_title'),
                'detail'  => $freeText !== '' ? $freeText : null,
                'ts'      => (int) $order['ts'],
                'by'      => $order['by_name'],
                'people'  => $people,
                'declines' => array_values($declines[$order['route_id'] !== null ? 'route:' . (int) $order['route_id'] : 'order:' . (int) $order['id']] ?? []),
                'route'   => $route,
                'finished' => $finished,
            ];
        }
    }

    // ── Search sectors ──────────────────────────────────────────────────────
    // COALESCE on status_updated_at, not created_at: a sector is usually drawn
    // long before it is handed to a team, and the card is about the handover.
    $sectors = dbFetchAll(
        "SELECT s.id, s.label, s.team_id, s.status, UNIX_TIMESTAMP(COALESCE(s.status_updated_at, s.created_at)) AS ts,
                UNIX_TIMESTAMP(s.acknowledged_at) AS ack_ts,
                au.name AS ack_name, cu.name AS by_name, mt.codename, mt.team_number
         FROM mission_search_sectors s
         LEFT JOIN users au ON au.id = s.acknowledged_by
         LEFT JOIN users cu ON cu.id = s.created_by
         JOIN mission_teams mt ON mt.id = s.team_id
         WHERE s.mission_id = ? AND s.status <> 'not_started'
         ORDER BY COALESCE(s.status_updated_at, s.created_at) DESC, s.id DESC
         LIMIT " . ACK_TRACKER_MAX_PER_KIND,
        [$missionId]
    );
    // When each sector last entered each status, from the append-only log.
    // Latest, not first: a sector sent back for a recheck and walked again
    // should show when it was walked THIS time.
    $sectorLog = [];
    if ($sectors) {
        $sectorIds = array_map(fn($s) => (int) $s['id'], $sectors);
        $sectorPlaceholders = implode(',', array_fill(0, count($sectorIds), '?'));
        foreach (dbFetchAll(
            "SELECT sector_id, to_status, UNIX_TIMESTAMP(MAX(created_at)) AS ts
             FROM mission_sector_status_log
             WHERE sector_id IN ({$sectorPlaceholders})
             GROUP BY sector_id, to_status",
            $sectorIds
        ) as $row) {
            $sectorLog[(int) $row['sector_id']][$row['to_status']] = (int) $row['ts'];
        }
    }
    foreach ($sectors as $sector) {
        $team = teamLabel($sector['codename'], $sector['team_number']);
        $sectorDecline = $declines['sector:' . (int) $sector['id']]['t' . (int) $sector['team_id']] ?? null;
        $log = $sectorLog[(int) $sector['id']] ?? [];
        $status = $sector['status'];
        // A fresh assignment starts the sector's story over, so a step logged
        // before the latest one belongs to an earlier hand-out. (A team change
        // on a sector already under way writes no 'assigned' row — progress
        // deliberately carries over, see mission-sector.php's assign.)
        $since = $log['assigned'] ?? 0;
        $ladder = ['en_route' => 1, 'in_progress' => 2, 'completed' => 3];
        $currentRank = $ladder[$status] ?? ($status === 'needs_recheck' ? 3 : 0);
        $steps = [];
        foreach ($ladder as $step => $rank) {
            $stepTs = $log[$step] ?? null;
            // Nothing past where the sector stands now: after a recheck sends
            // it back to «Σε εξέλιξη», the old «Ολοκληρώθηκε» is no longer true.
            if ($stepTs === null || $stepTs < $since || $rank > $currentRank) {
                continue;
            }
            $steps[] = ['status' => $step, 'ts' => $stepTs];
        }
        if ($status === 'needs_recheck' && isset($log['needs_recheck'])) {
            $steps[] = ['status' => 'needs_recheck', 'ts' => $log['needs_recheck']];
        }
        $cards[] = [
            'key'    => 'sector:' . (int) $sector['id'],
            'kind'   => 'sector',
            'title'  => t('order.sector.card_title'),
            'detail' => $sector['label'],
            'ts'     => (int) $sector['ts'],
            'by'     => $sector['by_name'],
            // One row, and it names the team rather than a person, because
            // that is precisely what the column records: whoever pressed the
            // button did it on the team's behalf. Once acknowledged the row
            // says who that was, so the information is not lost — it is just
            // not pretended to be seven separate confirmations.
            'people' => [[
                'name'   => $sector['ack_ts'] !== null && $sector['ack_name']
                    ? $team . ' — ' . $sector['ack_name']
                    : $team,
                'team'   => null,
                'ack_ts' => $sector['ack_ts'] !== null ? (int) $sector['ack_ts'] : null,
                'declined' => $sectorDecline !== null,
            ]],
            'declines' => $sectorDecline !== null ? [$sectorDecline] : [],
            'sector'   => ['status' => $status, 'steps' => $steps],
            'finished' => $status === 'completed' || $sectorDecline !== null,
        ];
    }

    // ── Dispatch points/areas ───────────────────────────────────────────────
    $dispatches = dbFetchAll(
        "SELECT d.id, d.label, d.type, d.team_id, d.created_by, UNIX_TIMESTAMP(d.created_at) AS ts,
                cu.name AS by_name, mt.codename, mt.team_number
         FROM mission_dispatch_points d
         JOIN users cu ON cu.id = d.created_by
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         WHERE d.mission_id = ?
         ORDER BY d.created_at DESC, d.id DESC
         LIMIT " . ACK_TRACKER_MAX_PER_KIND,
        [$missionId]
    );

    if ($dispatches) {
        // A dispatch has no recipient table — who it went to is derived, the
        // same way mission-dispatch.php derives it when it sends the alert:
        // the targeted team's approved participants, or every approved
        // participant when it went to all teams. Loaded ONCE for the mission
        // and partitioned in PHP, rather than a query per dispatch.
        $participants = dbFetchAll(
            "SELECT DISTINCT pr.volunteer_id AS user_id, u.name, mtm.team_id, mt.codename, mt.team_number
             FROM participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             JOIN users u ON u.id = pr.volunteer_id
             LEFT JOIN mission_team_members mtm ON mtm.mission_id = s.mission_id AND mtm.user_id = pr.volunteer_id
             LEFT JOIN mission_teams mt ON mt.id = mtm.team_id
             WHERE s.mission_id = ? AND pr.status = ?
             ORDER BY u.name ASC",
            [$missionId, PARTICIPATION_APPROVED]
        );

        $dispatchIds = array_map(fn($d) => (int) $d['id'], $dispatches);
        $idPlaceholders = implode(',', array_fill(0, count($dispatchIds), '?'));
        $receiptRows = dbFetchAll(
            "SELECT dispatch_id, user_id, UNIX_TIMESTAMP(created_at) AS ts
             FROM mission_dispatch_receipts
             WHERE dispatch_id IN ({$idPlaceholders})",
            $dispatchIds
        );
        $receiptTs = [];
        foreach ($receiptRows as $row) {
            $receiptTs[(int) $row['dispatch_id']][(int) $row['user_id']] = (int) $row['ts'];
        }
        // Ξεκινάω / Έφτασα / Ολοκληρώθηκε are one row per team, not a box per
        // person, so they go under the list rather than into it.
        $progressByDispatch = loadDispatchProgress($dispatchIds);
        // A dispatch from before v3.325.0 ended at arrival and has no progress
        // row to say so — only its mission_dispatch_acks. Without this every
        // such dispatch would read as unfinished forever and reopen on every
        // refresh (same legacy rule as loadMissionDispatchesForUser).
        // Keyed to the scope's FIRST arrival, which is the time the card shows.
        $arrivedScopes = [];
        foreach (dbFetchAll(
            "SELECT dispatch_id, team_id, user_id, created_at FROM mission_dispatch_acks
             WHERE dispatch_id IN ({$idPlaceholders}) ORDER BY created_at, id",
            $dispatchIds
        ) as $row) {
            $arrivedScopes[(int) $row['dispatch_id']][dispatchProgressScopeKey(
                $row['team_id'] !== null ? (int) $row['team_id'] : null, (int) $row['user_id']
            )] ??= date('H:i', strtotime($row['created_at']));
        }

        foreach ($dispatches as $dispatch) {
            $teamId = $dispatch['team_id'] !== null ? (int) $dispatch['team_id'] : null;
            $creatorId = (int) $dispatch['created_by'];
            $people = [];
            // Finished when every team (or teamless volunteer) it went to has
            // completed it, said «Δεν μπορώ», or arrived under the old rules.
            $dispatchFinished = true;
            // One step row per team it went to — including a team that has not
            // moved yet. Built from the recipients, not from the progress rows:
            // a progress row only exists once somebody presses «Ξεκινάω», so
            // building from those left the card showing nothing after
            // «Ελήφθη» and gave the coordinator no sign that three more steps
            // were still to come.
            $scopeRows = [];
            foreach ($participants as $participant) {
                $participantId = (int) $participant['user_id'];
                // The sender is excluded here because they were excluded from
                // the alert too (mission-dispatch.php diffs them out) — an
                // admin who is also on the roster cannot confirm receipt of
                // their own dispatch, so a box they can never tick would make
                // every such card permanently incomplete.
                if ($participantId === $creatorId) {
                    continue;
                }
                if ($teamId !== null && (int) ($participant['team_id'] ?? 0) !== $teamId) {
                    continue;
                }
                $participantTeamId = $participant['team_id'] !== null ? (int) $participant['team_id'] : null;
                $scope = dispatchProgressScopeKey($participantTeamId, $participantId);
                $scopeDeclined = isset($declines['dispatch:' . (int) $dispatch['id']][$scope]);
                $scopeProgress = $progressByDispatch[(int) $dispatch['id']][$scope] ?? null;
                $scopeDone = $scopeDeclined
                    || ($scopeProgress !== null && $scopeProgress['completed'] !== null)
                    || ($scopeProgress === null && isset($arrivedScopes[(int) $dispatch['id']][$scope]));
                if (!$scopeDone) {
                    $dispatchFinished = false;
                }
                if (!isset($scopeRows[$scope])) {
                    $legacyArrival = $scopeProgress === null ? ($arrivedScopes[(int) $dispatch['id']][$scope] ?? null) : null;
                    $scopeRows[$scope] = [
                        'label'     => $participant['codename'] !== null
                            ? teamLabel($participant['codename'], $participant['team_number'])
                            : $participant['name'],
                        'departed'  => $scopeProgress['departed'] ?? null,
                        'arrived'   => $scopeProgress['arrived'] ?? $legacyArrival,
                        'completed' => $scopeProgress['completed'] ?? null,
                        // Before v3.325.0 arrival WAS the end: no «Ολοκληρώθηκε»
                        // step to wait for.
                        'legacy'    => $legacyArrival !== null,
                    ];
                }
                $people[] = [
                    'name'   => $participant['name'],
                    'team'   => $participant['codename'] !== null ? teamLabel($participant['codename'], $participant['team_number']) : null,
                    'ack_ts' => $receiptTs[(int) $dispatch['id']][$participantId] ?? null,
                    // The team's answer, so every member of it shows ✗.
                    'declined' => $scopeDeclined,
                ];
            }
            if (!$people) {
                continue;
            }
            // Team order by name, so rows do not swap places between polls.
            uasort($scopeRows, fn($a, $b) => strcmp($a['label'], $b['label']));
            $cards[] = [
                'key'    => 'dispatch:' . (int) $dispatch['id'],
                'kind'   => 'dispatch',
                'title'  => t($dispatch['type'] === 'point' ? 'order.dispatch_point.card_title' : 'order.dispatch_area.card_title'),
                'detail' => $dispatch['label'] !== null && trim((string) $dispatch['label']) !== ''
                    ? $dispatch['label']
                    : ($dispatch['codename'] !== null ? teamLabel($dispatch['codename'], $dispatch['team_number']) : null),
                'ts'     => (int) $dispatch['ts'],
                'by'     => $dispatch['by_name'],
                'people' => $people,
                'progress' => array_values($scopeRows),
                'declines' => array_values($declines['dispatch:' . (int) $dispatch['id']] ?? []),
                'finished' => $dispatchFinished,
            ];
        }
    }

    // Newest first across all three sources, so the card the coordinator just
    // created is the one at the top of the stack.
    usort($cards, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $cards;
}

/**
 * Cache headers for a media file whose bytes can never change, and the 304 that
 * goes with them. Shared by mission-photo-view.php and mission-voice-play.php.
 *
 * $etagSeed identifies WHICH representation is being served, not just which
 * record: one photo id serves both a thumbnail and the full image, and they
 * must not share an ETag.
 *
 * Extracted from mission-photo-view.php, where the reasoning lives in full. The
 * two lines that look like superstition are not:
 *
 *   · header_remove('Expires'/'Pragma') — session_start() stamps every response
 *     with a 1981 Expires and Pragma: no-cache via PHP's default session cache
 *     limiter. Setting Cache-Control does NOT remove them, and a response that
 *     says max-age=86400 while also carrying those two is self-contradictory;
 *     Chrome resolves it conservatively and revalidates every single item.
 *
 *   · Range requests are exempt from the 304 — a browser scrubbing audio or
 *     video sends If-Range, not If-None-Match, and answering a ranged request
 *     with 304 breaks seeking, which is the whole reason Range exists here.
 *
 * Exits with 304 when the client already has the bytes; returns otherwise.
 */
function emitImmutableMediaCacheHeaders(string $path, string $etagSeed): void {
    $mtime = filemtime($path);
    $etag  = '"' . $etagSeed . '-' . filesize($path) . '-' . $mtime . '"';

    header_remove('Expires');
    header_remove('Pragma');

    header('Cache-Control: private, max-age=86400');
    header('Vary: Cookie');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

    if (isset($_SERVER['HTTP_RANGE'])) {
        return;
    }
    foreach (explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) as $candidate) {
        // Strips a weak-validator prefix if the client sent one; the tag
        // itself starts with a quote, so this never eats into it.
        if (ltrim(trim($candidate), 'W/') === $etag) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            http_response_code(304);
            exit;
        }
    }
}

/**
 * Send a media file, honouring a Range request. Always exits.
 *
 * Range support is not an optimisation here: mobile Safari refuses to play
 * <audio> or <video> at all from a source that does not answer ranged
 * requests, so a voice message from the field would be silent on an iPad at
 * the command post. A client that sends no Range header gets the whole file
 * and none of this runs.
 *
 * The caller is responsible for permission, for deciding the MIME type, and
 * for cache headers — all three differ between a field photo and an emergency
 * voice clip, while the byte-pushing below does not.
 */
function streamMediaFileWithRanges(string $filePath, string $mime, string $downloadName): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $fileSize = filesize($filePath);
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . $downloadName . '"');
    header('Accept-Ranges: bytes');

    $rangeHeader = $_SERVER['HTTP_RANGE'] ?? null;
    if ($rangeHeader && preg_match('/bytes=(\d*)-(\d*)/', $rangeHeader, $matches)) {
        if ($matches[1] === '' && $matches[2] !== '') {
            // Suffix-length range (RFC 7233): "bytes=-500" means the last 500
            // bytes of the file, not bytes 0-500. Players seek to this form
            // when scrubbing near the end of a voice message or video.
            $start = max(0, $fileSize - (int) $matches[2]);
            $end   = $fileSize - 1;
        } else {
            $start = $matches[1] === '' ? 0 : (int) $matches[1];
            $end   = $matches[2] === '' ? $fileSize - 1 : (int) $matches[2];
            $end   = min($end, $fileSize - 1);
        }

        if ($start > $end || $start >= $fileSize) {
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            exit;
        }

        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
        header('Content-Length: ' . ($end - $start + 1));

        $handle = fopen($filePath, 'rb');
        fseek($handle, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($handle)) {
            $chunk = min(8192, $remaining);
            echo fread($handle, $chunk);
            $remaining -= $chunk;
            flush();
        }
        fclose($handle);
        exit;
    }

    header('Content-Length: ' . $fileSize);
    readfile($filePath);
    exit;
}

/**
 * War Room: whether $userId has admin/manager-level control of an Action Room
 * (close the mission, broadcast, manage teams, issue orders, view reports, ...).
 * External/guest accounts (users.is_external) are hard-excluded here regardless
 * of hasPagePermission()/responsible_user_id — bootstrap.php's allow-list only
 * restricts *which pages* a guest can reach, this is what stops them gaining
 * admin *powers* once on an allowed one. Concretely: mission-form.php's
 * "Υπεύθυνος Αποστολής" dropdown has no reason to exclude guests by itself
 * (fixed separately, defense-in-depth), so without this check here, picking a
 * partner org's lead as a mission's responsible_user_id would silently hand
 * that guest full Action Room admin powers for that mission.
 */
function canManageActionRoom(?int $responsibleUserId, int $userId): bool {
    if (isExternalGuest()) return false;
    // Only an admin account is ever command staff in the Action Room (v3.389.1).
    // A mission's Υπεύθυνος, a shift leader, or a volunteer whose custom role
    // carries «Διαχείριση Αποστολών» (an Υπεύθυνος ΤΕΠ, say) holds more access
    // elsewhere in the app, but in the Action Room they are a plain user: no
    // command menu, no Διοίκηση tab, no command endpoints.
    if (!isActionRoomAdminAccount()) return false;
    return hasPagePermission('missions_manage') || ($responsibleUserId !== null && $responsibleUserId === $userId);
}

/**
 * Read-only media access for a mission's War Room gallery, ZIP download and
 * highlight video playback - everything canManageActionRoom() already
 * permits, PLUS a plain volunteer account whose custom role was explicitly
 * granted mission_media_view (v3.532.0, mission-media.php's cross-mission
 * hub). Unlike canManageActionRoom(), this one is NOT limited to admin
 * accounts: it grants no Action Room command power at all, only viewing or
 * downloading media someone already captured, so there is nothing here for an
 * admin to additionally lock down per-mission the way canManageActionRoom()
 * does via responsible_user_id. External/guest accounts stay hard-excluded,
 * same reasoning as canManageActionRoom(). Every upload/delete/generate
 * action stays on its own stricter gate (isSystemAdmin() or the uploader) -
 * this function is only ever a second, wider OR on top of a *viewing* check.
 */
function canViewMissionMedia(?int $responsibleUserId, int $userId): bool {
    if (canManageActionRoom($responsibleUserId, $userId)) return true;
    if (isExternalGuest()) return false;
    return hasPagePermission('mission_media_view');
}

/**
 * The account types that count as administrators for the Action Room. Pure on
 * purpose (a role string in, a bool out), so the rule has one definition that
 * canManageActionRoom(), canManageAnyActionRoom(), filterActionRoomManagers()
 * and war-room.php's layout default all share, and a test can pin it without
 * a session.
 */
function isActionRoomAdminRole(?string $role): bool {
    return in_array($role, [ROLE_SYSTEM_ADMIN, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN], true);
}

/**
 * Is the signed-in account an administrator, for Action Room purposes? False
 * while a system admin previews a role, so the preview renders as that role's
 * holder sees it (the same exclusion isAdmin()/isSystemAdmin() make). Note
 * isAdmin() is the WRONG test here: it is true for any account with a
 * custom_role_id, which is exactly the population this rule is about.
 */
function isActionRoomAdminAccount(): bool {
    if (isPreviewMode()) return false;
    $user = getCurrentUser();
    return $user && isActionRoomAdminRole($user['role'] ?? null);
}

/**
 * Same authorization as canManageActionRoom(), but for a mission-independent
 * check (e.g. saving a cross-mission preference like the war room's card
 * layout) — canManageActionRoom(null, $userId) is NOT equivalent, since it
 * silently drops the responsible_user_id path and would 403 a shift leader
 * who manages their own mission's Action Room but holds no sitewide
 * missions_manage permission. This checks that path across every mission.
 */
function canManageAnyActionRoom(int $userId): bool {
    if (isExternalGuest()) return false;
    if (!isActionRoomAdminAccount()) return false;
    if (hasPagePermission('missions_manage')) return true;
    return (bool) dbFetchOne(
        "SELECT 1 FROM missions WHERE responsible_user_id = ? AND deleted_at IS NULL LIMIT 1",
        [$userId]
    );
}

/**
 * War Room: appends an always-visible small badge showing this person's
 * home team (users.volunteer_team_id — "Επίδρασις" for regular members, a
 * partner org for guests; NOT the same as a mission_teams squad) plus their
 * country's flag, at the upper-right of their name (superscript-style, same
 * position the old guest-only org badge always used). $teamColor/$countryCode
 * are optional trailing params so call sites not yet upgraded keep compiling
 * and rendering exactly as before — a byte-identical bare h($name) for
 * regular users, today's plain org-name <sup> for guests.
 *
 * Once upgraded ($teamColor passed), the team name is always shown as
 * visible text next to the flag — for every user, not just guests, per the
 * mission owner's explicit correction after reviewing the shipped feature.
 * Used everywhere a person's name is shown app-wide, including the guest's
 * own profile hero (not just Action Room). Mirrored client-side by the
 * same-named JS function in war-room.php for names that render from a JS
 * poll (chat, media, dispatch, SOS, shortage).
 */
function guestNameHtml(string $name, bool $isExternal, ?string $teamName, ?string $teamColor = null, ?string $countryCode = null): string {
    if ($teamColor === null) {
        // Legacy path — call site not yet upgraded to the team badge/flag.
        if (!$isExternal) {
            return h($name);
        }
        $org = ($teamName !== null && trim($teamName) !== '') ? $teamName : t('guest.org_unknown');
        return h($name) . '<sup class="guest-org-badge" title="' . h(t('guest.org_tooltip', ['org' => $org])) . '">' . h($org) . '</sup>';
    }

    [$bg, $fg] = teamBadgeColors($teamColor);
    // Regular members are always Επίδρασις, a Greek org — fixed, not stored
    // per-row (users.guest_country_code is guest-only data and stays NULL
    // for everyone else), so the flag is hardcoded here rather than left
    // blank for the common case.
    $flag = flagHtml($isExternal ? $countryCode : 'GR');
    $team = ($teamName !== null && trim($teamName) !== '') ? $teamName : t('guest.org_unknown');
    $badge = '<span class="team-name-badge" style="background:' . h($bg) . ';color:' . h($fg) . '" title="' . h($team) . '">' . $flag . h($team) . '</span>';
    return h($name) . ' ' . $badge;
}

/**
 * Every K9 handler in the org, keyed by user id — request-scoped static cache
 * behind a single query.
 *
 * Deliberately NOT threaded through the ~11 SELECTs that already feed
 * guestNameHtml() (participants, teams, chat, dispatch, SOS, shortage,
 * incidents, media, breaches...). Handlers are a handful of people org-wide,
 * so one small query per request is cheaper than three extra columns on every
 * one of those joins — and it keeps k9BadgeHtml() callable from any render
 * site that has a user id in scope, which all of them already do. That's what
 * makes "show it everywhere" a one-line change per call site instead of a
 * signature change rippling through every payload array.
 *
 * Wrapped in a try/catch because bootstrap.php renders names on pages that
 * load before/independently of a successful migration run: if v140 is stuck
 * in its failure cooldown, this degrades to "nobody is a handler" instead of
 * fataling every page in the app that prints a person's name.
 */
function k9Handlers(): array {
    static $handlers = null;
    if ($handlers === null) {
        $handlers = [];
        try {
            $rows = dbFetchAll(
                "SELECT id, dog_name, dog_training FROM users WHERE is_dog_handler = 1 AND deleted_at IS NULL"
            );
            foreach ($rows as $row) {
                $handlers[(int) $row['id']] = [
                    'dog_name'     => $row['dog_name'],
                    'dog_training' => $row['dog_training'],
                ];
            }
        } catch (Throwable $e) {
            $handlers = [];
        }
    }
    return $handlers;
}

/**
 * The 🐕 badge that rides next to a K9 handler's name everywhere a name is
 * rendered — volunteer/guest lists, Action Room (participants, team rosters,
 * map pins, chat, dispatch, SOS), shifts, briefings, the navbar. Returns ''
 * for everyone else, so call sites can append it unconditionally.
 *
 * Emoji rather than a Bootstrap Icon because bi has no dog glyph, and unlike
 * the flag emoji this codebase had to replace with self-hosted SVGs, 🐕
 * renders correctly on Windows/Chrome (war-room already leans on ⭐/🆘/✅).
 *
 * $compact drops the dog's name and keeps only the glyph + tooltip, for the
 * places where the name line is already carrying a team badge and a flag
 * (map marker labels, chat meta lines, team-member chips).
 *
 * $lang pins the tooltip's language instead of following the viewer's, for
 * the deliberately Greek-only archival pages (mission-report-print.php,
 * mission-stats.php) whose output must stay byte-stable no matter who
 * generates it — same reason computeMissionResponseReport() takes one.
 */
function k9BadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string {
    if (!$userId) return '';
    $handler = k9Handlers()[$userId] ?? null;
    if ($handler === null) return '';

    $dogName  = trim((string) ($handler['dog_name'] ?? ''));
    $training = trim((string) ($handler['dog_training'] ?? ''));
    $label    = $dogName !== '' ? $dogName : t('k9.dog_unnamed', [], $lang);
    $tooltip  = $training !== ''
        ? t('k9.badge_tooltip', ['dog' => $label, 'training' => $training], $lang)
        : t('k9.badge_tooltip_no_training', ['dog' => $label], $lang);

    return '<span class="k9-badge" title="' . h($tooltip) . '">🐕'
        . ($compact ? '' : ' ' . h($label)) . '</span>';
}

/**
 * Every home-team captain in the org, keyed by user id — same request-scoped
 * static-cache-behind-one-query shape as k9Handlers(), for the same reason:
 * captains are a handful of people, so one small query per request beats
 * threading an is_team_captain column through every render site's own query.
 * Includes the captain's home team name (volunteer_teams or, for a walk-up
 * Mission Visitor, mission_visitor_tags) so captainBadgeHtml()'s tooltip can
 * name it without any call site passing it in.
 */
function teamCaptains(): array {
    static $captains = null;
    if ($captains === null) {
        $captains = [];
        try {
            $rows = dbFetchAll(
                "SELECT u.id, COALESCE(vt.name, mvt.label) AS team_name
                 FROM users u
                 LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
                 LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
                 WHERE u.is_team_captain = 1 AND u.deleted_at IS NULL"
            );
            foreach ($rows as $row) {
                $captains[(int) $row['id']] = [
                    'team_name' => $row['team_name'],
                ];
            }
        } catch (Throwable $e) {
            $captains = [];
        }
    }
    return $captains;
}

/**
 * The ⭐ badge that rides next to a home-team captain's name everywhere a
 * name is rendered — mirrors k9BadgeHtml() exactly (same signature, same
 * compact/lang behaviour) so it can be appended at every existing
 * k9BadgeHtml() call site with the same arguments. Returns '' for everyone
 * else, so call sites can append it unconditionally.
 *
 * Deliberately unrelated to the ⭐ already used for mission_teams.leader_id
 * (a per-mission Action Room squad leader, picked fresh for every mission —
 * see war-room.php's Ομάδες Αποστολής card). This one is a standing,
 * admin-set property of the person's home team (volunteer_teams/
 * mission_visitor_tags), set on volunteer-form.php — a person can be both,
 * neither, or just one, and both badges may legitimately appear together.
 * Styled as a filled bi-star-fill pill (not the bare ⭐ glyph the mission-team
 * leader line uses) precisely so the two are never visually interchangeable.
 */
function captainBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string {
    if (!$userId) return '';
    $captain = teamCaptains()[$userId] ?? null;
    if ($captain === null) return '';

    $team    = trim((string) ($captain['team_name'] ?? ''));
    $tooltip = $team !== ''
        ? t('captain.badge_tooltip', ['team' => $team], $lang)
        : t('captain.badge_tooltip_no_team', [], $lang);

    return '<span class="captain-badge" title="' . h($tooltip) . '"><i class="bi bi-star-fill"></i>'
        . ($compact ? '' : ' ' . h(t('captain.label', [], $lang))) . '</span>';
}

/**
 * [userId => 'pilot'|'assistant'] for this mission only — unlike
 * k9Handlers()/teamCaptains(), this is NOT an org-wide standing property: it
 * is re-picked every mission on mission_teams.drone_pilot_id/
 * drone_assistant_id (same lifecycle as leader_id). Request-scoped cache
 * keyed by mission id, since a single request only ever renders one mission.
 */
function missionDroneRoles(int $missionId): array {
    static $cache = [];
    if (!isset($cache[$missionId])) {
        $roles = [];
        try {
            $rows = dbFetchAll("SELECT drone_pilot_id, drone_assistant_id FROM mission_teams WHERE mission_id = ?", [$missionId]);
            foreach ($rows as $row) {
                if (!empty($row['drone_pilot_id'])) { $roles[(int) $row['drone_pilot_id']] = 'pilot'; }
                if (!empty($row['drone_assistant_id'])) { $roles[(int) $row['drone_assistant_id']] = 'assistant'; }
            }
        } catch (Throwable $e) {
            $roles = [];
        }
        $cache[$missionId] = $roles;
    }
    return $cache[$missionId];
}

/** 🚁 badge for this mission's drone pilot. Mirrors k9BadgeHtml()'s signature so it slots into the same call sites. */
function dronePilotBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string {
    global $missionId; // every call site that already renders k9BadgeHtml() has $missionId in scope
    if (!$userId || (missionDroneRoles((int) $missionId)[$userId] ?? null) !== 'pilot') {
        return '';
    }
    $tooltip = t('drone.pilot_badge_tooltip', [], $lang);
    return '<span class="drone-pilot-badge" title="' . h($tooltip) . '">🚁' . ($compact ? '' : ' ' . h(t('drone.pilot_label', [], $lang))) . '</span>';
}

/** 🧰 badge for this mission's drone assistant. */
function droneAssistantBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string {
    global $missionId;
    if (!$userId || (missionDroneRoles((int) $missionId)[$userId] ?? null) !== 'assistant') {
        return '';
    }
    $tooltip = t('drone.assistant_badge_tooltip', [], $lang);
    return '<span class="drone-assistant-badge" title="' . h($tooltip) . '">🧰' . ($compact ? '' : ' ' . h(t('drone.assistant_label', [], $lang))) . '</span>';
}

/**
 * Standalone, larger home-team flag+label badge — bigger/bolder sibling of
 * guestNameHtml()'s inline badge, for a spot (e.g. war-room.php's Ομάδες
 * Αποστολής leader line) that wants more visual weight. Deliberately still
 * placed right next to the specific person's name it describes, not floated
 * to a row/card corner: a mission_teams squad can mix people from different
 * home teams (Επίδρασις + a partner org), so a corner tag reads as "this
 * whole team belongs to X" — wrong when the team is mixed. Same flag/fallback
 * rules as guestNameHtml(), intentionally duplicated rather than shared so
 * guestNameHtml()'s many other call sites (chat, dispatch, SOS, profile) are
 * untouched. Pairs with the .team-name-badge-corner CSS in header.php.
 */
function homeTeamCornerBadgeHtml(?string $teamName, ?string $teamColor, bool $isExternal, ?string $countryCode): string {
    if ($teamColor === null) return '';
    [$bg, $fg] = teamBadgeColors($teamColor);
    $flag = flagHtml($isExternal ? $countryCode : 'GR');
    $team = ($teamName !== null && trim($teamName) !== '') ? $teamName : t('guest.org_unknown');
    return '<span class="team-name-badge-corner" style="background:' . h($bg) . ';color:' . h($fg) . '" title="' . h($team) . '">' . $flag . h($team) . '</span>';
}

/**
 * The Teams card's equipment line (v3.488.0): which of the catalog's types ($types, teamEquipmentTypes()) this team
 * currently carries, as small chips, plus - for whoever may change it ($canEdit: command staff for any team, a
 * team's own member for their team alone) - a checklist that posts to mission-team-equipment.php on every change.
 *
 * Mirrored in JS by teamEquipmentHtml()/renderTeamEquipment() for the same reason teamRosterHtml() mirrors the rest
 * of this card: the 5s poll must not wipe what the first paint already drew, and here that matters even more, since
 * an open dropdown must survive a poll tick, not just the chips reading the same.
 */
function teamEquipmentBlockHtml(array $team, array $types, bool $canEdit): string {
    if (empty($types)) {
        return '';
    }
    $activeIds = array_map('intval', $team['equipment'] ?? []);
    $chips = '';
    foreach ($types as $type) {
        if (!in_array((int) $type['id'], $activeIds, true)) continue;
        $chips .= '<span class="badge bg-info-subtle text-info-emphasis border me-1 mb-1">' . h($type['icon']) . ' ' . h($type['name']) . '</span>';
    }
    $edit = '';
    if ($canEdit) {
        $items = '';
        foreach ($types as $type) {
            $checked = in_array((int) $type['id'], $activeIds, true) ? ' checked' : '';
            $id = 'teamEq' . (int) $team['id'] . '_' . (int) $type['id'];
            $items .= '<li class="form-check mb-1 px-2"><input class="form-check-input team-equipment-check" type="checkbox" id="' . $id . '" data-type-id="' . (int) $type['id'] . '"' . $checked . '>'
                . '<label class="form-check-label small" for="' . $id . '">' . h($type['icon']) . ' ' . h($type['name']) . '</label></li>';
        }
        $edit = '<div class="dropdown d-inline-block"><button type="button" class="btn btn-sm btn-link p-0 team-equipment-edit-btn" data-bs-toggle="dropdown" title="' . h(t('teams.equipment.edit_title')) . '">'
            . '<i class="bi bi-plus-circle"></i> ' . h(t('teams.equipment.edit_btn')) . '</button>'
            . '<ul class="dropdown-menu p-1" style="min-width:220px;">' . $items . '</ul></div>';
    }
    return '<div class="w-100 small mt-1 wr-team-equipment" data-team-id="' . (int) $team['id'] . '">'
        . '<span class="wr-team-equipment-chips">' . $chips . '</span>' . $edit . '</div>';
}

/**
 * War Room: every mission team with its leader and full member roster, keyed
 * by team id (not a plain 0-indexed array — war-room.php's lazy
 * briefing-token backfill on the full-page render still needs the id as the
 * array key). Shared by that full-page render and the live ajax=1 poll, so a
 * team's membership or leader changing reaches every other open War Room tab
 * within one poll cycle instead of needing a manual reload.
 */
function loadMissionTeamsForMission(int $missionId): array {
    $teamRows = dbFetchAll(
        "SELECT mt.id, mt.codename, mt.team_number, mt.color, mt.transport, mt.briefing_token, mt.leader_id, l.name AS leader_name,
                l.is_external AS leader_is_external, l.guest_org_name AS leader_guest_org_name, l.guest_country_code AS leader_guest_country_code,
                COALESCE(lht.name, lmvt.label) AS leader_home_team_name, COALESCE(lht.color, lmvt.color) AS leader_home_team_color,
                mtm.user_id, u.name AS member_name, u.is_external AS member_is_external, u.guest_org_name AS member_guest_org_name, u.guest_country_code AS member_guest_country_code,
                COALESCE(mht.name, mmvt.label) AS member_home_team_name, COALESCE(mht.color, mmvt.color) AS member_home_team_color
         FROM mission_teams mt
         LEFT JOIN users l ON l.id = mt.leader_id
         LEFT JOIN volunteer_teams lht ON lht.id = l.volunteer_team_id
         LEFT JOIN mission_visitor_tags lmvt ON lmvt.id = l.mission_visitor_tag_id
         LEFT JOIN mission_team_members mtm ON mtm.team_id = mt.id
         LEFT JOIN users u ON u.id = mtm.user_id
         LEFT JOIN volunteer_teams mht ON mht.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mmvt ON mmvt.id = u.mission_visitor_tag_id
         WHERE mt.mission_id = ?
         ORDER BY mt.created_at, mt.id, u.name",
        [$missionId]
    );
    $teams = [];
    foreach ($teamRows as $row) {
        $tid = (int) $row['id'];
        if (!isset($teams[$tid])) {
            $teams[$tid] = [
                'id' => $tid,
                'codename' => $row['codename'],
                'team_number' => $row['team_number'],
                'color' => $row['color'],
                'transport' => normalizeTeamTransport($row['transport']),
                'briefing_token' => $row['briefing_token'],
                'leader_id' => $row['leader_id'] !== null ? (int) $row['leader_id'] : null,
                'leader_name' => $row['leader_name'],
                'leader_is_external' => (bool) $row['leader_is_external'],
                'leader_guest_org_name' => $row['leader_guest_org_name'],
                'leader_guest_country_code' => $row['leader_guest_country_code'],
                'leader_home_team_name' => $row['leader_home_team_name'],
                'leader_home_team_color' => $row['leader_home_team_color'],
                'members' => [],
            ];
        }
        if ($row['user_id'] !== null) {
            $teams[$tid]['members'][] = [
                'user_id' => (int) $row['user_id'], 'name' => $row['member_name'],
                'is_external' => (bool) $row['member_is_external'], 'guest_org_name' => $row['member_guest_org_name'],
                'guest_country_code' => $row['member_guest_country_code'],
                'home_team_name' => $row['member_home_team_name'], 'home_team_color' => $row['member_home_team_color'],
                // Carried on the member rather than looked up at render time
                // because this same array is both the server-rendered teams
                // card and the 5s poll payload that redraws it — two places
                // that must agree on who is carrying the operation.
                'takes_part' => in_array((int) $row['user_id'], actionRoomParticipantIds($missionId), true),
            ];
        }
    }
    $equipmentByTeam = missionTeamsEquipmentByTeam($missionId);
    foreach ($teams as $tid => &$team) {
        $team['equipment'] = $equipmentByTeam[$tid] ?? [];
    }
    unset($team);
    return $teams;
}

/**
 * War Room: which OTHER team of this mission each volunteer currently belongs
 * to, keyed by user id. Exists so a volunteer can be moved between teams in a
 * single save: whoever makes or changes a team has to know "this person is on
 * ΒΡΑΒΟ 2", and whom to take off which team.
 *
 * Before this, neither form would even list someone already on another team,
 * so a move was two separate saves — remove from A, then add to B — and
 * between them the volunteer had no team room at all (see syncRoomTabs() in
 * war-room.php, which correctly takes their team chat away the moment the
 * first save lands).
 */
function loadOtherTeamAssignments(int $missionId, int $excludeTeamId = 0): array {
    $rows = dbFetchAll(
        "SELECT mtm.user_id, mt.id AS team_id, mt.codename, mt.team_number, mt.color, mt.leader_id,
                (SELECT COUNT(*) FROM mission_team_members x WHERE x.team_id = mt.id) AS member_count
         FROM mission_team_members mtm
         JOIN mission_teams mt ON mt.id = mtm.team_id
         WHERE mtm.mission_id = ? AND mt.id != ?",
        [$missionId, $excludeTeamId]
    );
    $byUserId = [];
    foreach ($rows as $row) {
        $byUserId[(int) $row['user_id']] = [
            'team_id'      => (int) $row['team_id'],
            'label'        => teamLabel($row['codename'], $row['team_number']),
            'color'        => $row['color'],
            'leader_id'    => $row['leader_id'] !== null ? (int) $row['leader_id'] : null,
            'member_count' => (int) $row['member_count'],
        ];
    }
    return $byUserId;
}

/**
 * War Room: of the volunteers about to be pulled onto another team, which ones
 * cannot be taken without breaking the team they would leave — returns those
 * teams' labels (deduplicated), empty when the move is safe.
 *
 * Blocked in two cases, which are really one: the app's own invariant is that
 * a team's leader is always one of its members (createMissionTeam() and
 * setMissionTeamLeader() enforce it), so taking a leader would leave a team pointing at
 * someone who is no longer on it. A one-member team is the same case — that
 * member is necessarily its leader — and taking them would also silently
 * leave an empty team behind.
 *
 * Deliberately a refusal rather than an auto-promotion: who leads a team mid
 * operation is a command decision, and quietly picking the next name on the
 * roster is exactly the kind of guess that gets found out at the worst moment.
 */
function teamsBlockedFromMemberMove(array $userIds, array $otherAssignments): array {
    $labels = [];
    foreach ($userIds as $userId) {
        $current = $otherAssignments[(int) $userId] ?? null;
        if (!$current) continue;
        if ($current['leader_id'] === (int) $userId || $current['member_count'] <= 1) {
            $labels[$current['label']] = $current['label'];
        }
    }
    return array_values($labels);
}

/**
 * War Room: put each person of $moves (user id => target team id) on their new
 * team, taking them off whichever team they are on in the same breath. The
 * caller owns the transaction. Used by moveMissionTeamMember(), the «Ομάδες»
 * page's move of one person (includes/functions-mission-teams.php).
 */
function applyTeamMemberMoves(int $missionId, array $moves): void {
    foreach ($moves as $userId => $toTeamId) {
        dbExecute("DELETE FROM mission_team_members WHERE mission_id = ? AND user_id = ?", [$missionId, (int) $userId]);
        dbInsert(
            "INSERT INTO mission_team_members (team_id, mission_id, user_id, added_at) VALUES (?, ?, ?, NOW())",
            [(int) $toTeamId, $missionId, (int) $userId]
        );
    }
}

/**
 * War Room: what a rename does about the team's NAME (renameMissionTeam()).
 *
 * A blank field, or the name the team already has, means "leave it" — so a form
 * from an old tab that never carried the field changes nothing, and the random
 * 2-digit number of an auto NATO name survives an edit that did not touch the
 * name. A new name is used as typed (20 characters at most, like on create) and
 * the caller then drops the number: an admin-chosen name is assumed distinct on
 * its own, the same rule createMissionTeam() applies.
 *
 * 'clash' is the label of another team of the mission that already reads the
 * same, in which case nothing is renamed and the save must be refused — two
 * teams answering to one name on the radio is worse than a refused edit.
 *
 * @param mixed $submitted
 * @param array<int,array{codename:string,team_number:mixed}> $otherTeams
 * @return array{renamed:bool,codename:string,clash:?string}
 */
function teamRenameDecision($submitted, string $currentCodename, array $otherTeams): array {
    $name = is_scalar($submitted) ? trim((string) $submitted) : '';
    $name = trim(mb_substr($name, 0, 20));
    if ($name === '' || $name === $currentCodename) {
        return ['renamed' => false, 'codename' => $currentCodename, 'clash' => null];
    }
    foreach ($otherTeams as $other) {
        $label = teamLabel($other['codename'], $other['team_number']);
        if (mb_strtolower($label) === mb_strtolower($name)) {
            return ['renamed' => false, 'codename' => $currentCodename, 'clash' => $label];
        }
    }
    return ['renamed' => true, 'codename' => $name, 'clash' => null];
}

/**
 * War Room: command-staff recipient set for admin-facing alerts (shortage
 * reports, and reusable for similar future cases) — system/dept admins +
 * this mission's shift leaders + the mission's responsible_user_id, MINUS
 * anyone in that set who could not actually open the mission's command view
 * (see filterActionRoomManagers() below for why the two differ). Mirrors
 * the resolution already duplicated in mission-dispatch.php/mission-photo.php/
 * mission-chat.php/volunteer-status.php; centralized here for new code only,
 * not retrofitted into those four.
 */
function getMissionCommandStaffIds(int $missionId, ?int $responsibleUserId, int $excludeUserId = 0): array {
    $admins = dbFetchAll("SELECT id FROM users WHERE role IN (?, ?, ?) AND is_active = 1", [ROLE_SYSTEM_ADMIN, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN]);
    $leaders = dbFetchAll(
        "SELECT DISTINCT u.id FROM users u
         JOIN participation_requests pr ON pr.volunteer_id = u.id
         JOIN shifts s ON pr.shift_id = s.id
         WHERE s.mission_id = ? AND u.role = ? AND u.is_active = 1 AND pr.status = ?",
        [$missionId, ROLE_SHIFT_LEADER, PARTICIPATION_APPROVED]
    );
    $ids = array_merge(array_map('intval', array_column($admins, 'id')), array_map('intval', array_column($leaders, 'id')));
    if ($responsibleUserId) {
        $ids[] = (int) $responsibleUserId;
    }
    $ids = array_values(array_unique(array_diff($ids, [$excludeUserId])));
    return filterActionRoomManagers($ids, $responsibleUserId);
}

/**
 * Narrows a set of user ids to those who could actually open this mission's
 * command view — the per-user, set-based twin of canManageActionRoom(), which
 * can only ever answer for the logged-in session.
 *
 * Exists because getMissionCommandStaffIds() above selects by ACCOUNT ROLE
 * (SYSTEM_ADMIN / DEPARTMENT_ADMIN / SHIFT_LEADER) while every visibility gate
 * in the Action Room asks canManageActionRoom(), which is a PERMISSION check
 * (missions_manage) plus the mission's own responsible user. Those two sets
 * are not the same, and where they diverged the app notified people about
 * things it then refused to show them: an "Αρχηγός Βάρδιας" whose role has no
 * missions_manage was sent every team's chat, dispatch acks, photo uploads,
 * sector events, needs_help escalations, shortage reports and SOS alerts, and
 * could open none of them — tapping through landed on a page with no such
 * panel, or bounced to the dashboard outright. Reported as "I get messages
 * from a team channel I cannot find".
 *
 * Nobody gains access here; people simply stop being sent alerts that were
 * dead on arrival. Since v3.389.1 command staff means an ADMIN ACCOUNT
 * (SYSTEM_ADMIN / DEPARTMENT_ADMIN) holding missions_manage or named as the
 * mission's responsible: a shift leader, a volunteer-account Υπεύθυνος or a
 * custom-role ΤΕΠ holder is a plain user in the Action Room, so is no longer
 * sent command alerts either (isActionRoomAdminRole()).
 */
function filterActionRoomManagers(array $userIds, ?int $responsibleUserId): array {
    $userIds = array_values(array_unique(array_map('intval', $userIds)));
    if (empty($userIds)) return [];

    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    try {
        // Admin accounts only (see canManageActionRoom()): a shift leader, a
        // volunteer-account Υπεύθυνος or a ΤΕΠ role holder can no longer open
        // the command view, so an alert sent to them would be dead on arrival.
        // The responsible user counts only when they are themselves an admin
        // account, which is the second half of canManageActionRoom().
        $rows = dbFetchAll(
            "SELECT u.id FROM users u
             WHERE u.id IN ($placeholders)
               AND (u.is_external IS NULL OR u.is_external = 0)
               AND u.role IN (?, ?, ?)
               AND (u.role = ?
                    OR u.id = ?
                    OR EXISTS (SELECT 1 FROM custom_role_permissions p
                               WHERE p.role_id = u.custom_role_id AND p.page_slug = 'missions_manage'))",
            array_merge($userIds, [ROLE_SYSTEM_ADMIN, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN, ROLE_SYSTEM_ADMIN, (int) $responsibleUserId])
        );
    } catch (Throwable $e) {
        // Same defensive stance hasPagePermission() takes around this table.
        // Fails OPEN on purpose: these are SOS/shortage/needs_help paths, and
        // an alert that reaches someone who cannot act on it is a far smaller
        // failure than an alert that reaches nobody at all.
        error_log('filterActionRoomManagers() permission lookup failed: ' . $e->getMessage());
        return $userIds;
    }

    return array_values(array_unique(array_map('intval', array_column($rows, 'id'))));
}

/**
 * Notify command staff (system/department admins, this mission's shift leaders,
 * and its responsible user) about a notable event, with the scrolling-banner
 * treatment (bannerMission => the sound/visual alert on war-room.php). Mirrors
 * the recipient resolution mission-dispatch.php/mission-photo.php already use.
 * Originally page-local to mission-route.php (depart/arrive/complete/skip/
 * cancel all call it) under the name notifyRouteCommandStaff(); renamed once
 * mission-order.php's acknowledge action needed the exact same shape for
 * *two more* order types (task, global message) beyond the route case it was
 * first built for — kept the generic tag/'route-' prefix would have been
 * actively misleading on a non-route notification.
 */
function notifyCommandStaffBanner(int $missionId, string $missionTitle, ?int $responsibleUserId, int $actorId, string $code, string $titleKey, array $titleVars, string $messageKey, array $messageVars): void {
    notifyCommandStaff($missionId, $responsibleUserId, $actorId, $code, $titleKey, $titleVars, $messageKey, $messageVars, true);
}

/**
 * Same recipients, same notification, WITHOUT the scrolling banner — the
 * notification still lands in the bell and still pushes, it just no longer
 * hijacks the top of everyone's screen with a marquee.
 *
 * This exists for one category only: confirmations of receipt («Ελήφθη»).
 * Those used to be the noisiest thing in the room — a task sent to a
 * seven-person team produced seven scrolling rows and seven alert beeps, each
 * one saying nothing more than "one more person has seen it", and each one
 * pushing the row that actually mattered further down the stack. They are now
 * rendered as the acknowledgement panel instead (loadAckTrackerCardsForMission
 * below), which answers the real question — who has NOT confirmed yet — in one
 * glance rather than in seven interruptions.
 *
 * Events that are not receipts (a task completed, a team departed/arrived, an
 * incident, an SOS) deliberately keep notifyCommandStaffBanner(): they are new
 * information, not the closing half of something command already knows it sent.
 *
 * Dropping 'bannerMission' also drops the Android app's own urgency flag for
 * these (mobile-alerts.php reads that exact key to decide 'urgent'), which is
 * the same judgement applied to the same events on the other platform.
 *
 * Signature is identical to notifyCommandStaffBanner()'s, unused $missionTitle
 * included, so converting a call site is a rename and nothing else — the diff
 * then shows exactly one decision per line instead of hiding it in reshuffled
 * arguments.
 */
function notifyCommandStaffQuiet(int $missionId, string $missionTitle, ?int $responsibleUserId, int $actorId, string $code, string $titleKey, array $titleVars, string $messageKey, array $messageVars): void {
    notifyCommandStaff($missionId, $responsibleUserId, $actorId, $code, $titleKey, $titleVars, $messageKey, $messageVars, false);
}

/**
 * Shared body of the two above. $banner is the only difference between them.
 */
function notifyCommandStaff(int $missionId, ?int $responsibleUserId, int $actorId, string $code, string $titleKey, array $titleVars, string $messageKey, array $messageVars, bool $banner): void {
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $actorId);
    $langByUserId = getUserLanguages($recipientIds);
    $pushData = [
        'url' => $warRoomUrl,
        'tag' => $code . '-mission-' . $missionId,
    ];
    if ($banner) {
        $pushData['bannerMission'] = $missionId;
    }
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        sendNotification($recipientId, t($titleKey, $titleVars, $lang), t($messageKey, $messageVars, $lang), 'info', $code, $pushData);
    }
}

/**
 * Notify command staff that a volunteer sent their GPS location — mirrors
 * notifyDispatchReceive() (below) and mission-dispatch.php's
 * notifyDispatchArrival() shape (own notification code, bannerMission for the loud scrolling
 * banner + sound, getMissionCommandStaffIds() for recipients). Fires on
 * every ping regardless of whether it was requested via a War Room order —
 * request fulfillment is already tracked separately
 * (mission_order_recipients.fulfilled_at) for the response-time report;
 * this is the live "someone just sent their location" alert. Moved here
 * from ping-location.php (originally page-local) so mobile-ping-location.php
 * — the bearer-token-authed twin used by the native Android app — can call
 * it too via recordVolunteerPing() below.
 */
function notifyVolunteerGpsPing(int $missionId, string $missionTitle, ?int $responsibleUserId, string $senderName, int $senderId): void {
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $senderId);
    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        sendNotification(
            $recipientId,
            t('ping.notify_title', [], $lang),
            t('ping.notify_message', ['name' => $senderName, 'mission' => $missionTitle], $lang),
            'info', 'mission_gps_ping', [
                'url' => $warRoomUrl,
                'tag' => 'gps-ping-mission-' . $missionId,
                'bannerMission' => $missionId,
            ]
        );
    }
}

// ── Orders taken back by command ─────────────────────────────────────────────
// A dispatched point or area, or a search sector, deleted from the map — or a
// sector taken off its team — used to simply vanish from the volunteer's
// screen: no word, no sound. Someone already walking to that point had no way
// to know it no longer stood, and with the phone in a pocket they would not
// even see it disappear. They now get a notice («Κατάλαβα» in the order popup,
// and a push on the phone), the same way a cancelled route already did.
//
// The two collectors below run BEFORE the change, because afterwards nothing
// is left to say who the order went to. Each returns what every person is
// losing, [userId => [[langKey, vars], …]], and notifyOrdersWithdrawn() turns
// that into one notification per person — a bulk clear of a whole ring is one
// message listing its orders, not one message per sector.
//
// Only people whose part is still under way. A team that has completed it or
// said «Δεν μπορώ» has nothing to stop, and command clearing finished work off
// the map must not reach them as news.

/** What each person loses when these dispatch points/areas are deleted. */
function withdrawnDispatchLines(int $missionId, array $dispatchIds, int $actorId): array {
    $dispatchIds = array_values(array_unique(array_map('intval', $dispatchIds)));
    if (!$dispatchIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($dispatchIds), '?'));
    $rows = dbFetchAll(
        "SELECT id, team_id, type, label, created_by FROM mission_dispatch_points
         WHERE mission_id = ? AND id IN ($placeholders) ORDER BY created_at, id",
        array_merge([$missionId], $dispatchIds)
    );
    if (!$rows) {
        return [];
    }
    $progress = loadDispatchProgress($dispatchIds);
    $declines = loadActiveOrderDeclines($missionId);
    // Before v3.325.0 arrival was the end of a dispatch, recorded only here.
    $legacyArrived = [];
    foreach (dbFetchAll("SELECT dispatch_id, team_id, user_id FROM mission_dispatch_acks WHERE dispatch_id IN ($placeholders)", $dispatchIds) as $row) {
        $legacyArrived[(int) $row['dispatch_id']][dispatchProgressScopeKey($row['team_id'] !== null ? (int) $row['team_id'] : null, (int) $row['user_id'])] = true;
    }
    // A dispatch to every team moves each team on its own, so each person's
    // part is their own team's.
    $teamOf = [];
    foreach (dbFetchAll("SELECT user_id, team_id FROM mission_team_members WHERE mission_id = ?", [$missionId]) as $row) {
        $teamOf[(int) $row['user_id']] = (int) $row['team_id'];
    }

    $lines = [];
    foreach ($rows as $dispatch) {
        $id = (int) $dispatch['id'];
        $teamId = $dispatch['team_id'] !== null ? (int) $dispatch['team_id'] : null;
        $label = trim((string) $dispatch['label']);
        $key = 'order.withdrawn.dispatch_' . ($dispatch['type'] === 'point' ? 'point' : 'area') . ($label === '' ? '_nolabel' : '');
        // Exactly the people the dispatch alerted when it was created
        // (mission-dispatch.php excludes its sender), minus whoever is
        // deleting it now.
        foreach (actionRoomNotifyRecipientIds($missionId, $teamId, (int) $dispatch['created_by']) as $recipientId) {
            if ($recipientId === $actorId) {
                continue;
            }
            $scope = dispatchProgressScopeKey($teamId ?? ($teamOf[$recipientId] ?? null), $recipientId);
            $step = $progress[$id][$scope] ?? null;
            $over = ($step !== null && $step['completed'] !== null)
                || isset($declines['dispatch:' . $id][$scope])
                || ($step === null && isset($legacyArrived[$id][$scope]));
            if (!$over) {
                $lines[$recipientId][] = [$key, ['label' => $label]];
            }
        }
    }
    return $lines;
}

/**
 * What each person loses when these sectors are deleted ($unassigned false) or
 * taken off their team ($unassigned true — cleared, or given to another team).
 */
function withdrawnSectorLines(int $missionId, array $sectorIds, int $actorId, bool $unassigned = false): array {
    $sectorIds = array_values(array_unique(array_map('intval', $sectorIds)));
    if (!$sectorIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($sectorIds), '?'));
    $rows = dbFetchAll(
        "SELECT id, team_id, status, label FROM mission_search_sectors
         WHERE mission_id = ? AND id IN ($placeholders) AND team_id IS NOT NULL ORDER BY created_at, id",
        array_merge([$missionId], $sectorIds)
    );
    $declines = loadActiveOrderDeclines($missionId);
    $lines = [];
    foreach ($rows as $sector) {
        $teamId = (int) $sector['team_id'];
        // not_started: nobody was ever sent. completed: nothing left to stop.
        if (in_array($sector['status'], ['not_started', 'completed'], true)
            || isset($declines['sector:' . (int) $sector['id']]['t' . $teamId])) {
            continue;
        }
        foreach (actionRoomNotifyRecipientIds($missionId, $teamId, $actorId) as $recipientId) {
            $lines[$recipientId][] = [$unassigned ? 'order.withdrawn.sector_unassigned' : 'order.withdrawn.sector', ['label' => (string) $sector['label']]];
        }
    }
    return $lines;
}

/**
 * One notice per person for everything the collectors above say they lost. $code is
 * the notification code of the ORDER being withdrawn (mission_dispatch_point,
 * mission_sector_assigned), so someone who muted those alerts is not woken by
 * their cancellations either — and no new code to register.
 */
function notifyOrdersWithdrawn(int $missionId, string $missionTitle, array $linesByUser, string $code): void {
    if (!$linesByUser) {
        return;
    }
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $langByUserId = getUserLanguages(array_keys($linesByUser));
    foreach ($linesByUser as $userId => $lines) {
        $lang = $langByUserId[$userId] ?? DEFAULT_LANGUAGE;
        $shown = array_map(fn($line) => t($line[0], $line[1], $lang), array_slice($lines, 0, 5));
        $what = implode(', ', $shown)
            . (count($lines) > 5 ? ' ' . t('order.withdrawn_more', ['n' => count($lines) - 5], $lang) : '');
        sendNotification(
            (int) $userId,
            t('order.withdrawn_title', [], $lang),
            t(count($lines) === 1 ? 'order.withdrawn_message_one' : 'order.withdrawn_message_many', ['what' => $what, 'mission' => $missionTitle], $lang),
            'warning', $code, [
                'url' => $warRoomUrl,
                'tag' => 'order-withdrawn-mission-' . $missionId,
                'bannerMission' => $missionId,
                // A notice in the order popup («Κατάλαβα»), not a ticker
                // line — see notificationPopupRef().
                'popupInfo' => 'mission_order_withdrawn',
            ]
        );
    }
}

// ── Taking orders back, as functions (v3.456.0) ─────────────────────────────────────────────────────────────────
// The bodies of mission-dispatch.php `delete`, mission-route.php `cancel` and mission-sector.php `assign`, moved
// unchanged so a scenario can take a phase back through exactly the same steps a coordinator takes by hand (the
// people told, the record kept, the declines answered). The endpoints keep the login / CSRF / command gate and
// the answer.

/**
 * Takes live dispatch points/areas of this mission back: for each, who loses what is read first, the withdrawal is
 * recorded, the row is deleted, the audit entry is written and any «Δεν μπορώ» on it is answered; then ONE notice
 * per person says what they lost. Ids that are not this mission's dispatches are ignored. Returns the ids taken back.
 *
 * @return int[]
 */
function withdrawMissionDispatches(array $mission, array $dispatchIds, int $userId): array {
    $missionId = (int) $mission['id'];
    $ids = [];
    foreach (array_values(array_unique(array_map('intval', $dispatchIds))) as $id) {
        if (dbFetchOne("SELECT id FROM mission_dispatch_points WHERE id = ? AND mission_id = ?", [$id, $missionId])) {
            $ids[] = $id;
        }
    }
    if (!$ids) {
        return [];
    }
    // Before the DELETE: afterwards nothing says who it went to.
    $withdrawn = withdrawnDispatchLines($missionId, $ids, $userId);
    foreach ($ids as $dispatchId) {
        // And so the activity timeline still says it was sent, and that it was taken back.
        logDispatchWithdrawal($dispatchId, $missionId, $userId);
        dbExecute("DELETE FROM mission_dispatch_points WHERE id = ?", [$dispatchId]);
        logAudit('delete_mission_dispatch', 'mission_dispatch_points', $dispatchId, null, ['mission_id' => $missionId]);
        // Deleting it is command's answer to a «Δεν μπορώ» on it; the rows stay
        // for the record, closed.
        resolveOrderDeclinesReassigned('dispatch', $dispatchId, $userId);
    }
    // Whoever was still on their way is told it no longer stands.
    notifyOrdersWithdrawn($missionId, $mission['title'], $withdrawn, 'mission_dispatch_point');
    return $ids;
}

/**
 * Cancels a route of this mission that is still open and tells its team. $reason is optional text (trimmed, 255
 * characters at most). Null on success, else the error to show.
 */
function cancelMissionRoute(array $mission, int $userId, int $routeId, string $reason): ?string {
    $missionId = (int) $mission['id'];
    $route = dbFetchOne("SELECT id, team_id, order_id, completed_at, cancelled_at FROM mission_routes WHERE id = ? AND mission_id = ?", [$routeId, $missionId]);
    if (!$route) {
        return t('common.not_found');
    }
    if ($route['completed_at'] || $route['cancelled_at']) {
        return t('route.already_closed');
    }

    $reason = trim($reason);
    $reason = $reason !== '' ? mb_substr($reason, 0, 255) : null;

    dbExecute("UPDATE mission_routes SET cancelled_at = NOW(), cancelled_by = ?, cancel_reason = ? WHERE id = ?", [$userId, $reason, $routeId]);
    // A cancelled route is the admin's own call to abort, not the team failing to
    // deliver — stamp fulfilled_at too so it stops counting as "outstanding" in the
    // generic mission_orders fulfillment-rate stats (mission-stats.php) it rides on.
    if ($route['order_id']) {
        dbExecute("UPDATE mission_order_recipients SET fulfilled_at = NOW() WHERE order_id = ? AND fulfilled_at IS NULL", [$route['order_id']]);
    }

    notifyRouteTeam($missionId, $routeId, $userId, 'mission_route_cancelled', 'route.notify_cancelled_title', [], 'route.notify_cancelled_message', ['mission' => $mission['title']]);
    logAudit('cancel_mission_route', 'mission_routes', $routeId, null, ['mission_id' => $missionId, 'reason' => $reason]);
    // Cancelling is command's answer to a «Δεν μπορώ» on it.
    resolveOrderDeclinesReassigned('route', $routeId, $userId);
    return null;
}

/**
 * Gives a sector of this mission to a team, or to none ($newTeamId null). $travelModeRaw is the vehicle choice as
 * posted, or null when none was posted (the same team asked again with nothing sent keeps its mode). The team that
 * is losing the sector is read while it is still theirs. Returns ['ok' => false, 'error' => text], or ['ok' =>
 * true, 'withdrawn' => lines] - what each person lost, for notifyOrdersWithdrawn() once the caller has finished
 * (one notice per person even when several sectors are taken off).
 */
function assignMissionSector(array $mission, int $userId, int $sectorId, ?int $newTeamId, ?string $travelModeRaw, ?array $tactic = null): array {
    $missionId = (int) $mission['id'];
    $sector = dbFetchOne("SELECT id, team_id, status, label, tactic, spacing_m, path FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$sectorId, $missionId]);
    if (!$sector) {
        return ['ok' => false, 'error' => t('common.not_found')];
    }

    if ($newTeamId) {
        $team = dbFetchOne("SELECT id FROM mission_teams WHERE id = ? AND mission_id = ?", [$newTeamId, $missionId]);
        if (!$team) {
            return ['ok' => false, 'error' => t('common.team_not_found')];
        }
    }

    // A drawn line is searched as a line; a piece of ground is not.
    if ($newTeamId && $tactic !== null && $tactic['tactic'] !== null && ($tactic['tactic'] === 'hasty') !== ($sector['path'] !== null)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    $oldTeamId = $sector['team_id'] ? (int) $sector['team_id'] : null;
    // The team losing it, read while it is still theirs.
    $withdrawn = ($oldTeamId && $newTeamId !== $oldTeamId)
        ? withdrawnSectorLines($missionId, [$sectorId], $userId, true)
        : [];
    // On foot or with a vehicle, as chosen next to the team (v3.438.0). A
    // sector handed to ANOTHER team (or to none) is a new order and starts from
    // that team's own transport, so a mode chosen for the last team never
    // carries over; the same team asked again with nothing sent keeps its mode.
    $modeSent = $travelModeRaw !== null;
    $travelMode = ($newTeamId && $modeSent) ? normalizeTravelMode($travelModeRaw) : null;
    if ($newTeamId && $newTeamId === $oldTeamId && !$modeSent) {
        dbExecute("UPDATE mission_search_sectors SET team_id = ? WHERE id = ?", [$newTeamId, $sectorId]);
    } else {
        dbExecute("UPDATE mission_search_sectors SET team_id = ?, travel_mode = ? WHERE id = ?", [$newTeamId, $travelMode, $sectorId]);
    }
    // How to search it, when the window said. A caller that sends nothing keeps what was chosen.
    $tacticChanged = false;
    if ($newTeamId && $tactic !== null && $tactic['tactic'] !== null) {
        $tacticChanged = $sector['tactic'] !== $tactic['tactic'] || (int) $sector['spacing_m'] !== (int) $tactic['spacing_m'];
        if ($tacticChanged) {
            dbExecute("UPDATE mission_search_sectors SET tactic = ?, spacing_m = ? WHERE id = ?", [$tactic['tactic'], $tactic['spacing_m'], $sectorId]);
        }
    }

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

    logAudit('assign_mission_sector', 'mission_search_sectors', $sectorId, null, [
        'mission_id' => $missionId, 'old_team_id' => $oldTeamId, 'new_team_id' => $newTeamId, 'travel_mode' => $travelMode,
    ]);

    // Attaching a team to a not_started sector auto-promotes it to assigned;
    // clearing the team on a sector still at assigned (nothing done yet)
    // reverts to not_started. Any further-along status (in_progress/
    // completed/needs_recheck) keeps its status untouched on reassignment —
    // a team hand-off shouldn't erase recorded progress.
    if ($newTeamId && $sector['status'] === 'not_started') {
        dbExecute("UPDATE mission_search_sectors SET status = 'assigned', status_updated_at = NOW(), status_updated_by = ? WHERE id = ?", [$userId, $sectorId]);
        dbInsert(
            "INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, team_id, user_id, created_at) VALUES (?, 'not_started', 'assigned', ?, ?, NOW())",
            [$sectorId, $newTeamId, $userId]
        );
    } elseif (!$newTeamId && $sector['status'] === 'assigned') {
        dbExecute("UPDATE mission_search_sectors SET status = 'not_started', status_updated_at = NOW(), status_updated_by = ? WHERE id = ?", [$userId, $sectorId]);
        dbInsert(
            "INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, team_id, user_id, created_at) VALUES (?, 'assigned', 'not_started', ?, ?, NOW())",
            [$sectorId, $oldTeamId, $userId]
        );
    }

    // A team hand-off while the sector is still sitting at 'assigned'
    // (whether it already was, or the branch above just promoted it from
    // not_started) means whoever's attached now hasn't confirmed anything
    // yet — an earlier team's acknowledgment must not carry over onto them.
    // Sectors already past 'assigned' (en_route+) keep acknowledged_at
    // untouched, same "don't erase recorded progress" spirit as status above.
    $resultingStatus = ($newTeamId && $sector['status'] === 'not_started') ? 'assigned' : $sector['status'];
    if (($newTeamId !== $oldTeamId || $tacticChanged) && $resultingStatus === 'assigned') {
        dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NULL, acknowledged_by = NULL WHERE id = ?", [$sectorId]);
    }

    if ($newTeamId && ($newTeamId !== $oldTeamId || $tacticChanged)) {
        notifySectorAssigned($missionId, $mission['title'], $newTeamId, (int) $sectorId, $sector['label'], $userId);
    }
    // The team that said «Δεν μπορώ» has been answered: the sector went to
    // someone else (or to nobody).
    if ($newTeamId !== $oldTeamId) {
        resolveOrderDeclinesReassigned('sector', (int) $sectorId, $userId);
    }
    return ['ok' => true, 'withdrawn' => $withdrawn];
}

// ── «Ελήφθη» — one implementation for the page and the phone ────────────────
// A volunteer can confirm an order from the Action Room page (mission-order.php,
// mission-dispatch.php, mission-sector.php) or, since v3.332.0, straight from
// the Android app's notification without unlocking the phone
// (mobile-order-ack.php). Both routes call the functions below, so a receipt
// from the lock screen reaches exactly the people, with exactly the noise, a
// receipt from the page does. Each is idempotent: pressing twice changes
// nothing and tells no one.
//
// $via is null from the page. The app has no session, and logAudit() reads
// the actor from the session, so the app's calls name the actor in the audit
// row's data instead.

/**
 * Which of the recipient's own orders a notification announces, read from its
 * data: ['kind' => order|dispatch|sector, 'id' => …], a notice
 * (['kind' => 'info', …]), an arrival question (['kind' => 'arrive', …]), or
 * null. Only the copies addressed to the recipients carry these keys; a
 * bystander admin's FYI copy has none. The page's poll
 * reads it to open the order as a popup, mobile-alerts.php to put «Ελήφθη» on
 * the phone's notification — one reading, so the two never disagree.
 */
function notificationPopupRef($data): ?array {
    if (!is_array($data)) {
        return null;
    }
    // «Έφτασες;» (checkArrivalPrompts()): a question about an order, not the
    // order itself — the popup asks it, and the phone's notification carries
    // «Έφτασα».
    if (!empty($data['arriveDispatchId'])) {
        return ['kind' => 'arrive', 'target' => 'dispatch', 'id' => (int) $data['arriveDispatchId']];
    }
    if (!empty($data['arriveWaypointId'])) {
        return ['kind' => 'arrive', 'target' => 'waypoint', 'id' => (int) $data['arriveWaypointId'], 'routeId' => (int) ($data['arriveRouteId'] ?? 0)];
    }
    if (!empty($data['orderId'])) {
        return ['kind' => 'order', 'id' => (int) $data['orderId']];
    }
    if (!empty($data['dispatchId'])) {
        return ['kind' => 'dispatch', 'id' => (int) $data['dispatchId']];
    }
    if (!empty($data['sectorId'])) {
        return ['kind' => 'sector', 'id' => (int) $data['sectorId']];
    }
    if (!empty($data['popupInfo'])) {
        // A notice rather than an order: nothing to acknowledge server-side,
        // just «Κατάλαβα» (route cancelled, route point skipped, a dispatch or
        // sector taken back — notifyOrdersWithdrawn()).
        $ref = ['kind' => 'info', 'info' => (string) $data['popupInfo'], 'id' => (int) ($data['routeId'] ?? 0)];
        // A team asking to be let past a route point (v3.350.0): which point,
        // for the popup's «Ξεκλείδωμα».
        if (!empty($data['waypointId'])) {
            $ref['waypointId'] = (int) $data['waypointId'];
        }
        // Someone walked out of the sector their team is searching (v3.390.0):
        // which sector, for the popup's «Ολοκλήρωση Τομέα» and its map. Not
        // `sectorId` — that key makes the notification an order about the sector.
        if (!empty($data['exitSectorId'])) {
            $ref['sectorId'] = (int) $data['exitSectorId'];
        }
        // A notice about a place (the Συντονιστικό moved, v3.346.0) carries
        // the spot, for the popup's map and directions.
        if (isset($data['popupLat'], $data['popupLng']) && is_numeric($data['popupLat']) && is_numeric($data['popupLng'])) {
            $ref['lat'] = (float) $data['popupLat'];
            $ref['lng'] = (float) $data['popupLng'];
        }
        return $ref;
    }
    return null;
}

/** The longest text a 'speak' order may carry (war-room.php truncates to this too). */
const MOBILE_ALERT_SPEAK_MAX_CHARS = 500;
/** The first app level (the `vops` it sends) that reads an alert aloud itself. */
const MOBILE_ALERT_SPEAK_APP_LEVEL = 3;

/**
 * What the Android app's background service should say aloud for a
 * notification (v3.383.0), or null for nothing. The page speaks inside the app
 * through the phone's TextToSpeech (speakAnnouncement()), but a page whose
 * screen is off is frozen and says nothing; the service that polls
 * mobile-alerts.php is awake, so it speaks instead.
 *
 * Exactly the notifications the page would read out: alarmStyle 'speak' (a
 * voice announcement, «Έφτασες στο …» recorded by the GPS) AND addressed to
 * this person — notificationPopupRef() is null for a bystander admin's FYI
 * copy of an announcement, which the page does not speak either. Only for an
 * app that says it can ($appLevel), so an older one is sent exactly what it
 * was before.
 *
 * `lang` is the language of the TEXT, chosen by its letters like the page's
 * announcementLang(), never the account's setting: a Greek sentence read by an
 * English voice is not accented, it is unintelligible.
 */
function mobileAlertSpeech($data, string $message, int $appLevel): ?array {
    if ($appLevel < MOBILE_ALERT_SPEAK_APP_LEVEL || !is_array($data) || ($data['alarmStyle'] ?? null) !== 'speak') {
        return null;
    }
    if (notificationPopupRef($data) === null) {
        return null;
    }
    $text = trim(mb_substr($message, 0, MOBILE_ALERT_SPEAK_MAX_CHARS));
    if ($text === '') {
        return null;
    }
    return [
        'text' => $text,
        'lang' => preg_match('/[\x{0370}-\x{03FF}\x{1F00}-\x{1FFF}]/u', $text) ? 'el-GR' : 'en-US',
    ];
}

function receiptAuditExtra(int $userId, ?string $via): array {
    return $via === null ? [] : ['user_id' => $userId, 'via' => $via];
}

/**
 * «Ελήφθη» on a mission order — any order_type, a Route Order included — by
 * one of its recipients. Returns null on success, else the error to show.
 */
function receiveMissionOrder(int $orderId, int $userId, string $userName, ?string $via = null): ?string {
    $recipient = dbFetchOne(
        "SELECT r.id, r.acknowledged_at, o.order_type
         FROM mission_order_recipients r
         JOIN mission_orders o ON o.id = r.order_id
         WHERE r.order_id = ? AND r.user_id = ?",
        [$orderId, $userId]
    );
    if (!$recipient) {
        return t('order.no_request_for_you');
    }

    if ($recipient['acknowledged_at']) {
        return null;
    }
    dbExecute("UPDATE mission_order_recipients SET acknowledged_at = NOW() WHERE id = ?", [$recipient['id']]);
    logAudit('acknowledge_mission_order', 'mission_order_recipients', $recipient['id'], null, ['order_id' => $orderId] + receiptAuditExtra($userId, $via));

    // These used to fire a scrolling banner and an alert beep at every
    // member of command staff, once per person who confirmed. A task sent
    // to a seven-person team therefore produced seven marquees and seven
    // beeps that between them said nothing except "somebody else has read
    // it" — while burying, under themselves, the SOS row they shared the
    // strip with.
    //
    // The notification itself is unchanged (bell, history, push): what is
    // gone is the banner treatment, hence notifyCommandStaffQuiet(). The
    // information those rows carried is now rendered properly by the
    // acknowledgement panel (loadAckTrackerCardsForMission), which shows
    // all recipients of an order at once with a box each — and so can also
    // answer the question the banners never could: who has NOT confirmed.
    //
    // Photo/video/location acknowledgements were silent before this and
    // stay silent; they are also deliberately absent from the panel (see
    // ACK_TRACKER_ORDER_TYPES for why).
    if ($recipient['order_type'] === 'route') {
        $route = dbFetchOne(
            "SELECT r.id AS route_id, r.mission_id, r.team_id, m.title AS mission_title, m.responsible_user_id, mt.codename, mt.team_number
             FROM mission_routes r
             JOIN missions m ON m.id = r.mission_id
             LEFT JOIN mission_teams mt ON mt.id = r.team_id
             WHERE r.order_id = ?",
            [$orderId]
        );
        if ($route) {
            $teamLbl = $route['team_id']
                ? teamLabel($route['codename'], $route['team_number'])
                : routeMixedTeamLabel((int) $route['route_id']);
            notifyCommandStaffQuiet(
                (int) $route['mission_id'], $route['mission_title'], $route['responsible_user_id'] ? (int) $route['responsible_user_id'] : null, $userId,
                'mission_route_acknowledged', 'route.notify_acknowledged_title', [],
                'route.notify_acknowledged_message', ['team' => $teamLbl, 'mission' => $route['mission_title']]
            );
        }
    } elseif (in_array($recipient['order_type'], ['task', 'speak', 'message', 'live'], true)) {
        $order = dbFetchOne(
            "SELECT o.mission_id, m.title AS mission_title, m.responsible_user_id
             FROM mission_orders o
             JOIN missions m ON m.id = o.mission_id
             WHERE o.id = ?",
            [$orderId]
        );
        if ($order) {
            if ($recipient['order_type'] === 'task') {
                notifyCommandStaffQuiet(
                    (int) $order['mission_id'], $order['mission_title'], $order['responsible_user_id'] ? (int) $order['responsible_user_id'] : null, $userId,
                    'mission_task_acknowledged', 'order.task.notify_acknowledged_title', [],
                    'order.task.notify_acknowledged_message', ['name' => $userName, 'mission' => $order['mission_title']]
                );
            } elseif ($recipient['order_type'] === 'speak') {
                // A voice announcement is the one order that can fail
                // silently on the recipient's side — a muted phone, a
                // browser that has not been tapped yet, a helicopter
                // overhead. The acknowledgement is therefore not a
                // courtesy here, it is the only confirmation command gets
                // that the words landed. That argument is why it still
                // notifies at all; it is not an argument for a marquee,
                // and the panel answers it better — an announcement's card
                // shows at a glance which phones stayed silent.
                notifyCommandStaffQuiet(
                    (int) $order['mission_id'], $order['mission_title'], $order['responsible_user_id'] ? (int) $order['responsible_user_id'] : null, $userId,
                    'mission_speak_acknowledged', 'order.speak.notify_acknowledged_title', [],
                    'order.speak.notify_acknowledged_message', ['name' => $userName, 'mission' => $order['mission_title']]
                );
            } elseif ($recipient['order_type'] === 'live') {
                notifyCommandStaffQuiet(
                    (int) $order['mission_id'], $order['mission_title'], $order['responsible_user_id'] ? (int) $order['responsible_user_id'] : null, $userId,
                    'mission_live_acknowledged', 'order.live.notify_acknowledged_title', [],
                    'order.live.notify_acknowledged_message', ['name' => $userName, 'mission' => $order['mission_title']]
                );
            } else {
                notifyCommandStaffQuiet(
                    (int) $order['mission_id'], $order['mission_title'], $order['responsible_user_id'] ? (int) $order['responsible_user_id'] : null, $userId,
                    'global_message_acknowledged', 'global_message.notify_acknowledged_title', [],
                    'global_message.notify_acknowledged_message', ['name' => $userName, 'mission' => $order['mission_title']]
                );
            }
        }
    } elseif ($recipient['order_type'] === 'charge_phone') {
        // Deliberately NOT notifyCommandStaffBanner() (that broadcasts to
        // the whole command-staff roster, the right call for route/task/
        // message above) — a battery alert is a one-to-one nudge, so only
        // the specific admin who sent it should hear it got seen.
        $order = dbFetchOne(
            "SELECT o.mission_id, o.created_by, m.title AS mission_title
             FROM mission_orders o
             JOIN missions m ON m.id = o.mission_id
             WHERE o.id = ?",
            [$orderId]
        );
        if ($order && (int) $order['created_by'] !== $userId) {
            $creatorId = (int) $order['created_by'];
            $creatorLang = getUserLanguages([$creatorId])[$creatorId] ?? DEFAULT_LANGUAGE;
            sendNotification(
                $creatorId,
                t('order.charge_phone.notify_acknowledged_title', [], $creatorLang),
                t('order.charge_phone.notify_acknowledged_message', ['name' => $userName, 'mission' => $order['mission_title']], $creatorLang),
                'success', 'mission_battery_alert_acknowledged',
                [
                    'url' => rtrim(BASE_URL, '/') . '/war-room.php?id=' . $order['mission_id'],
                    'tag' => 'charge_phone-ack-' . $orderId,
                    // No 'bannerMission': same rule as the four above. The
                    // sender still gets the notification, and the battery
                    // alert's own acknowledgement card shows the tick.
                ]
            );
        }
    }
    return null;
}

/**
 * Notify command staff that a team confirmed receipt ("Ελήφθη") of a dispatch
 * point/area — the earlier stage of mission-dispatch.php's
 * notifyDispatchArrival().
 *
 * No 'bannerMission' any more, and so no scrolling banner: this is a receipt,
 * and receipts are now rendered by the acknowledgement panel
 * (loadAckTrackerCardsForMission), which shows a dispatch's whole recipient
 * list with a box each rather than one marquee per person.
 *
 * notifyDispatchArrival() deliberately keeps its banner. Arriving somewhere is
 * a change in the state of the operation; confirming you read the order to go
 * there is the closing half of something command already knows it sent.
 */
function notifyDispatchReceive(int $missionId, string $missionTitle, ?int $responsibleUserId, array $dispatch, ?string $teamLabel, string $receiverName, int $receiverId): void {
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $labelPart = $dispatch['label'] ? ' «' . $dispatch['label'] . '»' : '';

    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $receiverId);
    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $kind = t($dispatch['type'] === 'point' ? 'dispatch.kind_of_point' : 'dispatch.kind_of_area', [], $lang);
        $who = $teamLabel ? t('dispatch.team_label_prefix', ['team' => $teamLabel], $lang) : $receiverName;
        $message = t('dispatch.receive_message', ['who' => $who, 'kind' => $kind, 'label_part' => $labelPart, 'mission' => $missionTitle], $lang);
        sendNotification($recipientId, t('dispatch.receive_notify_title', [], $lang), $message, 'info', 'mission_dispatch_receive', [
            'url' => $warRoomUrl,
            'tag' => 'dispatch-receive-mission-' . $missionId,
        ]);
    }
}

/**
 * «Ελήφθη» on a dispatch point/area. $mission is the open mission's row (id,
 * title, responsible_user_id); the caller has already checked that the user is
 * an approved participant. Returns null on success, else the error to show.
 */
function receiveMissionDispatch(array $mission, int $dispatchId, int $userId, string $userName, ?string $via = null): ?string {
    $missionId = (int) $mission['id'];
    $dispatch = dbFetchOne("SELECT id, team_id, label, type FROM mission_dispatch_points WHERE id = ? AND mission_id = ?", [$dispatchId, $missionId]);
    if (!$dispatch) {
        return t('common.not_found');
    }

    $myTeamId = getUserTeamIdForMission($missionId, $userId);
    if ($dispatch['team_id'] && (int) $dispatch['team_id'] !== $myTeamId) {
        return t('dispatch.not_your_team');
    }

    $existing = dbFetchOne("SELECT id FROM mission_dispatch_receipts WHERE dispatch_id = ? AND user_id = ?", [$dispatchId, $userId]);
    if ($existing) {
        return null;
    }
    dbInsert(
        "INSERT INTO mission_dispatch_receipts (dispatch_id, team_id, user_id, created_at) VALUES (?, ?, ?, NOW())",
        [$dispatchId, $myTeamId, $userId]
    );
    logAudit('team_received_dispatch', 'mission_dispatch_points', $dispatchId, null, [
        'mission_id' => $missionId, 'team_id' => $myTeamId, 'user_id' => $userId,
    ] + receiptAuditExtra($userId, $via));

    $teamLabel = null;
    if ($myTeamId) {
        $teamRow = dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$myTeamId]);
        if ($teamRow) {
            $teamLabel = teamLabel($teamRow['codename'], $teamRow['team_number']);
        }
    }
    notifyDispatchReceive($missionId, $mission['title'], $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $dispatch, $teamLabel, $userName, $userId);
    return null;
}

/**
 * Notify command staff (system/department admins, this mission's shift leaders,
 * and its responsible user) that a team reported arrival at a dispatch point/area.
 * Mirrors the admin/shift-leader recipient resolution in mission-chat.php's
 * notifyMissionTeamChat() for the non-admin-sender branch.
 */
function notifyDispatchArrival(int $missionId, string $missionTitle, ?int $responsibleUserId, array $dispatch, ?string $teamLabel, string $ackerName, int $ackerId, ?string $via = null): void {
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $labelPart = $dispatch['label'] ? ' «' . $dispatch['label'] . '»' : '';

    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $ackerId);

    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $kind = t($dispatch['type'] === 'point' ? 'dispatch.kind_at_point' : 'dispatch.kind_at_area', [], $lang);
        $who = $teamLabel ? t('dispatch.team_label_prefix', ['team' => $teamLabel], $lang) : $ackerName;
        $message = t('dispatch.arrival_message', ['who' => $who, 'kind' => $kind, 'label_part' => $labelPart, 'mission' => $missionTitle], $lang);
        // Recorded by the GPS, not stated by anyone (v3.381.0): command is told
        // which, because the first is a measurement and the second a report.
        if ($via === ARRIVAL_AUTO_VIA) {
            $message .= t('arrival.auto_suffix', [], $lang);
        }
        sendNotification($recipientId, t('dispatch.arrival_notify_title', [], $lang), $message, 'success', 'mission_dispatch_ack', [
            'url' => $warRoomUrl,
            'tag' => 'dispatch-ack-mission-' . $missionId,
            'bannerMission' => $missionId,
        ]);
    }
}

/**
 * «Ξεκινάω» and «Ολοκληρώθηκε» — the two team steps either side of arrival
 * (see recordDispatchProgress()). Same recipients and wording shape as the two
 * functions above, and the same split between them: departing is quiet like a
 * receipt (no 'bannerMission', so no ticker and no sound), while completing is
 * a change in the state of the operation and gets the banner, like arrival.
 * Moved here with notifyDispatchArrival() from mission-dispatch.php (v3.333.0).
 */
function notifyDispatchStep(string $step, int $missionId, string $missionTitle, ?int $responsibleUserId, array $dispatch, ?string $teamLabel, string $actorName, int $actorId, ?string $note = null): void {
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $labelPart = $dispatch['label'] ? ' «' . $dispatch['label'] . '»' : '';
    $loud = $step === 'complete';

    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $actorId);
    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $kind = t($dispatch['type'] === 'point' ? 'dispatch.kind_for_point' : 'dispatch.kind_for_area', [], $lang);
        $who = $teamLabel ? t('dispatch.team_label_prefix', ['team' => $teamLabel], $lang) : $actorName;
        $message = t('dispatch.' . $step . '_message', ['who' => $who, 'kind' => $kind, 'label_part' => $labelPart, 'mission' => $missionTitle], $lang);
        // What the team wrote on completing (v3.364.0).
        if ($loud && $note !== null && $note !== '') {
            $message .= ' — «' . $note . '»';
        }
        $pushData = [
            'url' => $warRoomUrl,
            'tag' => 'dispatch-' . $step . '-mission-' . $missionId,
        ];
        if ($loud) {
            $pushData['bannerMission'] = $missionId;
        }
        // The codes of the two neighbouring events, so the existing
        // notification settings govern these too: departing is announced like
        // a receipt, completing like an arrival.
        sendNotification($recipientId, t('dispatch.' . $step . '_notify_title', [], $lang), $message,
            $loud ? 'success' : 'info', $loud ? 'mission_dispatch_ack' : 'mission_dispatch_receive', $pushData);
    }
}

/**
 * «Ξεκινάω» (depart), «Έφτασα» (arrive) and «Ολοκληρώθηκε» (complete) on a
 * dispatch point/area. All three are TEAM steps: the first member to press
 * moves the whole team on, and only that first press notifies anyone — before
 * v3.325.0 arrival was per person, and every member of a four-person team
 * pressing it meant four arrival alarms at the command post.
 *
 * Shared by mission-dispatch.php and, for «Έφτασα» pressed on the phone's
 * «Έφτασες;» notification, mobile-order-ack.php (v3.333.0). $mission is the
 * open mission's row (id, title, responsible_user_id); the caller has checked
 * that the user is an approved participant. Returns null on success, else the
 * error to show.
 */
function advanceMissionDispatch(array $mission, int $dispatchId, int $userId, string $userName, string $step, ?string $via = null, ?string $note = null): ?string {
    $missionId = (int) $mission['id'];
    $dispatch = dbFetchOne("SELECT id, team_id, label, type FROM mission_dispatch_points WHERE id = ? AND mission_id = ?", [$dispatchId, $missionId]);
    if (!$dispatch) {
        return t('common.not_found');
    }

    $myTeamId = getUserTeamIdForMission($missionId, $userId);

    if ($dispatch['team_id'] && (int) $dispatch['team_id'] !== $myTeamId) {
        return t('dispatch.not_your_team');
    }

    // Whoever moves the team on has, by doing so, received the order. Quietly:
    // the step's own notification below already tells command staff.
    dbExecute(
        "INSERT IGNORE INTO mission_dispatch_receipts (dispatch_id, team_id, user_id, created_at) VALUES (?, ?, ?, NOW())",
        [$dispatchId, $myTeamId, $userId]
    );

    // A team from before v3.325.0 may already have arrived as far as
    // mission_dispatch_acks is concerned, with no progress row to say so.
    $legacyArrived = (bool) dbFetchValue(
        $myTeamId
            ? "SELECT COUNT(*) FROM mission_dispatch_acks WHERE dispatch_id = ? AND team_id = ?"
            : "SELECT COUNT(*) FROM mission_dispatch_acks WHERE dispatch_id = ? AND user_id = ? AND team_id IS NULL",
        [$dispatchId, $myTeamId ?: $userId]
    );
    $recorded = recordDispatchProgress($dispatchId, $myTeamId, $userId, $step);
    // The note a team leaves on completing (v3.364.0), kept on the row that
    // says when, and only by the press that recorded the completion.
    if ($note !== null && $note !== '' && in_array('complete', $recorded, true)) {
        dbExecute(
            "UPDATE mission_dispatch_progress SET completed_note = ? WHERE dispatch_id = ? AND scope_key = ?",
            [mb_substr($note, 0, 500), $dispatchId, dispatchProgressScopeKey($myTeamId, $userId)]
        );
    }
    // A team that said «Δεν μπορώ» and is now moving on it after all.
    resolveOrderDeclineOnProgress('dispatch', $dispatchId, dispatchProgressScopeKey($myTeamId, $userId), $userId);

    if ($recorded) {
        $teamLabel = null;
        if ($myTeamId) {
            $teamRow = dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$myTeamId]);
            if ($teamRow) {
                $teamLabel = teamLabel($teamRow['codename'], $teamRow['team_number']);
            }
        }
        $responsibleUserId = $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null;

        // Arrival keeps its per-person row, whether pressed or backfilled by
        // «Ολοκληρώθηκε»: the activity log, the response report and the
        // assistant all read arrival from there.
        if (in_array('arrive', $recorded, true) && !$legacyArrived) {
            dbExecute(
                "INSERT IGNORE INTO mission_dispatch_acks (dispatch_id, team_id, user_id, created_at) VALUES (?, ?, ?, NOW())",
                [$dispatchId, $myTeamId, $userId]
            );
        }

        $auditAction = ['depart' => 'team_departed_dispatch', 'arrive' => 'team_arrived_dispatch', 'complete' => 'team_completed_dispatch'][$step];
        logAudit($auditAction, 'mission_dispatch_points', $dispatchId, null, [
            'mission_id' => $missionId, 'team_id' => $myTeamId, 'user_id' => $userId,
        ] + receiptAuditExtra($userId, $via));

        // Only the step that was pressed is announced. A backfilled one is not
        // news: «Ολοκληρώθηκε» from a team that never pressed «Έφτασα» says
        // "done", not "arrived" and then "done".
        if (in_array($step, $recorded, true) && !($step === 'arrive' && $legacyArrived)) {
            if ($step === 'arrive') {
                notifyDispatchArrival($missionId, $mission['title'], $responsibleUserId, $dispatch, $teamLabel, $userName, $userId, $via);
            } else {
                notifyDispatchStep($step, $missionId, $mission['title'], $responsibleUserId, $dispatch, $teamLabel, $userName, $userId, $note);
            }
        }

        // A team that arrives at a training case opens it for every member (v3.505.0): the other on-duty members are told.
        // After command's own alert above, so a slow teammate loop cannot delay it; it never throws.
        if ($step === 'arrive' && in_array('arrive', $recorded, true) && !$legacyArrived) {
            trainingCaseNotifyArrival($missionId, $dispatchId, $myTeamId, $userId);
        }
    }
    return null;
}

/**
 * Everything createMissionDispatch() checks about an order to a point or an area, and nothing it does: the team
 * is one of this mission's, the ring and the incident are real, the type and the shape are valid. Split out of
 * createMissionDispatch() in v3.452.0 so that a scenario can check an order when it is STAGED with the very
 * same rules that will check it when it is SENT - an order that could never be sent is refused when it is
 * written down, not when the exercise has begun. Pure: it reads, it writes nothing and tells no one.
 *
 * $input is the same array createMissionDispatch() takes. Returns ['ok' => false, 'error' => <text to show>],
 * or ['ok' => true, 'team_id' => int|null (null = every team), 'team_label' => string|null, 'ring_index' =>
 * int|null, 'incident' => array|null, 'type' => 'point'|'polygon', 'label' => string|null, 'geo' => array
 * (['lat' =>, 'lng' =>] for a point, [[lat, lng], ...] for an area), 'travel_mode' => 'foot'|'vehicle'|null].
 */
function prepareMissionDispatch(array $mission, array $input): array {
    $missionId = (int) $mission['id'];
    $teamIdRaw = $input['team_id'] ?? null;
    $teamId = ($teamIdRaw !== '' && $teamIdRaw !== null) ? (int) $teamIdRaw : null;
    $team = null;
    if ($teamId) {
        $team = dbFetchOne("SELECT id, codename, team_number FROM mission_teams WHERE id = ? AND mission_id = ?", [$teamId, $missionId]);
        if (!$team) {
            return ['ok' => false, 'error' => t('common.team_not_found')];
        }
    }
    $teamLabel = $team ? teamLabel($team['codename'], $team['team_number']) : null;

    // 0-3, matching LPB_RING_TABLE's own [25,50,75,95] index — set only by
    // the war-room.php ring shortcuts, null for a hand-drawn dispatch. Backs
    // the "reset ring assignments" bulk-clear (see mission-dispatch.php's
    // clear_ring_generated action).
    $ringIndexRaw = $input['ring_index'] ?? null;
    $ringIndex = ($ringIndexRaw !== '' && $ringIndexRaw !== null) ? (int) $ringIndexRaw : null;
    if ($ringIndex !== null && ($ringIndex < 0 || $ringIndex > 3)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    // The casualty this team is being sent to (v3.344.0): from the incident
    // card's «Στείλε ομάδα», a right-click on the incident's pin, or
    // «Καταχώριση και αποστολή ομάδας» on the map's incident form.
    $incident = null;
    if ((int) ($input['incident_id'] ?? 0) > 0) {
        $incident = loadIncidentForAction((int) ($input['incident_id'] ?? 0), $missionId);
        if (!$incident) {
            return ['ok' => false, 'error' => t('incident.report_not_found')];
        }
        if ($incident['resolved_at']) {
            return ['ok' => false, 'error' => t('incident.already_closed')];
        }
    }

    $type = (string) ($input['type'] ?? '');
    $label = trim((string) ($input['label'] ?? ''));
    $label = $label !== '' ? mb_substr($label, 0, 255) : null;
    $rawGeo = json_decode((string) ($input['geo'] ?? ''), true);

    // Same lat/lng range ping-location.php already enforces for a live GPS
    // fix — this is admin-drawn, not device-reported, but a malformed value
    // would still put a marker/zone somewhere nonsensical on the map and
    // corrupt any distance/ETA calculation against it.
    $isValidLatLng = fn($lat, $lng) => is_numeric($lat) && is_numeric($lng)
        && (float) $lat >= -90 && (float) $lat <= 90 && (float) $lng >= -180 && (float) $lng <= 180
        && !((float) $lat === 0.0 && (float) $lng === 0.0);

    if ($type === 'point') {
        if (!is_array($rawGeo) || !isset($rawGeo['lat'], $rawGeo['lng']) || !$isValidLatLng($rawGeo['lat'], $rawGeo['lng'])) {
            return ['ok' => false, 'error' => t('dispatch.invalid_point')];
        }
        $geo = ['lat' => (float) $rawGeo['lat'], 'lng' => (float) $rawGeo['lng']];
    } elseif ($type === 'polygon') {
        if (!is_array($rawGeo) || count($rawGeo) < 3) {
            return ['ok' => false, 'error' => t('dispatch.polygon_needs_3_points')];
        }
        foreach ($rawGeo as $pt) {
            if (!is_array($pt) || !isset($pt[0], $pt[1]) || !$isValidLatLng($pt[0], $pt[1])) {
                return ['ok' => false, 'error' => t('dispatch.invalid_point')];
            }
        }
        $geo = array_map(fn($pt) => [(float) $pt[0], (float) $pt[1]], $rawGeo);
    } else {
        return ['ok' => false, 'error' => t('dispatch.unknown_point_type')];
    }

    // On foot or with a vehicle, as the person giving the order chose in the
    // window (v3.438.0). Absent or anything else = the team's own transport,
    // and an order to every team has no one team to travel, so none.
    $travelMode = $teamId ? normalizeTravelMode($input['travel_mode'] ?? null) : null;

    return [
        'ok'          => true,
        'team_id'     => $teamId,
        'team_label'  => $teamLabel,
        'ring_index'  => $ringIndex,
        'incident'    => $incident,
        'type'        => $type,
        'label'       => $label,
        'geo'         => $geo,
        'travel_mode' => $travelMode,
    ];
}

/**
 * Command sends a point or an area to one team or to every team. This is the body of mission-dispatch.php's
 * `create` (v3.451.0), moved here unchanged so that anything else that has to send the very same order - a
 * step of a scenario, next - goes through the same checks, writes the same row and audit entry and tells the
 * same people as a hand-drawn one. Command only: the caller has checked that.
 *
 * $input is what the form posts, as post() returns it (a string, or ''/null when absent): team_id ('' = every
 * team), ring_index, incident_id, type ('point' or 'polygon'), label, geo (JSON text), travel_mode.
 * $userName is the sender's name, for the line the command staff who are not recipients get.
 *
 * Returns ['ok' => true, 'id' => <dispatch id>] or ['ok' => false, 'error' => <text to show>].
 */
function createMissionDispatch(array $mission, int $userId, string $userName, array $input): array {
    $prepared = prepareMissionDispatch($mission, $input);
    if (!$prepared['ok']) {
        return $prepared;
    }
    $missionId = (int) $mission['id'];
    $teamId = $prepared['team_id'];
    $teamLabel = $prepared['team_label'];
    $ringIndex = $prepared['ring_index'];
    $incident = $prepared['incident'];
    $type = $prepared['type'];
    $label = $prepared['label'];
    $geo = $prepared['geo'];
    $travelMode = $prepared['travel_mode'];

    $dispatchId = dbInsert(
        "INSERT INTO mission_dispatch_points (mission_id, team_id, type, geo, label, ring_index, incident_id, travel_mode, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
        [$missionId, $teamId, $type, json_encode($geo), $label, $ringIndex, $incident ? (int) $incident['id'] : null, $travelMode, $userId]
    );
    logAudit('create_mission_dispatch', 'mission_dispatch_points', $dispatchId, null, ['mission_id' => $missionId, 'team_id' => $teamId, 'type' => $type, 'ring_index' => $ringIndex, 'incident_id' => $incident ? (int) $incident['id'] : null, 'travel_mode' => $travelMode]);
    if ($incident) {
        markIncidentSeen($incident, (int) $userId);
    }

    // Recipients: a team-targeted dispatch only alerts (banner + sound) that
    // team — matching who can actually see the pin/area on their map
    // (loadMissionDispatchesForUser). Previously every approved participant
    // got the alert regardless of target, on the theory that "everyone
    // should know an order went out" even without seeing where — reversed
    // per explicit request: a team getting dispatched shouldn't sound an
    // alarm for every other team on the mission. A dispatch with no team
    // (sent to "all teams") still notifies everyone, since that's genuinely
    // for the whole mission.
    $recipientIds = actionRoomNotifyRecipientIds($missionId, $teamId ?: null, (int) $userId);

    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $titleKey = $type === 'point' ? 'dispatch.create_notify_title_point' : 'dispatch.create_notify_title_area';
    $kindKey = $type === 'point' ? 'dispatch.a_point' : 'dispatch.an_area';
    $labelSuffix = $label ? ' (' . $label . ')' : '';

    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $message = t('dispatch.create_notify_message', ['mission' => $mission['title'], 'kind' => t($kindKey, [], $lang), 'label_suffix' => $labelSuffix], $lang);
        sendNotification($recipientId, t($titleKey, [], $lang), $message, 'info', 'mission_dispatch_point', [
            'url' => $warRoomUrl,
            'tag' => 'dispatch-point-mission-' . $missionId,
            'bannerMission' => $missionId,
            // Lets the Action Room open this as the order popup and jump
            // straight to the point on the map (see war-room.php's banners).
            'dispatchId' => (int) $dispatchId,
        ]);
    }

    // Every System Administrator not already a real recipient above (not on
    // the targeted team, or not even an approved participant of this mission
    // at all) still gets the identical banner + sound alert, worded as a
    // third-person FYI naming who the real target was — admins watching any
    // Action Room see/hear everything in it, same rule now applied to
    // createMissionOrderAndNotify() for the other admin-to-user order types.
    $adminBystanderIds = array_values(array_diff(getSystemAdminIds((int) $userId), $recipientIds));
    if ($adminBystanderIds) {
        $fyiLangs = getUserLanguages($adminBystanderIds);
        foreach ($adminBystanderIds as $adminId) {
            $lang = $fyiLangs[$adminId] ?? DEFAULT_LANGUAGE;
            $fyiMessage = t('dispatch.create_admin_fyi', [
                'actor' => $userName,
                'kind' => t($kindKey, [], $lang),
                'mission' => $mission['title'],
                'label_suffix' => $labelSuffix,
                'target' => $teamLabel ?: t('common.all_teams', [], $lang),
            ], $lang);
            // No 'bannerMission': same rule as createMissionOrderAndNotify()'s
            // own admin FYI. This dispatch already produces an acknowledgement
            // card on every command-staff screen, listing the team it went to
            // with a box per person; a marquee saying the same thing less well
            // is the second announcement of one event. The targeted team's own
            // notification, just above, keeps its banner.
            sendNotification($adminId, t($titleKey, [], $lang), $fyiMessage, 'info', '', [
                'url' => $warRoomUrl,
                'tag' => 'dispatch-point-mission-' . $missionId,
            ]);
        }
    }

    return ['ok' => true, 'id' => (int) $dispatchId];
}

/**
 * «Ξανάνοιγμα» (v3.443.0): command takes back a «Ολοκληρώθηκε» a team pressed by mistake (or too soon) on a
 * dispatch point/area. Only the finish goes - when the team left and arrived stay - and so does the note it
 * wrote with it, so the order is a live one again on the team's map and in «Οι Εντολές μου». $scope is the
 * progress line ('t<team id>', or 'u<user id>' for a volunteer with no team). The team is told. Command only:
 * the caller has checked that. Returns null on success, else the error to show.
 */
function reopenMissionDispatch(array $mission, int $dispatchId, string $scope, int $userId): ?string {
    $missionId = (int) $mission['id'];
    if (!preg_match('/^[tu][0-9]{1,10}$/', $scope)) {
        return t('common.invalid_request');
    }
    $dispatch = dbFetchOne("SELECT id, label, type FROM mission_dispatch_points WHERE id = ? AND mission_id = ?", [$dispatchId, $missionId]);
    if (!$dispatch) {
        return t('common.not_found');
    }
    $line = dbFetchOne("SELECT completed_at FROM mission_dispatch_progress WHERE dispatch_id = ? AND scope_key = ?", [$dispatchId, $scope]);
    if (!$line || !$line['completed_at']) {
        return t('dispatch.reopen_not_completed');
    }
    $changed = dbExecute(
        "UPDATE mission_dispatch_progress SET completed_at = NULL, completed_by = NULL, completed_note = NULL
         WHERE dispatch_id = ? AND scope_key = ? AND completed_at IS NOT NULL",
        [$dispatchId, $scope]
    );
    if (!$changed) {
        return null;   // somebody else reopened it a moment ago
    }
    logAudit('reopen_mission_dispatch', 'mission_dispatch_points', $dispatchId, null, [
        'mission_id' => $missionId, 'scope' => $scope, 'was_completed_at' => $line['completed_at'],
    ]);

    $recipientIds = [];
    if ($scope[0] === 't') {
        $recipientIds = array_map('intval', array_column(dbFetchAll(
            "SELECT user_id FROM mission_team_members WHERE team_id = ? AND mission_id = ?", [(int) substr($scope, 1), $missionId]
        ), 'user_id'));
    } else {
        $recipientIds = [(int) substr($scope, 1)];
    }
    $recipientIds = array_values(array_diff($recipientIds, [$userId]));
    $langByUserId = getUserLanguages($recipientIds);
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $labelPart = $dispatch['label'] !== null && $dispatch['label'] !== '' ? ' «' . $dispatch['label'] . '»' : '';
        // The code of a new order, so the existing notification settings govern this too.
        sendNotification($recipientId, t('dispatch.reopen_notify_title', [], $lang),
            t('dispatch.reopen_notify_message', ['label_part' => $labelPart, 'mission' => $mission['title']], $lang),
            'warning', 'mission_dispatch_point', [
                'url' => $warRoomUrl,
                'tag' => 'dispatch-reopen-mission-' . $missionId,
                'bannerMission' => $missionId,
            ]);
    }
    return null;
}

// loadWaypointForAction() and currentWaypointSeq() moved here from
// mission-route.php (v3.333.0), for mobile-order-ack.php and the arrival prompt.
/**
 * A waypoint plus enough of its parent route/progress to authorize and act
 * on it in one query. Returns null if the waypoint doesn't belong to $missionId.
 * is_route_member reflects mission_route_members for $userId — the sole
 * authorization boundary for depart/arrive/complete/skip, independent of
 * current mission_team_members roster (see migration v109).
 */
function loadWaypointForAction(int $waypointId, int $missionId, int $userId): ?array {
    $row = dbFetchOne(
        "SELECT w.id, w.route_id, w.seq, w.lat, w.lng, w.label,
                w.require_photo, w.require_video, w.require_note,
                r.mission_id, r.team_id, r.completed_at AS route_completed_at, r.cancelled_at AS route_cancelled_at,
                p.departed_at, p.arrived_at, p.completed_at, p.skipped_at, p.out_of_sequence, p.note,
                p.cant_at, p.unlocked_at,
                EXISTS (SELECT 1 FROM mission_route_members rm WHERE rm.route_id = r.id AND rm.user_id = ?) AS is_route_member
         FROM mission_route_waypoints w
         JOIN mission_routes r ON r.id = w.route_id
         LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
         WHERE w.id = ? AND r.mission_id = ?",
        [$userId, $waypointId, $missionId]
    );
    return $row ?: null;
}

/** The lowest seq in $routeId that isn't closed yet (completed or skipped), or null if none. */
function currentWaypointSeq(int $routeId): ?int {
    $seq = dbFetchValue(
        "SELECT w.seq FROM mission_route_waypoints w
         LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
         WHERE w.route_id = ? AND p.completed_at IS NULL AND p.skipped_at IS NULL
         ORDER BY w.seq ASC LIMIT 1",
        [$routeId]
    );
    return ($seq !== false && $seq !== null) ? (int) $seq : null;
}

// ── A route point's photo, video and note (v3.350.0) ────────────────────────
//
// A point can ask for a photo, a video and a note, and «Ολοκληρώθηκε» is
// refused while any is missing. Until v3.350.0 that left a team with no honest
// way on when the photo could not be taken — a dead phone, a place where
// filming is not allowed — except «Μετάβαση» to a later point, which quietly
// closed the stuck point as "completed" with nothing on record. Now:
//
//   · the team presses «Δεν μπορώ» at the point, with a reason
//     (reportRouteWaypointCant()), and command is alerted and asked;
//   · command presses «Ξεκλείδωμα» (unlockRouteWaypoint()): the point closes
//     as completed without what was missing, marked as unlocked and by whom,
//     and the team is told to go on to the next point;
//   · «Μετάβαση» may no longer close a point whose deliverables are missing
//     (routeJumpBlocker()) — that is command's call, by «Ξεκλείδωμα» or
//     «Παράλειψη».
//
// The helpers below that used to be page-local in mission-route.php
// (missingRouteDeliverables, notifyRouteTeam, maybeCompleteRoute) moved here
// so the unlock can share them and the tests can reach them.

const ROUTE_CANT_REASONS = ['unsafe', 'device', 'not_allowed', 'other'];
const ROUTE_CANT_NOTE_MAX = 500;

/**
 * The translation keys of what $wp asks for and does not have yet — photo,
 * video, note — checked against what is on record (an earlier upload, a saved
 * note) or, for the note, $submittedNote when one arrives in the same request.
 * Keys rather than words, so a caller telling other people can say it in each
 * reader's language. $wp needs id, require_photo/video/note and note.
 */
function routeWaypointMissingKeys(array $wp, ?string $submittedNote): array {
    $missing = [];
    if (!empty($wp['require_photo']) && !dbFetchValue(
        "SELECT 1 FROM mission_photos WHERE route_waypoint_id = ? AND media_type = 'photo' LIMIT 1", [$wp['id']]
    )) {
        $missing[] = 'route.deliverable_photo';
    }
    if (!empty($wp['require_video']) && !dbFetchValue(
        "SELECT 1 FROM mission_photos WHERE route_waypoint_id = ? AND media_type = 'video' LIMIT 1", [$wp['id']]
    )) {
        $missing[] = 'route.deliverable_video';
    }
    if (!empty($wp['require_note'])) {
        $effectiveNote = $submittedNote !== null ? $submittedNote : ($wp['note'] ?? null);
        if ($effectiveNote === null || trim($effectiveNote) === '') {
            $missing[] = 'route.deliverable_note';
        }
    }
    return $missing;
}

/**
 * The same, in words. «Ολοκληρώθηκε» is a hard block on these, not a UI hint:
 * the offline queue replays "complete" later with nobody there to see a
 * client-side warning, so the request that tries to store completed_at is the
 * one place it can be enforced (mission-route.php).
 */
function missingRouteDeliverables(array $wp, ?string $submittedNote, ?string $lang = null): array {
    return array_map(fn($key) => t($key, [], $lang), routeWaypointMissingKeys($wp, $submittedNote));
}

/**
 * How a point is named to people: "2 «Γέφυρα»", or just "2" when command gave
 * it no name. Language-neutral on purpose — it goes into notifications whose
 * words are translated per reader around it.
 */
function routeWaypointRef(array $wp): string {
    $label = trim((string) ($wp['label'] ?? ''));
    return (string) (int) $wp['seq'] . ($label !== '' ? ' «' . $label . '»' : '');
}

/**
 * «Μετάβαση» to the point at $targetSeq closes every earlier point still open
 * (mission-route.php's depart). It may not close one whose photo, video or
 * note is missing: that would record it as completed with nothing to show, and
 * it is command's call, by «Ξεκλείδωμα» or «Παράλειψη». Returns the first such
 * point — ['waypoint' => row, 'missing' => keys] — or null when the way is clear.
 */
function routeJumpBlocker(int $routeId, int $targetSeq): ?array {
    $rows = dbFetchAll(
        "SELECT w.id, w.seq, w.label, w.require_photo, w.require_video, w.require_note, p.note
         FROM mission_route_waypoints w
         LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
         WHERE w.route_id = ? AND w.seq < ? AND p.completed_at IS NULL AND p.skipped_at IS NULL
           AND (w.require_photo = 1 OR w.require_video = 1 OR w.require_note = 1)
         ORDER BY w.seq",
        [$routeId, $targetSeq]
    );
    foreach ($rows as $row) {
        $missing = routeWaypointMissingKeys($row, null);
        if ($missing) {
            return ['waypoint' => $row, 'missing' => $missing];
        }
    }
    return null;
}

/**
 * «Δεν μπορώ» at a route point: the team cannot send the photo, video or note
 * it asks for, and asks command to let them go on. $wp is a
 * loadWaypointForAction() row for $userId. The first press answers for the
 * team — progress is team state — so a second press finds the request already
 * made and is not an error. Returns null on success, else the error to show.
 */
function reportRouteWaypointCant(array $mission, array $wp, int $userId, string $userName, string $reason, ?string $note): ?string {
    if (!in_array($reason, ROUTE_CANT_REASONS, true)) {
        return t('decline.pick_reason');
    }
    $note = trim((string) $note);
    $note = $note !== '' ? mb_substr($note, 0, ROUTE_CANT_NOTE_MAX) : null;
    if ($reason === 'other' && $note === null) {
        return t('decline.other_needs_note');
    }
    if (empty($wp['is_route_member'])) {
        return t('dispatch.not_your_team');
    }
    if ($wp['route_cancelled_at'] || $wp['route_completed_at']) {
        return t('route.already_closed');
    }
    if ($wp['completed_at'] || $wp['skipped_at']) {
        return t('route.waypoint_already_closed');
    }
    $missing = routeWaypointMissingKeys($wp, null);
    if (!$missing) {
        return t('route.cant.nothing_missing');
    }

    $rows = dbExecute(
        "UPDATE mission_route_progress SET cant_at = NOW(), cant_by = ?, cant_reason = ?, cant_note = ?
         WHERE waypoint_id = ? AND cant_at IS NULL AND completed_at IS NULL AND skipped_at IS NULL",
        [$userId, $reason, $note, $wp['id']]
    );
    if ($rows <= 0) {
        return null;
    }
    logAudit('route_waypoint_cant', 'mission_route_waypoints', (int) $wp['id'], null, [
        'mission_id' => (int) $mission['id'], 'reason' => $reason, 'missing' => $missing,
    ]);
    notifyRouteUnlockRequest($mission, $wp, $userId, $userName, $reason, $note, $missing);
    return null;
}

/**
 * Tells command staff a team is stuck at a point and waiting to be let on —
 * loud (banner, sound, the app's urgent channel) and as a popup carrying the
 * «Ξεκλείδωμα» button itself. Its code is deliberately not registered in
 * notification_settings, like «Δεν μπορώ» on an order: a team waiting in the
 * field for an answer is not something a coordinator gets to mute.
 */
function notifyRouteUnlockRequest(array $mission, array $wp, int $actorId, string $actorName, string $reason, ?string $note, array $missingKeys): void {
    $missionId = (int) $mission['id'];
    $teamLbl = null;
    if (!empty($wp['team_id'])) {
        $teamRow = dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$wp['team_id']]);
        $teamLbl = $teamRow ? teamLabel($teamRow['codename'], $teamRow['team_number']) : null;
    }
    $staffIds = getMissionCommandStaffIds($missionId, $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $actorId);
    $langs = getUserLanguages($staffIds);
    foreach ($staffIds as $recipientId) {
        $lang = $langs[$recipientId] ?? DEFAULT_LANGUAGE;
        $vars = [
            'who'     => $teamLbl !== null ? t('decline.who_team', ['team' => $teamLbl, 'name' => $actorName], $lang) : $actorName,
            'items'   => implode(', ', array_map(fn($key) => t($key, [], $lang), $missingKeys)),
            'point'   => routeWaypointRef($wp),
            'reason'  => t('route.cant.reason.' . $reason, [], $lang),
            'note'    => $note !== null ? t('decline.note_part', ['note' => $note], $lang) : '',
            'mission' => $mission['title'],
        ];
        sendNotification(
            $recipientId,
            t('route.notify_unlock_request_title', $vars, $lang),
            t('route.notify_unlock_request_message', $vars, $lang),
            'warning',
            'mission_route_unlock_request',
            [
                'url'           => rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId,
                'tag'           => 'route-unlock-request-mission-' . $missionId . '-wp-' . (int) $wp['id'],
                'bannerMission' => $missionId,
                'popupInfo'     => 'mission_route_unlock_request',
                'routeId'       => (int) $wp['route_id'],
                'waypointId'    => (int) $wp['id'],
            ]
        );
    }
}

/**
 * «Ξεκλείδωμα»: command lets the team on past a point whose photo, video or
 * note it could not send. The point closes as completed — by command, marked
 * unlocked — the route moves to its next point, and the team is told to go on.
 * Offered when the team asked, or when it is standing at the point with
 * something missing (a request by radio needs no press on the phone). $wp is a
 * loadWaypointForAction() row. Returns null on success, else the error to show.
 */
function unlockRouteWaypoint(array $mission, array $wp, int $userId): ?string {
    if ($wp['route_cancelled_at'] || $wp['route_completed_at']) {
        return t('route.already_closed');
    }
    if ($wp['completed_at'] || $wp['skipped_at']) {
        return t('route.waypoint_already_closed');
    }
    if (empty($wp['cant_at']) && !routeWaypointMissingKeys($wp, null)) {
        return t('route.unlock.nothing_to_unlock');
    }

    // AND completed_at IS NULL: the team's own «Ολοκληρώθηκε» may land in the
    // same instant; exactly one of the two closes the point.
    $rows = dbExecute(
        "UPDATE mission_route_progress
         SET completed_at = NOW(), completed_by = ?, unlocked_at = NOW(), unlocked_by = ?, reported_at = NOW()
         WHERE waypoint_id = ? AND completed_at IS NULL AND skipped_at IS NULL",
        [$userId, $userId, $wp['id']]
    );
    if ($rows <= 0) {
        return null;
    }
    $missionId = (int) $mission['id'];
    logAudit('unlock_route_waypoint', 'mission_route_waypoints', (int) $wp['id'], null, ['mission_id' => $missionId]);

    $next = dbFetchOne(
        "SELECT w.seq, w.label FROM mission_route_waypoints w
         LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
         WHERE w.route_id = ? AND p.completed_at IS NULL AND p.skipped_at IS NULL
         ORDER BY w.seq LIMIT 1",
        [$wp['route_id']]
    );
    notifyRouteTeam(
        $missionId, (int) $wp['route_id'], $userId, 'mission_route_unlocked', 'route.notify_unlocked_title', [],
        $next ? 'route.notify_unlocked_message' : 'route.notify_unlocked_message_last',
        ['point' => routeWaypointRef($wp), 'next' => $next ? routeWaypointRef($next) : '', 'mission' => $mission['title']]
    );
    maybeCompleteRoute((int) $wp['route_id'], $userId);
    return null;
}

/**
 * Notify every member actually assigned to a route about a route-level event
 * — "point skipped", "point unlocked" and "route cancelled", the admin-initiated
 * events the field team itself must be pushed (per the noise-reduction rule:
 * push only on arrival/skip/cancel/route-completion, everything else rides
 * the silent 5s poll). Keyed on route_id (mission_route_members), not
 * team_id — a route may only involve a subset of its nominal team.
 */
function notifyRouteTeam(int $missionId, int $routeId, int $excludeUserId, string $code, string $titleKey, array $titleVars, string $messageKey, array $messageVars): void {
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $memberIds = array_values(array_diff(
        array_map('intval', array_column(dbFetchAll("SELECT user_id FROM mission_route_members WHERE route_id = ?", [$routeId]), 'user_id')),
        [$excludeUserId]
    ));
    $langByUserId = getUserLanguages($memberIds);
    foreach ($memberIds as $memberId) {
        $lang = $langByUserId[$memberId] ?? DEFAULT_LANGUAGE;
        sendNotification($memberId, t($titleKey, $titleVars, $lang), t($messageKey, $messageVars, $lang), 'warning', $code, [
            'url' => $warRoomUrl,
            'tag' => 'route-' . $code . '-mission-' . $missionId,
            'bannerMission' => $missionId,
            // Opens as an order-popup notice («Κατάλαβα») rather than a ticker
            // line: a cancelled route or a dropped point changes what the team
            // is doing right now. See war-room.php's banners.
            'popupInfo' => $code,
            'routeId' => $routeId,
        ]);
    }
}

/**
 * Whether every waypoint of $routeId is now closed (completed or skipped) —
 * if so, the route itself is done: stamp mission_routes.completed_at and
 * auto-fulfill the underlying mission_orders recipients (mirrors how a
 * 'task' order is fulfilled, except a route fulfills itself the moment its
 * last stop closes instead of waiting on a manual complete click).
 */
function maybeCompleteRoute(int $routeId, int $actorId): bool {
    $remaining = (int) dbFetchValue(
        "SELECT COUNT(*) FROM mission_route_waypoints w
         LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
         WHERE w.route_id = ? AND p.completed_at IS NULL AND p.skipped_at IS NULL",
        [$routeId]
    );
    if ($remaining > 0) {
        return false;
    }
    $route = dbFetchOne("SELECT id, mission_id, team_id, order_id, completed_at FROM mission_routes WHERE id = ?", [$routeId]);
    if (!$route || $route['completed_at']) {
        return false;
    }

    // AND completed_at IS NULL: this function is called from depart/arrive/
    // complete/skip/unlock, so two waypoints of the same route closing within
    // the same instant (or a live tap racing an offline-queue replay) can both
    // reach here having both seen $route['completed_at'] as still null. The
    // WHERE guard + rowCount() check ensures only one of them actually
    // stamps the route complete and fires the "route completed"
    // notification — without it, both would.
    $rows = dbExecute("UPDATE mission_routes SET completed_at = NOW() WHERE id = ? AND completed_at IS NULL", [$routeId]);
    if ($rows === 0) {
        return false;
    }
    if ($route['order_id']) {
        dbExecute("UPDATE mission_order_recipients SET fulfilled_at = NOW() WHERE order_id = ? AND fulfilled_at IS NULL", [$route['order_id']]);
    }

    $mission = dbFetchOne("SELECT title, responsible_user_id FROM missions WHERE id = ?", [$route['mission_id']]);
    $teamRow = $route['team_id'] ? dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$route['team_id']]) : null;
    $teamLbl = $teamRow ? teamLabel($teamRow['codename'], $teamRow['team_number']) : routeMixedTeamLabel($routeId);
    notifyCommandStaffBanner(
        (int) $route['mission_id'], $mission['title'] ?? '', $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $actorId,
        'mission_route_completed', 'route.notify_completed_title', [],
        'route.notify_completed_message', ['team' => $teamLbl, 'mission' => $mission['title'] ?? '']
    );
    logAudit('complete_mission_route', 'mission_routes', $routeId, null, ['mission_id' => $route['mission_id'], 'team_id' => $route['team_id']]);
    // The team that finished its route may be the one a waiting phase of the scenario was waiting for (v3.461.0): this is the only
    // place a route is stamped complete. The hook never gets in the way of the completion itself.
    scenarioAfterOrderFinished((int) $route['mission_id']);
    return true;
}

/** The most waypoints a route can have, the one that returns to the start included. */
const ROUTE_MAX_WAYPOINTS = 30;

/**
 * Everything createMissionRoute() checks about a route that belongs to the ROUTE itself, and nothing it does: the
 * team (when one is named) is one of this mission's, the ring is 0-3, and the waypoints are one to thirty valid
 * points. Split out of createMissionRoute() in v3.455.0 - as prepareMissionDispatch() and prepareMissionSector()
 * were - so that a scenario can check a route when it is STAGED with the very rules that will check it when it is
 * SENT: a route that could never be sent is refused when it is written down, not when the exercise has begun. Pure:
 * it reads, it writes nothing and tells no one. The checks run in the order the endpoint always ran them, so a form
 * with two mistakes gets the same message it always got.
 *
 * It does NOT ask who is on the team today (resolveMissionRouteRecipients(), at send) nor whether the team has
 * pinged yet for the return waypoint (createMissionRoute(), at send): both change between the day a plan is written
 * and the day it is played.
 *
 * $input is what the form posts, as post() returns it (a string, or ''/null when absent): team_id ('' = no team: a
 * route for people picked across teams), ring_index, title, waypoints (JSON text of [{lat, lng, label,
 * instructions, dwell_minutes, require_photo, require_video, require_note}, ...]), add_return_waypoint ('1'),
 * member_ids (JSON text), is_closed_loop ('1'), travel_mode. Returns ['ok' => false, 'error' => <text to show>], or
 * ['ok' => true, 'team_id' => int|null, 'team' => row|null, 'team_label' => string|null, 'ring_index' => int|null,
 * 'title' => string|null, 'waypoints' => list (as submitted, without the return waypoint), 'add_return' => bool
 * (asked for AND a team is named), 'member_ids' => int[] (as submitted), 'closed_loop_asked' => bool,
 * 'travel_mode' => 'foot'|'vehicle'|null (as chosen; a route with no team stores none)].
 */
function prepareMissionRoute(array $mission, array $input): array {
    $missionId = (int) $mission['id'];

    // team_id is optional (migration v110): a route can be assembled from
    // specific individuals across two or more different teams instead of
    // always belonging to one nominal team — see the cross-team branch of
    // resolveMissionRouteRecipients().
    $teamIdRaw = $input['team_id'] ?? null;
    $teamId = ($teamIdRaw !== '' && $teamIdRaw !== null) ? (int) $teamIdRaw : null;
    $team = null;
    if ($teamId !== null) {
        $team = dbFetchOne("SELECT id, codename, team_number FROM mission_teams WHERE id = ? AND mission_id = ?", [$teamId, $missionId]);
        if (!$team) {
            return ['ok' => false, 'error' => t('common.team_not_found')];
        }
    }

    // 0-3, matching LPB_RING_TABLE's own [25,50,75,95] index — set only by
    // the war-room.php ring shortcuts, null for a hand-drawn route. Backs
    // the "reset ring assignments" bulk-clear (see the clear_ring_generated
    // action of mission-route.php).
    $ringIndexRaw = $input['ring_index'] ?? null;
    $ringIndex = ($ringIndexRaw !== '' && $ringIndexRaw !== null) ? (int) $ringIndexRaw : null;
    if ($ringIndex !== null && ($ringIndex < 0 || $ringIndex > 3)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    $title = trim((string) ($input['title'] ?? ''));
    $title = $title !== '' ? mb_substr($title, 0, 255) : null;

    $waypointsRaw = json_decode((string) ($input['waypoints'] ?? ''), true);
    if (!is_array($waypointsRaw) || count($waypointsRaw) < 1) {
        return ['ok' => false, 'error' => t('route.needs_one_waypoint')];
    }
    if (count($waypointsRaw) > ROUTE_MAX_WAYPOINTS) {
        return ['ok' => false, 'error' => t('route.too_many_waypoints')];
    }

    $waypoints = [];
    foreach ($waypointsRaw as $wp) {
        if (!is_array($wp) || !isset($wp['lat'], $wp['lng']) || !is_numeric($wp['lat']) || !is_numeric($wp['lng'])) {
            return ['ok' => false, 'error' => t('route.invalid_waypoint')];
        }
        // Same range check ping-location.php already applies to a live GPS
        // fix — a waypoint is admin-placed, not device-reported, but a
        // malformed/out-of-range value here would still corrupt the map and
        // every downstream distance/ETA calculation against it.
        $wpLat = (float) $wp['lat']; $wpLng = (float) $wp['lng'];
        if ($wpLat < -90 || $wpLat > 90 || $wpLng < -180 || $wpLng > 180 || ($wpLat == 0 && $wpLng == 0)) {
            return ['ok' => false, 'error' => t('route.invalid_waypoint')];
        }
        $label = isset($wp['label']) ? trim((string) $wp['label']) : '';
        $instructions = isset($wp['instructions']) ? trim((string) $wp['instructions']) : '';
        $dwellRaw = $wp['dwell_minutes'] ?? null;
        $waypoints[] = [
            'lat'           => (float) $wp['lat'],
            'lng'           => (float) $wp['lng'],
            'label'         => $label !== '' ? mb_substr($label, 0, 255) : null,
            'instructions'  => $instructions !== '' ? mb_substr($instructions, 0, 2000) : null,
            'dwell_minutes' => ($dwellRaw !== null && $dwellRaw !== '' && is_numeric($dwellRaw)) ? max(0, (int) $dwellRaw) : null,
            'require_photo' => !empty($wp['require_photo']) ? 1 : 0,
            'require_video' => !empty($wp['require_video']) ? 1 : 0,
            'require_note'  => !empty($wp['require_note']) ? 1 : 0,
        ];
    }

    $memberIdsRaw = json_decode((string) ($input['member_ids'] ?? ''), true);

    return [
        'ok'                => true,
        'team_id'           => $teamId,
        'team'              => $team,
        'team_label'        => $team ? teamLabel($team['codename'], $team['team_number']) : null,
        'ring_index'        => $ringIndex,
        'title'             => $title,
        'waypoints'         => $waypoints,
        // Single-team mode only: cross-team routes have no one team to capture a position from, and the composer
        // itself hides this checkbox in that mode, so it should never even arrive truthy there — the $teamId check
        // is still the real authorization boundary, not just a UI nicety.
        'add_return'        => ($input['add_return_waypoint'] ?? '') === '1' && $teamId !== null,
        'member_ids'        => is_array($memberIdsRaw) ? array_map('intval', $memberIdsRaw) : [],
        'closed_loop_asked' => ($input['is_closed_loop'] ?? '') === '1',
        // On foot or with a vehicle, as the person giving the order chose in the composer (v3.438.0). Absent or
        // anything else = the team's own transport.
        'travel_mode'       => normalizeTravelMode($input['travel_mode'] ?? null),
    ];
}

/**
 * Who a route goes to, asked at the moment it is sent (the roster is live state). With a team: the team's members
 * who take part in the Action Room, narrowed to the submitted subset when there is one (a forged id can never add
 * someone who is not on the team; no subset, or nothing of it surviving, is the whole team). With no team: the
 * submitted people who are approved on the mission and take part in the Action Room - there is no "whole roster"
 * to fall back to, so none selected is an error. Returns ['ok' => false, 'error' => text] or ['ok' => true,
 * 'recipient_ids' => int[], 'team_label' => the team's label, or the members' own names for a cross-team route].
 */
function resolveMissionRouteRecipients(int $missionId, ?array $team, array $submittedMemberIds): array {
    if ($team !== null) {
        // Single-team mode. Optional subset of the team this specific route
        // actually applies to (e.g. only 2 of 4 members sent on a temporary
        // task) — see migration v109. Every submitted id is intersected
        // against the team's real roster: a forged member_ids array must
        // never be able to add a recipient/actor who isn't even on this
        // team. No subset submitted (or nothing survives the intersection)
        // falls back to the whole team — the composer's default, unchanged
        // old behavior.
        //
        // Narrowed to the team members who take part in the Action Room: a
        // route is an order with waypoints to acknowledge and walk, and
        // somebody whose phone is not in the operation can neither see it nor
        // clear it. On a team of five carried by one phone, the route goes to
        // that phone.
        $teamRoster = array_values(array_intersect(
            array_map('intval', array_column(dbFetchAll("SELECT user_id FROM mission_team_members WHERE team_id = ?", [(int) $team['id']]), 'user_id')),
            actionRoomParticipantIds($missionId)
        ));
        if (empty($teamRoster)) {
            return ['ok' => false, 'error' => t('route.team_has_no_gps_members')];
        }
        $recipientIds = !empty($submittedMemberIds)
            ? array_values(array_intersect($teamRoster, $submittedMemberIds))
            : $teamRoster;
        if (empty($recipientIds)) {
            $recipientIds = $teamRoster;
        }
        return ['ok' => true, 'recipient_ids' => $recipientIds, 'team_label' => teamLabel($team['codename'], $team['team_number'])];
    }

    // Cross-team mode (migration v110): no single team, so there's no
    // "whole roster" to fall back to — the admin must explicitly pick
    // who this route applies to. Validated against every approved
    // participant of the MISSION (not just one team), so a forged id
    // still can't add a recipient/actor who isn't even on this mission.
    $approvedIds = array_values(array_intersect(
        array_map('intval', array_column(dbFetchAll(
            "SELECT DISTINCT pr.volunteer_id FROM participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             WHERE s.mission_id = ? AND pr.status = ?",
            [$missionId, PARTICIPATION_APPROVED]
        ), 'volunteer_id')),
        actionRoomParticipantIds($missionId)
    ));
    $recipientIds = array_values(array_intersect($approvedIds, $submittedMemberIds));
    if (empty($recipientIds)) {
        return ['ok' => false, 'error' => t('route.select_at_least_one_member')];
    }
    // No team codename exists for a cross-team route — the members'
    // own names stand in for it wherever {team} is substituted into a
    // notification template (see routeMixedTeamLabel()'s docblock for
    // why this must stay untranslated/language-neutral).
    $memberNamePlaceholders = implode(',', array_fill(0, count($recipientIds), '?'));
    $teamLbl = implode(', ', array_column(dbFetchAll(
        "SELECT name FROM users WHERE id IN ($memberNamePlaceholders) ORDER BY name",
        $recipientIds
    ), 'name'));
    return ['ok' => true, 'recipient_ids' => $recipientIds, 'team_label' => $teamLbl];
}

/**
 * Command sends a route («Εντολή Πορείας»): an ordered patrol of one to thirty waypoints for one team (or for people
 * picked across teams), each with its instructions, an advisory dwell time and the photo/video/note it expects. This
 * is the body of mission-route.php's `create` (v3.455.0), moved here unchanged so that anything else that has to send
 * the very same route - a step of a scenario, next - goes through the same checks, writes the same rows and audit
 * entry and tells the same people as a hand-drawn one: the route, its members, the underlying order (the push, the
 * banner, «Ελήφθη») and every waypoint with its progress row. Command only: the caller has checked that.
 *
 * $input is the form's: see prepareMissionRoute(). Returns ['ok' => true, 'id' => <route id>] or ['ok' => false,
 * 'error' => <text to show>].
 */
function createMissionRoute(array $mission, int $userId, array $input): array {
    $prepared = prepareMissionRoute($mission, $input);
    if (!$prepared['ok']) {
        return $prepared;
    }
    $missionId = (int) $mission['id'];
    $teamId = $prepared['team_id'];
    $team = $prepared['team'];
    $ringIndex = $prepared['ring_index'];
    $title = $prepared['title'];
    $waypoints = $prepared['waypoints'];

    // Captures the team's own current position (their latest ping, same
    // "team is one unit" join shape computeDispatchEta() uses) and appends
    // it as one more real waypoint, so the patrol's last leg is a genuine
    // tracked depart/arrive/complete back to wherever the team actually
    // started — not just cosmetic. Silently does nothing if the team has no
    // ping yet, same "advisory, never blocks route creation" choice already
    // made for is_closed_loop just below.
    if ($prepared['add_return']) {
        $startPing = dbFetchOne(
            "SELECT vp.lat, vp.lng
             FROM volunteer_pings vp
             JOIN mission_team_members mtm ON mtm.user_id = vp.user_id
             JOIN shifts s ON s.id = vp.shift_id AND s.mission_id = mtm.mission_id
             WHERE mtm.team_id = ?
             ORDER BY vp.created_at DESC LIMIT 1",
            [$teamId]
        );
        if ($startPing) {
            $waypoints[] = [
                'lat'           => (float) $startPing['lat'],
                'lng'           => (float) $startPing['lng'],
                'label'         => t('route.return_to_start_label'),
                'instructions'  => null,
                'dwell_minutes' => null,
                'require_photo' => 0,
                'require_video' => 0,
                'require_note'  => 0,
            ];
        }
    }

    // The cap checked in prepareMissionRoute() counts only what the composer submitted. The
    // return waypoint is appended AFTER it and is a real, tracked waypoint of
    // its own (depart/arrive/complete like any other), so it has to count
    // against the same 30 — otherwise it silently stored 31. That was reachable,
    // not theoretical: the old ring perimeter routes arrived at exactly 30,
    // always carried a team,
    // and the composer only hides this checkbox in cross-team mode. Re-checked
    // here rather than pre-emptively lowering the submit-time cap to 29, so a
    // route that never asked for a return waypoint still gets its full 30 and
    // the error names the real cause.
    if (count($waypoints) > ROUTE_MAX_WAYPOINTS) {
        return ['ok' => false, 'error' => t('route.too_many_waypoints_with_return')];
    }

    $who = resolveMissionRouteRecipients($missionId, $team, $prepared['member_ids']);
    if (!$who['ok']) {
        return $who;
    }
    $recipientIds = $who['recipient_ids'];
    $teamLbl = $who['team_label'];

    // Purely a map-rendering hint (draw the connecting line back to point 1) —
    // never adds a waypoint the team has to visit, and geometrically meaningless
    // under 3 points, so silently ignore rather than reject a 1-2 point route
    // that happened to send it (e.g. a stale composer click before points were added).
    $isClosedLoop = ($prepared['closed_loop_asked'] && count($waypoints) >= 3) ? 1 : 0;

    $travelMode = $prepared['travel_mode'];

    $routeId = dbInsert(
        "INSERT INTO mission_routes (mission_id, team_id, title, is_closed_loop, ring_index, travel_mode, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
        [$missionId, $teamId, $title, $isClosedLoop, $ringIndex, $teamId !== null ? $travelMode : null, $userId]
    );
    foreach ($recipientIds as $memberId) {
        dbInsert("INSERT INTO mission_route_members (route_id, user_id, added_at) VALUES (?, ?, NOW())", [$routeId, $memberId]);
    }

    // task_text on the underlying order is just a compact summary — the real
    // per-waypoint content lives in mission_route_waypoints and is what the
    // "Η Πορεία μου" card actually renders; this only feeds the generic
    // order history/report views that already know how to print task_text.
    $summary = $title
        ? t('route.order_summary_titled', ['title' => $title, 'count' => count($waypoints)])
        : t('route.order_summary_untitled', ['count' => count($waypoints)]);

    $orderId = createMissionOrderAndNotify(
        $missionId, $mission['title'], 'route', $userId, $recipientIds,
        'order.route.title', ['team' => $teamLbl],
        null, 'order.route.message', ['team' => $teamLbl, 'count' => count($waypoints)],
        $summary
    );
    dbExecute("UPDATE mission_routes SET order_id = ? WHERE id = ?", [$orderId, $routeId]);

    $seq = 1;
    foreach ($waypoints as $wp) {
        $waypointId = dbInsert(
            "INSERT INTO mission_route_waypoints (route_id, seq, lat, lng, label, instructions, dwell_minutes, require_photo, require_video, require_note, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())",
            [$routeId, $seq, $wp['lat'], $wp['lng'], $wp['label'], $wp['instructions'], $wp['dwell_minutes'], $wp['require_photo'], $wp['require_video'], $wp['require_note']]
        );
        dbInsert("INSERT INTO mission_route_progress (waypoint_id, route_id, team_id) VALUES (?, ?, ?)", [$waypointId, $routeId, $teamId]);
        $seq++;
    }

    logAudit('create_mission_route', 'mission_routes', $routeId, null, ['mission_id' => $missionId, 'team_id' => $teamId, 'member_ids' => $recipientIds, 'waypoints' => count($waypoints), 'ring_index' => $ringIndex]);

    return ['ok' => true, 'id' => (int) $routeId];
}

/**
 * «Ξανάνοιγμα διαδρομής» (v3.443.0): command takes back the completion of a route that closed too soon or by
 * mistake. A route completes by itself when its last point closes, so reopening is undoing that: the route is
 * no longer completed, the point that closed it last (completed or skipped, latest time, the later stop on a
 * tie) is open again, and the order behind the route is no longer fulfilled. Everything the team did before
 * stays. The team is told. Command only: the caller has checked that. Returns null on success, else the error.
 */
function reopenMissionRoute(array $mission, int $routeId, int $userId): ?string {
    $missionId = (int) $mission['id'];
    $route = dbFetchOne("SELECT id, title, order_id, completed_at, cancelled_at FROM mission_routes WHERE id = ? AND mission_id = ?", [$routeId, $missionId]);
    if (!$route) {
        return t('common.not_found');
    }
    if ($route['cancelled_at'] || !$route['completed_at']) {
        return t('route.reopen_not_completed');
    }
    $last = dbFetchOne(
        "SELECT w.id FROM mission_route_waypoints w
         JOIN mission_route_progress p ON p.waypoint_id = w.id
         WHERE w.route_id = ? AND (p.completed_at IS NOT NULL OR p.skipped_at IS NOT NULL)
         ORDER BY COALESCE(p.completed_at, p.skipped_at) DESC, w.seq DESC LIMIT 1",
        [$routeId]
    );
    if ($last) {
        dbExecute(
            "UPDATE mission_route_progress
             SET completed_at = NULL, completed_by = NULL, skipped_at = NULL, skipped_by = NULL, skip_reason = NULL,
                 unlocked_at = NULL, unlocked_by = NULL
             WHERE waypoint_id = ?",
            [(int) $last['id']]
        );
    }
    $changed = dbExecute("UPDATE mission_routes SET completed_at = NULL WHERE id = ? AND completed_at IS NOT NULL", [$routeId]);
    if (!$changed) {
        return null;   // somebody else reopened it a moment ago
    }
    if ($route['order_id']) {
        dbExecute("UPDATE mission_order_recipients SET fulfilled_at = NULL WHERE order_id = ?", [(int) $route['order_id']]);
    }
    logAudit('reopen_mission_route', 'mission_routes', $routeId, null, [
        'mission_id' => $missionId, 'was_completed_at' => $route['completed_at'], 'waypoint_id' => $last ? (int) $last['id'] : null,
    ]);
    // The code of a point skipped on the team's route: the closest existing notice of command changing a route's progress.
    notifyRouteTeam($missionId, $routeId, $userId, 'mission_route_skipped', 'route.notify_reopened_title', [], 'route.notify_reopened_message',
        ['title' => ($route['title'] !== null && $route['title'] !== '') ? $route['title'] : t('route.default_title'), 'mission' => $mission['title']]);
    return null;
}

/**
 * «Έφτασα» at a route point: records the arrival for the whole team, with the
 * position it was reported from and how far that was from the point. Shared
 * by mission-route.php and, for «Έφτασα» pressed on the phone's «Έφτασες;»
 * notification, mobile-order-ack.php (v3.333.0). $wp is a
 * loadWaypointForAction() row the caller has authorised (route member, route
 * open, point not closed). Returns whether THIS call recorded the arrival.
 */
function recordRouteWaypointArrival(array $mission, array $wp, int $userId, ?float $lat, ?float $lng, ?float $acc, string $eventTs, string $reportedAtTs, int $outOfSequence, ?string $via = null): bool {
    // Out-of-range GPS (same bounds as ping-location.php) is treated as "no
    // fix", not a reason to fail the arrival itself — the action this exists
    // for is a real-world event that must still record even if the browser
    // handed back garbage coordinates.
    if ($lat !== null && ($lat < -90 || $lat > 90)) { $lat = null; }
    if ($lng !== null && ($lng < -180 || $lng > 180)) { $lng = null; }
    if ($lat === 0.0 && $lng === 0.0) { $lat = null; $lng = null; }
    $distance = ($lat !== null && $lng !== null) ? (int) round(gpsDistanceMeters((float) $wp['lat'], (float) $wp['lng'], $lat, $lng)) : null;
    $waypointId = (int) $wp['id'];

    // AND arrived_at IS NULL closes a real race: the caller's check reads a
    // snapshot taken before this UPDATE runs, so two team members tapping
    // "arrive" within the same instant both pass it. Without this guard the
    // later UPDATE silently overwrites the earlier one's GPS/who-arrived data
    // and command staff gets a duplicate arrival notification. rowCount()
    // tells us which request (if either) actually won the race — only that
    // one logs/notifies.
    $rows = dbExecute(
        "UPDATE mission_route_progress
         SET arrived_at = ?, arrived_by = ?, arrived_lat = ?, arrived_lng = ?, arrived_accuracy_m = ?, arrived_distance_m = ?,
             departed_at = COALESCE(departed_at, ?), departed_by = COALESCE(departed_by, ?), out_of_sequence = ?, reported_at = ?
         WHERE waypoint_id = ? AND arrived_at IS NULL",
        [$eventTs, $userId, $lat, $lng, $acc, $distance, $eventTs, $userId, $outOfSequence, $reportedAtTs, $waypointId]
    );
    if ($rows <= 0) {
        return false;
    }

    $missionId = (int) $mission['id'];
    resolveOrderDeclineOnProgress('route', (int) $wp['route_id'], 'all', $userId);
    logAudit('arrive_route_waypoint', 'mission_route_waypoints', $waypointId, null, ['mission_id' => $missionId, 'distance_m' => $distance] + receiptAuditExtra($userId, $via));

    $teamRow = $wp['team_id'] ? dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$wp['team_id']]) : null;
    $teamLbl = $teamRow ? teamLabel($teamRow['codename'], $teamRow['team_number']) : routeMixedTeamLabel((int) $wp['route_id']);
    $label = ($wp['label'] !== null && $wp['label'] !== '') ? $wp['label'] : t('route.waypoint_fallback_label', ['seq' => $wp['seq']]);
    notifyCommandStaffBanner(
        $missionId, $mission['title'], $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId,
        'mission_route_arrival', 'route.notify_arrival_title', [],
        // Recorded by the GPS (v3.381.0): its own wording says so.
        $via === ARRIVAL_AUTO_VIA ? 'route.notify_arrival_auto_message' : 'route.notify_arrival_message',
        ['team' => $teamLbl, 'label' => $label, 'mission' => $mission['title']]
    );
    return true;
}

/**
 * Notify a team's approved participants that a sector was (re)assigned to
 * them. Team-scoped only, not mission-wide — mirrors mission-dispatch.php's
 * own create-notification fix (a team-targeted alert must not fire for every
 * other team on the mission).
 *
 * Lived in mission-sector.php until v3.454.0. It is here now because
 * createMissionSector() calls it, and a scenario's play (mission-scenario.php)
 * reaches that function without ever loading the sector endpoint.
 */
function notifySectorAssigned(int $missionId, string $missionTitle, int $teamId, int $sectorId, string $label, int $excludeUserId): void {
    $recipientIds = actionRoomNotifyRecipientIds($missionId, $teamId, $excludeUserId);
    if (empty($recipientIds)) {
        return;
    }

    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $langByUserId = getUserLanguages($recipientIds);
    $how = dbFetchOne("SELECT tactic, spacing_m FROM mission_search_sectors WHERE id = ?", [$sectorId]);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        $message = t('sector.assigned_notify_message', ['label' => $label], $lang);
        $instruction = sectorTacticInstruction($how['tactic'] ?? null, $how['spacing_m'] ?? null, $lang);
        if ($instruction !== null) {
            $message .= ' ' . $instruction;
        }
        sendNotification($recipientId, t('sector.assigned_notify_title', ['mission' => $missionTitle], $lang), $message, 'info', 'mission_sector_assigned', [
            'url' => $warRoomUrl,
            'tag' => 'sector-assigned-mission-' . $missionId,
            'bannerMission' => $missionId,
            // Lets the Action Room open this as the order popup and frame the
            // sector on the map (see war-room.php's banners).
            'sectorId' => $sectorId,
        ]);
    }
}

/**
 * Everything createMissionSector() checks about a sector, and nothing it does: the label is not empty, the search
 * area is one of this mission's, the team (if any) is one of this mission's, the polygon has at least three valid
 * points. Split out of createMissionSector() in v3.454.0 - as prepareMissionDispatch() was split out of
 * createMissionDispatch() - so that a scenario can check a sector when it is STAGED with the very rules that will
 * check it when it is SENT. Pure: it reads, it writes nothing and tells no one. The checks run in the order the
 * endpoint always ran them, so a form with two mistakes gets the same message it always got.
 *
 * $input is what the form posts, as post() returns it (a string, or ''/null when absent): label, area_id, team_id
 * ('' = no team), geo (JSON text of [[lat, lng], ...]). Returns ['ok' => false, 'error' => <text to show>], or
 * ['ok' => true, 'label' => string, 'area_id' => int, 'area_label' => string, 'team_id' => int|null, 'team_label' =>
 * string|null, 'geo' => [[lat, lng], ...]].
 *
 * $stagedArea (v3.459.0) is only for a scenario that is writing a sector down for a search area it has not made yet:
 * ['label' => the staged area's name] stands in for the search area row (and area_id comes back 0). Everything else is
 * checked as always.
 */
function prepareMissionSector(array $mission, array $input, ?array $stagedArea = null): array {
    $missionId = (int) $mission['id'];
    $label = trim((string) ($input['label'] ?? ''));
    if ($label === '') {
        return ['ok' => false, 'error' => t('sector.invalid_label')];
    }
    $label = mb_substr($label, 0, 255);

    $areaId = (int) ($input['area_id'] ?? 0);
    // A sector a scenario writes down for a search area that the scenario has not made yet (v3.459.0): there is no row to
    // look for, so the area is the staged one ($stagedArea = ['label' => its name]) and its id is 0 until play makes it.
    // Nothing that makes a sector passes this.
    $area = $stagedArea !== null
        ? ['id' => 0, 'label' => (string) ($stagedArea['label'] ?? '')]
        : dbFetchOne("SELECT id, label FROM mission_search_areas WHERE id = ? AND mission_id = ?", [$areaId, $missionId]);
    if (!$area) {
        return ['ok' => false, 'error' => t('sector.area_not_found')];
    }

    $teamIdRaw = $input['team_id'] ?? null;
    $teamId = ($teamIdRaw !== '' && $teamIdRaw !== null) ? (int) $teamIdRaw : null;
    $team = null;
    if ($teamId) {
        $team = dbFetchOne("SELECT id, codename, team_number FROM mission_teams WHERE id = ? AND mission_id = ?", [$teamId, $missionId]);
        if (!$team) {
            return ['ok' => false, 'error' => t('common.team_not_found')];
        }
    }

    $rawGeo = json_decode((string) ($input['geo'] ?? ''), true);
    if (!is_array($rawGeo) || count($rawGeo) < 3) {
        return ['ok' => false, 'error' => t('dispatch.polygon_needs_3_points')];
    }
    // The range mission-sector.php's `create_area` and prepareMissionDispatch() enforce for a drawn shape.
    $isValidLatLng = fn($lat, $lng) => is_numeric($lat) && is_numeric($lng)
        && (float) $lat >= -90 && (float) $lat <= 90 && (float) $lng >= -180 && (float) $lng <= 180
        && !((float) $lat === 0.0 && (float) $lng === 0.0);
    foreach ($rawGeo as $pt) {
        if (!is_array($pt) || !isset($pt[0], $pt[1]) || !$isValidLatLng($pt[0], $pt[1])) {
            return ['ok' => false, 'error' => t('dispatch.invalid_point')];
        }
    }
    $geo = array_map(fn($pt) => [(float) $pt[0], (float) $pt[1]], $rawGeo);

    return [
        'ok'         => true,
        'label'      => $label,
        'area_id'    => (int) $area['id'],
        'area_label' => (string) $area['label'],
        'team_id'    => $teamId,
        'team_label' => $team ? teamLabel($team['codename'], $team['team_number']) : null,
        'geo'        => $geo,
    ];
}

/**
 * Command draws one sector in a search area, with or without a team. This is the body of mission-sector.php's
 * `create` (v3.454.0), moved here unchanged so that anything else that has to make the very same sector - a step
 * of a scenario, next - goes through the same checks, writes the same rows and audit entry and tells the same
 * people as a hand-drawn one. Command only: the caller has checked that.
 *
 * With a team the sector is born «assigned» (status stamped, a row in the status log, the team told); without one
 * it is born «not_started» and nobody is told - an admin laying out several sectors before assigning any team must
 * not fire a push per sector.
 *
 * $input is the form's: see prepareMissionSector(). Returns ['ok' => true, 'id' => <sector id>] or ['ok' => false,
 * 'error' => <text to show>].
 */
function createMissionSector(array $mission, int $userId, array $input): array {
    $prepared = prepareMissionSector($mission, $input);
    if (!$prepared['ok']) {
        return $prepared;
    }
    $missionId = (int) $mission['id'];
    $areaId = $prepared['area_id'];
    $teamId = $prepared['team_id'];
    $label = $prepared['label'];
    $geo = $prepared['geo'];

    $status = $teamId ? 'assigned' : 'not_started';
    $sectorId = dbInsert(
        "INSERT INTO mission_search_sectors (mission_id, area_id, team_id, label, geo, status, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
        [$missionId, $areaId, $teamId, $label, json_encode($geo), $status, $userId]
    );
    if ($teamId) {
        dbExecute("UPDATE mission_search_sectors SET status_updated_at = NOW(), status_updated_by = ? WHERE id = ?", [$userId, $sectorId]);
        dbInsert(
            "INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, team_id, user_id, created_at) VALUES (?, 'not_started', 'assigned', ?, ?, NOW())",
            [$sectorId, $teamId, $userId]
        );
    }
    logAudit('create_mission_sector', 'mission_search_sectors', $sectorId, null, ['mission_id' => $missionId, 'team_id' => $teamId]);

    // No notification if created unassigned — an admin laying out several
    // sectors before assigning any teams must not fire a push per sector.
    if ($teamId) {
        notifySectorAssigned($missionId, $mission['title'], $teamId, (int) $sectorId, $label, $userId);
    }

    return ['ok' => true, 'id' => (int) $sectorId];
}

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
        $areaId = insertMissionSearchArea($missionId, $label, $geo, null, $userId, true);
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

/** The one place a search area row is written; $solo = the hidden area of a hand-drawn sector. */
function insertMissionSearchArea(int $missionId, string $label, array $geo, ?int $ringIndex, int $userId, bool $solo = false): int {
    return (int) dbInsert(
        "INSERT INTO mission_search_areas (mission_id, label, geo, ring_index, is_solo, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
        [$missionId, $label, json_encode($geo), $ringIndex, (int) $solo, $userId]
    );
}

/**
 * Everything createMissionSearchArea() checks about a search area, and nothing it does (v3.459.0): the checks of
 * mission-sector.php's `create_area`, moved here unchanged so that the window's save and a scenario's staged area are held
 * to the same rules. Pure: it reads nothing and writes nothing. The checks run in the order the endpoint always ran
 * them, so a form with two mistakes gets the same message it always got.
 *
 * $input is what the form posts, as post() returns it: label, geo (JSON text of [[lat, lng], ...], at least three points),
 * ring_index ('' = a hand-drawn area; 0-3 matches LPB_RING_TABLE's own [25,50,75,95] index and is set only by the ring
 * shortcuts of the page, which back the "reset ring assignments" bulk-clear). Returns ['ok' => false, 'error' => text],
 * or ['ok' => true, 'label' => text (trimmed, at most 255), 'geo' => [[float, float], ...], 'ring_index' => int|null].
 */
function prepareMissionSearchArea(array $input): array {
    $label = trim((string) ($input['label'] ?? ''));
    if ($label === '') {
        return ['ok' => false, 'error' => t('sector.invalid_label')];
    }
    $label = mb_substr($label, 0, 255);

    $rawGeo = json_decode((string) ($input['geo'] ?? ''), true);
    if (!is_array($rawGeo) || count($rawGeo) < 3) {
        return ['ok' => false, 'error' => t('dispatch.polygon_needs_3_points')];
    }
    $isValidLatLng = fn($lat, $lng) => is_numeric($lat) && is_numeric($lng)
        && (float) $lat >= -90 && (float) $lat <= 90 && (float) $lng >= -180 && (float) $lng <= 180
        && !((float) $lat === 0.0 && (float) $lng === 0.0);
    foreach ($rawGeo as $pt) {
        if (!is_array($pt) || !isset($pt[0], $pt[1]) || !$isValidLatLng($pt[0], $pt[1])) {
            return ['ok' => false, 'error' => t('dispatch.invalid_point')];
        }
    }
    $geo = array_map(fn($pt) => [(float) $pt[0], (float) $pt[1]], $rawGeo);

    // 0-3, matching LPB_RING_TABLE's own [25,50,75,95] index — set on rows
    // the former ring shortcuts created, null for a hand-drawn area. Backs the
    // "reset ring assignments" bulk-clear (see clear_ring_generated).
    $ringIndexRaw = $input['ring_index'] ?? null;
    $ringIndex = ($ringIndexRaw !== '' && $ringIndexRaw !== null) ? (int) $ringIndexRaw : null;
    if ($ringIndex !== null && ($ringIndex < 0 || $ringIndex > 3)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    return ['ok' => true, 'label' => $label, 'geo' => $geo, 'ring_index' => $ringIndex];
}

/**
 * Command draws a search area: the outer polygon that is later divided into sectors. This is the body of
 * mission-sector.php's `create_area` (v3.459.0), moved here unchanged so that anything else that has to make the very same
 * area - a step of a scenario - goes through the same checks and writes the same row and audit entry as a hand-drawn
 * one. Command only: the caller has checked that. The endpoint adds the lists it answers with; this does not.
 *
 * $input is the form's: see prepareMissionSearchArea(). Returns ['ok' => true, 'id' => <area id>] or ['ok' => false,
 * 'error' => <text to show>].
 */
function createMissionSearchArea(array $mission, int $userId, array $input): array {
    $prepared = prepareMissionSearchArea($input);
    if (!$prepared['ok']) {
        return $prepared;
    }
    $missionId = (int) $mission['id'];
    $ringIndex = $prepared['ring_index'];

    $areaId = insertMissionSearchArea($missionId, $prepared['label'], $prepared['geo'], $ringIndex, $userId);
    logAudit('create_mission_search_area', 'mission_search_areas', $areaId, null, ['mission_id' => $missionId, 'ring_index' => $ringIndex]);

    return ['ok' => true, 'id' => (int) $areaId];
}

/**
 * Everything createMissionSectorBuilding() checks about a building of a search sector, and nothing it does (v3.460.0): the
 * checks of mission-sector.php's `create_building`, moved here unchanged so that the window's save and a scenario's staged
 * building are held to the same rules. Pure: it reads, writes nothing and tells no one. The checks run in the order the
 * endpoint always ran them (the sector, the name, the point, the floors, and last whether the point stands in the sector), so
 * a form with two mistakes gets the same message it always got.
 *
 * $input is what the form posts, as post() returns it: sector_id, label, lat, lng, floor_count (floors ABOVE ground: 0 is a
 * single-storey building, at most 50). Returns ['ok' => false, 'error' => <text to show>], or ['ok' => true, 'sector_id' =>
 * int, 'sector_label' => string, 'label' => string (trimmed, at most 255), 'lat' => float, 'lng' => float, 'floor_count' =>
 * int].
 *
 * $stagedSector is only for a scenario that is writing a building down for a sector it has not made yet: ['label' => the staged
 * sector's name, 'geo' => its polygon as [[lat, lng], ...]] stands in for the sector row (and sector_id comes back 0). The
 * building still has to stand in that polygon. Nothing that makes a building passes it.
 */
function prepareMissionSectorBuilding(array $mission, array $input, ?array $stagedSector = null): array {
    $missionId = (int) $mission['id'];
    $sectorId = (int) ($input['sector_id'] ?? 0);
    // geo and label come along because the containment check below needs the polygon, and the refusal has to be able to
    // name the sector it refused.
    if ($stagedSector !== null) {
        $sector = ['id' => 0, 'label' => (string) ($stagedSector['label'] ?? '')];
        $sectorGeo = $stagedSector['geo'] ?? null;
    } else {
        $sector = dbFetchOne("SELECT id, label, geo FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$sectorId, $missionId]);
        if (!$sector) {
            return ['ok' => false, 'error' => t('common.not_found')];
        }
        $sectorGeo = json_decode((string) ($sector['geo'] ?? ''), true);
    }

    $label = trim((string) ($input['label'] ?? ''));
    if ($label === '') {
        return ['ok' => false, 'error' => t('sector.invalid_label')];
    }
    $label = mb_substr($label, 0, 255);

    $lat = $input['lat'] ?? null;
    $lng = $input['lng'] ?? null;
    $isValidLatLng = fn($lat, $lng) => is_numeric($lat) && is_numeric($lng)
        && (float) $lat >= -90 && (float) $lat <= 90 && (float) $lng >= -180 && (float) $lng <= 180
        && !((float) $lat === 0.0 && (float) $lng === 0.0);
    if (!$isValidLatLng($lat, $lng)) {
        return ['ok' => false, 'error' => t('dispatch.invalid_point')];
    }

    // Floors ABOVE ground. 0 is valid and means a single-storey building — the ground floor itself is created
    // unconditionally by createMissionSectorBuilding(), because every building has one and it is the one storey a search
    // team must clear.
    $floorCount = (int) ($input['floor_count'] ?? 0);
    if ($floorCount < 0 || $floorCount > 50) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    // DOES IT ACTUALLY STAND IN THIS SECTOR? The sector_id arrived in the POST and was taken on trust, so a building could
    // be filed under one sector while standing in another — or nowhere near any of them. Nothing noticed, and the cost is a
    // team clearing their sector without ever walking past a building on their list, or walking to one that belongs to the
    // crew on the far side of the ridge.
    //
    // A tolerance rather than a hard edge: a building on the boundary, or dropped from a GPS fix taken beside it, is
    // legitimately a few metres out and refusing that would block somebody recording a real building during an operation.
    // Past the tolerance it is not a rounding matter.
    if (is_array($sectorGeo) && count($sectorGeo) >= 3) {
        $outBy = pointToPolygonDistanceMeters((float) $lat, (float) $lng, $sectorGeo);
        if ($outBy > SECTOR_BUILDING_TOLERANCE_METRES) {
            return ['ok' => false, 'error' => t('sector.building_outside', [
                'sector' => $sector['label'],
                'metres' => (int) round($outBy),
            ])];
        }
    }

    return [
        'ok'           => true,
        'sector_id'    => (int) $sector['id'],
        'sector_label' => (string) $sector['label'],
        'label'        => $label,
        'lat'          => (float) $lat,
        'lng'          => (float) $lng,
        'floor_count'  => $floorCount,
    ];
}

/**
 * Command records a building in a search sector, with a row for each of its floors. This is the body of mission-sector.php's
 * `create_building` (v3.460.0), moved here unchanged so that anything else that has to make the very same building - a step of
 * a scenario - goes through the same checks and writes the same rows and audit entry as a hand-recorded one. Command only: the
 * caller has checked that. The endpoint adds the lists it answers with; this does not.
 *
 * The ground floor (floor_number 0) is always made, then one row per floor above it, all required (the administrator narrows
 * that later with `update_building_floors`, which refuses to drop the ground floor). The building and its floors go in one
 * transaction of their own unless the caller already has one (the tests run inside one; the endpoint never does), so a failure
 * half-way leaves no building without floors behind and a retry cannot make a second one.
 *
 * $input is the form's: see prepareMissionSectorBuilding(). Returns ['ok' => true, 'id' => <building id>] or ['ok' => false,
 * 'error' => <text to show>].
 */
function createMissionSectorBuilding(array $mission, int $userId, array $input): array {
    $prepared = prepareMissionSectorBuilding($mission, $input);
    if (!$prepared['ok']) {
        return $prepared;
    }
    $missionId = (int) $mission['id'];
    $sectorId = $prepared['sector_id'];
    $floorCount = $prepared['floor_count'];

    $pdo = db();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $buildingId = dbInsert(
            "INSERT INTO mission_sector_buildings (sector_id, label, lat, lng, floor_count, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
            [$sectorId, $prepared['label'], $prepared['lat'], $prepared['lng'], $floorCount, $userId]
        );
        // Floor 0 is the ground floor and is always created. All floors default required=1 — admin narrows via
        // update_building_floors, which refuses to drop the ground floor.
        for ($i = 0; $i <= $floorCount; $i++) {
            dbInsert("INSERT INTO mission_sector_building_floors (building_id, floor_number, is_required) VALUES (?, ?, 1)", [$buildingId, $i]);
        }
        if ($ownTransaction) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => t('common.failed')];
    }
    logAudit('create_sector_building', 'mission_sector_buildings', $buildingId, null, [
        'mission_id' => $missionId, 'sector_id' => $sectorId, 'floor_count' => $floorCount,
    ]);

    return ['ok' => true, 'id' => (int) $buildingId];
}

/**
 * «Ελήφθη» on a search sector. Command staff may confirm any sector (standing
 * in for a team); anyone else only their own team's, and only as an approved
 * participant. Returns null on success, else the error to show.
 */
function receiveMissionSector(array $mission, int $sectorId, int $userId, string $userName, bool $canManage, bool $isApprovedParticipant, ?string $via = null): ?string {
    $missionId = (int) $mission['id'];
    $sector = dbFetchOne("SELECT id, team_id, acknowledged_at, label FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$sectorId, $missionId]);
    if (!$sector) {
        return t('common.not_found');
    }

    if (!$canManage) {
        if (!$isApprovedParticipant) {
            return t('sector.no_manage_permission');
        }
        $myTeamId = getUserTeamIdForMission($missionId, $userId);
        if (!$sector['team_id'] || (int) $sector['team_id'] !== $myTeamId) {
            return t('sector.not_your_team');
        }
    }

    // Idempotent, same shape as receiveMissionOrder() — a retry (flaky
    // connection, double-tap) must not overwrite who/when first acknowledged.
    if ($sector['acknowledged_at']) {
        return null;
    }
    dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ?", [$userId, $sectorId]);
    logAudit('acknowledge_mission_sector', 'mission_search_sectors', $sectorId, null, ['mission_id' => $missionId] + receiptAuditExtra($userId, $via));

    // Sector "Ελήφθη" is the exact counterpart of a Route Order's own
    // acknowledge (receiveMissionOrder()), and follows it here too: the
    // notification stays, the scrolling banner is gone, and the signal now
    // lands on the sector's acknowledgement card instead. Inside the
    // idempotency guard, so a double-tap or retry can't re-alert.
    // Admin-acknowledged (a manager standing in for a team) is included
    // deliberately: the notify helper already excludes the actor, so the
    // rest of the command staff still learns it happened.
    notifyCommandStaffQuiet(
        $missionId, $mission['title'], $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId,
        'mission_sector_acknowledged', 'sector.acknowledged_notify_title', [],
        'sector.acknowledged_notify_message',
        ['name' => $userName, 'label' => $sector['label'], 'mission' => $mission['title']]
    );
    return null;
}

/**
 * A team's own next step on its sector (Μετάβαση / Έρευνα / Ολοκληρώθηκε),
 * shared by mission-sector.php's 'status' action for a non-manager and, since
 * v3.519.0, mesh-ingest.php's 'sector_step' (the same press heard by radio from
 * a phone with no data). Returns null on success, else the error to show.
 *
 * $from: the status the phone believed the sector was in when the step was
 * pressed; only sent by a press made offline (the phone's own queue, or the
 * radio). Such a press can arrive twice - by radio first and then again from
 * the queue once the data is back - so with $from set:
 *   - a fresh assignment not yet received counts as received by the press;
 *   - the same step already recorded for this team (a log row $from -> $target)
 *     is a quiet success, not «already changed».
 */
function selfAdvanceMissionSector(array $mission, int $sectorId, int $userId, string $userName, string $targetStatus, ?string $note = null, ?string $from = null, ?string $via = null): ?string {
    $missionId = (int) $mission['id'];
    $sector = dbFetchOne("SELECT id, team_id, status, acknowledged_at, label FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$sectorId, $missionId]);
    if (!$sector) {
        return t('common.not_found');
    }
    // Opposite polarity from mission-dispatch.php's self-report guard —
    // there, team_id NULL means "everyone eligible" (all-teams broadcast);
    // here NULL means "nobody's assigned yet," so it must be REJECTED.
    $myTeamId = getUserTeamIdForMission($missionId, $userId);
    if (!$sector['team_id'] || (int) $sector['team_id'] !== $myTeamId) {
        return t('sector.not_your_team');
    }

    if ($from !== null && $sector['status'] !== $from) {
        $done = (bool) dbFetchValue(
            "SELECT COUNT(*) FROM mission_sector_status_log
              WHERE sector_id = ? AND team_id = ? AND from_status = ? AND to_status = ? AND created_at >= NOW() - INTERVAL 12 HOUR",
            [$sectorId, (int) $sector['team_id'], $from, $targetStatus]
        );
        return $done ? null : t('sector.already_changed');
    }

    if ($sector['status'] === 'assigned' && !$sector['acknowledged_at']) {
        if ($from === null) {
            // Must explicitly acknowledge a fresh assignment first — mirrors
            // can_acknowledge/can_self_report's own gating in
            // loadMissionSectorsForUser(); the UI hiding the button is not a guarantee.
            return t('sector.must_acknowledge_first');
        }
        $error = receiveMissionSector($mission, $sectorId, $userId, $userName, false, true, $via);
        if ($error !== null) {
            return $error;
        }
    }
    if ($targetStatus !== sectorSelfReportNextStatus($sector['status'])) {
        return t('sector.invalid_transition');
    }

    // Optimistic concurrency: the WHERE also pins the status being changed
    // FROM, so two people advancing the same sector at once can't both succeed.
    $updated = dbExecute(
        "UPDATE mission_search_sectors SET status = ?, status_updated_at = NOW(), status_updated_by = ? WHERE id = ? AND status = ?",
        [$targetStatus, $userId, $sectorId, $sector['status']]
    );
    if ($updated === 0) {
        return t('sector.already_changed');
    }

    dbInsert(
        "INSERT INTO mission_sector_status_log (sector_id, from_status, to_status, team_id, user_id, note, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
        [$sectorId, $sector['status'], $targetStatus, $sector['team_id'], $userId, $note]
    );
    logAudit('update_mission_sector_status', 'mission_search_sectors', $sectorId, null, [
        'mission_id' => $missionId, 'from' => $sector['status'], 'to' => $targetStatus,
    ] + ($via !== null ? receiptAuditExtra($userId, $via) : []));

    // «Δεν μπορώ» on this sector: the team moving it on itself means they could after all.
    resolveOrderDeclineOnProgress('sector', $sectorId, 't' . (int) $sector['team_id'], $userId);

    notifySectorStatusChanged(
        $missionId, $mission['title'], $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null,
        $sector, $targetStatus, $userId, false, $userName, $via
    );

    // A team that has finished its sector may be the one a waiting phase of the scenario was waiting for (v3.461.0).
    if ($targetStatus === 'completed' && function_exists('scenarioAfterOrderFinished')) {
        scenarioAfterOrderFinished($missionId);
    }
    return null;
}

// ── «Δεν μπορώ» — an order handed back to command (v3.334.0) ─────────────────
// Until this, an order's steps only went forward. A volunteer facing a flooded
// road, a locked building or a teammate who cannot walk any more had no way to
// say so except a chat message, and meanwhile the order kept pulsing on their
// screen and counting as unanswered at the command post.
//
// Settled with the user (2026-09-26):
//   · Every order that asks for action: task, photo/video/location/live
//     requests, dispatch point/area, route, sector. Not the information-only
//     ones (announcement, message, battery, return to base), where «Ελήφθη» is
//     the whole order.
//   · It goes back to command. It leaves the volunteer's to-do, command gets a
//     loud alert, and the order's acknowledgement card marks it ✗ with the
//     reason. The volunteer can take it back with «Τελικά μπορώ». Command
//     re-sends, reassigns or cancels with the tools it already has.
//   · A team order is the team's. The first member to press answers for the
//     team, the same rule as Ξεκινάω/Έφτασα (recordDispatchProgress()).
//
// A decline also ends by itself when the team moves the order on regardless —
// they found a way — (resolveOrderDeclineOnProgress()), and when command hands
// the sector to another team or sends it back for a recheck, which is a new
// order that asks afresh (resolveOrderDeclinesReassigned()).
//
// The command-side notification codes are deliberately not registered in
// notification_settings: an unregistered code cannot be switched off, and a
// team saying it cannot do what it was sent to do is not something a
// coordinator gets to mute.

const ORDER_DECLINE_REASONS = ['unsafe', 'no_access', 'busy', 'injury', 'other'];
const ORDER_DECLINE_ORDER_TYPES = ['task', 'photo', 'video', 'location', 'live'];
const ORDER_DECLINE_NOTE_MAX = 500;

/**
 * What a «Δεν μπορώ» by $userId on ($kind, $id) is about, and whether they may
 * press it — the same checks the order's own buttons make. Returns an array
 * (scope_key, team_id, what_key, detail, teammates, receipt) or the error to
 * show.
 *
 * scope_key says whose answer it is: 'u<user>' for a per-person order, the
 * dispatch's own progress scope (dispatchProgressScopeKey()) for a dispatch,
 * 't<team>' for a sector — so a sector handed to another team is not declined
 * for them — and 'all' for a route, which is one group of people.
 */
function orderDeclineTarget(int $missionId, string $kind, int $id, int $userId, bool $isApprovedParticipant): array|string {
    if ($kind === 'order') {
        $row = dbFetchOne(
            "SELECT o.order_type, o.task_text, r.team_id, r.fulfilled_at
             FROM mission_order_recipients r
             JOIN mission_orders o ON o.id = r.order_id
             WHERE r.order_id = ? AND r.user_id = ? AND o.mission_id = ?",
            [$id, $userId, $missionId]
        );
        if (!$row) {
            return t('order.no_request_for_you');
        }
        if (!in_array($row['order_type'], ORDER_DECLINE_ORDER_TYPES, true)) {
            return t('decline.not_supported');
        }
        if ($row['fulfilled_at']) {
            return t('decline.already_done');
        }
        return [
            'scope_key' => 'u' . $userId,
            'team_id'   => $row['team_id'] ? (int) $row['team_id'] : null,
            'what_key'  => 'order.' . $row['order_type'] . '.card_title',
            'detail'    => $row['order_type'] === 'task' ? trim((string) $row['task_text']) : '',
            'teammates' => [],
        ];
    }

    if ($kind === 'dispatch') {
        $dispatch = dbFetchOne("SELECT id, team_id, type, label FROM mission_dispatch_points WHERE id = ? AND mission_id = ?", [$id, $missionId]);
        if (!$dispatch) {
            return t('common.not_found');
        }
        if (!$isApprovedParticipant) {
            return t('common.no_access_action_room');
        }
        $myTeamId = getUserTeamIdForMission($missionId, $userId);
        if ($dispatch['team_id'] && (int) $dispatch['team_id'] !== $myTeamId) {
            return t('dispatch.not_your_team');
        }
        $scopeKey = dispatchProgressScopeKey($myTeamId, $userId);
        if (dbFetchValue("SELECT completed_at FROM mission_dispatch_progress WHERE dispatch_id = ? AND scope_key = ?", [$id, $scopeKey])) {
            return t('decline.already_done');
        }
        return [
            'scope_key' => $scopeKey,
            'team_id'   => $myTeamId,
            'what_key'  => $dispatch['type'] === 'point' ? 'order.dispatch_point.card_title' : 'order.dispatch_area.card_title',
            'detail'    => trim((string) $dispatch['label']),
            'teammates' => $myTeamId ? actionRoomNotifyRecipientIds($missionId, $myTeamId, $userId) : [],
        ];
    }

    if ($kind === 'route') {
        $route = dbFetchOne(
            "SELECT r.id, r.team_id, r.order_id, r.title, r.completed_at, r.cancelled_at,
                    EXISTS (SELECT 1 FROM mission_route_members rm WHERE rm.route_id = r.id AND rm.user_id = ?) AS is_member
             FROM mission_routes r WHERE r.id = ? AND r.mission_id = ?",
            [$userId, $id, $missionId]
        );
        if (!$route) {
            return t('common.not_found');
        }
        if (!$isApprovedParticipant || !$route['is_member']) {
            return t('dispatch.not_your_team');
        }
        if ($route['completed_at'] || $route['cancelled_at']) {
            return t('route.already_closed');
        }
        $memberIds = array_map('intval', array_column(dbFetchAll("SELECT user_id FROM mission_route_members WHERE route_id = ?", [$id]), 'user_id'));
        return [
            'scope_key' => 'all',
            'team_id'   => $route['team_id'] ? (int) $route['team_id'] : null,
            'what_key'  => 'order.route.card_title',
            'detail'    => trim((string) $route['title']),
            'teammates' => array_values(array_diff($memberIds, [$userId])),
            'order_id'  => $route['order_id'] ? (int) $route['order_id'] : null,
        ];
    }

    if ($kind === 'sector') {
        $sector = dbFetchOne("SELECT id, team_id, label, status FROM mission_search_sectors WHERE id = ? AND mission_id = ?", [$id, $missionId]);
        if (!$sector) {
            return t('common.not_found');
        }
        if (!$isApprovedParticipant) {
            return t('sector.no_manage_permission');
        }
        $myTeamId = getUserTeamIdForMission($missionId, $userId);
        if (!$sector['team_id'] || (int) $sector['team_id'] !== $myTeamId) {
            return t('sector.not_your_team');
        }
        if ($sector['status'] === 'completed') {
            return t('decline.already_done');
        }
        return [
            'scope_key' => 't' . $myTeamId,
            'team_id'   => $myTeamId,
            'what_key'  => 'order.sector.card_title',
            'detail'    => trim((string) $sector['label']),
            'teammates' => actionRoomNotifyRecipientIds($missionId, $myTeamId, $userId),
        ];
    }

    return t('common.unknown_action');
}

/**
 * «Δεν μπορώ» on an order, with a reason. Shared by mission-decline.php (the
 * page); returns null on success — including when a teammate had already
 * answered for the team, which is not an error to the second person — else
 * the error to show.
 */
function declineMissionOrder(array $mission, string $kind, int $id, int $userId, string $userName, string $reason, ?string $note, bool $isApprovedParticipant): ?string {
    if (!in_array($reason, ORDER_DECLINE_REASONS, true)) {
        return t('decline.pick_reason');
    }
    $note = trim((string) $note);
    $note = $note !== '' ? mb_substr($note, 0, ORDER_DECLINE_NOTE_MAX) : null;
    if ($reason === 'other' && $note === null) {
        return t('decline.other_needs_note');
    }

    $missionId = (int) $mission['id'];
    $target = orderDeclineTarget($missionId, $kind, $id, $userId, $isApprovedParticipant);
    if (is_string($target)) {
        return $target;
    }

    // First press answers for the team: the unique key allows one standing
    // decline per scope, so of two members pressing together exactly one row
    // is written, and only that press tells anybody.
    $inserted = dbExecute(
        "INSERT IGNORE INTO mission_order_declines
            (mission_id, target_kind, target_id, scope_key, team_id, reason, note, declined_by, declined_at, active)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), 1)",
        [$missionId, $kind, $id, $target['scope_key'], $target['team_id'], $reason, $note, $userId]
    );
    forgetActiveOrderDeclines();
    if ($inserted <= 0) {
        return null;
    }
    logAudit('decline_mission_order', 'mission_order_declines', (int) db()->lastInsertId(), null, [
        'mission_id' => $missionId, 'kind' => $kind, 'id' => $id, 'scope' => $target['scope_key'], 'reason' => $reason,
    ]);

    notifyOrderDecline($mission, $target, $userId, $userName, $reason, $note, false);
    return null;
}

/**
 * «Τελικά μπορώ»: the decline is taken back, by the person who made it or —
 * for a team order — anyone on the team. It also counts as «Ελήφθη»: whoever
 * says they will do it has received it. Returns null on success, else the
 * error to show.
 */
function withdrawOrderDecline(array $mission, string $kind, int $id, int $userId, string $userName, bool $isApprovedParticipant): ?string {
    $missionId = (int) $mission['id'];
    $target = orderDeclineTarget($missionId, $kind, $id, $userId, $isApprovedParticipant);
    if (is_string($target)) {
        return $target;
    }

    $changed = dbExecute(
        "UPDATE mission_order_declines SET active = NULL, resolved_at = NOW(), resolved_by = ?, resolution = 'withdrawn'
         WHERE target_kind = ? AND target_id = ? AND scope_key = ? AND active = 1",
        [$userId, $kind, $id, $target['scope_key']]
    );
    forgetActiveOrderDeclines();
    if ($changed <= 0) {
        return null;
    }
    logAudit('withdraw_mission_order_decline', 'mission_order_declines', null, null, [
        'mission_id' => $missionId, 'kind' => $kind, 'id' => $id, 'scope' => $target['scope_key'],
    ]);

    // The receipt, quietly: the loud «Τελικά μπορώ» below already tells
    // command staff, and a second "received" line would only be noise.
    if ($kind === 'order') {
        dbExecute("UPDATE mission_order_recipients SET acknowledged_at = COALESCE(acknowledged_at, NOW()) WHERE order_id = ? AND user_id = ?", [$id, $userId]);
    } elseif ($kind === 'route' && !empty($target['order_id'])) {
        dbExecute("UPDATE mission_order_recipients SET acknowledged_at = COALESCE(acknowledged_at, NOW()) WHERE order_id = ? AND user_id = ?", [$target['order_id'], $userId]);
    } elseif ($kind === 'dispatch') {
        dbExecute(
            "INSERT IGNORE INTO mission_dispatch_receipts (dispatch_id, team_id, user_id, created_at) VALUES (?, ?, ?, NOW())",
            [$id, $target['team_id'], $userId]
        );
    } elseif ($kind === 'sector') {
        dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ? AND acknowledged_at IS NULL", [$userId, $id]);
    }

    notifyOrderDecline($mission, $target, $userId, $userName, null, null, true);
    return null;
}

/**
 * Tells command staff (loud: banner, sound, the app's urgent channel) and, for
 * a team order, the rest of the team (quietly: bell and push, no banner — their
 * open page shows it as a toast). $withdrawn picks «Δεν μπορώ» or «Τελικά
 * μπορώ»; the two are equally loud at the command post, because a coordinator
 * who has just reassigned the job needs to hear that the first team is going
 * after all.
 */
function notifyOrderDecline(array $mission, array $target, int $actorId, string $actorName, ?string $reason, ?string $note, bool $withdrawn): void {
    $missionId = (int) $mission['id'];
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $teamLbl = null;
    if ($target['team_id']) {
        $teamRow = dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$target['team_id']]);
        $teamLbl = $teamRow ? teamLabel($teamRow['codename'], $teamRow['team_number']) : null;
    }
    $what = function (string $lang) use ($target): string {
        $label = t($target['what_key'], [], $lang);
        return $target['detail'] !== '' ? $label . ' «' . mb_substr($target['detail'], 0, 80) . '»' : $label;
    };
    $vars = function (string $lang) use ($target, $actorName, $teamLbl, $reason, $note, $what, $mission): array {
        return [
            'what'    => $what($lang),
            'who'     => $teamLbl !== null ? t('decline.who_team', ['team' => $teamLbl, 'name' => $actorName], $lang) : $actorName,
            'name'    => $actorName,
            'reason'  => $reason !== null ? t('decline.reason.' . $reason, [], $lang) : '',
            'note'    => $note !== null ? t('decline.note_part', ['note' => $note], $lang) : '',
            'mission' => $mission['title'],
        ];
    };
    $prefix = $withdrawn ? 'decline.withdrawn_' : 'decline.';

    $staffIds = getMissionCommandStaffIds($missionId, $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $actorId);
    $langs = getUserLanguages(array_merge($staffIds, $target['teammates']));
    foreach ($staffIds as $recipientId) {
        $lang = $langs[$recipientId] ?? DEFAULT_LANGUAGE;
        sendNotification(
            $recipientId,
            t($prefix . 'notify_title', $vars($lang), $lang),
            t($prefix . 'notify_message', $vars($lang), $lang),
            $withdrawn ? 'success' : 'warning',
            $withdrawn ? 'mission_order_decline_withdrawn' : 'mission_order_declined',
            ['url' => $warRoomUrl, 'tag' => 'order-decline-mission-' . $missionId, 'bannerMission' => $missionId]
        );
    }
    // A teammate's own «Οι Εντολές μου» changes under them: the order leaves
    // it, or comes back. Command staff on the team already heard above.
    foreach (array_diff($target['teammates'], $staffIds) as $recipientId) {
        $lang = $langs[$recipientId] ?? DEFAULT_LANGUAGE;
        sendNotification(
            (int) $recipientId,
            t($prefix . 'team_title', $vars($lang), $lang),
            t($prefix . 'team_message', $vars($lang), $lang),
            'info',
            'mission_order_declined_team',
            ['url' => $warRoomUrl, 'tag' => 'order-decline-team-mission-' . $missionId]
        );
    }
}

/**
 * The team moved the order on after all — set off, arrived, finished, advanced
 * the sector — so it evidently could. Ends the standing decline silently: the
 * step's own notification already told command staff what happened.
 */
function resolveOrderDeclineOnProgress(string $kind, int $id, string $scopeKey, int $userId): void {
    $changed = dbExecute(
        "UPDATE mission_order_declines SET active = NULL, resolved_at = NOW(), resolved_by = ?, resolution = 'progress'
         WHERE target_kind = ? AND target_id = ? AND scope_key = ? AND active = 1",
        [$userId, $kind, $id, $scopeKey]
    );
    if ($changed > 0) {
        forgetActiveOrderDeclines();
    }
}

/**
 * The per-person twin of the above, for the requests that fulfil themselves
 * (a photo uploaded, a location sent, a stream started, a task completed): any
 * standing decline of $userId's whose order is now fulfilled.
 */
function resolveFulfilledOrderDeclines(int $userId): void {
    $changed = dbExecute(
        "UPDATE mission_order_declines d
         JOIN mission_order_recipients r ON r.order_id = d.target_id AND r.user_id = ?
         SET d.active = NULL, d.resolved_at = NOW(), d.resolved_by = ?, d.resolution = 'progress'
         WHERE d.target_kind = 'order' AND d.scope_key = ? AND d.active = 1 AND r.fulfilled_at IS NOT NULL",
        [$userId, $userId, 'u' . $userId]
    );
    if ($changed > 0) {
        forgetActiveOrderDeclines();
    }
}

/**
 * Command gave the order to someone else, or sent it back as a new order (a
 * sector reassigned, or returned for «Επανέλεγχος»): every standing decline on
 * it is answered.
 */
function resolveOrderDeclinesReassigned(string $kind, int $id, int $byUserId): void {
    $changed = dbExecute(
        "UPDATE mission_order_declines SET active = NULL, resolved_at = NOW(), resolved_by = ?, resolution = 'reassigned'
         WHERE target_kind = ? AND target_id = ? AND active = 1",
        [$byUserId, $kind, $id]
    );
    if ($changed > 0) {
        forgetActiveOrderDeclines();
    }
}

/**
 * Every standing decline of a mission, keyed ['kind:id'][scope_key], in the
 * shape the page reads (orderDeclineView()). One query per request, shared by
 * every loader in the poll; the mutators above forget it.
 */
function loadActiveOrderDeclines(int $missionId, bool $forget = false): array {
    static $cache = [];
    if ($forget) {
        $cache = [];
        return [];
    }
    if (isset($cache[$missionId])) {
        return $cache[$missionId];
    }
    $rows = dbFetchAll(
        "SELECT d.target_kind, d.target_id, d.scope_key, d.team_id, d.reason, d.note, d.declined_by, d.declined_at,
                UNIX_TIMESTAMP(d.declined_at) AS declined_ts, u.name AS by_name, mt.codename, mt.team_number
         FROM mission_order_declines d
         LEFT JOIN users u ON u.id = d.declined_by
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         WHERE d.mission_id = ? AND d.active = 1
         ORDER BY d.declined_at, d.id",
        [$missionId]
    );
    $out = [];
    foreach ($rows as $row) {
        $out[$row['target_kind'] . ':' . (int) $row['target_id']][$row['scope_key']] = orderDeclineView($row);
    }
    return $cache[$missionId] = $out;
}

function forgetActiveOrderDeclines(): void {
    loadActiveOrderDeclines(0, true);
}

/** One standing decline as the page reads it. Reason is a code; the page translates it. */
function orderDeclineView(array $row): array {
    return [
        'reason' => $row['reason'],
        'note'   => $row['note'],
        'by'     => $row['by_name'],
        'by_id'  => $row['declined_by'] !== null ? (int) $row['declined_by'] : null,
        'at'     => date('H:i', strtotime($row['declined_at'])),
        'ts'     => (int) $row['declined_ts'],
        'team'   => $row['codename'] !== null ? teamLabel($row['codename'], $row['team_number']) : null,
    ];
}

/** The standing decline for one order and scope, or null. */
function activeOrderDecline(int $missionId, string $kind, int $id, string $scopeKey): ?array {
    return loadActiveOrderDeclines($missionId)[$kind . ':' . $id][$scopeKey] ?? null;
}

/**
 * Ping staleness threshold in seconds — 3x the configured auto-ping cadence
 * (war_room_auto_ping_seconds, default 180s), generous enough to not cry
 * wolf over one missed tick's jitter (the original rationale for 3x) while
 * still scaling down when an admin configures a faster cadence than the
 * default. Single source of truth for every "is this GPS ping still fresh"
 * check in the app — was previously 4 independent hardcoded `540` (9min)
 * literals across war-room.php and this file, each explicitly commented
 * "kept manually in sync, update this too if it ever changes." Real bug
 * found live: an admin lowered the cadence to 30s for tighter tracking, but
 * every staleness check kept using the stale 540s/9min default anyway — a
 * volunteer's presence dot and map pin could read "online"/fresh for up to
 * 9 minutes of real silence, the opposite of what configuring a faster
 * cadence was for.
 */
function warRoomPingStaleThresholdSeconds(): int {
    return 3 * (int) getSetting('war_room_auto_ping_seconds', '180');
}

/**
 * The longest silence between two fixes that still counts as one continuous
 * recording: past it the stretch is a GAP (v3.404.0). It is the staleness line
 * above with a one-minute floor - the app's own "this position has gone quiet"
 * - so a trail, the GPS quality page's «Κενά στην καταγραφή» and the live pin
 * agree on what a hole is. Nothing under a minute is a hole: a refused fix or
 * a late tick is routine.
 *
 * Used by mission-gps-quality.php for the list of gaps and sent by
 * mission-track.php to the trail map, which draws such a stretch dashed
 * instead of as a line somebody walked.
 */
function warRoomRecordingGapSeconds(): int {
    return max(60, warRoomPingStaleThresholdSeconds());
}

/**
 * How recently the Android app's native service must have delivered a fix for
 * it to count as THE source for this phone ("one phone, one stream"): two
 * cadences, so one late or refused fix does not hand the phone back to the
 * page, while a service that has really died is replaced within a minute or
 * two. Shared by recordVolunteerPing() and mission-gps-error.php so the two
 * can never disagree about which receiver is in charge.
 */
function warRoomNativeActiveWindowSeconds(): int {
    return 2 * (int) getSetting('war_room_auto_ping_seconds', '180');
}

/** True while the native service is delivering fixes for this volunteer. */
function volunteerHasRecentNativeFix(int $missionId, int $userId): bool {
    return (bool) dbFetchValue(
        "SELECT 1 FROM volunteer_pings vp
           JOIN shifts s ON s.id = vp.shift_id
          WHERE vp.user_id = ? AND s.mission_id = ? AND vp.via = 'native'
            AND vp.created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND)
          LIMIT 1",
        [$userId, $missionId, warRoomNativeActiveWindowSeconds()]
    );
}

/**
 * War Room fatigue flag: minutes each currently-on-duty volunteer has been
 * continuously in the field on this mission — a CHAIN of back-to-back
 * APPROVED shifts (gap <= $toleranceMinutes between one shift's end_time and
 * the next's start_time doesn't break the chain; a real gap does).
 *
 * "Currently on duty" gives a shift's end_time the SAME gap tolerance as any
 * other link in the chain — a shift that ended a few minutes ago with no
 * follow-on shift approved yet still counts as on-duty for up to
 * $toleranceMinutes past its end_time. Without this, the flag would vanish
 * the instant a shift's end_time passes if nobody has approved the next
 * shift yet, which is exactly the scenario this feature exists to catch
 * (nobody replaced them). Past that grace window with still no new shift,
 * the volunteer drops out of this array entirely.
 *
 * Returns [volunteerId => continuousMinutes] — ONLY for volunteers currently
 * on duty per the rule above. Doubles as the "who's currently deployed on
 * this mission" set for api-suggest-replacement.php's exclusion filter.
 */
function computeContinuousFieldMinutesByVolunteerId(int $missionId, int $toleranceMinutes = 30): array {
    $rows = dbFetchAll(
        "SELECT pr.volunteer_id, s.start_time, s.end_time
         FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE s.mission_id = ? AND pr.status = ?
         ORDER BY pr.volunteer_id, s.start_time",
        [$missionId, PARTICIPATION_APPROVED]
    );

    $shiftsByVolunteer = [];
    foreach ($rows as $row) {
        $shiftsByVolunteer[(int) $row['volunteer_id']][] = [
            'start' => strtotime($row['start_time']),
            'end'   => strtotime($row['end_time']),
        ];
    }

    $toleranceSeconds = $toleranceMinutes * 60;
    $now = time();
    $result = [];

    foreach ($shiftsByVolunteer as $volunteerId => $shifts) {
        // Already ORDER BY s.start_time from the query — cheap
        // belt-and-braces re-sort (each volunteer has at most a handful of
        // rows on one mission), not trusted-away in case grouping order
        // ever changes.
        usort($shifts, fn($a, $b) => $a['start'] <=> $b['start']);

        // Last shift that has already started. Shifts are sorted ascending,
        // so the last one found is the most recent start <= now.
        $chainEndIndex = null;
        foreach ($shifts as $i => $shift) {
            if ($shift['start'] <= $now) {
                $chainEndIndex = $i;
            } else {
                break;
            }
        }
        if ($chainEndIndex === null) {
            continue; // no shift has started yet
        }
        $chainEnd = $shifts[$chainEndIndex];
        if ($now - $chainEnd['end'] > $toleranceSeconds) {
            continue; // last-started shift ended too long ago — not on duty
        }

        // Walk backward, extending the chain while each earlier shift's
        // end_time is within tolerance of the next one's start_time.
        $chainStart = $chainEnd;
        for ($i = $chainEndIndex; $i > 0; $i--) {
            $current = $shifts[$i];
            $prev = $shifts[$i - 1];
            if ($current['start'] - $prev['end'] > $toleranceSeconds) {
                break; // real gap — chain stops here
            }
            $chainStart = $prev;
        }

        $result[$volunteerId] = (int) floor(($now - $chainStart['start']) / 60);
    }

    return $result;
}

/**
 * Core GPS-ping write path (ownership check + volunteer_pings insert +
 * command-staff notify + order auto-fulfillment) shared by ping-location.php
 * (session + CSRF auth, called from the live war-room.php tab) and
 * mobile-ping-location.php (bearer-token auth, called by the native Android
 * app's background-location plugin — which runs detached from any WebView
 * and so can never hold a live session or CSRF token). Keeping this in one
 * place means the two auth paths can't silently drift apart, the way this
 * codebase's separate report/live-tab event aggregators once did.
 * $user must be a full users row (id, name, language) — callers resolve it
 * their own way (session vs. token lookup) before calling this.
 *
 * $fixAgeMs is how old the fix already was when the device sent it, measured
 * ON the device (so a phone whose clock is wrong still reports a correct
 * age). Null = not reported, which is every client older than v3.320.0 —
 * those are stored exactly as before, stamped with the arrival time.
 * $isMock is Android's own "this came from a mock provider" flag; only the
 * native app can see it.
 * $gnss is parseGnssFields()'s answer (v3.337.0): satellites used, signal
 * strength, second frequency — stored for the GPS quality report, never used
 * to accept or refuse a fix.
 */
function recordVolunteerPing(array $user, int $shiftId, float $lat, float $lng, ?float $accuracy, ?int $batteryLevel, string $source, ?string $via = null, ?int $fixAgeMs = null, bool $isMock = false, ?float $speedMps = null, ?array $gnss = null): array {
    $userId = (int) $user['id'];
    $lang = $user['language'] ?? DEFAULT_LANGUAGE;

    if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0 && $lng == 0)) {
        return ['ok' => false, 'error' => t('ping.invalid_coordinates', [], $lang)];
    }

    // Verify user has an APPROVED participation for this shift
    $pr = dbFetchOne(
        "SELECT pr.id, s.mission_id, m.title AS mission_title, m.responsible_user_id FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON s.mission_id = m.id
         WHERE pr.shift_id = ? AND pr.volunteer_id = ? AND pr.status = ?
           AND m.status = ? AND m.show_in_ops = 1 AND m.deleted_at IS NULL",
        [$shiftId, $userId, PARTICIPATION_APPROVED, STATUS_OPEN]
    );

    if (!$pr) {
        return ['ok' => false, 'error' => t('ping.mission_not_open_or_not_approved', [], $lang)];
    }

    // Approved on the mission is not the same as taking part in the Action
    // Room. Somebody without the GPS tick is not being tracked, so their fix
    // is refused here rather than merely hidden: this is the one funnel every
    // source goes through (browser manual, browser auto, native background
    // service), and a position that is never stored cannot later leak through
    // a report, a trail or a map layer that forgets to filter. SOS is
    // deliberately NOT affected — volunteer-status.php captures its own fix,
    // so an emergency still arrives with coordinates from anyone at all.
    if (!isActionRoomParticipant((int) $pr['mission_id'], $userId)) {
        return ['ok' => false, 'error' => t('ping.not_action_room_participant', [], $lang)];
    }

    // How old the fix is, in whole seconds. The row is stamped with when the
    // fix was TAKEN, not when it arrived: the Android app queues fixes while
    // it has no signal and sends them all within seconds once it does, and
    // stamping those with the arrival time drew a position minutes old as
    // current and made the speed gate below see a walk as an impossible jump.
    // Negative (a device that measured badly) counts as fresh. Past half an
    // hour the fix is history rather than a position, and it is dropped
    // without flagging the phone — nothing is wrong with it NOW.
    $fixAgeSeconds = $fixAgeMs === null ? 0 : (int) round(max(0, $fixAgeMs) / 1000);

    // What every refusal below keeps about the fix it turned away (v3.338.0,
    // recordVolunteerPingRefusal()), taken at the fix's own time.
    $refusedFix = fn(array $extra = []) => [
        'lat' => $lat, 'lng' => $lng, 'acc' => $accuracy, 'via' => $via,
        'speed' => $speedMps, 'gnss' => $gnss, 'age_s' => $fixAgeSeconds,
    ] + $extra;

    // A fake-GPS app feeds Android a position through a "mock provider", and
    // Android marks every such fix. It is never a real field position, so it
    // is refused outright and named on the roster — silently dropping it
    // would leave a volunteer who looks present and is somewhere else.
    if ($isMock) {
        recordVolunteerGpsErrorReason((int) $pr['mission_id'], $userId, 'mock');
        recordVolunteerPingRefusal((int) $pr['mission_id'], $userId, 'mock', $refusedFix());
        return ['ok' => false, 'error' => t('ping.mock_location', [], $lang)];
    }

    if ($fixAgeSeconds > WAR_ROOM_MAX_FIX_AGE_SECONDS) {
        recordVolunteerPingRefusal((int) $pr['mission_id'], $userId, 'too_old', $refusedFix());
        return ['ok' => false, 'error' => t('ping.fix_too_old', [], $lang)];
    }

    // The newest fix already stored for this person, with its age taken from
    // the database's own clock so PHP's and MySQL's clocks never have to
    // agree. Everything below that compares against "the last position"
    // compares against this one row.
    //
    // The four newest, in one indexed read: the newest is $prev, and the raw
    // fixes of all four let the position filter see a steady run of movement
    // that the Doppler speed alone misses (gpsFixesShowMovement()).
    $recentRows = dbFetchAll(
        "SELECT lat, lng, accuracy_meters, via, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_s,
                COALESCE(raw_lat, lat) AS rlat, COALESCE(raw_lng, lng) AS rlng,
                COALESCE(raw_accuracy_m, accuracy_meters) AS racc
           FROM volunteer_pings
          WHERE user_id = ? AND shift_id = ? ORDER BY id DESC LIMIT 4",
        [$userId, $shiftId]
    );
    $prev = $recentRows[0] ?? null;

    // One phone, one stream. Inside the Android app the page's own passive
    // capture and the native background service both report, each on its own
    // timer, so the pin alternated between two independent fixes seconds
    // apart, "moving" and the speed gate compared one source against the
    // other, and every position was written twice. While the native service
    // is delivering, the page's automatic fix is simply not stored; the page
    // keeps running, so if the service dies it takes over by itself within
    // two cadences. A manual tap is never skipped — somebody asked for it.
    // Checked before the accuracy gate so a poor fix from the page cannot flag
    // a phone whose native fixes are fine.
    //
    // Any of the four newest rows counts, not only the newest (v3.336.4). A
    // manual «Στείλε στίγμα» from inside the app is stored via='browser', so
    // checking the newest row alone let the page's next automatic fix
    // through as well, and the pin alternated between the two receivers
    // again until the service's next fix. The rows are already in hand.
    if ($source === 'auto' && $via === 'browser') {
        foreach ($recentRows as $row) {
            if ($row['via'] === 'native' && (int) $row['age_s'] < warRoomNativeActiveWindowSeconds()) {
                return ['ok' => true, 'skipped' => 'native_active', 'ts' => date('H:i:s')];
            }
        }
    }

    // The same rule for a position that came over the LoRa radio (v3.427.0): a
    // phone that is still reporting by itself, from the app or from a page,
    // gives a finer fix than the node in its pocket, and the pin would
    // alternate between two receivers. The radio takes over when the phone
    // has been quiet for a minute and a half, which is exactly when it is
    // wanted. Deliberately shorter than the two-cadence window above: that
    // one would hold the pin on a stale phone fix for six minutes while the
    // radio already has the person's position.
    if ($via === 'mesh') {
        foreach ($recentRows as $row) {
            if ($row['via'] !== 'mesh' && (int) $row['age_s'] < MESH_PHONE_ACTIVE_SECONDS) {
                return ['ok' => true, 'skipped' => 'phone_active', 'ts' => date('H:i:s')];
            }
        }
    }

    // Never store a fix older than the newest one already on file. It keeps
    // "the highest id is the latest position" true, which the map pin, the
    // team positions and every MAX(id) lookup rely on. With real fix times
    // this can only happen when two sources overlap, and the older of two
    // overlapping fixes adds nothing.
    if ($prev && $fixAgeSeconds > (int) $prev['age_s']) {
        return ['ok' => true, 'skipped' => 'older_than_latest', 'ts' => date('H:i:s')];
    }

    // A fix the device itself says could be hundreds of metres out is worse
    // than no fix: stored, it becomes a confident dot on the map that nobody
    // can tell apart from a good one, and a coordinator sends the nearest
    // team to it. Refused, the person simply has no current position.
    //
    // Checked AFTER the two lookups above, not before them as when it first
    // shipped. It costs a garbage fix the same two queries as any other ping,
    // and that is the price of being able to say WHY: recording the reason
    // needs the mission id, and a volunteer whose phone hands back
    // approximate locations would otherwise have every ping dropped with
    // nothing on anyone's screen to explain the silence.
    //
    // A null accuracy is NOT refused: plenty of browsers report no accuracy
    // at all, and silently dropping everyone on them would be a far bigger
    // failure than the one this guards against. 0 disables the gate.
    $maxAccuracy = (float) getSetting('war_room_max_ping_accuracy_m', '50');
    if ($maxAccuracy > 0 && $accuracy !== null && $accuracy > $maxAccuracy) {
        recordVolunteerGpsErrorReason((int) $pr['mission_id'], $userId, 'imprecise');
        recordVolunteerPingRefusal((int) $pr['mission_id'], $userId, 'imprecise', $refusedFix());
        return ['ok' => false, 'error' => t('ping.accuracy_too_poor', [
            'acc' => (int) round($accuracy),
            'max' => (int) round($maxAccuracy),
        ], $lang)];
    }

    // A fix that would require the volunteer to have travelled faster than any
    // transport they could plausibly be on is not a position, it is a glitch —
    // and on the map it is worse than a glitch, because the pin lands somewhere
    // real and the trail draws a straight line through everything in between.
    //
    // Two conditions, both required. Speed alone would reject a genuinely
    // stationary phone whose two noisy fixes seconds apart imply a high speed,
    // so the jump must also be bigger than what the two fixes' own uncertainty
    // could account for — the same reasoning war-room.php's $requiredMeters
    // already uses to decide whether somebody is moving, with the same 75m
    // fallback when a device reports no accuracy at all.
    //
    // The default is deliberately high. Measured over the 1.069 legs of the
    // 21/09/2026 exercise: median implied speed 1,4 km/h, p99 48 km/h, and
    // exactly one leg above 120 (216m in 4 seconds — 194 km/h, on foot, in a
    // park). A road vehicle on Crete cannot reach this threshold; an org that
    // ever tracks aircraft should raise it. 0 disables the gate.
    //
    // Self-healing on purpose: if a bad fix ever does get stored, the next
    // good one may be rejected as a jump away from it, but only until enough
    // time passes for the implied speed to fall back under the threshold. No
    // state is kept, and nobody stays frozen.
    $maxSpeedKmh = (float) getSetting('war_room_max_ping_speed_kmh', '25');
    if ($maxSpeedKmh > 0) {
        if ($prev) {
            // A team that is declared as on a motorbike or in a car is judged
            // against a road speed instead (v3.357.0). Everything said below
            // about nobody having to declare themselves still holds for the
            // default — and for a car or bike that was never declared — but a
            // declared vehicle no longer has to lean on the Doppler exception
            // and the staleness line to be recorded at all: at 25 km/h a car
            // on a road implies 'impossible' on every single fix, and was
            // stored once a minute or two while it drove. Never LOWER than
            // the walking limit, so an org that set that high keeps it.
            if (teamTransportIsVehicle(teamTransportForUser((int) $pr['mission_id'], $userId))) {
                $maxSpeedKmh = max($maxSpeedKmh, (float) getSetting('war_room_max_ping_speed_kmh_vehicle', '140'));
            }
            // Time between the two FIXES, not between their arrivals. Floored
            // at one second rather than skipped at zero: two fixes stamped in
            // the same second used to bypass this gate entirely, and a queue
            // replayed by an old app version lands many in the same second.
            $elapsed = max(1, (int) $prev['age_s'] - $fixAgeSeconds);
            // A new fix is judged only while there is a RECENT one to judge it
            // against, and "recent" is the app's own existing definition of a
            // position that has not yet gone stale. Past that, it is accepted
            // whatever it implies.
            //
            // This is what lets the limit be a walking-pace number without
            // ever erasing somebody who is genuinely travelling, and it is why
            // nobody has to declare a mission (or a person) as on-foot or
            // vehicle — the two cases separate themselves:
            //
            //   · a GPS spike is ISOLATED. It is refused, and the next fix a
            //     cadence later is normal again, so one bad point disappears.
            //   · real travel is PERSISTENT. Refusals stop the stored position
            //     advancing, so the gap grows until it passes the staleness
            //     line, and the next fix is taken — from then on the distance
            //     is measured from where they actually are. Somebody driving
            //     is recorded less often while they move, never lost.
            //
            // Without this the gate compares against the last STORED fix, so
            // a volunteer travelling at a constant speed above the limit would
            // have every single fix refused: distance and elapsed time both
            // grow, their ratio does not, and they would vanish from the map
            // for as long as they kept moving. At the old 180 km/h default
            // that was unreachable in practice; at a walking-pace limit it
            // would happen on every drive to a callout.
            if ($elapsed < warRoomPingStaleThresholdSeconds()) {
                $jumpMeters = gpsDistanceMeters((float) $prev['lat'], (float) $prev['lng'], $lat, $lng);
                $uncertainty = ($prev['accuracy_meters'] !== null && $accuracy !== null)
                    ? (float) $prev['accuracy_meters'] + (float) $accuracy
                    : 75.0;
                $impliedKmh = $jumpMeters / $elapsed * 3.6;
                // v3.331.0: unless the phone itself says it is moving that
                // fast. GNSS measures speed from the Doppler shift of the
                // satellite signals, independently of the position: a phone
                // standing still reads ~0 however far its fix jumps, one on a
                // motorbike reads what the bike is doing. The staleness rule
                // above only kept a vehicle from vanishing; it still refused
                // every fix inside the window, so a real motorbike ride on
                // yphresies.gr (25/09/2026, limit 15 km/h, cadence 20 s) was
                // stored once every 1-2 minutes and «Πορεία Ομάδων» drew a
                // line of long gaps. Twice the Doppler plus 10 km/h: the
                // implied figure is an average over the interval, the Doppler
                // an instant reading, and bends and junctions pull them apart.
                // A client that sends no speed is judged exactly as before.
                $movingAsFastAsItJumps = $speedMps !== null && $impliedKmh <= 2 * $speedMps * 3.6 + 10;
                if ($impliedKmh > $maxSpeedKmh && $jumpMeters > $uncertainty && !$movingAsFastAsItJumps) {
                    // Cleared by the next accepted ping, so a one-off jump
                    // shows for at most one cadence; only a phone that keeps
                    // producing them stays flagged to the command post.
                    recordVolunteerGpsErrorReason((int) $pr['mission_id'], $userId, 'implausible');
                    recordVolunteerPingRefusal((int) $pr['mission_id'], $userId, 'implausible', $refusedFix(['implied_kmh' => $impliedKmh]));
                    return ['ok' => false, 'error' => t('ping.jump_implausible', [
                        'kmh' => (int) round($impliedKmh),
                        'max' => (int) round($maxSpeedKmh),
                    ], $lang)];
                }
            }
        }
    }

    // lat/lng/accuracy_meters get the filtered ESTIMATE, raw_* what the device
    // said. Every consumer reads lat/lng, so the pin, the nearest team, the
    // distances and the assistant all get the steadier position without any
    // of them changing; the GPS quality report reads raw_* to measure whether
    // the estimate is in fact closer to the truth. A fix with no accuracy is
    // not filtered: there is nothing to weigh it by, and an estimate would
    // invent a confidence the device never claimed.
    $estimate = ['lat' => $lat, 'lng' => $lng, 'acc' => $accuracy];
    if ($accuracy !== null && getSetting('war_room_gps_smoothing', '1') === '1') {
        $recentRaw = [];
        foreach ($recentRows as $row) {
            $recentRaw[] = [
                'lat' => (float) $row['rlat'], 'lng' => (float) $row['rlng'],
                'acc' => $row['racc'] !== null ? (float) $row['racc'] : $accuracy,
                // Seconds before THIS fix, from the database's own clock.
                'age' => (int) $row['age_s'] - $fixAgeSeconds,
            ];
        }
        $estimate = gpsFilterStep(
            ($prev && $prev['accuracy_meters'] !== null)
                ? ['lat' => (float) $prev['lat'], 'lng' => (float) $prev['lng'], 'acc' => (float) $prev['accuracy_meters']]
                : null,
            $lat, $lng, $accuracy, $speedMps,
            $prev ? max(1, (int) $prev['age_s'] - $fixAgeSeconds) : 0,
            warRoomPingStaleThresholdSeconds(),
            $recentRaw
        );
    }

    try {
        dbInsert(
            "INSERT INTO volunteer_pings (user_id, shift_id, lat, lng, accuracy_meters, battery_level, source, via, created_at,
                                          raw_lat, raw_lng, raw_accuracy_m, speed_mps, gnss_used, gnss_cn0, gnss_dual)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND), ?, ?, ?, ?, ?, ?, ?)",
            // Anything that is not one of the two known clients is stored as
            // NULL ("not known") rather than guessed into one of them — an
            // unrecognised caller is exactly the case where a guess would be
            // wrong, and NULL is what every pre-v159 row already says.
            [$userId, $shiftId, $estimate['lat'], $estimate['lng'], $estimate['acc'], $batteryLevel, $source,
             in_array($via, ['browser', 'native', 'mesh'], true) ? $via : null,
             $fixAgeSeconds,
             $lat, $lng, $accuracy, $speedMps,
             $gnss['used'] ?? null, $gnss['cn0'] ?? null, $gnss['dual'] ?? null]
        );
    } catch (Exception $e) {
        return ['ok' => false, 'error' => t('ping.gps_unavailable_migration', [], $lang)];
    }

    // A fix arrived, so whatever the device last failed with is over. Placed
    // here rather than in the client: the browser that recovers may not be the
    // one that reported the failure (the native service and a reopened tab
    // both land here), and a warning the command post cannot clear by watching
    // positions come back in would be worse than no warning at all.
    clearVolunteerGpsError((int) $pr['mission_id'], $userId);

    // Geofence check against any admin-drawn restricted areas — best-effort,
    // same "non-critical" treatment as the order-auto-fulfill block below: a
    // hiccup here (malformed geo on some row, a transient lock timeout) must
    // never fail the ping itself, which already succeeded above.
    $pingTeamId = getUserTeamIdForMission((int) $pr['mission_id'], $userId);
    try {
        checkRestrictedAreaBreach(
            (int) $pr['mission_id'], $userId, $pingTeamId,
            (int) $pr['id'], $lat, $lng, $source, $accuracy
        );
    } catch (Exception $e) {
        // Non-critical — the ping itself already succeeded.
    }

    // «Έφτασες;» — a fix at the place this person's team was sent to asks them
    // to confirm it, or, when it is accurate enough, records the arrival itself
    // (checkArrivalPrompts()). From the smoothed estimate, the position the
    // command post sees, and with the same best-effort treatment as the
    // geofence above. The speed is the device's own: it is what tells a person
    // arriving from a car going past.
    try {
        checkArrivalPrompts(
            (int) $pr['mission_id'], $userId, $pingTeamId,
            (float) $estimate['lat'], (float) $estimate['lng'],
            $estimate['acc'] !== null ? (float) $estimate['acc'] : null, $fixAgeSeconds,
            $speedMps
        );
    } catch (Throwable $e) {
        // Non-critical — the ping itself already succeeded.
    }

    // «Βγήκες από τον τομέα» (v3.390.0): a member of a team that is searching a
    // sector and has not completed it, now more than SECTOR_EXIT_WARN_M outside
    // it. From the same smoothed estimate, and just as best-effort.
    try {
        checkSectorExitWarnings(
            (int) $pr['mission_id'], $userId, $pingTeamId,
            (float) $estimate['lat'], (float) $estimate['lng'],
            $estimate['acc'] !== null ? (float) $estimate['acc'] : null, $fixAgeSeconds
        );
    } catch (Throwable $e) {
        // Non-critical — the ping itself already succeeded.
    }

    // Automatic PAR (v3.501.0): a GPS ping is the natural, already-recurring
    // moment to check whether this person's last «Είμαστε ΟΚ» has gone stale —
    // no separate timer or cron needed. Off whenever the mission has not
    // turned it on, and just as best-effort as the two checks above.
    try {
        checkParDue((int) $pr['mission_id'], $userId);
    } catch (Throwable $e) {
        // Non-critical — the ping itself already succeeded.
    }

    // The Συντονιστικό, when it follows this device (v3.347.0): the pin moves
    // with the fix, and a stop somewhere new is announced once. From the
    // smoothed estimate, like «Έφτασες;» above, and just as best-effort.
    try {
        commandPostFollowFix(
            (int) $pr['mission_id'], $userId,
            (float) $estimate['lat'], (float) $estimate['lng'], $fixAgeSeconds
        );
    } catch (Throwable $e) {
        // Non-critical — the ping itself already succeeded.
    }

    // Auto-captured pings (passive, every few minutes while Action Room is open,
    // or from the native app's background plugin) stay quiet — only a manual
    // tap should trigger the loud command-staff alert.
    if ($source !== 'auto') {
        notifyVolunteerGpsPing(
            (int) $pr['mission_id'],
            $pr['mission_title'],
            $pr['responsible_user_id'] ? (int) $pr['responsible_user_id'] : null,
            $user['name'],
            $userId
        );
    }

    // Auto-fulfill any outstanding War Room "send your location" orders for this user.
    try {
        $fulfilled = dbExecute(
            "UPDATE mission_order_recipients r
             JOIN mission_orders o ON o.id = r.order_id
             SET r.fulfilled_at = NOW()
             WHERE r.user_id = ? AND o.mission_id = ? AND o.order_type = 'location' AND r.fulfilled_at IS NULL",
            [$userId, $pr['mission_id']]
        );
        // Sent after all, so a «Δεν μπορώ» on it no longer stands. Only when
        // something was fulfilled: this runs on every ping.
        if ($fulfilled > 0) {
            resolveFulfilledOrderDeclines($userId);
        }
    } catch (Exception $e) {
        // Non-critical — the ping itself already succeeded.
    }

    return ['ok' => true, 'ts' => date('H:i:s')];
}

/**
 * Geofence check for admin-drawn restricted (hazard/danger) areas, called
 * from recordVolunteerPing() on every ping from every source (web manual,
 * web auto, native background). For each active restricted area on this
 * mission: newly inside with no open breach -> open one; newly outside an
 * open breach -> close it, but only on a ping trustworthy enough to believe
 * (see below). Entry is deliberately eager (a false-positive alarm is
 * cheap) while exit is deliberately conservative (a false-negative means
 * someone stays in a danger zone with a silenced alarm) — asymmetric on
 * purpose, not a missed case.
 *
 * Race-safety mirrors volunteer-status.php's SOS-alert creation exactly:
 * lock the participation_requests row (guaranteed to already exist) before
 * the check-then-act on the breaches table, since there's nothing to lock
 * when the breach row doesn't exist yet. Without this, two near-simultaneous
 * pings for the same user (e.g. a browser tab's auto-ping racing the native
 * app's own background ping) could both observe "no open breach" and both
 * insert.
 */
function checkRestrictedAreaBreach(int $missionId, int $userId, ?int $teamId, int $prId, float $lat, float $lng, string $source, ?float $accuracy): void {
    $newBreaches = [];

    db()->beginTransaction();
    try {
        dbFetchOne("SELECT id FROM participation_requests WHERE id = ? FOR UPDATE", [$prId]);

        $areas = dbFetchAll("SELECT id, label, shape, geo FROM mission_restricted_areas WHERE mission_id = ?", [$missionId]);
        foreach ($areas as $area) {
            $geo = json_decode((string) $area['geo'], true);
            // A line (an edge, a cliff) has no inside: being within RESTRICTED_LINE_BREACH_M of it is the breach.
            $isLine = ($area['shape'] ?? 'polygon') === 'line';
            if (!is_array($geo) || count($geo) < ($isLine ? 2 : 3)) {
                continue;
            }
            $inside = $isLine
                ? pointToPolylineDistanceMeters($lat, $lng, $geo) <= RESTRICTED_LINE_BREACH_M
                : pointInPolygon($lat, $lng, $geo);
            $openId = dbFetchValue(
                "SELECT id FROM mission_restricted_area_breaches
                 WHERE restricted_area_id = ? AND user_id = ? AND exited_at IS NULL AND resolved_at IS NULL",
                [$area['id'], $userId]
            );

            if ($inside && !$openId) {
                $breachId = dbInsert(
                    "INSERT INTO mission_restricted_area_breaches (mission_id, restricted_area_id, area_label, user_id, team_id, lat, lng, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
                    [$missionId, $area['id'], $area['label'], $userId, $teamId, $lat, $lng]
                );
                $newBreaches[] = ['id' => (int) $breachId, 'area_label' => $area['label']];
            } elseif (!$inside && $openId) {
                // Auto-pings default to enableHighAccuracy:false (war-room.php's
                // sendAutoPing/watchPosition setup) and are already excluded from
                // other alerting for the same low-trust reason (the source!=='auto'
                // check just above in recordVolunteerPing) — a single noisy,
                // low-accuracy auto-ping landing just outside the boundary must not
                // be enough on its own to silence the siren.
                $trustworthy = $source !== 'auto' || ($accuracy !== null && $accuracy <= 100);
                if ($trustworthy) {
                    dbExecute("UPDATE mission_restricted_area_breaches SET exited_at = NOW() WHERE id = ?", [$openId]);
                }
            }
        }
        db()->commit();
    } catch (Exception $e) {
        db()->rollBack();
        throw $e;
    }

    // Notify after commit, never inside the transaction — matches every other
    // notify-after-write call in this codebase.
    foreach ($newBreaches as $breach) {
        notifyRestrictedAreaBreach($missionId, $userId, $teamId, $breach['area_label']);
    }
}

/** How close a fix must be to a point to count as "there" for «Έφτασες;». */
const ARRIVAL_PROMPT_RADIUS_M = 30;
/** A fix vaguer than this cannot say which side of that radius someone is on. */
const ARRIVAL_PROMPT_MAX_ACCURACY_M = 50;
/** Older than this (the app's outage buffer replaying) is history, not a position. */
const ARRIVAL_PROMPT_MAX_FIX_AGE_S = 120;

// ── Arrival recorded by the GPS alone (v3.381.0) ────────────────────────────
//
// Between 30 and 50 m of accuracy a fix still cannot say which side of the
// 30 m line someone is on, so it only asks («Έφτασες;», above). At 30 m or
// better it can, and then it records the arrival itself — through the same
// functions «Έφτασα» calls, tagged ARRIVAL_AUTO_VIA so the record, the audit
// row and the message to command all say it was a measurement.
//
// The one thing the GPS cannot tell apart from arriving is going past: a car
// at 30 m of a point on the road is as "there" as a person standing at it.
// What separates them is speed, when the device reports one, and otherwise
// time — a second good fix a few seconds after the first, with no fix away
// from the place in between.
/** Good enough to place someone on one side of the 30 m line. */
const ARRIVAL_AUTO_MAX_ACCURACY_M = 30;
/** Faster than a jog is a vehicle going by, not someone arriving. */
const ARRIVAL_AUTO_MAX_SPEED_MPS = 2.5;
/** With no speed to go on: how long the first good fix must be held by a second. */
const ARRIVAL_AUTO_MIN_DWELL_S = 10;
/** What `via` says on the audit row of an arrival the GPS recorded. */
const ARRIVAL_AUTO_VIA = 'auto_gps';

/**
 * Whether the GPS may record an arrival by itself (settings:
 * arrival_auto_enabled). On unless somebody has switched it off, so a site that
 * never opened the settings page gets the behaviour the Action Room was asked
 * for. Off, checkArrivalPrompts() only asks «Έφτασες;», exactly as it did in
 * v3.333.0. Read from the table each time: it is one indexed row, and a
 * coordinator who flips the switch mid-operation means from the next fix.
 */
function arrivalAutoEnabled(): bool {
    return (string) dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = 'arrival_auto_enabled'") !== '0';
}

/**
 * How long a first good fix stays the start of a stay. The phones report every
 * war_room_auto_ping_seconds (180 by default), so the second fix of a real
 * stay can be that far behind the first; two cadences and a margin is what
 * keeps a slow-reporting site from never confirming anything.
 */
function arrivalAutoWindowSeconds(): int {
    return max(120, 2 * (int) getSetting('war_room_auto_ping_seconds', '180') + 30);
}

/**
 * «Έφτασες;» (v3.333.0), and since v3.381.0 the arrival itself. Called from
 * recordVolunteerPing() on every fix, like checkRestrictedAreaBreach() above:
 * when the fix puts this person at the place their team was sent — within
 * ARRIVAL_PROMPT_RADIUS_M of a dispatch point, inside a dispatch area, or
 * within the radius of the next point of a route they are on — then:
 *
 *   · arrival_auto_enabled off, or a fix too vague for the 30 m line
 *     (ARRIVAL_AUTO_MAX_ACCURACY_M): they are asked, once, whether they have
 *     arrived. On the Android app that is a notification with an «Έφτασα»
 *     button (mobile-alerts.php / mobile-order-ack.php), on an open page a popup.
 *     Nothing is recorded on anyone's behalf: a fix that vague is not a statement.
 *   · on, and the fix is accurate: going faster than ARRIVAL_AUTO_MAX_SPEED_MPS
 *     is a vehicle going past — neither asked nor recorded. A device that
 *     reports a speed at or under it is recorded at once. A device that
 *     reports none is recorded on a second accurate fix at least
 *     ARRIVAL_AUTO_MIN_DWELL_S after the first (mission_arrival_dwell), and a
 *     fix away from the place in between starts the wait again.
 *
 * A search SECTOR (v3.382.0) is the one place with no question: only on, only
 * on a fix sure enough for the 30 m line, and the "arrival" is the step the
 * page calls «Έφτασα — Έναρξη Έρευνας» — recordSectorArrivalByGps().
 *
 * The question is asked once per person per target — mission_arrival_prompts'
 * unique key, and INSERT IGNORE decides who asks, so two fixes landing together
 * cannot both notify. Neither happens when the team has already arrived, said
 * «Δεν μπορώ», or on a fix too vague or too old to place someone within 50 m.
 */
function checkArrivalPrompts(int $missionId, int $userId, ?int $teamId, float $lat, float $lng, ?float $accuracy, int $fixAgeSeconds, ?float $speedMps = null): void {
    if ($accuracy === null || $accuracy > ARRIVAL_PROMPT_MAX_ACCURACY_M || $fixAgeSeconds > ARRIVAL_PROMPT_MAX_FIX_AGE_S) {
        return;
    }
    $auto = arrivalAutoEnabled();
    $hits = [];

    // Dispatches for this person's team (or for everyone) the team has not
    // arrived at. The same two sources of "arrived" advanceMissionDispatch()
    // honours: the progress row, and a pre-v3.325.0 acks row.
    $dispatches = dbFetchAll(
        "SELECT d.id, d.type, d.geo, d.label
           FROM mission_dispatch_points d
           LEFT JOIN mission_dispatch_progress p ON p.dispatch_id = d.id AND p.scope_key = ?
          WHERE d.mission_id = ?
            AND (d.team_id IS NULL OR d.team_id = ?)
            AND p.arrived_at IS NULL AND p.completed_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM mission_dispatch_acks a
                             WHERE a.dispatch_id = d.id AND " . ($teamId ? "a.team_id = ?" : "a.user_id = ? AND a.team_id IS NULL") . ")
            -- A team that said «Δεν μπορώ» is not asked whether it got there.
            AND NOT EXISTS (SELECT 1 FROM mission_order_declines od
                             WHERE od.target_kind = 'dispatch' AND od.target_id = d.id AND od.scope_key = ? AND od.active = 1)",
        [dispatchProgressScopeKey($teamId, $userId), $missionId, $teamId ?: 0, $teamId ?: $userId, dispatchProgressScopeKey($teamId, $userId)]
    );
    foreach ($dispatches as $d) {
        $geo = json_decode((string) $d['geo'], true);
        if ($d['type'] === 'point') {
            if (!isset($geo['lat'], $geo['lng'])) continue;
            $distance = gpsDistanceMeters($lat, $lng, (float) $geo['lat'], (float) $geo['lng']);
            if ($distance > ARRIVAL_PROMPT_RADIUS_M) continue;
            $hits[] = ['kind' => 'dispatch', 'id' => (int) $d['id'], 'distance' => (int) round($distance), 'area' => false, 'label' => $d['label']];
        } elseif (is_array($geo) && count($geo) >= 3 && pointInPolygon($lat, $lng, $geo)) {
            $hits[] = ['kind' => 'dispatch', 'id' => (int) $d['id'], 'distance' => null, 'area' => true, 'label' => $d['label']];
        }
    }

    // The next point of each open route this person is on — the point the
    // route is waiting for, not any point that happens to be near.
    $routes = dbFetchAll(
        "SELECT r.id, r.title FROM mission_routes r
           JOIN mission_route_members m ON m.route_id = r.id AND m.user_id = ?
          WHERE r.mission_id = ? AND r.completed_at IS NULL AND r.cancelled_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM mission_order_declines od
                             WHERE od.target_kind = 'route' AND od.target_id = r.id AND od.active = 1)",
        [$userId, $missionId]
    );
    foreach ($routes as $route) {
        $seq = currentWaypointSeq((int) $route['id']);
        if ($seq === null) continue;
        $wp = dbFetchOne(
            "SELECT w.id, w.seq, w.lat, w.lng, w.label, p.arrived_at
               FROM mission_route_waypoints w
               LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
              WHERE w.route_id = ? AND w.seq = ?",
            [$route['id'], $seq]
        );
        if (!$wp || $wp['arrived_at']) continue;
        $distance = gpsDistanceMeters($lat, $lng, (float) $wp['lat'], (float) $wp['lng']);
        if ($distance > ARRIVAL_PROMPT_RADIUS_M) continue;
        $hits[] = [
            'kind' => 'waypoint', 'id' => (int) $wp['id'], 'distance' => (int) round($distance),
            'routeId' => (int) $route['id'], 'seq' => (int) $wp['seq'],
            'label' => $wp['label'], 'routeTitle' => $route['title'],
        ];
    }

    // The search sector this person's team has received and is on its way to
    // (v3.382.0). Only when the GPS may record an arrival: a sector has no
    // «Έφτασες;» question, so with the switch off there is nothing to do for
    // one. team_id is the person's own team, never NULL — a sector nobody has
    // been given is not anyone's to arrive at.
    if ($auto && $teamId) {
        $sectors = dbFetchAll(
            "SELECT s.id, s.label, s.geo
               FROM mission_search_sectors s
              WHERE s.mission_id = ? AND s.team_id = ?
                AND (s.status = 'en_route' OR (s.status = 'assigned' AND s.acknowledged_at IS NOT NULL))
                AND NOT EXISTS (SELECT 1 FROM mission_order_declines od
                                 WHERE od.target_kind = 'sector' AND od.target_id = s.id AND od.scope_key = ? AND od.active = 1)",
            [$missionId, $teamId, dispatchProgressScopeKey($teamId, $userId)]
        );
        foreach ($sectors as $s) {
            $geo = json_decode((string) $s['geo'], true);
            if (is_array($geo) && count($geo) >= 3 && pointInPolygon($lat, $lng, $geo)) {
                $hits[] = ['kind' => 'sector', 'id' => (int) $s['id'], 'distance' => null, 'area' => true, 'label' => $s['label']];
            }
        }
    }

    $asked = [];
    if ($auto) {
        // A fix that is sure of itself and is NOT at a place ends the wait
        // there: "no fix away in between" is what makes two fixes a stay.
        arrivalDwellForget($missionId, $userId, array_map(fn($h) => [$h['kind'], $h['id']], $hits));
    }
    if ($hits) {
        foreach (dbFetchAll("SELECT target_kind, target_id FROM mission_arrival_prompts WHERE mission_id = ? AND user_id = ?", [$missionId, $userId]) as $row) {
            $asked[$row['target_kind'] . ':' . $row['target_id']] = true;
        }
    }

    foreach ($hits as $hit) {
        if ($auto) {
            // Going past: not there yet, and not worth a question. When they
            // stop, a later fix will be.
            if ($speedMps !== null && $speedMps > ARRIVAL_AUTO_MAX_SPEED_MPS) continue;
            if ($accuracy <= ARRIVAL_AUTO_MAX_ACCURACY_M) {
                if ($speedMps !== null || arrivalDwellConfirms($missionId, $userId, $hit)) {
                    recordAutoArrival($missionId, $userId, $teamId, $hit, $lat, $lng, $accuracy);
                }
                continue;
            }
            // Between 30 and 50 m: near, but not sure — ask, below.
        }
        // A sector is never asked about: it has no question, only the step.
        if ($hit['kind'] === 'sector') continue;
        if (isset($asked[$hit['kind'] . ':' . $hit['id']])) continue;
        $inserted = dbExecute(
            "INSERT IGNORE INTO mission_arrival_prompts (mission_id, user_id, target_kind, target_id, lat, lng, accuracy_m, distance_m)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
            [$missionId, $userId, $hit['kind'], $hit['id'], $lat, $lng, $accuracy, $hit['distance']]
        );
        if ($inserted > 0) {
            notifyArrivalPrompt($missionId, $userId, $hit);
        }
    }
}

/** How far outside the sector a member of the team searching it may go before they are asked. */
const SECTOR_EXIT_WARN_M = 100;

/**
 * «Βγήκες από τον τομέα» (v3.390.0). Called from recordVolunteerPing() on every
 * fix, after checkArrivalPrompts(). A sector whose team has arrived and not yet
 * pressed «Ολοκλήρωση Τομέα» (status in_progress) is being searched; a member of
 * that team who ends up more than SECTOR_EXIT_WARN_M outside it is told, once,
 * to either complete it or go back.
 *
 * Per person, not per team: the status is the team's, but the walking is each
 * member's. And only a person who WAS at the sector — a teammate still on the
 * way there is far outside it too, and has nothing to be told. So each person
 * has a small state per sector (mission_sector_exit_watch):
 *
 *   · none     → armed ('near') by the first fix within SECTOR_EXIT_WARN_M of the
 *                sector, inside it or just outside. A «Έφτασα» pressed 80 m from
 *                the edge counts as being there.
 *   · 'near'   → the first fix beyond SECTOR_EXIT_WARN_M asks, and moves it to
 *                'warned'. The UPDATE decides who asks, so two fixes landing
 *                together cannot both notify.
 *   · 'warned' → not asked again for this walk. Back INSIDE the sector — not
 *                merely within the 100 m — re-arms it, so a person pacing the
 *                boundary is asked once, not on every crossing.
 *
 * A row belongs to one stint of the sector: stint_at is the sector's
 * status_updated_at when it was written, so a sector sent back for a recheck and
 * resumed starts clean instead of inheriting last pass's state.
 *
 * Same trust as «Έφτασες;»: a fix too vague (ARRIVAL_PROMPT_MAX_ACCURACY_M) or
 * too old (ARRIVAL_PROMPT_MAX_FIX_AGE_S) to place someone says nothing either way.
 */
function checkSectorExitWarnings(int $missionId, int $userId, ?int $teamId, float $lat, float $lng, ?float $accuracy, int $fixAgeSeconds): void {
    if (!$teamId || $accuracy === null || $accuracy > ARRIVAL_PROMPT_MAX_ACCURACY_M || $fixAgeSeconds > ARRIVAL_PROMPT_MAX_FIX_AGE_S) {
        return;
    }
    $sectors = dbFetchAll(
        "SELECT id, label, geo, status_updated_at
           FROM mission_search_sectors
          WHERE mission_id = ? AND team_id = ? AND status = 'in_progress' AND status_updated_at IS NOT NULL",
        [$missionId, $teamId]
    );
    foreach ($sectors as $s) {
        $geo = json_decode((string) $s['geo'], true);
        if (!is_array($geo) || count($geo) < 3) {
            continue;
        }
        $distance = pointToPolygonDistanceMeters($lat, $lng, $geo);
        $stint = (string) $s['status_updated_at'];
        $row = dbFetchOne(
            "SELECT state, stint_at FROM mission_sector_exit_watch WHERE sector_id = ? AND user_id = ?",
            [$s['id'], $userId]
        );
        $state = ($row && (string) $row['stint_at'] === $stint) ? $row['state'] : null;

        if ($state === null) {
            if ($distance <= SECTOR_EXIT_WARN_M) {
                dbExecute(
                    "INSERT INTO mission_sector_exit_watch (sector_id, user_id, stint_at, state, updated_at)
                     VALUES (?, ?, ?, 'near', NOW())
                     ON DUPLICATE KEY UPDATE stint_at = VALUES(stint_at), state = 'near', updated_at = NOW()",
                    [$s['id'], $userId, $stint]
                );
            }
        } elseif ($state === 'near') {
            if ($distance > SECTOR_EXIT_WARN_M) {
                $won = dbExecute(
                    "UPDATE mission_sector_exit_watch SET state = 'warned', updated_at = NOW()
                      WHERE sector_id = ? AND user_id = ? AND stint_at = ? AND state = 'near'",
                    [$s['id'], $userId, $stint]
                );
                if ($won > 0) {
                    notifySectorExit($missionId, $userId, $s);
                }
            }
        } elseif ($distance <= 0.0) {
            dbExecute(
                "UPDATE mission_sector_exit_watch SET state = 'near', updated_at = NOW()
                  WHERE sector_id = ? AND user_id = ? AND stint_at = ? AND state = 'warned'",
                [$s['id'], $userId, $stint]
            );
        }
    }
}

/**
 * The warning itself, to the one person who walked out, and (v3.392.0) the same
 * news to command staff. Both are order-class alerts (bannerMission) that open
 * as a popup on the page and take the loud channel on the Android app.
 * `exitSectorId` is what notificationPopupRef() reads to tell the popup which
 * sector. The person's popup carries «Ολοκλήρωση Τομέα»; command's only says who
 * left what, with the sector on a small map — completing a sector on behalf of
 * the team is not something a notice should offer.
 */
function notifySectorExit(int $missionId, int $userId, array $sector): void {
    $lang = getUserLanguage($userId);
    $label = trim((string) $sector['label']);
    // Labels are stored as «Τομέας Ε» already; the sentence says "sector".
    $short = trim((string) preg_replace('/^(τομέας|sector)\s+/iu', '', $label));
    $shown = $short !== '' ? $short : $label;
    $url = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    sendNotification(
        $userId,
        t('sector_exit.title', [], $lang),
        t('sector_exit.message', ['label' => $shown, 'm' => SECTOR_EXIT_WARN_M], $lang),
        'warning', '',
        [
            'url' => $url,
            'tag' => 'sector-exit-' . (int) $sector['id'],
            'bannerMission' => $missionId,
            'popupInfo' => 'mission_sector_exit',
            'exitSectorId' => (int) $sector['id'],
        ]
    );

    $mission = dbFetchOne("SELECT responsible_user_id FROM missions WHERE id = ?", [$missionId]);
    $staffIds = getMissionCommandStaffIds($missionId, !empty($mission['responsible_user_id']) ? (int) $mission['responsible_user_id'] : null, $userId);
    if (!$staffIds) {
        return;
    }
    $person = dbFetchOne("SELECT name FROM users WHERE id = ?", [$userId]);
    $teamRow = dbFetchOne(
        "SELECT mt.codename, mt.team_number FROM mission_team_members m JOIN mission_teams mt ON mt.id = m.team_id WHERE m.mission_id = ? AND m.user_id = ? LIMIT 1",
        [$missionId, $userId]
    );
    $name = (string) ($person['name'] ?? '');
    $langs = getUserLanguages($staffIds);
    foreach ($staffIds as $staffId) {
        $staffLang = $langs[$staffId] ?? DEFAULT_LANGUAGE;
        $who = $teamRow
            ? t('decline.who_team', ['team' => teamLabel($teamRow['codename'], $teamRow['team_number']), 'name' => $name], $staffLang)
            : $name;
        sendNotification(
            $staffId,
            t('sector_exit.staff_title', [], $staffLang),
            t('sector_exit.staff_message', ['who' => $who, 'label' => $shown, 'm' => SECTOR_EXIT_WARN_M], $staffLang),
            'warning', '',
            [
                'url' => $url,
                'tag' => 'sector-exit-staff-' . (int) $sector['id'] . '-' . $userId,
                'bannerMission' => $missionId,
                'popupInfo' => 'mission_sector_exit_staff',
                'exitSectorId' => (int) $sector['id'],
            ]
        );
    }
}

/**
 * Automatic PAR (Personnel Accountability Report) — the dead-man's switch
 * (v3.501.0). Called on every accepted GPS ping, same best-effort treatment as
 * checkArrivalPrompts()/checkSectorExitWarnings() above. Every Action Room
 * participant answers for themselves (not just the team leader): once their
 * last «Είμαστε ΟΚ» is older than the mission's par_interval_minutes, they are
 * asked again, exactly once per overdue stint — never nagged on every single
 * ping. A participant seen here for the first time since PAR was enabled gets
 * their clock started now, not asked immediately.
 */
function checkParDue(int $missionId, int $userId): void {
    $mission = dbFetchOne("SELECT par_enabled, par_interval_minutes FROM missions WHERE id = ?", [$missionId]);
    if (!$mission || empty($mission['par_enabled'])) {
        return;
    }
    $intervalMinutes = max(5, (int) ($mission['par_interval_minutes'] ?? 30));
    $row = dbFetchOne(
        "SELECT last_ok_at, last_prompted_at FROM mission_par_checkins WHERE mission_id = ? AND user_id = ?",
        [$missionId, $userId]
    );
    if (!$row) {
        dbExecute(
            "INSERT INTO mission_par_checkins (mission_id, user_id, last_ok_at) VALUES (?, ?, NOW())
             ON DUPLICATE KEY UPDATE mission_id = mission_id",
            [$missionId, $userId]
        );
        return;
    }
    $dueAt = strtotime((string) $row['last_ok_at']) + $intervalMinutes * 60;
    if (time() < $dueAt) {
        return;
    }
    // Already asked since the last confirmation: wait for an answer, don't nag.
    if ($row['last_prompted_at'] !== null && strtotime((string) $row['last_prompted_at']) >= strtotime((string) $row['last_ok_at'])) {
        return;
    }
    $won = dbExecute(
        "UPDATE mission_par_checkins SET last_prompted_at = NOW()
          WHERE mission_id = ? AND user_id = ? AND (last_prompted_at IS NULL OR last_prompted_at < last_ok_at)",
        [$missionId, $userId]
    );
    if ($won > 0) {
        notifyParCheckinDue($missionId, $userId);
    }
}

/**
 * The «Είμαστε ΟΚ» question itself: an order-class popup (notificationPopupRef's
 * generic popupInfo branch), one giant button, no map/target. Same channel as
 * every other order-class alert (loud on the Android app too).
 */
function notifyParCheckinDue(int $missionId, int $userId): void {
    $lang = getUserLanguage($userId);
    $url = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    sendNotification(
        $userId,
        t('par.title', [], $lang),
        t('par.message', [], $lang),
        'warning', '',
        [
            'url' => $url,
            'tag' => 'par-checkin-' . $missionId,
            'bannerMission' => $missionId,
            'popupInfo' => 'mission_par_checkin',
        ]
    );
}

/**
 * For the console (command staff only): null while PAR is off for this
 * mission, otherwise the interval and which Action Room participants' last
 * «Είμαστε ΟΚ» is now overdue — visual only, nothing here escalates anything.
 * A participant with no check-in row yet (hasn't pinged since PAR was turned
 * on) is not overdue: their clock has not started.
 */
function loadParStatusForMission(int $missionId): ?array {
    $mission = dbFetchOne("SELECT par_enabled, par_interval_minutes FROM missions WHERE id = ?", [$missionId]);
    if (!$mission || empty($mission['par_enabled'])) {
        return null;
    }
    $intervalMinutes = max(5, (int) ($mission['par_interval_minutes'] ?? 30));
    $overdue = dbFetchAll(
        "SELECT arp.user_id
           FROM mission_action_room_participants arp
           JOIN mission_par_checkins c ON c.mission_id = arp.mission_id AND c.user_id = arp.user_id
          WHERE arp.mission_id = ? AND c.last_ok_at <= NOW() - INTERVAL ? MINUTE",
        [$missionId, $intervalMinutes]
    );
    return [
        'enabled' => true,
        'intervalMinutes' => $intervalMinutes,
        'overdueUserIds' => array_map(fn($r) => (int) $r['user_id'], $overdue),
    ];
}

/**
 * Ends the wait at every place this person is no longer at. $stillAt is a list
 * of [kind, id] — the places this fix IS at. Reads first and deletes only what
 * it found: this runs on every fix, finds nothing for almost everybody, and a
 * DELETE that matches nothing still takes gap locks other pings can queue behind.
 */
function arrivalDwellForget(int $missionId, int $userId, array $stillAt): void {
    $rows = dbFetchAll("SELECT id, target_kind, target_id FROM mission_arrival_dwell WHERE mission_id = ? AND user_id = ?", [$missionId, $userId]);
    if (!$rows) {
        return;
    }
    $here = [];
    foreach ($stillAt as [$kind, $id]) {
        $here[$kind . ':' . (int) $id] = true;
    }
    $gone = [];
    foreach ($rows as $row) {
        if (!isset($here[$row['target_kind'] . ':' . $row['target_id']])) {
            $gone[] = (int) $row['id'];
        }
    }
    if ($gone) {
        dbExecute("DELETE FROM mission_arrival_dwell WHERE id IN (" . implode(',', $gone) . ")");
    }
}

/**
 * One more accurate fix at a place. True when it is the second of a stay: the
 * first was at least ARRIVAL_AUTO_MIN_DWELL_S ago and not so long ago that it
 * belongs to an earlier visit (arrivalAutoWindowSeconds()). The first fix, and
 * a fix too close behind it, only start or extend the wait.
 */
function arrivalDwellConfirms(int $missionId, int $userId, array $hit): bool {
    $row = dbFetchOne(
        "SELECT TIMESTAMPDIFF(SECOND, first_hit_at, NOW()) AS held, TIMESTAMPDIFF(SECOND, last_hit_at, NOW()) AS idle
           FROM mission_arrival_dwell WHERE target_kind = ? AND target_id = ? AND user_id = ?",
        [$hit['kind'], $hit['id'], $userId]
    );
    if (!$row || (int) $row['idle'] > arrivalAutoWindowSeconds()) {
        dbExecute(
            "INSERT INTO mission_arrival_dwell (mission_id, user_id, target_kind, target_id, first_hit_at, last_hit_at, hits)
             VALUES (?, ?, ?, ?, NOW(), NOW(), 1)
             ON DUPLICATE KEY UPDATE first_hit_at = NOW(), last_hit_at = NOW(), hits = 1",
            [$missionId, $userId, $hit['kind'], $hit['id']]
        );
        return false;
    }
    dbExecute(
        "UPDATE mission_arrival_dwell SET last_hit_at = NOW(), hits = hits + 1 WHERE target_kind = ? AND target_id = ? AND user_id = ?",
        [$hit['kind'], $hit['id'], $userId]
    );
    return (int) $row['held'] >= ARRIVAL_AUTO_MIN_DWELL_S;
}

/**
 * Records the arrival the GPS has decided on, as the team's, and tells the
 * person. Goes through advanceMissionDispatch() / recordRouteWaypointArrival()
 * — the functions the button calls — so the progress row, the audit row, the
 * message to command and "first member moves the whole team on" are not copied
 * here. The person is told only when THIS fix was the one that recorded it: a
 * teammate who got there a moment earlier has already moved the team on, and
 * their colleague at the same spot has not "arrived" a second time.
 */
function recordAutoArrival(int $missionId, int $userId, ?int $teamId, array $hit, float $lat, float $lng, float $accuracy): void {
    // The wait is over whichever way it ends.
    dbExecute("DELETE FROM mission_arrival_dwell WHERE target_kind = ? AND target_id = ? AND user_id = ?", [$hit['kind'], $hit['id'], $userId]);

    $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$missionId]);
    if (!$mission) {
        return;
    }
    $recorded = false;
    if ($hit['kind'] === 'sector') {
        $name = (string) dbFetchValue("SELECT name FROM users WHERE id = ?", [$userId]);
        $recorded = recordSectorArrivalByGps($mission, $hit['id'], $userId, $name);
    } elseif ($hit['kind'] === 'dispatch') {
        $name = (string) dbFetchValue("SELECT name FROM users WHERE id = ?", [$userId]);
        $error = advanceMissionDispatch($mission, $hit['id'], $userId, $name, 'arrive', ARRIVAL_AUTO_VIA);
        $recorded = $error === null && (int) dbFetchValue(
            "SELECT arrived_by FROM mission_dispatch_progress WHERE dispatch_id = ? AND scope_key = ?",
            [$hit['id'], dispatchProgressScopeKey($teamId, $userId)]
        ) === $userId;
    } else {
        $wp = loadWaypointForAction($hit['id'], $missionId, $userId);
        // The same gates the phone's «Έφτασα» applies (arriveFromPrompt()).
        if (!$wp || $wp['route_cancelled_at'] || $wp['route_completed_at'] || !$wp['is_route_member']
            || $wp['completed_at'] || $wp['skipped_at'] || $wp['arrived_at']) {
            return;
        }
        $now = date('Y-m-d H:i:s');
        $recorded = recordRouteWaypointArrival($mission, $wp, $userId, $lat, $lng, $accuracy, $now, $now, 0, ARRIVAL_AUTO_VIA);
    }
    if ($recorded) {
        notifyAutoArrival($missionId, $userId, $hit);
    }
}

/**
 * «Έφτασες στο …» — to the one person whose fix recorded the arrival. A notice
 * in the order popup (popupInfo), and alarmStyle 'speak': the page reads the
 * message aloud, the way it reads a voice announcement, because someone who
 * has just stopped the car is not looking at the phone. bannerMission makes it
 * an order-class alert on the Android app too.
 */
function notifyAutoArrival(int $missionId, int $userId, array $hit): void {
    $lang = getUserLanguage($userId);
    $label = trim((string) ($hit['label'] ?? ''));
    if ($hit['kind'] === 'sector') {
        // Labels are stored as «Τομέας Ε» already; the sentence says "sector".
        $short = trim((string) preg_replace('/^(τομέας|sector)\s+/iu', '', $label));
        $message = t('arrival.auto_sector', ['label' => $short !== '' ? $short : $label], $lang);
    } elseif ($hit['kind'] === 'waypoint') {
        $message = t('arrival.auto_waypoint', [
            'seq' => $hit['seq'],
            'route' => trim((string) ($hit['routeTitle'] ?? '')) ?: t('route.default_title', [], $lang),
        ], $lang);
    } elseif ($hit['area']) {
        $message = $label !== '' ? t('arrival.auto_area', ['label' => $label], $lang) : t('arrival.auto_area_nolabel', [], $lang);
    } else {
        $message = $label !== '' ? t('arrival.auto_point', ['label' => $label], $lang) : t('arrival.auto_point_nolabel', [], $lang);
    }
    sendNotification($userId, t('arrival.auto_title', [], $lang), $message, 'success', '', [
        'url' => rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId,
        'tag' => 'arrived-' . $hit['kind'] . '-' . $hit['id'],
        'bannerMission' => $missionId,
        'popupInfo' => 'mission_arrived_auto',
        'alarmStyle' => 'speak',
    ]);
}

/**
 * Whether an arrival question still has anything to ask: the team has not
 * arrived at that dispatch, or at that route point, and the route is still
 * running. $ref is a notificationPopupRef() of kind 'arrive'.
 */
function arrivalPromptStillOpen(array $ref, int $userId): bool {
    if ($ref['target'] === 'waypoint') {
        $row = dbFetchOne(
            "SELECT p.arrived_at, p.completed_at, p.skipped_at, r.completed_at AS route_completed_at, r.cancelled_at AS route_cancelled_at
               FROM mission_route_waypoints w
               JOIN mission_routes r ON r.id = w.route_id
               LEFT JOIN mission_route_progress p ON p.waypoint_id = w.id
              WHERE w.id = ?",
            [$ref['id']]
        );
        return $row && !$row['arrived_at'] && !$row['completed_at'] && !$row['skipped_at']
            && !$row['route_completed_at'] && !$row['route_cancelled_at'];
    }
    $missionId = (int) dbFetchValue("SELECT mission_id FROM mission_dispatch_points WHERE id = ?", [$ref['id']]);
    if (!$missionId) {
        return false;
    }
    $teamId = getUserTeamIdForMission($missionId, $userId);
    $progress = dbFetchOne(
        "SELECT arrived_at, completed_at FROM mission_dispatch_progress WHERE dispatch_id = ? AND scope_key = ?",
        [$ref['id'], dispatchProgressScopeKey($teamId, $userId)]
    );
    if ($progress && ($progress['arrived_at'] || $progress['completed_at'])) {
        return false;
    }
    return !dbFetchValue(
        $teamId
            ? "SELECT COUNT(*) FROM mission_dispatch_acks WHERE dispatch_id = ? AND team_id = ?"
            : "SELECT COUNT(*) FROM mission_dispatch_acks WHERE dispatch_id = ? AND user_id = ? AND team_id IS NULL",
        [$ref['id'], $teamId ?: $userId]
    );
}

/**
 * The «Έφτασες;» notification itself, to the one person it is about. Carries
 * bannerMission, so it is an order-class alert everywhere: the page opens it
 * as a popup and the Android app rings it on the «Εντολές» channel, with the
 * alarm-strength buzz — somebody who has just arrived has the phone in a
 * pocket. arriveDispatchId / arriveWaypointId is what notificationPopupRef()
 * reads.
 */
function notifyArrivalPrompt(int $missionId, int $userId, array $hit): void {
    $lang = getUserLanguage($userId);
    $label = trim((string) ($hit['label'] ?? ''));
    if ($hit['kind'] === 'waypoint') {
        $message = t('arrival.prompt_waypoint', [
            'm' => $hit['distance'], 'seq' => $hit['seq'],
            'route' => trim((string) ($hit['routeTitle'] ?? '')) ?: t('route.default_title', [], $lang),
        ], $lang);
    } elseif ($hit['area']) {
        $message = $label !== '' ? t('arrival.prompt_area', ['label' => $label], $lang) : t('arrival.prompt_area_nolabel', [], $lang);
    } else {
        $message = $label !== ''
            ? t('arrival.prompt_point', ['m' => $hit['distance'], 'label' => $label], $lang)
            : t('arrival.prompt_point_nolabel', ['m' => $hit['distance']], $lang);
    }
    $pushData = [
        'url' => rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId,
        'tag' => 'arrival-' . $hit['kind'] . '-' . $hit['id'],
        'bannerMission' => $missionId,
    ];
    if ($hit['kind'] === 'waypoint') {
        $pushData['arriveWaypointId'] = $hit['id'];
        $pushData['arriveRouteId'] = $hit['routeId'];
    } else {
        $pushData['arriveDispatchId'] = $hit['id'];
    }
    sendNotification($userId, t('arrival.prompt_title', [], $lang), $message, 'info', '', $pushData);
}

/**
 * Alerts BOTH sides of a restricted-area breach — deliberately two separate
 * sendNotification() calls, not one. getMissionCommandStaffIds() excludes
 * whoever is passed as its own $excludeUserId (that's how notifyVolunteerGpsPing
 * avoids notifying someone about their own ping), so it only ever reaches the
 * *other* party; the breaching volunteer themselves needs their own explicit
 * call, which no existing helper does today.
 */
function notifyRestrictedAreaBreach(int $missionId, int $userId, ?int $teamId, string $areaLabel): void {
    $mission = dbFetchOne("SELECT title, responsible_user_id FROM missions WHERE id = ?", [$missionId]);
    if (!$mission) {
        return;
    }
    $user = dbFetchOne("SELECT name FROM users WHERE id = ?", [$userId]);
    $team = $teamId ? dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$teamId]) : null;
    $teamLabelStr = $team ? teamLabel($team['codename'], $team['team_number']) : t('history.no_team_capitalized');

    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $pushData = [
        'url' => $warRoomUrl,
        'tag' => 'restricted-area-mission-' . $missionId,
        'bannerMission' => $missionId,
    ];

    // The volunteer themselves.
    sendNotification(
        $userId,
        t('restricted_area.notify_title_self'),
        t('restricted_area.notify_message_self', ['area' => $areaLabel]),
        'danger', 'mission_restricted_area_breach', $pushData
    );

    // Command staff (excludes the volunteer above — same helper every other
    // admin-facing War Room alert uses).
    $responsibleUserId = $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null;
    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $userId);
    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        sendNotification(
            $recipientId,
            t('restricted_area.notify_title_admin', ['mission' => $mission['title']], $lang),
            t('restricted_area.notify_message_admin', ['team' => $teamLabelStr, 'name' => $user['name'] ?? '', 'area' => $areaLabel], $lang),
            'danger', 'mission_restricted_area_breach', $pushData
        );
    }
}

/**
 * War Room: every active System Administrator, minus $excludeUserId. This is
 * the "sees/hears absolutely everything happening in every Action Room" tier
 * — deliberately narrower than getMissionCommandStaffIds() (department admins
 * + this mission's shift leaders, used for routine "FYI" pings elsewhere) and
 * deliberately mission-independent: a system admin is looped in on a
 * mission's admin-to-user alerts even without being that mission's own
 * responsible_user_id or an approved participant on it, since they may just
 * be watching the Action Room without being on its roster.
 */
function getSystemAdminIds(int $excludeUserId = 0): array {
    $rows = dbFetchAll("SELECT id FROM users WHERE role = ? AND is_active = 1", [ROLE_SYSTEM_ADMIN]);
    return array_values(array_diff(array_map('intval', array_column($rows, 'id')), [$excludeUserId]));
}

/**
 * War Room: capped, human-readable name list for an admin FYI message
 * ("Maria, Giorgos, Nikos +3 ακόμη") — who a targeted order/dispatch actually
 * went to, shown to a system admin who wasn't one of them.
 */
function formatAdminFyiRecipientList(array $names, string $lang): string {
    $names = array_values(array_filter($names, fn($n) => $n !== null && $n !== ''));
    if (empty($names)) return '';
    if (count($names) <= 3) return implode(', ', $names);
    return implode(', ', array_slice($names, 0, 3)) . ' ' . t('common.and_n_more', ['n' => count($names) - 3], $lang);
}

/**
 * War Room: persist a trackable order (mission_orders + one mission_order_recipients
 * row per recipient, snapshotting each recipient's team) then notify them, threading
 * orderId into the pushData so the alert banner can offer an "Ελήφθη" button. Shared
 * by request_location/request_photo/request_video/task (war-room.php), the Route
 * Order composer (mission-route.php), and the battery-charge alert
 * (mission-battery-alert.php) — the only difference between them is order_type +
 * notification copy. Lives here (not war-room.php, where it was first written)
 * specifically so a standalone endpoint like mission-route.php — which only
 * requires bootstrap.php, never war-room.php itself — can call it too.
 *
 * $recipientIds get the real banner + alert sound + orderId (the "Ελήφθη"
 * button) — same "a targeted order shouldn't sound an alarm for people it
 * wasn't sent to" rule already applied to team-targeted dispatch
 * (mission-dispatch.php's create action, v3.153.18). An earlier version also
 * broadcast a quieter FYI banner to every other *approved participant*;
 * removed per explicit request (v3.165.1), no replacement — that part stays
 * gone. But v3.165.1 went one step too far and also silenced every *other
 * System Administrator* watching a different browser tab/session — every
 * such admin now still gets the identical banner+sound alert too, worded as
 * a third-person FYI naming the real recipient(s) instead of the 2nd-person
 * "you" text meant for them, and with no orderId (a bystander admin has no
 * mission_order_recipients row, so no "Ελήφθη" button — mission-order.php's
 * acknowledge action would just reject it as "not your request" anyway).
 */
function createMissionOrderAndNotify(
    int $missionId, string $missionTitle, string $orderType, int $createdBy, array $recipientIds,
    string $titleKey, array $titleVars, ?string $rawMessage, string $messageKey, array $messageVars,
    ?string $taskText = null, ?string $alarmStyle = null
): int {
    $orderId = dbInsert(
        "INSERT INTO mission_orders (mission_id, order_type, task_text, created_by, created_at) VALUES (?, ?, ?, ?, NOW())",
        [$missionId, $orderType, $taskText, $createdBy]
    );

    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $recipientLangs = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $recipientLangs[$recipientId] ?? DEFAULT_LANGUAGE;
        $teamId = getUserTeamIdForMission($missionId, $recipientId);
        dbInsert(
            "INSERT INTO mission_order_recipients (order_id, user_id, team_id) VALUES (?, ?, ?)",
            [$orderId, $recipientId, $teamId]
        );
        // Free-form task/broadcast text ($rawMessage) is never translated — it's
        // exactly what the admin typed, per the "free text stays as typed" rule.
        $message = $rawMessage ?? t($messageKey, $messageVars, $lang);
        $pushData = [
            'url' => $warRoomUrl,
            'tag' => $orderType . '-request-mission-' . $missionId,
            'vibrate' => [300, 100, 300, 100, 500],
            'bannerMission' => $missionId,
            'orderId' => (int) $orderId,
        ];
        if ($alarmStyle) {
            $pushData['alarmStyle'] = $alarmStyle;
        }
        sendNotification($recipientId, t($titleKey, $titleVars, $lang), $message, 'warning', '', $pushData);
    }

    static $adminFyiKeys = [
        'location'       => 'order.location.admin_fyi',
        'photo'          => 'order.photo.admin_fyi',
        'video'          => 'order.video.admin_fyi',
        'task'           => 'order.task.admin_fyi',
        'message'        => 'global_message.admin_fyi',
        'return_to_base' => 'end_mission_broadcast.admin_fyi',
        'route'          => 'order.route.admin_fyi',
        'charge_phone'   => 'order.charge_phone.admin_fyi',
        'live'           => 'order.live.admin_fyi',
        'speak'          => 'order.speak.admin_fyi',
        'live_drone'     => 'order.live_drone.admin_fyi',
    ];
    $fyiKey = $adminFyiKeys[$orderType] ?? null;
    $adminBystanderIds = $fyiKey ? array_values(array_diff(getSystemAdminIds($createdBy), $recipientIds)) : [];
    // An empty $recipientIds is a real case, not a defensive hypothetical: the
    // Action Room's global broadcast sends to the mission's approved volunteers
    // minus the sender, so it comes out empty on a mission with no approved
    // volunteers yet, or where the sender is the only one. That crashed the
    // whole request — the name lookup below built "id IN ()", which is a SQL
    // syntax error — and it crashed precisely BECAUSE the list was empty, since
    // array_diff() then returns every admin and lands us in here.
    //
    // Skipping is also the right answer on its own terms: this FYI exists to
    // tell the other admins who was just messaged, and there is no one to name.
    // The order itself is still created and still audited; only this courtesy
    // notification is dropped.
    if ($adminBystanderIds && $recipientIds) {
        $actorName = (string) dbFetchValue("SELECT name FROM users WHERE id = ?", [$createdBy]);
        $recipientNamePlaceholders = implode(',', array_fill(0, count($recipientIds), '?'));
        $recipientNames = array_column(
            dbFetchAll("SELECT name FROM users WHERE id IN ($recipientNamePlaceholders)", $recipientIds),
            'name'
        );
        $fyiLangs = getUserLanguages($adminBystanderIds);
        foreach ($adminBystanderIds as $adminId) {
            $lang = $fyiLangs[$adminId] ?? DEFAULT_LANGUAGE;
            $fyiMessage = t($fyiKey, [
                'actor'      => $actorName,
                'recipients' => formatAdminFyiRecipientList($recipientNames, $lang),
                'mission'    => $missionTitle,
                'text'       => $rawMessage ?? '',
            ], $lang);
            // No 'bannerMission', so no scrolling row — deliberately unlike
            // the recipients' own notification above, which keeps it.
            //
            // A bystander admin was getting BOTH a marquee saying "Χ ζήτησε
            // στίγμα από Ψ" and, from the same order, an acknowledgement card
            // naming those same people with a box each. Two announcements of
            // one event, and the marquee was the weaker of the two: it names
            // the recipients once and then expires, while the card names them
            // and then goes on to answer whether they replied.
            //
            // The recipients must keep theirs. For them the marquee is not a
            // notice about someone else's order, it IS the order — and it is
            // where the «Ελήφθη» button lives.
            $fyiPushData = [
                'url' => $warRoomUrl,
                'tag' => $orderType . '-request-mission-' . $missionId,
            ];
            if ($alarmStyle) {
                $fyiPushData['alarmStyle'] = $alarmStyle;
            }
            sendNotification($adminId, t($titleKey, $titleVars, $lang), $fyiMessage, 'info', '', $fyiPushData);
        }
    }

    return (int) $orderId;
}

/** user ids currently tagged drone_pilot_id on any team of this mission — the request card's pre-filter. */
function missionDroneTeamPilotIds(int $missionId): array {
    return array_map('intval', array_column(
        dbFetchAll("SELECT DISTINCT drone_pilot_id FROM mission_teams WHERE mission_id = ? AND drone_pilot_id IS NOT NULL", [$missionId]),
        'drone_pilot_id'
    ));
}

/**
 * Pings a pilot to start a drone's live feed. There is no "accept" for a
 * drone the way there is for a phone — the pilot's only action is physical
 * (fly, open DJI GO 4, toggle Live Broadcast) — so this only creates the
 * order + a 'requested' row; mission-live-webhook.php's
 * handleDroneLiveWebhookEvent() is the only thing that ever moves it to
 * 'live'. Closes any prior non-ended session for the SAME drone first,
 * mirroring the "only one live session" rule war-room.php already applies
 * to phone requests (see its request_live action) — but ONLY when that prior
 * session is still 'requested' (a stale, never-answered request). Unlike the
 * phone flow, a drone's RTMP feed that is already 'live' keeps streaming with
 * no accept step and no new track_published ever firing again, so ending it
 * here would drop the Action Room tile back to "waiting for pilot" while
 * video is still actually flowing — and nothing would ever flip it back to
 * 'live' short of the pilot manually restarting DJI GO 4's Live Broadcast.
 * A drone that is already live has nothing new to request.
 *
 * @return array{ok:bool,error?:string,already_live?:bool}
 */
function createDroneLiveRequest(array $mission, int $byUserId, int $droneId, int $pilotUserId): array {
    $missionId = (int) $mission['id'];

    $existing = dbFetchOne(
        "SELECT id, status FROM drone_live_sessions WHERE drone_id = ? AND status <> 'ended' ORDER BY id DESC LIMIT 1",
        [$droneId]
    );
    if ($existing && $existing['status'] === 'live') {
        return ['ok' => true, 'already_live' => true];
    }

    $isActiveParticipant = (bool) dbFetchValue(
        "SELECT COUNT(*) FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?
           AND s.start_time <= NOW() AND s.end_time > NOW()",
        [$missionId, $pilotUserId, PARTICIPATION_APPROVED]
    );
    if (!$isActiveParticipant) {
        return ['ok' => false, 'error' => t('live.not_active_participant')];
    }

    $orderId = createMissionOrderAndNotify(
        $missionId, (string) $mission['title'], 'live_drone', $byUserId, [$pilotUserId],
        'order.live_drone.title', [], null, 'order.live_drone.message', ['mission' => (string) $mission['title']]
    );

    dbExecute(
        "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'command'
         WHERE drone_id = ? AND status <> 'ended'",
        [$droneId]
    );
    dbInsert(
        "INSERT INTO drone_live_sessions (drone_id, requested_for_mission_id, pilot_user_id, order_id, status, created_at)
         VALUES (?, ?, ?, ?, 'requested', NOW())",
        [$droneId, $missionId, $pilotUserId, $orderId]
    );
    logAudit('request_drone_live', 'drones', $droneId, null, ['mission_id' => $missionId, 'pilot_user_id' => $pilotUserId]);
    return ['ok' => true];
}

/** The longest text a task, a spoken announcement or a broadcast message may carry (about forty seconds of Greek read aloud). */
const MISSION_GENERAL_ORDER_TEXT_MAX = 500;

/** What a coordinator typed for a general order: trimmed and cut to MISSION_GENERAL_ORDER_TEXT_MAX characters. */
function missionGeneralOrderText(string $raw): string {
    return mb_substr(trim($raw), 0, MISSION_GENERAL_ORDER_TEXT_MAX);
}

/**
 * The GENERAL ORDERS (v3.457.0): the orders a coordinator sends to people rather than to a place - a request for a
 * location, a photo or a video, a task, a spoken announcement, a broadcast message. They were six near-identical
 * blocks in war-room.php; all that differs between them is data, so it is here once and both the Action Room's own
 * buttons and a scenario's play (includes/functions-scenario.php) send through sendMissionGeneralOrder().
 *   title_key / message_key : the notification copy (`text` types carry the typed words instead of a message_key)
 *   text                    : the order carries words the coordinator typed
 *   empty_key               : the warning when those words are empty (null: no words)
 *   alarm                   : the banner's alarmStyle ('speak' makes the phone read it out)
 *   audit / audit_text      : the audit action, and the audit key the words are written under
 * 'live' (it opens a stream row of its own) and 'return_to_base' (the end-of-operation siren) are deliberately not
 * general orders and are sent by their own handlers. Null for any other type.
 */
function missionGeneralOrderSpec(string $type): ?array {
    static $specs = [
        'location' => ['title_key' => 'order.location.title', 'message_key' => 'order.location.message', 'text' => false, 'empty_key' => null, 'alarm' => null, 'audit' => 'request_mission_location', 'audit_text' => null],
        'photo'    => ['title_key' => 'order.photo.title', 'message_key' => 'order.photo.message', 'text' => false, 'empty_key' => null, 'alarm' => null, 'audit' => 'request_mission_photo', 'audit_text' => null],
        'video'    => ['title_key' => 'order.video.title', 'message_key' => 'order.video.message', 'text' => false, 'empty_key' => null, 'alarm' => null, 'audit' => 'request_mission_video', 'audit_text' => null],
        'task'     => ['title_key' => 'order.task.title', 'message_key' => '', 'text' => true, 'empty_key' => 'order.task.empty_warning', 'alarm' => null, 'audit' => 'request_mission_task', 'audit_text' => 'task_text'],
        'speak'    => ['title_key' => 'order.speak.title', 'message_key' => '', 'text' => true, 'empty_key' => 'order.speak.empty_warning', 'alarm' => 'speak', 'audit' => 'request_mission_speak', 'audit_text' => 'speak_text'],
        'message'  => ['title_key' => 'global_message.title', 'message_key' => '', 'text' => true, 'empty_key' => 'global_message.empty_warning', 'alarm' => null, 'audit' => 'global_message_war_room', 'audit_text' => 'message'],
    ];
    return $specs[$type] ?? null;
}

/**
 * Sends a general order to $recipientIds (already chosen by the caller) and writes the audit entry: the one place
 * the six order types become a mission_orders row, its recipients and their notifications. $text is what the
 * coordinator typed (already through missionGeneralOrderText()); only a broadcast message may be empty, when it
 * carries a photo instead (the recipients then read the photo-only line). $auditExtra is added to a message's audit
 * data (the handler says whether a photo went with it). Returns ['order_id' => n, 'count' => recipients].
 * Throws InvalidArgumentException for a type that is not a general order.
 */
function sendMissionGeneralOrder(array $mission, int $userId, string $type, array $recipientIds, string $text = '', array $auditExtra = []): array {
    $spec = missionGeneralOrderSpec($type);
    if ($spec === null) {
        throw new InvalidArgumentException('Not a general order: ' . $type);
    }
    $missionId = (int) $mission['id'];
    $missionTitle = (string) $mission['title'];
    if ($spec['text']) {
        $orderId = createMissionOrderAndNotify(
            $missionId, $missionTitle, $type, $userId, $recipientIds,
            $spec['title_key'], ['mission' => $missionTitle], ($type === 'message' && $text === '') ? t('global_message.photo_only_text') : $text, '', [],
            $text !== '' ? $text : null, $spec['alarm']
        );
        $audit = $type === 'message'
            ? ['message' => $text] + $auditExtra
            : ['recipient_ids' => $recipientIds, $spec['audit_text'] => $text];
    } else {
        $orderId = createMissionOrderAndNotify(
            $missionId, $missionTitle, $type, $userId, $recipientIds,
            $spec['title_key'], [], null, $spec['message_key'], ['mission' => $missionTitle]
        );
        $audit = ['recipient_ids' => $recipientIds];
    }
    logAudit($spec['audit'], 'missions', $missionId, null, $audit);
    return ['order_id' => $orderId, 'count' => count($recipientIds)];
}

/**
 * Guest Mission Debrief: one-time invite to every guest approved-participant
 * of $missionId who doesn't already have a mission_guest_debriefs row for it.
 * Call this from every place a mission's status first enters {CLOSED,
 * COMPLETED} (see call sites in mission-view.php/war-room.php/
 * ops-dashboard.php/dashboard.php) — the NOT EXISTS guard means calling it
 * again for an already-notified/already-submitted guest is always a no-op,
 * so callers don't need to track "have I already invited this guest" state
 * themselves (this also absorbs the case where an admin manually reopens a
 * CLOSED mission back to OPEN via mission-form.php and re-closes it later).
 */
function notifyGuestsMissionDebriefEligible(int $missionId): void {
    $mission = dbFetchOne("SELECT title FROM missions WHERE id = ?", [$missionId]);
    if (!$mission) return;

    $guestIds = array_column(dbFetchAll(
        "SELECT DISTINCT u.id
         FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         JOIN users u ON u.id = pr.volunteer_id
         WHERE s.mission_id = ? AND pr.status = ? AND u.is_external = 1
           -- A mission visitor is is_external too, but mission-guest-debrief.php
           -- is not on their allow-list and bootstrap.php soft-deletes the
           -- account as soon as the mission stops being open — the invite would
           -- be a link they can never open.
           AND u.is_mission_visitor = 0
           AND NOT EXISTS (
               SELECT 1 FROM mission_guest_debriefs mgd
               WHERE mgd.mission_id = ? AND mgd.user_id = u.id
           )",
        [$missionId, PARTICIPATION_APPROVED, $missionId]
    ), 'id');
    if (empty($guestIds)) return;

    $url = rtrim(BASE_URL, '/') . '/mission-guest-debrief.php?mission_id=' . $missionId;
    $langByUserId = getUserLanguages($guestIds);
    foreach ($guestIds as $guestId) {
        $lang = $langByUserId[$guestId] ?? DEFAULT_LANGUAGE;
        sendNotification(
            (int) $guestId,
            t('notif.guest_debrief_invite_title', [], $lang),
            t('notif.guest_debrief_invite_message', ['mission' => $mission['title']], $lang),
            'info',
            'mission_guest_debrief_invite',
            ['url' => $url]
        );
    }
}

/**
 * Guest Mission Debrief: quiet FYI to command staff when a guest submits
 * their own feedback. Mirrors notifyPhotoReceived()'s (mission-photo.php)
 * recipient-resolution shape.
 */
function notifyCommandStaffGuestDebriefSubmitted(int $missionId, ?int $responsibleUserId, int $guestId, string $guestName, string $missionTitle): void {
    $recipientIds = getMissionCommandStaffIds($missionId, $responsibleUserId, $guestId);
    if (empty($recipientIds)) return;

    $url = rtrim(BASE_URL, '/') . '/mission-debrief.php?id=' . $missionId;
    $langByUserId = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
        sendNotification(
            $recipientId,
            t('notif.guest_debrief_submitted_title', [], $lang),
            t('notif.guest_debrief_submitted_message', ['name' => $guestName, 'mission' => $missionTitle], $lang),
            'info',
            'mission_guest_debrief_submitted',
            ['url' => $url]
        );
    }
}

/**
 * War Room: unresolved shortage reports for the admin "Αναφορές Έλλειψης" card.
 * Caller MUST gate this behind $canManageWarRoom before calling — titles,
 * descriptions and reporter identity are sensitive, this function has no
 * built-in permission check of its own.
 */
function loadUnresolvedShortageReportsForMission(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT r.id, r.shortage_type, r.severity, r.title, r.description, r.created_at, r.acknowledged_at,
                r.team_id, r.reporter_id, u.name AS reporter_name, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                mt.codename, mt.team_number
         FROM mission_shortage_reports r
         JOIN users u ON u.id = r.reporter_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN mission_teams mt ON mt.id = r.team_id
         WHERE r.mission_id = ? AND r.resolved_at IS NULL AND r.not_resolved_at IS NULL
         ORDER BY FIELD(r.severity, 'critical', 'high', 'medium', 'low'), r.created_at ASC",
        [$missionId]
    );

    return array_map(function ($row) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        return [
            'id'                 => (int) $row['id'],
            'type_label'         => shortageTypeLabel($row['shortage_type']),
            'severity'           => $row['severity'],
            'severity_label'     => shortageSeverityLabel($row['severity']),
            'title'              => $row['title'],
            'description'        => $row['description'],
            'reporter_name'      => $row['reporter_name'],
            'user_id'            => (int) $row['reporter_id'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized'),
            'created_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'acknowledged_at'    => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
        ];
    }, $rows);
}

/**
 * Privacy redaction agreed with the mission owner for patient PII wherever it
 * isn't reporting/resolving command staff looking (live panel for regular
 * participants, PDF report, mission-stats). Name keeps the surname in full and
 * initials the given name(s); phone keeps only the last 4 digits. Deliberately
 * simple/pure (no DB, no unknown-patient check) — callers decide when to call
 * these vs. show the raw value.
 */
function maskPatientName(string $name): string {
    $name = trim($name);
    if ($name === '') return '';
    $parts = preg_split('/\s+/', $name);
    $surname = array_pop($parts);
    if (empty($parts)) {
        return mb_substr($surname, 0, 1) . '.';
    }
    $initials = implode(' ', array_map(fn($p) => mb_substr($p, 0, 1) . '.', $parts));
    return $initials . ' ' . $surname;
}

function maskPatientPhone(string $phone): string {
    $digits = preg_replace('/\D+/', '', $phone);
    $len = mb_strlen($digits);
    if ($len <= 4) return str_repeat('*', $len);
    $visible = mb_substr($digits, -4);
    $maskedCount = $len - 4;
    $groups = [];
    for ($i = 0; $i < $maskedCount; $i += 3) {
        $groups[] = str_repeat('*', min(3, $maskedCount - $i));
    }
    return implode(' ', $groups) . ' ' . $visible;
}

/**
 * Stores an incident report and alerts command staff. One implementation for
 * the volunteer's field form (war-room.php, action report_incident) and for
 * command's «Νέο συμβάν εδώ» on the live map (mission-incident.php, action
 * report), which posts the clicked point instead of the reporter's own GPS.
 * $in holds the form's raw fields. Returns ['ok' => true, 'id' => …], or
 * ['ok' => false, 'level' => 'error'|'warning', 'error' => …].
 *
 * A report written by command staff is stored already seen: they wrote it,
 * and «Είδα» on it would be a step that tells nobody anything.
 */
function reportMissionIncident(array $mission, array $user, array $in, bool $byCommand): array {
    $missionId = (int) $mission['id'];
    $field = fn(string $key) => trim((string) ($in[$key] ?? ''));
    $incidentType = $field('incident_type');
    $severity = $field('severity');
    $isUnknownPatient = $field('is_unknown_patient') === '1';
    $patientName = $isUnknownPatient ? '' : mb_substr($field('patient_name'), 0, 255);
    $estimatedAge = mb_substr($field('estimated_age'), 0, 50);
    $gender = $field('gender');
    $phone = $isUnknownPatient ? '' : mb_substr($field('phone'), 0, 30);
    $notes = mb_substr($field('notes'), 0, 2000);
    $lat = is_numeric($field('lat')) ? (float) $field('lat') : null;
    $lng = is_numeric($field('lng')) ? (float) $field('lng') : null;
    if ($lat === null || $lng === null) { $lat = null; $lng = null; }
    // The map form sends no accuracy: its point was placed, not measured.
    $accuracy = parseAccuracyMeters($field('accuracy'), $lat);

    if (!in_array($incidentType, array_keys(INCIDENT_TYPE_LABELS), true)
        || !in_array($severity, ['low', 'medium', 'high', 'critical'], true)
        || ($gender !== '' && !in_array($gender, array_keys(INCIDENT_GENDER_LABELS), true))) {
        return ['ok' => false, 'level' => 'error', 'error' => t('incident.invalid_fields')];
    }
    if (!$isUnknownPatient && $patientName === '') {
        return ['ok' => false, 'level' => 'warning', 'error' => t('incident.missing_fields')];
    }

    $userId = (int) $user['id'];
    $teamId = getUserTeamIdForMission($missionId, $userId);
    $incidentId = (int) dbInsert(
        "INSERT INTO mission_incidents
            (mission_id, reporter_id, team_id, lat, lng, accuracy_m, incident_type, severity,
             is_unknown_patient, patient_name, estimated_age, gender, phone, notes,
             acknowledged_at, acknowledged_by, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, " . ($byCommand ? 'NOW()' : 'NULL') . ", ?, NOW())",
        [
            $missionId, $userId, $teamId, $lat, $lng, $accuracy, $incidentType, $severity,
            $isUnknownPatient ? 1 : 0, $patientName ?: null, $estimatedAge ?: null,
            $gender ?: null, $phone ?: null, $notes ?: null, $byCommand ? $userId : null,
        ]
    );
    logAudit('report_mission_incident', 'mission_incidents', $incidentId, null, ['mission_id' => $missionId, 'severity' => $severity]);

    $recipientIds = getMissionCommandStaffIds($missionId, $mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId);
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $langs = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langs[$recipientId] ?? DEFAULT_LANGUAGE;
        $notifTitle = t('incident.notify_title', ['mission' => $mission['title']], $lang);
        $notifMessage = t('incident.notify_message', [
            'name' => h($user['name']),
            'type' => incidentTypeLabel($incidentType, $lang),
            'severity' => incidentSeverityLabel($severity, $lang),
        ], $lang);
        $pushData = ['url' => $warRoomUrl, 'tag' => 'incident-report-mission-' . $missionId, 'bannerMission' => $missionId, 'vibrate' => [300, 100, 300, 100, 500]];
        // Always mandatory (empty code, same as orders/SOS/needs_help) — a
        // person needing help can never be silently muted by an admin's
        // own notification preference, unlike shortage's low/medium tier.
        sendNotification($recipientId, $notifTitle, $notifMessage, 'danger', '', $pushData);
    }
    return ['ok' => true, 'id' => $incidentId];
}

/**
 * The incident row mission-incident.php and mission-dispatch.php act on, with
 * what its notifications need. Null if it is not this mission's.
 */
function loadIncidentForAction(int $incidentId, ?int $missionId = null): ?array {
    $row = dbFetchOne(
        "SELECT i.id, i.mission_id, i.reporter_id, i.team_id, i.incident_type, i.severity, i.acknowledged_at, i.resolved_at,
                i.outcome, i.outcome_location, i.outcome_note,
                m.title AS mission_title, m.responsible_user_id, mt.codename, mt.team_number
         FROM mission_incidents i
         JOIN missions m ON m.id = i.mission_id
         LEFT JOIN mission_teams mt ON mt.id = i.team_id
         WHERE i.id = ?",
        [$incidentId]
    );
    if (!$row || ($missionId !== null && (int) $row['mission_id'] !== $missionId)) {
        return null;
    }
    return $row;
}

/**
 * Who hears command's answer to a shortage or incident report: the reporter's
 * team as it was when they filed, AND the reporter. The reporter used to be
 * counted only when the report had no team, so a reporter who had since been
 * moved to another team or taken out of theirs - which happens all the time in
 * a live Action Room - was the one person NOT told that their own report was
 * answered, while their old teammates were. Excludes whoever is acting (they
 * know) and anyone in $alreadyTold (they got a message about this already).
 */
function reportAnswerRecipientIds(?int $teamId, int $reporterId, int $actingUserId, array $alreadyTold = []): array {
    $recipientIds = [$reporterId];
    if ($teamId) {
        $recipientIds = array_merge($recipientIds, array_map('intval', array_column(
            dbFetchAll("SELECT user_id FROM mission_team_members WHERE team_id = ?", [$teamId]),
            'user_id'
        )));
    }
    return array_values(array_unique(array_diff($recipientIds, [$actingUserId], array_map('intval', $alreadyTold))));
}

/**
 * Whoever the report concerns, when command acts on it: the reporter and their
 * team (reportAnswerRecipientIds()) — same recipient resolution as
 * mission-shortage.php's notifyShortageAffectedUsers(). Moved here from
 * mission-incident.php (v3.344.0) so that sending a team to an incident can
 * mark it seen the same way «Είδα» does.
 *
 * Closing it also tells the outcome and command's comment, in each person's own
 * language: $incident carries 'outcome', 'outcome_location' and 'outcome_note'.
 */
function notifyIncidentAffectedUsers(array $incident, string $titleKey, string $messageKey, string $notifCode, int $actingUserId, array $alreadyTold = []): void {
    $recipientIds = reportAnswerRecipientIds(
        $incident['team_id'] ? (int) $incident['team_id'] : null, (int) $incident['reporter_id'], $actingUserId, $alreadyTold
    );
    if (!$recipientIds) {
        return;
    }

    $teamLabel = $incident['team_id'] ? teamLabel($incident['codename'], $incident['team_number']) : t('history.no_team_capitalized');
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $incident['mission_id'];
    $langs = getUserLanguages($recipientIds);
    $note = trim((string) ($incident['outcome_note'] ?? ''));
    foreach ($recipientIds as $recipientId) {
        $lang = $langs[$recipientId] ?? DEFAULT_LANGUAGE;
        $notifTitle = t($titleKey, ['mission' => $incident['mission_title']], $lang);
        $notifMessage = t($messageKey, ['type' => incidentTypeLabel($incident['incident_type'], $lang), 'team' => $teamLabel], $lang);
        if ($notifCode === 'mission_incident_resolved') {
            if (!empty($incident['outcome'])) {
                $notifMessage .= ' ' . t('incident.outcome_suffix', ['outcome' => incidentOutcomeText($incident, $lang)], $lang);
            }
            // Free-form command note: shown exactly as typed, never translated.
            if ($note !== '') {
                $notifMessage .= ' ' . t('shortage.note_suffix', ['note' => $note], $lang);
            }
        }
        sendNotification($recipientId, $notifTitle, $notifMessage, 'success', $notifCode, [
            'url' => $warRoomUrl,
            'tag' => $notifCode . '-' . $incident['id'],
            'bannerMission' => $incident['mission_id'],
        ]);
    }
}

/**
 * «Είδα» on an incident, once. Sending a team to it says the same thing, so
 * mission-dispatch.php calls this too: a reporter should not wait for a
 * «seen» that never comes because command went straight to sending help.
 */
function markIncidentSeen(array $incident, int $userId): void {
    if ($incident['acknowledged_at']) {
        return;
    }
    $changed = dbExecute(
        "UPDATE mission_incidents SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ? AND acknowledged_at IS NULL",
        [$userId, (int) $incident['id']]
    );
    if ($changed > 0) {
        logAudit('acknowledge_mission_incident', 'mission_incidents', (int) $incident['id'], null, ['mission_id' => (int) $incident['mission_id']]);
        notifyIncidentAffectedUsers($incident, 'incident.seen_notify_title', 'incident.seen_notify_message', 'mission_incident_seen', $userId);
    }
}

/**
 * Tells the teams sent to an incident that command has closed it, with the
 * outcome — only people whose part is still under way (not completed, not
 * «Δεν μπορώ»), the same people a deleted dispatch would reach
 * (withdrawnDispatchLines()). The dispatch itself stays: the team still
 * presses «Ολοκληρώθηκε» when it is done there, and its times are the
 * incident's response record. Returns who was told.
 */
function notifyIncidentClosedToResponders(array $incident, int $actingUserId): array {
    $missionId = (int) $incident['mission_id'];
    $dispatchIds = array_map('intval', array_column(
        dbFetchAll("SELECT id FROM mission_dispatch_points WHERE mission_id = ? AND incident_id = ?", [$missionId, (int) $incident['id']]),
        'id'
    ));
    $recipientIds = array_map('intval', array_keys(withdrawnDispatchLines($missionId, $dispatchIds, $actingUserId)));
    if (!$recipientIds) {
        return [];
    }
    $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
    $langs = getUserLanguages($recipientIds);
    foreach ($recipientIds as $recipientId) {
        $lang = $langs[$recipientId] ?? DEFAULT_LANGUAGE;
        $outcome = incidentOutcomeText($incident, $lang);
        sendNotification((int) $recipientId,
            t('incident.closed_for_team_title', ['mission' => $incident['mission_title']], $lang),
            t('incident.closed_for_team_message', ['type' => incidentTypeLabel($incident['incident_type'], $lang), 'outcome' => $outcome], $lang),
            'info', 'mission_incident_resolved', [
                'url' => $warRoomUrl,
                'tag' => 'mission_incident_resolved-' . $incident['id'],
                'bannerMission' => $missionId,
                // A notice in the order popup («Κατάλαβα»), not a ticker line.
                'popupInfo' => 'mission_incident_closed',
            ]
        );
    }
    return $recipientIds;
}

/**
 * The teams sent to each of these incidents and how far each has got:
 * [incidentId => [line, …]], one line per team. A dispatch to one team is that
 * team's line from the moment it is sent; one to every team has a line for
 * each team that has moved or said «Δεν μπορώ», and a single «Όλες οι ομάδες»
 * line until then. Times are H:i; *_raw are the stored values, for the report.
 */
function loadIncidentResponders(int $missionId, array $incidentIds): array {
    $incidentIds = array_values(array_unique(array_filter(array_map('intval', $incidentIds))));
    if (!$incidentIds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($incidentIds), '?'));
    $rows = dbFetchAll(
        "SELECT d.id, d.incident_id, d.team_id, d.created_at, mt.codename, mt.team_number
         FROM mission_dispatch_points d
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         WHERE d.mission_id = ? AND d.incident_id IN ($placeholders)
         ORDER BY d.created_at, d.id",
        array_merge([$missionId], $incidentIds)
    );
    if (!$rows) {
        return [];
    }
    $progress = loadDispatchProgress(array_map('intval', array_column($rows, 'id')));
    $declines = loadActiveOrderDeclines($missionId);
    $hm = fn($ts) => $ts ? date('H:i', strtotime($ts)) : null;

    $out = [];
    foreach ($rows as $row) {
        $dispatchId = (int) $row['id'];
        $teamId = $row['team_id'] !== null ? (int) $row['team_id'] : null;
        $steps = $progress[$dispatchId] ?? [];
        $declined = $declines['dispatch:' . $dispatchId] ?? [];
        $line = fn(string $label, ?array $p, bool $isDeclined) => [
            'dispatch_id'  => $dispatchId,
            'label'        => $label,
            'sent'         => $hm($row['created_at']),
            'sent_raw'     => $row['created_at'],
            'departed'     => $p['departed'] ?? null,
            'arrived'      => $p['arrived'] ?? null,
            'arrived_raw'  => $p['arrived_raw'] ?? null,
            'completed'    => $p['completed'] ?? null,
            // What the team wrote on completing (v3.409.0), for command's card.
            'note'         => $p['note'] ?? null,
            'declined'     => $isDeclined,
        ];
        $lines = [];
        if ($teamId !== null) {
            $lines[] = $line(teamLabel($row['codename'], $row['team_number']), $steps['t' . $teamId] ?? null, isset($declined['t' . $teamId]));
        } else {
            foreach ($steps as $scope => $p) {
                $lines[] = $line($p['label'], $p, isset($declined[$scope]));
            }
            foreach ($declined as $scope => $dc) {
                if (!isset($steps[$scope])) {
                    $lines[] = $line($dc['team'] ?? ($dc['by'] ?? '—'), null, true);
                }
            }
            if (!$lines) {
                $lines[] = $line(t('common.all_teams'), null, false);
            }
        }
        foreach ($lines as $l) {
            $out[(int) $row['incident_id']][] = $l;
        }
    }
    return $out;
}

/**
 * War Room: open (unresolved) incidents for the mission, shaped for both
 * audiences from one query — $unmasked=true (command staff) gets the real
 * patient_name/phone/notes, $unmasked=false (any other approved participant)
 * gets maskPatientName()/maskPatientPhone() and notes stripped entirely (never
 * shown outside command staff, per the mission owner's privacy decision).
 * Mirrors loadUnresolvedShortageReportsForMission()'s shape/ordering.
 *
 * Since v3.344.0 one exception to the masking: a volunteer whose team was
 * sent to the incident ($viewerId's team, or a dispatch to every team) sees
 * the name and phone in full — they are going to that person and may need to
 * call them. Notes stay command-only regardless. Command staff also get
 * 'responders', every team sent to it and how far along each is.
 */
function loadUnresolvedIncidentsForMission(int $missionId, bool $unmasked, ?int $viewerId = null): array {
    $rows = dbFetchAll(
        "SELECT i.id, i.incident_type, i.severity, i.is_unknown_patient, i.patient_name,
                i.estimated_age, i.gender, i.phone, i.notes, i.team_id, i.lat, i.lng, i.accuracy_m,
                i.created_at, i.acknowledged_at,
                u.name AS reporter_name, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                mt.codename, mt.team_number
         FROM mission_incidents i
         JOIN users u ON u.id = i.reporter_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN mission_teams mt ON mt.id = i.team_id
         WHERE i.mission_id = ? AND i.resolved_at IS NULL
         ORDER BY FIELD(i.severity, 'critical', 'high', 'medium', 'low'), i.created_at ASC",
        [$missionId]
    );
    $ids = array_map('intval', array_column($rows, 'id'));
    $responders = ($unmasked && $ids) ? loadIncidentResponders($missionId, $ids) : [];
    $sentToViewer = [];
    if (!$unmasked && $viewerId && $ids) {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $viewerTeamId = getUserTeamIdForMission($missionId, $viewerId);
        foreach (dbFetchAll(
            "SELECT DISTINCT incident_id FROM mission_dispatch_points
             WHERE mission_id = ? AND incident_id IN ($placeholders) AND (team_id IS NULL OR team_id = ?)",
            array_merge([$missionId], $ids, [$viewerTeamId ?: 0])
        ) as $sent) {
            $sentToViewer[(int) $sent['incident_id']] = true;
        }
    }

    return array_map(function ($row) use ($unmasked, $responders, $sentToViewer) {
        $isUnknown = (bool) $row['is_unknown_patient'];
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        $showPatient = $unmasked || isset($sentToViewer[(int) $row['id']]);
        return [
            'id'                 => (int) $row['id'],
            'type_label'         => incidentTypeLabel($row['incident_type']),
            'severity'           => $row['severity'],
            'severity_label'     => incidentSeverityLabel($row['severity']),
            'is_unknown_patient' => $isUnknown,
            'patient_name'       => $isUnknown ? null : ($showPatient ? $row['patient_name'] : maskPatientName($row['patient_name'])),
            'estimated_age'      => $row['estimated_age'],
            'gender_label'       => $row['gender'] ? incidentGenderLabel($row['gender']) : null,
            'phone'              => $row['phone'] ? ($showPatient ? $row['phone'] : maskPatientPhone($row['phone'])) : null,
            'notes'              => $unmasked ? $row['notes'] : null,
            'responders'         => $responders[(int) $row['id']] ?? [],
            'reporter_name'      => $row['reporter_name'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized'),
            'lat'                => $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng'                => $row['lng'] !== null ? (float) $row['lng'] : null,
            'accuracy_m'         => $row['accuracy_m'] !== null ? (int) round((float) $row['accuracy_m']) : null,
            'created_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'acknowledged_at'    => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
        ];
    }, $rows);
}

/**
 * War Room: Points of Interest for the mission — a physical clue
 * photographed while searching (mission-photo.php's upload action creates/
 * joins these), each with every photo merged into it (multiple nearby
 * reports become one pin, see that file's proximity-match comment). Unlike
 * incidents/shortages this has no masking — visible in full to every
 * approved participant, no separate admin-only shape, per the mission
 * owner's explicit answer that a POI should be as visible as an incident
 * (other teams converging on/avoiding the area is the whole point, and
 * there's no patient-privacy-equivalent concern here to mask in the first
 * place). Caller still gates the call itself behind canManageWarRoom ||
 * isApprovedParticipant, same as every other Action Room data loader.
 */
function loadPointsOfInterestForMission(int $missionId): array {
    $pois = dbFetchAll(
        "SELECT p.id, p.lat, p.lng, p.checked_at, cb.name AS checked_by_name, p.created_at
         FROM mission_points_of_interest p
         LEFT JOIN users cb ON cb.id = p.checked_by
         WHERE p.mission_id = ?
         ORDER BY (p.checked_at IS NULL) DESC, p.created_at DESC",
        [$missionId]
    );
    if (!$pois) {
        return [];
    }

    $poiIds = array_map('intval', array_column($pois, 'id'));
    $placeholders = implode(',', array_fill(0, count($poiIds), '?'));
    $photoRows = dbFetchAll(
        "SELECT ph.id, ph.poi_id, ph.media_type, ph.thumb_stored_name, ph.user_id, ph.poi_note, ph.created_at, ph.accuracy_m,
                u.name AS reporter_name, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color
         FROM mission_photos ph
         JOIN users u ON u.id = ph.user_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         WHERE ph.poi_id IN ($placeholders)
         ORDER BY ph.created_at ASC",
        $poiIds
    );
    $photosByPoi = [];
    foreach ($photoRows as $row) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        $photosByPoi[(int) $row['poi_id']][] = [
            'id'                 => (int) $row['id'],
            'media_type'         => $row['media_type'],
            'has_thumb'          => $row['thumb_stored_name'] !== null,
            'reporter_name'      => $row['reporter_name'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'note'               => $row['poi_note'],
            'time'               => date('d/m H:i', strtotime($row['created_at'])),
            'accuracy_m'         => $row['accuracy_m'] !== null ? (int) round((float) $row['accuracy_m']) : null,
        ];
    }

    return array_map(function ($p) use ($photosByPoi) {
        $photos = $photosByPoi[(int) $p['id']] ?? [];
        // Distinct reporters in first-seen order — a merged POI's whole
        // point is showing it was independently corroborated by more than
        // one person, not a photo-by-photo dump (per the mission owner's
        // explicit ask: "mention it was given by 2 volunteers").
        $reporterNames = [];
        foreach ($photos as $photo) {
            if (!in_array($photo['reporter_name'], $reporterNames, true)) {
                $reporterNames[] = $photo['reporter_name'];
            }
        }
        return [
            'id'              => (int) $p['id'],
            'lat'             => (float) $p['lat'],
            'lng'             => (float) $p['lng'],
            'checked_at'      => $p['checked_at'] ? date('d/m H:i', strtotime($p['checked_at'])) : null,
            'checked_by_name' => $p['checked_by_name'],
            'created_at'      => date('d/m H:i', strtotime($p['created_at'])),
            'reporter_names'  => $reporterNames,
            'photos'          => $photos,
            // The pin sits where the FIRST photo was taken (later reports
            // within 30m merge into it without moving it), so that photo's
            // accuracy is the pin's accuracy.
            'accuracy_m'      => $photos[0]['accuracy_m'] ?? null,
        ];
    }, $pois);
}

/**
 * Resolves mission_types.id for "Αναζήτηση Αγνοουμένου" (Missing Person
 * Search) by name instead of a hardcoded id. Migration v128 originally
 * pinned this to a shared constant (id 7), assuming every deployment's
 * mission_types table would assign it the same id — broke on any database
 * that already had a different custom type sitting at id 7 (real incident:
 * epidrasis.iloveweb.gr's admin-created "Τ.Ε.Π." type, 61 real missions —
 * see v128's own comment, includes/migrations.php, for the full story).
 * Migration v134 creates the row wherever it's still missing, without
 * pinning an id, so each database can have it at whatever id it lands on —
 * this function is what makes that safe to do. Cached per-request (same
 * static-cache shape as getSetting(), functions-core.php) since both
 * callers (war-room.php, mission-view.php) check this on every page load.
 * Returns null if the type doesn't exist yet on this database (hasn't
 * reached v134 yet) — every caller compares the result with a strict ===
 * against an int, so null just means "no mission currently matches", not a
 * crash.
 */
function missingPersonMissionTypeId(): ?int {
    static $cached = false; // false = not looked up yet; null = looked up, doesn't exist
    if ($cached === false) {
        $row = dbFetchOne("SELECT id FROM mission_types WHERE name = ?", ['Αναζήτηση Αγνοουμένου']);
        $cached = $row ? (int) $row['id'] : null;
    }
    return $cached;
}

/**
 * The single missing-person profile for this mission (mission_missing_persons
 * is one row per mission_id, UNIQUE-constrained), or null if staff haven't
 * filled one in yet. Called only for missions of the "Αναζήτηση Αγνοουμένου"
 * type — see missingPersonMissionTypeId() above.
 */
function loadMissingPersonForMission(int $missionId): ?array {
    $p = dbFetchOne(
        "SELECT id, full_name, age, description, clothing_description, vehicle, photo,
                last_seen_label, last_seen_lat, last_seen_lng, last_seen_at, subject_category,
                disappearance_circumstances, likely_direction, witness_accounts, updated_at
         FROM mission_missing_persons WHERE mission_id = ?",
        [$missionId]
    );
    if (!$p) {
        return null;
    }
    return [
        'id'                    => (int) $p['id'],
        'full_name'             => $p['full_name'],
        'age'                   => $p['age'] !== null ? (int) $p['age'] : null,
        'description'           => $p['description'],
        'clothing_description'  => $p['clothing_description'],
        'vehicle'               => $p['vehicle'],
        'photo'                 => $p['photo'],
        // Drives the "LPB search rings" map layer (includes/lpb-rings.php) —
        // null until staff pick a category on the edit form.
        'subject_category'      => $p['subject_category'],
        'last_seen_label'       => $p['last_seen_label'],
        'last_seen_lat'         => $p['last_seen_lat'] !== null ? (float) $p['last_seen_lat'] : null,
        'last_seen_lng'         => $p['last_seen_lng'] !== null ? (float) $p['last_seen_lng'] : null,
        // Human display format (d/m/Y H:i) isn't safely round-trippable back
        // into an <input type="datetime-local"> (strtotime() on an ambiguous
        // d/m/Y string risks misparsing as m/d/Y) — _raw carries the
        // unambiguous MySQL value straight through for the edit form only;
        // every display use (this file's initial render and the poll's live
        // JS update) uses the formatted key instead.
        'last_seen_at'          => $p['last_seen_at'] ? date('d/m/Y H:i', strtotime($p['last_seen_at'])) : null,
        'last_seen_at_raw'      => $p['last_seen_at'] ? date('Y-m-d\TH:i', strtotime($p['last_seen_at'])) : null,
        'disappearance_circumstances' => $p['disappearance_circumstances'],
        'likely_direction'      => $p['likely_direction'],
        'witness_accounts'      => $p['witness_accounts'],
        'updated_at'            => date('d/m H:i', strtotime($p['updated_at'])),
    ];
}

/**
 * mission-report-print.php: every incident from the mission (resolved or not
 * — unlike loadUnresolvedIncidentsForMission() above, a closed-mission PDF
 * must show the full history), always masked (PDF is print/export, never
 * command-staff-only screen) and never including notes (staff-only, per the
 * mission owner's privacy decision — see mission_incidents migration).
 * Deliberately its own query rather than reusing computeMissionResponseReport()
 * — incidents are NOT wired into that function's scoring pipeline (see the
 * mission_incidents migration's docblock for why).
 */
function loadIncidentDetailForMissionReport(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT i.id, i.incident_type, i.severity, i.is_unknown_patient, i.patient_name, i.phone,
                i.estimated_age, i.gender, i.outcome, i.outcome_location, i.team_id,
                i.created_at, i.acknowledged_at, i.resolved_at,
                u.name AS reporter_name, mt.codename, mt.team_number
         FROM mission_incidents i
         JOIN users u ON u.id = i.reporter_id
         LEFT JOIN mission_teams mt ON mt.id = i.team_id
         WHERE i.mission_id = ?
         ORDER BY FIELD(i.severity, 'critical', 'high', 'medium', 'low'), i.created_at ASC",
        [$missionId]
    );
    $responders = loadIncidentResponders($missionId, array_column($rows, 'id'));

    return array_map(function ($row) use ($responders) {
        $isUnknown = (bool) $row['is_unknown_patient'];
        $reportedTs = strtotime($row['created_at']);
        return [
            // Every team sent to it (v3.344.0), with the minutes from the
            // report to that team's arrival — the incident's response time.
            'responders'       => array_map(fn($r) => [
                'label'          => $r['label'],
                'sent'           => $r['sent'],
                'arrived'        => $r['arrived'],
                'completed'      => $r['completed'],
                'declined'       => $r['declined'],
                'arrive_minutes' => $r['arrived_raw'] ? max(0, (int) round((strtotime($r['arrived_raw']) - $reportedTs) / 60)) : null,
            ], $responders[(int) $row['id']] ?? []),
            'severity'         => $row['severity'],
            'severity_label'   => incidentSeverityLabel($row['severity']),
            'type_label'       => incidentTypeLabel($row['incident_type']),
            'who'              => $isUnknown ? t('incident.unknown_patient_label') : maskPatientName((string) $row['patient_name']),
            'phone'            => $row['phone'] ? maskPatientPhone($row['phone']) : null,
            'estimated_age'    => $row['estimated_age'],
            'gender_label'     => $row['gender'] ? incidentGenderLabel($row['gender']) : null,
            'outcome_label'    => $row['outcome'] ? incidentOutcomeLabel($row['outcome']) : null,
            'outcome_location' => $row['outcome_location'],
            'reporter_name'    => $row['reporter_name'],
            'team_label'       => $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized'),
            'created_at'       => $row['created_at'],
            'acknowledged_at'  => $row['acknowledged_at'],
            'resolved_at'      => $row['resolved_at'],
        ];
    }, $rows);
}

/**
 * Every incident and every shortage report of a finished mission, in full — for
 * the places that look back at a mission: the archive (mission-archive.php),
 * the debrief page and the PDF report. Not the live panels' loaders, which keep
 * only what is still unresolved.
 *
 * $unmasked is the audience, decided by the caller: true = command staff in the
 * archive (real patient name and phone, the staff-only notes); false = the PDF
 * and the debrief page (patient name/phone masked, notes withheld — the same
 * privacy rule loadIncidentDetailForMissionReport() documents).
 *
 * Labels are produced here in $lang so a Greek-only page (the PDF, the debrief)
 * is not mixed with the viewer's own language.
 *
 * @return array{incidents: array, shortages: array}
 */
function loadMissionReviewData(int $missionId, bool $unmasked, string $lang = 'el'): array {
    $fmt = fn($ts) => $ts ? date('d/m/Y H:i', strtotime($ts)) : null;

    $rows = dbFetchAll(
        "SELECT i.id, i.incident_type, i.severity, i.is_unknown_patient, i.patient_name, i.phone,
                i.estimated_age, i.gender, i.notes, i.lat, i.lng, i.accuracy_m,
                i.outcome, i.outcome_location, i.team_id,
                i.created_at, i.acknowledged_at, i.resolved_at,
                u.name AS reporter_name, mt.codename, mt.team_number
         FROM mission_incidents i
         JOIN users u ON u.id = i.reporter_id
         LEFT JOIN mission_teams mt ON mt.id = i.team_id
         WHERE i.mission_id = ?
         ORDER BY i.created_at ASC, i.id ASC",
        [$missionId]
    );
    $responders = loadIncidentResponders($missionId, array_column($rows, 'id'));

    $incidents = array_map(function ($row) use ($unmasked, $lang, $fmt, $responders) {
        $isUnknown  = (bool) $row['is_unknown_patient'];
        $reportedTs = strtotime($row['created_at']);
        $name  = trim((string) $row['patient_name']);
        $phone = trim((string) $row['phone']);
        return [
            'id'               => (int) $row['id'],
            'type_label'       => incidentTypeLabel($row['incident_type'], $lang),
            'severity'         => $row['severity'],
            'severity_label'   => incidentSeverityLabel($row['severity'], $lang),
            'patient'          => $isUnknown ? t('incident.unknown_patient_label', [], $lang)
                                             : ($name === '' ? null : ($unmasked ? $name : maskPatientName($name))),
            'phone'            => $isUnknown || $phone === '' ? null : ($unmasked ? $phone : maskPatientPhone($phone)),
            'estimated_age'    => $row['estimated_age'],
            'gender_label'     => $row['gender'] ? incidentGenderLabel($row['gender'], $lang) : null,
            'notes'            => $unmasked && trim((string) $row['notes']) !== '' ? $row['notes'] : null,
            'lat'              => $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng'              => $row['lng'] !== null ? (float) $row['lng'] : null,
            'accuracy_m'       => $row['accuracy_m'] !== null ? (int) round((float) $row['accuracy_m']) : null,
            'reporter_name'    => $row['reporter_name'],
            'team_label'       => $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized', [], $lang),
            'created_at'       => $fmt($row['created_at']),
            'acknowledged_at'  => $fmt($row['acknowledged_at']),
            'resolved_at'      => $fmt($row['resolved_at']),
            'seen_minutes'     => reportMinutesBetween($row['created_at'], $row['acknowledged_at']),
            'resolved_minutes' => reportMinutesBetween($row['created_at'], $row['resolved_at']),
            'outcome_label'    => $row['outcome'] ? incidentOutcomeLabel($row['outcome'], $lang) : null,
            'outcome_location' => $row['outcome_location'],
            'responders'       => array_map(fn($r) => [
                'label'          => $r['label'],
                'sent'           => $r['sent'],
                'arrived'        => $r['arrived'],
                'completed'      => $r['completed'],
                // The team's own words: staff-only, like the incident's notes.
                'note'           => $unmasked ? $r['note'] : null,
                'declined'       => $r['declined'],
                'arrive_minutes' => $r['arrived_raw'] ? max(0, (int) round((strtotime($r['arrived_raw']) - $reportedTs) / 60)) : null,
            ], $responders[(int) $row['id']] ?? []),
        ];
    }, $rows);

    $shortageRows = dbFetchAll(
        "SELECT r.id, r.shortage_type, r.severity, r.title, r.description, r.team_id,
                r.created_at, r.acknowledged_at, r.resolved_at, r.not_resolved_at, r.outcome_note,
                u.name AS reporter_name, mt.codename, mt.team_number
         FROM mission_shortage_reports r
         JOIN users u ON u.id = r.reporter_id
         LEFT JOIN mission_teams mt ON mt.id = r.team_id
         WHERE r.mission_id = ?
         ORDER BY r.created_at ASC, r.id ASC",
        [$missionId]
    );
    $shortages = array_map(function ($row) use ($lang, $fmt) {
        $status = $row['resolved_at'] ? 'resolved' : ($row['not_resolved_at'] ? 'not_resolved' : ($row['acknowledged_at'] ? 'seen' : 'open'));
        return [
            'id'               => (int) $row['id'],
            'type_label'       => shortageTypeLabel($row['shortage_type'], $lang),
            'severity'         => $row['severity'],
            'severity_label'   => shortageSeverityLabel($row['severity'], $lang),
            'title'            => $row['title'],
            'description'      => $row['description'],
            'reporter_name'    => $row['reporter_name'],
            'team_label'       => $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized', [], $lang),
            'status'           => $status,
            'created_at'       => $fmt($row['created_at']),
            'acknowledged_at'  => $fmt($row['acknowledged_at']),
            'resolved_at'      => $fmt($row['resolved_at']),
            'not_resolved_at'  => $fmt($row['not_resolved_at']),
            'seen_minutes'     => reportMinutesBetween($row['created_at'], $row['acknowledged_at']),
            'resolved_minutes' => reportMinutesBetween($row['created_at'], $row['resolved_at'] ?: $row['not_resolved_at']),
            'outcome_note'     => trim((string) $row['outcome_note']) !== '' ? $row['outcome_note'] : null,
        ];
    }, $shortageRows);

    // Worst first within the page, like the report always did; the sort is
    // stable so equal severities keep their chronological order.
    $rank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
    $bySeverity = fn($a, $b) => ($rank[$a['severity']] ?? 9) <=> ($rank[$b['severity']] ?? 9);
    usort($incidents, $bySeverity);
    usort($shortages, $bySeverity);

    return ['incidents' => $incidents, 'shortages' => $shortages];
}

/**
 * War Room: open (unresolved) SOS alerts for the command-staff alarm overlay +
 * "Ειδοποιήσεις SOS" card. Caller MUST gate this behind $canManageWarRoom before
 * calling — reporter identity and live location are sensitive, this function has
 * no built-in permission check of its own. Mirrors loadUnresolvedShortageReportsForMission,
 * except user_name/team_label are escaped here (not left raw) since this feeds an
 * auto-triggered, no-click-required surface rather than a manually-opened list.
 */
function loadOpenSosAlertsForMission(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.pr_id, a.lat, a.lng, a.accuracy_m, a.created_at, a.acknowledged_at,
                a.team_id, a.user_id, u.name AS user_name, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                mt.codename, mt.team_number
         FROM mission_sos_alerts a
         JOIN users u ON u.id = a.user_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN mission_teams mt ON mt.id = a.team_id
         WHERE a.mission_id = ? AND a.resolved_at IS NULL
         ORDER BY a.created_at ASC",
        [$missionId]
    );

    // user_name is deliberately NOT pre-escaped here (unlike before) — it now
    // rides along with is_external/guest_org_name for the JS-side
    // guestNameHtml() helper to wrap and escape together, same as the
    // dispatch-acks/media loaders. team_label keeps its original
    // pre-escaped-server-side treatment, unchanged.
    return array_map(function ($row) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        return [
            'id'                 => (int) $row['id'],
            'user_name'          => $row['user_name'],
            'user_id'            => (int) $row['user_id'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => h($row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized')),
            'lat'                => $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng'                => $row['lng'] !== null ? (float) $row['lng'] : null,
            // Whole metres; null = the phone did not say (older clients). A
            // rescue team heading for ±300m searches very differently from
            // one heading for ±5m.
            'accuracy_m'         => $row['accuracy_m'] !== null ? (int) round((float) $row['accuracy_m']) : null,
            'created_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'acknowledged_at'    => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
        ];
    }, $rows);
}

/**
 * War Room: a volunteer's own team's OPEN SOS alerts, excluding their own —
 * the "buddy system" the AR screen's arrow (war-room-ar.js) points toward.
 * Deliberately narrower than loadOpenSosAlertsForMission() just above (command
 * staff's full alarm feed, every team): this is read by anyone on the team,
 * not just command staff, so it carries none of that one's guest/home-team
 * badge data and nothing an acknowledge/resolve action needs — just who,
 * where, and how sure the fix is.
 */
function loadOpenSosAlertsForTeammates(int $missionId, int $teamId, int $excludeUserId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.user_id, u.name AS user_name, a.lat, a.lng, a.accuracy_m, a.created_at
         FROM mission_sos_alerts a
         JOIN users u ON u.id = a.user_id
         WHERE a.mission_id = ? AND a.team_id = ? AND a.user_id != ? AND a.resolved_at IS NULL
         ORDER BY a.created_at ASC",
        [$missionId, $teamId, $excludeUserId]
    );
    return array_map(fn($row) => [
        'id'         => (int) $row['id'],
        'user_id'    => (int) $row['user_id'],
        'user_name'  => $row['user_name'],
        'lat'        => $row['lat'] !== null ? (float) $row['lat'] : null,
        'lng'        => $row['lng'] !== null ? (float) $row['lng'] : null,
        'accuracy_m' => $row['accuracy_m'] !== null ? (int) round((float) $row['accuracy_m']) : null,
        'created_at' => date('d/m H:i', strtotime($row['created_at'])),
    ], $rows);
}

/**
 * War Room: push-to-talk voice messages from the field that nobody has
 * confirmed hearing yet.
 *
 * Unacknowledged only, exactly like loadOpenSosAlertsForMission() above and for
 * the same reason: this feeds a card that must empty itself as command works
 * through it, not a log. The full history lives in the mission report.
 *
 * $limit is a floor under a pathological case rather than a paging mechanism —
 * a stuck button in somebody's pocket could otherwise put an unbounded list
 * into a payload that ships every five seconds. Oldest first, because the call
 * that has been waiting longest is the one to answer.
 */
function loadUnacknowledgedVoiceMessagesForMission(int $missionId, int $limit = 20): array {
    $rows = dbFetchAll(
        "SELECT v.id, v.user_id, v.lat, v.lng, v.duration_ms, v.created_at, v.acknowledged_at,
                v.team_id, u.name AS user_name, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                mt.codename, mt.team_number
         FROM mission_voice_messages v
         JOIN users u ON u.id = v.user_id
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         LEFT JOIN mission_teams mt ON mt.id = v.team_id
         WHERE v.mission_id = ? AND v.acknowledged_at IS NULL
         ORDER BY v.created_at ASC
         LIMIT " . (int) $limit,
        [$missionId]
    );

    // user_name unescaped for the JS-side guestNameHtml() to wrap, team_label
    // pre-escaped — the same split every other loader on this page uses.
    return array_map(function ($row) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        return [
            'id'                 => (int) $row['id'],
            'user_id'            => (int) $row['user_id'],
            'user_name'          => $row['user_name'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => h($row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized')),
            'lat'                => $row['lat'] !== null ? (float) $row['lat'] : null,
            'lng'                => $row['lng'] !== null ? (float) $row['lng'] : null,
            // Seconds, rounded up: a 1.4s clip reading "1s" looks like a
            // truncation bug, and the figure is only ever a rough "how long do
            // I need to listen".
            'duration_s'         => $row['duration_ms'] !== null ? max(1, (int) ceil(((int) $row['duration_ms']) / 1000)) : null,
            'created_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'created_ts'         => strtotime($row['created_at']),
        ];
    }, $rows);
}

/**
 * War Room: admin-drawn restricted (hazard/danger) area polygons for this
 * mission's map layer. No per-item personalization needed (unlike areas/
 * sectors) — the caller decides whether to call this at all, same external
 * gate loadOpenSosAlertsForMission() already uses ($canManageWarRoom ? load() : []),
 * since field mode has no map to draw these on regardless of role.
 */
function loadMissionRestrictedAreasForUser(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT id, label, kind, shape, geo, created_at FROM mission_restricted_areas WHERE mission_id = ? ORDER BY created_at ASC, id ASC",
        [$missionId]
    );
    return array_map(fn($row) => [
        'id'         => (int) $row['id'],
        'label'      => $row['label'],
        'kind'       => $row['kind'],
        'shape'      => $row['shape'],
        'geo'        => json_decode($row['geo'], true),
        'created_at' => date('d/m H:i', strtotime($row['created_at'])),
    ], $rows);
}

/**
 * The checks of a new restricted area (v3.458.0): the body of mission-restricted-area.php `create`, moved unchanged so
 * that the window's save and a scenario's staged zone are held to the same rules. $input is the form as it is posted:
 * label, kind (danger|cliff|forbidden; empty = danger), shape (polygon|line; empty = polygon) and geo, the JSON text of
 * [[lat, lng], ...] (three points for a polygon, two for a line). Returns ['ok' => true, 'label' => text (trimmed, at
 * most 255), 'kind' =>, 'shape' =>, 'geo' => [[float, float], ...]] or ['ok' => false, 'error' => text].
 */
function prepareMissionRestrictedArea(array $input): array {
    $isValidLatLng = fn($lat, $lng) => is_numeric($lat) && is_numeric($lng)
        && (float) $lat >= -90 && (float) $lat <= 90 && (float) $lng >= -180 && (float) $lng <= 180
        && !((float) $lat === 0.0 && (float) $lng === 0.0);

    $label = trim((string) ($input['label'] ?? ''));
    if ($label === '') {
        return ['ok' => false, 'error' => t('sector.invalid_label')];
    }
    $label = mb_substr($label, 0, 255);

    // What the zone is: «Επικίνδυνη ζώνη», «Γκρεμός», «Απαγορευμένη». Every kind raises
    // the same breach alarm; an unknown value is refused rather than guessed.
    $kind = (string) (($input['kind'] ?? '') ?: 'danger');
    if (!in_array($kind, ['danger', 'cliff', 'forbidden'], true)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    // A polygon (an area) or an open line (an edge, a cliff). Nothing else, and a line needs two points.
    $shape = (string) (($input['shape'] ?? '') ?: 'polygon');
    if (!in_array($shape, ['polygon', 'line'], true)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }

    $rawGeo = json_decode((string) ($input['geo'] ?? ''), true);
    if (!is_array($rawGeo) || count($rawGeo) < ($shape === 'line' ? 2 : 3)) {
        return ['ok' => false, 'error' => t($shape === 'line' ? 'restricted_area.line_needs_2_points' : 'dispatch.polygon_needs_3_points')];
    }
    foreach ($rawGeo as $pt) {
        if (!is_array($pt) || !isset($pt[0], $pt[1]) || !$isValidLatLng($pt[0], $pt[1])) {
            return ['ok' => false, 'error' => t('dispatch.invalid_point')];
        }
    }
    $geo = array_map(fn($pt) => [(float) $pt[0], (float) $pt[1]], $rawGeo);

    return ['ok' => true, 'label' => $label, 'kind' => $kind, 'shape' => $shape, 'geo' => $geo];
}

/**
 * Makes a restricted area: the body of mission-restricted-area.php `create`, moved unchanged (v3.458.0). The window's
 * save and a played scenario both come through here, so the zone, its audit entry and the breach alarm it arms are the
 * same either way. $input is prepareMissionRestrictedArea()'s form. ['ok' => true, 'id' => the area's id] or
 * ['ok' => false, 'error' => text].
 */
function createMissionRestrictedArea(array $mission, int $userId, array $input): array {
    $missionId = (int) $mission['id'];
    $prepared = prepareMissionRestrictedArea($input);
    if (!$prepared['ok']) {
        return $prepared;
    }
    $label = $prepared['label'];
    $kind = $prepared['kind'];
    $shape = $prepared['shape'];
    $geo = $prepared['geo'];

    $areaId = dbInsert(
        "INSERT INTO mission_restricted_areas (mission_id, label, kind, shape, geo, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())",
        [$missionId, $label, $kind, $shape, json_encode($geo), $userId]
    );
    logAudit('create_mission_restricted_area', 'mission_restricted_areas', $areaId, null, ['mission_id' => $missionId, 'kind' => $kind, 'shape' => $shape]);

    return ['ok' => true, 'id' => (int) $areaId];
}

/**
 * Takes a restricted area away: the body of mission-restricted-area.php `delete`, moved unchanged (v3.458.0), so that
 * the window's delete and a scenario phase being withdrawn do the same. Null on success, else the error to show (the
 * area is not this mission's, or the database refused).
 */
function deleteMissionRestrictedArea(array $mission, int $userId, int $areaId): ?string {
    $missionId = (int) $mission['id'];
    $area = dbFetchOne("SELECT id FROM mission_restricted_areas WHERE id = ? AND mission_id = ?", [$areaId, $missionId]);
    if (!$area) {
        return t('common.not_found');
    }

    // Force-resolve any currently-open breaches for this area before deleting
    // it — auto-resolve, not auto-erase. restricted_area_id is ON DELETE SET
    // NULL (not CASCADE), so the breach rows themselves survive as an audit
    // trail (area_label was snapshotted at breach-creation time), but without
    // this step a deleted zone would leave an orphaned OPEN alarm on
    // someone's screen with nothing left that could ever auto-clear it.
    // Its own transaction, unless the caller already has one (the tests run inside one; the endpoint never does).
    $pdo = db();
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) {
        $pdo->beginTransaction();
    }
    try {
        dbExecute(
            "UPDATE mission_restricted_area_breaches SET resolved_at = NOW(), resolved_by = ? WHERE restricted_area_id = ? AND resolved_at IS NULL",
            [$userId, $areaId]
        );
        dbExecute("DELETE FROM mission_restricted_areas WHERE id = ?", [$areaId]);
        if ($ownTransaction) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if ($ownTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return t('common.failed');
    }
    logAudit('delete_mission_restricted_area', 'mission_restricted_areas', $areaId, null, ['mission_id' => $missionId]);

    return null;
}

/**
 * War Room: open (unresolved) restricted-area breaches. Unlike
 * loadMissionRestrictedAreasForUser() above, this one personalizes AT LOAD
 * TIME rather than via an external all-or-nothing gate — admin gets every
 * open breach mission-wide (drives the admin's own full-screen alarm +
 * breach-list card), a regular approved participant gets only their OWN
 * breaches (drives just their own full-screen alarm, and only their own —
 * they must never see, or be alarmed by, a different team's breach). This
 * is what lets one shared client-side alarm function correctly serve both
 * audiences: the payload is already scoped correctly per caller by the time
 * it reaches the client. Row shape mirrors loadOpenSosAlertsForMission()
 * above (guest-aware user_name/home-team fields for the same client-side
 * guestNameHtml() treatment).
 */
function loadOpenRestrictedAreaBreachesForUser(int $missionId, int $userId, bool $canManageWarRoom): array {
    $sql = "SELECT b.id, b.area_label, b.lat, b.lng, b.exited_at, b.acknowledged_at, b.created_at,
                   b.user_id, b.team_id, u.name AS user_name, u.is_external, u.guest_org_name, u.guest_country_code,
                   COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                   mt.codename, mt.team_number
            FROM mission_restricted_area_breaches b
            JOIN users u ON u.id = b.user_id
            LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
            LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
            LEFT JOIN mission_teams mt ON mt.id = b.team_id
            WHERE b.mission_id = ? AND b.resolved_at IS NULL";
    $params = [$missionId];
    if (!$canManageWarRoom) {
        $sql .= " AND b.user_id = ?";
        $params[] = $userId;
    }
    $sql .= " ORDER BY b.created_at ASC";

    $rows = dbFetchAll($sql, $params);
    return array_map(function ($row) use ($userId) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        return [
            'id'                 => (int) $row['id'],
            'area_label'         => $row['area_label'],
            'user_name'          => $row['user_name'],
            'user_id'            => (int) $row['user_id'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => h($row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized')),
            'lat'                => (float) $row['lat'],
            'lng'                => (float) $row['lng'],
            'exited_at'          => $row['exited_at'] ? date('d/m H:i', strtotime($row['exited_at'])) : null,
            'acknowledged_at'    => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
            'created_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'is_mine'            => (int) $row['user_id'] === $userId,
        ];
    }, $rows);
}

/**
 * War Room: same shape as loadOpenRestrictedAreaBreachesForUser() above, but
 * WITHOUT the resolved_at filter — feeds the admin-facing breach LIST widget,
 * not the alarm state machine. Kept as a fully separate function rather than
 * a parameter on the existing one: the alarm machine's "no items at all"
 * branch depends on genuinely seeing an empty array once nothing is open,
 * and mixing resolved rows into that same array would break it. A deleted/
 * resolved zone's breach must not simply vanish from the one place admin
 * most naturally looks for it — "auto-resolve not auto-erase" already held
 * at the data layer, this is what makes it hold in the UI too. Capped at 50:
 * breaches are a rare event compared to e.g. GPS pings, this is headroom,
 * not an expected real limit.
 */
function loadRestrictedAreaBreachHistoryForUser(int $missionId, int $userId, bool $canManageWarRoom): array {
    $sql = "SELECT b.id, b.area_label, b.lat, b.lng, b.exited_at, b.acknowledged_at, b.resolved_at, b.created_at,
                   b.user_id, b.team_id, u.name AS user_name, u.is_external, u.guest_org_name, u.guest_country_code,
                   COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
                   mt.codename, mt.team_number, ru.name AS resolved_by_name
            FROM mission_restricted_area_breaches b
            JOIN users u ON u.id = b.user_id
            LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
            LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
            LEFT JOIN mission_teams mt ON mt.id = b.team_id
            LEFT JOIN users ru ON ru.id = b.resolved_by
            WHERE b.mission_id = ?";
    $params = [$missionId];
    if (!$canManageWarRoom) {
        $sql .= " AND b.user_id = ?";
        $params[] = $userId;
    }
    $sql .= " ORDER BY b.created_at DESC LIMIT 50";

    $rows = dbFetchAll($sql, $params);
    return array_map(function ($row) use ($userId) {
        [$homeBg, $homeFg] = teamBadgeColors($row['home_team_color']);
        return [
            'id'                 => (int) $row['id'],
            'area_label'         => $row['area_label'],
            'user_name'          => $row['user_name'],
            'user_id'            => (int) $row['user_id'],
            'is_external'        => (bool) $row['is_external'],
            'guest_org_name'     => $row['guest_org_name'],
            'home_team_name'     => $row['home_team_name'],
            'home_team_color_bg' => $homeBg,
            'home_team_color_fg' => $homeFg,
            'guest_country_code' => $row['guest_country_code'],
            'team_label'         => h($row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team_capitalized')),
            'lat'                => (float) $row['lat'],
            'lng'                => (float) $row['lng'],
            'exited_at'          => $row['exited_at'] ? date('d/m H:i', strtotime($row['exited_at'])) : null,
            'acknowledged_at'    => $row['acknowledged_at'] ? date('d/m H:i', strtotime($row['acknowledged_at'])) : null,
            'resolved_at'        => $row['resolved_at'] ? date('d/m H:i', strtotime($row['resolved_at'])) : null,
            'resolved_by_name'   => $row['resolved_by_name'],
            'created_at'         => date('d/m H:i', strtotime($row['created_at'])),
            'is_mine'            => (int) $row['user_id'] === $userId,
        ];
    }, $rows);
}

/**
 * War Room: user_ids currently "present" on this mission's War Room — last
 * touched the 15s ajax poll within the last 2x its interval. Shared by
 * war-room.php's full-page render (initial dot state) and its own ajax
 * branch (per-poll dot state) so both compute "online" identically.
 */
function loadOnlinePresenceUserIds(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT user_id FROM mission_presence WHERE mission_id = ? AND last_seen_at > DATE_SUB(NOW(), INTERVAL 30 SECOND)",
        [$missionId]
    );
    return array_map('intval', array_column($rows, 'user_id'));
}

function reportMinutesBetween(?string $from, ?string $to): ?float {
    if (!$from || !$to) {
        return null;
    }
    return round((strtotime($to) - strtotime($from)) / 60, 1);
}

/**
 * Mission team display label. team_number is nullable — a team given a
 * custom name (instead of the auto NATO codename) never gets a number
 * appended, per explicit request; the auto-assigned NATO codenames still
 * always pair with their random 2-digit number as before.
 */
function teamLabel(?string $codename, $teamNumber): string {
    if ($codename === null || $codename === '') {
        return '';
    }
    return ($teamNumber !== null && $teamNumber !== '') ? ($codename . ' ' . $teamNumber) : $codename;
}

/**
 * Display label for a Route Order with no single nominal team (team_id
 * NULL — a cross-team route assembled from specific individuals across 2+
 * teams rather than one team's roster, see migration v110). Falls back to
 * a comma-joined list of the route's actual members' names instead of a
 * generic "mixed team" string, since names are proper nouns and need no
 * per-recipient translation — unlike a translated placeholder would, in
 * the several call sites that reuse this value as a {team} substitution
 * across a notification sent to recipients in different languages.
 */
function routeMixedTeamLabel(int $routeId): string {
    $names = array_column(dbFetchAll(
        "SELECT u.name FROM mission_route_members rm JOIN users u ON u.id = rm.user_id WHERE rm.route_id = ? ORDER BY u.name",
        [$routeId]
    ), 'name');
    return implode(', ', $names);
}

/**
 * Live ETA for a team travelling to a point-type dispatch (a polygon zone
 * has no single destination, so this is never called for those). "The
 * team's position" is whichever member's GPS ping is most recent — same
 * one-team-is-one-unit convention Route Order already uses for
 * depart/arrive/complete, rather than tracking N separate per-member ETAs.
 *
 * Routed via OSRM's public router — same free, no-API-key OSM-ecosystem
 * service this app already talks to for geocoding (geocode-address.php's
 * Nominatim call), same cURL shape. Falls back to straight-line distance at
 * an assumed average speed if OSRM is unreachable or the response is
 * unusable — advisory only, exactly like every other GPS-derived number
 * this app already shows (dwell time, arrival distance): never blocks
 * anything, just may be a rougher estimate, and says so.
 *
 * Cached in dispatch_eta_cache, keyed to the ping it was computed from —
 * this poll's caller (loadMissionDispatchesForUser(), hit every 5s by every
 * open War Room tab) only triggers a fresh OSRM call once the team's
 * underlying ping actually changes (roughly the ~3min auto-ping cadence),
 * not on every poll tick.
 *
 * Returns null if this team has sent no GPS ping at all yet.
 */
function computeDispatchEta(int $dispatchId, int $teamId, float $destLat, float $destLng, ?string $travelMode = null): ?array {
    $ping = dbFetchOne(
        "SELECT vp.lat, vp.lng, vp.created_at
         FROM volunteer_pings vp
         JOIN mission_team_members mtm ON mtm.user_id = vp.user_id
         JOIN shifts s ON s.id = vp.shift_id AND s.mission_id = mtm.mission_id
         WHERE mtm.team_id = ?
         ORDER BY vp.created_at DESC LIMIT 1",
        [$teamId]
    );
    if (!$ping) {
        return null;
    }

    $pingLat = (float) $ping['lat'];
    $pingLng = (float) $ping['lng'];
    $pingCreatedAt = $ping['created_at'];
    $pingAgeSeconds = time() - strtotime($pingCreatedAt);
    $isStale = $pingAgeSeconds > warRoomPingStaleThresholdSeconds();

    // How the team moves decides which time this is (v3.357.0). It used to be
    // the road time for everybody, so a team walking up a slope was told it
    // had «ETA ~4 λεπτά» to a point 3 km away because a road passes nearby.
    $transport = teamTransportForTeam($teamId);
    // The order's own choice (v3.438.0), else how the team moves.
    $mode = travelModeFor($travelMode, $transport);

    $cached = dbFetchOne(
        "SELECT minutes, source, mode, ping_created_at, route_m FROM dispatch_eta_cache WHERE dispatch_id = ?",
        [$dispatchId]
    );
    // A cached time worked out the other way (the order was changed between
    // foot and a vehicle since) is not a time for this order any more.
    if ($cached && $cached['ping_created_at'] === $pingCreatedAt && $cached['mode'] === $mode) {
        return [
            'minutes' => (int) $cached['minutes'], 'source' => $cached['source'], 'mode' => $mode,
            'route_m' => $cached['route_m'] !== null ? (int) $cached['route_m'] : null,
            'transport' => $transport,
            'ping_age_seconds' => $pingAgeSeconds, 'is_stale' => $isStale,
        ];
    }

    // Google (walking or driving) when the organisation stored a key, the free
    // OSRM for a vehicle without one, the straight line when neither answers.
    $leg = teamRouteLeg($mode, $pingLat, $pingLng, $destLat, $destLng);
    if ($leg !== null) {
        $minutes = $leg['minutes'];
        $source  = $leg['source'];
        $routeM  = $leg['meters'];
    } else {
        $minutes = $mode === 'vehicle'
            ? straightLineEtaMinutes($pingLat, $pingLng, $destLat, $destLng)
            : straightLineWalkingEtaMinutes($pingLat, $pingLng, $destLat, $destLng);
        $source = 'straight_line';
        $routeM = null;
    }

    dbExecute(
        "INSERT INTO dispatch_eta_cache (dispatch_id, minutes, source, mode, route_m, ping_lat, ping_lng, ping_created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE minutes = VALUES(minutes), source = VALUES(source), mode = VALUES(mode), route_m = VALUES(route_m),
             ping_lat = VALUES(ping_lat), ping_lng = VALUES(ping_lng), ping_created_at = VALUES(ping_created_at)",
        [$dispatchId, $minutes, $source, $mode, $routeM, $pingLat, $pingLng, $pingCreatedAt]
    );

    return [
        'minutes' => $minutes, 'source' => $source, 'mode' => $mode, 'route_m' => $routeM, 'transport' => $transport,
        'ping_age_seconds' => $pingAgeSeconds, 'is_stale' => $isStale,
    ];
}

/** After a router that answered nothing at all (not "no route"), the site leaves it alone this long. */
const TEAM_ROUTE_BREAKER_SECONDS = 180;
const TEAM_ROUTE_GOOGLE_BREAKER_KEY = 'team_route_google_paused_until';
const TEAM_ROUTE_OSRM_BREAKER_KEY = 'team_route_osrm_paused_until';

/**
 * The way from one point to another as the order was given, on foot or with a
 * vehicle (v3.438.0): ['minutes' => int, 'meters' => int, 'source' =>
 * 'google'|'osrm'], or null when no router could say.
 *
 * With a Google key stored (Settings → Γενικά) Google answers both: WALK for a
 * team on foot, DRIVE for a vehicle. A vehicle that Google did not answer falls
 * to the free OSRM; a team on foot has no free fallback, because nothing free
 * walks, and the caller's straight line takes over. "No route" is a plain empty
 * answer and is NOT a failure: Google WALK finds nothing on a mountain where no
 * path is mapped, and that must not pause the router for everybody. Only a
 * request that got no 200 at all does (a refused key, a timeout, a 5xx), for
 * TEAM_ROUTE_BREAKER_SECONDS, so a struggling service is not asked again on
 * every 5-second poll of every open tab.
 *
 * The point is not to hand back a figure at any price: a route that goes round
 * the whole mountain is still the route, and the caller marks it as a detour.
 */
function teamRouteLeg(string $mode, float $lat1, float $lng1, float $lat2, float $lng2): ?array {
    // route-distance.php is not part of the bootstrap chain: see
    // fetchWalkingEtaMinutes() for what happened the last time this was assumed.
    require_once __DIR__ . '/route-distance.php';
    if (!routeDistanceAvailable()) {
        return null;
    }
    $leg = [$lat1, $lng1, $lat2, $lng2];
    $key = trim((string) getSetting('google_maps_api_key', ''));

    $ask = function (array $provider, string $breakerKey) use ($leg): ?array {
        if (externalBreakerPausedUntil($breakerKey) > 0) {
            return null;
        }
        $failed = [];
        $out = routeDistanceRunJobs(['leg' => ['provider' => $provider, 'leg' => $leg, 'geometry' => false]], $failed);
        if (isset($out['leg'])) {
            externalBreakerClear($breakerKey);
            return [
                'minutes' => max(1, (int) $out['leg']['minutes']),
                'meters'  => (int) $out['leg']['meters'],
                'source'  => $provider['name'],
            ];
        }
        if ($failed) {
            externalBreakerTrip($breakerKey, TEAM_ROUTE_BREAKER_SECONDS);
        }
        return null;
    };

    if ($key !== '') {
        $answer = $ask(
            ['name' => 'google', 'mode' => $mode === 'vehicle' ? 'driving' : 'walking', 'key' => $key],
            TEAM_ROUTE_GOOGLE_BREAKER_KEY
        );
        if ($answer !== null) {
            return $answer;
        }
    }
    return $mode === 'vehicle' ? $ask(routeDistanceProviderFor(''), TEAM_ROUTE_OSRM_BREAKER_KEY) : null;
}

/**
 * On foot, from Google's walking router — only when the organisation stored a
 * key, because nothing free routes on foot (the OSRM demo is driving only).
 * Same single short attempt as the road one and for the same reason: this runs
 * inside the 5-second poll every open tab hits. Google answers 200 with an
 * empty list where no path is mapped (a ridge), which is null here, so the
 * caller's straight line takes over rather than the dispatch showing nothing.
 */
function fetchWalkingEtaMinutes(float $lat1, float $lng1, float $lat2, float $lng2): ?array {
    // route-distance.php is not part of the bootstrap chain: only ai-live.php,
    // mission-measure.php and api-route-test.php load it. Without this the
    // Action Room page and poll died with "Call to undefined function
    // routeDistanceAvailable()" as soon as a team on foot had a dispatch with a
    // ping (v3.357.0 - v3.358.0). PHPUnit never saw it because tests/bootstrap.php
    // loads ai-live.php; see tests/WalkingEtaStandaloneTest.php.
    require_once __DIR__ . '/route-distance.php';
    if (!routeDistanceAvailable()) {
        return null;
    }
    $google = routeDistanceProvider();
    if ($google['name'] !== 'google') {
        return null;
    }
    $routed = routeDistanceRunBatch($google, [0 => [$lat1, $lng1, $lat2, $lng2]]);
    $minutes = $routed[0]['minutes'] ?? null;
    return $minutes === null ? null : [max(1, (int) $minutes), 'google'];
}

/**
 * The walking fallback: straight line at 4 km/h. Slower than the 5 km/h
 * Naismith starts from because it is a straight line over the kind of ground
 * this app's search teams cross, and a fallback that errs towards "later" is
 * the safer one to plan a pickup around. Always tagged 'straight_line', so the
 * map says it is an estimate.
 */
function straightLineWalkingEtaMinutes(float $lat1, float $lng1, float $lat2, float $lng2): int {
    $meters = gpsDistanceMeters($lat1, $lng1, $lat2, $lng2);
    return max(1, (int) round($meters / ((4 * 1000) / 60)));
}

/**
 * OSRM's public demo router — free, no API key, but explicitly a
 * lightweight demo service with no uptime guarantee, so this is a single
 * short-timeout attempt with no retry: a slow/down OSRM must not stall the
 * shared 5s War Room poll every open tab hits. 3s, not the 8s
 * geocode-address.php uses for its Nominatim call — that one is a one-off
 * lookup a user explicitly triggered and is actively waiting on; this one
 * runs unattended inside a background poll loop and needs to fail fast.
 * Returns null (triggering the straight-line fallback above) on any
 * failure — unreachable, timeout, non-OK response, or an unexpected shape.
 */
function fetchOsrmEtaMinutes(float $lat1, float $lng1, float $lat2, float $lng2): ?array {
    if (!function_exists('curl_init')) {
        return null;
    }
    $url = sprintf(
        'https://router.project-osrm.org/route/v1/driving/%s,%s;%s,%s?overview=false',
        sprintf('%.6f', $lng1), sprintf('%.6f', $lat1), sprintf('%.6f', $lng2), sprintf('%.6f', $lat2)
    );
    $startedAt = microtime(true);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (compatible; VolunteerOps/' . APP_VERSION . ')',
    ]);
    $response = curl_exec($ch);
    $error = curl_error($ch);
    $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    externalCallLog('osrm', 'router.project-osrm.org', $httpStatus, $startedAt, 3, $error);
    if ($error || empty($response)) {
        return null;
    }
    $data = json_decode($response, true);
    if (($data['code'] ?? '') !== 'Ok' || !isset($data['routes'][0]['duration'])) {
        return null;
    }
    return [(int) round($data['routes'][0]['duration'] / 60), 'osrm'];
}

/**
 * Straight-line ETA fallback for when OSRM is unreachable — deliberately
 * rough (no road network, no terrain), so the caller always tags this as
 * 'straight_line' and the UI discloses it as an estimate rather than
 * presenting it with the same confidence as a real routed ETA. 30 km/h is a
 * generic mixed rural/urban driving average, not tuned to this app's actual
 * terrain (Cretan backroads, search areas partly on foot) — a placeholder
 * until real usage shows it needs adjusting.
 */
function straightLineEtaMinutes(float $lat1, float $lng1, float $lat2, float $lng2): int {
    $meters = gpsDistanceMeters($lat1, $lng1, $lat2, $lng2);
    $metersPerMinute = (30 * 1000) / 60;
    return max(1, (int) round($meters / $metersPerMinute));
}

/**
 * Great-circle distance between two GPS points, in meters (Haversine).
 * Used to flag a volunteer_pings row as "in motion" vs. stationary GPS
 * jitter — see $loadPins in war-room.php.
 */
function gpsDistanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $earthRadiusMeters = 6371000;
    $dLat = deg2rad($lat2 - $lat1);
    $dLng = deg2rad($lng2 - $lng1);
    $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return $earthRadiusMeters * $c;
}

/**
 * Compass bearing (0-360°, 0 = North, clockwise) from point 1 to point 2 —
 * the direction of travel for the live map's moving-pin arrow. Standard
 * great-circle initial-bearing formula, paired with gpsDistanceMeters()
 * above (same two-point GPS shape, $loadPins in war-room.php calls both on
 * the same $prevPing → $pin pair).
 */
function gpsBearingDegrees(float $lat1, float $lng1, float $lat2, float $lng2): float {
    $lat1Rad = deg2rad($lat1);
    $lat2Rad = deg2rad($lat2);
    $dLngRad = deg2rad($lng2 - $lng1);
    $y = sin($dLngRad) * cos($lat2Rad);
    $x = cos($lat1Rad) * sin($lat2Rad) - sin($lat1Rad) * cos($lat2Rad) * cos($dLngRad);
    $bearing = rad2deg(atan2($y, $x));
    return fmod($bearing + 360, 360);
}

/**
 * One position sample per this many seconds when measuring how far somebody
 * walked.
 *
 * Summing every ping would read ~360 rows per person per half hour — 14.000
 * rows on a forty-person mission — to answer a question that does not need
 * that resolution. Six points give a path length accurate enough to tell
 * "searching a slope" from "sitting in the vehicle", at one sixtieth of the
 * cost.
 */
const VITALS_MOVE_SAMPLE_SECONDS = 300;

/**
 * How far each person has moved recently, keyed by user id.
 *
 * Returns both numbers because they answer different questions and disagree
 * in the case that matters. A team sweeping a slope walks two kilometres and
 * ends up ninety metres from where it started: the path says they are
 * working, the straight line says they are not. Reporting only the straight
 * line would call a working team stuck, and only the path would miss a
 * volunteer pacing beside a vehicle.
 *
 * One query. The inner GROUP BY rides idx_pings_shift_time (shift_id,
 * created_at) for the range and returns at most seven rows per person, which
 * the primary-key join then resolves to coordinates.
 *
 * $sinceTs is ABSOLUTE rather than "minutes ago" because one of its two
 * callers is the Action Room's 5-second poll, whose payload is md5-hashed to
 * avoid re-sending 51KB to every open tab. A window that slides with NOW()
 * changes the answer on every tick, the hash never matches, and the whole
 * payload goes out twelve times a minute to everybody. The poll passes a
 * quantised boundary; the assistant, answering one question on demand, passes
 * whatever it likes.
 */
function volunteerMovementByUser(array $shiftBinds, int $sinceTs): array {
    if (!$shiftBinds) {
        return [];
    }
    $placeholders = implode(',', array_fill(0, count($shiftBinds), '?'));
    try {
        $rows = dbFetchAll(
            "SELECT s.user_id, p.lat, p.lng, UNIX_TIMESTAMP(p.created_at) AS ts
             FROM (SELECT user_id,
                          FLOOR(UNIX_TIMESTAMP(created_at) / ?) AS bucket,
                          MIN(id) AS pid
                     FROM volunteer_pings
                    WHERE shift_id IN ({$placeholders})
                      AND created_at >= FROM_UNIXTIME(?)
                    GROUP BY user_id, bucket) s
             JOIN volunteer_pings p ON p.id = s.pid
             ORDER BY s.user_id, s.bucket",
            array_merge([VITALS_MOVE_SAMPLE_SECONDS], $shiftBinds, [$sinceTs])
        );
    } catch (Exception $e) {
        error_log('[movement] query failed: ' . $e->getMessage());
        return [];
    }

    $byUser = [];
    foreach ($rows as $row) {
        $byUser[(int) $row['user_id']][] = [
            'lat' => (float) $row['lat'],
            'lng' => (float) $row['lng'],
            'ts'  => (int) $row['ts'],
        ];
    }

    $out = [];
    foreach ($byUser as $userId => $points) {
        // A single sample says nothing about movement — not "did not move",
        // which is what a zero here would be read as.
        if (count($points) < 2) {
            continue;
        }
        $path = 0.0;
        for ($i = 1; $i < count($points); $i++) {
            $path += gpsDistanceMeters(
                $points[$i - 1]['lat'], $points[$i - 1]['lng'],
                $points[$i]['lat'], $points[$i]['lng']
            );
        }
        $first = $points[0];
        $last  = $points[count($points) - 1];
        $out[$userId] = [
            'path'     => (int) round($path),
            'straight' => (int) round(gpsDistanceMeters($first['lat'], $first['lng'], $last['lat'], $last['lng'])),
            'minutes'  => (int) max(1, round(($last['ts'] - $first['ts']) / 60)),
        ];
    }
    return $out;
}

/**
 * Standard ray-casting point-in-polygon test (odd-number-of-crossings rule).
 * $geo is a ring of [lat, lng] pairs, same shape as every other polygon
 * stored in this app (mission_search_areas.geo etc.) — not GeoJSON's
 * [lng, lat] order. Flat-Cartesian on lat/lng, same accuracy tradeoff as the
 * point-to-segment projection in war-room.php's sector-split tool: not
 * geodesically exact, but well within tolerance at mission scale. Used by
 * checkRestrictedAreaBreach() below; no existing implementation elsewhere
 * in this codebase.
 */
function pointInPolygon(float $lat, float $lng, array $geo): bool {
    $inside = false;
    $n = count($geo);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $latI = (float) $geo[$i][0];
        $lngI = (float) $geo[$i][1];
        $latJ = (float) $geo[$j][0];
        $lngJ = (float) $geo[$j][1];
        $crosses = (($latI > $lat) !== ($latJ > $lat))
            && ($lng < ($lngJ - $lngI) * ($lat - $latI) / ($latJ - $latI) + $lngI);
        if ($crosses) {
            $inside = !$inside;
        }
    }
    return $inside;
}

/**
 * A point in the middle of a polygon — and guaranteed to be INSIDE it.
 *
 * The obvious answer is the area-weighted centroid, and for the rectangles and
 * pie slices the sector tool draws it is the right one. But a sector traced
 * around the shape of a gorge is concave, and the centroid of a concave shape
 * can sit outside it: the middle of a horseshoe is not in the horseshoe. Sent
 * a team as "the middle of your sector", such a point is on the wrong side of
 * a ridge from every part of the ground they were asked to search.
 *
 * So the centroid is tested, and when it falls outside, the midpoint of the
 * widest span of polygon along the centroid's own latitude is used instead —
 * cheap, always inside, and still recognisably "the middle" on a map.
 *
 * $geo is a ring of [lat, lng] pairs, the same shape pointInPolygon() takes.
 * Returns ['lat' => float, 'lng' => float] or null for anything that is not a
 * polygon.
 */
function polygonCentroid(array $geo): ?array {
    $ring = [];
    foreach ($geo as $p) {
        if (!is_array($p) || !isset($p[0], $p[1]) || !is_numeric($p[0]) || !is_numeric($p[1])) continue;
        $ring[] = [(float) $p[0], (float) $p[1]];
    }
    $n = count($ring);
    if ($n < 3) {
        // Two points is a line and one is a point: their middle is still a
        // perfectly good answer, and refusing would lose a real target.
        if ($n === 2) return ['lat' => ($ring[0][0] + $ring[1][0]) / 2, 'lng' => ($ring[0][1] + $ring[1][1]) / 2];
        if ($n === 1) return ['lat' => $ring[0][0], 'lng' => $ring[0][1]];
        return null;
    }

    // Standard area-weighted centroid, flat-Cartesian on lat/lng — the same
    // tradeoff pointInPolygon() already accepts at mission scale.
    $twiceArea = 0.0;
    $lat = 0.0;
    $lng = 0.0;
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $cross = $ring[$j][1] * $ring[$i][0] - $ring[$i][1] * $ring[$j][0];
        $twiceArea += $cross;
        $lat += ($ring[$j][0] + $ring[$i][0]) * $cross;
        $lng += ($ring[$j][1] + $ring[$i][1]) * $cross;
    }

    if (abs($twiceArea) > 1e-12) {
        $cLat = $lat / (3 * $twiceArea);
        $cLng = $lng / (3 * $twiceArea);
        if (pointInPolygon($cLat, $cLng, $ring)) {
            return ['lat' => $cLat, 'lng' => $cLng];
        }
    } else {
        // Degenerate ring (every vertex collinear): fall through to the mean,
        // which for a line is its middle.
        $cLat = array_sum(array_column($ring, 0)) / $n;
        $cLng = array_sum(array_column($ring, 1)) / $n;
        return ['lat' => $cLat, 'lng' => $cLng];
    }

    // Concave, and the centroid escaped. Cut the polygon with the horizontal
    // line through it and take the middle of the widest piece that is actually
    // polygon.
    $xs = [];
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        $latI = $ring[$i][0];
        $latJ = $ring[$j][0];
        if (($latI > $cLat) === ($latJ > $cLat)) continue;
        $xs[] = ($ring[$j][1] - $ring[$i][1]) * ($cLat - $latI) / ($latJ - $latI) + $ring[$i][1];
    }
    sort($xs);
    $bestMid = null;
    $bestSpan = -1.0;
    // Crossings pair up: inside, outside, inside… so every other gap is solid.
    for ($i = 0; $i + 1 < count($xs); $i += 2) {
        $span = $xs[$i + 1] - $xs[$i];
        if ($span > $bestSpan) {
            $bestSpan = $span;
            $bestMid = ($xs[$i] + $xs[$i + 1]) / 2;
        }
    }
    if ($bestMid !== null) {
        return ['lat' => $cLat, 'lng' => $bestMid];
    }

    // Nothing worked, which should not happen for a real ring. The first
    // vertex is on the polygon and is better than no target at all.
    return ['lat' => $ring[0][0], 'lng' => $ring[0][1]];
}

/**
 * Distance in meters from a point to the nearest edge of a polygon (0 if
 * the point is already inside — see pointInPolygon() above). Projects to a
 * local flat X/Y in meters centered on the query point itself, then takes
 * the minimum standard point-to-segment distance over every edge — same
 * flat-Cartesian-at-mission-scale tradeoff pointInPolygon()'s own doc
 * comment already accepts. Used for the Field Mode restricted-area
 * proximity card (no map there to just look at the polygon directly).
 */
/**
 * How far outside its sector a building may stand and still be filed there.
 *
 * A building ON the boundary, or dropped from a GPS fix taken beside it, is
 * legitimately a few metres out; refusing that would block somebody recording
 * a real building mid-operation. Past this it is not a rounding matter — it is
 * a building on the wrong side of a line, and the team clearing that sector
 * will never walk past it.
 */
const SECTOR_BUILDING_TOLERANCE_METRES = 30.0;

function pointToPolygonDistanceMeters(float $lat, float $lng, array $geo): float {
    if (pointInPolygon($lat, $lng, $geo)) {
        return 0.0;
    }

    $latDegPerMeter = 1 / 111320;
    $lngDegPerMeter = 1 / (111320 * max(0.01, cos(deg2rad($lat))));
    $toLocalMeters = fn($pLat, $pLng) => [
        ($pLng - $lng) / $lngDegPerMeter,
        ($pLat - $lat) / $latDegPerMeter,
    ];

    $minDist = INF;
    $n = count($geo);
    for ($i = 0, $j = $n - 1; $i < $n; $j = $i++) {
        [$x1, $y1] = $toLocalMeters($geo[$j][0], $geo[$j][1]);
        [$x2, $y2] = $toLocalMeters($geo[$i][0], $geo[$i][1]);
        $dx = $x2 - $x1;
        $dy = $y2 - $y1;
        $lenSq = $dx * $dx + $dy * $dy;
        $t = $lenSq > 0 ? max(0.0, min(1.0, (-$x1 * $dx - $y1 * $dy) / $lenSq)) : 0.0;
        $projX = $x1 + $t * $dx;
        $projY = $y1 + $t * $dy;
        $minDist = min($minDist, sqrt($projX * $projX + $projY * $projY));
    }
    return $minDist;
}

/**
 * Distance in meters from a point to a line segment A-B — same local-flat-
 * meters-centered-on-the-query-point projection and point-to-segment math as
 * the inner loop of pointToPolygonDistanceMeters() above, just for one
 * standalone segment instead of walking a polygon's edges. Used by
 * computeMissionSectorCoverage() below to credit the ground actually walked
 * *between* two consecutive GPS pings, not just the ping points themselves.
 */
function pointToSegmentDistanceMeters(float $lat, float $lng, float $latA, float $lngA, float $latB, float $lngB): float {
    $latDegPerMeter = 1 / 111320;
    $lngDegPerMeter = 1 / (111320 * max(0.01, cos(deg2rad($lat))));
    $ax = ($lngA - $lng) / $lngDegPerMeter;
    $ay = ($latA - $lat) / $latDegPerMeter;
    $bx = ($lngB - $lng) / $lngDegPerMeter;
    $by = ($latB - $lat) / $latDegPerMeter;
    $dx = $bx - $ax;
    $dy = $by - $ay;
    $lenSq = $dx * $dx + $dy * $dy;
    $t = $lenSq > 0 ? max(0.0, min(1.0, (-$ax * $dx - $ay * $dy) / $lenSq)) : 0.0;
    $projX = $ax + $t * $dx;
    $projY = $ay + $t * $dy;
    return sqrt($projX * $projX + $projY * $projY);
}

/** How close to a restricted LINE (a cliff edge) counts as being in breach of it. */
const RESTRICTED_LINE_BREACH_M = 10;

/**
 * Distance in meters from a point to an open polyline, the shortest of its segments.
 * The line twin of pointToPolygonDistanceMeters(): no inside, no closing edge.
 */
function pointToPolylineDistanceMeters(float $lat, float $lng, array $geo): float {
    $min = INF;
    for ($i = 0, $n = count($geo) - 1; $i < $n; $i++) {
        $min = min($min, pointToSegmentDistanceMeters($lat, $lng, (float) $geo[$i][0], (float) $geo[$i][1], (float) $geo[$i + 1][0], (float) $geo[$i + 1][1]));
    }
    return $min;
}

/**
 * The two operator-tunable limits of the automatic sector grid, read from
 * Settings and clamped to the hard ceilings in config.php.
 *
 * Functions rather than inline getSetting() calls because each is read in two
 * places that must never disagree — the endpoint that enforces the limit and
 * the page that renders it into the tool the coordinator sees — and a clamp
 * copy-pasted into the second of those is a clamp that will eventually be
 * edited in only one.
 *
 * MAX_GRID_CELLS is a ceiling nobody can raise past, not the number an
 * operation gets: every sector of a mission ships in full on every 5-second
 * poll to every open Action Room tab, at a measured 739 bytes each, so the
 * 120 default is already ~87KB a tick. GRID_SECTOR_SIZE_MAX_M plays the same
 * role for the size slider, whose lower end stays at the 150m the tool itself
 * offers. The floors here (10 cells, 200m) exist so a mistyped 0 cannot leave
 * the tool unable to produce anything at all.
 */
function gridMaxCells(): int {
    return max(10, min(MAX_GRID_CELLS, (int) getSetting('war_room_grid_max_cells', '120') ?: 120));
}

/**
 * Which unit the Action Room prints areas in: 'auto' (each group of figures
 * shown together picks the finest unit any of them needs), 'mid' (στρέμματα
 * in Greek, hectares in English — the language file decides, see
 * common.unit_area_mid_divisor) or 'm2' (square metres, always).
 *
 * Read here and rendered into war-room.php as AREA_UNIT_PREFERENCE, which
 * areaTierForGroup() in assets/js/war-room-utils.js consults. Anything not
 * recognised falls back to 'auto' rather than erroring, the same way the
 * ticker-position setting does.
 */
function areaUnitSetting(): string {
    $value = (string) getSetting('war_room_area_unit', 'auto');
    return in_array($value, ['auto', 'mid', 'm2'], true) ? $value : 'auto';
}
function gridMaxSectorSizeM(): int {
    return max(200, min(GRID_SECTOR_SIZE_MAX_M, (int) getSetting('war_room_grid_max_size_m', '900') ?: 900));
}

/**
 * Divides a search-area polygon into a grid of equal cells, keeping only the
 * cells whose CENTER falls inside the polygon. The pure geometry half of
 * mission-sector.php's generate_grid action — no database, no permission, no
 * request state, so it is testable on its own (tests/SectorGridTest.php).
 *
 * Mirrored in JS as gridCellsForPolygon() (assets/js/war-room-utils.js) for
 * the live preview in war-room.php's grid tool. The two MUST agree cell for
 * cell: the preview's button promises "Create 13 sectors" and the server is
 * what actually creates them, so a disagreement is a lie told to a
 * coordinator mid-callout. Both are pinned to the same fixture file,
 * tests/fixtures/grid-cases.json, asserted by PHPUnit and by node --test —
 * that shared fixture, not discipline, is what keeps them from drifting.
 *
 * $sizeM is a REQUEST, not a result. An area 3637m wide cannot hold whole
 * 500m cells, so cols = ceil(3637/500) = 8 and the cells come out 455m wide
 * — always smaller than asked, never larger, so a whole number of them
 * covers the area. Callers are expected to show actual_w_m/actual_h_m back
 * to the admin before anything is created: cell size drives sweep time and
 * crew allocation, so a 30% deviation nobody was shown is a planning error,
 * not a rounding detail.
 *
 * Cells are cut out of the bounding box in DEGREES, as an even cols x rows
 * split, rather than by stepping meters and converting back each time. That
 * keeps neighbouring cells exactly edge to edge with no accumulated rounding
 * gap, and keeps the PHP and JS results identical instead of merely close.
 * The real danger in "a grid in degrees" — a degree of longitude in Crete
 * being ~91km against ~111km for latitude, so an equal-degree step yields
 * "squares" a fifth longer than they are wide — is handled where it actually
 * bites: cols and rows are each derived from the bounding box measured in
 * METERS, so the cells come out square-ish on the ground. Same flat local
 * projection (111320 m/deg, times cos(lat) for longitude) as every other
 * own center latitude. The conversion itself is WGS84 (metersPerDegreeLat()
 * / metersPerDegreeLng() above), not the flat 111320 this used to carry for
 * both, which reported cells 0.34% taller and 0.11% narrower than the ground
 * they cover — a bias, not noise, and always in the same direction.
 *
 * $geo is a ring of [lat, lng] pairs — mission_search_areas.geo's own shape,
 * not GeoJSON's [lng, lat], same as pointInPolygon() above. Cells come back
 * in reading order (row 0 northernmost, column 0 westernmost), each a
 * 4-point ring [NW, NE, SE, SW] rounded to 6 decimals: ~11cm, far past GPS
 * precision, and it stops the 5-second poll from carrying fifteen
 * meaningless digits per corner for every cell of every grid.
 *
 * A degenerate area (all points identical, or a sliver with no width) yields
 * a 1x1 grid whose single cell has no inside to be centered in, so 'kept'
 * comes back 0. That is a real outcome, not an error to raise here — the
 * caller decides what to tell the admin (see generate_grid's grid.no_cells).
 */
/**
 * Metres per degree of latitude, and per degree of longitude at that
 * latitude, on the WGS84 ellipsoid. PHP twin of metersPerDegreeLat() /
 * metersPerDegreeLng() in assets/js/war-room-utils.js — see that file for
 * why the flat 111320 they replaced was a systematic 0.08%-0.24% overstatement
 * everywhere in Greece, worst in Crete.
 *
 * Used by buildSectorGridCells() below, which must agree with its JS twin
 * cell for cell (tests/fixtures/grid-cases.json), so the two have to be
 * changed together or CI fails.
 */
define('WGS84_A', 6378137.0);
define('WGS84_E2', 0.00669437999014);

function metersPerDegreeLat(float $latDeg): float {
    $sinLat = sin(deg2rad($latDeg));
    return deg2rad(1.0) * (WGS84_A * (1 - WGS84_E2)) / pow(1 - WGS84_E2 * $sinLat * $sinLat, 1.5);
}

function metersPerDegreeLng(float $latDeg): float {
    $sinLat = sin(deg2rad($latDeg));
    // cos clamped exactly as before, so a polygon at the pole cannot make
    // zero-width grid columns.
    $cosLat = max(0.01, cos(deg2rad($latDeg)));
    return deg2rad(1.0) * (WGS84_A / sqrt(1 - WGS84_E2 * $sinLat * $sinLat)) * $cosLat;
}

function buildSectorGridCells(array $geo, int $sizeM): array {
    $sizeM = max(GRID_SECTOR_SIZE_MIN_M, min(GRID_SECTOR_SIZE_MAX_M, $sizeM));

    $lats = array_map(fn($pt) => (float) $pt[0], $geo);
    $lngs = array_map(fn($pt) => (float) $pt[1], $geo);
    $minLat = min($lats);
    $maxLat = max($lats);
    $minLng = min($lngs);
    $maxLng = max($lngs);

    $centerLat = ($minLat + $maxLat) / 2;
    $mPerDegLat = metersPerDegreeLat($centerLat);
    $mPerDegLng = metersPerDegreeLng($centerLat);

    $bboxH = ($maxLat - $minLat) * $mPerDegLat;
    $bboxW = ($maxLng - $minLng) * $mPerDegLng;

    // The ratio is rounded before ceil() on both sides. It is the one place
    // where a last-bit difference between PHP's and JS's cos() would not stay
    // microscopic: on an area whose width divides exactly by the cell size,
    // 8.000000000000001 and 8.0 ceil to 9 and 8 — a whole extra column of
    // sectors on one side and not the other. 9 decimals of a ratio is half a
    // micron of ground; nothing real survives down there to be lost.
    $cols = max(1, (int) ceil(round($bboxW / $sizeM, 9)));
    $rows = max(1, (int) ceil(round($bboxH / $sizeM, 9)));

    $latStep = ($maxLat - $minLat) / $rows;
    $lngStep = ($maxLng - $minLng) / $cols;

    $cells = [];
    $dropped = [];
    for ($r = 0; $r < $rows; $r++) {
        $latTop = $maxLat - $r * $latStep;
        $latBottom = $maxLat - ($r + 1) * $latStep;
        for ($c = 0; $c < $cols; $c++) {
            $lngLeft = $minLng + $c * $lngStep;
            $lngRight = $minLng + ($c + 1) * $lngStep;
            // The center is the whole keep-or-drop rule: a cell more than
            // half outside the search area is not worth sending a crew to,
            // and one more than half inside is. Cheap, and it never leaves a
            // hole in the middle of the area the way an "entirely inside"
            // test would along every edge.
            $cell = [
                [round($latTop, 6), round($lngLeft, 6)],
                [round($latTop, 6), round($lngRight, 6)],
                [round($latBottom, 6), round($lngRight, 6)],
                [round($latBottom, 6), round($lngLeft, 6)],
            ];
            if (pointInPolygon(($latTop + $latBottom) / 2, ($lngLeft + $lngRight) / 2, $geo)) {
                $cells[] = $cell;
            } else {
                $dropped[] = $cell;
            }
        }
    }

    return [
        'cells'       => $cells,
        'dropped'     => $dropped,
        'cols'        => $cols,
        'rows'        => $rows,
        'total'       => $cols * $rows,
        'kept'        => count($cells),
        'requested_m' => $sizeM,
        'actual_w_m'  => round($bboxW / $cols, 1),
        'actual_h_m'  => round($bboxH / $rows, 1),
    ];
}

/**
 * Spatial index over the pings and walked segments a coverage sweep has to
 * test cells against, bucketed at sweep-radius resolution.
 *
 * Both coverage functions below grid-sample an area and ask, per cell, "did
 * anyone walk within $sweepRadiusMeters of here". They used to answer that by
 * scanning every ping and then every segment, breaking on the first hit — so a
 * COVERED cell was cheap but an UNCOVERED one paid for the full list twice,
 * and on a large, thinly-walked area almost every cell is uncovered. Measured
 * on the demo mission's 7km sector with only 180 pings: the grid itself and
 * pointInPolygon() together cost 0,13s, the covered-check 25s.
 *
 * Shared by both rather than copied into each, so the two can never drift into
 * disagreeing about what "covered" means — the same reasoning the activity-feed
 * scope fragments further up this file are shared for.
 */
function coverageSpatialIndex(array $points, array $segments, float $bucketLat, float $bucketLng): array {
    $key = fn($la, $ln) => ((int) floor($la / $bucketLat)) . ':' . ((int) floor($ln / $bucketLng));

    $pointBuckets = [];
    foreach ($points as $p) {
        $pointBuckets[$key($p['lat'], $p['lng'])][] = $p;
    }

    // A segment is registered in every bucket it passes through, not just the
    // two holding its endpoints — a walked leg crossing a cell must be visible
    // to that cell even when both of its ends are far away. Sampled at half a
    // bucket so none in between is stepped over.
    $segmentBuckets = [];
    foreach ($segments as $s) {
        $spanLat = $s['lat2'] - $s['lat1'];
        $spanLng = $s['lng2'] - $s['lng1'];
        $samples = (int) max(1, ceil(2 * max(abs($spanLat) / $bucketLat, abs($spanLng) / $bucketLng)));
        $seenKeys = [];
        for ($k = 0; $k <= $samples; $k++) {
            $bucket = $key($s['lat1'] + $spanLat * $k / $samples, $s['lng1'] + $spanLng * $k / $samples);
            if (!isset($seenKeys[$bucket])) {
                $seenKeys[$bucket] = true;
                $segmentBuckets[$bucket][] = $s;
            }
        }
    }

    return ['points' => $pointBuckets, 'segments' => $segmentBuckets];
}

/**
 * Was this cell walked? Answers from coverageSpatialIndex() above, looking only
 * at the buckets that could possibly hold something in range.
 *
 * The neighbourhood is +/-2 buckets, not +/-1: one bucket covers the sweep
 * radius itself, the second absorbs the half-bucket sampling error in that
 * function's segment rasterisation. Anything genuinely within reach of this
 * cell is therefore guaranteed to sit in one of the buckets examined here.
 */
function coverageCellIsCovered(float $cellLat, float $cellLng, array $index, float $bucketLat, float $bucketLng, float $sweepRadiusMeters): bool {
    $ci = (int) floor($cellLat / $bucketLat);
    $cj = (int) floor($cellLng / $bucketLng);

    for ($di = -2; $di <= 2; $di++) {
        for ($dj = -2; $dj <= 2; $dj++) {
            $bucket = ($ci + $di) . ':' . ($cj + $dj);
            foreach ($index['points'][$bucket] ?? [] as $p) {
                if (gpsDistanceMeters($cellLat, $cellLng, $p['lat'], $p['lng']) <= $sweepRadiusMeters) {
                    return true;
                }
            }
            foreach ($index['segments'][$bucket] ?? [] as $s) {
                if (pointToSegmentDistanceMeters($cellLat, $cellLng, $s['lat1'], $s['lng1'], $s['lat2'], $s['lng2']) <= $sweepRadiusMeters) {
                    return true;
                }
            }
        }
    }

    return false;
}

/**
 * Verified Coverage — what a GPS track PROVES depends on the ground it was
 * walked on, so the same track is measured differently on different ground.
 *
 * The first version used one flat 25 m "a searcher sees this far" radius
 * everywhere, and measured on synthetic walks it said:
 *   - 84% for a team that walked every street of a city block whose buildings
 *     (64% of the ground) nobody entered — the radius reached through the walls;
 *   - the same 100% for a track of 8 m fixes and one of 100 m fixes, the latter
 *     being a position known only to within four sweep radii;
 *   - a straight swept corridor between two fixes 25 minutes apart.
 * None of that is wrong for open country, which is what 25 m was a guess about,
 * and open country therefore keeps exactly those numbers ('rural'). What changes
 * is that the area says what kind of ground it is, and the ground sets:
 *
 *   radius_m        how far from the track a cell still counts as seen. Walls
 *                   cut a street searcher's view; rock, scrub and slope cut a
 *                   mountain searcher's.
 *   max_accuracy_m  the vaguest fix still believed. A fix is only evidence of
 *                   ground within its own uncertainty, so on ground with a small
 *                   radius a 90 m fix proves nothing. (Urban canyons and gorges
 *                   are also exactly where phones report poor fixes.)
 *   max_gap_s       the longest silence between two fixes of one person that is
 *                   still drawn as a walked line. Open ground is walked roughly
 *                   straight; streets and mountain paths are not, and signal is
 *                   lost in gorges and between buildings, so a straight line over
 *                   a long gap there is invention.
 *   warn_below      the percentage under which a sector marked completed gets the
 *                   ⚠️. 60 is the old threshold; a fully walked city sector
 *                   cannot reach it because the buildings are not walked, so
 *                   applying it there would flag every finished sector.
 *
 * These are starting values of the same standing as the old flat 25 m: they come
 * from how sweep width behaves in search-and-rescue practice, not from this
 * app's own data. They live in one table so a real exercise can tune them in
 * one place. 'rural' is deliberately the historical behaviour, unchanged.
 *
 * Buildings are the part a radius cannot express. A building registered on a
 * sector (mission_sector_buildings) cannot be walked into, and is checked through
 * its own floor checklist (the 🏢 figure beside the 🛰️ one), so the ground within
 * COVERAGE_BUILDING_EXCLUSION_M of it is left out of BOTH counts rather than being
 * called covered because somebody walked past the wall.
 */
const COVERAGE_TERRAIN_PROFILES = [
    'rural'    => ['radius_m' => 25, 'max_accuracy_m' => 100, 'max_gap_s' => 1800, 'warn_below' => 60],
    'mountain' => ['radius_m' => 15, 'max_accuracy_m' => 50,  'max_gap_s' => 300,  'warn_below' => 45],
    'urban'    => ['radius_m' => 10, 'max_accuracy_m' => 30,  'max_gap_s' => 120,  'warn_below' => 30],
];
const COVERAGE_BUILDING_EXCLUSION_M = 15;

/**
 * The terrain a sector is measured as: the one its area was given, and when the
 * area has none, urban if the sector carries registered buildings (it is an urban
 * checklist sector by definition) and open country otherwise. That last rule is
 * what every sector was measured as before the area could say.
 */
function coverageEffectiveTerrain(?string $areaTerrain, bool $sectorHasBuildings): string {
    if ($areaTerrain !== null && isset(COVERAGE_TERRAIN_PROFILES[$areaTerrain])) {
        return $areaTerrain;
    }
    return $sectorHasBuildings ? 'urban' : 'rural';
}

/**
 * Turn ping rows (ordered by user, then time) into the two things a cell can be
 * tested against: the fixes themselves, and the "walked segments" between two
 * consecutive fixes of the same person.
 *
 * Walked segments exist because a team is several people but usually one phone
 * actively pinging, and that phone may only ping every 20-30s while its carrier
 * keeps moving — crediting only the exact ping points under-counted the ground
 * genuinely swept between them. Consecutive fixes from the SAME user_id within
 * $maxGapSeconds become a segment; a wider gap (lost signal, a different sector
 * entirely) is deliberately left as two disconnected points instead of a
 * straight line through ground nobody actually walked. For open country the
 * mission owner chose that cutoff (30 min); see COVERAGE_TERRAIN_PROFILES for
 * the other grounds.
 *
 * A fix vaguer than $maxAccuracyMeters is skipped before anything else, so it
 * neither counts as a point nor ends or starts a segment — the gap rule then
 * sees the silence it really was.
 */
function coverageTracksFromPings(array $pingRows, int $maxGapSeconds, float $maxAccuracyMeters): array {
    $points = [];
    $segments = [];
    $prevByUser = [];
    foreach ($pingRows as $row) {
        if (isset($row['accuracy_meters']) && (float) $row['accuracy_meters'] > $maxAccuracyMeters) {
            continue;
        }
        $uid = (int) $row['user_id'];
        $lat = (float) $row['lat'];
        $lng = (float) $row['lng'];
        $points[] = ['lat' => $lat, 'lng' => $lng];
        if (isset($prevByUser[$uid])) {
            $gapSeconds = strtotime($row['created_at']) - strtotime($prevByUser[$uid]['created_at']);
            if ($gapSeconds >= 0 && $gapSeconds <= $maxGapSeconds) {
                $segments[] = [
                    'lat1' => $prevByUser[$uid]['lat'], 'lng1' => $prevByUser[$uid]['lng'],
                    'lat2' => $lat, 'lng2' => $lng,
                ];
            }
        }
        $prevByUser[$uid] = ['lat' => $lat, 'lng' => $lng, 'created_at' => $row['created_at']];
    }
    return ['points' => $points, 'segments' => $segments];
}

/**
 * Verified Coverage for ONE polygon — the pure core of
 * computeMissionSectorCoverage(), taking the polygon, the tracks and the
 * terrain profile instead of reading them from the database.
 *
 * Grid-samples the polygon at a derived resolution: a cell counts toward the
 * denominator when its center is inside the polygon (pointInPolygon() above),
 * and counts as covered when it's within the profile's radius of either a
 * trusted ping (gpsDistanceMeters()) or a walked segment
 * (pointToSegmentDistanceMeters() above). This is a deliberate approximation (no
 * polygon clipping/union math) rather than exact geometry — nothing in this
 * codebase uses a GIS library or DB spatial functions (the latter has already
 * bitten this repo once via MariaDB-vs-MySQL syntax gaps, see schema.sql
 * history), and approximate is plenty for a decision-support signal.
 *
 * Ping attribution is purely spatial + mission-wide, NOT filtered by which team
 * is currently assigned to the sector: mission_search_sectors.team_id has no
 * time-versioned history (a mid-mission reassignment doesn't always write a
 * mission_sector_status_log row — see the `assign` action), so reconstructing
 * "was the *assigned* team here" would have real gaps. "Was a GPS-tracked person
 * physically here" is both simpler and more honest.
 *
 * $buildings is a list of [lat, lng] points of registered buildings; see
 * COVERAGE_BUILDING_EXCLUSION_M.
 *
 * @return array{percent:int, gap_cells:array, total_cells:int, covered_cells:int, excluded_cells:int}
 */
function coverageSweepPolygon(array $geo, array $tracks, array $profile, array $buildings = []): array {
    $sweepRadiusMeters = $profile['radius_m'];

    $lats = array_column($geo, 0);
    $lngs = array_column($geo, 1);
    $minLat = min($lats);
    $maxLat = max($lats);
    $minLng = min($lngs);
    $maxLng = max($lngs);

    // meters -> degrees, latitude-adjusted for longitude — same
    // flat-Cartesian tradeoff pointInPolygon()'s own doc comment
    // already accepts as fine at mission scale.
    $midLat = ($minLat + $maxLat) / 2;
    $latDegPerMeter = 1 / 111320;
    $lngDegPerMeter = 1 / (111320 * max(0.01, cos(deg2rad($midLat))));

    $bufferLat = $sweepRadiusMeters * $latDegPerMeter;
    $bufferLng = $sweepRadiusMeters * $lngDegPerMeter;
    $bboxMinLat = $minLat - $bufferLat;
    $bboxMaxLat = $maxLat + $bufferLat;
    $bboxMinLng = $minLng - $bufferLng;
    $bboxMaxLng = $maxLng + $bufferLng;

    // Cheap numeric pre-filter before any Haversine/segment calls below
    // — a mission-wide ping pool can be a few thousand rows, most of
    // them nowhere near this one sector.
    $inBbox = fn($lat, $lng) =>
        $lat >= $bboxMinLat && $lat <= $bboxMaxLat && $lng >= $bboxMinLng && $lng <= $bboxMaxLng;

    $nearbyPoints = array_values(array_filter($tracks['points'], fn($p) => $inBbox($p['lat'], $p['lng'])));
    // A segment counts as nearby if either endpoint does — cheap and
    // consistent with the point pre-filter above; a segment that clips
    // through the bbox with both endpoints just outside it is a real
    // miss, but rare enough (needs a walked leg longer than roughly
    // 2x the sweep radius landing exactly either side) not to be worth
    // a heavier segment-bbox-intersection test here.
    $nearbySegments = array_values(array_filter($tracks['segments'], fn($s) =>
        $inBbox($s['lat1'], $s['lng1']) || $inBbox($s['lat2'], $s['lng2'])
    ));

    // Bound the cell count instead of the sector size: at most 150 steps
    // along each axis, so any sector costs at most ~22.500 cells however
    // large an admin drew it. Small sectors keep the full 10m resolution;
    // only ones too big to grid finely get a coarser cell. A sector used to be
    // gridded at a flat 10m on the assumption that hand-drawn sectors are
    // naturally small, which they are not: the demo mission's own search sector
    // is 7km x 7km, 491.118 cells at 10m, and that endpoint ran into PHP's
    // max_execution_time and returned a 500 on 181 pings. This mirrors exactly
    // what computeMissionRingCoverage() below does ($maxRadius / 150).
    $sectorHeightMeters = ($maxLat - $minLat) / $latDegPerMeter;
    $sectorWidthMeters  = ($maxLng - $minLng) / $lngDegPerMeter;
    $gridStepMeters = max(10, (int) round(max($sectorHeightMeters, $sectorWidthMeters) / 150));

    $stepLat = $gridStepMeters * $latDegPerMeter;
    $stepLng = $gridStepMeters * $lngDegPerMeter;

    $bucketLat = $sweepRadiusMeters * $latDegPerMeter;
    $bucketLng = $sweepRadiusMeters * $lngDegPerMeter;
    $coverageIndex = coverageSpatialIndex($nearbyPoints, $nearbySegments, $bucketLat, $bucketLng);

    $exclusionLat = COVERAGE_BUILDING_EXCLUSION_M * $latDegPerMeter;
    $exclusionLng = COVERAGE_BUILDING_EXCLUSION_M * $lngDegPerMeter;

    $totalCells = 0;
    $coveredCells = 0;
    $excludedCells = 0;
    $gapCells = [];

    // Always grid-sample, even with zero nearby pings — a completely
    // unwalked sector must still resolve to a real 0%, not be skipped.
    for ($lat = $minLat; $lat <= $maxLat; $lat += $stepLat) {
        for ($lng = $minLng; $lng <= $maxLng; $lng += $stepLng) {
            $cellLat = $lat + $stepLat / 2;
            $cellLng = $lng + $stepLng / 2;
            if (!pointInPolygon($cellLat, $cellLng, $geo)) {
                continue;
            }

            // Ground inside a registered building: nobody can walk it, and its
            // own checklist answers for it. Numeric box first, real distance
            // only for the few cells that pass it.
            $insideBuilding = false;
            foreach ($buildings as $b) {
                if (abs($cellLat - $b[0]) <= $exclusionLat && abs($cellLng - $b[1]) <= $exclusionLng
                    && gpsDistanceMeters($cellLat, $cellLng, $b[0], $b[1]) <= COVERAGE_BUILDING_EXCLUSION_M) {
                    $insideBuilding = true;
                    break;
                }
            }
            if ($insideBuilding) {
                $excludedCells++;
                continue;
            }
            $totalCells++;

            $covered = coverageCellIsCovered($cellLat, $cellLng, $coverageIndex, $bucketLat, $bucketLng, $sweepRadiusMeters);
            if ($covered) {
                $coveredCells++;
            } else {
                $gapCells[] = [
                    round($lat, 7), round($lng, 7),
                    round($lat + $stepLat, 7), round($lng + $stepLng, 7),
                ];
            }
        }
    }

    return [
        'percent'        => $totalCells > 0 ? (int) round($coveredCells / $totalCells * 100) : 0,
        'gap_cells'      => $gapCells,
        'total_cells'    => $totalCells,
        'covered_cells'  => $coveredCells,
        'excluded_cells' => $excludedCells,
    ];
}

/**
 * Whether $userId may see Verified Coverage for exactly this ONE sector —
 * the AR ground-paint layer's gate (war-room-ar.js, mission-sector-coverage.php),
 * narrower than the admin-only $canManageWarRoom gate the rest of this feature
 * uses. "Theirs" is mission_search_sectors.team_id, the same assignment the
 * dispatch/order system already keys off; being on no team, or on a team
 * that is not this sector's, answers false exactly like an outsider would.
 */
function canViewOwnSectorCoverage(int $missionId, int $sectorId, int $userId): bool {
    $myTeamId = getUserTeamIdForMission($missionId, $userId);
    if (!$myTeamId) {
        return false;
    }
    $sectorTeamId = dbFetchValue(
        "SELECT team_id FROM mission_search_sectors WHERE id = ? AND mission_id = ?",
        [$sectorId, $missionId]
    );
    return $sectorTeamId !== null && (int) $sectorTeamId === $myTeamId;
}

/**
 * Verified Coverage — ground-truth swept-area estimate for search sectors,
 * entirely independent of the self-reported status a team leader taps. Each
 * sector is measured with the profile of its area's terrain (see
 * COVERAGE_TERRAIN_PROFILES) and the entry says which one it used, so the badge
 * can state its basis instead of presenting one number as if the ground did not
 * matter.
 */
function computeMissionSectorCoverage(int $missionId): array {
    $sectors = dbFetchAll(
        "SELECT s.id, s.geo, s.tactic, a.terrain
         FROM mission_search_sectors s
         JOIN mission_search_areas a ON a.id = s.area_id
         WHERE s.mission_id = ?",
        [$missionId]
    );
    if (empty($sectors)) {
        return [];
    }

    $sectorIds = array_map(fn($s) => (int) $s['id'], $sectors);
    $placeholders = implode(',', array_fill(0, count($sectorIds), '?'));
    $buildingsBySector = [];
    foreach (dbFetchAll(
        "SELECT sector_id, lat, lng FROM mission_sector_buildings WHERE sector_id IN ($placeholders)",
        $sectorIds
    ) as $b) {
        $buildingsBySector[(int) $b['sector_id']][] = [(float) $b['lat'], (float) $b['lng']];
    }

    // Loosest accuracy any terrain accepts; each terrain then tightens it itself
    // in coverageTracksFromPings().
    $loosestAccuracy = max(array_column(COVERAGE_TERRAIN_PROFILES, 'max_accuracy_m'));
    $pingRows = dbFetchAll(
        "SELECT vp.user_id, vp.lat, vp.lng, vp.accuracy_meters, vp.created_at FROM volunteer_pings vp
         JOIN shifts s ON s.id = vp.shift_id
         WHERE s.mission_id = ? AND (vp.accuracy_meters IS NULL OR vp.accuracy_meters <= ?)
         ORDER BY vp.user_id, vp.created_at",
        [$missionId, $loosestAccuracy]
    );

    $tracksByTerrain = [];
    $result = [];
    foreach ($sectors as $sector) {
        $geo = json_decode($sector['geo'], true);
        if (!is_array($geo) || count($geo) < 3) {
            continue;
        }

        $buildings = $buildingsBySector[(int) $sector['id']] ?? [];
        $terrain = coverageEffectiveTerrain(sectorCoverageTerrain($sector['tactic'], $sector['terrain']), !empty($buildings));
        $profile = COVERAGE_TERRAIN_PROFILES[$terrain];
        $tracksByTerrain[$terrain] ??= coverageTracksFromPings($pingRows, $profile['max_gap_s'], $profile['max_accuracy_m']);

        $swept = coverageSweepPolygon($geo, $tracksByTerrain[$terrain], $profile, $buildings);

        $result[(int) $sector['id']] = [
            'percent'    => $swept['percent'],
            'gap_cells'  => $swept['gap_cells'],
            'terrain'    => $terrain,
            'radius_m'   => $profile['radius_m'],
            'warn_below' => $profile['warn_below'],
        ];
    }

    return $result;
}

/**
 * Same "Verified Coverage" idea as computeMissionSectorCoverage() above, but
 * for the 4 concentric LPB search rings (includes/lpb-rings.php) instead of
 * hand-drawn sector polygons. Unlike sectors, rings have no DB row of their
 * own — they're derived purely from mission_missing_persons + LPB_RING_TABLE,
 * the same way war-room.php's renderSearchRingsLayer() computes them
 * client-side — so this function re-derives the same center+radii itself and
 * keys its result by ring index (0-3, matching the existing pct=[25,50,75,95]
 * ordering already used client-side) rather than a database id.
 *
 * A ring is measured as open country, whatever lies in it: it is a disc of
 * kilometres cut across every kind of ground, and nothing says which. That
 * makes the ring figure the optimistic one over mountain or town; the AI digest
 * says so in its own note.
 *
 * Deliberately simpler than the sector version in two ways:
 *  - Single grid pass over the LARGEST ring's bounding box, bucketing each
 *    cell's covered/not-covered status into every ring whose radius contains
 *    it (rings are concentric — ring i's disc is a strict subset of ring
 *    i+1's), rather than 4 independent passes. Cuts the dominant cost
 *    (the per-cell nearby-ping scan) roughly 4x.
 *  - Flat-Cartesian distance instead of gpsDistanceMeters()'s Haversine for
 *    the ring-membership test itself (not the covered-check, which still
 *    uses the real Haversine/segment helpers) — cheaper, and the same
 *    approximation pointToSegmentDistanceMeters() already makes at this
 *    scale.
 *  - No gap_cells: wasn't asked for, and a multi-km-radius disc's gap set
 *    would be "almost the whole grid" — a real payload/SVG-node risk sector
 *    coverage never faces since hand-drawn sectors are naturally small.
 *
 * RING_COVERAGE_MAX_RADIUS_METERS (includes/lpb-rings.php) skips computing a
 * ring entirely once its radius exceeds that cap — grid cell count is
 * already bounded regardless of radius (see $gridStepMeters below), but the
 * covered-check cost scales with how many volunteer_pings fall inside the
 * ring's bbox, and a ring's bbox — unlike a hand-drawn sector's — has zero
 * admin discretion capping how large it gets.
 */
function computeMissionRingCoverage(int $missionId): array {
    $person = loadMissingPersonForMission($missionId);
    if (!$person || $person['last_seen_lat'] === null || $person['last_seen_lng'] === null) {
        return [];
    }
    $radii = LPB_RING_TABLE[$person['subject_category'] ?? ''] ?? null;
    if (!$radii) {
        return [];
    }

    $centerLat = $person['last_seen_lat'];
    $centerLng = $person['last_seen_lng'];
    $maxRadius = max($radii);
    if ($maxRadius > RING_COVERAGE_MAX_RADIUS_METERS) {
        // Still compute the rings that DO fit under the cap, if any —
        // e.g. a category whose 25%/50% rings are small but 95% is huge
        // shouldn't lose its inner badges just because the outer one is
        // too expensive to grid-sample.
        $maxRadius = RING_COVERAGE_MAX_RADIUS_METERS;
    }

    $profile = COVERAGE_TERRAIN_PROFILES['rural'];
    $sweepRadiusMeters = $profile['radius_m'];
    $gridStepMeters = max(10, (int) round($maxRadius / 150));

    $pingRows = dbFetchAll(
        "SELECT vp.user_id, vp.lat, vp.lng, vp.accuracy_meters, vp.created_at FROM volunteer_pings vp
         JOIN shifts s ON s.id = vp.shift_id
         WHERE s.mission_id = ? AND (vp.accuracy_meters IS NULL OR vp.accuracy_meters <= ?)
         ORDER BY vp.user_id, vp.created_at",
        [$missionId, $profile['max_accuracy_m']]
    );
    $tracks = coverageTracksFromPings($pingRows, $profile['max_gap_s'], $profile['max_accuracy_m']);
    $points = $tracks['points'];
    $segments = $tracks['segments'];

    $latDegPerMeter = 1 / 111320;
    $lngDegPerMeter = 1 / (111320 * max(0.01, cos(deg2rad($centerLat))));

    $bufferLat = $sweepRadiusMeters * $latDegPerMeter;
    $bufferLng = $sweepRadiusMeters * $lngDegPerMeter;
    $radiusLat = $maxRadius * $latDegPerMeter;
    $radiusLng = $maxRadius * $lngDegPerMeter;
    $bboxMinLat = $centerLat - $radiusLat - $bufferLat;
    $bboxMaxLat = $centerLat + $radiusLat + $bufferLat;
    $bboxMinLng = $centerLng - $radiusLng - $bufferLng;
    $bboxMaxLng = $centerLng + $radiusLng + $bufferLng;

    $inBbox = fn($lat, $lng) =>
        $lat >= $bboxMinLat && $lat <= $bboxMaxLat && $lng >= $bboxMinLng && $lng <= $bboxMaxLng;

    $nearbyPoints = array_values(array_filter($points, fn($p) => $inBbox($p['lat'], $p['lng'])));
    $nearbySegments = array_values(array_filter($segments, fn($s) =>
        $inBbox($s['lat1'], $s['lng1']) || $inBbox($s['lat2'], $s['lng2'])
    ));

    $stepLat = $gridStepMeters * $latDegPerMeter;
    $stepLng = $gridStepMeters * $lngDegPerMeter;

    // Same spatial index the sector sweep uses — this loop had the identical
    // full-list-scan-per-uncovered-cell cost, and with four concentric rings
    // gridded in one pass it was the slower of the two: 20,5s of the coverage
    // endpoint's response on the demo mission, against 0,38s for the sectors.
    $bucketLat = $sweepRadiusMeters * $latDegPerMeter;
    $bucketLng = $sweepRadiusMeters * $lngDegPerMeter;
    $coverageIndex = coverageSpatialIndex($nearbyPoints, $nearbySegments, $bucketLat, $bucketLng);

    $totalByRing = [0, 0, 0, 0];
    $coveredByRing = [0, 0, 0, 0];

    for ($lat = $centerLat - $radiusLat; $lat <= $centerLat + $radiusLat; $lat += $stepLat) {
        for ($lng = $centerLng - $radiusLng; $lng <= $centerLng + $radiusLng; $lng += $stepLng) {
            $cellLat = $lat + $stepLat / 2;
            $cellLng = $lng + $stepLng / 2;

            // Flat-Cartesian distance-from-center in meters — cheap
            // membership test, evaluated before any Haversine/segment call.
            $dx = ($cellLng - $centerLng) / $lngDegPerMeter;
            $dy = ($cellLat - $centerLat) / $latDegPerMeter;
            $distMeters = sqrt($dx * $dx + $dy * $dy);
            if ($distMeters > $maxRadius) {
                continue;
            }

            $covered = coverageCellIsCovered($cellLat, $cellLng, $coverageIndex, $bucketLat, $bucketLng, $sweepRadiusMeters);

            // Bucket this one cell's already-computed status into every
            // ring whose radius contains it — rings are concentric, so a
            // cell inside the 25% ring is also inside 50%/75%/95%.
            for ($i = 0; $i < 4; $i++) {
                if ($radii[$i] > RING_COVERAGE_MAX_RADIUS_METERS || $distMeters > $radii[$i]) {
                    continue;
                }
                $totalByRing[$i]++;
                if ($covered) {
                    $coveredByRing[$i]++;
                }
            }
        }
    }

    $result = [];
    for ($i = 0; $i < 4; $i++) {
        if ($radii[$i] > RING_COVERAGE_MAX_RADIUS_METERS) {
            continue; // no percent for a ring too large to have been sampled
        }
        $result[$i] = [
            'percent' => $totalByRing[$i] > 0 ? (int) round($coveredByRing[$i] / $totalByRing[$i] * 100) : 0,
        ];
    }
    return $result;
}

/**
 * War Room: each team's current position, taken as the most recent ping
 * among its current members — same "team is one unit" convention and same
 * per-team join shape as computeDispatchEta() above, just without that
 * function's OSRM/cache machinery (this is plain Haversine, cheap enough to
 * run fresh every poll tick for the handful of teams a mission typically
 * has). Teams with no ping yet are silently omitted, not returned with a
 * null position — callers (Nearby Teams, Team Distances) both treat
 * "not in this array" as the correct empty state.
 */
function loadTeamPositionsForMission(int $missionId, array $continuousFieldMinutesByVolunteerId = []): array {
    $teams = dbFetchAll(
        "SELECT id, codename, team_number, color FROM mission_teams WHERE mission_id = ? ORDER BY codename",
        [$missionId]
    );

    // Every team's most recent ping in one query, not one query per team.
    // The per-team version read and sorted every ping belonging to that
    // team's members to pick a single row, so it cost O(pings) and ran once
    // per team on every 5s Action Room poll: 34ms x 6 teams = 204ms on a
    // mission with 100.000 pings.
    //
    // The derived table is the same loose-index-scan shape $loadPins uses in
    // war-room.php (one index entry per volunteer, not one per ping), and the
    // mission's shift ids are again passed as an explicit IN list because a
    // join or subquery there loses that index. The global newest ping of a
    // team is necessarily the latest ping of whoever made it, so ranking each
    // member's latest ping picks the identical row the old ORDER BY ... LIMIT 1
    // did — newest first, first row per team wins.
    $shiftIds = array_column(
        dbFetchAll("SELECT id FROM shifts WHERE mission_id = ?", [$missionId]),
        'id'
    ) ?: [0];
    $shiftPlaceholders = implode(',', array_fill(0, count($shiftIds), '?'));
    $pingByTeamId = [];
    foreach (dbFetchAll(
        "SELECT mtm.team_id, vp.user_id, vp.lat, vp.lng, vp.created_at, vp.battery_level
         FROM (SELECT user_id, shift_id, MAX(id) AS max_id
                 FROM volunteer_pings
                WHERE shift_id IN ({$shiftPlaceholders})
                GROUP BY " . pingLatestGroupBy() . ") l
         JOIN volunteer_pings vp ON vp.id = l.max_id
         JOIN mission_team_members mtm ON mtm.user_id = vp.user_id AND mtm.mission_id = ?
         JOIN mission_action_room_participants arp
              ON arp.mission_id = mtm.mission_id AND arp.user_id = vp.user_id
         ORDER BY vp.created_at DESC",
        array_merge($shiftIds, [$missionId])
    ) as $pingRow) {
        $rowTeamId = (int) $pingRow['team_id'];
        if (!isset($pingByTeamId[$rowTeamId])) {
            $pingByTeamId[$rowTeamId] = $pingRow;
        }
    }

    $positions = [];
    foreach ($teams as $team) {
        $ping = $pingByTeamId[(int) $team['id']] ?? null;
        if (!$ping) {
            continue;
        }
        $positions[] = [
            'team_id' => (int) $team['id'],
            'label' => teamLabel($team['codename'], $team['team_number']),
            'color' => $team['color'],
            'lat' => (float) $ping['lat'],
            'lng' => (float) $ping['lng'],
            // Includes the date — same reasoning as the live pin popup's own
            // 'time' field (war-room.php's $loadPins): a team's last-known
            // ping can be from a different day than "now".
            'time' => date('H:i d/m/Y', strtotime($ping['created_at'])),
            // The same moment, absolute (v3.437.0): the destination arcs hand it
            // to the page, which works out "7 minutes ago" itself. An age worked
            // out here would change on every poll and defeat the payload hash.
            'ts' => (int) strtotime($ping['created_at']),
            'is_stale' => (time() - strtotime($ping['created_at'])) > warRoomPingStaleThresholdSeconds(),
            // Battery of whoever on the team most recently reported in — a
            // reasonable proxy for "is this team's tracking about to go dark".
            'battery_level' => $ping['battery_level'] !== null ? (int) $ping['battery_level'] : null,
            // Fatigue of whoever's ping this position is based on — same
            // "reasonable proxy, not a guarantee" tradeoff already accepted
            // for battery_level just above.
            'continuous_field_minutes' => $continuousFieldMinutesByVolunteerId[(int) $ping['user_id']] ?? null,
        ];
    }
    return $positions;
}

/**
 * War Room: every pairwise distance between teams that currently have a
 * position (i<j, not the full N² — a mission with 4 teams has 6 pairs, not
 * 16). Sorted nearest-first since the closest pair is usually the most
 * operationally relevant ("are these two close enough to support each
 * other"). Feeds the Team Distances section next to the Teams panel.
 */
function computeTeamDistanceMatrix(array $teamPositions): array {
    $matrix = [];
    $count = count($teamPositions);
    for ($i = 0; $i < $count; $i++) {
        for ($j = $i + 1; $j < $count; $j++) {
            $a = $teamPositions[$i];
            $b = $teamPositions[$j];
            $aBat = $a['battery_level'] ?? null;
            $bBat = $b['battery_level'] ?? null;
            $aFatigue = $a['continuous_field_minutes'] ?? null;
            $bFatigue = $b['continuous_field_minutes'] ?? null;
            $matrix[] = [
                'a_label' => $a['label'], 'a_color' => $a['color'],
                'b_label' => $b['label'], 'b_color' => $b['color'],
                // The two ends, so the live map's «Αποστάσεις μεταξύ ομάδων»
                // can draw exactly the pairs and figures this panel lists,
                // from the same team positions, rather than work out its own.
                'a_lat' => $a['lat'], 'a_lng' => $a['lng'], 'a_time' => $a['time'] ?? null,
                'b_lat' => $b['lat'], 'b_lng' => $b['lng'], 'b_time' => $b['time'] ?? null,
                'distance_m' => gpsDistanceMeters($a['lat'], $a['lng'], $b['lat'], $b['lng']),
                'is_stale' => $a['is_stale'] || $b['is_stale'],
                // Worse (lower) of the two sides wins — mirrors the is_stale
                // OR-rollup just above.
                'battery_level' => ($aBat !== null && $bBat !== null) ? min($aBat, $bBat) : ($aBat ?? $bBat),
                // Worse (HIGHER) of the two sides wins — opposite of
                // battery_level above, since for fatigue more minutes is worse.
                'continuous_field_minutes' => ($aFatigue !== null && $bFatigue !== null) ? max($aFatigue, $bFatigue) : ($aFatigue ?? $bFatigue),
            ];
        }
    }
    usort($matrix, fn($x, $y) => $x['distance_m'] <=> $y['distance_m']);
    return $matrix;
}

/**
 * War Room: response-time computation shared by the live report modal
 * (mission-response-report.php) and the archival print export
 * (mission-report-print.php) — merges the generic mission_orders/
 * mission_order_recipients system with dispatch's native ack/receipt
 * tables into one normalized detail list, same merge-in-PHP technique
 * mission-history.php uses. Returns raw, unformatted datetime strings
 * (plus already-computed *_minutes deltas) — callers apply their own
 * date() format, since the live report and the archival export intentionally
 * format timestamps differently (compact vs. with year).
 */
function computeMissionResponseReport(int $missionId, ?string $lang = null): array {
    // $lang defaults to null (-> DEFAULT_LANGUAGE, i.e. today's Greek text) so the
    // two out-of-scope callers (mission-stats.php, mission-report-print.php) are
    // completely unaffected; only mission-response-report.php passes the viewer's
    // real language. See includes/i18n.php's note on SHORTAGE_TYPE_LABELS for why
    // this function must not change shape for those two callers.
    $lang = $lang ?? DEFAULT_LANGUAGE;
    $typeMeta = [
        'location' => t('report.type_location', [], $lang),
        'photo'    => t('report.type_photo', [], $lang),
        'video'    => t('report.type_video', [], $lang),
        'task'     => t('report.type_task', [], $lang),
        'message'  => t('report.type_message', [], $lang),
        'dispatch' => t('report.type_dispatch', [], $lang),
        'return_to_base' => t('report.type_return_to_base', [], $lang),
        'route'    => t('report.type_route', [], $lang),
        'charge_phone' => t('report.type_charge_phone', [], $lang),
        'speak'    => t('report.type_speak', [], $lang),
    ];

    $teamLabels = [];
    foreach (dbFetchAll("SELECT id, codename, team_number FROM mission_teams WHERE mission_id = ?", [$missionId]) as $t) {
        $teamLabels[(int) $t['id']] = teamLabel($t['codename'], $t['team_number']);
    }

    $detail = [];

    // ── location/photo/video/task/message orders ────────────────────────────────
    $orderRows = dbFetchAll(
        "SELECT o.order_type, o.task_text, o.created_at AS sent_at, r.team_id, r.user_id, u.name AS user_name,
                r.acknowledged_at, r.fulfilled_at
         FROM mission_order_recipients r
         JOIN mission_orders o ON o.id = r.order_id
         JOIN users u ON u.id = r.user_id
         WHERE o.mission_id = ?
         ORDER BY o.created_at DESC",
        [$missionId]
    );
    foreach ($orderRows as $row) {
        $teamId = $row['team_id'] ? (int) $row['team_id'] : null;
        $detail[] = [
            'type_label'  => $typeMeta[$row['order_type']] ?? $row['order_type'],
            'order_type'  => $row['order_type'],
            'team_id'     => $teamId,
            'team_label'  => $teamId ? ($teamLabels[$teamId] ?? '—') : t('history.no_team_capitalized', [], $lang),
            'user_id'     => (int) $row['user_id'],
            'user_name'   => $row['user_name'],
            'label'       => in_array($row['order_type'], ['task', 'speak', 'message', 'route', 'charge_phone'], true) ? $row['task_text'] : null,
            'sent_at'     => $row['sent_at'],
            'ack_at'      => $row['acknowledged_at'],
            'fulfill_at'  => $row['fulfilled_at'],
        ];
    }

    // ── dispatch orders ──────────────────────────────────────────────────────────
    $dispatchRows = dbFetchAll(
        "SELECT id, label, created_at AS sent_at, team_id FROM mission_dispatch_points WHERE mission_id = ?",
        [$missionId]
    );
    if (!empty($dispatchRows)) {
        $dispatchById = [];
        foreach ($dispatchRows as $d) {
            $dispatchById[(int) $d['id']] = $d;
        }
        $dispatchIds = array_keys($dispatchById);
        $placeholders = implode(',', array_fill(0, count($dispatchIds), '?'));

        $byDispatchUser = [];
        foreach (dbFetchAll(
            "SELECT r.dispatch_id, r.user_id, r.team_id, r.created_at, u.name AS user_name
             FROM mission_dispatch_receipts r JOIN users u ON u.id = r.user_id
             WHERE r.dispatch_id IN ($placeholders)",
            $dispatchIds
        ) as $r) {
            $key = $r['dispatch_id'] . ':' . $r['user_id'];
            $byDispatchUser[$key] = [
                'dispatch_id' => (int) $r['dispatch_id'],
                'user_id'     => (int) $r['user_id'],
                'user_name'   => $r['user_name'],
                'team_id'     => $r['team_id'] ? (int) $r['team_id'] : null,
                'ack_at'      => $r['created_at'],
                'fulfill_at'  => null,
            ];
        }
        foreach (dbFetchAll(
            "SELECT a.dispatch_id, a.user_id, a.team_id, a.created_at, u.name AS user_name
             FROM mission_dispatch_acks a JOIN users u ON u.id = a.user_id
             WHERE a.dispatch_id IN ($placeholders)",
            $dispatchIds
        ) as $a) {
            $key = $a['dispatch_id'] . ':' . $a['user_id'];
            if (!isset($byDispatchUser[$key])) {
                $byDispatchUser[$key] = [
                    'dispatch_id' => (int) $a['dispatch_id'],
                    'user_id'     => (int) $a['user_id'],
                    'user_name'   => $a['user_name'],
                    'team_id'     => $a['team_id'] ? (int) $a['team_id'] : null,
                    'ack_at'      => null,
                    'fulfill_at'  => null,
                ];
            }
            $byDispatchUser[$key]['fulfill_at'] = $a['created_at'];
            if (!$byDispatchUser[$key]['team_id'] && $a['team_id']) {
                $byDispatchUser[$key]['team_id'] = (int) $a['team_id'];
            }
        }
        // Arrival is a team fact since v3.325.0 — one member presses «Έφτασα»
        // and nobody else on the team is offered the button — so a member who
        // confirmed receipt arrived when their team did, not "never".
        $progressByDispatch = loadDispatchProgress($dispatchIds);
        foreach ($byDispatchUser as &$entry) {
            if ($entry['fulfill_at'] !== null) {
                continue;
            }
            $scopeKey = dispatchProgressScopeKey($entry['team_id'], $entry['user_id']);
            $entry['fulfill_at'] = $progressByDispatch[$entry['dispatch_id']][$scopeKey]['arrived_raw'] ?? null;
        }
        unset($entry);

        foreach ($byDispatchUser as $entry) {
            $d = $dispatchById[$entry['dispatch_id']];
            $detail[] = [
                'type_label' => $typeMeta['dispatch'],
                'order_type' => 'dispatch',
                'team_id'    => $entry['team_id'],
                'team_label' => $entry['team_id'] ? ($teamLabels[$entry['team_id']] ?? '—') : t('history.no_team_capitalized', [], $lang),
                'user_id'    => $entry['user_id'],
                'user_name'  => $entry['user_name'],
                'label'      => $d['label'],
                'sent_at'    => $d['sent_at'],
                'ack_at'     => $entry['ack_at'],
                'fulfill_at' => $entry['fulfill_at'],
            ];
        }
    }

    // ── minute deltas + sort ─────────────────────────────────────────────────────
    foreach ($detail as &$row) {
        $row['ack_minutes'] = reportMinutesBetween($row['sent_at'], $row['ack_at']);
        $row['fulfill_minutes'] = reportMinutesBetween($row['sent_at'], $row['fulfill_at']);
    }
    unset($row);
    usort($detail, fn($a, $b) => strtotime($b['sent_at']) <=> strtotime($a['sent_at']));

    // ── per-team summary, computed from the same $detail rows ──────────────────
    $byTeam = [];
    foreach ($detail as $row) {
        $label = $row['team_label'];
        if (!isset($byTeam[$label])) {
            $byTeam[$label] = ['count' => 0, 'completable' => 0, 'ack_count' => 0, 'fulfill_count' => 0, 'ack_sum' => 0.0, 'fulfill_sum' => 0.0];
        }
        $byTeam[$label]['count']++;
        // The completion rate is over orders that CAN be completed — see
        // MISSION_ORDER_TYPES_ACK_ONLY (a broadcast message has no «done»).
        if (missionOrderCanBeCompleted($row['order_type'] ?? null)) $byTeam[$label]['completable']++;
        if ($row['ack_minutes'] !== null) {
            $byTeam[$label]['ack_count']++;
            $byTeam[$label]['ack_sum'] += $row['ack_minutes'];
        }
        if ($row['fulfill_minutes'] !== null) {
            $byTeam[$label]['fulfill_count']++;
            $byTeam[$label]['fulfill_sum'] += $row['fulfill_minutes'];
        }
    }
    $summary = [];
    foreach ($byTeam as $label => $s) {
        $summary[] = [
            'team_label'          => $label,
            'order_count'         => $s['count'],
            'ack_rate'            => $s['count'] ? round($s['ack_count'] / $s['count'] * 100) : 0,
            'fulfill_rate'        => $s['completable'] ? round($s['fulfill_count'] / $s['completable'] * 100) : 0,
            'avg_ack_minutes'     => $s['ack_count'] ? round($s['ack_sum'] / $s['ack_count'], 1) : null,
            'avg_fulfill_minutes' => $s['fulfill_count'] ? round($s['fulfill_sum'] / $s['fulfill_count'], 1) : null,
        ];
    }
    usort($summary, fn($a, $b) => $b['order_count'] <=> $a['order_count']);

    // ── shortage reports (inverse direction: admin responding to a team's report) ──
    $shortageRows = dbFetchAll(
        "SELECT r.shortage_type, r.severity, r.title, r.created_at AS sent_at, r.team_id, r.reporter_id, u.name AS user_name,
                r.acknowledged_at, r.resolved_at
         FROM mission_shortage_reports r
         JOIN users u ON u.id = r.reporter_id
         WHERE r.mission_id = ?
         ORDER BY r.created_at DESC",
        [$missionId]
    );
    $shortageDetail = [];
    foreach ($shortageRows as $row) {
        $teamId = $row['team_id'] ? (int) $row['team_id'] : null;
        $shortageDetail[] = [
            'type_label'     => shortageTypeLabel($row['shortage_type'], $lang),
            'severity'       => $row['severity'],
            'severity_label' => shortageSeverityLabel($row['severity'], $lang),
            'team_id'        => $teamId,
            'team_label'     => $teamId ? ($teamLabels[$teamId] ?? '—') : t('history.no_team_capitalized', [], $lang),
            'reporter_id'    => (int) $row['reporter_id'],
            'reporter_name'  => $row['user_name'],
            'title'          => $row['title'],
            'sent_at'        => $row['sent_at'],
            'seen_at'        => $row['acknowledged_at'],
            'resolved_at'    => $row['resolved_at'],
        ];
    }
    foreach ($shortageDetail as &$row) {
        $row['seen_minutes'] = reportMinutesBetween($row['sent_at'], $row['seen_at']);
        $row['resolved_minutes'] = reportMinutesBetween($row['sent_at'], $row['resolved_at']);
    }
    unset($row);
    usort($shortageDetail, fn($a, $b) => strtotime($b['sent_at']) <=> strtotime($a['sent_at']));

    $bySeverity = [];
    foreach ($shortageDetail as $row) {
        $sev = $row['severity'];
        if (!isset($bySeverity[$sev])) {
            $bySeverity[$sev] = ['label' => $row['severity_label'], 'count' => 0, 'seen_count' => 0, 'resolved_count' => 0, 'seen_sum' => 0.0, 'resolved_sum' => 0.0];
        }
        $bySeverity[$sev]['count']++;
        if ($row['seen_minutes'] !== null) {
            $bySeverity[$sev]['seen_count']++;
            $bySeverity[$sev]['seen_sum'] += $row['seen_minutes'];
        }
        if ($row['resolved_minutes'] !== null) {
            $bySeverity[$sev]['resolved_count']++;
            $bySeverity[$sev]['resolved_sum'] += $row['resolved_minutes'];
        }
    }
    $severityRank = ['critical' => 0, 'high' => 1, 'medium' => 2, 'low' => 3];
    $shortageSummary = [];
    foreach ($bySeverity as $sev => $s) {
        $shortageSummary[] = [
            'severity'             => $sev,
            'severity_label'       => $s['label'],
            'report_count'         => $s['count'],
            'seen_rate'            => $s['count'] ? round($s['seen_count'] / $s['count'] * 100) : 0,
            'resolved_rate'        => $s['count'] ? round($s['resolved_count'] / $s['count'] * 100) : 0,
            'avg_seen_minutes'     => $s['seen_count'] ? round($s['seen_sum'] / $s['seen_count'], 1) : null,
            'avg_resolved_minutes' => $s['resolved_count'] ? round($s['resolved_sum'] / $s['resolved_count'], 1) : null,
        ];
    }
    usort($shortageSummary, fn($a, $b) => ($severityRank[$a['severity']] ?? 9) <=> ($severityRank[$b['severity']] ?? 9));

    return [
        'summary' => $summary,
        'detail' => $detail,
        'shortageSummary' => $shortageSummary,
        'shortageDetail' => $shortageDetail,
    ];
}

/**
 * War Room: maps a 0-100 score to its display tier. Shared by both the
 * mission-wide score and every per-team leaderboard score computed in
 * computeMissionScore() below, and by both of that function's Greek-only
 * callers (mission-stats.php, mission-report-print.php) — kept here rather
 * than duplicated so the two pages can never drift on the band cutoffs.
 * Returns [tier, label]; tier is one of 'good'/'warning'/'critical', matching
 * mission-stats.php's pre-existing .mstats-chip.good/.warning/.critical CSS.
 */
function missionScoreTierMeta(float $score): array {
    if ($score >= 85) return ['good', 'Άριστη Επίδοση'];
    if ($score >= 65) return ['warning', 'Καλή Επίδοση'];
    return ['critical', 'Χρειάζεται Βελτίωση'];
}

/**
 * War Room: order types that NOTHING in the app ever completes — acknowledging
 * them IS the whole of the task (a broadcast message, the end-of-mission
 * «επιστροφή στη βάση», a voice announcement, a charge-your-phone nudge). They
 * never stamp mission_order_recipients.fulfilled_at, by design: see
 * ACK_TRACKER_FULFIL_TYPES below and the "no fulfilment event of their own"
 * note on loadMyTaskOrdersForUser().
 *
 * The «Ολοκλήρωση Εντολών» score used to divide fulfilled by ALL orders, which
 * made every one of these an order that could not be completed no matter what
 * the crew did: a team sent four tasks and four messages topped out at 50%,
 * while a team sent the same four tasks and no messages scored 100%. Their
 * promptness is still graded — by the response-speed pillar, which counts the
 * acknowledgment — so leaving them out of completion does not let anybody off;
 * it stops one failure being charged twice and, here, charged for nothing.
 */
const MISSION_ORDER_TYPES_ACK_ONLY = ['message', 'return_to_base', 'speak', 'charge_phone'];

/** True when an order of this type has a completion event the crew can fail to deliver. */
function missionOrderCanBeCompleted(?string $orderType): bool {
    return !in_array((string) $orderType, MISSION_ORDER_TYPES_ACK_ONLY, true);
}

/** The ack-only types as a ready-made SQL list: 'message','return_to_base',… (constants only — never user input). */
function missionAckOnlyTypesSql(): string {
    return "'" . implode("','", MISSION_ORDER_TYPES_ACK_ONLY) . "'";
}

/**
 * War Room: how much of a team's score may be its OWN record, given how many
 * observations that record rests on. n / (n + PRIOR_N): 1 observation -> 25%,
 * 3 -> 50%, 9 -> 75%, 30 -> 91%. Never reaches 100%, never goes negative.
 *
 * This exists because a percentage on its own cannot tell 1/1 from 8/9. A team
 * that was handed a single order and did it holds a perfect 100%; a team that
 * was handed nine and did eight holds 89% — and the plain mean ranks the first
 * above the second, which rewards a team for having been trusted with less. A
 * single success proves almost nothing (it may have been the easy order); eight
 * out of nine is a record. Same shape as the Bayesian average rating sites use
 * so that one five-star review does not outrank four hundred 4.7s.
 */
function missionScoreEvidenceWeight(int $n): float {
    $n = max(0, $n);
    return $n / ($n + MISSION_SCORE_EVIDENCE_PRIOR_N);
}

/**
 * War Room: pulls a 0-100 pillar score toward the neutral BASELINE in
 * proportion to how thin the record behind it is:
 *
 *     adjusted = BASELINE + weight(n) * (raw - BASELINE)
 *
 * Symmetric by construction: one failed order does not sink a team any more
 * than one clean order crowns it. Both are "not enough yet" and both land near
 * the baseline; only a longer record moves a team far from it, in either
 * direction. A team with no observations at all would sit exactly on the
 * baseline — callers do not score such a pillar (it is unavailable) instead.
 *
 * Returns ['adjusted' => float, 'credibility' => float 0-1].
 */
function missionScoreEvidenceAdjust(float $raw, int $n): array {
    $w = missionScoreEvidenceWeight($n);
    return [
        'adjusted'    => MISSION_SCORE_EVIDENCE_BASELINE + $w * ($raw - MISSION_SCORE_EVIDENCE_BASELINE),
        'credibility' => $w,
    ];
}

/**
 * War Room: a team's evidence level as a ['low'|'medium'|'high', label] pair,
 * from its overall credibility (the pillar-weighted mean of
 * missionScoreEvidenceWeight()). The cut-offs fall at one and at seven
 * observations on a single pillar group, so «Χαμηλή» means "essentially one
 * data point" and «Υψηλή» means the record outweighs the benefit of the doubt.
 */
function missionScoreEvidenceLevel(float $credibility): array {
    if ($credibility < 0.40) return ['low', 'Χαμηλή'];
    if ($credibility < 0.70) return ['medium', 'Μέτρια'];
    return ['high', 'Υψηλή'];
}

/**
 * War Room: raw speed-bucket stats for a list of minute-deltas — splits into
 * "normal" (<= $thresholdMinutes) and "forgotten" (> $thresholdMinutes,
 * excluded from the average, kept only as a count), with NO score/decay
 * logic at all. Shared by missionScoreForgottenAwareSpeed() below (which
 * layers a decay curve + per-occurrence penalty on top, for the 0-100 score
 * pillars/leaderboard) and by every *display-only* forgotten-aware average
 * (order-type breakdown, per-team summary, fulfillment-time hero metric —
 * see computeMissionOrderTypeBreakdown()/computeMissionTeamSpeedBreakdown())
 * that needs avg_minutes + forgotten_count but must never see a meaningless
 * 0-100 "score" for what is just a raw minutes figure.
 */
function missionSpeedBucketStats(array $minutesList, int $thresholdMinutes): array {
    $present = array_values(array_filter($minutesList, fn($m) => $m !== null));
    $normal = array_values(array_filter($present, fn($m) => $m <= $thresholdMinutes));
    $forgottenCount = count($present) - count($normal);
    return [
        'avg_minutes'     => count($normal) ? round(array_sum($normal) / count($normal), 1) : null,
        'forgotten_count' => $forgottenCount,
        'normal_count'    => count($normal),
        'total_count'     => count($present),
    ];
}

/**
 * War Room: linear-interpolated percentile of an already-sorted numeric list.
 * Small-sample friendly (the team leaderboard routinely works with 3-10
 * orders per team), and interpolating rather than nearest-rank keeps p90 from
 * snapping onto the single worst value the moment a list has fewer than ten
 * entries — which would make every small team look equally erratic.
 */
function missionPercentile(array $sortedValues, float $p): ?float {
    $n = count($sortedValues);
    if ($n === 0) return null;
    if ($n === 1) return (float) $sortedValues[0];
    $pos = ($n - 1) * $p;
    $lo = (int) floor($pos);
    $hi = (int) ceil($pos);
    if ($lo === $hi) return (float) $sortedValues[$lo];
    return $sortedValues[$lo] + ($sortedValues[$hi] - $sortedValues[$lo]) * ($pos - $lo);
}

/**
 * War Room: how CONSISTENT a team's acknowledgment rhythm was, as a 0-100
 * score independent of how fast it was on average. The speed pillar can only
 * see the mean, and a mean hides the difference that matters most to a
 * commander: ack times of 1, 1, 1, 60 and 15, 16, 16, 16 average the same,
 * but the first team is unpredictable and the second is dependable.
 *
 * Measured as the dispersion ratio p90/median rather than a standard
 * deviation: minute-deltas are strongly right-skewed (a long tail of slow
 * responses, a hard floor at zero), so an SD is dominated by the tail and a
 * coefficient of variation inherits that. The ratio is also scale-free — a
 * team that answers in 2/2/8 minutes is exactly as erratic as one answering
 * in 20/20/80, which is the intended reading.
 *
 * Forgotten entries are excluded (the speed pillar already charges for them
 * directly and they would swamp the ratio), and nulls with them. Needs at
 * least $minSamples real observations — below that a spread figure is noise,
 * so the metric reports itself unavailable rather than guessing.
 */
function missionTeamConsistency(array $minutesList, int $thresholdMinutes, int $minSamples = 3): array {
    $vals = array_values(array_filter($minutesList, fn($m) => $m !== null && $m <= $thresholdMinutes));
    if (count($vals) < $minSamples) {
        return ['available' => false, 'score' => null, 'median' => null, 'p90' => null, 'spread' => null, 'sample' => count($vals)];
    }
    sort($vals);
    $median = missionPercentile($vals, 0.5);
    $p90 = missionPercentile($vals, 0.9);
    // Floor the denominator at 1 minute: a team answering everything inside
    // 60 seconds has a median of 0, which would divide by zero and, worse,
    // brand the fastest possible team as infinitely inconsistent.
    $spread = $p90 / max(1.0, (float) $median);
    // spread 1.0 (p90 == median, perfectly even) => 100. Half-life of 3 on
    // the excess: spread 4 => 50, spread 7 => 25. Asymptotic, never negative,
    // same shape as the speed decay so the two read on one mental scale.
    $score = 100 * (0.5 ** (max(0.0, $spread - 1.0) / 3.0));
    return ['available' => true, 'score' => $score, 'median' => round((float) $median, 1), 'p90' => round((float) $p90, 1), 'spread' => round($spread, 2), 'sample' => count($vals)];
}

/**
 * War Room: did a team hold its pace, or did it fade? Splits the team's own
 * orders at the midpoint of its own activity window and compares the average
 * acknowledgment time of each half. Nothing else in the report can see this:
 * every other figure is a single number for the whole mission, so a team that
 * started sharp and drifted after hour four reads identically to one that was
 * mediocre throughout — and those are completely different debrief
 * conversations.
 *
 * Split by sent_at order, not by wall-clock halves of the mission: a team
 * that only received orders in the last two hours should still be judged on
 * its own first-half-vs-second-half, not compared against an empty window.
 *
 * Needs >=2 answered orders on BOTH sides to say anything, and uses a +-25%
 * dead zone — deliberately wider than missionMinutesTrend()'s +-10%, because
 * half of one mission is a far smaller and noisier sample than a historical
 * baseline built from every past mission of the same type.
 */
function missionTeamTrajectory(array $timeline, int $thresholdMinutes): array {
    $unavailable = ['available' => false, 'direction' => null, 'first_avg' => null, 'second_avg' => null, 'change_pct' => null];
    $rows = array_values(array_filter($timeline, fn($r) => $r['sent_at'] !== null));
    if (count($rows) < 4) return $unavailable;
    usort($rows, fn($a, $b) => strtotime($a['sent_at']) <=> strtotime($b['sent_at']));
    $half = intdiv(count($rows), 2);
    $avg = function (array $slice) use ($thresholdMinutes): ?float {
        $vals = array_values(array_filter(array_column($slice, 'ack_minutes'), fn($m) => $m !== null && $m <= $thresholdMinutes));
        return count($vals) >= 2 ? array_sum($vals) / count($vals) : null;
    };
    $firstAvg = $avg(array_slice($rows, 0, $half));
    $secondAvg = $avg(array_slice($rows, $half));
    if ($firstAvg === null || $secondAvg === null || $firstAvg <= 0) return $unavailable;
    $changePct = round((($secondAvg - $firstAvg) / $firstAvg) * 100);
    if ($changePct >= 25) $direction = 'worse';
    elseif ($changePct <= -25) $direction = 'better';
    else $direction = 'steady';
    return ['available' => true, 'direction' => $direction, 'first_avg' => round($firstAvg, 1), 'second_avg' => round($secondAvg, 1), 'change_pct' => (int) $changePct];
}

/**
 * War Room: turns a raw list of minute-deltas (order-ack, shortage-seen,
 * shortage-resolved — anything "how long until X happened") into a 0-100
 * speed score that a single forgotten outlier can't destroy. Built on
 * missionSpeedBucketStats() above for the normal/forgotten split, then
 * applies a smooth exponential half-life decay: score = 100 * 0.5^(avg /
 * $halfLifeMinutes). This replaced an earlier linear "100 - avg*decayFactor"
 * formula that hit an exact 0 floor at a fixed number of minutes well before
 * $thresholdMinutes, collapsing a wide "kinda slow but not forgotten" band
 * to an identical 0 and losing all ordering within it — confirmed on a real
 * production PDF where a 1000+-minute outlier had already shown how badly a
 * plain mean distorts this same data; the decay curve had the same class of
 * problem one level down. The exponential is asymptotic — never hits
 * exactly 0, always monotonically decreasing — so relative ordering is
 * preserved across the whole 0-$thresholdMinutes range. On top of the decay,
 * anything past $thresholdMinutes still docks the score directly as a
 * per-occurrence penalty (the same shape already used for
 * unresolved-critical shortages elsewhere in computeMissionScore()) — so a
 * forgotten item still costs real points, it just can't single-handedly
 * zero out an otherwise-fast team.
 *
 * $countUnanswered (opt-in, off by default so no existing caller shifts)
 * closes a real hole: missionSpeedBucketStats() drops every null, and a null
 * here means "never acknowledged at all". Without this flag a team with ten
 * orders, one acknowledged in 2 minutes and nine never touched, scored ~94 on
 * this pillar — i.e. never answering ranked BETTER than answering after five
 * hours, which costs a real -15. Switched on, the decayed base is multiplied
 * by the answered-rate.
 *
 * Deliberately a RATE multiplier rather than another per-occurrence penalty
 * like the forgotten one, even though per-occurrence is this file's usual
 * idiom: a flat cost per unanswered order inverts the ranking by volume — a
 * team with 20 orders and 3 unanswered (85% answered, good) would lose 3x the
 * points of a team with 3 orders and 1 unanswered (67% answered, worse). The
 * multiplier is volume-neutral and has the useful property that a team which
 * answered everything gets rate = 1.0, i.e. a score byte-identical to what
 * this function returned before the flag existed.
 */
function missionScoreForgottenAwareSpeed(array $minutesList, float $halfLifeMinutes, int $thresholdMinutes, int $penaltyPerForgotten, bool $countUnanswered = false): array {
    $bucket = missionSpeedBucketStats($minutesList, $thresholdMinutes);
    $unansweredCount = $countUnanswered ? count($minutesList) - $bucket['total_count'] : 0;
    // Nothing answered AND nothing to penalise — genuinely no data. When
    // $countUnanswered is on and the list is all-nulls, that's NOT "no data":
    // it's the worst possible outcome (orders sent, none ever acknowledged),
    // so it must stay available and score 0 rather than silently drop out and
    // let the pillar renormalise the failure away.
    if ($bucket['total_count'] === 0 && $unansweredCount === 0) {
        return ['available' => false, 'score' => null, 'avg_minutes' => null, 'forgotten_count' => 0, 'unanswered_count' => 0, 'answered_rate' => null];
    }
    $avgNormal = $bucket['avg_minutes'];
    // No normal-speed data at all (every single response was forgotten) —
    // start from a neutral 100 rather than assuming the worst on top of the
    // forgotten penalty below, which already does the real punishing.
    // min(100, ...) guards a theoretical negative $avgNormal (clock-skew/bad
    // data — reportMinutesBetween() doesn't clamp negative deltas) from
    // pushing 0.5^negative above 100; no lower clamp is needed since the
    // exponential is already bounded in (0,100] for any non-negative input.
    $base = $avgNormal !== null ? min(100, 100 * (0.5 ** ($avgNormal / $halfLifeMinutes))) : 100.0;
    // answered_rate is 1.0 for every caller that leaves $countUnanswered off,
    // so their arithmetic is untouched.
    $considered = $bucket['total_count'] + $unansweredCount;
    $answeredRate = $considered > 0 ? $bucket['total_count'] / $considered : 1.0;
    $score = max(0, $base * $answeredRate - $bucket['forgotten_count'] * $penaltyPerForgotten);
    return [
        'available'        => true,
        'score'            => $score,
        'avg_minutes'      => $avgNormal,
        'forgotten_count'  => $bucket['forgotten_count'],
        'unanswered_count' => $unansweredCount,
        'answered_rate'    => $countUnanswered ? $answeredRate : null,
    ];
}

/**
 * War Room: per-team fieldwork signals — everything the Action Room already
 * records about what a team physically did, which until now no part of the
 * report read. Keyed by team_id; teams with no fieldwork at all simply do not
 * appear. One grouped query per concern, never per team: this file has a
 * documented history of connection exhaustion under load, and the mission
 * report is exactly the kind of page that gets opened by several people at
 * once right after a mission ends.
 *
 * The split between what is SCORED and what is only DESCRIBED is deliberate
 * and must not be quietly widened:
 *
 *  - Scored (see the 'discipline' pillar in computeMissionScore()): route
 *    waypoint closure, out-of-sequence visits, assigned-sector coverage, and
 *    restricted-area breaches. All four measure whether a team did what it was
 *    told, the way it was told — none of them depends on how far the team had
 *    to travel, which is the same fairness line generateTeamComparisonNarrative()
 *    already draws around dispatch arrival times.
 *
 *  - Never scored, only described: SOS alerts and casualty incidents. Scoring
 *    either one would reward a team for NOT raising them, which is a safety
 *    hazard, not a scoring imperfection — a team must never have a numeric
 *    reason to sit on a mayday. Field media and Points of Interest are also
 *    left unscored for a plainer reason: a team that found nothing may have
 *    been given an empty sector, and counting finds would score the ground
 *    rather than the crew.
 */
function computeMissionTeamFieldwork(int $missionId): array {
    $teams = [];
    $seed = function (int $tid) use (&$teams) {
        if (!isset($teams[$tid])) {
            $teams[$tid] = [
                'waypoints_total' => 0, 'waypoints_completed' => 0, 'waypoints_skipped' => 0,
                'waypoints_skipped_with_reason' => 0, 'waypoints_untouched' => 0,
                'out_of_sequence' => 0, 'skip_reason_example' => null,
                'sectors_assigned' => 0, 'sectors_completed' => 0, 'sectors_in_progress' => 0,
                'sectors_needs_recheck' => 0, 'sectors_not_started' => 0,
                'breaches' => 0, 'breach_area' => null,
                'sos_alerts' => 0, 'incidents' => 0, 'poi_photos' => 0, 'field_media' => 0,
            ];
        }
    };

    // ── route waypoints. A cancelled route is excluded outright: command
    //    staff called it off, so its unvisited stops are not the team's doing.
    //    One progress row already exists per waypoint (created with the
    //    route), so COUNT(*) here is "stops this team was given", not "stops
    //    it touched". ───────────────────────────────────────────────────────
    $routeRows = dbFetchAll(
        "SELECT p.team_id,
                COUNT(*) AS total,
                SUM(CASE WHEN p.completed_at IS NOT NULL THEN 1 ELSE 0 END) AS completed,
                SUM(CASE WHEN p.skipped_at IS NOT NULL THEN 1 ELSE 0 END) AS skipped,
                SUM(CASE WHEN p.skipped_at IS NOT NULL AND p.skip_reason IS NOT NULL AND p.skip_reason <> '' THEN 1 ELSE 0 END) AS skipped_with_reason,
                SUM(CASE WHEN p.out_of_sequence = 1 THEN 1 ELSE 0 END) AS out_of_sequence
         FROM mission_route_progress p
         JOIN mission_routes r ON r.id = p.route_id
         WHERE r.mission_id = ? AND r.cancelled_at IS NULL AND p.team_id IS NOT NULL
         GROUP BY p.team_id",
        [$missionId]
    );
    foreach ($routeRows as $row) {
        $tid = (int) $row['team_id'];
        $seed($tid);
        $teams[$tid]['waypoints_total'] = (int) $row['total'];
        $teams[$tid]['waypoints_completed'] = (int) $row['completed'];
        $teams[$tid]['waypoints_skipped'] = (int) $row['skipped'];
        $teams[$tid]['waypoints_skipped_with_reason'] = (int) $row['skipped_with_reason'];
        $teams[$tid]['out_of_sequence'] = (int) $row['out_of_sequence'];
        $teams[$tid]['waypoints_untouched'] = max(0, (int) $row['total'] - (int) $row['completed'] - (int) $row['skipped']);
    }

    // one representative skip reason per team, for the narrative to quote
    foreach (dbFetchAll(
        "SELECT p.team_id, p.skip_reason, w.label, w.seq
         FROM mission_route_progress p
         JOIN mission_routes r ON r.id = p.route_id
         JOIN mission_route_waypoints w ON w.id = p.waypoint_id
         WHERE r.mission_id = ? AND r.cancelled_at IS NULL AND p.team_id IS NOT NULL
           AND p.skipped_at IS NOT NULL AND p.skip_reason IS NOT NULL AND p.skip_reason <> ''
         ORDER BY p.skipped_at",
        [$missionId]
    ) as $row) {
        $tid = (int) $row['team_id'];
        $seed($tid);
        if ($teams[$tid]['skip_reason_example'] === null) {
            $teams[$tid]['skip_reason_example'] = [
                'reason' => $row['skip_reason'],
                'waypoint' => ($row['label'] !== null && $row['label'] !== '') ? $row['label'] : ('#' . $row['seq']),
            ];
        }
    }

    // ── assigned search sectors ─────────────────────────────────────────
    foreach (dbFetchAll(
        "SELECT team_id, status, COUNT(*) AS cnt
         FROM mission_search_sectors
         WHERE mission_id = ? AND team_id IS NOT NULL
         GROUP BY team_id, status",
        [$missionId]
    ) as $row) {
        $tid = (int) $row['team_id'];
        $seed($tid);
        $cnt = (int) $row['cnt'];
        $teams[$tid]['sectors_assigned'] += $cnt;
        switch ($row['status']) {
            case 'completed':      $teams[$tid]['sectors_completed'] += $cnt; break;
            case 'needs_recheck':  $teams[$tid]['sectors_needs_recheck'] += $cnt; break;
            case 'in_progress':
            case 'en_route':       $teams[$tid]['sectors_in_progress'] += $cnt; break;
            default:               $teams[$tid]['sectors_not_started'] += $cnt; break;
        }
    }

    // ── restricted-area breaches ────────────────────────────────────────
    foreach (dbFetchAll(
        "SELECT team_id, COUNT(*) AS cnt, MIN(area_label) AS area
         FROM mission_restricted_area_breaches
         WHERE mission_id = ? AND team_id IS NOT NULL
         GROUP BY team_id",
        [$missionId]
    ) as $row) {
        $tid = (int) $row['team_id'];
        $seed($tid);
        $teams[$tid]['breaches'] = (int) $row['cnt'];
        $teams[$tid]['breach_area'] = $row['area'];
    }

    // ── described-only signals ──────────────────────────────────────────
    foreach ([
        ['mission_sos_alerts', 'sos_alerts'],
        ['mission_incidents', 'incidents'],
    ] as [$table, $key]) {
        foreach (dbFetchAll("SELECT team_id, COUNT(*) AS cnt FROM $table WHERE mission_id = ? AND team_id IS NOT NULL GROUP BY team_id", [$missionId]) as $row) {
            $tid = (int) $row['team_id'];
            $seed($tid);
            $teams[$tid][$key] = (int) $row['cnt'];
        }
    }

    // mission_photos carries no team_id — a photo belongs to whoever uploaded
    // it, and mission_team_members is unique on (mission_id, user_id), so the
    // uploader maps to exactly one team with no fan-out risk.
    foreach (dbFetchAll(
        "SELECT tm.team_id,
                COUNT(*) AS media,
                SUM(CASE WHEN ph.poi_id IS NOT NULL THEN 1 ELSE 0 END) AS poi_media
         FROM mission_photos ph
         JOIN mission_team_members tm ON tm.user_id = ph.user_id AND tm.mission_id = ph.mission_id
         WHERE ph.mission_id = ?
         GROUP BY tm.team_id",
        [$missionId]
    ) as $row) {
        $tid = (int) $row['team_id'];
        $seed($tid);
        $teams[$tid]['field_media'] = (int) $row['media'];
        $teams[$tid]['poi_photos'] = (int) $row['poi_media'];
    }

    return $teams;
}

/**
 * War Room: turns one team's computeMissionTeamFieldwork() row into the
 * 0-100 'discipline' pillar. Split out so the formula sits next to its own
 * explanation rather than inside computeMissionScore()'s already long body.
 *
 * Route stops and search sectors are averaged together weighted by their own
 * counts, not 50/50: a team with twenty waypoints and one sector should be
 * judged almost entirely on the waypoints, and a 50/50 blend would let a
 * single untouched sector cancel out a flawless twenty-stop route.
 *
 * A stop the team explicitly SKIPPED with a reason earns half credit, while
 * one it simply never touched earns none. That gap is the whole point: both
 * leave the ground uncovered, but one of them told command about it at the
 * time and the other left the map quietly lying. Scoring them identically
 * would remove any reason to file the skip.
 */
function missionTeamDisciplineScore(array $fw): array {
    $parts = [];

    $wpTotal = $fw['waypoints_total'];
    if ($wpTotal > 0) {
        $credit = $fw['waypoints_completed'] + 0.5 * $fw['waypoints_skipped_with_reason'];
        $parts[] = ['score' => min(100.0, $credit / $wpTotal * 100), 'weight' => $wpTotal];
    }

    $secTotal = $fw['sectors_assigned'];
    if ($secTotal > 0) {
        // in_progress/en_route earn half: the team engaged with the sector but
        // never closed it out, which is materially different from not starting.
        $credit = $fw['sectors_completed'] + 0.5 * $fw['sectors_in_progress'];
        $parts[] = ['score' => min(100.0, $credit / $secTotal * 100), 'weight' => $secTotal];
    }

    if (empty($parts)) {
        // Breaches alone do not make a discipline score. A team with no route
        // and no sector assignment has no body of work to be disciplined
        // about, and grading it purely on a penalty would manufacture a very
        // low score out of a single GPS event. The breach is still described
        // in the narrative.
        return ['available' => false, 'score' => null];
    }

    $weightSum = array_sum(array_column($parts, 'weight'));
    $base = array_sum(array_map(fn($p) => $p['score'] * $p['weight'], $parts)) / $weightSum;
    // Same per-occurrence scale the rest of this file uses (15 for a serious
    // failure); an out-of-sequence visit is a smaller thing than walking into
    // a restricted area, and the app asks for confirmation before allowing it
    // rather than blocking it, so it is a flag and not an offence.
    $score = max(0.0, $base - $fw['out_of_sequence'] * 5 - $fw['breaches'] * 15);
    return ['available' => true, 'score' => $score];
}

/**
 * War Room: post-mission performance score — an overall 0-100 grade plus a
 * per-team leaderboard, for mission-stats.php's score-validation section and
 * mission-report-print.php's read-only display. Reuses
 * computeMissionResponseReport()'s $detail/$shortageDetail rather than
 * re-querying orders/shortages a third time; pass an already-fetched $report
 * to avoid a duplicate call when the caller has one (both current callers do).
 *
 * Every pillar is independently gated on having real data — an unavailable
 * pillar drops out and the rest renormalize, the same "show — not a fake 0"
 * idea mission-stats.php already applies to its volunteer-hours tile via
 * $attendanceReady. $overall is null (not 0 or 100) when none of the
 * response/completion/staffing/debrief pillars have data — otherwise a
 * completely inactive mission would vacuously score 100 from the shortage
 * pillar's neutral "nothing went wrong" default alone. Callers must treat a
 * null overall as "insufficient data to score", not persist it.
 *
 * Two fairness passes happen before any pillar is computed, both prompted by
 * a real production PDF where a single forgotten order distorted everything
 * downstream of it:
 *  1. Rows whose actor is no longer an approved participant in this mission
 *     (their participation was later canceled/removed — "left by mistake"),
 *     or who does not take part in the Action Room at all, are dropped from
 *     every score computation entirely, via $scoredIds.
 *     This ONLY affects scoring, never the archival detail — $report itself
 *     is untouched (PHP arrays are copy-on-write), so mission-stats.php /
 *     mission-report-print.php's detail tables and activity feed keep
 *     showing literally everything that happened, unfiltered.
 *  2. Any surviving response/seen/resolved time past
 *     MISSION_SCORE_FORGOTTEN_MINUTES is excluded from the relevant speed
 *     *average* (so one 1000-minute gap can't flatten nine 2-minute ones)
 *     but still docks the score directly as a per-occurrence penalty, via
 *     missionScoreForgottenAwareSpeed() above — see that function's own
 *     comment for why a mean alone isn't enough here.
 */
function computeMissionScore(int $missionId, ?array $report = null): array {
    $report = $report ?? computeMissionResponseReport($missionId);
    $detail = $report['detail'];
    $shortageDetail = $report['shortageDetail'];

    $debrief = dbFetchOne("SELECT rating, objectives_met FROM mission_debriefs WHERE mission_id = ?", [$missionId]);
    $teams = dbFetchAll("SELECT id, codename, team_number, color FROM mission_teams WHERE mission_id = ? ORDER BY team_number", [$missionId]);
    $approvedIds = array_map('intval', array_column(dbFetchAll(
        "SELECT DISTINCT pr.volunteer_id FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE s.mission_id = ? AND pr.status = ?",
        [$missionId, PARTICIPATION_APPROVED]
    ), 'volunteer_id'));
    $approvedCount = count($approvedIds);
    $capacity = (int) dbFetchValue("SELECT COALESCE(SUM(max_volunteers), 0) FROM shifts WHERE mission_id = ?", [$missionId]);

    $forgottenThresholdMinutes = MISSION_SCORE_FORGOTTEN_MINUTES; // 4 hours — past this, treat as "forgotten"/off-shift, not merely slow
    $forgottenPenalty = 15; // same magnitude as the unresolved-critical-shortage penalty below, one consistent scale
    // Half-life (minutes) for the exponential speed-decay curve below — the
    // resolution half-life is deliberately larger (decays gentler) than the
    // response/seen one, matching this function's existing documented intent
    // that fixing something inherently takes longer than merely noticing it.
    $responseHalfLifeMinutes = 24;
    $resolutionHalfLifeMinutes = 66;

    // Approved AND actually taking part in the Action Room. The second half
    // matters for the same fairness reason as the first: a volunteer switched
    // off mid-operation (their phone died and the crew handed tracking to
    // somebody else) cannot answer the orders that were already addressed to
    // them, and scoring a team on obligations nobody can clear is the exact
    // distortion this pass exists to prevent. Archival detail is untouched, as
    // above — $report still shows every order that was ever sent.
    $scoredIds = array_values(array_intersect($approvedIds, actionRoomParticipantIds($missionId)));
    $scoredDetail = array_values(array_filter($detail, fn($d) => in_array($d['user_id'], $scoredIds, true)));
    $scoredShortage = array_values(array_filter($shortageDetail, fn($d) => in_array($d['reporter_id'], $scoredIds, true)));

    // Named incidents for the narrative to cite directly ("η εντολή X προς Y
    // έμεινε αναπάντητη Z ώρες") rather than only ever speaking in aggregates.
    $forgottenOrders = [];
    foreach ($scoredDetail as $row) {
        if ($row['ack_minutes'] !== null && $row['ack_minutes'] > $forgottenThresholdMinutes) {
            $forgottenOrders[] = ['label' => $row['type_label'], 'order_label' => $row['label'], 'user_name' => $row['user_name'], 'team_label' => $row['team_label'], 'minutes' => $row['ack_minutes']];
        }
    }
    usort($forgottenOrders, fn($a, $b) => $b['minutes'] <=> $a['minutes']);
    $forgottenShortages = [];
    foreach ($scoredShortage as $row) {
        if ($row['seen_minutes'] !== null && $row['seen_minutes'] > $forgottenThresholdMinutes) {
            $forgottenShortages[] = ['title' => $row['title'], 'reporter_name' => $row['reporter_name'], 'team_label' => $row['team_label'], 'minutes' => $row['seen_minutes']];
        }
    }
    usort($forgottenShortages, fn($a, $b) => $b['minutes'] <=> $a['minutes']);

    // ── mission-wide pillars ─────────────────────────────────────────────────
    $pillars = [];

    $ackMinutesForScoring = array_column($scoredDetail, 'ack_minutes');
    // true = count never-acknowledged orders against the score (see
    // missionScoreForgottenAwareSpeed()'s docblock). $ackMinutesForScoring
    // already carries the nulls, they were simply being discarded.
    $responseCalc = missionScoreForgottenAwareSpeed($ackMinutesForScoring, $responseHalfLifeMinutes, $forgottenThresholdMinutes, $forgottenPenalty, true);
    if ($responseCalc['available']) {
        $pillars['response'] = ['label' => 'Ταχύτητα Απόκρισης', 'weight' => 25, 'available' => true, 'score' => $responseCalc['score'], 'raw' => ['avg_minutes' => $responseCalc['avg_minutes'], 'forgotten_count' => $responseCalc['forgotten_count']]];
    } else {
        $pillars['response'] = ['label' => 'Ταχύτητα Απόκρισης', 'weight' => 25, 'available' => false, 'score' => null, 'raw' => []];
    }

    // ── response-time distribution (mission-report-print.php) — same
    //    $scoredDetail population the response pillar itself scores, so the
    //    histogram can never visually disagree with that pillar/hero-tile
    //    number. Bucket boundaries match the existing normal/forgotten
    //    cutoff exactly: 60-240 is inclusive of 240 ("normal"), forgotten is
    //    strictly >240. Never-acknowledged orders (null) are excluded
    //    entirely — "no response at all" is a different story than
    //    "responded slowly", and missionSpeedBucketStats() excludes them too.
    $histogramBuckets = [
        ['key' => 'lt5',       'label' => '<5',               'count' => 0],
        ['key' => '5to15',     'label' => '5-15',              'count' => 0],
        ['key' => '15to60',    'label' => '15-60',             'count' => 0],
        ['key' => '60to240',   'label' => '60-240',            'count' => 0],
        ['key' => 'forgotten', 'label' => 'Ξεχασμένες (>240)', 'count' => 0],
    ];
    $totalAcknowledged = 0;
    foreach ($ackMinutesForScoring as $m) {
        if ($m === null) continue;
        $totalAcknowledged++;
        if ($m < 5) $histogramBuckets[0]['count']++;
        elseif ($m < 15) $histogramBuckets[1]['count']++;
        elseif ($m < 60) $histogramBuckets[2]['count']++;
        elseif ($m <= $forgottenThresholdMinutes) $histogramBuckets[3]['count']++;
        else $histogramBuckets[4]['count']++;
    }
    $responseHistogram = [
        'available'          => $totalAcknowledged > 0,
        'buckets'            => $histogramBuckets,
        'total_acknowledged' => $totalAcknowledged,
    ];

    // Only orders that CAN be completed (see MISSION_ORDER_TYPES_ACK_ONLY): a
    // broadcast message has no completion event, so counting it here capped a
    // crew's score for something it had no way to do.
    $completableRows = array_values(array_filter($scoredDetail, fn($d) => missionOrderCanBeCompleted($d['order_type'] ?? null)));
    $completableTotal = count($completableRows);
    $fulfilled = count(array_filter($completableRows, fn($d) => $d['fulfill_minutes'] !== null));
    if ($completableTotal > 0) {
        $pillars['completion'] = ['label' => 'Ολοκλήρωση Εντολών', 'weight' => 20, 'available' => true, 'score' => $fulfilled / $completableTotal * 100, 'raw' => ['fulfilled' => $fulfilled, 'total' => $completableTotal]];
    } else {
        $pillars['completion'] = ['label' => 'Ολοκλήρωση Εντολών', 'weight' => 20, 'available' => false, 'score' => null, 'raw' => []];
    }
    // Forgotten-aware, matching the ack-minutes hero tile right next to this
    // one — previously a plain mean with no outlier protection or footnote.
    $fulfillSpeedStats = missionSpeedBucketStats(array_column($scoredDetail, 'fulfill_minutes'), $forgottenThresholdMinutes);
    $avgFulfillMinutes = $fulfillSpeedStats['avg_minutes'];

    $totalShortage = count($scoredShortage);
    $resolved = count(array_filter($scoredShortage, fn($d) => $d['resolved_at'] !== null));
    $unresolvedCritical = count(array_filter($scoredShortage, fn($d) => $d['resolved_at'] === null && $d['severity'] === 'critical'));
    if ($totalShortage > 0) {
        $shortageScore = max(0, min(100, ($resolved / $totalShortage * 100) - $unresolvedCritical * 15));
    } else {
        $shortageScore = 100.0; // nothing reported broken — neutral, not penalized
    }
    $pillars['shortage'] = ['label' => 'Διαχείριση Ελλείψεων', 'weight' => 20, 'available' => true, 'score' => $shortageScore, 'raw' => ['resolved' => $resolved, 'total' => $totalShortage, 'unresolved_critical' => $unresolvedCritical]];

    if ($capacity > 0) {
        $pillars['staffing'] = ['label' => 'Στελέχωση / Κάλυψη', 'weight' => 15, 'available' => true, 'score' => max(0, min(100, $approvedCount / $capacity * 100)), 'raw' => ['approved' => $approvedCount, 'capacity' => $capacity]];
    } else {
        $pillars['staffing'] = ['label' => 'Στελέχωση / Κάλυψη', 'weight' => 15, 'available' => false, 'score' => null, 'raw' => []];
    }

    if ($debrief) {
        $ratingScore = ((int) $debrief['rating']) / 5 * 100;
        $objectivesScore = ['YES' => 100, 'PARTIAL' => 55, 'NO' => 15][$debrief['objectives_met']] ?? 55;
        $pillars['debrief'] = ['label' => 'Απολογισμός Debrief', 'weight' => 20, 'available' => true, 'score' => $ratingScore * 0.6 + $objectivesScore * 0.4, 'raw' => ['rating' => (int) $debrief['rating'], 'objectives' => $debrief['objectives_met']]];
    } else {
        $pillars['debrief'] = ['label' => 'Απολογισμός Debrief', 'weight' => 20, 'available' => false, 'score' => null, 'raw' => []];
    }

    // ── shared headline timing metrics (hero tiles on both pages) + command/
    //    admin responsiveness — how fast the command staff SAW (acknowledged)
    //    and RESOLVED teams' shortage reports. Deliberately a separate
    //    evaluation from the 'shortage' pillar above (which grades the
    //    *outcome* — resolved or not, penalized for unresolved criticals) —
    //    this one grades *speed*, and is null (not defaulted to neutral) when
    //    there are zero shortage reports, since there's nothing to judge the
    //    command staff's reaction time on. Same forgotten-aware treatment as
    //    the response pillar — a shortage seen 16 hours late shouldn't erase
    //    every other same-day acknowledgment from the average. ────────────
    // Asymmetric on purpose. SEEN counts never-seen reports against the score
    // (same hole as the response pillar: a report command staff never even
    // opened must not outrank one they opened late). RESOLVED does NOT — this
    // score is documented right above as grading *speed*, with the separate
    // 'shortage' pillar grading the *outcome*; folding never-resolved in here
    // would quietly turn half of the command score into a second outcome
    // measure and double-count the same failure on two different reports.
    $seenCalc = missionScoreForgottenAwareSpeed(array_column($scoredShortage, 'seen_minutes'), $responseHalfLifeMinutes, $forgottenThresholdMinutes, $forgottenPenalty, true);
    $resolvedCalc = missionScoreForgottenAwareSpeed(array_column($scoredShortage, 'resolved_minutes'), $resolutionHalfLifeMinutes, $forgottenThresholdMinutes, $forgottenPenalty);
    $seenCount = count(array_filter($scoredShortage, fn($d) => $d['seen_minutes'] !== null));

    $commandParts = [];
    if ($seenCalc['available']) $commandParts[] = ['score' => $seenCalc['score'], 'weight' => 50];
    if ($resolvedCalc['available']) $commandParts[] = ['score' => $resolvedCalc['score'], 'weight' => 50];
    if ($totalShortage > 0 && !empty($commandParts)) {
        $cWeightSum = array_sum(array_column($commandParts, 'weight'));
        $cWeightedScore = array_sum(array_map(fn($p) => $p['score'] * $p['weight'], $commandParts));
        $commandScore = round($cWeightedScore / $cWeightSum, 2);
        $commandTier = missionScoreTierMeta($commandScore);
        $commandAvailable = true;
    } else {
        $commandScore = null;
        $commandTier = null;
        $commandAvailable = false;
    }
    $command = [
        'available'          => $commandAvailable,
        'score'              => $commandScore,
        'tier'               => $commandTier,
        'avg_seen'           => $seenCalc['avg_minutes'],
        'avg_resolved'       => $resolvedCalc['avg_minutes'],
        'seen_rate'          => $totalShortage ? round($seenCount / $totalShortage * 100) : null,
        'resolved_rate'      => $totalShortage ? round($resolved / $totalShortage * 100) : null,
        'total_reports'      => $totalShortage,
        'forgotten_incidents' => $forgottenShortages,
    ];
    // Captured now, before the per-team loop below reuses $avgAck as its own
    // local (per-team) variable name — these are the mission-wide values.
    $metrics = [
        'avg_ack'           => $responseCalc['avg_minutes'],
        'avg_fulfill'       => $avgFulfillMinutes,
        'avg_seen'          => $seenCalc['avg_minutes'],
        'avg_resolved'      => $resolvedCalc['avg_minutes'],
        'forgotten_orders'  => $responseCalc['forgotten_count'],
        'forgotten_fulfill' => $fulfillSpeedStats['forgotten_count'],
        'forgotten_seen'    => $seenCalc['forgotten_count'],
        'forgotten_resolved' => $resolvedCalc['forgotten_count'],
    ];

    // ── historical baseline — same mission_type_id, everything except this
    //    mission, same forgotten-minutes cutoff applied to every side of the
    //    comparison so a past fluke can't distort the baseline either.
    //    Cheap set-based aggregation (not a per-mission computeMissionScore()
    //    call in a loop) since only a handful of numbers are needed. Gated on
    //    a small minimum sample so 1-2 historical data points don't produce a
    //    noisy "50% faster than history" claim. avg_fulfill/avg_seen/
    //    avg_resolved back the hero-tile trend arrows (mission-report-print.php)
    //    only — no narrative sentence reads them, unlike avg_ack/completion_rate
    //    which generateMissionObserverNarrative() already cites. ─────────────
    $missionTypeId = (int) dbFetchValue("SELECT mission_type_id FROM missions WHERE id = ?", [$missionId]);
    $historical = [
        'avg_ack' => null, 'avg_ack_sample' => 0,
        'completion_rate' => null, 'completion_sample' => 0,
        'avg_fulfill' => null, 'avg_fulfill_sample' => 0,
        'avg_seen' => null, 'avg_seen_sample' => 0,
        'avg_resolved' => null, 'avg_resolved_sample' => 0,
    ];
    if ($missionTypeId) {
        $histAck = dbFetchOne(
            "SELECT AVG(TIMESTAMPDIFF(MINUTE, o.created_at, r.acknowledged_at)) AS avg_ack, COUNT(*) AS n
             FROM mission_order_recipients r
             JOIN mission_orders o ON o.id = r.order_id
             JOIN missions m ON m.id = o.mission_id
             WHERE m.mission_type_id = ? AND m.id != ? AND m.deleted_at IS NULL
               AND r.acknowledged_at IS NOT NULL
               AND TIMESTAMPDIFF(MINUTE, o.created_at, r.acknowledged_at) <= ?",
            [$missionTypeId, $missionId, $forgottenThresholdMinutes]
        );
        $histCompletion = dbFetchOne(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN r.fulfilled_at IS NOT NULL THEN 1 ELSE 0 END) AS fulfilled
             FROM mission_order_recipients r
             JOIN mission_orders o ON o.id = r.order_id
             JOIN missions m ON m.id = o.mission_id
             WHERE m.mission_type_id = ? AND m.id != ? AND m.deleted_at IS NULL
               AND o.order_type NOT IN (" . missionAckOnlyTypesSql() . ")",
            [$missionTypeId, $missionId]
        );
        $histFulfill = dbFetchOne(
            "SELECT AVG(TIMESTAMPDIFF(MINUTE, o.created_at, r.fulfilled_at)) AS avg_fulfill, COUNT(*) AS n
             FROM mission_order_recipients r
             JOIN mission_orders o ON o.id = r.order_id
             JOIN missions m ON m.id = o.mission_id
             WHERE m.mission_type_id = ? AND m.id != ? AND m.deleted_at IS NULL
               AND r.fulfilled_at IS NOT NULL
               AND TIMESTAMPDIFF(MINUTE, o.created_at, r.fulfilled_at) <= ?",
            [$missionTypeId, $missionId, $forgottenThresholdMinutes]
        );
        $histSeen = dbFetchOne(
            "SELECT AVG(TIMESTAMPDIFF(MINUTE, r.created_at, r.acknowledged_at)) AS avg_seen, COUNT(*) AS n
             FROM mission_shortage_reports r
             JOIN missions m ON m.id = r.mission_id
             WHERE m.mission_type_id = ? AND m.id != ? AND m.deleted_at IS NULL
               AND r.acknowledged_at IS NOT NULL
               AND TIMESTAMPDIFF(MINUTE, r.created_at, r.acknowledged_at) <= ?",
            [$missionTypeId, $missionId, $forgottenThresholdMinutes]
        );
        $histResolved = dbFetchOne(
            "SELECT AVG(TIMESTAMPDIFF(MINUTE, r.created_at, r.resolved_at)) AS avg_resolved, COUNT(*) AS n
             FROM mission_shortage_reports r
             JOIN missions m ON m.id = r.mission_id
             WHERE m.mission_type_id = ? AND m.id != ? AND m.deleted_at IS NULL
               AND r.resolved_at IS NOT NULL
               AND TIMESTAMPDIFF(MINUTE, r.created_at, r.resolved_at) <= ?",
            [$missionTypeId, $missionId, $forgottenThresholdMinutes]
        );

        $histAckN = $histAck ? (int) $histAck['n'] : 0;
        $histTotal = $histCompletion ? (int) $histCompletion['total'] : 0;
        $histFulfillN = $histFulfill ? (int) $histFulfill['n'] : 0;
        $histSeenN = $histSeen ? (int) $histSeen['n'] : 0;
        $histResolvedN = $histResolved ? (int) $histResolved['n'] : 0;

        $historical = [
            'avg_ack'            => ($histAckN >= 3 && $histAck['avg_ack'] !== null) ? round((float) $histAck['avg_ack'], 1) : null,
            'avg_ack_sample'     => $histAckN,
            'completion_rate'    => ($histTotal >= 3) ? round(((int) $histCompletion['fulfilled']) / $histTotal * 100) : null,
            'completion_sample'  => $histTotal,
            'avg_fulfill'        => ($histFulfillN >= 3 && $histFulfill['avg_fulfill'] !== null) ? round((float) $histFulfill['avg_fulfill'], 1) : null,
            'avg_fulfill_sample' => $histFulfillN,
            'avg_seen'           => ($histSeenN >= 3 && $histSeen['avg_seen'] !== null) ? round((float) $histSeen['avg_seen'], 1) : null,
            'avg_seen_sample'    => $histSeenN,
            'avg_resolved'       => ($histResolvedN >= 3 && $histResolved['avg_resolved'] !== null) ? round((float) $histResolved['avg_resolved'], 1) : null,
            'avg_resolved_sample' => $histResolvedN,
        ];
    }

    $hasSubstantiveData = $pillars['response']['available'] || $pillars['completion']['available']
        || $pillars['staffing']['available'] || $pillars['debrief']['available'];
    $weightSum = 0;
    $weightedScore = 0.0;
    foreach ($pillars as $p) {
        if ($p['available']) {
            $weightSum += $p['weight'];
            $weightedScore += $p['weight'] * $p['score'];
        }
    }
    $overall = ($hasSubstantiveData && $weightSum > 0) ? round($weightedScore / $weightSum, 2) : null;
    $overallTier = $overall !== null ? missionScoreTierMeta($overall) : null;

    // ── per-team leaderboard, grouped by team_id (not the display-string
    //    team_label) so it can't be confused by two teams that happen to
    //    render identically — see computeMissionResponseReport()'s $detail
    //    (already carries team_id) and $shortageDetail (carries it as of the
    //    field added just above this function). Built from the same
    //    approved-only $scoredDetail/$scoredShortage as the mission-wide
    //    pillars above, not the raw $detail/$shortageDetail. ──────────────
    $byTeamOrders = [];
    foreach ($scoredDetail as $row) {
        $tid = $row['team_id'];
        if ($tid === null) continue;
        if (!isset($byTeamOrders[$tid])) {
            $byTeamOrders[$tid] = ['count' => 0, 'completable' => 0, 'ack_minutes' => [], 'fulfill_count' => 0, 'timeline' => [], 'worst' => null, 'unanswered_example' => null];
        }
        $byTeamOrders[$tid]['count']++;
        // Completion is judged over the orders that CAN be completed only; an
        // acknowledge-only order still counts in 'count' (and so in the
        // response-speed pillar, which grades the acknowledgment).
        if (missionOrderCanBeCompleted($row['order_type'] ?? null)) {
            $byTeamOrders[$tid]['completable']++;
        }
        // Nulls are pushed too, unlike before — the speed helper is now told
        // to count them as "never acknowledged" rather than silently dropping
        // them, so it needs to actually see them.
        $byTeamOrders[$tid]['ack_minutes'][] = $row['ack_minutes'];
        if ($row['fulfill_minutes'] !== null && missionOrderCanBeCompleted($row['order_type'] ?? null)) {
            $byTeamOrders[$tid]['fulfill_count']++;
        }
        // Kept for the narrative only (trajectory + named worst-order
        // callout); no pillar arithmetic reads either of these.
        $byTeamOrders[$tid]['timeline'][] = ['sent_at' => $row['sent_at'], 'ack_minutes' => $row['ack_minutes']];
        $worst = $byTeamOrders[$tid]['worst'];
        if ($row['ack_minutes'] !== null && ($worst === null || $row['ack_minutes'] > $worst['minutes'])) {
            $byTeamOrders[$tid]['worst'] = ['label' => $row['type_label'], 'order_label' => $row['label'], 'user_name' => $row['user_name'], 'minutes' => $row['ack_minutes']];
        }
        if ($row['ack_minutes'] === null && $byTeamOrders[$tid]['unanswered_example'] === null) {
            $byTeamOrders[$tid]['unanswered_example'] = ['label' => $row['type_label'], 'order_label' => $row['label'], 'user_name' => $row['user_name']];
        }
    }
    $byTeamShortage = [];
    foreach ($scoredShortage as $row) {
        $tid = $row['team_id'];
        if ($tid === null) continue;
        if (!isset($byTeamShortage[$tid])) {
            $byTeamShortage[$tid] = ['count' => 0, 'resolved' => 0, 'unresolvedCritical' => 0];
        }
        $byTeamShortage[$tid]['count']++;
        if ($row['resolved_at'] !== null) {
            $byTeamShortage[$tid]['resolved']++;
        } elseif ($row['severity'] === 'critical') {
            $byTeamShortage[$tid]['unresolvedCritical']++;
        }
    }

    // One batch of grouped queries for every team's fieldwork, fetched before
    // the loop rather than inside it — see computeMissionTeamFieldwork()'s own
    // note on why this page must not issue per-team queries.
    $fieldwork = computeMissionTeamFieldwork($missionId);
    $emptyFieldwork = [
        'waypoints_total' => 0, 'waypoints_completed' => 0, 'waypoints_skipped' => 0,
        'waypoints_skipped_with_reason' => 0, 'waypoints_untouched' => 0,
        'out_of_sequence' => 0, 'skip_reason_example' => null,
        'sectors_assigned' => 0, 'sectors_completed' => 0, 'sectors_in_progress' => 0,
        'sectors_needs_recheck' => 0, 'sectors_not_started' => 0,
        'breaches' => 0, 'breach_area' => null,
        'sos_alerts' => 0, 'incidents' => 0, 'poi_photos' => 0, 'field_media' => 0,
    ];

    $teamScores = [];
    foreach ($teams as $team) {
        $tid = (int) $team['id'];
        $orders = $byTeamOrders[$tid] ?? null;
        $shortages = $byTeamShortage[$tid] ?? null;
        $fw = $fieldwork[$tid] ?? $emptyFieldwork;
        $fwDiscipline = missionTeamDisciplineScore($fw);
        // Fieldwork alone is now enough to put a team on the leaderboard. A
        // team can be given a route to walk and no radio orders at all, and
        // before this it vanished from the report entirely.
        if ($orders === null && $shortages === null && !$fwDiscipline['available']) {
            continue; // nothing to score this team on — excluded from the leaderboard entirely
        }

        // raw fields deliberately mirror only the distance-independent
        // dimensions (order-ACKNOWLEDGMENT speed — a device/UI action, not
        // travel — completion rate, and shortage handling) so anything built
        // from them (the team-comparison narrative below) can never compare
        // teams on dispatch-arrival time, which depends on how far each
        // team's point was and isn't a fair performance signal.
        $teamPillars = [];
        $teamResponseCalc = $orders ? missionScoreForgottenAwareSpeed($orders['ack_minutes'], $responseHalfLifeMinutes, $forgottenThresholdMinutes, $forgottenPenalty, true) : ['available' => false, 'score' => null, 'avg_minutes' => null, 'forgotten_count' => 0, 'unanswered_count' => 0, 'answered_rate' => null];
        if ($teamResponseCalc['available']) {
            $teamPillars['response'] = ['weight' => 45, 'available' => true, 'score' => $teamResponseCalc['score'], 'raw' => ['avg_minutes' => $teamResponseCalc['avg_minutes'], 'forgotten_count' => $teamResponseCalc['forgotten_count']]];
        } else {
            $teamPillars['response'] = ['weight' => 45, 'available' => false, 'score' => null, 'raw' => []];
        }
        if ($orders && $orders['completable'] > 0) {
            $teamPillars['completion'] = ['weight' => 35, 'available' => true, 'score' => $orders['fulfill_count'] / $orders['completable'] * 100, 'raw' => ['fulfilled' => $orders['fulfill_count'], 'total' => $orders['completable']]];
        } else {
            $teamPillars['completion'] = ['weight' => 35, 'available' => false, 'score' => null, 'raw' => []];
        }
        if ($shortages && $shortages['count'] > 0) {
            $rate = $shortages['resolved'] / $shortages['count'] * 100;
            $teamPillars['shortage'] = ['weight' => 20, 'available' => true, 'score' => max(0, min(100, $rate - $shortages['unresolvedCritical'] * 15)), 'raw' => ['resolved' => $shortages['resolved'], 'total' => $shortages['count'], 'unresolved_critical' => $shortages['unresolvedCritical']]];
        } else {
            // Unavailable, NOT a neutral 100. The mission-wide pillar can
            // afford "nothing reported = nothing went wrong" because it is one
            // score standing alone; here the teams are ranked against each
            // other, and a free 100 on a fifth of the weight systematically
            // floated every team that reported nothing above every team that
            // reported real problems and fixed them. With it unavailable the
            // remaining weights renormalise (45/35 of 80), so a team is only
            // ever ranked on dimensions it actually has data for — the same
            // rule the mission-wide pillars have always followed. 'raw' keeps
            // its shape so existing total-based filters still read cleanly.
            $teamPillars['shortage'] = ['weight' => 20, 'available' => false, 'score' => null, 'raw' => ['resolved' => 0, 'total' => 0]];
        }
        // Always-available third dimension. Replaces 'shortage' as the radar
        // chart's third axis in mission-report-print.php: shortage data is
        // absent for most teams in most missions, so keying a comparison
        // chart on it drew almost nobody, while consistency is derived from
        // the very orders that qualified the team for the leaderboard.
        // Weight 0 — it deliberately does NOT move the team's score (that
        // would double-count the same acknowledgment times the response
        // pillar already grades); it exists to be described, ranked and
        // plotted.
        // Weight 25 alongside response 45 / completion 35 / shortage 20. It is
        // unavailable whenever a mission used neither Route Orders nor search
        // sectors, which is most of them — so for those missions the weights
        // renormalise back to exactly what they were before this pillar
        // existed, and no historical score shifts. The mission-wide score is
        // deliberately NOT given a matching pillar: it feeds the stored
        // computed_score and the same-type historical baseline, and re-weighting
        // it again would make those incomparable across this release.
        $teamPillars['discipline'] = ['weight' => 25, 'available' => $fwDiscipline['available'], 'score' => $fwDiscipline['score'], 'raw' => $fw];

        $teamConsistency = missionTeamConsistency($orders['ack_minutes'] ?? [], $forgottenThresholdMinutes);
        $teamPillars['consistency'] = ['weight' => 0, 'available' => $teamConsistency['available'], 'score' => $teamConsistency['score'], 'raw' => ['median' => $teamConsistency['median'], 'p90' => $teamConsistency['p90'], 'spread' => $teamConsistency['spread'], 'sample' => $teamConsistency['sample']]];

        // How many observations stand behind each pillar. Response and
        // completion are two readings of the same orders (completion skips the
        // acknowledge-only ones, which have nothing to complete); discipline
        // counts every waypoint and sector the team was given.
        $orderN = (int) ($orders['count'] ?? 0);
        $pillarN = [
            'response'    => $orderN,
            // Only orders that can be completed stand behind a completion rate.
            'completion'  => (int) ($orders['completable'] ?? 0),
            'shortage'    => (int) ($shortages['count'] ?? 0),
            'discipline'  => (int) $fw['waypoints_total'] + (int) $fw['sectors_assigned'],
            'consistency' => (int) $teamConsistency['sample'],
        ];
        // Each pillar keeps its RAW score (what happened) and gains an
        // 'adjusted' one (what that is worth given how little or how much it
        // rests on). The weighted score that ranks the team uses the adjusted
        // one: see missionScoreEvidenceWeight() for why a 1/1 must not outrank
        // an 8/9. Consistency has weight 0 and is described, never scored, so
        // it is carried over unadjusted.
        foreach ($teamPillars as $key => &$tp) {
            $tp['n'] = $pillarN[$key] ?? 0;
            if (!$tp['available']) {
                $tp['adjusted'] = null;
                $tp['credibility'] = null;
            } elseif ($key === 'consistency') {
                $tp['adjusted'] = $tp['score'];
                $tp['credibility'] = 1.0;
            } else {
                $adj = missionScoreEvidenceAdjust((float) $tp['score'], $tp['n']);
                $tp['adjusted'] = $adj['adjusted'];
                $tp['credibility'] = $adj['credibility'];
            }
        }
        unset($tp);

        $tWeightSum = 0;
        $tWeightedScore = 0.0;
        $tRawWeightedScore = 0.0;
        $tCredibilitySum = 0.0;
        foreach ($teamPillars as $p) {
            if ($p['available']) {
                $tWeightSum += $p['weight'];
                $tWeightedScore += $p['weight'] * $p['adjusted'];
                $tRawWeightedScore += $p['weight'] * $p['score'];
                $tCredibilitySum += $p['weight'] * $p['credibility'];
            }
        }
        if ($tWeightSum === 0) continue;
        $tScore = round($tWeightedScore / $tWeightSum, 2);
        $tRawScore = round($tRawWeightedScore / $tWeightSum, 2);
        // Pillar-weighted, so a team measured mostly on one thin pillar reads
        // as thin even when a small pillar is well supported.
        $tCredibility = $tCredibilitySum / $tWeightSum;
        $tEvidenceLevel = missionScoreEvidenceLevel($tCredibility);

        // Scores computed over different pillar sets are not comparable, and
        // the renormalise-on-unavailable rule means a team measured on one
        // narrow thing can post a perfect number. A team that walked four
        // waypoints and was never given a radio order scored 100.00 and
        // outranked a team that scored 96.73 across four pillars and nineteen
        // observations — which is not a finer-grained judgement, it is a
        // category error.
        //
        // So a single-pillar team is shown with its score but left out of the
        // ranking, exactly as computeMissionScore() already leaves $overall
        // null when no substantive pillar has data, and as
        // mission-report-print.php already refuses to draw a 1-2 axis radar
        // ("degenerate"). Its score is still real — it just is not a placing.
        // 'consistency' is excluded from the count: it is a weight-0
        // descriptive pillar and contributes nothing to $tScore, so counting
        // it would let a team qualify on evidence its score never saw.
        $scoringPillars = array_filter($teamPillars, fn($p, $k) => $p['available'] && $k !== 'consistency', ARRAY_FILTER_USE_BOTH);
        $isRanked = count($scoringPillars) >= 2;

        $teamScores[] = [
            'team_id'     => $tid,
            'codename'    => $team['codename'],
            'team_number' => $team['team_number'],
            'color'       => $team['color'] ?: '#898781',
            // 'score' is the EVIDENCE-ADJUSTED score — the one that ranks the
            // team, sets its tier and is quoted by every narrative. 'raw_score'
            // is the same weighted mean over the unadjusted pillar scores,
            // kept so a report can say honestly what the adjustment did.
            'score'       => $tScore,
            'raw_score'   => $tRawScore,
            'adjustment'  => round($tScore - $tRawScore, 2),
            'tier'        => missionScoreTierMeta($tScore),
            'ranked'      => $isRanked,
            'pillar_count' => count($scoringPillars),
            'order_count' => $orders['count'] ?? 0,
            // Every observation behind the score, of any kind.
            'evidence_n'  => $orderN + (int) ($shortages['count'] ?? 0) + (int) $fw['waypoints_total'] + (int) $fw['sectors_assigned'],
            'credibility' => round($tCredibility, 4),
            'evidence_level' => $tEvidenceLevel[0],
            'evidence_label' => $tEvidenceLevel[1],
            'pillars'     => $teamPillars,
            // ── narrative-only enrichment below. None of it feeds $tScore;
            //    it exists so generateTeamComparisonNarrative() can say WHY a
            //    team ranked where it did instead of only restating the rank.
            'shortage_count'   => $shortages['count'] ?? 0,
            'unanswered_count' => $teamResponseCalc['unanswered_count'] ?? 0,
            'answered_rate'    => $teamResponseCalc['answered_rate'],
            'forgotten_count'  => $teamResponseCalc['forgotten_count'] ?? 0,
            'consistency'      => $teamConsistency,
            'trajectory'       => missionTeamTrajectory($orders['timeline'] ?? [], $forgottenThresholdMinutes),
            'worst_order'      => $orders['worst'] ?? null,
            'unanswered_example' => $orders['unanswered_example'] ?? null,
            'fieldwork'        => $fw,
        ];
    }
    // Ranked teams first and numbered; unranked ones keep their score, sort
    // among themselves, and carry rank null so every renderer has to decide
    // what to show rather than silently printing a placing it did not earn.
    // A dead heat goes to the team with more behind its score.
    usort($teamScores, fn($a, $b) =>
        ($b['ranked'] <=> $a['ranked'])
        ?: ($b['score'] <=> $a['score'])
        ?: ($b['evidence_n'] <=> $a['evidence_n'])
        ?: ($b['order_count'] <=> $a['order_count']));
    $place = 0;
    foreach ($teamScores as &$t) {
        $t['rank'] = $t['ranked'] ? ++$place : null;
        $t['raw_rank'] = null;
    }
    unset($t);
    // Where the UNADJUSTED score would have put each ranked team. Only here so
    // a report can say "without the weighting, X would have been first" when
    // that is true — it never decides a placing.
    $rawOrder = array_keys(array_filter($teamScores, fn($t) => $t['ranked']));
    usort($rawOrder, fn($i, $j) =>
        ($teamScores[$j]['raw_score'] <=> $teamScores[$i]['raw_score'])
        ?: ($teamScores[$j]['evidence_n'] <=> $teamScores[$i]['evidence_n']));
    foreach ($rawOrder as $pos => $i) {
        $teamScores[$i]['raw_rank'] = $pos + 1;
    }

    return [
        'overall'            => $overall,
        'tier'               => $overallTier,
        'pillars'            => $pillars,
        'teams'              => $teamScores,
        'metrics'            => $metrics,
        'command'            => $command,
        'forgotten_orders'   => $forgottenOrders,
        'historical'         => $historical,
        'response_histogram' => $responseHistogram,
    ];
}

/**
 * War Room: per-order-type breakdown (pie + bar chart + table) shared by
 * mission-stats.php and mission-report-print.php — previously two
 * byte-identical inline loops over $report['detail'], now one function so
 * the two pages can't drift. Forgotten-aware (missionSpeedBucketStats()) on
 * both the ack and fulfill side, unlike the plain mean it replaces. Operates
 * on the raw, unfiltered $detail rows computeMissionResponseReport() already
 * returns (canceled-participant rows included, same as the rest of that
 * archival dataset) — this changes only the averaging formula, never which
 * rows are counted.
 */
function computeMissionOrderTypeBreakdown(array $detail, int $thresholdMinutes): array {
    $byType = [];
    foreach ($detail as $row) {
        $t = $row['order_type'];
        if (!isset($byType[$t])) {
            $byType[$t] = ['label' => $row['type_label'], 'count' => 0, 'ack_minutes' => [], 'fulfill_minutes' => []];
        }
        $byType[$t]['count']++;
        if ($row['ack_minutes'] !== null) $byType[$t]['ack_minutes'][] = $row['ack_minutes'];
        if ($row['fulfill_minutes'] !== null) $byType[$t]['fulfill_minutes'][] = $row['fulfill_minutes'];
    }
    $result = [];
    foreach ($byType as $type => $s) {
        $ackStats = missionSpeedBucketStats($s['ack_minutes'], $thresholdMinutes);
        $fulfillStats = missionSpeedBucketStats($s['fulfill_minutes'], $thresholdMinutes);
        $result[] = [
            'order_type'              => $type,
            'label'                   => $s['label'],
            'count'                   => $s['count'],
            'avg_ack_minutes'         => $ackStats['avg_minutes'],
            'forgotten_ack_count'     => $ackStats['forgotten_count'],
            'avg_fulfill_minutes'     => $fulfillStats['avg_minutes'],
            'forgotten_fulfill_count' => $fulfillStats['forgotten_count'],
        ];
    }
    return $result;
}

/**
 * War Room: per-team order-response rollup (bar charts + print table) for
 * mission-stats.php/mission-report-print.php — same shape as
 * computeMissionResponseReport()'s own $summary, but with forgotten-aware
 * avg_ack_minutes/avg_fulfill_minutes instead of a plain mean. Deliberately
 * NOT folded into computeMissionResponseReport() itself: that function's
 * $summary is also read verbatim by mission-response-report.php's live
 * (STATUS_OPEN-gated) JSON endpoint, rendered directly inside war-room.php's
 * own "Αναφορά Χρόνων Απόκρισης" modal — mutating $summary's averaging
 * formula in place would silently change that live in-mission surface's
 * numbers too, with no forgotten-count context ever shown there, which is
 * out of scope here. Operates on the same raw, unfiltered $detail rows
 * $summary already uses (canceled-participant rows included) — only the
 * averaging formula differs, never which rows are counted.
 */
function computeMissionTeamSpeedBreakdown(array $detail, int $thresholdMinutes): array {
    $byTeam = [];
    foreach ($detail as $row) {
        $label = $row['team_label'];
        if (!isset($byTeam[$label])) {
            $byTeam[$label] = ['count' => 0, 'completable' => 0, 'ack_count' => 0, 'fulfill_count' => 0, 'ack_minutes' => [], 'fulfill_minutes' => []];
        }
        $byTeam[$label]['count']++;
        if (missionOrderCanBeCompleted($row['order_type'] ?? null)) $byTeam[$label]['completable']++;
        if ($row['ack_minutes'] !== null) { $byTeam[$label]['ack_count']++; $byTeam[$label]['ack_minutes'][] = $row['ack_minutes']; }
        if ($row['fulfill_minutes'] !== null) { $byTeam[$label]['fulfill_count']++; $byTeam[$label]['fulfill_minutes'][] = $row['fulfill_minutes']; }
    }
    $result = [];
    foreach ($byTeam as $label => $s) {
        $ackStats = missionSpeedBucketStats($s['ack_minutes'], $thresholdMinutes);
        $fulfillStats = missionSpeedBucketStats($s['fulfill_minutes'], $thresholdMinutes);
        $result[] = [
            'team_label'              => $label,
            'order_count'             => $s['count'],
            'ack_rate'                => $s['count'] ? round($s['ack_count'] / $s['count'] * 100) : 0,
            'fulfill_rate'            => $s['completable'] ? round($s['fulfill_count'] / $s['completable'] * 100) : 0,
            'avg_ack_minutes'         => $ackStats['avg_minutes'],
            'forgotten_ack_count'     => $ackStats['forgotten_count'],
            'avg_fulfill_minutes'     => $fulfillStats['avg_minutes'],
            'forgotten_fulfill_count' => $fulfillStats['forgotten_count'],
        ];
    }
    usort($result, fn($a, $b) => $b['order_count'] <=> $a['order_count']);
    return $result;
}

/**
 * War Room: classifies a current-vs-historical minutes comparison into
 * better/worse/neutral at the same ±10% dead zone
 * generateMissionObserverNarrative()'s avg_ack-vs-historical sentence uses
 * (see its own dead-zone block below), so the hero-tile trend arrows
 * (mission-report-print.php) and that narrative sentence can never disagree
 * on the cutoff. Lower minutes is always "better" here (every caller is a
 * response/resolution-speed metric). Returns null when either side of the
 * comparison is missing.
 */
function missionMinutesTrend(?float $current, ?float $historical): ?array {
    if ($current === null || $historical === null || $historical <= 0) {
        return null;
    }
    $diffPct = round((($current - $historical) / $historical) * 100);
    if ($diffPct <= -10) return ['direction' => 'better', 'pct' => (int) abs($diffPct)];
    if ($diffPct >= 10) return ['direction' => 'worse', 'pct' => (int) $diffPct];
    return ['direction' => 'neutral', 'pct' => (int) $diffPct];
}

/**
 * War Room: per-pillar improvement suggestions, keyed the same as
 * computeMissionScore()'s $pillars. Extracted out of
 * generateMissionObserverNarrative() so generateWarRoomComparisonNarrative()
 * (reports.php's cross-mission trends tab) can cite the same advice text
 * instead of a second, independently-drifting copy.
 */
function missionScoreRecommendations(): array {
    return [
        'response'   => 'Εξετάστε συντομότερες υπενθυμίσεις (push notification) προς τις ομάδες όταν μια εντολή μένει αναπάντητη για μεγάλο διάστημα.',
        'completion' => 'Εξετάστε αν οι εντολές ήταν σαφείς και εφικτές εντός του διαθέσιμου χρόνου κάθε ομάδας.',
        'shortage'   => 'Εξετάστε ταχύτερη πρώτη ανταπόκριση στις αναφορές έλλειψης, ιδίως τις κρίσιμες.',
        'staffing'   => 'Εξετάστε αύξηση του αριθμού διαθέσιμων εθελοντών ή καλύτερη προ-δρομολόγηση βαρδιών στην επόμενη αποστολή.',
        'debrief'    => 'Εξετάστε πιο αναλυτική τεκμηρίωση των στόχων πριν την έναρξη της επόμενης αποστολής.',
    ];
}

/**
 * War Room: composes the "expert observer" paragraph for the score section —
 * one paragraph of Greek prose grounded in the actual pillar numbers (not
 * generic boilerplate), naming the strongest/weakest measured area and, for
 * a low score, explicitly recommending what to improve. Pure function of
 * computeMissionScore()'s own output — no new queries, always regenerated
 * live rather than stored, same "computed, not cached" philosophy as every
 * other number on this report.
 */
function missionScorePillarPhrase(string $key, array $pillar, bool $positive): string {
    $raw = $pillar['raw'] ?? [];
    switch ($key) {
        case 'response':
            $m = $raw['avg_minutes'] ?? null;
            if ($m === null) return '';
            return $positive
                ? "Ο μέσος χρόνος απόκρισης των ομάδων στις εντολές ήταν {$m} λεπτά, χρόνος που υποδηλώνει υψηλή ετοιμότητα και καλή ροή επικοινωνίας."
                : "Ο μέσος χρόνος απόκρισης των ομάδων στις εντολές έφτασε τα {$m} λεπτά, χρόνος αυξημένος για επιχειρησιακό περιβάλλον που απαιτεί άμεση αντίδραση.";
        case 'completion':
            $f = $raw['fulfilled'] ?? 0;
            $t = $raw['total'] ?? 0;
            if ($t === 0) return '';
            $rate = round($f / $t * 100);
            return $positive
                ? "Ολοκληρώθηκαν {$f} από τις {$t} εντολές ({$rate}%), δείχνοντας συνέπεια στην εκτέλεση του έργου που ανατέθηκε."
                : "Ολοκληρώθηκαν μόλις {$f} από τις {$t} εντολές ({$rate}%), ποσοστό που αφήνει σημαντικό αριθμό εντολών ημιτελείς ή αναπάντητες.";
        case 'shortage':
            $r = $raw['resolved'] ?? 0;
            $t = $raw['total'] ?? 0;
            if ($t === 0) return 'Δεν αναφέρθηκαν ελλείψεις κατά τη διάρκεια της αποστολής.';
            $rate = round($r / $t * 100);
            $uc = $raw['unresolved_critical'] ?? 0;
            $extra = '';
            if ($uc > 0) {
                $extra = ' Ιδιαίτερη ανησυχία προκαλεί το γεγονός ότι ' . ($uc === 1 ? 'μία κρίσιμη αναφορά παρέμεινε ανεπίλυτη' : "{$uc} κρίσιμες αναφορές παρέμειναν ανεπίλυτες") . '.';
            }
            return $positive
                ? "Λύθηκαν {$r} από τις {$t} αναφορές έλλειψης ({$rate}%), απόδειξη αποτελεσματικής διαχείρισης προβλημάτων στο πεδίο."
                : "Λύθηκαν μόνο {$r} από τις {$t} αναφορές έλλειψης ({$rate}%).{$extra}";
        case 'staffing':
            $a = $raw['approved'] ?? 0;
            $c = $raw['capacity'] ?? 0;
            if ($c === 0) return '';
            $rate = round($a / $c * 100);
            return $positive
                ? "Η κάλυψη βαρδιών ήταν επαρκής, με {$a} από {$c} διαθέσιμες θέσεις εθελοντών καλυμμένες ({$rate}%)."
                : "Η κάλυψη βαρδιών ήταν ανεπαρκής, με μόλις {$a} από {$c} διαθέσιμες θέσεις εθελοντών καλυμμένες ({$rate}%), γεγονός που περιόρισε τους διαθέσιμους πόρους στο πεδίο.";
        case 'debrief':
            $rt = $raw['rating'] ?? null;
            if ($rt === null) return '';
            $objText = ['YES' => 'πλήρως επιτεύχθηκαν', 'PARTIAL' => 'επιτεύχθηκαν εν μέρει', 'NO' => 'δεν επιτεύχθηκαν'][$raw['objectives'] ?? ''] ?? 'επιτεύχθηκαν εν μέρει';
            return $positive
                ? "Ο υπεύθυνος αποστολής βαθμολόγησε την άσκηση με {$rt}/5 στο debrief, αναφέροντας ότι οι στόχοι {$objText}."
                : "Ο υπεύθυνος αποστολής βαθμολόγησε την άσκηση με {$rt}/5 στο debrief, σημειώνοντας ότι οι στόχοι {$objText} — αυτοαξιολόγηση που επιβεβαιώνει τα περιθώρια βελτίωσης.";
    }
    return '';
}

function generateMissionObserverNarrative(array $score, string $missionTitle): string {
    if ($score['overall'] === null) {
        return 'Δεν υπάρχουν επαρκή δεδομένα (εντολές, βάρδιες ή αναφορά debrief) ώστε ο παρατηρητής να διατυπώσει τεκμηριωμένη αξιολόγηση για αυτή την αποστολή.';
    }
    $tier = $score['tier'][0];
    $overallFmt = number_format($score['overall'], 1);
    $title = $missionTitle !== '' ? " «{$missionTitle}»" : '';

    $openers = [
        'good'     => "Η άσκηση{$title} ολοκληρώθηκε με άριστη συνολική επίδοση ({$overallFmt}/100), αντανακλώντας αποτελεσματικό συντονισμό μεταξύ ομάδων και διοίκησης.",
        'warning'  => "Η άσκηση{$title} ολοκληρώθηκε με ικανοποιητική συνολική επίδοση ({$overallFmt}/100), με σαφή όμως περιθώρια βελτίωσης σε επιμέρους τομείς.",
        'critical' => "Η συνολική επίδοση της άσκησης{$title} ({$overallFmt}/100) υστερεί αισθητά από τον επιθυμητό στόχο και καταδεικνύει σοβαρά περιθώρια βελτίωσης.",
    ];
    $sentences = [$openers[$tier]];

    // Positive/negative phrasing is picked at a stricter 75-point bar than
    // the 65/85 tier-color bands — a "warning"-tier pillar (65-84) still
    // reads as "needs improvement" in prose, since a narrative benefits from
    // being a bit more discerning than a 3-color badge.
    $available = array_filter($score['pillars'], fn($p) => $p['available']);
    $weakest = null;
    if (count($available) >= 2) {
        uasort($available, fn($a, $b) => $a['score'] <=> $b['score']);
        $weakestKey = array_key_first($available);
        $strongestKey = array_key_last($available);
        $weakest = $available[$weakestKey];

        $strongPhrase = missionScorePillarPhrase($strongestKey, $available[$strongestKey], $available[$strongestKey]['score'] >= 75);
        if ($strongPhrase !== '') $sentences[] = $strongPhrase;
        if ($weakestKey !== $strongestKey) {
            $weakPhrase = missionScorePillarPhrase($weakestKey, $weakest, $weakest['score'] >= 75);
            if ($weakPhrase !== '') $sentences[] = $weakPhrase;
        }
    } elseif (count($available) === 1) {
        $onlyKey = array_key_first($available);
        $weakest = $available[$onlyKey];
        $onlyPhrase = missionScorePillarPhrase($onlyKey, $weakest, $weakest['score'] >= 75);
        if ($onlyPhrase !== '') $sentences[] = $onlyPhrase;
    }

    if ($score['historical']['avg_ack'] !== null && $score['metrics']['avg_ack'] !== null) {
        $hist = $score['historical']['avg_ack'];
        $diffPct = $hist > 0 ? round((($score['metrics']['avg_ack'] - $hist) / $hist) * 100) : 0;
        if ($diffPct <= -10) {
            $sentences[] = 'Ο μέσος χρόνος απόκρισης ήταν ' . abs($diffPct) . "% ταχύτερος από τον ιστορικό μέσο όρο ({$hist} λεπ.) για αποστολές ίδιου τύπου.";
        } elseif ($diffPct >= 10) {
            $sentences[] = 'Ο μέσος χρόνος απόκρισης ήταν ' . $diffPct . "% πιο αργός από τον ιστορικό μέσο όρο ({$hist} λεπ.) για αποστολές ίδιου τύπου.";
        } else {
            $sentences[] = "Ο μέσος χρόνος απόκρισης ήταν σε γενικές γραμμές στα ίδια επίπεδα με τον ιστορικό μέσο όρο ({$hist} λεπ.) για αποστολές ίδιου τύπου.";
        }
    }

    if (!empty($score['forgotten_orders'])) {
        $worst = $score['forgotten_orders'][0];
        $hours = round($worst['minutes'] / 60, 1);
        $extra = count($score['forgotten_orders']) > 1 ? ', εκ των οποίων δεν ήταν η μοναδική τέτοια περίπτωση.' : '.';
        $worstName = trim((string) ($worst['order_label'] ?? '')) !== '' ? $worst['order_label'] : $worst['label'];
        $sentences[] = "Ιδιαίτερη προσοχή χρειάζεται η εντολή «{$worstName}» προς {$worst['user_name']} ({$worst['team_label']}), η οποία έμεινε χωρίς επιβεβαίωση παραλαβής για περίπου {$hours} ώρες" . $extra;
    }

    $recommendations = missionScoreRecommendations();
    if ($tier === 'critical') {
        $weakKeys = [];
        foreach ($available as $key => $p) {
            if ($p['score'] < 65) $weakKeys[] = $key;
        }
        $weakKeys = array_slice($weakKeys, 0, 2);
        if (!empty($weakKeys)) {
            $weakLabels = array_map(fn($k) => $available[$k]['label'], $weakKeys);
            $sentences[] = 'Προτεραιότητα για μελλοντικές ασκήσεις θα πρέπει να αποτελέσει η βελτίωση σε: ' . implode(' και ', $weakLabels) . '.';
            foreach ($weakKeys as $k) {
                if (isset($recommendations[$k])) $sentences[] = $recommendations[$k];
            }
        }
    } elseif ($tier === 'warning' && $weakest !== null) {
        $sentences[] = "Ο τομέας «{$weakest['label']}» παραμένει ο πιο αδύναμος κρίκος και αξίζει ιδιαίτερη προσοχή στην επόμενη άσκηση.";
        $weakestKeyFinal = array_search($weakest, $available, true);
        if ($weakestKeyFinal !== false && isset($recommendations[$weakestKeyFinal])) $sentences[] = $recommendations[$weakestKeyFinal];
    } elseif ($tier === 'good') {
        if ($weakest !== null && $weakest['score'] < 85) {
            $sentences[] = "Παρά τη συνολικά άριστη εικόνα, ο τομέας «{$weakest['label']}» υπολείπεται ελαφρώς των υπολοίπων και θα μπορούσε να βελτιωθεί περαιτέρω.";
        } else {
            $sentences[] = 'Δεν εντοπίζονται αδυναμίες που να απαιτούν άμεση παρέμβαση.';
        }
    }

    $unavailable = array_filter($score['pillars'], fn($p) => !$p['available']);
    if (!empty($unavailable)) {
        $names = array_map(fn($p) => $p['label'], $unavailable);
        $sentences[] = 'Σημειώνεται ότι η αξιολόγηση δεν περιλαμβάνει: ' . implode(', ', $names) . ', λόγω έλλειψης σχετικών δεδομένων.';
    }

    return implode(' ', $sentences);
}

/**
 * War Room: the shorter companion paragraph for the new, deliberately
 * separate "command responsiveness" evaluation ($score['command']) — how
 * fast command staff saw and resolved teams' shortage reports, as judged on
 * its own rather than folded into the team-facing overall score.
 */
function generateCommandNarrative(array $command): string {
    if (!$command['available']) {
        return 'Δεν έχουν υποβληθεί αναφορές έλλειψης κατά τη διάρκεια της αποστολής, συνεπώς δεν υπάρχουν επαρκή δεδομένα για αξιολόγηση του χρόνου ανταπόκρισης της διοίκησης.';
    }
    $seenTxt = $command['avg_seen'] !== null ? number_format($command['avg_seen'], 1) . ' λεπτά' : '—';
    $resolvedTxt = $command['avg_resolved'] !== null ? number_format($command['avg_resolved'], 1) . ' λεπτά' : '—';
    $tier = $command['tier'][0];

    $base = "Η διοίκηση ανταποκρίθηκε στις {$command['total_reports']} αναφορές έλλειψης των ομάδων σε μέσο χρόνο παρατήρησης {$seenTxt} και προχώρησε σε επίλυση εντός {$resolvedTxt} κατά μέσο όρο.";
    $verdicts = [
        'good'     => 'Η ταχύτητα αυτή αντανακλά αποτελεσματική επιχειρησιακή εποπτεία και άμεση διαθεσιμότητα της διοίκησης.',
        'warning'  => 'Ο χρόνος αυτός είναι αποδεκτός, ωστόσο ταχύτερη πρώτη αντίδραση στις αναφορές θα ενίσχυε την επιχειρησιακή εικόνα.',
        'critical' => 'Ο χρόνος αυτός κρίνεται αυξημένος και ενδέχεται να έχει επιβαρύνει τη διαχείριση προβλημάτων στο πεδίο — συνιστάται στενότερη παρακολούθηση του καναλιού αναφορών σε επόμενες ασκήσεις.',
    ];
    $sentences = [$base, $verdicts[$tier]];

    if (!empty($command['forgotten_incidents'])) {
        $worst = $command['forgotten_incidents'][0];
        $hours = round($worst['minutes'] / 60, 1);
        $sentences[] = "Ιδιαίτερα αξιοσημείωτη είναι η αναφορά «{$worst['title']}» από {$worst['reporter_name']} ({$worst['team_label']}), η οποία παρέμεινε χωρίς παρατήρηση για περίπου {$hours} ώρες.";
    }

    return implode(' ', $sentences);
}

/**
 * War Room: the team-vs-team comparison paragraph appended after the main
 * observer narrative.
 *
 * Structure is a salience-ranked finding pool, not a fixed sentence order.
 * Every candidate observation is generated with a 0-100 salience and only the
 * six strongest are printed, so a mission where the teams differed mainly in
 * consistency reads differently from one where they differed mainly in speed
 * — the previous version emitted the same four slots in the same order every
 * time, which made every report read alike and buried the one thing that
 * actually mattered. Salience is computed from effect size rather than raw
 * difference wherever the two diverge (speed uses the ratio, not the minute
 * gap: 2-vs-8 minutes is a fourfold gap in reflexes while 40-vs-46 is noise,
 * yet both differ by six minutes).
 *
 * The opening (leaderboard spread) and the closing sample caveat sit outside
 * the ranking on purpose: the first is the topic sentence and the last
 * qualifies everything before it, so neither should have to compete for a
 * slot.
 *
 * Fieldwork findings (route stops, assigned sectors, restricted-area
 * breaches) join the same pool and compete on salience like everything else.
 * Two of them never compete on equal terms by design: a restricted-area breach
 * enters high because it is a safety matter rather than a performance one, and
 * an SOS or casualty incident enters high because it EXPLAINS a team's other
 * numbers — a crew that ran a mayday will look slow on every speed metric in
 * this report, and a debrief that does not know that is an unfair one. Neither
 * SOS alerts nor incidents touch any pillar; see computeMissionTeamFieldwork().
 *
 * $alreadyCited is the caller's $score['forgotten_orders']. Both callers print
 * generateMissionObserverNarrative() immediately above this paragraph, and
 * that function names forgotten_orders[0] by name — so without this the same
 * order gets called out twice, one sentence apart, which reads as two separate
 * incidents. Passing it in lets this paragraph spend the slot on something the
 * reader has not already been told.
 *
 * Deliberately compares teams ONLY on dimensions that
 * are fair regardless of geography — order-ACKNOWLEDGMENT speed (a
 * device/UI action: tapping "Ελήφθη" doesn't require traveling anywhere),
 * completion RATE (measures follow-through, not raw travel time), and
 * shortage-report resolution. It never compares raw dispatch arrival/travel
 * time between teams, since a team sent to a point 1 hour away isn't
 * performing worse than one sent 10 minutes away — that's geography, not
 * diligence. (Dispatch arrival times stay visible in the existing
 * tables/charts as neutral per-team facts, just never used for a
 * comparative claim here.) Takes $score['teams'] (already ranked, each with
 * its own $pillars sub-array carrying the same 'raw' shape as the
 * mission-wide pillars).
 *
 * Sample size: every team's 'score' is already evidence-adjusted (see
 * missionScoreEvidenceAdjust()), so the ranking, the gap and the contenders
 * clause are safe to quote. The per-dimension "best vs worst" sentences quote
 * raw rates, so they only admit teams with MISSION_SCORE_MIN_COMPARE_N
 * observations in that dimension — otherwise a team with one order and one
 * success is held up as the best completion rate over a team that fulfilled
 * eight of nine. When the weighting changed the order of the leaderboard the
 * narrative says so explicitly, so nobody mistakes it for a bug.
 */
function generateTeamComparisonNarrative(array $teams, array $alreadyCited = []): string {
    if (count($teams) < 2) {
        return '';
    }
    $label = fn($t) => teamLabel($t['codename'], $t['team_number']);
    $fmt = fn($n) => rtrim(rtrim(number_format((float) $n, 1, '.', ''), '0'), '.');
    // A team is called the best or the worst at ONE dimension only when it has
    // at least this many observations in that dimension. Naming the "best"
    // completion rate is exactly where 1/1 (100%) used to beat 8/9 (89%) — a
    // single success is not a record. Teams below the line are still scored
    // (weighted down, see missionScoreEvidenceAdjust()); they are just not
    // held up as the example in a sentence.
    $minN = MISSION_SCORE_MIN_COMPARE_N;
    $obsWord = fn($n) => (int) $n === 1 ? 'μία μόνο παρατήρηση' : ((int) $n . ' παρατηρήσεις');
    // Two rates differ for real only when they still differ after each is
    // weighed by the record behind it: 100% over 5 orders against 89% over 9 is
    // a difference in the sample, not in the teams, and a sentence that says
    // otherwise is the 1/1-beats-8/9 mistake in prose.
    $adjRate = fn($rate, $n) => missionScoreEvidenceAdjust((float) $rate, (int) $n)['adjusted'];
    $gapIsReal = fn($bestRate, $bestN, $worstRate, $worstN) => $adjRate($bestRate, $bestN) - $adjRate($worstRate, $worstN) >= 5.0;

    // Every candidate observation lands here as ['salience' => 0-100, 'text']
    // and only the strongest few survive — see this function's docblock for
    // why the order is earned rather than fixed.
    $findings = [];
    // FILLER_SALIENCE sits below MIN_REAL_SALIENCE so a “the teams were much
    // the same” sentence can never displace an observation that actually
    // distinguishes two teams, however small that distinction is. Without the
    // floor a marginal-but-real speed gap scored 5.6 and lost its slot to a
    // fixed-value filler scored 12.
    $FILLER_SALIENCE = 5.0;
    $MIN_REAL_SALIENCE = 10.0;
    $findings = [];
    $add = function (float $salience, string $text) use (&$findings, $MIN_REAL_SALIENCE) {
        if ($text !== '') $findings[] = ['salience' => max($MIN_REAL_SALIENCE, $salience), 'text' => $text];
    };
    $addFiller = function (string $text) use (&$findings, $FILLER_SALIENCE) {
        $findings[] = ['salience' => $FILLER_SALIENCE, 'text' => $text];
    };

    // ── opening: the spread of the leaderboard itself ────────────────────
    //    Overall scores computed over different pillar sets are not comparable
    //    (see computeMissionScore()'s ranking gate), so this sentence and the
    //    contenders clause below use ranked teams only. Every dimension-
    //    specific finding further down is unaffected: those compare two teams
    //    on one measure that both of them actually have.
    //    A team array without the key at all is treated as ranked: the flag is
    //    set by computeMissionScore(), and a future caller that assembles
    //    teams some other way should get the normal paragraph rather than
    //    silently collapse to the "cannot be ranked" one.
    $isRankedTeam = fn($t) => !array_key_exists('ranked', $t) || !empty($t['ranked']);
    $rankedTeams = array_values(array_filter($teams, $isRankedTeam));
    $unranked = array_values(array_filter($teams, fn($t) => !$isRankedTeam($t)));
    if (count($rankedTeams) < 2) {
        // Nothing may be said about relative standing. Report what each team
        // was measured on instead of inventing a comparison.
        if (empty($unranked)) return '';
        $bits = array_map(fn($t) => $label($t) . ' (' . number_format($t['score'], 1) . ')', $teams);
        return 'Δεν προκύπτει ασφαλής κατάταξη μεταξύ των ομάδων: η κάθε μία αξιολογήθηκε σε διαφορετική βάση δεδομένων και οι βαθμοί τους δεν είναι μεταξύ τους συγκρίσιμοι — ' . implode(', ', $bits) . '.';
    }
    $byScore = $rankedTeams;
    usort($byScore, fn($a, $b) => $b['score'] <=> $a['score']);
    $top = $byScore[0];
    $bottom = $byScore[count($byScore) - 1];
    $topLabel = $label($top);
    $bottomLabel = $label($bottom);
    $gap = round($top['score'] - $bottom['score'], 1);
    if ($gap < 0.05) {
        // A literal dead heat otherwise printed "διαφορά μόλις 0 μονάδων",
        // which is a strange way to say the teams tied — and it happens often
        // enough to matter (every team scoring 0, or every team scoring 100).
        $opening = 'Όλες οι ομάδες κατέληξαν σε πρακτικά ταυτόσημη βαθμολογία (' . number_format($top['score'], 1) . '/100), οπότε η κατάταξη από μόνη της δεν ξεχωρίζει καμία.';
    } elseif ($gap < 5) {
        $opening = "Η συνολική βαθμολογία των ομάδων ήταν ιδιαίτερα ομοιογενής, με διαφορά μόλις {$gap} μονάδων μεταξύ {$topLabel} και {$bottomLabel}.";
    } elseif ($gap < 20) {
        $opening = "Υπήρξε μέτρια απόκλιση {$gap} μονάδων μεταξύ της κορυφαίας ομάδας ({$topLabel}) και της {$bottomLabel}.";
    } else {
        $opening = "Η απόσταση βαθμολογίας μεταξύ της κορυφαίας ομάδας ({$topLabel}, " . number_format($top['score'], 1) . ") και της {$bottomLabel} (" . number_format($bottom['score'], 1) . ") έφτασε τις {$gap} μονάδες, υποδεικνύοντας σημαντική ανομοιογένεια στην απόδοση μεταξύ των ομάδων.";
    }

    // ── who else was in contention — stops a 5-team mission from being
    //    described entirely through its best and its worst team ───────────
    if (count($byScore) >= 3 && $gap >= 0.05) {
        $contenders = [];
        foreach (array_slice($byScore, 1, count($byScore) - 2) as $t) {
            if ($top['score'] - $t['score'] <= 5) $contenders[] = $label($t);
        }
        if (!empty($contenders)) {
            $add(45, 'Στα ίδια επίπεδα με την κορυφαία κινήθηκαν και ' . implode(', ', $contenders) . (count($contenders) === 1 ? ' (εντός 5 μονάδων).' : ' (εντός 5 μονάδων η κάθε μία).'));
        }
    }

    // ── the placing was weighted by how much each score rests on ─────────
    //    Said out loud whenever it actually changed an order: a team whose
    //    percentage looks better but rests on a sliver of data sits BELOW a
    //    team with a long record, and a reader who is not told why will
    //    reasonably suspect the ranking is broken.
    $dropped = null;
    foreach ($rankedTeams as $t) {
        if (!isset($t['rank'], $t['raw_rank'], $t['raw_score'], $t['evidence_n'])) continue;
        $slid = $t['rank'] - $t['raw_rank'];
        if ($slid > 0 && ($dropped === null || $slid > ($dropped['rank'] - $dropped['raw_rank']))) $dropped = $t;
    }
    if ($dropped !== null) {
        $over = null;
        foreach ($rankedTeams as $t) {
            if (!isset($t['rank'], $t['raw_score'], $t['evidence_n'])) continue;
            // A genuine overtake: ahead of it now, behind it on the raw score.
            if ($t['rank'] < $dropped['rank'] && $t['raw_score'] < $dropped['raw_score'] - 1.0
                && $t['evidence_n'] > $dropped['evidence_n']
                && ($over === null || $t['evidence_n'] > $over['evidence_n'])) {
                $over = $t;
            }
        }
        if ($over !== null) {
            // 100: it explains the leaderboard itself, so it leads the paragraph.
            $add(100, 'Η κατάταξη ζυγίζει και πόσα στοιχεία στηρίζουν τον βαθμό κάθε ομάδας. Αν μετρούσε μόνο το ποσοστό, η ομάδα ' . $label($dropped)
                . ' θα ήταν στην ' . $dropped['raw_rank'] . 'η θέση (ακατέργαστος βαθμός ' . number_format($dropped['raw_score'], 1) . '), όμως αυτός στηρίζεται σε '
                . $obsWord($dropped['evidence_n']) . ' και προσαρμόστηκε στο ' . number_format($dropped['score'], 1)
                . '. Η ομάδα ' . $label($over) . ', με ακατέργαστο ' . number_format($over['raw_score'], 1) . ' σε ' . $obsWord($over['evidence_n'])
                . ', διατήρησε ' . number_format($over['score'], 1) . ' και κατατάσσεται πάνω της: μια πολύ καλή επίδοση σε ελάχιστες εντολές δεν αποδεικνύει όσα μια σταθερά καλή επίδοση σε πολλές.');
        }
    }

    // ── orders left with no acknowledgment at all ────────────────────────
    $unanswered = array_values(array_filter($teams, fn($t) => ($t['unanswered_count'] ?? 0) > 0));
    if (!empty($unanswered)) {
        usort($unanswered, fn($a, $b) => $b['unanswered_count'] <=> $a['unanswered_count']);
        $w = $unanswered[0];
        $n = $w['unanswered_count'];
        $total = $w['order_count'];
        $sentence = 'Η ομάδα ' . $label($w) . ' άφησε ' . ($n === 1 ? 'μία' : $n) . " από τις {$total} εντολές της χωρίς καμία απάντηση"
            . ($n === 1 ? '' : ' (' . round($n / max(1, $total) * 100) . '% του συνόλου της)')
            . ' — κενό βαρύτερο από μια απλή καθυστέρηση, καθώς η διοίκηση δεν έλαβε ποτέ επιβεβαίωση παραλαβής.';
        if (!empty($w['unanswered_example'])) {
            $ex = $w['unanswered_example'];
            // An order can carry neither task_text nor a resolvable type label
            // (seen on real data). Naming it then reads as "η εντολή  προς X",
            // so the clause drops the identifier rather than the callout.
            $what = trim(!empty($ex['order_label']) ? '«' . $ex['order_label'] . '»' : (string) ($ex['label'] ?? ''));
            $sentence .= $what !== ''
                ? " Χαρακτηριστική περίπτωση η εντολή {$what} προς {$ex['user_name']}."
                : " Μεταξύ αυτών και εντολή προς {$ex['user_name']}.";
        }
        if (count($unanswered) > 1) {
            $sentence .= ' Αναπάντητες εντολές κατέγραψαν συνολικά ' . count($unanswered) . ' ομάδες.';
        }
        $add(min(100.0, 55 + $n * 12), $sentence);
    }

    // ── response speed (order acknowledgment) ───────────────────────────
    $withResponse = array_values(array_filter($teams, fn($t) => $t['pillars']['response']['available'] && $t['pillars']['response']['raw']['avg_minutes'] !== null && $t['order_count'] >= $minN));
    if (count($withResponse) >= 2) {
        usort($withResponse, fn($a, $b) => $a['pillars']['response']['raw']['avg_minutes'] <=> $b['pillars']['response']['raw']['avg_minutes']);
        $fastest = $withResponse[0];
        $slowest = $withResponse[count($withResponse) - 1];
        $fMin = (float) $fastest['pillars']['response']['raw']['avg_minutes'];
        $sMin = (float) $slowest['pillars']['response']['raw']['avg_minutes'];
        if ($label($fastest) === $label($slowest) || abs($fMin - $sMin) < 0.5) {
            $addFiller('Ως προς την ταχύτητα αποδοχής εντολών, οι ομάδες παρουσίασαν παρόμοια απόδοση.');
        } else {
            // Ratio, not absolute difference: 2 vs 8 minutes is a fourfold gap
            // in operational reflexes while 40 vs 46 is noise, yet the two
            // differ by the same handful of minutes.
            $ratio = $sMin / max(0.5, $fMin);
            $extra = $ratio >= 2 ? ' — διαφορά ' . $fmt($ratio) . ' φορές.' : '.';
            $add(min(100.0, ($ratio - 1) * 45), 'Ως προς την ταχύτητα αποδοχής εντολών, η ομάδα ' . $label($fastest) . ' ξεχώρισε με μέσο χρόνο ' . $fmt($fMin) . ' λεπτών (' . (int) $fastest['order_count'] . ' εντολές), έναντι ' . $fmt($sMin) . ' λεπτών (' . (int) $slowest['order_count'] . ' εντολές) της ' . $label($slowest) . $extra);
        }
    }

    // ── consistency: the thing an average structurally cannot show ───────
    $withConsistency = array_values(array_filter($teams, fn($t) => !empty($t['consistency']['available'])));
    if (count($withConsistency) >= 2) {
        usort($withConsistency, fn($a, $b) => $a['consistency']['spread'] <=> $b['consistency']['spread']);
        $steady = $withConsistency[0];
        $erratic = $withConsistency[count($withConsistency) - 1];
        if ($erratic['consistency']['spread'] >= 2.5 && $erratic['consistency']['spread'] > $steady['consistency']['spread'] * 1.5) {
            $add(min(100.0, ($erratic['consistency']['spread'] - 1) * 22),
                'Πέρα από τον μέσο όρο, η ομάδα ' . $label($steady) . ' κράτησε σταθερό ρυθμό (διάμεσος ' . $fmt($steady['consistency']['median']) . ' λεπτά, με το 90% των αποκρίσεών της εντός ' . $fmt($steady['consistency']['p90']) . ' λεπτών), ενώ η ομάδα ' . $label($erratic) . ' κινήθηκε ανομοιόμορφα (διάμεσος ' . $fmt($erratic['consistency']['median']) . ' λεπτά, αλλά αποκρίσεις που έφταναν τα ' . $fmt($erratic['consistency']['p90']) . ' λεπτά) — στοιχείο που ο μέσος όρος από μόνος του δεν αποκαλύπτει.');
        }
    }

    // ── did the pace hold, or did the team fade? ─────────────────────────
    $moved = array_values(array_filter($teams, fn($t) => !empty($t['trajectory']['available']) && $t['trajectory']['direction'] !== 'steady'));
    if (!empty($moved)) {
        usort($moved, fn($a, $b) => abs($b['trajectory']['change_pct']) <=> abs($a['trajectory']['change_pct']));
        $m = $moved[0];
        $tr = $m['trajectory'];
        $pct = abs($tr['change_pct']);
        // Past ~3x the eye stops reading a percentage as a quantity — “1829%
        // πιο αργά” is technically right and operationally meaningless, where
        // “19 φορές πιο αργά” lands immediately.
        $slower = $tr['direction'] === 'worse'
            ? ($tr['second_avg'] / max(0.1, (float) $tr['first_avg']))
            : ($tr['first_avg'] / max(0.1, (float) $tr['second_avg']));
        $magnitude = $pct >= 200 ? $fmt(round($slower, 1)) . ' φορές' : $pct . '%';
        $add(min(100.0, $pct * 0.8), $tr['direction'] === 'worse'
            ? 'Η ομάδα ' . $label($m) . ' έχασε ρυθμό κατά τη διάρκεια της αποστολής: από ' . $fmt($tr['first_avg']) . ' λεπτά μέσο χρόνο απόκρισης στο πρώτο μισό των εντολών της, πήγε στα ' . $fmt($tr['second_avg']) . " λεπτά στο δεύτερο ({$magnitude} πιο αργά) — ένδειξη κόπωσης ή χαλάρωσης της επικοινωνίας προς το τέλος."
            : 'Η ομάδα ' . $label($m) . ' βελτιώθηκε καθώς προχωρούσε η αποστολή, από ' . $fmt($tr['first_avg']) . ' σε ' . $fmt($tr['second_avg']) . " λεπτά μέσο χρόνο απόκρισης ({$magnitude} ταχύτερα στο δεύτερο μισό των εντολών της).");
    }

    // ── completion rate ─────────────────────────────────────────────────
    $withCompletion = array_values(array_filter($teams, fn($t) => $t['pillars']['completion']['available'] && ($t['pillars']['completion']['raw']['total'] ?? 0) >= $minN));
    if (count($withCompletion) >= 2) {
        $rates = array_map(function ($t) use ($label) {
            $raw = $t['pillars']['completion']['raw'];
            return ['label' => $label($t), 'rate' => $raw['total'] ? round($raw['fulfilled'] / $raw['total'] * 100) : 0, 'raw' => $raw];
        }, $withCompletion);
        usort($rates, fn($a, $b) => $b['rate'] <=> $a['rate']);
        $best = $rates[0];
        $worst = $rates[count($rates) - 1];
        if ($best['label'] === $worst['label'] || abs($best['rate'] - $worst['rate']) < 10) {
            $addFiller('Στο ποσοστό ολοκλήρωσης εντολών, οι ομάδες κινήθηκαν σε παρόμοια επίπεδα.');
        } elseif (!$gapIsReal($best['rate'], $best['raw']['total'], $worst['rate'], $worst['raw']['total'])) {
            $add(18, "Στο ποσοστό ολοκλήρωσης εντολών, η διαφορά ανάμεσα στη {$best['label']} ({$best['rate']}%, {$best['raw']['fulfilled']}/{$best['raw']['total']}) και στη {$worst['label']} ({$worst['rate']}%, {$worst['raw']['fulfilled']}/{$worst['raw']['total']}) δεν αποτελεί ασφαλές συμπέρασμα, γιατί οι δύο ομάδες δεν στηρίζονται σε συγκρίσιμο όγκο εντολών.");
        } else {
            $add(min(100.0, (float) ($best['rate'] - $worst['rate'])), "Στο ποσοστό ολοκλήρωσης εντολών, η {$best['label']} πέτυχε {$best['rate']}% ({$best['raw']['fulfilled']}/{$best['raw']['total']}), έναντι {$worst['rate']}% ({$worst['raw']['fulfilled']}/{$worst['raw']['total']}) της {$worst['label']}.");
        }
    }

    // ── shortage handling — only teams that actually reported >=1, so a team
    //    with zero reports is never compared against a team that genuinely
    //    resolved real reports ─────────────────────────────────────────────
    $withShortage = array_values(array_filter($teams, fn($t) => $t['pillars']['shortage']['raw']['total'] >= $minN));
    if (count($withShortage) >= 2) {
        $rates = array_map(function ($t) use ($label) {
            $raw = $t['pillars']['shortage']['raw'];
            return ['label' => $label($t), 'rate' => round($raw['resolved'] / $raw['total'] * 100), 'raw' => $raw];
        }, $withShortage);
        usort($rates, fn($a, $b) => $b['rate'] <=> $a['rate']);
        $best = $rates[0];
        $worst = $rates[count($rates) - 1];
        if ($best['label'] !== $worst['label'] && $best['rate'] !== $worst['rate']
            && $gapIsReal($best['rate'], $best['raw']['total'], $worst['rate'], $worst['raw']['total'])) {
            $add(min(100.0, (float) ($best['rate'] - $worst['rate'])), "Στη διαχείριση αναφορών έλλειψης, η {$best['label']} έλυσε {$best['raw']['resolved']}/{$best['raw']['total']} αναφορές, ενώ η {$worst['label']} μόλις {$worst['raw']['resolved']}/{$worst['raw']['total']}.");
        }
    }

    // ── a forgotten-but-eventually-answered order, named ─────────────────
    $lateTeams = array_values(array_filter($teams, fn($t) => ($t['forgotten_count'] ?? 0) > 0 && !empty($t['worst_order'])));
    // Drop any team whose worst order is the one the mission-wide paragraph
    // has already named (it names only forgotten_orders[0]); matching on
    // recipient + minutes is enough to identify a single order here.
    $cited = $alreadyCited[0] ?? null;
    if ($cited !== null) {
        $lateTeams = array_values(array_filter($lateTeams, fn($t) =>
            !($t['worst_order']['user_name'] === $cited['user_name']
              && abs($t['worst_order']['minutes'] - $cited['minutes']) < 0.5)));
    }
    if (!empty($lateTeams)) {
        usort($lateTeams, fn($a, $b) => $b['worst_order']['minutes'] <=> $a['worst_order']['minutes']);
        $lt = $lateTeams[0];
        $wo = $lt['worst_order'];
        $hours = round($wo['minutes'] / 60, 1);
        $what = trim(!empty($wo['order_label']) ? '«' . $wo['order_label'] . '»' : (string) ($wo['label'] ?? ''));
        $add(min(100.0, 40 + $hours * 4), $what !== ''
            ? 'Στην ομάδα ' . $label($lt) . " η εντολή {$what} προς {$wo['user_name']} χρειάστηκε περίπου {$hours} ώρες για να επιβεβαιωθεί, τη μεγαλύτερη καθυστέρηση της αποστολής."
            : 'Στην ομάδα ' . $label($lt) . " μία εντολή προς {$wo['user_name']} χρειάστηκε περίπου {$hours} ώρες για να επιβεβαιωθεί, τη μεγαλύτερη καθυστέρηση της αποστολής.");
    }

    // ── fieldwork: what the team physically did ─────────────────────────
    $fwOf = fn($t) => $t['fieldwork'] ?? null;

    // Walking into a restricted area outranks almost everything else here.
    $breached = array_values(array_filter($teams, fn($t) => ($fwOf($t)['breaches'] ?? 0) > 0));
    if (!empty($breached)) {
        usort($breached, fn($a, $b) => $b['fieldwork']['breaches'] <=> $a['fieldwork']['breaches']);
        $b = $breached[0];
        $n = $b['fieldwork']['breaches'];
        $area = trim((string) ($b['fieldwork']['breach_area'] ?? ''));
        $where = $area !== '' ? " («{$area}»)" : '';
        $add(min(100.0, 60 + $n * 12), 'Η ομάδα ' . $label($b) . ($n === 1 ? " κατέγραψε είσοδο σε απαγορευμένη ζώνη{$where}." : " κατέγραψε {$n} εισόδους σε απαγορευμένη ζώνη{$where}.")
            . ' Ανεξάρτητα από τη βαθμολογία, αυτό αφορά την ασφάλεια και αξίζει να συζητηθεί στο debrief.');
    }

    // Route stops: untouched is the real failure, a reported skip is not.
    $withRoute = array_values(array_filter($teams, fn($t) => ($fwOf($t)['waypoints_total'] ?? 0) >= $minN));
    if (count($withRoute) >= 2) {
        $rates = array_map(function ($t) use ($label) {
            $f = $t['fieldwork'];
            return ['label' => $label($t), 'rate' => round($f['waypoints_completed'] / $f['waypoints_total'] * 100), 'f' => $f];
        }, $withRoute);
        usort($rates, fn($a, $b) => $b['rate'] <=> $a['rate']);
        $best = $rates[0];
        $worst = $rates[count($rates) - 1];
        if ($best['label'] !== $worst['label'] && $best['rate'] - $worst['rate'] >= 15
            && $gapIsReal($best['rate'], $best['f']['waypoints_total'], $worst['rate'], $worst['f']['waypoints_total'])) {
            $add(min(100.0, (float) ($best['rate'] - $worst['rate'])),
                "Στα σημεία πορείας, η {$best['label']} έκλεισε {$best['f']['waypoints_completed']}/{$best['f']['waypoints_total']} ({$best['rate']}%), έναντι {$worst['f']['waypoints_completed']}/{$worst['f']['waypoints_total']} ({$worst['rate']}%) της {$worst['label']}.");
        }
    }

    $untouched = array_values(array_filter($teams, fn($t) => ($fwOf($t)['waypoints_untouched'] ?? 0) > 0));
    if (!empty($untouched)) {
        usort($untouched, fn($a, $b) => $b['fieldwork']['waypoints_untouched'] <=> $a['fieldwork']['waypoints_untouched']);
        $u = $untouched[0];
        $f = $u['fieldwork'];
        $n = $f['waypoints_untouched'];
        $add(min(100.0, 45 + $n * 10), 'Η ομάδα ' . $label($u) . ' άφησε ' . ($n === 1 ? 'ένα σημείο' : "{$n} σημεία") . " της πορείας της χωρίς καμία ενέργεια — ούτε ολοκλήρωση ούτε δήλωση παράλειψης, οπότε ο χάρτης έδειχνε εκκρεμότητα που στην πραγματικότητα δεν παρακολουθούσε κανείς.");
    }

    // A skip WITH a reason is good practice being surfaced, not a complaint.
    $skipped = array_values(array_filter($teams, fn($t) => ($fwOf($t)['waypoints_skipped_with_reason'] ?? 0) > 0 && !empty($fwOf($t)['skip_reason_example'])));
    if (!empty($skipped)) {
        usort($skipped, fn($a, $b) => $b['fieldwork']['waypoints_skipped_with_reason'] <=> $a['fieldwork']['waypoints_skipped_with_reason']);
        $sk = $skipped[0];
        $f = $sk['fieldwork'];
        $ex = $f['skip_reason_example'];
        $n = $f['waypoints_skipped_with_reason'];
        $add(min(100.0, 25 + $n * 8), 'Η ομάδα ' . $label($sk) . ' δήλωσε ρητά ' . ($n === 1 ? 'μία παράλειψη σημείου' : "{$n} παραλείψεις σημείων") . " με αιτιολόγηση (π.χ. «{$ex['waypoint']}»: {$ex['reason']}) — πρακτική που κρατά την εικόνα του χάρτη ειλικρινή και προτιμότερη από ένα σημείο που μένει σιωπηλά ανοιχτό.");
    }

    $outOfSeq = array_values(array_filter($teams, fn($t) => ($fwOf($t)['out_of_sequence'] ?? 0) > 0));
    if (!empty($outOfSeq)) {
        usort($outOfSeq, fn($a, $b) => $b['fieldwork']['out_of_sequence'] <=> $a['fieldwork']['out_of_sequence']);
        $o = $outOfSeq[0];
        $n = $o['fieldwork']['out_of_sequence'];
        $add(min(100.0, 20 + $n * 10), 'Η ομάδα ' . $label($o) . ' προσπέλασε ' . ($n === 1 ? 'ένα σημείο' : "{$n} σημεία") . ' εκτός της σειράς της πορείας. Δεν είναι από μόνο του σφάλμα — το σύστημα το επιτρέπει μετά από επιβεβαίωση — αλλά αξίζει να επιβεβαιωθεί ότι ήταν συνειδητή επιλογή και όχι σύγχυση για το πού βρισκόταν η ομάδα.');
    }

    // Assigned search sectors.
    $withSectors = array_values(array_filter($teams, fn($t) => ($fwOf($t)['sectors_assigned'] ?? 0) >= $minN));
    if (count($withSectors) >= 2) {
        $rates = array_map(function ($t) use ($label) {
            $f = $t['fieldwork'];
            return ['label' => $label($t), 'rate' => round($f['sectors_completed'] / $f['sectors_assigned'] * 100), 'f' => $f];
        }, $withSectors);
        usort($rates, fn($a, $b) => $b['rate'] <=> $a['rate']);
        $best = $rates[0];
        $worst = $rates[count($rates) - 1];
        if ($best['label'] !== $worst['label'] && $best['rate'] !== $worst['rate']
            && $gapIsReal($best['rate'], $best['f']['sectors_assigned'], $worst['rate'], $worst['f']['sectors_assigned'])) {
            $add(min(100.0, (float) ($best['rate'] - $worst['rate'])),
                "Στην κάλυψη ανατεθειμένων τομέων, η {$best['label']} ολοκλήρωσε {$best['f']['sectors_completed']}/{$best['f']['sectors_assigned']}, ενώ η {$worst['label']} {$worst['f']['sectors_completed']}/{$worst['f']['sectors_assigned']}. Η δυσκολία ενός τομέα δεν είναι σταθερή, οπότε το νούμερο διαβάζεται μαζί με το μέγεθος και το έδαφος που ανατέθηκε στην κάθε ομάδα.");
        }
    }
    $recheck = array_values(array_filter($teams, fn($t) => ($fwOf($t)['sectors_needs_recheck'] ?? 0) > 0));
    if (!empty($recheck)) {
        $names = array_map($label, $recheck);
        $totalRecheck = array_sum(array_map(fn($t) => $t['fieldwork']['sectors_needs_recheck'], $recheck));
        $add(min(100.0, 35 + $totalRecheck * 10), ($totalRecheck === 1 ? 'Ένας τομέας σημάνθηκε' : "{$totalRecheck} τομείς σημάνθηκαν") . ' για επανέλεγχο (' . implode(', ', $names) . '), εκκρεμότητα που πρέπει να μεταφερθεί στην επόμενη βάρδια αντί να κλείσει μαζί με την αποστολή.');
    }

    // ── context that EXPLAINS the numbers above rather than scoring them ──
    //    A team that ran a mayday or worked a casualty will look slow on every
    //    speed metric in this report, and saying so is the difference between
    //    a fair debrief and an unfair one. Never phrased as a fault, and
    //    deliberately absent from every pillar — see computeMissionTeamFieldwork().
    $disrupted = array_values(array_filter($teams, fn($t) => (($fwOf($t)['sos_alerts'] ?? 0) + ($fwOf($t)['incidents'] ?? 0)) > 0));
    if (!empty($disrupted)) {
        usort($disrupted, fn($a, $b) =>
            ($b['fieldwork']['sos_alerts'] * 2 + $b['fieldwork']['incidents'])
            <=> ($a['fieldwork']['sos_alerts'] * 2 + $a['fieldwork']['incidents']));
        $d = $disrupted[0];
        $f = $d['fieldwork'];
        $bits = [];
        if ($f['sos_alerts'] > 0) $bits[] = $f['sos_alerts'] === 1 ? 'σήμανε συναγερμό SOS' : "σήμανε {$f['sos_alerts']} συναγερμούς SOS";
        if ($f['incidents'] > 0) $bits[] = $f['incidents'] === 1 ? 'διαχειρίστηκε ένα περιστατικό τραυματισμού' : "διαχειρίστηκε {$f['incidents']} περιστατικά τραυματισμού";
        $add(min(100.0, 50 + $f['sos_alerts'] * 20 + $f['incidents'] * 10),
            'Η ομάδα ' . $label($d) . ' ' . implode(' και ', $bits) . ' κατά τη διάρκεια της αποστολής. Αυτό δεν επηρεάζει τη βαθμολογία της, αλλά εξηγεί σε μεγάλο βαθμό τυχόν καθυστερήσεις της στους υπόλοιπους δείκτες και πρέπει να ληφθεί υπόψη πριν συγκριθεί με τις άλλες ομάδες.');
    }

    $contributors = array_values(array_filter($teams, fn($t) => ($fwOf($t)['poi_photos'] ?? 0) > 0));
    if (!empty($contributors)) {
        usort($contributors, fn($a, $b) => $b['fieldwork']['poi_photos'] <=> $a['fieldwork']['poi_photos']);
        $c = $contributors[0];
        $n = $c['fieldwork']['poi_photos'];
        $add(22, 'Η ομάδα ' . $label($c) . ' κατέγραψε ' . ($n === 1 ? 'ένα ευρήμα' : "{$n} ευρήματα") . ' με φωτογραφική τεκμηρίωση στο πεδίο. Ο αριθμός ευρημάτων δεν βαθμολογείται — εξαρτάται από το τι υπήρχε στον τομέα της κάθε ομάδας, όχι από το πόσο καλά έψαξε.');
    }

    // ── workload distribution: a command-side finding, stated as such ────
    $counts = array_map(fn($t) => $t['order_count'], $teams);
    $maxOrders = max($counts);
    $minOrders = min($counts);
    if ($minOrders > 0 && $maxOrders / $minOrders >= 2.5) {
        $busiest = $teams[array_search($maxOrders, $counts, true)];
        $quietest = $teams[array_search($minOrders, $counts, true)];
        $add(min(100.0, ($maxOrders / $minOrders - 1) * 20), 'Ο φόρτος μοιράστηκε άνισα: η ομάδα ' . $label($busiest) . " δέχτηκε {$maxOrders} εντολές, ενώ η ομάδα " . $label($quietest) . " μόλις {$minOrders}. Αυτό αφορά τον σχεδιασμό της διοίκησης περισσότερο από την απόδοση των ομάδων, και καθιστά τη μεταξύ τους σύγκριση λιγότερο ασφαλή.");
    }

    usort($findings, fn($a, $b) => $b['salience'] <=> $a['salience']);
    // Six was the cap when the pool held at most eight candidates. Fieldwork
    // roughly doubled it, and a mission that used routes, sectors and radio
    // orders genuinely has more to report than one that used orders alone —
    // so the cap follows the pool instead of silently discarding half of it.
    // Still bounded: this is one paragraph in a printed report, not a log.
    $cap = count($findings) > 9 ? 9 : 6;
    $sentences = array_merge([$opening], array_column(array_slice($findings, 0, $cap), 'text'));

    if (!empty($unranked)) {
        $bits = array_map(function ($t) use ($label) {
            $had = [];
            $f = $t['fieldwork'] ?? null;
            if (($f['waypoints_total'] ?? 0) > 0) $had[] = $f['waypoints_total'] . ' σημεία πορείας';
            if (($f['sectors_assigned'] ?? 0) > 0) $had[] = $f['sectors_assigned'] . ' τομείς';
            if ($t['order_count'] > 0) $had[] = $t['order_count'] . ' εντολές';
            if (($t['shortage_count'] ?? 0) > 0) $had[] = $t['shortage_count'] . ' αναφορές έλλειψης';
            return $label($t) . (empty($had) ? '' : ' (' . implode(', ', $had) . ', βαθμός ' . number_format($t['score'], 1) . ')');
        }, $unranked);
        $one = count($unranked) === 1;
        $sentences[] = ($one ? 'Η ομάδα ' : 'Οι ομάδες ') . implode(', ', $bits)
            . ($one ? ' δεν κατατάσσεται: μετρήθηκε σε έναν μόνο τομέα, οπότε ο βαθμός της δεν είναι συγκρίσιμος με των υπολοίπων.'
                        : ' δεν κατατάσσονται: μετρήθηκαν σε έναν μόνο τομέα, οπότε οι βαθμοί τους δεν είναι συγκρίσιμοι με των υπολοίπων.');
    }

    // ── closing caveats, deliberately never ranked: they qualify
    //    everything above rather than competing with it ──────────────────
    // A team judged on fieldwork instead of radio traffic is not a thin
    // sample — it was measured on a different axis, and saying "evaluated on
    // very few orders" about a team that walked a full route is simply wrong.
    //    "Thin" is now the evidence level the score itself was weighted by, not
    //    a separate order-count rule, so this caveat and the number it
    //    qualifies can never disagree. A team array built without the field
    //    falls back to the old rule.
    $thin = array_values(array_filter($teams, fn($t) => isset($t['evidence_level'])
        ? $t['evidence_level'] === 'low'
        : ($t['order_count'] < 3
            && ($t['shortage_count'] ?? 0) === 0
            && empty($t['pillars']['discipline']['available']))));
    if (!empty($thin)) {
        $names = array_map($label, $thin);
        $one = count($thin) === 1;
        $sentences[] = ($one ? 'Η ομάδα ' . $names[0] . ' αξιολογήθηκε' : implode(', ', $names) . ' αξιολογήθηκαν')
            . ' σε ελάχιστα στοιχεία, οπότε ο βαθμός ' . ($one ? 'της' : 'τους') . ' έχει προσαρμοστεί έντονα προς το μέσο επίπεδο και η θέση ' . ($one ? 'της' : 'τους')
            . ' στην κατάταξη είναι ενδεικτική και όχι ασφαλής σύγκριση.';
    }

    return implode(' ', $sentences);
}
/**
 * War Room: cross-mission pillar aggregates for reports.php's "Action Room"
 * trends tab, one row per mission_type_id (including 0/"no type", and every
 * type with zero missions in range, so callers never have to guess which
 * types exist). Same five pillars/weights/tiering as computeMissionScore(),
 * but computed with pooled SQL across every mission in [$startDate,$endDate]
 * instead of one mission at a time — calling computeMissionScore() in a loop
 * over a date range would be N+1 and, worse, would be *wrong* for the
 * response pillar: its exponential-decay formula is nonlinear
 * (decay(pooled avg) != avg(per-mission decayed scores)), so it specifically
 * needs the raw per-order minute list, not a re-averaged score. The other
 * four pillars ARE safe to pool directly: completion/shortage are simple
 * ratios over pooled counts, staffing is pooled capacity vs pooled distinct
 * (mission,volunteer) pairs, and debrief is safe to pool because its formula
 * (0.6*rating + 0.4*objectives) is linear, so AVG(pooled) == AVG(per-mission
 * scores) exactly.
 *
 * Response-pillar scope: mission_orders only, not the synthetic dispatch-
 * point-derived rows computeMissionResponseReport() also merges in for a
 * single mission — replicating that exact PHP-side merge in pooled SQL risks
 * silently disagreeing with it at the edges. Fast-follow if ever needed, not v1.
 *
 * $departmentId=null means "every department" (reports.php's own
 * $departmentId is '' for "all" — callers pass null, not '').
 */
function computeWarRoomTypeAggregates(string $startDate, string $endDate, ?int $departmentId = null, ?int $branchId = null): array {
    // m.is_training = 0: a drill is not an operational number; this scorecard
    // feeds reports.php's Action Room tab and the warroom CSV.
    $where = "m.deleted_at IS NULL AND m.is_training = 0 AND m.start_datetime >= ? AND m.start_datetime < ? + INTERVAL 1 DAY";
    $params = [$startDate, $endDate];
    if ($departmentId) {
        $where .= " AND m.department_id = ?";
        $params[] = $departmentId;
    }
    if ($branchId) {
        $where .= " AND m.branch_id = ?";
        $params[] = $branchId;
    }

    $forgottenThresholdMinutes = MISSION_SCORE_FORGOTTEN_MINUTES;
    $forgottenPenalty = 15;
    $responseHalfLifeMinutes = 24;

    // Seed every mission type (including inactive ones — a deactivated type
    // can still have historical missions inside the selected range) plus a
    // synthetic id-0 bucket for missions with no type set at all.
    $types = dbFetchAll("SELECT id, name, color, icon FROM mission_types ORDER BY sort_order, id");
    $result = [0 => ['id' => 0, 'name' => 'Χωρίς τύπο', 'color' => 'secondary', 'icon' => 'bi-question-circle', 'mission_count' => 0, 'pillars' => [], 'overall' => null, 'tier' => null]];
    foreach ($types as $t) {
        $result[(int) $t['id']] = ['id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'], 'icon' => $t['icon'], 'mission_count' => 0, 'pillars' => [], 'overall' => null, 'tier' => null];
    }
    $emptyPillar = fn(string $label, int $weight) => ['label' => $label, 'weight' => $weight, 'available' => false, 'score' => null, 'raw' => []];
    foreach ($result as &$r) {
        $r['pillars'] = [
            'response'   => $emptyPillar('Ταχύτητα Απόκρισης', 25),
            'completion' => $emptyPillar('Ολοκλήρωση Εντολών', 20),
            'shortage'   => $emptyPillar('Διαχείριση Ελλείψεων', 20),
            'staffing'   => $emptyPillar('Στελέχωση / Κάλυψη', 15),
            'debrief'    => $emptyPillar('Απολογισμός Debrief', 20),
        ];
    }
    unset($r);

    // ── mission counts ──────────────────────────────────────────────────
    $counts = dbFetchAll("SELECT COALESCE(m.mission_type_id,0) AS tid, COUNT(*) AS cnt FROM missions m WHERE $where GROUP BY tid", $params);
    foreach ($counts as $row) {
        $tid = (int) $row['tid'];
        if (isset($result[$tid])) $result[$tid]['mission_count'] = (int) $row['cnt'];
    }

    // ── staffing: pooled capacity vs pooled distinct (mission,volunteer)
    //    pairs — a flat COUNT(DISTINCT volunteer_id) would collapse one
    //    volunteer who worked 3 missions down to 1, deflating the fill rate.
    //    (mission_id,volunteer_id) pairs are inherently disjoint across
    //    missions, so the multi-column DISTINCT is exactly the pooled sum of
    //    each mission's own distinct-approved-volunteer count. ─────────────
    $capacityRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, COALESCE(SUM(s.max_volunteers),0) AS capacity
         FROM shifts s JOIN missions m ON m.id = s.mission_id WHERE $where GROUP BY tid",
        $params
    );
    $capacityByType = [];
    foreach ($capacityRows as $row) $capacityByType[(int) $row['tid']] = (int) $row['capacity'];

    $approvedRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, COUNT(DISTINCT m.id, pr.volunteer_id) AS approved
         FROM participation_requests pr JOIN shifts s ON s.id = pr.shift_id JOIN missions m ON m.id = s.mission_id
         WHERE pr.status = ? AND $where GROUP BY tid",
        array_merge([PARTICIPATION_APPROVED], $params)
    );
    $approvedByType = [];
    foreach ($approvedRows as $row) $approvedByType[(int) $row['tid']] = (int) $row['approved'];

    foreach ($result as $tid => &$r) {
        $capacity = $capacityByType[$tid] ?? 0;
        if ($capacity > 0) {
            $approved = $approvedByType[$tid] ?? 0;
            $r['pillars']['staffing'] = ['label' => 'Στελέχωση / Κάλυψη', 'weight' => 15, 'available' => true, 'score' => max(0, min(100, $approved / $capacity * 100)), 'raw' => ['approved' => $approved, 'capacity' => $capacity]];
        }
    }
    unset($r);

    // ── completion: pooled fulfilled/total over mission_order_recipients,
    //    acknowledge-only types left out exactly as computeMissionScore() does ──
    $completionRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, COUNT(*) AS total,
                SUM(CASE WHEN r.fulfilled_at IS NOT NULL THEN 1 ELSE 0 END) AS fulfilled
         FROM mission_order_recipients r JOIN mission_orders o ON o.id = r.order_id JOIN missions m ON m.id = o.mission_id
         WHERE $where AND o.order_type NOT IN (" . missionAckOnlyTypesSql() . ") GROUP BY tid",
        $params
    );
    foreach ($completionRows as $row) {
        $tid = (int) $row['tid'];
        if (!isset($result[$tid])) continue;
        $total = (int) $row['total'];
        $fulfilled = (int) $row['fulfilled'];
        if ($total > 0) {
            $result[$tid]['pillars']['completion'] = ['label' => 'Ολοκλήρωση Εντολών', 'weight' => 20, 'available' => true, 'score' => $fulfilled / $total * 100, 'raw' => ['fulfilled' => $fulfilled, 'total' => $total]];
        }
    }

    // ── shortage: pooled resolved/total/unresolved-critical — same formula
    //    as computeMissionScore() (0 reports = neutral 100, not penalized) ──
    $shortageRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, COUNT(*) AS total,
                SUM(CASE WHEN r.resolved_at IS NOT NULL THEN 1 ELSE 0 END) AS resolved,
                SUM(CASE WHEN r.resolved_at IS NULL AND r.severity = 'critical' THEN 1 ELSE 0 END) AS unresolved_critical
         FROM mission_shortage_reports r JOIN missions m ON m.id = r.mission_id
         WHERE $where GROUP BY tid",
        $params
    );
    foreach ($shortageRows as $row) {
        $tid = (int) $row['tid'];
        if (!isset($result[$tid])) continue;
        $total = (int) $row['total'];
        $resolved = (int) $row['resolved'];
        $unresolvedCritical = (int) $row['unresolved_critical'];
        $score = $total > 0 ? max(0, min(100, ($resolved / $total * 100) - $unresolvedCritical * 15)) : 100.0;
        $result[$tid]['pillars']['shortage'] = ['label' => 'Διαχείριση Ελλείψεων', 'weight' => 20, 'available' => true, 'score' => $score, 'raw' => ['resolved' => $resolved, 'total' => $total, 'unresolved_critical' => $unresolvedCritical]];
    }

    // ── debrief: pooled avg rating + objectives_met distribution — safe to
    //    pool since the per-mission formula is linear (see docblock) ───────
    $debriefRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, COUNT(*) AS n, AVG(md.rating) AS avg_rating,
                SUM(CASE WHEN md.objectives_met = 'YES' THEN 1 ELSE 0 END) AS yes_cnt,
                SUM(CASE WHEN md.objectives_met = 'PARTIAL' THEN 1 ELSE 0 END) AS partial_cnt,
                SUM(CASE WHEN md.objectives_met = 'NO' THEN 1 ELSE 0 END) AS no_cnt
         FROM mission_debriefs md JOIN missions m ON m.id = md.mission_id
         WHERE $where GROUP BY tid",
        $params
    );
    foreach ($debriefRows as $row) {
        $tid = (int) $row['tid'];
        if (!isset($result[$tid])) continue;
        $n = (int) $row['n'];
        if ($n === 0) continue;
        $ratingScore = ((float) $row['avg_rating']) / 5 * 100;
        $objScore = (((int) $row['yes_cnt']) * 100 + ((int) $row['partial_cnt']) * 55 + ((int) $row['no_cnt']) * 15) / $n;
        $result[$tid]['pillars']['debrief'] = ['label' => 'Απολογισμός Debrief', 'weight' => 20, 'available' => true, 'score' => $ratingScore * 0.6 + $objScore * 0.4, 'raw' => ['avg_rating' => round((float) $row['avg_rating'], 2), 'n' => $n, 'yes' => (int) $row['yes_cnt'], 'partial' => (int) $row['partial_cnt'], 'no' => (int) $row['no_cnt']]];
    }

    // ── response: raw per-order minute deltas, bucketed by type in PHP so
    //    the nonlinear decay formula runs on the real distribution rather
    //    than a pre-averaged number (see docblock above) ────────────────────
    $responseRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, TIMESTAMPDIFF(MINUTE, o.created_at, r.acknowledged_at) AS mins
         FROM mission_order_recipients r JOIN mission_orders o ON o.id = r.order_id JOIN missions m ON m.id = o.mission_id
         WHERE r.acknowledged_at IS NOT NULL AND $where",
        $params
    );
    $minutesByType = [];
    foreach ($responseRows as $row) {
        $minutesByType[(int) $row['tid']][] = (float) $row['mins'];
    }
    // Never-acknowledged recipients are filtered out by the query above (it
    // needs acknowledged_at to compute a delta at all), so they are counted
    // separately and padded back in as nulls — missionScoreForgottenAwareSpeed()
    // reads a null as "never answered" and charges for it. Without this the
    // trends tab would keep scoring a type that never acknowledged anything as
    // if those orders had not been sent, and would then disagree with the
    // single-mission score on the very same missions.
    $recipientRows = dbFetchAll(
        "SELECT COALESCE(m.mission_type_id,0) AS tid, COUNT(*) AS total,
                SUM(CASE WHEN r.acknowledged_at IS NULL THEN 1 ELSE 0 END) AS unanswered
         FROM mission_order_recipients r JOIN mission_orders o ON o.id = r.order_id JOIN missions m ON m.id = o.mission_id
         WHERE $where GROUP BY tid",
        $params
    );
    foreach ($recipientRows as $row) {
        $tid = (int) $row['tid'];
        $unanswered = (int) $row['unanswered'];
        if (!isset($result[$tid]) || $unanswered === 0) continue;
        for ($i = 0; $i < $unanswered; $i++) $minutesByType[$tid][] = null;
    }
    foreach ($minutesByType as $tid => $minutesList) {
        if (!isset($result[$tid])) continue;
        $speed = missionScoreForgottenAwareSpeed($minutesList, $responseHalfLifeMinutes, $forgottenThresholdMinutes, $forgottenPenalty, true);
        if ($speed['available']) {
            $result[$tid]['pillars']['response'] = ['label' => 'Ταχύτητα Απόκρισης', 'weight' => 25, 'available' => true, 'score' => $speed['score'], 'raw' => ['avg_minutes' => $speed['avg_minutes'], 'forgotten_count' => $speed['forgotten_count'], 'unanswered_count' => $speed['unanswered_count']]];
        }
    }

    // ── combine into overall/tier, same weights + "shortage alone can't
    //    vacuously score a type" gate as computeMissionScore() ─────────────
    foreach ($result as &$r) {
        $weightSum = 0;
        $weighted = 0.0;
        $hasSubstantive = false;
        foreach ($r['pillars'] as $key => $p) {
            if ($p['available']) {
                $weightSum += $p['weight'];
                $weighted += $p['weight'] * $p['score'];
                if ($key !== 'shortage') $hasSubstantive = true;
            }
        }
        $r['overall'] = ($hasSubstantive && $weightSum > 0) ? round($weighted / $weightSum, 2) : null;
        $r['tier'] = $r['overall'] !== null ? missionScoreTierMeta($r['overall']) : null;
    }
    unset($r);

    return $result;
}

/**
 * War Room: sibling of missionScorePillarPhrase() for
 * generateWarRoomComparisonNarrative() — same key/$positive contract and
 * "always return '' when unavailable" rule, but period-appropriate wording.
 * Not a reuse of missionScorePillarPhrase() itself: its shortage/debrief
 * case bodies are single-mission-specific ("κατά τη διάρκεια της αποστολής",
 * "ο υπεύθυνος αποστολής... την άσκηση"), wording that doesn't read
 * correctly when pooling many missions/commanders across a mission type.
 */
function warRoomTypePillarPhrase(string $key, array $pillar, bool $positive): string {
    $raw = $pillar['raw'] ?? [];
    switch ($key) {
        case 'response':
            $m = $raw['avg_minutes'] ?? null;
            if ($m === null) return '';
            return $positive
                ? "Ο μέσος χρόνος απόκρισης στις εντολές ήταν {$m} λεπτά, χρόνος που υποδηλώνει καλή ετοιμότητα των ομάδων."
                : "Ο μέσος χρόνος απόκρισης στις εντολές έφτασε τα {$m} λεπτά, χρόνος αυξημένος για επιχειρησιακό περιβάλλον.";
        case 'completion':
            $f = $raw['fulfilled'] ?? 0;
            $t = $raw['total'] ?? 0;
            if ($t === 0) return '';
            $rate = round($f / $t * 100);
            return $positive
                ? "Ολοκληρώθηκαν {$f} από τις {$t} εντολές ({$rate}%) στις αποστολές αυτού του τύπου."
                : "Ολοκληρώθηκαν {$f} από τις {$t} εντολές ({$rate}%) στις αποστολές αυτού του τύπου, ποσοστό που αφήνει περιθώριο βελτίωσης.";
        case 'shortage':
            $r = $raw['resolved'] ?? 0;
            $t = $raw['total'] ?? 0;
            if ($t === 0) return '';
            $rate = round($r / $t * 100);
            $uc = $raw['unresolved_critical'] ?? 0;
            $extra = $uc > 0 ? (' ' . ($uc === 1 ? 'Μία κρίσιμη αναφορά παρέμεινε ανεπίλυτη.' : "{$uc} κρίσιμες αναφορές παρέμειναν ανεπίλυτες.")) : '';
            return $positive
                ? "Λύθηκαν {$r} από τις {$t} αναφορές έλλειψης ({$rate}%)."
                : "Λύθηκαν {$r} από τις {$t} αναφορές έλλειψης ({$rate}%).{$extra}";
        case 'staffing':
            $a = $raw['approved'] ?? 0;
            $c = $raw['capacity'] ?? 0;
            if ($c === 0) return '';
            $rate = round($a / $c * 100);
            return $positive
                ? "Η κάλυψη βαρδιών ήταν επαρκής, με {$rate}% των διαθέσιμων θέσεων εθελοντών καλυμμένες."
                : "Η κάλυψη βαρδιών ήταν ανεπαρκής, με μόλις {$rate}% των διαθέσιμων θέσεων εθελοντών καλυμμένες.";
        case 'debrief':
            $n = $raw['n'] ?? 0;
            $avgRating = $raw['avg_rating'] ?? null;
            if ($n === 0 || $avgRating === null) return '';
            $yesPct = round((($raw['yes'] ?? 0) / $n) * 100);
            return $positive
                ? "Ο μέσος όρος βαθμολογίας debrief ήταν {$avgRating}/5, με τους στόχους να θεωρούνται πλήρως επιτευχθέντες στο {$yesPct}% των αποστολών."
                : "Ο μέσος όρος βαθμολογίας debrief ήταν {$avgRating}/5, με τους στόχους να θεωρούνται πλήρως επιτευχθέντες μόλις στο {$yesPct}% των αποστολών.";
    }
    return '';
}

/**
 * War Room: cross-mission trends narrative for reports.php's "Action Room"
 * tab — compares $current against $previous (each the direct return value
 * of computeWarRoomTypeAggregates(), one call per period). All comparison/
 * delta logic lives here, not in the aggregation function, mirroring how
 * computeMissionScore() itself has no notion of "compare to something else"
 * (that's this narrative's job, same separation as the single-mission side).
 *
 * Deliberately never names a specific mission or volunteer (unlike
 * generateMissionObserverNarrative()/generateCommandNarrative(), which both
 * do named-incident callouts) — comparisons stay at mission-type level only,
 * per explicit requirement. Tone is advisory throughout: concerns are always
 * phrased as suggestions via missionScoreRecommendations(), never verdicts.
 */
function generateWarRoomComparisonNarrative(array $current, array $previous, string $startDate, string $endDate, string $prevStartDate, string $prevEndDate): string {
    $totalCurrent = array_sum(array_column($current, 'mission_count'));
    if ($totalCurrent === 0) {
        return 'Δεν καταγράφηκαν αποστολές με δεδομένα Επιχειρησιακού (Action Room) στην επιλεγμένη περίοδο, συνεπώς δεν υπάρχουν επαρκή στοιχεία για σύγκριση.';
    }

    $startFmt = formatDate($startDate);
    $endFmt = formatDate($endDate);
    $prevStartFmt = formatDate($prevStartDate);
    $prevEndFmt = formatDate($prevEndDate);
    $totalPrevious = array_sum(array_column($previous, 'mission_count'));
    $typesUsed = count(array_filter($current, fn($t) => $t['mission_count'] > 0));

    $sentences = [];
    $sentences[] = "Κατά την περίοδο {$startFmt} έως {$endFmt} καταγράφηκαν {$totalCurrent} αποστολές σε {$typesUsed} "
        . ($typesUsed === 1 ? 'τύπο αποστολών' : 'τύπους αποστολών')
        . ", έναντι {$totalPrevious} αποστολών κατά την αμέσως προηγούμενη περίοδο ({$prevStartFmt}–{$prevEndFmt}).";

    // ── standout / concern this period — only among types with enough
    //    missions to mean something (>=2, same "don't crown a winner off one
    //    mission" instinct as generateTeamComparisonNarrative()'s own gate) ─
    $scored = array_values(array_filter($current, fn($t) => $t['overall'] !== null && $t['mission_count'] >= 2));
    if (count($scored) >= 2) {
        usort($scored, fn($a, $b) => $b['overall'] <=> $a['overall']);
        $top = $scored[0];
        $bottom = $scored[count($scored) - 1];
        $gap = round($top['overall'] - $bottom['overall'], 1);
        // Same gap-bucketing vocabulary as generateTeamComparisonNarrative()
        // (<5 = similar, applied here to types instead of teams) — a small
        // gap states homogeneity instead of forcing a false winner/loser.
        if ($gap < 5) {
            $sentences[] = 'Η επίδοση ήταν αρκετά ομοιογενής μεταξύ των διαφορετικών τύπων αποστολών αυτή την περίοδο.';
        } else {
            $topFmt = number_format($top['overall'], 1);
            $bottomFmt = number_format($bottom['overall'], 1);
            $sentences[] = "Ο τύπος «{$top['name']}» ξεχώρισε με βαθμολογία {$topFmt}/100, έναντι {$bottomFmt}/100 του τύπου «{$bottom['name']}».";

            $topAvailable = array_filter($top['pillars'], fn($p) => $p['available']);
            if (!empty($topAvailable)) {
                uasort($topAvailable, fn($a, $b) => $a['score'] <=> $b['score']);
                $strongestKey = array_key_last($topAvailable);
                $phrase = warRoomTypePillarPhrase($strongestKey, $topAvailable[$strongestKey], true);
                if ($phrase !== '') $sentences[] = $phrase;
            }

            $bottomAvailable = array_filter($bottom['pillars'], fn($p) => $p['available']);
            if (!empty($bottomAvailable)) {
                uasort($bottomAvailable, fn($a, $b) => $a['score'] <=> $b['score']);
                $weakestKey = array_key_first($bottomAvailable);
                $phrase = warRoomTypePillarPhrase($weakestKey, $bottomAvailable[$weakestKey], false);
                if ($phrase !== '') $sentences[] = $phrase;
                $recommendations = missionScoreRecommendations();
                if (isset($recommendations[$weakestKey])) $sentences[] = $recommendations[$weakestKey];
            }
        }
    }

    // ── most-improved/declined vs. the previous period — only among types
    //    with >=2 missions in BOTH periods, only if the delta clears the same
    //    5-point dead zone used just above ──────────────────────────────────
    $deltas = [];
    foreach ($current as $tid => $c) {
        if ($c['overall'] === null || $c['mission_count'] < 2) continue;
        $p = $previous[$tid] ?? null;
        if (!$p || $p['overall'] === null || $p['mission_count'] < 2) continue;
        $deltas[] = ['name' => $c['name'], 'delta' => $c['overall'] - $p['overall'], 'current' => $c['overall'], 'previous' => $p['overall']];
    }
    if (!empty($deltas)) {
        usort($deltas, fn($a, $b) => abs($b['delta']) <=> abs($a['delta']));
        $biggest = $deltas[0];
        if (abs($biggest['delta']) >= 5) {
            $deltaFmt = number_format(abs($biggest['delta']), 1);
            $curFmt = number_format($biggest['current'], 1);
            $prevFmt = number_format($biggest['previous'], 1);
            $sentences[] = $biggest['delta'] > 0
                ? "Ο τύπος «{$biggest['name']}» παρουσίασε τη μεγαλύτερη βελτίωση σε σχέση με την προηγούμενη περίοδο, από {$prevFmt} σε {$curFmt} (+{$deltaFmt} μονάδες)."
                : "Ο τύπος «{$biggest['name']}» παρουσίασε την πιο αισθητή πτώση σε σχέση με την προηγούμενη περίοδο, από {$prevFmt} σε {$curFmt} (-{$deltaFmt} μονάδες).";
        } else {
            $sentences[] = 'Η επίδοση παρέμεινε σε γενικές γραμμές σταθερή σε σχέση με την προηγούμενη περίοδο.';
        }
    }

    // ── closing disclaimer for any type with zero missions this period ────
    $zeroTypes = array_values(array_filter($current, fn($t) => $t['mission_count'] === 0));
    if (!empty($zeroTypes)) {
        $names = array_map(fn($t) => $t['name'], $zeroTypes);
        $sentences[] = 'Δεν καταγράφηκαν αποστολές αυτή την περίοδο για: ' . implode(', ', $names) . '.';
    }

    return implode(' ', $sentences);
}

/**
 * The three per-viewer visibility predicates the Activity feed is built on,
 * as SQL fragments shared by both of its consumers: mission-history.php (the
 * live feed) and loadMissionActivityEventsForReport() below (the archival
 * one, on the path where it is asked to scope). They live here, rather than
 * inline in mission-history.php where they were first written, for a single
 * reason: the two surfaces must never disagree about who may see an event,
 * and one copy of each rule is the only way to guarantee that. They were two
 * copies once — the export shipped with none of them at all, and a volunteer
 * could download ~80 events they could not see on screen.
 *
 * Each fragment takes its binds positionally, in the order named on the
 * function. The leading `? = 1` in all three is the command-staff escape
 * hatch: bind 1 to see everything, 0 to be scoped like a field volunteer.
 *
 * mission-history.php's own docblock explains WHY there are three different
 * rules here rather than one — that reasoning is not repeated.
 */

// Predicate 1 — dispatch family (sent/received/arrived). $alias is the
// mission_dispatch_points alias. Binds: [$isAdminParam, $viewerId].
function missionActivityDispatchScopeSql(string $alias = 'd'): string {
    return "($alias.team_id IS NULL OR ? = 1 OR $alias.team_id IN (SELECT team_id FROM mission_team_members WHERE user_id = ?))";
}

// Predicate 2 — sources where team_id is the ACTOR's own membership (orders,
// field status, SOS, pings, shortage reports). Note the deliberate absence of
// any "IS NULL" branch, unlike predicate 1: NULL here means "this person has
// no team", which stays private to them plus command staff.
// Binds: [$isAdminParam, $viewerId, $viewerTeamId].
function missionActivityActorScopeSql(string $actorColumn, string $teamColumn): string {
    return "(? = 1 OR $actorColumn = ? OR $teamColumn = ?)";
}

// Predicate 3 — Route Order waypoints: membership of THIS specific route,
// not of the route's nominal team. $alias is the mission_routes alias.
// Binds: [$isAdminParam, $viewerId].
function missionActivityRouteScopeSql(string $alias = 'r'): string {
    return "(? = 1 OR EXISTS (SELECT 1 FROM mission_route_members rm WHERE rm.route_id = $alias.id AND rm.user_id = ?))";
}

/**
 * War Room: activity-feed events for the archival print/stats surfaces —
 * same sources as mission-history.php's live Activity feed, but uncapped (no
 * LIMIT 150 on pings, no 200-event slice) and Greek-only. Returns events
 * sorted newest-first with a Unix `ts` — callers format their own display
 * string.
 *
 * TWO independent gates, because this helper's callers are NOT equally
 * privileged and a single "is staff" flag was not enough to express that:
 *
 * $includeStaffOnly gates ONE source: hand-typed notes the author marked
 * staff-only (mission_activity_notes.staff_only), a flat per-row filter.
 *
 * $scopeToViewerId gates every source where an event belongs to a particular
 * team or person. Null (the default) means no per-viewer scoping at all —
 * the full archive, for a caller that has already established the viewer is
 * command staff. A user id means "show only what this volunteer can see in
 * the live feed", applying the three shared predicates above with their
 * escape hatch bound to 0 (a scoping caller is by construction not staff).
 * Both default to the safe value, so a future caller that forgets either
 * argument leaks nothing.
 *
 * mission-report-print.php, mission-stats.php and mission-track.php are all
 * genuinely command-staff-only and pass (true, null). Only
 * exports/export-mission-activity.php admits an approved participant as
 * well, and it is the one caller that passes a viewer id.
 */
function loadMissionActivityEventsForReport(int $missionId, bool $includeStaffOnly = false, ?int $scopeToViewerId = null): array {
    $events = [];

    // Each pair below is either an empty string + no binds (the unscoped
    // archive) or " AND <predicate>" + its binds, appended to that source's
    // own WHERE clause. Building them once up here keeps every query below
    // reading as the plain SQL it was before scoping existed.
    $scoped        = $scopeToViewerId !== null;
    $viewerTeamId  = $scoped ? getUserTeamIdForMission($missionId, $scopeToViewerId) : null;

    $dispatchScope = $scoped ? ' AND ' . missionActivityDispatchScopeSql() : '';
    $dispatchBinds = $scoped ? [0, $scopeToViewerId] : [];

    $orderScope    = $scoped ? ' AND ' . missionActivityActorScopeSql('r.user_id', 'r.team_id') : '';
    $orderBinds    = $scoped ? [0, $scopeToViewerId, $viewerTeamId] : [];

    $routeScope    = $scoped ? ' AND ' . missionActivityRouteScopeSql() : '';
    $routeBinds    = $scoped ? [0, $scopeToViewerId] : [];

    $statusScope   = $scoped ? ' AND ' . missionActivityActorScopeSql('pr.volunteer_id', 'mtm.team_id') : '';
    $statusBinds   = $scoped ? [0, $scopeToViewerId, $viewerTeamId] : [];

    $sosScope      = $scoped ? ' AND ' . missionActivityActorScopeSql('a.user_id', 'a.team_id') : '';
    $sosBinds      = $scoped ? [0, $scopeToViewerId, $viewerTeamId] : [];

    $pingScope     = $scoped ? ' AND ' . missionActivityActorScopeSql('vp.user_id', 'mtm.team_id') : '';
    $pingBinds     = $scoped ? [0, $scopeToViewerId, $viewerTeamId] : [];

    $shortageScope = $scoped ? ' AND ' . missionActivityActorScopeSql('r.reporter_id', 'r.team_id') : '';
    $shortageBinds = $scoped ? [0, $scopeToViewerId, $viewerTeamId] : [];

    $sentRows = dbFetchAll(
        "SELECT d.type, d.label, d.created_at, d.team_id, mt.codename, mt.team_number, u.name AS actor_name
         FROM mission_dispatch_points d
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         JOIN users u ON u.id = d.created_by
         WHERE d.mission_id = ?" . $dispatchScope,
        array_merge([$missionId], $dispatchBinds)
    );
    foreach ($sentRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'όλες τις ομάδες';
        $kind = $row['type'] === 'point' ? 'σημείο' : 'περιοχή';
        $events[] = [
            'icon' => '📍',
            'text' => h($row['actor_name']) . ' έστειλε ' . $kind . ' στη ' . h($teamLabel)
                . ($row['label'] ? ' — «' . h($row['label']) . '»' : ''),
            'ts'   => strtotime($row['created_at']),
        ];
    }

    // Withdrawn dispatches (v3.364.1): their own rows, and the "sent" line above,
    // are gone, so both come from the withdrawal record.
    $withdrawnRows = dbFetchAll(
        "SELECT d.dispatch_type, d.label, d.sent_at, d.withdrawn_at, d.team_id, mt.codename, mt.team_number,
                su.name AS sender_name, wu.name AS withdrawer_name
         FROM mission_dispatch_withdrawals d
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         LEFT JOIN users su ON su.id = d.sent_by
         LEFT JOIN users wu ON wu.id = d.withdrawn_by
         WHERE d.mission_id = ?" . $dispatchScope,
        array_merge([$missionId], $dispatchBinds)
    );
    foreach ($withdrawnRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'όλες τις ομάδες';
        $kind = $row['dispatch_type'] === 'point' ? 'σημείο' : 'περιοχή';
        $suffix = $row['label'] ? ' — «' . h($row['label']) . '»' : '';
        $events[] = ['icon' => '📍', 'text' => h($row['sender_name'] ?? '—') . ' έστειλε ' . $kind . ' στη ' . h($teamLabel) . $suffix, 'ts' => strtotime($row['sent_at'])];
        $events[] = ['icon' => '↩️', 'text' => h($row['withdrawer_name'] ?? '—') . ' ανακάλεσε ' . $kind . ' από τη ' . h($teamLabel) . $suffix, 'ts' => strtotime($row['withdrawn_at'])];
    }

    $receivedRows = dbFetchAll(
        "SELECT rc.created_at, d.team_id, d.label, mt.codename, mt.team_number, u.name AS actor_name
         FROM mission_dispatch_receipts rc
         JOIN mission_dispatch_points d ON d.id = rc.dispatch_id
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         JOIN users u ON u.id = rc.user_id
         WHERE d.mission_id = ?" . $dispatchScope,
        array_merge([$missionId], $dispatchBinds)
    );
    foreach ($receivedRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'όλες τις ομάδες';
        $events[] = [
            'icon' => '🚩',
            'text' => h($row['actor_name']) . ' έλαβε εντολή προς ' . h($teamLabel)
                . ($row['label'] ? ' — «' . h($row['label']) . '»' : ''),
            'ts'   => strtotime($row['created_at']),
        ];
    }

    $arrivedRows = dbFetchAll(
        "SELECT a.created_at, a.team_id AS ack_team_id, amt.codename AS ack_codename, amt.team_number AS ack_team_number,
                au.name AS actor_name, d.label AS dispatch_label
         FROM mission_dispatch_acks a
         JOIN mission_dispatch_points d ON d.id = a.dispatch_id
         JOIN users au ON au.id = a.user_id
         LEFT JOIN mission_teams amt ON amt.id = a.team_id
         WHERE d.mission_id = ?" . $dispatchScope,
        array_merge([$missionId], $dispatchBinds)
    );
    foreach ($arrivedRows as $row) {
        $teamLabel = $row['ack_team_id'] ? teamLabel($row['ack_codename'], $row['ack_team_number']) : null;
        $events[] = [
            'icon' => '✅',
            'text' => ($teamLabel ? 'Η ομάδα ' . h($teamLabel) : h($row['actor_name'])) . ' ανέφερε άφιξη'
                . ($row['dispatch_label'] ? ' στο «' . h($row['dispatch_label']) . '»' : '')
                . ($teamLabel ? ' (' . h($row['actor_name']) . ')' : ''),
            'ts'   => strtotime($row['created_at']),
        ];
    }

    // Departure and completion (v3.325.0): one row per team, see
    // recordDispatchProgress(). Arrival is not repeated here — it is still
    // written to mission_dispatch_acks just above.
    $progressRows = dbFetchAll(
        "SELECT p.departed_at, p.completed_at, p.team_id, mt.codename, mt.team_number,
                du.name AS departed_name, cu.name AS completed_name, d.label AS dispatch_label
         FROM mission_dispatch_progress p
         JOIN mission_dispatch_points d ON d.id = p.dispatch_id
         LEFT JOIN mission_teams mt ON mt.id = p.team_id
         LEFT JOIN users du ON du.id = p.departed_by
         LEFT JOIN users cu ON cu.id = p.completed_by
         WHERE d.mission_id = ?" . $dispatchScope,
        array_merge([$missionId], $dispatchBinds)
    );
    foreach ($progressRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : null;
        $where = $row['dispatch_label'] ? ' για το «' . h($row['dispatch_label']) . '»' : '';
        foreach ([['departed', '🚶', ' ξεκίνησε'], ['completed', '🏁', ' ολοκλήρωσε την εντολή']] as [$step, $icon, $verb]) {
            if (!$row[$step . '_at']) {
                continue;
            }
            $actor = (string) $row[$step . '_name'];
            $events[] = [
                'icon' => $icon,
                'text' => ($teamLabel ? 'Η ομάδα ' . h($teamLabel) : h($actor)) . $verb . $where
                    . ($teamLabel && $actor !== '' ? ' (' . h($actor) . ')' : ''),
                'ts'   => strtotime($row[$step . '_at']),
            ];
        }
    }

    // Search areas — no status/team, so nothing to log beyond creation.
    $areaCreatedRows = dbFetchAll(
        "SELECT a.label, a.created_at, cu.name AS actor_name
         FROM mission_search_areas a
         LEFT JOIN users cu ON cu.id = a.created_by
         WHERE a.mission_id = ? AND a.is_solo = 0",
        [$missionId]
    );
    foreach ($areaCreatedRows as $row) {
        $events[] = [
            'icon' => '🗺️',
            'text' => h($row['actor_name'] ?? '—') . ' δημιούργησε την περιοχή έρευνας «' . h($row['label']) . '»',
            'ts'   => strtotime($row['created_at']),
        ];
    }

    // Search sectors — unscoped (no team filter), same reasoning as
    // mission-history.php's own copy: every team needs to see coverage
    // regardless of who it's assigned to.
    $sectorCreatedRows = dbFetchAll(
        "SELECT s.label, s.team_id, s.created_at, cu.name AS actor_name, mt.codename, mt.team_number
         FROM mission_search_sectors s
         LEFT JOIN users cu ON cu.id = s.created_by
         LEFT JOIN mission_teams mt ON mt.id = s.team_id
         WHERE s.mission_id = ?",
        [$missionId]
    );
    foreach ($sectorCreatedRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'χωρίς ομάδα';
        $events[] = [
            'icon' => '🗺️',
            'text' => h($row['actor_name'] ?? '—') . ' δημιούργησε τον τομέα έρευνας «' . h($row['label']) . '» (' . h($teamLabel) . ')',
            'ts'   => strtotime($row['created_at']),
        ];
    }

    // Restricted (hazard/danger) areas — creation, same "nothing else to log"
    // reasoning as search areas above.
    $restrictedAreaCreatedRows = dbFetchAll(
        "SELECT a.label, a.created_at, cu.name AS actor_name
         FROM mission_restricted_areas a
         LEFT JOIN users cu ON cu.id = a.created_by
         WHERE a.mission_id = ?",
        [$missionId]
    );
    foreach ($restrictedAreaCreatedRows as $row) {
        $events[] = [
            'icon' => '⚠️',
            'text' => h($row['actor_name'] ?? '—') . ' δημιούργησε την απαγορευμένη περιοχή «' . h($row['label']) . '»',
            'ts'   => strtotime($row['created_at']),
        ];
    }

    // Restricted-area breaches — one event per entry (exit/resolve aren't
    // separately logged here, same granularity as SOS alerts below, which
    // also only report the initial created_at, not the ack/resolve times).
    $restrictedAreaBreachRows = dbFetchAll(
        "SELECT b.area_label, b.created_at, b.team_id, u.name AS actor_name, mt.codename, mt.team_number
         FROM mission_restricted_area_breaches b
         JOIN users u ON u.id = b.user_id
         LEFT JOIN mission_teams mt ON mt.id = b.team_id
         WHERE b.mission_id = ?",
        [$missionId]
    );
    foreach ($restrictedAreaBreachRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'χωρίς ομάδα';
        $events[] = [
            'icon' => '🚨',
            'text' => h($row['actor_name']) . ' (' . h($teamLabel) . ') μπήκε στην απαγορευμένη περιοχή «' . h($row['area_label']) . '»',
            'ts'   => strtotime($row['created_at']),
        ];
    }

    $sectorStatusRows = dbFetchAll(
        "SELECT l.to_status, l.created_at, s.label, u.name AS actor_name, mt.codename, mt.team_number
         FROM mission_sector_status_log l
         JOIN mission_search_sectors s ON s.id = l.sector_id
         LEFT JOIN users u ON u.id = l.user_id
         LEFT JOIN mission_teams mt ON mt.id = l.team_id
         WHERE s.mission_id = ?",
        [$missionId]
    );
    foreach ($sectorStatusRows as $row) {
        $teamLabel = $row['codename'] ? teamLabel($row['codename'], $row['team_number']) : 'χωρίς ομάδα';
        $events[] = [
            'icon' => $row['to_status'] === 'completed' ? '✅' : ($row['to_status'] === 'needs_recheck' ? '⚠️' : '🗺️'),
            // Forced 'el', not the viewer's own profile language — this whole
            // function is hardcoded-Greek by its own 100%-consistent existing
            // convention (a PDF/Excel export, not a per-viewer live surface),
            // and sectorStatusLabel() would otherwise resolve in whichever
            // language the CALLER happens to be viewing in, breaking that
            // invariant for this one string alone.
            'text' => h($row['actor_name'] ?? '—') . ' άλλαξε τον τομέα «' . h($row['label']) . '» σε «' . h(sectorStatusLabel($row['to_status'], 'el')) . '» (' . h($teamLabel) . ')',
            'ts'   => strtotime($row['created_at']),
        ];
    }

    $orderTypeIcons = ['location' => '📍', 'photo' => '📷', 'video' => '🎥', 'task' => '📋', 'message' => '📢', 'return_to_base' => '🏁', 'route' => '🧭', 'charge_phone' => '🔋', 'speak' => '🔊'];
    $orderRows = dbFetchAll(
        "SELECT o.order_type, o.task_text, o.created_at AS sent_at, r.team_id, r.acknowledged_at, r.fulfilled_at,
                u.name AS actor_name, mt.codename, mt.team_number
         FROM mission_order_recipients r
         JOIN mission_orders o ON o.id = r.order_id
         JOIN users u ON u.id = r.user_id
         LEFT JOIN mission_teams mt ON mt.id = r.team_id
         WHERE o.mission_id = ?" . $orderScope,
        array_merge([$missionId], $orderBinds)
    );
    foreach ($orderRows as $row) {
        $icon = $orderTypeIcons[$row['order_type']] ?? '📋';
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'χωρίς ομάδα';
        $extra = '';
        if (in_array($row['order_type'], ['task', 'speak', 'message', 'route', 'charge_phone'], true) && $row['task_text']) {
            $snippet = mb_strlen($row['task_text']) > 120 ? mb_substr($row['task_text'], 0, 117) . '…' : $row['task_text'];
            $extra = ' — «' . h($snippet) . '»';
        } elseif ($row['order_type'] === 'return_to_base') {
            // No task_text stored for this type (see mission-history.php's own
            // fix for the same gap) — the sent message is a fixed system
            // phrase, not admin-typed free text, so it's spelled out directly
            // here rather than re-derived from a translation key this
            // hardcoded-Greek report file doesn't otherwise use.
            $extra = ' — «Η αποστολή ολοκληρώθηκε — επιστρέψτε άμεσα στη βάση.»';
        }
        $events[] = ['icon' => $icon, 'text' => 'Εντολή προς ' . h($row['actor_name']) . ' (' . h($teamLabel) . ')' . $extra, 'ts' => strtotime($row['sent_at'])];
        if ($row['acknowledged_at']) {
            $events[] = ['icon' => '👍', 'text' => h($row['actor_name']) . ' έλαβε εντολή (' . h($teamLabel) . ')' . $extra, 'ts' => strtotime($row['acknowledged_at'])];
        }
        if ($row['fulfilled_at']) {
            $events[] = ['icon' => '✅', 'text' => h($row['actor_name']) . ' ολοκλήρωσε εντολή (' . h($teamLabel) . ')' . $extra, 'ts' => strtotime($row['fulfilled_at'])];
        }
    }

    // «Δεν μπορώ» (v3.334.0), and «Τελικά μπορώ» when it was taken back. The
    // other two ways a decline ends are already in this log as themselves —
    // the team's own next step, or command reassigning/cancelling.
    $declineScope = $scoped ? ' AND ' . missionActivityActorScopeSql('d.declined_by', 'd.team_id') : '';
    $declineBinds = $scoped ? [0, $scopeToViewerId, $viewerTeamId] : [];
    $declineRows = dbFetchAll(
        "SELECT d.target_kind, d.reason, d.note, d.declined_at, d.resolved_at, d.resolution, d.team_id,
                du.name AS declined_name, ru.name AS resolved_name, mt.codename, mt.team_number,
                o.order_type, o.task_text, dp.type AS dispatch_type, dp.label AS dispatch_label,
                rt.title AS route_title, ss.label AS sector_label
         FROM mission_order_declines d
         LEFT JOIN users du ON du.id = d.declined_by
         LEFT JOIN users ru ON ru.id = d.resolved_by
         LEFT JOIN mission_teams mt ON mt.id = d.team_id
         LEFT JOIN mission_orders o ON d.target_kind = 'order' AND o.id = d.target_id
         LEFT JOIN mission_dispatch_points dp ON d.target_kind = 'dispatch' AND dp.id = d.target_id
         LEFT JOIN mission_routes rt ON d.target_kind = 'route' AND rt.id = d.target_id
         LEFT JOIN mission_search_sectors ss ON d.target_kind = 'sector' AND ss.id = d.target_id
         WHERE d.mission_id = ?" . $declineScope,
        array_merge([$missionId], $declineBinds)
    );
    foreach ($declineRows as $row) {
        [$whatKey, $subject] = match ($row['target_kind']) {
            'order'    => ['order.' . $row['order_type'] . '.card_title', $row['order_type'] === 'task' ? (string) $row['task_text'] : ''],
            'dispatch' => [$row['dispatch_type'] === 'point' ? 'order.dispatch_point.card_title' : 'order.dispatch_area.card_title', (string) $row['dispatch_label']],
            'route'    => ['order.route.card_title', (string) $row['route_title']],
            default    => ['order.sector.card_title', (string) $row['sector_label']],
        };
        $subject = trim($subject);
        $what = t($whatKey, [], 'el') . ($subject !== '' ? ' «' . h(mb_substr($subject, 0, 80)) . '»' : '');
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : null;
        $note = trim((string) $row['note']);
        $events[] = [
            'icon' => '✋',
            'text' => ($teamLabel ? 'Η ομάδα ' . h($teamLabel) . ' (' . h((string) $row['declined_name']) . ')' : h((string) $row['declined_name']))
                . ' απάντησε «Δεν μπορώ» — ' . $what . ': ' . h(t('decline.reason.' . $row['reason'], [], 'el'))
                . ($note !== '' ? ' — «' . h($note) . '»' : ''),
            'ts'   => strtotime($row['declined_at']),
        ];
        if ($row['resolution'] === 'withdrawn' && $row['resolved_at']) {
            $events[] = [
                'icon' => '👍',
                'text' => h((string) $row['resolved_name']) . ' απάντησε «Τελικά μπορώ» — ' . $what,
                'ts'   => strtotime($row['resolved_at']),
            ];
        }
    }

    // Per-waypoint Route Order events — the $orderRows block above only covers
    // the order's own lifecycle (sent/acknowledged/route-fulfilled-as-a-whole);
    // this is the actual stop-by-stop journey (depart/arrive/complete/skip)
    // within it, one row of mission_route_progress per waypoint.
    $routeProgressRows = dbFetchAll(
        "SELECT p.departed_at, p.arrived_at, p.completed_at, p.skipped_at, p.skip_reason, p.arrived_distance_m,
                p.cant_at, p.cant_reason, p.cant_note, p.unlocked_at,
                w.seq, w.label, r.team_id, mt.codename, mt.team_number,
                du.name AS departed_by_name, au.name AS arrived_by_name, cu.name AS completed_by_name, su.name AS skipped_by_name,
                ctu.name AS cant_by_name
         FROM mission_route_progress p
         JOIN mission_route_waypoints w ON w.id = p.waypoint_id
         JOIN mission_routes r ON r.id = p.route_id
         LEFT JOIN mission_teams mt ON mt.id = r.team_id
         LEFT JOIN users du ON du.id = p.departed_by
         LEFT JOIN users au ON au.id = p.arrived_by
         LEFT JOIN users cu ON cu.id = p.completed_by
         LEFT JOIN users su ON su.id = p.skipped_by
         LEFT JOIN users ctu ON ctu.id = p.cant_by
         WHERE r.mission_id = ?" . $routeScope,
        array_merge([$missionId], $routeBinds)
    );
    foreach ($routeProgressRows as $row) {
        $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'χωρίς ομάδα';
        $pointLabel = $row['label'] !== null && $row['label'] !== '' ? $row['label'] : ('Σημείο ' . $row['seq']);
        if ($row['departed_at']) {
            $events[] = [
                'icon' => '🚶',
                'text' => 'Η ομάδα ' . h($teamLabel) . ' ξεκίνησε για «' . h($pointLabel) . '»' . ($row['departed_by_name'] ? ' (' . h($row['departed_by_name']) . ')' : ''),
                'ts'   => strtotime($row['departed_at']),
            ];
        }
        if ($row['arrived_at']) {
            $distanceSuffix = $row['arrived_distance_m'] !== null ? ' — ~' . (int) $row['arrived_distance_m'] . 'μ. από το σημείο' : '';
            $events[] = [
                'icon' => '📍',
                'text' => 'Η ομάδα ' . h($teamLabel) . ' έφτασε στο «' . h($pointLabel) . '»' . ($row['arrived_by_name'] ? ' (' . h($row['arrived_by_name']) . ')' : '') . $distanceSuffix,
                'ts'   => strtotime($row['arrived_at']),
            ];
        }
        // «Δεν μπορώ» at the point and command's «Ξεκλείδωμα» (v3.350.0). An
        // unlocked point is completed by command, not by the team, and says so.
        if ($row['cant_at']) {
            $events[] = [
                'icon' => '✋',
                'text' => 'Η ομάδα ' . h($teamLabel) . ' δήλωσε «Δεν μπορώ» στο «' . h($pointLabel) . '» — '
                    . h(t('route.cant.reason.' . $row['cant_reason'])) . ($row['cant_note'] ? ' «' . h($row['cant_note']) . '»' : '')
                    . ($row['cant_by_name'] ? ' (' . h($row['cant_by_name']) . ')' : ''),
                'ts'   => strtotime($row['cant_at']),
            ];
        }
        if ($row['completed_at']) {
            $events[] = $row['unlocked_at'] ? [
                'icon' => '🔓',
                'text' => 'Ξεκλειδώθηκε το «' . h($pointLabel) . '» της ομάδας ' . h($teamLabel) . ' χωρίς όσα ζητούσε' . ($row['completed_by_name'] ? ' (' . h($row['completed_by_name']) . ')' : ''),
                'ts'   => strtotime($row['completed_at']),
            ] : [
                'icon' => '✅',
                'text' => 'Η ομάδα ' . h($teamLabel) . ' ολοκλήρωσε το «' . h($pointLabel) . '»' . ($row['completed_by_name'] ? ' (' . h($row['completed_by_name']) . ')' : ''),
                'ts'   => strtotime($row['completed_at']),
            ];
        }
        if ($row['skipped_at']) {
            $events[] = [
                'icon' => '⏭',
                'text' => 'Παραλείφθηκε το «' . h($pointLabel) . '» της ομάδας ' . h($teamLabel) . ($row['skip_reason'] ? ' — ' . h($row['skip_reason']) : '') . ($row['skipped_by_name'] ? ' (' . h($row['skipped_by_name']) . ')' : ''),
                'ts'   => strtotime($row['skipped_at']),
            ];
        }
    }

    $fieldStatusIcons = ['field_status_on_way' => '🚗', 'field_status_on_site' => '✅', 'needs_help' => '🆘'];
    $fieldStatusText  = ['field_status_on_way' => 'σε κίνηση', 'field_status_on_site' => 'στο σημείο', 'needs_help' => 'χρειάζεται βοήθεια (SOS)'];
    // The mission_team_members join exists only to give predicate 2 its
    // mtm.team_id — nothing is selected from it, and it cannot multiply rows
    // (UNIQUE KEY uniq_mission_user on mission_id+user_id), so it is left in
    // place unconditionally rather than spliced in only on the scoped path.
    // Same shape as mission-history.php's copy of this query.
    $statusRows = dbFetchAll(
        "SELECT al.action, al.created_at, u.name AS actor_name
         FROM audit_logs al
         JOIN participation_requests pr ON pr.id = al.record_id
         JOIN shifts s ON s.id = pr.shift_id
         JOIN users u ON u.id = pr.volunteer_id
         LEFT JOIN mission_team_members mtm ON mtm.mission_id = s.mission_id AND mtm.user_id = pr.volunteer_id
         WHERE al.table_name = 'participation_requests'
           AND al.action IN ('field_status_on_way', 'field_status_on_site', 'needs_help')
           AND s.mission_id = ?" . $statusScope . "
         ORDER BY al.created_at DESC",
        array_merge([$missionId], $statusBinds)
    );
    foreach ($statusRows as $row) {
        $events[] = ['icon' => $fieldStatusIcons[$row['action']] ?? '📶', 'text' => h($row['actor_name']) . ' → ' . $fieldStatusText[$row['action']], 'ts' => strtotime($row['created_at'])];
    }

    // SOS lifecycle continued: the trigger itself is already the 'needs_help'
    // event just above (same created_at, same source action in
    // volunteer-status.php) — only acknowledge/resolve add new information,
    // previously entirely absent from this timeline even though
    // mission-sos.php tracks both.
    $sosEventRows = dbFetchAll(
        "SELECT a.acknowledged_at, a.resolved_at, u.name AS actor_name
         FROM mission_sos_alerts a
         JOIN users u ON u.id = a.user_id
         WHERE a.mission_id = ?" . $sosScope,
        array_merge([$missionId], $sosBinds)
    );
    foreach ($sosEventRows as $row) {
        if ($row['acknowledged_at']) {
            $events[] = ['icon' => '👁️', 'text' => 'Ελήφθη το SOS — ' . h($row['actor_name']), 'ts' => strtotime($row['acknowledged_at'])];
        }
        if ($row['resolved_at']) {
            $events[] = ['icon' => '✅', 'text' => 'Λύθηκε το SOS — ' . h($row['actor_name']), 'ts' => strtotime($row['resolved_at'])];
        }
    }

    // mission_team_members joined for predicate 2 only, same as $statusRows
    // above — see the note there.
    $pingRows = dbFetchAll(
        "SELECT vp.created_at, u.name AS actor_name
         FROM volunteer_pings vp
         JOIN shifts s ON s.id = vp.shift_id
         JOIN users u ON u.id = vp.user_id
         LEFT JOIN mission_team_members mtm ON mtm.mission_id = s.mission_id AND mtm.user_id = vp.user_id
         WHERE s.mission_id = ? AND vp.source = 'manual'" . $pingScope . "
         ORDER BY vp.created_at DESC",
        array_merge([$missionId], $pingBinds)
    );
    foreach ($pingRows as $row) {
        $events[] = ['icon' => '📡', 'text' => h($row['actor_name']) . ' έστειλε στίγμα GPS', 'ts' => strtotime($row['created_at'])];
    }

    $shortageEventRows = dbFetchAll(
        "SELECT r.shortage_type, r.title, r.created_at, r.acknowledged_at, r.resolved_at, r.not_resolved_at, r.outcome_note, u.name AS actor_name
         FROM mission_shortage_reports r
         JOIN users u ON u.id = r.reporter_id
         WHERE r.mission_id = ?" . $shortageScope,
        array_merge([$missionId], $shortageBinds)
    );
    foreach ($shortageEventRows as $row) {
        $label = SHORTAGE_TYPE_LABELS[$row['shortage_type']] ?? $row['shortage_type'];
        $noteSuffix = $row['outcome_note'] ? ' — «' . h($row['outcome_note']) . '»' : '';
        $events[] = ['icon' => '⚠️', 'text' => h($row['actor_name']) . ' ανέφερε έλλειψη (' . h($label) . ') — «' . h($row['title']) . '»', 'ts' => strtotime($row['created_at'])];
        if ($row['acknowledged_at']) {
            $events[] = ['icon' => '👁️', 'text' => 'Η αναφορά «' . h($row['title']) . '» ελέγχθηκε', 'ts' => strtotime($row['acknowledged_at'])];
        }
        if ($row['resolved_at']) {
            $events[] = ['icon' => '✅', 'text' => 'Η αναφορά «' . h($row['title']) . '» λύθηκε' . $noteSuffix, 'ts' => strtotime($row['resolved_at'])];
        }
        if ($row['not_resolved_at']) {
            $events[] = ['icon' => '🚫', 'text' => 'Η αναφορά «' . h($row['title']) . '» δεν λύθηκε' . $noteSuffix, 'ts' => strtotime($row['not_resolved_at'])];
        }
    }

    // Patient name/phone are deliberately never mentioned here, even though the
    // live activity card itself is command-staff-only (see the $canManageWarRoom
    // gate around it in war-room.php) — these events also feed this same page's
    // PDF export and the Excel activity export, neither of which carries that
    // same access boundary. Only type/severity/outcome, same restraint as the
    // dedicated incident PDF section.
    $incidentEventRows = dbFetchAll(
        "SELECT i.incident_type, i.severity, i.created_at, i.acknowledged_at, i.resolved_at, i.outcome, i.outcome_location, u.name AS actor_name
         FROM mission_incidents i
         JOIN users u ON u.id = i.reporter_id
         WHERE i.mission_id = ?",
        [$missionId]
    );
    foreach ($incidentEventRows as $row) {
        $label = incidentTypeLabel($row['incident_type']) . ', ' . incidentSeverityLabel($row['severity']);
        $events[] = ['icon' => '🚑', 'text' => h($row['actor_name']) . ' ανέφερε περιστατικό (' . h($label) . ')', 'ts' => strtotime($row['created_at'])];
        if ($row['acknowledged_at']) {
            $events[] = ['icon' => '👁️', 'text' => 'Η αναφορά περιστατικού (' . h($label) . ') ελέγχθηκε', 'ts' => strtotime($row['acknowledged_at'])];
        }
        if ($row['resolved_at']) {
            $outcomeSuffix = $row['outcome'] ? ' — ' . h(incidentOutcomeLabel($row['outcome'])) . ($row['outcome_location'] ? ' («' . h($row['outcome_location']) . '»)' : '') : '';
            $events[] = ['icon' => '✅', 'text' => 'Η αναφορά περιστατικού (' . h($label) . ') έκλεισε' . $outcomeSuffix, 'ts' => strtotime($row['resolved_at'])];
        }
    }

    // Mass-casualty triage. Same loader and same wording as the live
    // Δραστηριότητα tab (mission-history.php) — see loadTriageActivityEvents()
    // for why the two share it — in Greek, like the rest of this archive.
    // Unscoped like incidents above: triage is everybody's on the ground.
    // Never a name or a phone.
    foreach (loadTriageActivityEvents($missionId) as $e) {
        $icon = ['mci_activated' => '🚨', 'mci_deactivated' => '🏁', 'mci_ccp_set' => '🏥', 'mci_green_set' => '🟩',
                 'bulk_green' => '🚶', 'status' => '🚑', 'expectant_set' => '🩶', 'expectant_cleared' => '↩️'][$e['kind']]
            ?? ['red' => '🔴', 'yellow' => '🟡', 'green' => '🟢', 'black' => '⚫'][$e['category'] ?? ''] ?? '🏷️';
        $events[] = ['icon' => $icon, 'text' => h(triageActivityText($e, 'el')), 'ts' => $e['ts']];
    }

    // The Συντονιστικό — placed, moved, noted, removed. Same loader and
    // wording as the live tab, in Greek like the rest of this archive, and
    // unscoped: it is on everybody's map.
    foreach (loadCommandPostActivityEvents($missionId) as $e) {
        $events[] = ['icon' => commandPostActivityIcon($e), 'text' => h(commandPostActivityText($e, 'el')), 'ts' => $e['ts']];
    }

    // Points of interest: one "reported" event per photo (independent
    // corroboration from several volunteers each shows up individually,
    // same as the live Δραστηριότητα tab's own choice for this — see
    // mission-history.php), "checked" once per POI group.
    $poiPhotoEventRows = dbFetchAll(
        "SELECT ph.poi_note, ph.created_at, u.name AS actor_name
         FROM mission_photos ph
         JOIN users u ON u.id = ph.user_id
         WHERE ph.mission_id = ? AND ph.poi_id IS NOT NULL",
        [$missionId]
    );
    foreach ($poiPhotoEventRows as $row) {
        $noteSuffix = $row['poi_note'] ? ' — «' . h($row['poi_note']) . '»' : '';
        $events[] = ['icon' => '📍', 'text' => h($row['actor_name']) . ' ανέφερε Σημείο Ενδιαφέροντος' . $noteSuffix, 'ts' => strtotime($row['created_at'])];
    }

    // Regular field photos/videos — every mission_photos row NOT already
    // covered by the POI block above (poi_id IS NULL): a plain "send a
    // photo/video" order fulfillment, or a Route Order waypoint's own
    // photo/video deliverable (mission-route.php's require_photo/require_video).
    // Previously entirely absent from this timeline — a route waypoint's
    // proof-of-arrival photo left no trace here even though the waypoint's
    // own arrive/complete events above did.
    $fieldMediaRows = dbFetchAll(
        "SELECT ph.media_type, ph.created_at, ph.route_waypoint_id, w.seq AS waypoint_seq, w.label AS waypoint_label,
                r.team_id, mt.codename, mt.team_number, u.name AS actor_name
         FROM mission_photos ph
         JOIN users u ON u.id = ph.user_id
         LEFT JOIN mission_route_waypoints w ON w.id = ph.route_waypoint_id
         LEFT JOIN mission_routes r ON r.id = w.route_id
         LEFT JOIN mission_teams mt ON mt.id = r.team_id
         WHERE ph.mission_id = ? AND ph.poi_id IS NULL",
        [$missionId]
    );
    foreach ($fieldMediaRows as $row) {
        $icon = $row['media_type'] === 'video' ? '🎥' : '📷';
        $kind = $row['media_type'] === 'video' ? 'βίντεο' : 'φωτογραφία';
        if ($row['route_waypoint_id']) {
            $pointLabel = $row['waypoint_label'] !== null && $row['waypoint_label'] !== '' ? $row['waypoint_label'] : ('Σημείο ' . $row['waypoint_seq']);
            $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : 'χωρίς ομάδα';
            $events[] = [
                'icon' => $icon,
                'text' => h($row['actor_name']) . ' έστειλε ' . $kind . ' από «' . h($pointLabel) . '» (' . h($teamLabel) . ')',
                'ts'   => strtotime($row['created_at']),
            ];
        } else {
            $events[] = [
                'icon' => $icon,
                'text' => h($row['actor_name']) . ' έστειλε ' . $kind,
                'ts'   => strtotime($row['created_at']),
            ];
        }
    }

    $poiCheckedEventRows = dbFetchAll(
        "SELECT checked_at FROM mission_points_of_interest WHERE mission_id = ? AND checked_at IS NOT NULL",
        [$missionId]
    );
    foreach ($poiCheckedEventRows as $row) {
        $events[] = ['icon' => '✅', 'text' => 'Ελέγχθηκε Σημείο Ενδιαφέροντος', 'ts' => strtotime($row['checked_at'])];
    }

    // Hand-typed command-staff entries. Greek literals like every other
    // source in this function (unlike mission-history.php, which translates
    // per viewer) — this helper feeds the printed report and the CSV
    // archive, both of which are Greek documents. The note body itself is
    // free text and is never translated anywhere.
    $noteSql = "SELECT n.note, n.staff_only, n.created_at, u.name AS author_name
                FROM mission_activity_notes n
                LEFT JOIN users u ON u.id = n.author_id
                WHERE n.mission_id = ?";
    if (!$includeStaffOnly) {
        $noteSql .= " AND n.staff_only = 0";
    }
    $noteRows = dbFetchAll($noteSql, [$missionId]);
    foreach ($noteRows as $row) {
        $events[] = [
            'icon' => $row['staff_only'] ? '🔒' : '📝',
            'text' => h($row['author_name'] ?? 'Άγνωστος') . ' κατέγραψε: «' . h($row['note']) . '»',
            'ts'   => strtotime($row['created_at']),
        ];
    }

    usort($events, fn($a, $b) => $b['ts'] <=> $a['ts']);
    return $events;
}

/**
 * Resolves the timestamp a queued-offline field action should actually be
 * recorded at. The client optionally sends `reported_at` (its own clock,
 * captured the moment the volunteer tapped the button) — this is what makes
 * the War Room offline queue work: an "arrive", or an SOS, that only
 * physically reaches this server 20 minutes later (once signal comes back)
 * still records the real field time instead of whenever the network happened
 * to recover.
 *
 * Returns [$eventTimestamp, $reportedAtTimestamp] as MySQL DATETIME strings:
 * $eventTimestamp is what the real column (departed_at/arrived_at/
 * completed_at/skipped_at, field_status_updated_at, sos created_at) gets set
 * to; $reportedAtTimestamp is the client's raw claim, kept for the audit
 * trail even on the rare path below where it wasn't trusted for the real
 * column.
 *
 * Only accepted within a plausible field-offline window (not in the future,
 * not implausibly old) — this is a self-reported client clock, not
 * authenticated, so an unbounded value is never trusted outright; outside
 * that window it silently falls back to server NOW() rather than rejecting
 * the whole action (a wrong client clock must never block a field report,
 * least of all an SOS).
 *
 * Shared by mission-route.php and volunteer-status.php: both are replayed by
 * the same client-side queue, so they must agree on these rules exactly.
 */
function resolveEventTimestamp(): array {
    return resolveEventTimestampFrom(post('reported_at'));
}

/**
 * A volunteer's own field status - «Σε κίνηση», «Επί τόπου», or SOS
 * (needs_help) - for a participation request already checked to be theirs,
 * approved, on an open Action Room mission ($pr: id, mission_id,
 * mission_title, responsible_user_id). Moved out of volunteer-status.php in
 * v3.522.0 so the same press heard by radio (mesh-ingest.php field_status)
 * takes exactly the same path: the SOS ticket, the siren and push to command,
 * the banners and the audit row. Returns ['ok' => true, 'label', 'status'] or
 * ['ok' => false, 'error'].
 *
 * Idempotent for a repeat of the same tap (same status, same tap time): the
 * radio resends until command answers, and the phone's offline queue replays
 * the same tap again once the data is back.
 */
function recordFieldStatus(array $pr, int $userId, string $userName, string $status, ?float $lat, ?float $lng, ?float $accuracy,
                           string $eventTs, string $reportedAtTs, ?string $via = null): array {
    $prId = (int) $pr['id'];
    $labels = [
        'on_way'      => t('status.self_on_way'),
        'on_site'     => t('status.self_on_site'),
        'needs_help'  => t('status.label_needs_help'),
    ];
    if (!isset($labels[$status])) {
        return ['ok' => false, 'error' => t('status.invalid_status')];
    }

    $current = dbFetchOne("SELECT field_status, field_status_updated_at FROM participation_requests WHERE id = ?", [$prId]);
    $isRepeat = $current && $current['field_status'] === $status
        && $current['field_status_updated_at'] !== null && strtotime($current['field_status_updated_at']) === strtotime($eventTs);

    try {
        dbExecute(
            "UPDATE participation_requests SET field_status = ?, field_status_updated_at = ? WHERE id = ?",
            [$status, $eventTs, $prId]
        );
    } catch (Exception $e) {
        return ['ok' => false, 'error' => t('status.feature_unavailable_migration')];
    }

    if (!$isRepeat) {
        // Audit trail for every field-status change (War Room Activity feed source).
        $auditActionByStatus = [
            'on_way' => 'field_status_on_way', 'on_site' => 'field_status_on_site', 'needs_help' => 'needs_help',
        ];
        // A delayed offline replay is recorded at its true field time above,
        // which would otherwise make it indistinguishable from a normal live tap -
        // the raw client claim and the actual arrival time go in the audit notes.
        // 5 seconds, not a minute: confirmed live with an SOS that sat in the
        // queue for 54s and logged as if it had been a normal tap.
        $auditNotes = ($reportedAtTs !== $eventTs || strtotime($eventTs) < time() - 5)
            ? ['reported_at' => $reportedAtTs, 'received_at' => date('Y-m-d H:i:s'), 'offline_replay' => true]
            : null;
        if ($via !== null) {
            $auditNotes = ($auditNotes ?? []) + ['via' => $via];
        }
        logAudit($auditActionByStatus[$status], 'participation_requests', $prId, $auditNotes);

        // "Σε Κίνηση" / "Στο σημείο": the same loud scrolling banner + alert
        // sound every other field report fires. needs_help is deliberately NOT
        // routed through here: it has its own full-screen siren overlay below.
        if ($status === 'on_way' || $status === 'on_site') {
            $statusMissionId = (int) $pr['mission_id'];
            $statusTeamId = getUserTeamIdForMission($statusMissionId, $userId);
            $statusTeamRow = $statusTeamId ? dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$statusTeamId]) : null;
            $statusTeamLabel = $statusTeamRow
                ? teamLabel($statusTeamRow['codename'], $statusTeamRow['team_number'])
                : t('status.no_team_label');
            notifyCommandStaffBanner(
                $statusMissionId,
                $pr['mission_title'],
                $pr['responsible_user_id'] ? (int) $pr['responsible_user_id'] : null,
                $userId,
                $status === 'on_way' ? 'mission_field_status_on_way' : 'mission_field_status_on_site',
                $status === 'on_way' ? 'status.notify_on_way_title' : 'status.notify_on_site_title', [],
                $status === 'on_way' ? 'status.notify_on_way_message' : 'status.notify_on_site_message',
                ['name' => $userName, 'team' => $statusTeamLabel, 'mission' => $pr['mission_title']]
            );
        }
    }

    // needs_help -> this IS the SOS button: open (or refresh) a War Room SOS
    // alert ticket and alert command staff. A duplicate-open-alert guard stops
    // repeated taps (and the radio's resends) from spamming a fresh row +
    // notification every time; if one is already open we just refresh its
    // coordinates (the volunteer may be moving).
    if ($status === 'needs_help') {
        $missionId = (int) $pr['mission_id'];

        // Locking the participation_requests row (which always exists) rather
        // than the mission_sos_alerts row is the point: two SOS taps for the
        // same pr_id arriving within the same instant (double-tap, a live tap
        // racing the offline queue's replay, or the radio's copy racing the
        // queue's) would otherwise both see "no open alert" and both insert.
        $startedHere = !db()->inTransaction();
        if ($startedHere) {
            db()->beginTransaction();
        }
        try {
            dbFetchOne("SELECT id FROM participation_requests WHERE id = ? FOR UPDATE", [$prId]);

            $existingAlertId = dbFetchValue(
                "SELECT id FROM mission_sos_alerts WHERE pr_id = ? AND resolved_at IS NULL",
                [$prId]
            );

            if ($existingAlertId) {
                // A repeat refreshes the position only when it HAS one.
                if ($lat !== null && $lng !== null) {
                    dbExecute(
                        "UPDATE mission_sos_alerts SET lat = ?, lng = ?, accuracy_m = ? WHERE id = ?",
                        [$lat, $lng, $accuracy, (int) $existingAlertId]
                    );
                }
            } else {
                // created_at is the resolved field time, not NOW(): an SOS that
                // arrives late must show command staff when help was called.
                dbInsert(
                    "INSERT INTO mission_sos_alerts (mission_id, user_id, pr_id, team_id, lat, lng, accuracy_m, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [$missionId, $userId, $prId, getUserTeamIdForMission($missionId, $userId), $lat, $lng, $accuracy, $eventTs]
                );
            }
            if ($startedHere) {
                db()->commit();
            }
        } catch (Exception $e) {
            if ($startedHere) {
                db()->rollBack();
            }
            return ['ok' => false, 'error' => t('common.failed')];
        }

        if (!$existingAlertId) {
            $teamId = getUserTeamIdForMission($missionId, $userId);
            $myTeam = $teamId ? dbFetchOne("SELECT codename, team_number FROM mission_teams WHERE id = ?", [$teamId]) : null;
            $teamLabel = $myTeam ? teamLabel($myTeam['codename'], $myTeam['team_number']) : t('status.no_team_label');

            $recipientIds = getMissionCommandStaffIds(
                $missionId,
                $pr['responsible_user_id'] ? (int) $pr['responsible_user_id'] : null,
                $userId
            );
            $warRoomUrl = rtrim(BASE_URL, '/') . '/war-room.php?id=' . $missionId;
            $langByUserId = getUserLanguages($recipientIds);
            foreach ($recipientIds as $recipientId) {
                $lang = $langByUserId[$recipientId] ?? DEFAULT_LANGUAGE;
                $notifyTitle = t('sos.notify_title', ['team' => mb_strtoupper($teamLabel, 'UTF-8')], $lang);
                $notifyMessage = t('sos.notify_message', ['name' => h($userName), 'team' => h($teamLabel), 'mission' => $pr['mission_title']], $lang);
                // Mandatory (empty code), so an SOS can never be silently muted.
                sendNotification($recipientId, $notifyTitle, $notifyMessage, 'danger', '', [
                    'url'     => $warRoomUrl,
                    'tag'     => 'sos-alert-mission-' . $missionId,
                    'vibrate' => [300, 100, 300, 100, 500, 100, 500],
                ]);
            }
        }
    }

    return ['ok' => true, 'label' => $labels[$status], 'status' => $status];
}

/** resolveEventTimestamp() for a claim that did not come in as POST reported_at (v3.522.0: the radio's own tap time). */
function resolveEventTimestampFrom($reportedAtRaw): array {
    $now = date('Y-m-d H:i:s');
    if ($reportedAtRaw === '' || $reportedAtRaw === null) {
        return [$now, $now];
    }
    $ts = strtotime($reportedAtRaw);
    if ($ts === false) {
        return [$now, $now];
    }
    $reportedAtTimestamp = date('Y-m-d H:i:s', $ts);
    $nowTs = time();
    if ($ts <= $nowTs && $ts >= $nowTs - 86400) {
        return [$reportedAtTimestamp, $reportedAtTimestamp];
    }
    return [$now, $reportedAtTimestamp];
}

/**
 * Live fragments of the command view (v3.393.0).
 *
 * Three command cards were drawn once by PHP, when the page loaded, and never
 * again: the shift list, the visitors lists and the open-items warning on
 * «Κλείσιμο αποστολής». Every other card is redrawn by the five-second poll,
 * so these were the odd ones out - an admin who left the page open saw a
 * visitor waiting for classification only after a reload, and, worse, was
 * shown a list of open incidents/shortages/SOS that was hours old at the very
 * moment they were about to close the mission over them.
 *
 * A fragment is a piece of server-rendered markup. The page renders it with
 * warRoomLiveFragment() and the poll sends the very same markup again through
 * warRoomLiveFragmentPayload(), so there is ONE template per card and nothing
 * to keep in step in JavaScript. The signature is the md5 of the markup: the
 * browser swaps a fragment only when its signature changed, so a quiet mission
 * redraws nothing.
 */
function warRoomLiveFragment(string $key, string $html, string $class = ''): string {
    return '<div' . ($class !== '' ? ' class="' . h($class) . '"' : '')
        . ' data-live-fragment="' . h($key) . '" data-sig="' . md5($html) . '">' . $html . '</div>';
}

function warRoomLiveFragmentPayload(string $html): array {
    return ['sig' => md5($html), 'html' => $html];
}

/**
 * «Οι αναφορές μου» (v3.408.0): the shortage and incident reports this person
 * filed in the mission, with how command answered each one. Until now a
 * reporter's only trace of the answer was a notification - a ticker line that
 * the «Κρυφά» ticker mode hides, a bell entry, a push a guest may never have
 * subscribed to - so a guest whose report was answered and resolved could
 * truthfully say nobody had told them. This list stays: it is drawn from the
 * reports themselves, for the page load and again for every 5 s poll, in the
 * same live-fragment markup the command cards use. Both kinds, newest first.
 *
 * Keyed by kind, 'shortage' and 'incident'; each row is already display-ready.
 * Only this person's own reports: another reporter's, and a patient's details,
 * are not theirs to see here.
 */
const MY_REPORTS_FRAGMENT_KEYS = ['shortage' => 'myShortageReports', 'incident' => 'myIncidentReports'];

function reportAnswerState(?string $acknowledgedAt, ?string $resolvedAt, ?string $notResolvedAt): array {
    if ($notResolvedAt) {
        return ['not_resolved', $notResolvedAt];
    }
    if ($resolvedAt) {
        return ['resolved', $resolvedAt];
    }
    if ($acknowledgedAt) {
        return ['seen', $acknowledgedAt];
    }
    return ['sent', null];
}

/**
 * This person's own shortage/incident reports whose outcome (resolved or
 * not-resolved) they have not yet seen a popup for — command's note
 * included, exactly as typed. Checked fresh on every page load, unlike the
 * live ticker banner (notifyShortageAffectedUsers()/notifyIncidentAffectedUsers()),
 * which only reaches a phone that happens to already be on this page at the
 * exact moment command acts — a report's own row is the durable record, the
 * same reasoning as "Οι Εντολές μου" (see opEntries' own comment in
 * war-room.php). Dismissing the popup (ackReportOutcomeSeen()) is what stops
 * it coming back.
 */
function loadMyUnseenReportOutcomes(int $missionId, int $userId): array {
    $out = [];
    foreach (dbFetchAll(
        "SELECT id, shortage_type, severity, not_resolved_at, outcome_note
         FROM mission_shortage_reports
         WHERE mission_id = ? AND reporter_id = ? AND outcome_seen_at IS NULL
           AND (resolved_at IS NOT NULL OR not_resolved_at IS NOT NULL)
         ORDER BY COALESCE(resolved_at, not_resolved_at)",
        [$missionId, $userId]
    ) as $row) {
        $out[] = [
            'kind' => 'shortage', 'id' => (int) $row['id'],
            'state' => $row['not_resolved_at'] ? 'not_resolved' : 'resolved',
            'title' => shortageTypeLabel($row['shortage_type']) . ' · ' . shortageSeverityLabel($row['severity']),
            'outcome' => null,
            'note' => trim((string) $row['outcome_note']),
        ];
    }
    foreach (dbFetchAll(
        "SELECT id, incident_type, severity, outcome, outcome_location, outcome_note
         FROM mission_incidents
         WHERE mission_id = ? AND reporter_id = ? AND outcome_seen_at IS NULL AND resolved_at IS NOT NULL
         ORDER BY resolved_at",
        [$missionId, $userId]
    ) as $row) {
        $out[] = [
            'kind' => 'incident', 'id' => (int) $row['id'], 'state' => 'resolved',
            'title' => incidentTypeLabel($row['incident_type']) . ' · ' . incidentSeverityLabel($row['severity']),
            'outcome' => $row['outcome'] ? incidentOutcomeText($row) : null,
            'note' => trim((string) $row['outcome_note']),
        ];
    }
    return $out;
}

/**
 * The popup dismissed, for good: resolving/not-resolving a report again is
 * not possible (both actions above are gated on resolved_at/not_resolved_at
 * already being NULL), so one ack per report is all there ever is. $userId
 * must be the reporter — nobody else's dismissal should silence it for them.
 */
function ackReportOutcomeSeen(string $kind, int $reportId, int $userId): bool {
    $table = $kind === 'incident' ? 'mission_incidents' : 'mission_shortage_reports';
    return dbExecute(
        "UPDATE $table SET outcome_seen_at = NOW() WHERE id = ? AND reporter_id = ? AND outcome_seen_at IS NULL",
        [$reportId, $userId]
    ) > 0;
}

function loadMyReportsForMission(int $missionId, int $userId, int $limit = 15): array {
    $limit = max(1, $limit);
    $out = ['shortage' => [], 'incident' => []];
    foreach (dbFetchAll(
        "SELECT id, title, shortage_type, severity, created_at, acknowledged_at, resolved_at, not_resolved_at, outcome_note
         FROM mission_shortage_reports WHERE mission_id = ? AND reporter_id = ?
         ORDER BY created_at DESC, id DESC LIMIT $limit",
        [$missionId, $userId]
    ) as $row) {
        [$state, $answeredAt] = reportAnswerState($row['acknowledged_at'], $row['resolved_at'], $row['not_resolved_at']);
        $out['shortage'][] = [
            'id' => (int) $row['id'], 'title' => $row['title'],
            'sub' => shortageTypeLabel($row['shortage_type']) . ' · ' . shortageSeverityLabel($row['severity']),
            'created_at' => $row['created_at'], 'state' => $state, 'answered_at' => $answeredAt,
            'outcome' => null, 'note' => trim((string) $row['outcome_note']),
        ];
    }
    foreach (dbFetchAll(
        "SELECT id, incident_type, severity, created_at, acknowledged_at, resolved_at, outcome, outcome_location, outcome_note
         FROM mission_incidents WHERE mission_id = ? AND reporter_id = ?
         ORDER BY created_at DESC, id DESC LIMIT $limit",
        [$missionId, $userId]
    ) as $row) {
        [$state, $answeredAt] = reportAnswerState($row['acknowledged_at'], $row['resolved_at'], null);
        $out['incident'][] = [
            'id' => (int) $row['id'], 'title' => incidentTypeLabel($row['incident_type']),
            'sub' => incidentSeverityLabel($row['severity']),
            'created_at' => $row['created_at'], 'state' => $state, 'answered_at' => $answeredAt,
            'outcome' => $row['outcome'] ? incidentOutcomeText($row) : null, 'note' => trim((string) $row['outcome_note']),
        ];
    }
    return $out;
}

/** The list for one kind, as the markup that sits under that kind's report form. */
function renderMyReports(array $rows, string $kind): string {
    $html = '<div class="wr-my-reports border-top mt-3 pt-2"><div class="small fw-bold mb-1"><i class="bi bi-clock-history me-1"></i>'
        . h(t('myreports.title')) . ($rows ? ' <span class="badge bg-secondary">' . count($rows) . '</span>' : '') . '</div>';
    if (!$rows) {
        return $html . '<div class="small text-muted">' . h(t($kind === 'incident' ? 'myreports.empty_incident' : 'myreports.empty_shortage')) . '</div></div>';
    }
    $badge = ['sent' => 'bg-secondary', 'seen' => 'bg-info text-dark', 'resolved' => 'bg-success', 'not_resolved' => 'bg-danger'];
    $label = [
        'sent' => t('myreports.sent'), 'seen' => t('myreports.seen'),
        'resolved' => t($kind === 'incident' ? 'myreports.closed' : 'myreports.resolved'), 'not_resolved' => t('myreports.not_resolved'),
    ];
    foreach ($rows as $r) {
        $html .= '<div class="border rounded p-2 mb-1 small" data-my-report="' . h($kind) . '-' . (int) $r['id'] . '">'
            . '<div class="d-flex justify-content-between align-items-start gap-2"><div><strong>' . h($r['title']) . '</strong>'
            . ($r['sub'] !== '' ? ' <span class="text-muted">· ' . h($r['sub']) . '</span>' : '') . '</div>'
            . '<span class="badge ' . $badge[$r['state']] . ' flex-shrink-0">' . h($label[$r['state']]) . '</span></div>'
            . '<div class="text-muted" style="font-size:.75rem;">' . h(t('myreports.sent_at', ['time' => date('d/m H:i', strtotime($r['created_at']))]))
            . ($r['answered_at'] ? ' · ' . h($label[$r['state']]) . ' ' . h(date('d/m H:i', strtotime($r['answered_at']))) : '') . '</div>';
        if ($r['outcome'] !== null) {
            $html .= '<div class="mt-1"><span class="text-muted">' . h(t('myreports.outcome')) . '</span> ' . h($r['outcome']) . '</div>';
        }
        if ($r['note'] !== '') {
            // Free text, shown exactly as command typed it.
            $html .= '<div class="mt-1 p-1 rounded bg-light border-start border-3 border-' . ($r['state'] === 'not_resolved' ? 'danger' : 'success') . '"><span class="text-muted">'
                . h(t('myreports.comment')) . '</span> ' . nl2br(h($r['note'])) . '</div>';
        }
        $html .= '</div>';
    }
    return $html . '</div>';
}

/** The page's copy of one list, wrapped so the poll can swap it (applyLiveFragments()). */
function renderMyReportsFragment(int $missionId, int $userId, string $kind): string {
    $mine = loadMyReportsForMission($missionId, $userId);
    return warRoomLiveFragment(MY_REPORTS_FRAGMENT_KEYS[$kind], renderMyReports($mine[$kind], $kind));
}

/** The poll's copy of both lists: {fragmentKey: {sig, html}}. */
function buildMyReportsFragments(int $missionId, int $userId): array {
    $mine = loadMyReportsForMission($missionId, $userId);
    $out = [];
    foreach (MY_REPORTS_FRAGMENT_KEYS as $kind => $key) {
        $out[$key] = warRoomLiveFragmentPayload(renderMyReports($mine[$kind], $kind));
    }
    return $out;
}

/**
 * Every shift of the mission with its approved / pending head counts.
 */
function loadMissionShiftsWithCounts(int $missionId): array {
    return dbFetchAll(
        "SELECT s.*, COUNT(CASE WHEN pr.status = '" . PARTICIPATION_APPROVED . "' THEN 1 END) AS approved_count,
                COUNT(CASE WHEN pr.status = '" . PARTICIPATION_PENDING . "' THEN 1 END) AS pending_count
         FROM shifts s
         LEFT JOIN participation_requests pr ON pr.shift_id = s.id
         WHERE s.mission_id = ?
         GROUP BY s.id
         ORDER BY s.start_time",
        [$missionId]
    );
}

/**
 * The rows of the «Βάρδιες» card.
 */
function renderMissionShiftRows(array $shifts): string {
    ob_start();
    foreach ($shifts as $shift) {
        ?><div class="list-group-item"><strong><?= formatDateTime($shift['start_time']) ?></strong><br><small class="text-muted"><?= t('hero.until') ?> <?= date('H:i', strtotime($shift['end_time'])) ?> · <?= (int) $shift['approved_count'] ?>/<?= (int) $shift['max_volunteers'] ?> <?= t('shifts.approved_count_suffix') ?></small></div>
        <?php
    }
    return (string) ob_get_clean();
}

/**
 * The people who registered through the mission's visitor QR code: those still
 * waiting for a tag, those already classified, and the tags on offer. The tags
 * are only read when somebody is waiting, since they are the only thing that
 * needs them.
 *
 * @return array{tags: array, pending: array, active: array}
 */
function loadMissionVisitorsForCard(int $missionId): array {
    $pending = dbFetchAll(
        "SELECT id, name, phone, created_at FROM users
         WHERE is_mission_visitor = 1 AND mission_visitor_mission_id = ? AND is_active = 1 AND mission_visitor_tag_id IS NULL
         ORDER BY created_at",
        [$missionId]
    );
    $active = dbFetchAll(
        "SELECT u.id, u.name, u.phone, mvt.label AS tag_label, mvt.color AS tag_color
         FROM users u JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         WHERE u.is_mission_visitor = 1 AND u.mission_visitor_mission_id = ? AND u.is_active = 1
         ORDER BY u.name",
        [$missionId]
    );
    $tags = $pending
        ? dbFetchAll("SELECT id, label, color, icon FROM mission_visitor_tags WHERE is_active = 1 ORDER BY sort_order")
        : [];
    return ['tags' => $tags, 'pending' => $pending, 'active' => $active];
}

/**
 * The «σε αναμονή» and «ενεργοί» lists of the visitors card.
 */
function renderMissionVisitorLists(array $pendingVisitors, array $activeVisitors, array $visitorTags): string {
    ob_start();
    ?>
                <h6 class="small fw-semibold text-uppercase text-muted"<?= empty($pendingVisitors) ? '' : ' data-visitor-pending="' . count($pendingVisitors) . '"' ?>><?= t('visitor.pending_title') ?></h6>
                <?php if (empty($pendingVisitors)): ?>
                <p class="text-muted small mb-3"><?= t('visitor.pending_empty') ?></p>
                <?php else: ?>
                <?php foreach ($pendingVisitors as $pv): ?>
                <div class="border rounded p-2 mb-2">
                    <div class="fw-semibold small"><?= h($pv['name']) ?></div>
                    <div class="text-muted small mb-2"><?= h($pv['phone']) ?></div>
                    <div class="d-flex flex-wrap gap-1">
                        <?php foreach ($visitorTags as $tag): ?>
                        <form method="post">
                            <?= csrfField() ?><input type="hidden" name="action" value="classify_visitor">
                            <input type="hidden" name="user_id" value="<?= (int) $pv['id'] ?>">
                            <input type="hidden" name="tag_id" value="<?= (int) $tag['id'] ?>">
                            <button type="submit" class="btn btn-sm" style="background-color:<?= h($tag['color']) ?>;color:#fff;"><i class="bi <?= h($tag['icon']) ?> me-1"></i><?= h($tag['label']) ?></button>
                        </form>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>

                <h6 class="small fw-semibold text-uppercase text-muted mt-3"><?= t('visitor.active_title') ?></h6>
                <?php if (empty($activeVisitors)): ?>
                <p class="text-muted small mb-0"><?= t('visitor.active_empty') ?></p>
                <?php else: ?>
                <?php foreach ($activeVisitors as $av): ?>
                <div class="d-flex align-items-center justify-content-between border rounded p-2 mb-2">
                    <div class="min-width-0">
                        <div class="fw-semibold small"><?= h($av['name']) ?></div>
                        <span class="badge" style="background-color:<?= h($av['tag_color']) ?>;"><?= h($av['tag_label']) ?></span>
                    </div>
                    <form method="post" onsubmit="return confirm('<?= h(addslashes(t('visitor.remove_confirm', ['name' => $av['name']]))) ?>')">
                        <?= csrfField() ?><input type="hidden" name="action" value="remove_visitor">
                        <input type="hidden" name="user_id" value="<?= (int) $av['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" title="<?= h(t('visitor.remove_btn_title')) ?>"><i class="bi bi-person-dash"></i></button>
                    </form>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
    <?php
    return (string) ob_get_clean();
}

/**
 * What still stands open when the mission is closed: the warning box with one
 * line per open incident / shortage / SOS, and the «Κλείσιμο αποστολής» form
 * whose confirm() repeats the same lines.
 *
 * Closing is the only door out of the Action Room: every "Είδα"/"Λύθηκε" button
 * for these items lives exclusively behind war-room.php, which hard-redirects
 * away the instant the mission is no longer OPEN, with no exception for admins
 * and no other page that can act on those rows afterward. So the warning names
 * the real items, not just a count, and the confirm text is kept as raw text
 * (confirm() has no HTML to interpret) in a data attribute that h() escapes -
 * one source, correct escaping at each of its two output contexts.
 */
function renderMissionClosePanel(array $incidents, array $shortageReports, array $sosAlerts): string {
    $openItemsCount = count($incidents) + count($shortageReports) + count($sosAlerts);
    $openItemsLines = [];
    foreach ($incidents as $inc) {
        $who = $inc['is_unknown_patient'] ? t('incident.unknown_patient_label') : ($inc['patient_name'] ?: t('incident.unknown_patient_label'));
        $openItemsLines[] = $inc['type_label'] . ' — ' . $who . ' (' . $inc['team_label'] . ')';
    }
    foreach ($shortageReports as $sr) {
        $openItemsLines[] = $sr['type_label'] . ': ' . $sr['title'] . ' (' . $sr['team_label'] . ')';
    }
    foreach ($sosAlerts as $sos) {
        $openItemsLines[] = 'SOS — ' . $sos['user_name'] . ' (' . $sos['team_label'] . ')';
    }
    $warning = t('admin.close_open_items_warning', [
        'incidents' => count($incidents), 'shortages' => count($shortageReports), 'sos' => count($sosAlerts),
    ]);
    $closeConfirmMsg = t('admin.close_confirm');
    if ($openItemsCount > 0) {
        $closeConfirmMsg = $warning . "\n" . implode("\n", array_map(fn($l) => '- ' . $l, $openItemsLines)) . "\n\n" . $closeConfirmMsg;
    }
    ob_start();
    ?>
                <?php if ($openItemsCount > 0): ?>
                <div class="alert alert-warning small py-2 px-2 mb-2">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i><?= $warning ?>
                    <ul class="mb-0 mt-1 ps-3">
                        <?php foreach ($openItemsLines as $line): ?>
                        <li><?= h($line) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                <form method="post" data-confirm="<?= h($closeConfirmMsg) ?>" onsubmit="return confirm(this.dataset.confirm)">
                    <?= csrfField() ?><input type="hidden" name="action" value="close_mission">
                    <button class="btn btn-danger w-100"><i class="bi bi-x-octagon-fill me-1"></i><?= t('admin.close_btn') ?></button>
                </form>
    <?php
    return (string) ob_get_clean();
}

/**
 * Gives every team of a special mission its briefing link token.
 *
 * A team created before its mission was flagged special (or before the feature
 * existed) has a NULL briefing_token, and so does every team made from the
 * Action Room itself, which never sets one. The token used to be filled in only
 * when the whole page loaded, so a team created while an admin already had the
 * page open would have shown a link ending in an empty `?token=` until they
 * reloaded - not tolerable now that the briefing card redraws on the poll.
 * Mirrors shift-view.php's own lazy QR-token generation idiom.
 *
 * The UPDATE only fills a gap: two admins' polls can notice the same missing
 * token in the same second, and the one that loses must adopt the winner's
 * token rather than overwrite it (the winner may already have copied the link).
 * Keys of $teams are kept, so it takes the page's id-keyed list and the poll's
 * plain list alike.
 */
function ensureTeamBriefingTokens(array $teams): array {
    foreach ($teams as $key => $team) {
        if (!empty($team['briefing_token'])) {
            continue;
        }
        $teamId = (int) $team['id'];
        $token = bin2hex(random_bytes(32));
        $filled = dbExecute(
            "UPDATE mission_teams SET briefing_token = ? WHERE id = ? AND (briefing_token IS NULL OR briefing_token = '')",
            [$token, $teamId]
        );
        $teams[$key]['briefing_token'] = $filled
            ? $token
            : (string) dbFetchValue("SELECT briefing_token FROM mission_teams WHERE id = ?", [$teamId]);
    }
    return $teams;
}

/**
 * The per-team link list of the briefing card: a badge, the read-only link and
 * a copy button. The copy button is wired by one delegated listener in
 * war-room.php, because this markup is replaced on the poll.
 */
function renderBriefingTeamLinks(array $teams): string {
    ob_start();
    ?>
                <?php if (empty($teams)): ?>
                <p class="small text-muted mb-0"><?= t('briefing.no_teams_yet') ?></p>
                <?php else: ?>
                <?php foreach ($teams as $team): [$briefBg, $briefFg] = teamBadgeColors($team['color']); $briefUrl = rtrim(BASE_URL, '/') . '/briefing-view.php?token=' . urlencode($team['briefing_token'] ?? ''); ?>
                <div class="d-flex align-items-center gap-2 mb-2">
                    <span class="badge" style="background:<?= h($briefBg) ?>;color:<?= h($briefFg) ?>;white-space:nowrap;"><?= h(teamLabel($team['codename'], $team['team_number'])) ?></span>
                    <input type="text" class="form-control form-control-sm wr-briefing-link" readonly value="<?= h($briefUrl) ?>" onclick="this.select()">
                    <button type="button" class="btn btn-sm btn-outline-secondary wr-briefing-copy-btn" data-copy-text="<?= h($briefUrl) ?>" title="<?= t('briefing.copy_btn') ?>"><i class="bi bi-clipboard"></i></button>
                </div>
                <?php endforeach; ?>
                <?php endif; ?>
    <?php
    return (string) ob_get_clean();
}

/**
 * The poll's `liveFragments` key for command staff (a volunteer's page has none
 * of these cards, so for them the key is null). Two fragments exist only while
 * their card shows a list: the visitors one needs a visitor link (with none the
 * card shows the «Ενεργοποίηση» button instead), and the briefing one needs a
 * special mission, passed as its teams (null = no briefing card on the page).
 */
function buildCommandLiveFragments(int $missionId, bool $visitorsEnabled, array $incidents, array $shortageReports, array $sosAlerts, ?array $briefingTeams = null): array {
    $fragments = [
        'missionClose' => warRoomLiveFragmentPayload(renderMissionClosePanel($incidents, $shortageReports, $sosAlerts)),
        'missionShifts' => warRoomLiveFragmentPayload(renderMissionShiftRows(loadMissionShiftsWithCounts($missionId))),
    ];
    if ($visitorsEnabled) {
        $visitors = loadMissionVisitorsForCard($missionId);
        $fragments['missionVisitors'] = warRoomLiveFragmentPayload(
            renderMissionVisitorLists($visitors['pending'], $visitors['active'], $visitors['tags'])
        );
    }
    if ($briefingTeams !== null) {
        $fragments['missionBriefing'] = warRoomLiveFragmentPayload(renderBriefingTeamLinks($briefingTeams));
    }
    return $fragments;
}

/**
 * Who is on the roster, as one short fingerprint (v3.395.0).
 *
 * The roster card is not a card on its own: the same approved participations
 * feed the eight recipient lists, the route composer's picker and the team
 * forms, all rendered by PHP at page load. Redrawing only the roster card when
 * somebody is approved would leave the person visible but impossible to send an
 * order to, so a change in this fingerprint reloads the page instead, through
 * the same soft reload a GPS switch already uses (reloadForGpsChange()).
 *
 * It covers exactly what the roster card lists: one entry per approved
 * participation, with its shift, so an approval, a withdrawal and a move to
 * another shift all change it. It deliberately does NOT contain anything that
 * moves on its own (pings, presence, status), which the poll already redraws in
 * place - a fingerprint that moved with those would reload the page every few
 * seconds. The page and the poll both call this one function, so on an
 * unchanged roster they cannot disagree.
 */
function missionRosterSignature(int $missionId): string {
    $rows = dbFetchAll(
        "SELECT pr.id AS pr_id, pr.shift_id
         FROM participation_requests pr
         JOIN users u ON u.id = pr.volunteer_id
         JOIN shifts s ON s.id = pr.shift_id
         WHERE s.mission_id = ? AND pr.status = ?
         ORDER BY pr.id",
        [$missionId, PARTICIPATION_APPROVED]
    );
    return substr(md5(implode(',', array_map(fn($r) => $r['pr_id'] . ':' . $r['shift_id'], $rows))), 0, 12);
}

/**
 * How many messages every chat room of a mission holds: ['general' => ['n' => 4], '137' => ['n' => 2], ...],
 * the general room under 'general' and a team's room under its team id. Rooms with no message are absent.
 *
 * For the admin console's unread counter. An admin sees every room, but the chat card only ever fetches the
 * one that is open (and polling the others from here is exactly the burst of requests mission-chat.php's
 * session-lock comment warns about), so this rides the 5-second poll instead: one GROUP BY over the
 * (mission_id, team_id, id) index. A COUNT and not a last-seen id because the client works out what is new
 * by comparing it with the count it saw when it last looked at that room.
 */
function loadChatRoomSummary(int $missionId): array {
    $rooms = [];
    foreach (dbFetchAll("SELECT team_id, COUNT(*) AS n FROM mission_chat_messages WHERE mission_id = ? GROUP BY team_id", [$missionId]) as $row) {
        $rooms[$row['team_id'] === null ? 'general' : (string) (int) $row['team_id']] = ['n' => (int) $row['n']];
    }
    return $rooms;
}

/**
 * The team rooms of a mission this person may read besides the general room: command staff every team, anyone
 * else the team they are on right now (the first one, as $chatTeams in war-room.php and the room tabs pick it).
 * mission-chat.php enforces the same rule on the room itself, so a room named here is always one it will serve.
 *
 * $teams is loadMissionTeamsForMission()'s list; each team carries 'id' and 'members' => [['user_id' => ...]].
 */
function chatRoomTeamIdsFor(array $teams, int $userId, bool $canManage): array {
    $ids = [];
    foreach ($teams as $team) {
        if ($canManage) {
            $ids[] = (int) $team['id'];
            continue;
        }
        foreach ($team['members'] as $member) {
            if ((int) $member['user_id'] === $userId) {
                return [(int) $team['id']];
            }
        }
    }
    return $ids;
}

/**
 * The war-room poll's chat_after parameter: the newest message id the phone has already counted in each room it
 * is not looking at, as "general:120,141:300". Anything that does not look like that is dropped, and so is
 * everything past 40 entries (a mission does not have more rooms than that), so a hand-made URL costs nothing.
 *
 * @return array<string,int> room key ('general' or a team id) => message id
 */
function parseChatCursors(?string $raw): array {
    $cursors = [];
    foreach (array_slice(explode(',', (string) $raw), 0, 40) as $part) {
        if (preg_match('/^(general|\d{1,10}):(\d{1,12})$/', trim($part), $m)) {
            $cursors[$m[1]] = (int) $m[2];
        }
    }
    return $cursors;
}

/**
 * Where each chat room a person can read stands, for the unread badges on their phone:
 * ['general' => ['last' => 120, 'new' => 2], '141' => ['last' => 300], ...].
 *
 * 'last' is the id of the room's newest message. 'new' is how many messages are newer than the cursor the phone
 * sent for that room, and is only there when there is at least one. A room with no message is absent.
 *
 * This replaces one mission-chat.php request per room every five seconds (each a full PHP request with its own
 * headers and, on the live hosts, its own TLS connection - 3.8 KB on the air to be told "nothing") with one
 * GROUP BY over the (mission_id, team_id, id) index inside the poll the phone makes anyway. An id and not a
 * count, so a message deleted in a room cannot make the next one go unnoticed.
 *
 * @param int[] $teamIds        team rooms the person may read, see chatRoomTeamIdsFor()
 * @param array<string,int> $cursors  see parseChatCursors(); rooms without one only get 'last'
 */
function loadChatRoomUnread(int $missionId, array $teamIds, array $cursors): array {
    $teamIds = array_values(array_unique(array_map('intval', $teamIds)));
    $where = 'mission_id = ? AND (team_id IS NULL';
    $params = [$missionId];
    if ($teamIds) {
        $where .= ' OR team_id IN (' . implode(',', array_fill(0, count($teamIds), '?')) . ')';
        array_push($params, ...$teamIds);
    }
    $where .= ')';

    $rooms = [];
    foreach (dbFetchAll("SELECT team_id, MAX(id) AS last_id FROM mission_chat_messages WHERE {$where} GROUP BY team_id", $params) as $row) {
        $key = $row['team_id'] === null ? 'general' : (string) (int) $row['team_id'];
        $room = ['last' => (int) $row['last_id']];
        if (isset($cursors[$key]) && $room['last'] > $cursors[$key]) {
            $room['new'] = (int) dbFetchValue(
                $row['team_id'] === null
                    ? "SELECT COUNT(*) FROM mission_chat_messages WHERE mission_id = ? AND team_id IS NULL AND id > ?"
                    : "SELECT COUNT(*) FROM mission_chat_messages WHERE mission_id = ? AND team_id = ? AND id > ?",
                $row['team_id'] === null
                    ? [$missionId, $cursors[$key]]
                    : [$missionId, (int) $row['team_id'], $cursors[$key]]
            );
        }
        $rooms[$key] = $room;
    }
    return $rooms;
}

/**
 * Whether the war-room page sends a lighter script: the full-line // comments of its two big inline scripts left
 * out and, for a viewer who reads the default language, the translation table sent once instead of twice
 * (setting war_room_light_script, on unless it is '0'). ?rawjs=1 turns it off for one request - the page then is
 * exactly what it was before this existed, to read the script as written or to compare the two.
 */
function wrLightScriptEnabled(): bool {
    return wrLightScriptDecision((string) getSetting('war_room_light_script', '1'), !empty($_GET['rawjs']));
}

/** The rule itself, apart from where its two inputs come from: off for the setting '0' and for a request that asks for the raw script. */
function wrLightScriptDecision(string $setting, bool $rawRequested): bool {
    return !$rawRequested && $setting !== '0';
}

/**
 * Output-buffer callback for the war-room page's inline scripts (ob_start('wrStripJsLineComments') ...
 * ob_end_flush()): leaves out every line that holds nothing but a // comment. The comments stay in the source,
 * where they explain the code; they were 22% of the bytes of the script and about a third of what it compresses to.
 *
 * It works on lines, not on the language, so every doubt must end in KEEPING the line (the script means the same
 * with or without its comments, but a dropped line that was not a comment is a broken page):
 *  - a line inside a template literal is text, not a comment: lines are kept while an odd number of unescaped
 *    backticks has been seen on the lines kept so far (a stray backtick in a string or in a trailing comment can only
 *    keep more);
 *  - the line after one that ends with a backslash continues a string (or a template): kept;
 *  - a line that holds the end of a block comment may close one that began above: kept.
 * Only a // that opens the line (after spaces or tabs) counts. A trailing comment, a URL inside a string and a line
 * with code before the // are untouched. Bytes, not characters (no /u: the page has text that is not valid UTF-8).
 * A buffer without any // in it, and any failure, come back unchanged.
 */
function wrStripJsLineComments(string $js): string {
    if (strpos($js, '//') === false) {
        return $js;
    }
    try {
        $kept = [];
        $inTemplate = false;
        $continued = false;
        foreach (explode("\n", $js) as $line) {
            if (!$inTemplate && !$continued) {
                $t = ltrim($line, " \t");
                if (isset($t[1]) && $t[0] === '/' && $t[1] === '/' && strpos($t, '*/') === false) {
                    continue;
                }
            }
            $kept[] = $line;
            if (strpos($line, '`') !== false && (substr_count($line, '`') - substr_count($line, '\\`')) % 2 !== 0) {
                $inTemplate = !$inTemplate;
            }
            $continued = substr(rtrim($line, "\r"), -1) === '\\';
        }
        return implode("\n", $kept);
    } catch (\Throwable $e) {
        return $js;
    }
}

/**
 * Whether the war-room page asks for its translation tables as a file (war-room-js.php) instead of printing them in
 * its script. Setting war_room_external_js: '0' never (the default), '1' only in a browser that asked for it with
 * ?wrext=1 (the canary: one phone first, then everybody), '2' for everybody. ?rawjs=1 turns it off for one request, as
 * it does for the light script - the page then is exactly what it was before this existed.
 */
function wrExternalJsEnabled(): bool {
    return wrExternalJsDecision((string) getSetting('war_room_external_js', '0'), (string) ($_COOKIE['wr_ext_js'] ?? ''), !empty($_GET['rawjs']));
}

/** The rule itself, apart from where its three inputs come from. */
function wrExternalJsDecision(string $setting, string $canaryCookie, bool $rawRequested): bool {
    if ($rawRequested) {
        return false;
    }
    if ($setting === '2') {
        return true;
    }
    return $setting === '1' && $canaryCookie === '1';
}

/**
 * The canary switch: ?wrext=1 on the page's address asks for the external files in this browser for a year,
 * ?wrext=0 takes it back, anything else does nothing. It sends a cookie, so the page calls it before it prints
 * anything; $_COOKIE is updated too, so the same request already sees the answer.
 */
function wrExternalJsApplyCanary(): void {
    $asked = isset($_GET['wrext']) && is_string($_GET['wrext']) ? $_GET['wrext'] : '';
    if ($asked !== '0' && $asked !== '1') {
        return;
    }
    @setcookie('wr_ext_js', $asked, [
        'expires' => $asked === '1' ? time() + 31536000 : time() - 3600,
        'path' => '/',
        'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE['wr_ext_js'] = $asked;
}

/**
 * How slow the war-room page's polls may get while nothing changes, in milliseconds; 0 means never slower than the
 * 5 seconds they always were (the default). Settings > Action Room: war_room_poll_idle_max_seconds ('0' off, '10',
 * '15', '30') and war_room_poll_idle_staff ('1' = command staff slow down too; otherwise they stay on 5 seconds).
 * assets/js/war-room-poll-rhythm.js decides the rhythm below this ceiling; the page gets it as WR_BOOT.pollIdleMaxMs.
 */
function wrPollIdleMaxMs(bool $canManage): int {
    return wrPollIdleMaxMsDecision((string) getSetting('war_room_poll_idle_max_seconds', '0'), (string) getSetting('war_room_poll_idle_staff', '0'), $canManage);
}

/** The rule itself, apart from where its inputs come from. */
function wrPollIdleMaxMsDecision(string $capSeconds, string $staffToo, bool $canManage): int {
    if (!in_array($capSeconds, ['10', '15', '30'], true)) {
        return 0;
    }
    if ($canManage && $staffToo !== '1') {
        return 0;
    }
    return (int) $capSeconds * 1000;
}
