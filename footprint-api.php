<?php
/**
 * VolunteerOps - Footprint video, for the signed-in volunteer
 *
 *   GET  ?action=data          the numbers behind their video
 *   POST ?action=watched       stop the popup
 *   POST ?action=share_create  make (or refresh) their public link
 *   POST ?action=share_delete  take it down
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/footprint.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function footprintReply(array $body, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

$user = isLoggedIn() ? getCurrentUser() : null;
if (!$user) {
    footprintReply(['error' => 'Unauthorized'], 401);
}
$userId = (int) $user['id'];

// The system administrator can try it before anybody else sees it.
if (!isSystemAdmin() && !(footprintOnAir(footprintEnabled()) && footprintEligible($user))) {
    footprintReply(['error' => 'Δεν είναι διαθέσιμο.'], 403);
}

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$year = footprintYear();
// Out of season a link would be born dead, so none is offered (an admin preview).
$canShare = footprintSharingEnabled() && festiveInSeason(new DateTimeImmutable());
$pageUrl = static fn(string $token) => rtrim(BASE_URL, '/') . '/footprint-share.php?t=' . $token;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    if ($action !== 'data') {
        footprintReply(['error' => 'Unknown action'], 400);
    }
    // Counting takes a moment; do not hold up the dashboard's other requests behind the session.
    session_write_close();
    $token = $canShare ? footprintShareTokenOf($userId, $year) : null;
    footprintReply(['data' => footprintData($user, $year), 'shareUrl' => $token ? $pageUrl($token) : null]);
}

$sessionToken = $_SESSION['csrf_token'] ?? '';
if ($sessionToken === '' || !hash_equals($sessionToken, (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
    footprintReply(['error' => 'Invalid CSRF token'], 403);
}

if ($action === 'watched') {
    // A preview before the switch is on must not use up the real popup.
    if (footprintOnAir(footprintEnabled())) {
        footprintMarkWatched($userId, $year);
    }
    footprintReply(['ok' => true]);
}

if ($action === 'share_create') {
    if (!$canShare) {
        footprintReply(['error' => 'Η κοινοποίηση είναι κλειστή.'], 403);
    }
    $input = json_decode((string) file_get_contents('php://input'), true);
    $image = is_string($input['image'] ?? null) ? footprintCleanImage($input['image']) : null;
    // The numbers are counted here, never taken from the browser.
    $snapshot = footprintPublicSnapshot(footprintData($user, $year));
    $token = footprintShareSave($userId, $year, $snapshot, $image);
    logAudit('footprint_share_create', 'footprint_shares', $userId);
    footprintReply(['url' => $pageUrl($token)]);
}

if ($action === 'share_delete') {
    footprintShareDelete($userId, $year);
    logAudit('footprint_share_delete', 'footprint_shares', $userId);
    footprintReply(['ok' => true]);
}

footprintReply(['error' => 'Unknown action'], 400);
