<?php
/**
 * VolunteerOps - The LoRa gateway's server side (v3.427.0).
 *
 * POST only, AJAX, command staff only. The Action Room page that holds a
 * Meshtastic node on its USB cable (assets/js/mesh-gateway.js) sends what the
 * radio heard here; includes/functions-mesh.php explains what becomes of it.
 *
 *   ingest   packets = JSON list of position records (node, id, lat, lng, prec,
 *            age_s, speed, snr, rssi, hops). Answers the counts.
 *   nodes    the nodes bound to people of the mission, the nodes heard lately
 *            that nobody carries yet, and the people a node can be bound to
 *   bind     node (number) + user_id, optional label: this node is that person's
 *   unbind   node
 *   pending_orders  node: that person's orders on this mission not yet acknowledged
 *   order_ack       node + order_id: their "Ελήφθη" arrived by radio, not the app
 *   pending_sectors node: that person's own team's unacknowledged sector assignments
 *   sector_ack      node + sector_id: their sector "Ελήφθη" arrived by radio, not the app
 *   pending_dispatches node: that person's own team's unreceived dispatch points
 *   dispatch_ack       node + dispatch_id: their dispatch "Ελήφθη" arrived by radio, not the app
 *   dispatch_step      node + dispatch_id + step (depart|arrive|complete): the team's next step, by radio
 *   sector_step        node + sector_id + status + from: the team's next sector step, by radio
 *   field_status       node + pr_id + status (on_way|on_site|needs_help) + tapped_at [+ lat, lng, accuracy]: SOS etc. by radio
 *   auto_pending       for every bound person whose phone is offline, what was made for them
 *                      since it last polled - the gateway's automatic sends (v3.516.0)
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

header('Content-Type: application/json');

$userId = (int) getCurrentUserId();

if (!isPost()) {
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!isset($_POST['csrf_token']) || !hash_equals($_SESSION['csrf_token'] ?? '', (string) $_POST['csrf_token'])) {
    echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
    exit;
}

// Nothing below writes the session, and this page posts every few seconds for
// hours: it must not queue behind the same browser's poll holding the lock.
session_write_close();

$missionId = (int) post('mission_id');
$mission = dbFetchOne(
    "SELECT id, title, responsible_user_id FROM missions
     WHERE id = ? AND status = ? AND show_in_ops = 1 AND deleted_at IS NULL",
    [$missionId, STATUS_OPEN]
);
if (!$mission) {
    echo json_encode(['ok' => false, 'error' => t('common.mission_not_found')]);
    exit;
}
if (!canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId)) {
    echo json_encode(['ok' => false, 'error' => t('mesh.err_manage')]);
    exit;
}

$action = post('action');

if ($action === 'ingest') {
    $records = json_decode((string) ($_POST['packets'] ?? ''), true);
    if (!is_array($records)) {
        echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
        exit;
    }
    echo json_encode(['ok' => true] + meshIngest($missionId, $records), JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'nodes') {
    echo json_encode([
        'ok'     => true,
        'bound'  => meshBoundNodes($missionId),
        'heard'  => meshHeardUnbound(),
        'people' => meshCandidates($missionId),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'bind') {
    $node = (int) post('node');
    $personId = (int) post('user_id');
    // Only somebody who takes part in this mission can be given a node.
    if (!in_array($personId, actionRoomParticipantIds($missionId), true)) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!meshBindNode($node, $personId, post('label') !== '' ? (string) post('label') : null, $userId)) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_node')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    logAudit('mesh_node_bind', 'missions', $missionId, null, ['node' => $node, 'user_id' => $personId]);
    echo json_encode(['ok' => true]);
    exit;
}

if ($action === 'unbind') {
    $node = (int) post('node');
    // Only a node carried by somebody of this mission: one command post must
    // not be able to unbind another mission's radios.
    $owner = meshBoundUsers([$node])[$node] ?? null;
    if ($owner === null || !in_array($owner, actionRoomParticipantIds($missionId), true)) {
        echo json_encode(['ok' => true, 'removed' => 0]);
        exit;
    }
    $removed = meshUnbindNode($node);
    if ($removed > 0) {
        logAudit('mesh_node_unbind', 'missions', $missionId, null, ['node' => $node]);
    }
    echo json_encode(['ok' => true, 'removed' => $removed]);
    exit;
}

// M4: node -> owner, shared by both actions below - only a node bound to
// somebody of THIS mission, same rule as 'unbind'.
$meshOwnerOf = function (int $node) use ($missionId): ?int {
    $owner = meshBoundUsers([$node])[$node] ?? null;
    return ($owner !== null && in_array($owner, actionRoomParticipantIds($missionId), true)) ? $owner : null;
};

if ($action === 'pending_orders') {
    $owner = $meshOwnerOf((int) post('node'));
    if ($owner === null) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => true, 'orders' => meshPendingOrders($missionId, $owner)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'order_ack') {
    $owner = $meshOwnerOf((int) post('node'));
    if ($owner === null) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $orderId = (int) post('order_id');
    // The order must be this mission's own - a radio ack must not be able to
    // touch a recipient row belonging to some other mission this person is on.
    $belongs = dbFetchValue("SELECT COUNT(*) FROM mission_orders WHERE id = ? AND mission_id = ?", [$orderId, $missionId]);
    if (!$belongs) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_order')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ownerName = (string) (dbFetchValue("SELECT name FROM users WHERE id = ?", [$owner]) ?? '');
    $error = receiveMissionOrder($orderId, $owner, $ownerName, MESH_ACK_VIA);
    echo json_encode($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

// M5 (2026-11-30): a sector assignment, not an order - acked through
// mission_search_sectors.acknowledged_at/by (receiveMissionSector(), the same
// function the in-app "Ελήφθη" uses), never mission_orders.
if ($action === 'pending_sectors') {
    $owner = $meshOwnerOf((int) post('node'));
    if ($owner === null) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => true, 'sectors' => meshPendingSectors($missionId, $owner)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'sector_ack') {
    $owner = $meshOwnerOf((int) post('node'));
    if ($owner === null) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $sectorId = (int) post('sector_id');
    $ownerName = (string) (dbFetchValue("SELECT name FROM users WHERE id = ?", [$owner]) ?? '');
    // canManage=false, isApprovedParticipant=true: $meshOwnerOf already proved
    // $owner takes part in this Action Room, and receiveMissionSector() itself
    // still refuses a sector that is not their own team's.
    $error = receiveMissionSector($mission, $sectorId, $owner, $ownerName, false, true, MESH_ACK_VIA);
    echo json_encode($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

// M6 (2026-11-30): a dispatch point ("Στείλε ομάδα εδώ") - a third kind again,
// its own table (mission_dispatch_points/_receipts), acked through
// receiveMissionDispatch(), never mission_orders or mission_search_sectors.
if ($action === 'pending_dispatches') {
    $owner = $meshOwnerOf((int) post('node'));
    if ($owner === null) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(['ok' => true, 'dispatches' => meshPendingDispatches($missionId, $owner)], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'dispatch_ack') {
    $owner = $meshOwnerOf((int) post('node'));
    if ($owner === null) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $dispatchId = (int) post('dispatch_id');
    $ownerName = (string) (dbFetchValue("SELECT name FROM users WHERE id = ?", [$owner]) ?? '');
    $error = receiveMissionDispatch($mission, $dispatchId, $owner, $ownerName, MESH_ACK_VIA);
    echo json_encode($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

// v3.517.0: «Ξεκινάω» / «Έφτασα» / «Ολοκληρώθηκε» pressed on a phone with no
// data, heard by radio. advanceMissionDispatch() is what the button itself
// calls (mission-dispatch.php), so the team, the notifications to command and
// the audit row are exactly as if it had been pressed online - and a later
// replay of the same press from the phone's own offline queue is a no-op.
if ($action === 'dispatch_step') {
    $owner = $meshOwnerOf((int) post('node'));
    $step = (string) post('step');
    if ($owner === null || !in_array($step, ['depart', 'arrive', 'complete'], true)) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ownerName = (string) (dbFetchValue("SELECT name FROM users WHERE id = ?", [$owner]) ?? '');
    $error = advanceMissionDispatch($mission, (int) post('dispatch_id'), $owner, $ownerName, $step, MESH_ACK_VIA);
    echo json_encode($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

// v3.519.0: a team's next step on its sector (Μετάβαση / Έρευνα / Ολοκληρώθηκε)
// pressed on a phone with no data, heard by radio. selfAdvanceMissionSector()
// is what the button itself calls (mission-sector.php); with 'from' set, the
// later replay of the same press from the phone's own queue is a no-op.
if ($action === 'sector_step') {
    $owner = $meshOwnerOf((int) post('node'));
    $statuses = ['assigned', 'en_route', 'in_progress', 'completed', 'needs_recheck'];
    $status = (string) post('status');
    $from = (string) post('from');
    if ($owner === null || !in_array($status, $statuses, true) || !in_array($from, $statuses, true)) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ownerName = (string) (dbFetchValue("SELECT name FROM users WHERE id = ?", [$owner]) ?? '');
    $error = selfAdvanceMissionSector($mission, (int) post('sector_id'), $owner, $ownerName, $status, null, $from, MESH_ACK_VIA);
    echo json_encode($error === null ? ['ok' => true] : ['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
    exit;
}

// v3.522.0: «Σε κίνηση» / «Επί τόπου» / SOS pressed on a phone with no data,
// heard by radio. recordFieldStatus() is what volunteer-status.php itself
// calls, so an SOS opens the same ticket, siren and push as online. pr_id must
// be the node owner's own approved participation in THIS mission. The tap
// time rides along: the radio resends until the gateway answers, and the
// phone's queue replays the same tap later - both are no-ops.
if ($action === 'field_status') {
    $owner = $meshOwnerOf((int) post('node'));
    $status = (string) post('status');
    if ($owner === null || !in_array($status, ['on_way', 'on_site', 'needs_help'], true)) {
        echo json_encode(['ok' => false, 'error' => t('mesh.err_person')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $pr = dbFetchOne(
        "SELECT pr.id, pr.shift_id, m.title as mission_title, m.id as mission_id, m.responsible_user_id
           FROM participation_requests pr
           JOIN shifts s ON pr.shift_id = s.id
           JOIN missions m ON s.mission_id = m.id
          WHERE pr.id = ? AND pr.volunteer_id = ? AND pr.status = ? AND m.id = ?",
        [(int) post('pr_id'), $owner, PARTICIPATION_APPROVED, $missionId]
    );
    if (!$pr) {
        echo json_encode(['ok' => false, 'error' => t('status.request_not_found')], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $lat = is_numeric(post('lat')) ? (float) post('lat') : null;
    $lng = is_numeric(post('lng')) ? (float) post('lng') : null;
    if ($lat === null || $lng === null || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0 && $lng == 0)) {
        $lat = null;
        $lng = null;
    }
    $accuracy = $lat !== null && is_numeric(post('accuracy')) ? (float) post('accuracy') : null;
    $tapped = (int) post('tapped_at');
    [$eventTs, $reportedAtTs] = resolveEventTimestampFrom($tapped > 0 ? date('c', $tapped) : null);
    $ownerName = (string) (dbFetchValue("SELECT name FROM users WHERE id = ?", [$owner]) ?? '');
    $result = recordFieldStatus($pr, $owner, $ownerName, $status, $lat, $lng, $accuracy, $eventTs, $reportedAtTs, MESH_ACK_VIA);
    echo json_encode($result + ['name' => $ownerName], JSON_UNESCAPED_UNICODE);
    exit;
}

// v3.516.0: what the gateway sends by itself to people whose phones are
// offline (meshAutoPending()). Read-only; the gateway does the sending.
if ($action === 'auto_pending') {
    echo json_encode(['ok' => true, 'people' => meshAutoPending($missionId)], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Unknown action']);
