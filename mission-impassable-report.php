<?php
/**
 * VolunteerOps - «Δεν περνιέται εδώ» (SAR phase 5b). A team reads the impassable shapes
 * and sends a report without a photo; one with a photo goes through mission-photo.php.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/functions-ring-area.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$userId = (int) getCurrentUserId();
$missionId = (int) (isPost() ? post('mission_id') : get('mission_id'));
$mission = dbFetchOne(
    "SELECT id, title, status, show_in_ops, responsible_user_id FROM missions WHERE id = ? AND deleted_at IS NULL",
    [$missionId]
);
if (!$mission || $mission['status'] !== STATUS_OPEN || empty($mission['show_in_ops'])) {
    echo json_encode(['ok' => false, 'error' => t('common.mission_not_found_or_inactive')]);
    exit;
}
$approved = (bool) dbFetchValue(
    "SELECT COUNT(*) FROM participation_requests pr JOIN shifts s ON s.id = pr.shift_id
     WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?",
    [$missionId, $userId, PARTICIPATION_APPROVED]
);
if (!$approved && !canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId)) {
    echo json_encode(['ok' => false, 'error' => t('common.no_access_action_room')]);
    exit;
}

if (isPost()) {
    if (!isValidCsrfToken($_SESSION['csrf_token'] ?? null, $_POST['csrf_token'] ?? null)) {
        // `csrf`: the offline queue keeps the report and sends it after a reload.
        echo json_encode(['ok' => false, 'csrf' => true, 'error' => t('common.invalid_request')]);
        exit;
    }
    $input = impassableReportInput((string) post('reason'), post('radius'), post('lat'), post('lng'));
    $made = $input ? createImpassableReport($mission, $userId, $input, null, (string) post('client_uuid'))
        : ['ok' => false, 'error' => t('common.invalid_request')];
    if (!$made['ok']) {
        echo json_encode($made);
        exit;
    }
}
echo json_encode(['ok' => true, 'shapes' => impassableShapesForUser($missionId, $userId)]);
