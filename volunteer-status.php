<?php
/**
 * VolunteerOps - Volunteer Field Status Endpoint
 * Εθελοντής ενημερώνει κατάσταση: Σε Κίνηση / Επί Τόπου / Χρειάζεται Βοήθεια.
 * AJAX POST only.
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

header('Content-Type: application/json');

if (!isPost()) {
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

// AJAX-safe CSRF check (verifyCsrf() redirects on failure which breaks fetch)
if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', (string) $_POST['csrf_token'])) {
    echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
    exit;
}

$userId  = getCurrentUserId();
$prId    = (int) post('pr_id');
$status  = post('status');

// Optional GPS (only ever sent alongside 'needs_help' — the SOS button) — same
// nullable-if-not-numeric idiom as mission-photo.php's optional lat/lng capture.
$latRaw = post('lat');
$lngRaw = post('lng');
$lat = ($latRaw !== '' && $latRaw !== null && is_numeric($latRaw)) ? (float) $latRaw : null;
$lng = ($lngRaw !== '' && $lngRaw !== null && is_numeric($lngRaw)) ? (float) $lngRaw : null;
// Out-of-range GPS (same bounds as ping-location.php) is treated as "no
// fix", not a reason to reject anything — an SOS in particular must never
// be blocked by a bad coordinate; it just goes out without a location.
if ($lat !== null && ($lat < -90 || $lat > 90)) { $lat = null; }
if ($lng !== null && ($lng < -180 || $lng > 180)) { $lng = null; }
if ($lat === 0.0 && $lng === 0.0) { $lat = null; $lng = null; }
// How good that fix is, in metres. An SOS pinned to ±300m from a Wi-Fi lookup
// sends a team to a very different place than one pinned to ±5m by GNSS, and
// until this was stored the two looked identical to the command post.
$accuracy = parseAccuracyMeters(post('accuracy'), $lng === null ? null : $lat);

// The War Room offline queue replays this endpoint, so a status change (and
// especially an SOS) that only reaches the server once signal returns must be
// recorded at the time the volunteer actually tapped it, not on arrival. Same
// rules and same plausibility window as mission-route.php — see
// resolveEventTimestamp() in includes/functions-warroom.php.
[$eventTs, $reportedAtTs] = resolveEventTimestamp();

$allowedStatuses = ['on_way', 'on_site', 'needs_help'];
if (!in_array($status, $allowedStatuses, true)) {
    echo json_encode(['ok' => false, 'error' => t('status.invalid_status')]);
    exit;
}

// Verify the PR belongs to this user and is APPROVED
$pr = dbFetchOne(
    "SELECT pr.id, pr.shift_id, m.title as mission_title, m.id as mission_id, m.responsible_user_id
     FROM participation_requests pr
     JOIN shifts s ON pr.shift_id = s.id
     JOIN missions m ON s.mission_id = m.id
     WHERE pr.id = ? AND pr.volunteer_id = ? AND pr.status = ?
       AND m.status = ? AND m.show_in_ops = 1 AND m.deleted_at IS NULL",
    [$prId, $userId, PARTICIPATION_APPROVED, STATUS_OPEN]
);

if (!$pr) {
    echo json_encode(['ok' => false, 'error' => t('status.request_not_found')]);
    exit;
}

// Everything from here is recordFieldStatus() (v3.522.0), shared with the
// same tap heard by radio (mesh-ingest.php field_status).
echo json_encode(recordFieldStatus($pr, (int) $userId, (string) (getCurrentUser()['name'] ?? ''), $status, $lat, $lng, $accuracy, $eventTs, $reportedAtTs));
