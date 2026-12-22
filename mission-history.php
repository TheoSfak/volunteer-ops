<?php
/**
 * VolunteerOps - Mission Activity Feed Endpoint ("Δραστηριότητα")
 * War Room: unified timeline of everything timestamped in a mission —
 * dispatch (sent/received/arrived), all 4 order types (sent/acknowledged/
 * fulfilled), field-status changes (incl. SOS), GPS pings, and shortage
 * reports (submitted/seen/resolved). Each source is fetched separately and
 * normalized, then merged+sorted+capped in PHP (same technique this file
 * already used for dispatch-only, and mission-response-report.php reused).
 *
 * Visibility uses three different predicates depending on what team_id (or
 * membership) means for that source. The WHY is documented here; the SQL
 * itself lives in includes/functions-warroom.php, because the activity CSV
 * export needs to apply the identical rules and previously applied none:
 *  - Dispatch family: team_id is the point's deliberate TARGET — NULL means
 *    "sent to all teams", so it's visible to everyone. ($dispatchScopeSql,
 *    unchanged from the original dispatch-only version of this file.)
 *  - Status/pings/shortage reports: team_id is the ACTOR's own team
 *    membership — NULL means "this person currently has no team", so it
 *    must be private to them + admin, NOT broadcast to every other team.
 *    Using the dispatch predicate here would leak a teamless volunteer's
 *    pings/status/reports to every other team. Predicate 2 never has a
 *    "team_id IS NULL" clause.
 *  - Route Order waypoints: a route may only involve a SUBSET of its
 *    nominal team (mission_route_members, see includes/migrations.php
 *    v109) — predicate 2 (current team membership) would leak an excluded
 *    teammate's sub-route detail and hide it from a loaned-in member, so
 *    this source uses predicate 3: viewer must be an assigned member of
 *    THIS SPECIFIC route.
 *
 * GET only, AJAX.
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

header('Content-Type: application/json');

$userId = getCurrentUserId();

// Releases the PHP session file lock immediately, same as war-room.php's own
// ajax branch. This file is GET-only and never touches $_SESSION at all — the
// one thing it needs from it is the id resolved on the line above — so there
// is nothing below to keep the lock for.
//
// Without this, every open Action Room tab's Activity panel (one request here
// every 15 seconds) queued behind that tab's own chat and map polls, because
// the session lock is per-session and every tab of one user shares it. The
// database connection opens in bootstrap.php BEFORE the session starts, so a
// request waiting on the lock is a connection held open doing nothing.
session_write_close();

$missionId = (int) get('mission_id');

$mission = dbFetchOne(
    "SELECT id, title, status, show_in_ops, responsible_user_id FROM missions WHERE id = ? AND deleted_at IS NULL",
    [$missionId]
);
if (!$mission || $mission['status'] !== STATUS_OPEN || empty($mission['show_in_ops'])) {
    echo json_encode(['ok' => false, 'error' => t('common.mission_not_found_or_inactive')]);
    exit;
}

$canManageWarRoom = canManageActionRoom($mission['responsible_user_id'] ? (int)$mission['responsible_user_id'] : null, (int)$userId);
$isApprovedParticipant = (bool) dbFetchValue(
    "SELECT COUNT(*) FROM participation_requests pr
     JOIN shifts s ON s.id = pr.shift_id
     WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?",
    [$missionId, $userId, PARTICIPATION_APPROVED]
);
if (!$canManageWarRoom && !$isApprovedParticipant) {
    echo json_encode(['ok' => false, 'error' => t('common.no_access_action_room')]);
    exit;
}

$isAdminParam = $canManageWarRoom ? 1 : 0;
$viewerTeamId = getUserTeamIdForMission($missionId, $userId);
$viewerLang = getUserLanguage($userId);

// All three predicates now come from includes/functions-warroom.php rather
// than being spelled out here, because this file is no longer their only
// consumer: loadMissionActivityEventsForReport() applies the identical
// fragments when exports/export-mission-activity.php asks it to scope for a
// volunteer. Two hand-maintained copies of a visibility rule is how that
// export ended up unscoped in the first place.
$dispatchScopeSql = missionActivityDispatchScopeSql();                              // predicate 1
$orderScopeSql    = missionActivityActorScopeSql('r.user_id', 'r.team_id');         // predicate 2
$routeScopeSql    = missionActivityRouteScopeSql();                                 // predicate 3
$statusScopeSql   = missionActivityActorScopeSql('pr.volunteer_id', 'mtm.team_id'); // predicate 2
$sosScopeSql      = missionActivityActorScopeSql('a.user_id', 'a.team_id');         // predicate 2
$pingScopeSql     = missionActivityActorScopeSql('vp.user_id', 'mtm.team_id');      // predicate 2
$shortageScopeSql = missionActivityActorScopeSql('r.reporter_id', 'r.team_id');     // predicate 2

$events = [];

// ── dispatch sent ────────────────────────────────────────────────────────────
// Every source query below is capped at 200 rows (matching pingRows' own
// pre-existing LIMIT) — the final merged+sorted feed is itself sliced to the
// 200 most recent events across ALL sources combined (see usort+array_slice
// below), so no single source ever needed more than that many rows in the
// first place; this just stops fetching (and translating/formatting) far
// more than could ever survive the final cut on a mission that's been
// running long enough to accumulate thousands of rows in one table.
$sentRows = dbFetchAll(
    "SELECT d.id, d.type, d.label, d.created_at, d.team_id, mt.codename, mt.team_number, u.name AS actor_name
     FROM mission_dispatch_points d
     LEFT JOIN mission_teams mt ON mt.id = d.team_id
     JOIN users u ON u.id = d.created_by
     WHERE d.mission_id = ? AND $dispatchScopeSql
     ORDER BY d.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId]
);
foreach ($sentRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.to_all_teams', [], $viewerLang);
    $kind = t($row['type'] === 'point' ? 'history.kind_point' : 'history.kind_area', [], $viewerLang);
    $labelSuffix = $row['label'] ? t('history.label_suffix_dash', ['label' => h($row['label'])], $viewerLang) : '';
    $events[] = [
        'icon' => '📍',
        'text' => t('history.dispatch_sent', ['actor' => h($row['actor_name']), 'kind' => $kind, 'team' => h($teamLabel), 'label_suffix' => $labelSuffix], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── dispatch withdrawn (v3.364.1) ───────────────────────────────────────────
// A withdrawn dispatch's own rows are gone, and its "sent" line with them, so
// both come from the withdrawal record: it was sent, and it was taken back.
$withdrawnRows = dbFetchAll(
    "SELECT d.dispatch_type, d.label, d.sent_at, d.withdrawn_at, d.team_id, mt.codename, mt.team_number,
            su.name AS sender_name, wu.name AS withdrawer_name
     FROM mission_dispatch_withdrawals d
     LEFT JOIN mission_teams mt ON mt.id = d.team_id
     LEFT JOIN users su ON su.id = d.sent_by
     LEFT JOIN users wu ON wu.id = d.withdrawn_by
     WHERE d.mission_id = ? AND $dispatchScopeSql
     ORDER BY d.withdrawn_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId]
);
foreach ($withdrawnRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.to_all_teams', [], $viewerLang);
    $kind = t($row['dispatch_type'] === 'point' ? 'history.kind_point' : 'history.kind_area', [], $viewerLang);
    $labelSuffix = $row['label'] ? t('history.label_suffix_dash', ['label' => h($row['label'])], $viewerLang) : '';
    $events[] = [
        'icon' => '📍',
        'text' => t('history.dispatch_sent', ['actor' => h($row['sender_name'] ?? '—'), 'kind' => $kind, 'team' => h($teamLabel), 'label_suffix' => $labelSuffix], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['sent_at'])),
        'ts'   => strtotime($row['sent_at']),
    ];
    $events[] = [
        'icon' => '↩️',
        'text' => t('history.dispatch_withdrawn', ['actor' => h($row['withdrawer_name'] ?? '—'), 'kind' => $kind, 'team' => h($teamLabel), 'label_suffix' => $labelSuffix], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['withdrawn_at'])),
        'ts'   => strtotime($row['withdrawn_at']),
    ];
}

// ── dispatch received ("Ελήφθη") ─────────────────────────────────────────────
$receivedRows = dbFetchAll(
    "SELECT rc.created_at, d.team_id, d.label, mt.codename, mt.team_number, u.name AS actor_name
     FROM mission_dispatch_receipts rc
     JOIN mission_dispatch_points d ON d.id = rc.dispatch_id
     LEFT JOIN mission_teams mt ON mt.id = d.team_id
     JOIN users u ON u.id = rc.user_id
     WHERE d.mission_id = ? AND $dispatchScopeSql
     ORDER BY rc.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId]
);
foreach ($receivedRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.to_all_teams', [], $viewerLang);
    $labelSuffix = $row['label'] ? t('history.label_suffix_dash', ['label' => h($row['label'])], $viewerLang) : '';
    $events[] = [
        'icon' => '🚩',
        'text' => t('history.dispatch_received', ['actor' => h($row['actor_name']), 'team' => h($teamLabel), 'label_suffix' => $labelSuffix], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── dispatch arrived ──────────────────────────────────────────────────────────
$arrivedRows = dbFetchAll(
    "SELECT a.created_at, a.team_id AS ack_team_id, amt.codename AS ack_codename, amt.team_number AS ack_team_number,
            au.name AS actor_name, d.label AS dispatch_label
     FROM mission_dispatch_acks a
     JOIN mission_dispatch_points d ON d.id = a.dispatch_id
     JOIN users au ON au.id = a.user_id
     LEFT JOIN mission_teams amt ON amt.id = a.team_id
     WHERE d.mission_id = ? AND $dispatchScopeSql
     ORDER BY a.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId]
);
foreach ($arrivedRows as $row) {
    $teamLabel = $row['ack_team_id'] ? teamLabel($row['ack_codename'], $row['ack_team_number']) : null;
    $labelSuffix = $row['dispatch_label'] ? t('history.label_suffix_at', ['label' => h($row['dispatch_label'])], $viewerLang) : '';
    $events[] = [
        'icon' => '✅',
        'text' => $teamLabel
            ? t('history.dispatch_arrived_team', ['team' => h($teamLabel), 'label_suffix' => $labelSuffix, 'actor' => h($row['actor_name'])], $viewerLang)
            : t('history.dispatch_arrived_solo', ['actor' => h($row['actor_name']), 'label_suffix' => $labelSuffix], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── dispatch departed / completed (one row per team, v3.325.0) ─────────────
// Arrival is not repeated from here: it is still written to
// mission_dispatch_acks for whoever pressed it, and listed just above.
$progressRows = dbFetchAll(
    "SELECT p.departed_at, p.completed_at, p.completed_note, p.team_id, mt.codename, mt.team_number,
            du.name AS departed_name, cu.name AS completed_name, d.label AS dispatch_label
     FROM mission_dispatch_progress p
     JOIN mission_dispatch_points d ON d.id = p.dispatch_id
     LEFT JOIN mission_teams mt ON mt.id = p.team_id
     LEFT JOIN users du ON du.id = p.departed_by
     LEFT JOIN users cu ON cu.id = p.completed_by
     WHERE d.mission_id = ? AND $dispatchScopeSql
     ORDER BY p.id DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId]
);
foreach ($progressRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : null;
    $labelSuffix = $row['dispatch_label'] ? t('history.label_suffix_for', ['label' => h($row['dispatch_label'])], $viewerLang) : '';
    foreach ([['departed', '🚶'], ['completed', '🏁']] as [$step, $icon]) {
        if (!$row[$step . '_at']) {
            continue;
        }
        $actor = h((string) $row[$step . '_name']);
        $text = $teamLabel
            ? t('history.dispatch_' . $step . '_team', ['team' => h($teamLabel), 'label_suffix' => $labelSuffix, 'actor' => $actor], $viewerLang)
            : t('history.dispatch_' . $step . '_solo', ['actor' => $actor, 'label_suffix' => $labelSuffix], $viewerLang);
        // What the team wrote on completing (v3.409.0).
        if ($step === 'completed' && trim((string) $row['completed_note']) !== '') {
            $text .= ' — «' . h($row['completed_note']) . '»';
        }
        $events[] = [
            'icon' => $icon,
            'text' => $text,
            'time' => date('d/m H:i', strtotime($row[$step . '_at'])),
            'ts'   => strtotime($row[$step . '_at']),
        ];
    }
}

// ── search areas: created (no status/team, so nothing else to log) ─────────
// Same unscoped rationale as sectors below.
$areaCreatedRows = dbFetchAll(
    "SELECT a.label, a.created_at, cu.name AS actor_name
     FROM mission_search_areas a
     LEFT JOIN users cu ON cu.id = a.created_by
     WHERE a.mission_id = ? AND a.is_solo = 0
     ORDER BY a.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($areaCreatedRows as $row) {
    $events[] = [
        'icon' => '🗺️',
        'text' => t('history.area_created', ['actor' => h($row['actor_name'] ?? '—'), 'label' => h($row['label'])], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── search sectors: created / status changed ────────────────────────────────
// Deliberately UNSCOPED (no team predicate, not $dispatchScopeSql above) —
// every team needs to see sector coverage regardless of which team it's
// assigned to, or the whole point of tracking coverage is defeated. Matches
// the same unscoped precedent already set below for incidents/POI ("not
// team-private"), not the assignment-target scoping dispatch uses.
$sectorCreatedRows = dbFetchAll(
    "SELECT s.label, s.team_id, s.created_at, cu.name AS actor_name, mt.codename, mt.team_number
     FROM mission_search_sectors s
     LEFT JOIN users cu ON cu.id = s.created_by
     LEFT JOIN mission_teams mt ON mt.id = s.team_id
     WHERE s.mission_id = ?
     -- s.id breaks the created_at tie a bulk-generated grid creates; without
     -- it, LIMIT 200 would keep an arbitrary slice of one grid's own sectors.
     ORDER BY s.created_at DESC, s.id DESC LIMIT 200",
    [$missionId]
);
foreach ($sectorCreatedRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team', [], $viewerLang);
    $events[] = [
        'icon' => '🗺️',
        'text' => t('history.sector_created', ['actor' => h($row['actor_name'] ?? '—'), 'label' => h($row['label']), 'team' => h($teamLabel)], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── restricted areas: created (no status/team, same as search areas above) ─
$restrictedAreaCreatedRows = dbFetchAll(
    "SELECT a.label, a.created_at, cu.name AS actor_name
     FROM mission_restricted_areas a
     LEFT JOIN users cu ON cu.id = a.created_by
     WHERE a.mission_id = ?
     ORDER BY a.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($restrictedAreaCreatedRows as $row) {
    $events[] = [
        'icon' => '⚠️',
        'text' => t('history.restricted_area_created', ['actor' => h($row['actor_name'] ?? '—'), 'label' => h($row['label'])], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── restricted-area breaches: unscoped, same reasoning as sectors above —
// every team needs visibility into a safety incident regardless of which
// team it happened to.
$restrictedAreaBreachRows = dbFetchAll(
    "SELECT b.area_label, b.created_at, b.team_id, u.name AS actor_name, mt.codename, mt.team_number
     FROM mission_restricted_area_breaches b
     JOIN users u ON u.id = b.user_id
     LEFT JOIN mission_teams mt ON mt.id = b.team_id
     WHERE b.mission_id = ?
     ORDER BY b.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($restrictedAreaBreachRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team', [], $viewerLang);
    $events[] = [
        'icon' => '🚨',
        'text' => t('history.restricted_area_breach', ['actor' => h($row['actor_name']), 'team' => h($teamLabel), 'label' => h($row['area_label'])], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

$sectorStatusRows = dbFetchAll(
    "SELECT l.to_status, l.created_at, s.label, u.name AS actor_name, mt.codename, mt.team_number
     FROM mission_sector_status_log l
     JOIN mission_search_sectors s ON s.id = l.sector_id
     LEFT JOIN users u ON u.id = l.user_id
     LEFT JOIN mission_teams mt ON mt.id = l.team_id
     WHERE s.mission_id = ?
     ORDER BY l.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($sectorStatusRows as $row) {
    $teamLabel = $row['codename'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team', [], $viewerLang);
    $events[] = [
        'icon' => $row['to_status'] === 'completed' ? '✅' : ($row['to_status'] === 'needs_recheck' ? '⚠️' : '🗺️'),
        'text' => t('history.sector_status_changed', [
            'actor' => h($row['actor_name'] ?? '—'), 'label' => h($row['label']),
            'status' => h(sectorStatusLabel($row['to_status'], $viewerLang)), 'team' => h($teamLabel),
        ], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── orders (location/photo/video/task): sent / acknowledged / fulfilled ───────
$orderTypeIcons = ['location' => '📍', 'photo' => '📷', 'video' => '🎥', 'task' => '📋', 'message' => '📢', 'return_to_base' => '🏁', 'route' => '🧭', 'charge_phone' => '🔋', 'speak' => '🔊'];
$orderRows = dbFetchAll(
    "SELECT o.order_type, o.task_text, o.created_at AS sent_at, r.team_id, r.acknowledged_at, r.fulfilled_at,
            u.name AS actor_name, mt.codename, mt.team_number
     FROM mission_order_recipients r
     JOIN mission_orders o ON o.id = r.order_id
     JOIN users u ON u.id = r.user_id
     LEFT JOIN mission_teams mt ON mt.id = r.team_id
     WHERE o.mission_id = ? AND $orderScopeSql
     ORDER BY o.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId, $viewerTeamId]
);
foreach ($orderRows as $row) {
    $icon = $orderTypeIcons[$row['order_type']] ?? '📋';
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team', [], $viewerLang);
    $extra = '';
    if (in_array($row['order_type'], ['task', 'speak', 'message', 'route', 'charge_phone'], true) && $row['task_text']) {
        $snippet = mb_strlen($row['task_text']) > 120 ? mb_substr($row['task_text'], 0, 117) . '…' : $row['task_text'];
        $extra = t('history.label_suffix_dash', ['label' => h($snippet)], $viewerLang);
    } elseif ($row['order_type'] === 'return_to_base') {
        // No task_text stored for this type — end_mission_broadcast sends a
        // fixed system phrase, not admin-typed free text (see war-room.php's
        // create action, $taskText stays null there), so it's re-resolved
        // here from the same key it was actually sent with, in the VIEWER's
        // own language like every other event in this feed (not the
        // original recipients' languages, which could differ per-person and
        // aren't what a single shared feed entry can show anyway). Mission
        // title is the one untrusted value in that template, escaped before
        // going in — t()'s own output is then used as-is, same single-escape
        // convention every other 'extra' in this file already follows.
        $extra = t('history.label_suffix_dash', ['label' => t('end_mission_broadcast.message', ['mission' => h($mission['title'])], $viewerLang)], $viewerLang);
    }
    $events[] = [
        'icon' => $icon,
        'text' => t('history.order_sent', ['actor' => h($row['actor_name']), 'team' => h($teamLabel), 'extra' => $extra], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['sent_at'])),
        'ts'   => strtotime($row['sent_at']),
    ];
    if ($row['acknowledged_at']) {
        $events[] = [
            'icon' => '👍',
            'text' => t('history.order_acknowledged', ['actor' => h($row['actor_name']), 'team' => h($teamLabel), 'extra' => $extra], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['acknowledged_at'])),
            'ts'   => strtotime($row['acknowledged_at']),
        ];
    }
    if ($row['fulfilled_at']) {
        $events[] = [
            'icon' => '✅',
            'text' => t('history.order_fulfilled', ['actor' => h($row['actor_name']), 'team' => h($teamLabel), 'extra' => $extra], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['fulfilled_at'])),
            'ts'   => strtotime($row['fulfilled_at']),
        ];
    }
}

// ── «Δεν μπορώ» (v3.334.0), and «Τελικά μπορώ» when it was taken back ─────────
// Predicate 2: team_id is the team that answered (or, for a per-person order,
// the answering volunteer's own team). Twin of the block in
// loadMissionActivityEventsForReport().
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
     WHERE d.mission_id = ? AND " . missionActivityActorScopeSql('d.declined_by', 'd.team_id') . "
     ORDER BY d.declined_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId, $viewerTeamId]
);
foreach ($declineRows as $row) {
    [$whatKey, $subject] = match ($row['target_kind']) {
        'order'    => ['order.' . $row['order_type'] . '.card_title', $row['order_type'] === 'task' ? (string) $row['task_text'] : ''],
        'dispatch' => [$row['dispatch_type'] === 'point' ? 'order.dispatch_point.card_title' : 'order.dispatch_area.card_title', (string) $row['dispatch_label']],
        'route'    => ['order.route.card_title', (string) $row['route_title']],
        default    => ['order.sector.card_title', (string) $row['sector_label']],
    };
    $subject = trim($subject);
    $what = t($whatKey, [], $viewerLang) . ($subject !== '' ? ' «' . h(mb_substr($subject, 0, 80)) . '»' : '');
    $who = $row['team_id']
        ? t('decline.who_team', ['team' => h(teamLabel($row['codename'], $row['team_number'])), 'name' => h((string) $row['declined_name'])], $viewerLang)
        : h((string) $row['declined_name']);
    $note = trim((string) $row['note']);
    $events[] = [
        'icon' => '✋',
        'text' => t('history.order_declined', [
            'who'    => $who,
            'what'   => $what,
            'reason' => t('decline.reason.' . $row['reason'], [], $viewerLang),
            'note'   => $note !== '' ? t('decline.note_part', ['note' => h($note)], $viewerLang) : '',
        ], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['declined_at'])),
        'ts'   => strtotime($row['declined_at']),
    ];
    if ($row['resolution'] === 'withdrawn' && $row['resolved_at']) {
        $events[] = [
            'icon' => '👍',
            'text' => t('history.order_decline_withdrawn', ['actor' => h((string) $row['resolved_name']), 'what' => $what], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['resolved_at'])),
            'ts'   => strtotime($row['resolved_at']),
        ];
    }
}

// ── Route Order waypoints: depart / arrive / complete / skip ──────────────────
// NOT predicate 2 (team_id) — a route may only involve a subset of its
// nominal team (mission_route_members, see includes/migrations.php v109), so
// gating this on the viewer's own current team would leak a sub-route's
// waypoint-level detail (GPS distance, skip reasons) to teammates who were
// deliberately excluded from it, while hiding it from a member loaned in from
// another team. Predicate 3: viewer must actually be an assigned member of
// THIS route.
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
     WHERE r.mission_id = ? AND $routeScopeSql
     ORDER BY GREATEST(
         COALESCE(p.departed_at, '1970-01-01'), COALESCE(p.arrived_at, '1970-01-01'),
         COALESCE(p.completed_at, '1970-01-01'), COALESCE(p.skipped_at, '1970-01-01')
     ) DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId]
);
foreach ($routeProgressRows as $row) {
    $teamLabel = $row['team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team', [], $viewerLang);
    $pointLabel = $row['label'] !== null && $row['label'] !== '' ? $row['label'] : t('route.waypoint_fallback_label', ['seq' => $row['seq']], $viewerLang);
    if ($row['departed_at']) {
        $events[] = [
            'icon' => '🚶',
            'text' => t('history.route_departed', ['team' => h($teamLabel), 'label' => h($pointLabel), 'actor' => h($row['departed_by_name'] ?? '')], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['departed_at'])),
            'ts'   => strtotime($row['departed_at']),
        ];
    }
    if ($row['arrived_at']) {
        $distanceSuffix = $row['arrived_distance_m'] !== null
            ? ' — ' . t('route.distance_from_point', ['m' => (int) $row['arrived_distance_m']], $viewerLang)
            : '';
        $events[] = [
            'icon' => '📍',
            'text' => t('history.route_arrived', ['team' => h($teamLabel), 'label' => h($pointLabel), 'distance_suffix' => $distanceSuffix, 'actor' => h($row['arrived_by_name'] ?? '')], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['arrived_at'])),
            'ts'   => strtotime($row['arrived_at']),
        ];
    }
    // «Δεν μπορώ» at the point and command's «Ξεκλείδωμα» (v3.350.0). An
    // unlocked point is completed by command, not by the team, and says so.
    if ($row['cant_at']) {
        $noteSuffix = $row['cant_note'] ? t('decline.note_part', ['note' => h($row['cant_note'])], $viewerLang) : '';
        $events[] = [
            'icon' => '✋',
            'text' => t('history.route_cant', ['team' => h($teamLabel), 'label' => h($pointLabel), 'reason' => h(t('route.cant.reason.' . $row['cant_reason'], [], $viewerLang)), 'note' => $noteSuffix, 'actor' => h($row['cant_by_name'] ?? '')], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['cant_at'])),
            'ts'   => strtotime($row['cant_at']),
        ];
    }
    if ($row['completed_at']) {
        $events[] = [
            'icon' => $row['unlocked_at'] ? '🔓' : '✅',
            'text' => t($row['unlocked_at'] ? 'history.route_unlocked' : 'history.route_completed', ['team' => h($teamLabel), 'label' => h($pointLabel), 'actor' => h($row['completed_by_name'] ?? '')], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['completed_at'])),
            'ts'   => strtotime($row['completed_at']),
        ];
    }
    if ($row['skipped_at']) {
        $reasonSuffix = $row['skip_reason'] ? t('history.label_suffix_dash', ['label' => h($row['skip_reason'])], $viewerLang) : '';
        $events[] = [
            'icon' => '⏭',
            'text' => t('history.route_skipped', ['team' => h($teamLabel), 'label' => h($pointLabel), 'reason_suffix' => $reasonSuffix, 'actor' => h($row['skipped_by_name'] ?? '')], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['skipped_at'])),
            'ts'   => strtotime($row['skipped_at']),
        ];
    }
}

// ── field-status changes (on_way / on_site / needs_help) via audit_logs ───────
// table_name filter is load-bearing: audit_logs.record_id has no FK, so
// without it this join would match unrelated logAudit() call sites by
// coincidental numeric id.
$fieldStatusIcons = ['field_status_on_way' => '🚗', 'field_status_on_site' => '✅', 'needs_help' => '🆘'];
$fieldStatusText  = [
    'field_status_on_way' => t('history.status_on_way', [], $viewerLang),
    'field_status_on_site' => t('history.status_on_site', [], $viewerLang),
    'needs_help' => t('history.status_needs_help', [], $viewerLang),
];
$statusRows = dbFetchAll(
    "SELECT al.action, al.created_at, u.name AS actor_name, mtm.team_id AS actor_team_id
     FROM audit_logs al
     JOIN participation_requests pr ON pr.id = al.record_id
     JOIN shifts s ON s.id = pr.shift_id
     JOIN users u ON u.id = pr.volunteer_id
     LEFT JOIN mission_team_members mtm ON mtm.mission_id = s.mission_id AND mtm.user_id = pr.volunteer_id
     WHERE al.table_name = 'participation_requests'
       AND al.action IN ('field_status_on_way', 'field_status_on_site', 'needs_help')
       AND s.mission_id = ? AND $statusScopeSql
     ORDER BY al.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId, $viewerTeamId]
);
foreach ($statusRows as $row) {
    $events[] = [
        'icon' => $fieldStatusIcons[$row['action']] ?? '📶',
        'text' => t('history.field_status_change', ['actor' => h($row['actor_name']), 'status' => $fieldStatusText[$row['action']]], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── SOS lifecycle continued: acknowledge / resolve ─────────────────────────
// The trigger itself is already the 'needs_help' field-status event just
// above (same created_at, same source action) — only acknowledge/resolve add
// new information, previously entirely absent from this feed even though
// mission-sos.php tracks both. Same predicate-2 visibility as the trigger
// event above (own report, own team, or admin) — NOT the stricter admin-only
// gate loadOpenSosAlertsForMission() uses for the live map overlay/siren,
// which is about exact GPS + dispatch, not this plain text line.
$sosRows = dbFetchAll(
    "SELECT a.acknowledged_at, a.resolved_at, a.team_id, u.name AS actor_name
     FROM mission_sos_alerts a
     JOIN users u ON u.id = a.user_id
     WHERE a.mission_id = ? AND $sosScopeSql
     ORDER BY a.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId, $viewerTeamId]
);
foreach ($sosRows as $row) {
    if ($row['acknowledged_at']) {
        $events[] = [
            'icon' => '👁️',
            'text' => t('history.sos_seen', ['actor' => h($row['actor_name'])], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['acknowledged_at'])),
            'ts'   => strtotime($row['acknowledged_at']),
        ];
    }
    if ($row['resolved_at']) {
        $events[] = [
            'icon' => '✅',
            'text' => t('history.sos_resolved', ['actor' => h($row['actor_name'])], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['resolved_at'])),
            'ts'   => strtotime($row['resolved_at']),
        ];
    }
}

// ── GPS pings ("στίγματα") ─────────────────────────────────────────────────────
// Scoped by an explicit shift-id IN list rather than by joining shifts. The
// LIMIT 150 was already here, but reaching the mission through the join meant
// MySQL could not use idx_pings_shift_time (shift_id, created_at) to read the
// rows in order — it collected every manual ping of the mission into a
// temporary table and sorted it to find the newest 150. With the shift ids as
// constants the index supplies the order directly: no temporary, no filesort,
// 56ms -> 3ms on a mission with 50.000 pings, every 15s per open tab.
$pingShiftIds = array_column(
    dbFetchAll("SELECT id FROM shifts WHERE mission_id = ?", [$missionId]),
    'id'
) ?: [0];
$pingShiftPlaceholders = implode(',', array_fill(0, count($pingShiftIds), '?'));
// vp.id breaks ties on created_at in the ORDER BY below. Without it the order
// is not deterministic: manual pings from two volunteers land in the same
// second often enough, and which came first then depended on the query plan,
// so the feed could reorder itself between refreshes — and with the LIMIT, a
// tie straddling the cut could make an event appear and disappear. id is
// already what the rest of this app treats as the tiebreak of record for pings.
//
// Deliberately a PHP comment and not a "--" line inside the query string: that
// string is double-quoted, so PHP interpolates anything that looks like a
// variable inside it. This very note used to sit in there naming a variable
// from another file, which made every call emit "Undefined variable" — printed
// straight into the response ahead of the JSON, so the client could not parse
// it and the Activity tab showed only a load failure.
$pingRows = dbFetchAll(
    "SELECT vp.created_at, u.name AS actor_name, mtm.team_id AS actor_team_id
     FROM volunteer_pings vp
     JOIN users u ON u.id = vp.user_id
     LEFT JOIN mission_team_members mtm ON mtm.mission_id = ? AND mtm.user_id = vp.user_id
     WHERE vp.shift_id IN ({$pingShiftPlaceholders}) AND vp.source = 'manual' AND $pingScopeSql
     ORDER BY vp.created_at DESC, vp.id DESC LIMIT 150",
    array_merge([$missionId], $pingShiftIds, [$isAdminParam, $userId, $viewerTeamId])
);
foreach ($pingRows as $row) {
    $events[] = [
        'icon' => '📡',
        'text' => t('history.gps_ping_sent', ['actor' => h($row['actor_name'])], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── shortage reports: submitted / seen / resolved ──────────────────────────────
// Keyed off the report's own reporter_id/team_id for all three sub-events —
// never acknowledged_by/resolved_by (almost always the admin), which would
// silently break the reporter's own visibility into their report's outcome.
$shortageRows = dbFetchAll(
    "SELECT r.shortage_type, r.title, r.created_at, r.acknowledged_at, r.resolved_at, r.not_resolved_at, r.outcome_note, u.name AS actor_name
     FROM mission_shortage_reports r
     JOIN users u ON u.id = r.reporter_id
     WHERE r.mission_id = ? AND $shortageScopeSql
     ORDER BY r.created_at DESC LIMIT 200",
    [$missionId, $isAdminParam, $userId, $viewerTeamId]
);
foreach ($shortageRows as $row) {
    $label = shortageTypeLabel($row['shortage_type'], $viewerLang);
    $events[] = [
        'icon' => '⚠️',
        'text' => t('history.shortage_reported', ['actor' => h($row['actor_name']), 'type' => h($label), 'title' => h($row['title'])], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
    if ($row['acknowledged_at']) {
        $events[] = [
            'icon' => '👁️',
            'text' => t('history.shortage_seen', ['title' => h($row['title'])], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['acknowledged_at'])),
            'ts'   => strtotime($row['acknowledged_at']),
        ];
    }
    // Command's comment travels with the verdict, exactly as typed. The
    // verdict itself was never "not resolved" here: a report command could not
    // fix just stayed at «seen» in this timeline, with nothing to say it was
    // answered.
    $noteSuffix = trim((string) $row['outcome_note']) !== ''
        ? t('history.label_suffix_dash', ['label' => h($row['outcome_note'])], $viewerLang) : '';
    if ($row['resolved_at']) {
        $events[] = [
            'icon' => '✅',
            'text' => t('history.shortage_resolved', ['title' => h($row['title'])], $viewerLang) . $noteSuffix,
            'time' => date('d/m H:i', strtotime($row['resolved_at'])),
            'ts'   => strtotime($row['resolved_at']),
        ];
    }
    if ($row['not_resolved_at']) {
        $events[] = [
            'icon' => '🚫',
            'text' => t('history.shortage_not_resolved', ['title' => h($row['title'])], $viewerLang) . $noteSuffix,
            'time' => date('d/m H:i', strtotime($row['not_resolved_at'])),
            'ts'   => strtotime($row['not_resolved_at']),
        ];
    }
}

// ── incidents: submitted / seen / resolved ──────────────────────────────────
// Visible to every approved participant, not scoped to the reporter's own
// team like shortage/orders above — mirrors loadUnresolvedIncidentsForMission()'s
// own "any approved participant sees it" policy for the live incidents panel,
// since a medical emergency isn't team-private the way a gear shortage is.
// Never includes patient_name/phone/notes (staff-only elsewhere, masked even
// on the live panel for non-command-staff) — same restraint
// loadMissionActivityEventsForReport() already applies for the PDF/Excel export.
$incidentRows = dbFetchAll(
    "SELECT i.incident_type, i.severity, i.created_at, i.acknowledged_at, i.resolved_at, i.reporter_id,
            i.outcome, i.outcome_location, i.outcome_note, u.name AS actor_name
     FROM mission_incidents i
     JOIN users u ON u.id = i.reporter_id
     WHERE i.mission_id = ?
     ORDER BY i.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($incidentRows as $row) {
    $label = incidentTypeLabel($row['incident_type'], $viewerLang) . ', ' . incidentSeverityLabel($row['severity'], $viewerLang);
    $events[] = [
        'icon' => '🚑',
        'text' => t('history.incident_reported', ['actor' => h($row['actor_name']), 'type' => h($label)], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
    if ($row['acknowledged_at']) {
        $events[] = [
            'icon' => '👁️',
            'text' => t('history.incident_seen', ['type' => h($label)], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['acknowledged_at'])),
            'ts'   => strtotime($row['acknowledged_at']),
        ];
    }
    if ($row['resolved_at']) {
        // How it ended, and command's comment, are about a patient: this
        // timeline is every participant's, so only command and the person who
        // reported it read them here.
        $detail = '';
        if ($canManageWarRoom || (int) $row['reporter_id'] === (int) $userId) {
            if ($row['outcome']) {
                $detail .= t('history.label_suffix_dash', ['label' => h(incidentOutcomeText($row, $viewerLang))], $viewerLang);
            }
            if (trim((string) $row['outcome_note']) !== '') {
                $detail .= t('history.label_suffix_dash', ['label' => h($row['outcome_note'])], $viewerLang);
            }
        }
        $events[] = [
            'icon' => '✅',
            'text' => t('history.incident_resolved', ['type' => h($label)], $viewerLang) . $detail,
            'time' => date('d/m H:i', strtotime($row['resolved_at'])),
            'ts'   => strtotime($row['resolved_at']),
        ];
    }
}

// ── mass-casualty triage: switch, casualties, re-triage, walking, transport ─
// Visible to every approved participant, like incidents above, and like the
// live triage board itself (the mission owner's decision: every colour is
// everyone's business on the ground). The loader and the wording are shared
// with loadMissionActivityEventsForReport() so the two timelines cannot say
// different things; neither ever carries a casualty's name or phone.
foreach (loadTriageActivityEvents($missionId) as $e) {
    $icon = ['mci_activated' => '🚨', 'mci_deactivated' => '🏁', 'mci_ccp_set' => '🏥', 'mci_green_set' => '🟩',
             'bulk_green' => '🚶', 'status' => '🚑', 'expectant_set' => '🩶', 'expectant_cleared' => '↩️'][$e['kind']]
        ?? ['red' => '🔴', 'yellow' => '🟡', 'green' => '🟢', 'black' => '⚫'][$e['category'] ?? ''] ?? '🏷️';
    $events[] = [
        'icon' => $icon,
        'text' => h(triageActivityText($e, $viewerLang)),
        'time' => date('d/m H:i', $e['ts']),
        'ts'   => $e['ts'],
    ];
}

// ── the Συντονιστικό: placed, moved, noted, removed ───────────────────────
// Everybody on the operation sees it on the map, so everybody sees where it
// went. Same loader and wording as the report's timeline.
foreach (loadCommandPostActivityEvents($missionId) as $e) {
    $events[] = [
        'icon' => commandPostActivityIcon($e),
        'text' => h(commandPostActivityText($e, $viewerLang)),
        'time' => date('d/m H:i', $e['ts']),
        'ts'   => $e['ts'],
    ];
}

// ── points of interest: reported (per photo) / checked (per POI group) ─────
// Visible to every approved participant, same policy as incidents above — a
// physical clue found during a search is not team-private. One "reported"
// event per PHOTO, not per POI group: independent corroboration from
// several volunteers should each show up individually here (same reasoning
// as loadPointsOfInterestForMission()'s own "list every reporter, don't
// collapse to one" design), but "checked" fires once per POI, not once per
// photo merged into it.
$poiPhotoRows = dbFetchAll(
    "SELECT ph.poi_note, ph.created_at, u.name AS actor_name
     FROM mission_photos ph
     JOIN users u ON u.id = ph.user_id
     WHERE ph.mission_id = ? AND ph.poi_id IS NOT NULL
     ORDER BY ph.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($poiPhotoRows as $row) {
    // Reuses the same dash+quote suffix dispatch labels already use — same
    // visual shape, no new translation key needed for what's structurally
    // the same "optional short free text, tacked onto the base sentence".
    $noteSuffix = $row['poi_note'] ? t('history.label_suffix_dash', ['label' => h($row['poi_note'])], $viewerLang) : '';
    $events[] = [
        'icon' => '📍',
        'text' => t('history.poi_reported', ['actor' => h($row['actor_name'])], $viewerLang) . $noteSuffix,
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

// ── field photos/videos: everything mission_photos captures that ISN'T a
// POI report above (poi_id IS NULL) — a plain "send a photo/video" order
// fulfillment, or a Route Order waypoint's own photo/video deliverable.
// Unscoped (visible mission-wide), matching the live media gallery's own
// policy (loadMissionPhotosForUser() has no team filter either) and the
// POI/incident precedent just above. Previously entirely absent from this
// feed — a route waypoint's proof-of-arrival photo left no trace here even
// though the waypoint's own arrive/complete events above did.
$fieldMediaRows = dbFetchAll(
    "SELECT ph.media_type, ph.created_at, ph.route_waypoint_id, w.seq AS waypoint_seq, w.label AS waypoint_label,
            r.team_id AS route_team_id, mt.codename, mt.team_number, u.name AS actor_name
     FROM mission_photos ph
     JOIN users u ON u.id = ph.user_id
     LEFT JOIN mission_route_waypoints w ON w.id = ph.route_waypoint_id
     LEFT JOIN mission_routes r ON r.id = w.route_id
     LEFT JOIN mission_teams mt ON mt.id = r.team_id
     WHERE ph.mission_id = ? AND ph.poi_id IS NULL
     ORDER BY ph.created_at DESC LIMIT 200",
    [$missionId]
);
foreach ($fieldMediaRows as $row) {
    $icon = $row['media_type'] === 'video' ? '🎥' : '📷';
    $kind = t($row['media_type'] === 'video' ? 'photo.kind_video' : 'photo.kind_photo', [], $viewerLang);
    if ($row['route_waypoint_id']) {
        $pointLabel = $row['waypoint_label'] !== null && $row['waypoint_label'] !== '' ? $row['waypoint_label'] : t('route.waypoint_fallback_label', ['seq' => $row['waypoint_seq']], $viewerLang);
        $teamLabel = $row['route_team_id'] ? teamLabel($row['codename'], $row['team_number']) : t('history.no_team', [], $viewerLang);
        $events[] = [
            'icon' => $icon,
            'text' => t('history.route_media_sent', ['actor' => h($row['actor_name']), 'kind' => $kind, 'label' => h($pointLabel), 'team' => h($teamLabel)], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['created_at'])),
            'ts'   => strtotime($row['created_at']),
        ];
    } else {
        $events[] = [
            'icon' => $icon,
            'text' => t('history.media_sent', ['actor' => h($row['actor_name']), 'kind' => $kind], $viewerLang),
            'time' => date('d/m H:i', strtotime($row['created_at'])),
            'ts'   => strtotime($row['created_at']),
        ];
    }
}

$poiCheckedRows = dbFetchAll(
    "SELECT checked_at FROM mission_points_of_interest WHERE mission_id = ? AND checked_at IS NOT NULL ORDER BY checked_at DESC LIMIT 200",
    [$missionId]
);
foreach ($poiCheckedRows as $row) {
    $events[] = [
        'icon' => '✅',
        'text' => t('history.poi_checked', [], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['checked_at'])),
        'ts'   => strtotime($row['checked_at']),
    ];
}

// Hand-typed command-staff entries — the only source in this whole file a
// human writes directly; everything above is the app reacting to something.
// A fourth visibility predicate, and the simplest: staff_only is an explicit
// per-row choice by the author, not something inferred from team membership
// like the three predicates in this file's docblock, so it is a flat filter
// rather than a join. The note body is free text and stays exactly as typed
// (never translated, same rule as order/task broadcast text) — h() here
// because every 'text' in this feed is rendered as HTML client-side.
$noteSql = "SELECT n.note, n.staff_only, n.created_at, u.name AS author_name
            FROM mission_activity_notes n
            LEFT JOIN users u ON u.id = n.author_id
            WHERE n.mission_id = ?";
if (!$canManageWarRoom) {
    $noteSql .= " AND n.staff_only = 0";
}
$noteSql .= " ORDER BY n.created_at DESC LIMIT 200";
$noteRows = dbFetchAll($noteSql, [$missionId]);
foreach ($noteRows as $row) {
    $events[] = [
        // The padlock is for the author's benefit, not a permission marker:
        // a volunteer never receives a staff_only row at all, so this only
        // ever shows to staff, telling them at a glance which of their own
        // entries the field cannot see.
        'icon' => $row['staff_only'] ? '🔒' : '📝',
        'text' => t('history.staff_note', [
            'author' => h($row['author_name'] ?? t('history.unknown_author', [], $viewerLang)),
            'note'   => h($row['note']),
        ], $viewerLang),
        'time' => date('d/m H:i', strtotime($row['created_at'])),
        'ts'   => strtotime($row['created_at']),
    ];
}

usort($events, fn($a, $b) => $b['ts'] <=> $a['ts']);
$events = array_slice($events, 0, 200);

echo json_encode([
    'ok'     => true,
    'events' => array_map(fn($e) => ['icon' => $e['icon'], 'text' => $e['text'], 'time' => $e['time']], $events),
]);
