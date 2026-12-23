<?php
/**
 * VolunteerOps - The year's footprint video (v3.560.0)
 *
 * A rescuer's own year and the team's, played as a short video on the
 * dashboard. This file holds the rules: who gets it, where each number comes
 * from, how often the popup asks, and what a shared link gives away. The
 * drawing is assets/js/footprint.js.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/festive.php';

const FOOTPRINT_MAX_POPUPS = 3;

/** Εκπαιδευτική, Επανεκπαίδευση, Εκπαίδευση Σχολής: learning, not service. */
const FOOTPRINT_TRAINING_TYPES = [3, 6, 8];

/** The part of the world the video's map shows. */
const FOOTPRINT_MAP = ['lat' => [34.7, 35.8], 'lng' => [23.3, 26.5]];

function footprintEnabled(): bool
{
    return (string) getSetting('footprint_enabled', '0') === '1';
}

/**
 * Whose year the video is about: the one that ends with these holidays. It
 * turns over on 1 December, so 1-7 January still shows the year just gone.
 */
function footprintYear(?DateTimeInterface $now = null): int
{
    return festiveNewYear($now ?? new DateTimeImmutable()) - 1;
}

/**
 * Volunteers get the video in the same weeks as the decorations, 1 December to
 * 7 January, every year, once the admin has switched it on.
 */
function footprintOnAir(bool $enabled, ?DateTimeInterface $now = null): bool
{
    return $enabled && festiveInSeason($now ?? new DateTimeImmutable());
}

function footprintSharingEnabled(): bool
{
    return (string) getSetting('footprint_sharing', '1') === '1';
}

function footprintOrgName(): string
{
    $name = trim((string) getSetting('footprint_org', ''));
    return $name !== '' ? $name : 'ΕΠΙΔΡΑΣΙΣ';
}

/** Rescuers only: no trainees, external guests or one-mission visitors. */
function footprintEligible(?array $user): bool
{
    return $user !== null
        && !empty($user['id'])
        && (int) ($user['is_active'] ?? 0) === 1
        && empty($user['deleted_at'])
        && ($user['volunteer_type'] ?? VTYPE_RESCUER) === VTYPE_RESCUER
        && empty($user['is_external'])
        && empty($user['is_mission_visitor']);
}

function footprintOnMap(float $lat, float $lng): bool
{
    return $lat >= FOOTPRINT_MAP['lat'][0] && $lat <= FOOTPRINT_MAP['lat'][1]
        && $lng >= FOOTPRINT_MAP['lng'][0] && $lng <= FOOTPRINT_MAP['lng'][1];
}

/** One row per attended shift of the year, newest first. */
function footprintRows(int $year, ?int $userId = null): array
{
    $training = implode(',', FOOTPRINT_TRAINING_TYPES);
    $params = [PARTICIPATION_APPROVED, $year . '-01-01', ($year + 1) . '-01-01'];
    $who = '';
    if ($userId !== null) {
        $who = ' AND pr.volunteer_id = ?';
        $params[] = $userId;
    }

    return dbFetchAll(
        "SELECT pr.volunteer_id, m.id AS mission_id, m.title, m.latitude, m.longitude, s.start_time, mt.name AS type_name,
                CASE WHEN pr.actual_hours > 0 THEN pr.actual_hours
                     ELSE GREATEST(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time), 0) / 60 END AS hours,
                (pr.is_training = 1 OR m.is_training = 1 OR COALESCE(m.mission_type_id, 0) IN ($training)) AS is_training
           FROM participation_requests pr
           JOIN shifts s ON s.id = pr.shift_id
           JOIN missions m ON m.id = s.mission_id AND m.deleted_at IS NULL
           JOIN users u ON u.id = pr.volunteer_id AND u.is_external = 0 AND u.is_mission_visitor = 0
           LEFT JOIN mission_types mt ON mt.id = m.mission_type_id
          WHERE pr.status = ? AND pr.attended = 1 AND s.start_time >= ? AND s.start_time < ?$who
          ORDER BY s.start_time DESC",
        $params
    );
}

/** Turns attended shifts into the numbers the video shows. */
function footprintSummarise(array $rows): array
{
    $hours = 0.0;
    $drillHours = 0.0;
    $months = array_fill(0, 12, 0.0);
    $missions = $types = $drills = $nights = $weekends = $people = $points = [];

    foreach ($rows as $r) {
        $at = strtotime($r['start_time']);
        $h = max(0.0, (float) $r['hours']);
        $mission = (int) $r['mission_id'];
        $people[(int) $r['volunteer_id']] = true;

        // A night or a weekend given is given, whether it was a call or a drill.
        $hour = (int) date('G', $at);
        if ($hour >= 22 || $hour < 6) {
            $nights[date('Y-m-d', $at - 6 * 3600)] = true;
        }
        if ((int) date('N', $at) >= 6) {
            $weekends[date('o-W', $at)] = true;
        }

        if ((int) $r['is_training']) {
            $drills[$mission] = (string) $r['title'];
            $drillHours += $h;
            continue;
        }

        $hours += $h;
        $months[(int) date('n', $at) - 1] += $h;
        $missions[$mission] = true;
        $types[$r['type_name'] ?? 'Άλλες'][$mission] = true;
        if ($r['latitude'] !== null && $r['longitude'] !== null
            && footprintOnMap((float) $r['latitude'], (float) $r['longitude'])) {
            $points[$mission] = [round((float) $r['longitude'], 4), round((float) $r['latitude'], 4)];
        }
    }

    $counts = array_map('count', $types);
    arsort($counts);
    $kinds = [];
    foreach (array_slice($counts, 0, 3, true) as $name => $count) {
        $kinds[] = [(string) $name, $count];
    }
    $rest = array_sum(array_slice($counts, 3));
    if ($rest > 0) {
        $kinds[] = ['Λοιπές', $rest];
    }

    return [
        'hours'       => round($hours, 1),
        'months'      => array_map(static fn($m) => round($m, 1), $months),
        'missions'    => count($missions),
        'kinds'       => $kinds,
        'nights'      => count($nights),
        'weekends'    => count($weekends),
        'drills'      => count($drills),
        'drillHours'  => round($drillHours, 1),
        'courses'     => array_slice(array_values($drills), 0, 4),
        'moreCourses' => max(0, count($drills) - 4),
        'people'      => count($people),
        'points'      => array_values($points),
    ];
}

/** Where the volunteer's phone went during shifts, thinned to what a small map can show. */
function footprintTracks(int $userId, int $year): array
{
    $pings = dbFetchAll(
        'SELECT shift_id, lat, lng FROM volunteer_pings
          WHERE user_id = ? AND created_at >= ? AND created_at < ?
          ORDER BY shift_id DESC, created_at, id',
        [$userId, $year . '-01-01', ($year + 1) . '-01-01']
    );

    $byShift = [];
    foreach ($pings as $p) {
        if (footprintOnMap((float) $p['lat'], (float) $p['lng'])) {
            $byShift[(int) $p['shift_id']][] = [round((float) $p['lng'], 4), round((float) $p['lat'], 4)];
        }
    }

    $tracks = [];
    foreach ($byShift as $track) {
        if (count($track) < 2) {
            continue;
        }
        $step = max(1, (int) ceil(count($track) / 60));
        $thin = [];
        for ($i = 0; $i < count($track); $i += $step) {
            $thin[] = $track[$i];
        }
        $tracks[] = $thin;
        if (count($tracks) === 40) {
            break;
        }
    }
    return $tracks;
}

function footprintPersonal(int $userId, int $year): array
{
    $me = footprintSummarise(footprintRows($year, $userId));
    unset($me['people']);
    $me['certs'] = (int) dbFetchValue(
        'SELECT COUNT(*) FROM volunteer_certificates WHERE user_id = ? AND issue_date >= ? AND issue_date < ?',
        [$userId, $year . '-01-01', ($year + 1) . '-01-01']
    );
    $me['tracks'] = footprintTracks($userId, $year);
    return $me;
}

function footprintTeam(int $year): array
{
    $all = footprintSummarise(footprintRows($year));
    return array_intersect_key($all, array_flip(['hours', 'missions', 'people', 'kinds', 'drills', 'drillHours']));
}

/** First word of the full name, as the dashboard greeting does it. */
function footprintFirstName(string $name): string
{
    return explode(' ', trim($name))[0];
}

/** Everything one volunteer's video needs. */
function footprintData(array $user, int $year): array
{
    return [
        'year' => $year,
        'name' => footprintFirstName((string) $user['name']),
        'org'  => footprintOrgName(),
        'me'   => footprintPersonal((int) $user['id'], $year),
        'team' => footprintTeam($year),
    ];
}

/** What a public link may show: no GPS tracks, places rounded to about 10 km. */
function footprintPublicSnapshot(array $data): array
{
    $data['me']['tracks'] = [];
    $data['me']['points'] = array_map(
        static fn($p) => [round($p[0], 1), round($p[1], 1)],
        $data['me']['points'] ?? []
    );
    return $data;
}

/**
 * Says yes at most once per login, three times in all, and never again once
 * the video has been watched. A yes is counted as it is given.
 */
function footprintClaimPopup(int $userId, int $year, array &$session): bool
{
    $key = 'footprint_popup_' . $year;
    if (!empty($session[$key])) {
        return false;
    }
    $state = dbFetchOne('SELECT popup_count, watched_at FROM footprint_state WHERE user_id = ? AND `year` = ?', [$userId, $year]);
    if ($state && ($state['watched_at'] !== null || (int) $state['popup_count'] >= FOOTPRINT_MAX_POPUPS)) {
        return false;
    }
    dbExecute(
        'INSERT INTO footprint_state (user_id, `year`, popup_count) VALUES (?, ?, 1)
         ON DUPLICATE KEY UPDATE popup_count = popup_count + 1',
        [$userId, $year]
    );
    $session[$key] = true;
    return true;
}

function footprintMarkWatched(int $userId, int $year): void
{
    dbExecute(
        'INSERT INTO footprint_state (user_id, `year`, watched_at) VALUES (?, ?, NOW())
         ON DUPLICATE KEY UPDATE watched_at = COALESCE(watched_at, NOW())',
        [$userId, $year]
    );
}

function footprintShareTokenOf(int $userId, int $year): ?string
{
    $token = dbFetchValue('SELECT token FROM footprint_shares WHERE user_id = ? AND `year` = ?', [$userId, $year]);
    return $token ? (string) $token : null;
}

/** Creates the volunteer's public copy, or refreshes it under the same address. */
function footprintShareSave(int $userId, int $year, array $snapshot, ?string $jpeg): string
{
    dbExecute(
        'INSERT INTO footprint_shares (user_id, `year`, token, data, image) VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE data = VALUES(data), image = VALUES(image)',
        [$userId, $year, bin2hex(random_bytes(16)), json_encode($snapshot, JSON_UNESCAPED_UNICODE), $jpeg]
    );
    return (string) footprintShareTokenOf($userId, $year);
}

/** The shared copy behind a token, while it may still be seen. */
function footprintShareFind(string $token, bool $sharingOn, ?DateTimeInterface $now = null): ?array
{
    $now = $now ?? new DateTimeImmutable();
    // A link plays while its own year's holidays last, then goes with the video.
    if (!$sharingOn || !festiveInSeason($now) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $row = dbFetchOne(
        'SELECT f.data, f.image, f.`year` FROM footprint_shares f
           JOIN users u ON u.id = f.user_id AND u.is_active = 1 AND u.deleted_at IS NULL
          WHERE f.token = ? AND f.`year` = ?',
        [$token, footprintYear($now)]
    );
    $data = $row ? json_decode((string) $row['data'], true) : null;
    return is_array($data) ? ['data' => $data, 'image' => $row['image'], 'year' => (int) $row['year']] : null;
}

function footprintShareDelete(int $userId, int $year): void
{
    dbExecute('DELETE FROM footprint_shares WHERE user_id = ? AND `year` = ?', [$userId, $year]);
}

/**
 * The preview picture the browser drew. It will be shown on a public page, so
 * only a JPEG of the card's size gets through, and it is re-encoded.
 */
function footprintCleanImage(string $dataUrl): ?string
{
    $prefix = 'data:image/jpeg;base64,';
    if (!str_starts_with($dataUrl, $prefix) || strlen($dataUrl) > 2000000 || !function_exists('imagecreatefromstring')) {
        return null;
    }
    $raw = base64_decode(substr($dataUrl, strlen($prefix)), true);
    $size = $raw ? @getimagesizefromstring($raw) : false;
    if (!$size || $size[0] !== 1200 || $size[1] !== 630 || $size[2] !== IMAGETYPE_JPEG) {
        return null;
    }
    $image = @imagecreatefromstring($raw);
    if (!$image) {
        return null;
    }
    ob_start();
    imagejpeg($image, null, 85);
    return (string) ob_get_clean();
}
