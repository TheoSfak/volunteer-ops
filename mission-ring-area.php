<?php
/**
 * VolunteerOps - Ground left per search ring (SAR phase 5a). Command staff only.
 * GET: the figures (`sig` = what the page already has). POST: add or remove an impassable shape.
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
if (!canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId)) {
    echo json_encode(['ok' => false, 'error' => t('sector.no_manage_permission')]);
    exit;
}

$day = searchDayInput((string) (isPost() ? post('day') : get('day')));

if (isPost()) {
    if (!isValidCsrfToken($_SESSION['csrf_token'] ?? null, $_POST['csrf_token'] ?? null)) {
        echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
        exit;
    }
    if (post('action') === 'create') {
        $made = createImpassableArea($mission, $userId, (string) post('reason'), (string) post('points'));
        if (!$made['ok']) {
            echo json_encode($made);
            exit;
        }
    } elseif (in_array(post('action'), ['approve', 'reject'], true)) {
        // Somebody else may have decided it a moment ago: answer with what is true now.
        reviewImpassableReport($mission, $userId, (int) post('id'), post('action') === 'approve');
    } elseif (post('action') === 'searched') {
        $made = createSearchedArea($mission, $userId, (int) post('sector_id') ?: null, (string) post('points'), $day);
        if (!$made['ok']) {
            echo json_encode($made);
            exit;
        }
    } elseif (post('action') === 'searched_delete') {
        deleteSearchedArea($missionId, (int) post('id'));
    } elseif (post('action') !== 'delete' || !deleteImpassableArea($missionId, (int) post('id'))) {
        echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
        exit;
    }
}
session_write_close();

$dayParam = (string) (isPost() ? post('day') : get('day'));
if (!isPost() && ringAreaSignature($missionId, $day) === (string) get('sig')) {
    echo json_encode(['ok' => true, 'unchanged' => true]);
    exit;
}
echo json_encode(['ok' => true, 'day_param' => $dayParam] + computeMissionRingArea($missionId, $day));
