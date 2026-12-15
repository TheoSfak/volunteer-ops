<?php
/**
 * VolunteerOps - Attendance Management for Mission
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

$missionId = get('mission_id');
if (!$missionId) {
    setFlash('error', 'Δεν καθορίστηκε αποστολή.');
    redirect('missions.php');
}

$mission = dbFetchOne(
    "SELECT m.*, d.name as department_name
     FROM missions m
     LEFT JOIN departments d ON m.department_id = d.id
     WHERE m.id = ? AND m.deleted_at IS NULL",
    [$missionId]
);

if (!$mission) {
    setFlash('error', 'Η αποστολή δεν βρέθηκε.');
    redirect('missions.php');
}

$pageTitle = 'Διαχείριση Παρουσιών - ' . $mission['title'];
$user = getCurrentUser();

$isResponsibleForMission = !empty($mission['responsible_user_id']) && $mission['responsible_user_id'] == $user['id'];
if (!hasPagePermission('attendance_manage') && !$isResponsibleForMission) {
    setFlash('error', 'Δεν έχετε δικαίωμα πρόσβασης.');
    redirect('missions.php');
}

function reverseShiftPointsForParticipation(array $participation): void {
    if (empty($participation['points_awarded'])) {
        return;
    }

    $pointableType = 'App\\Models\\Shift';
    $pointSums = dbFetchOne(
        "SELECT
            COALESCE(SUM(points), 0) AS total_points,
            COALESCE(SUM(CASE WHEN created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN points ELSE 0 END), 0) AS monthly_points
         FROM volunteer_points
         WHERE user_id = ?
           AND reason = ?
           AND pointable_type = ?
           AND pointable_id = ?",
        [$participation['volunteer_id'], 'SHIFT_COMPLETED', $pointableType, $participation['shift_id']]
    );

    $totalPoints = (int)($pointSums['total_points'] ?? 0);
    $monthlyPoints = (int)($pointSums['monthly_points'] ?? 0);

    if ($totalPoints > 0 || $monthlyPoints > 0) {
        dbExecute(
            "UPDATE users
             SET total_points = GREATEST(total_points - ?, 0),
                 monthly_points = GREATEST(monthly_points - ?, 0),
                 updated_at = NOW()
             WHERE id = ?",
            [$totalPoints, $monthlyPoints, $participation['volunteer_id']]
        );
    }

    dbExecute(
        "DELETE FROM volunteer_points
         WHERE user_id = ?
           AND reason = ?
           AND pointable_type = ?
           AND pointable_id = ?",
        [$participation['volunteer_id'], 'SHIFT_COMPLETED', $pointableType, $participation['shift_id']]
    );

    dbExecute("UPDATE participation_requests SET points_awarded = 0, updated_at = NOW() WHERE id = ?", [$participation['id']]);
}

// Get all shifts with approved participants
$shifts = dbFetchAll(
    "SELECT s.*, 
            (SELECT COUNT(*) FROM participation_requests WHERE shift_id = s.id AND status = ?) as approved_count,
            (SELECT COUNT(*) FROM participation_requests WHERE shift_id = s.id AND status = ? AND attended = 1) as attended_count
     FROM shifts s
     WHERE s.mission_id = ?
     ORDER BY s.start_time ASC",
    [PARTICIPATION_APPROVED, PARTICIPATION_APPROVED, $missionId]
);

// Get all approved participants grouped by shift
$participants = dbFetchAll(
    "SELECT pr.*, u.name, u.email, u.phone, u.volunteer_type, u.position_id, s.start_time, s.end_time, s.id as shift_id
     FROM participation_requests pr
     JOIN users u ON pr.volunteer_id = u.id
     JOIN shifts s ON pr.shift_id = s.id
     WHERE s.mission_id = ? AND pr.status = ?
     ORDER BY s.start_time ASC, u.name ASC",
    [$missionId, PARTICIPATION_APPROVED]
);

// Per-participant mission-type override dropdown (same feature as shift-view.php):
// each participant's hours on this mission can count under a different
// mission_types row than the mission itself.
$missionTypeOptions = dbFetchAll("SELECT id, name FROM mission_types WHERE is_active = 1 ORDER BY sort_order");
$missionTypeId = (int) $mission['mission_type_id'];
foreach ($participants as &$p) {
    $p['effective_mission_type_id'] = $p['override_mission_type_id']
        ?: ($missionTypeId === getSchoolTrainingMissionTypeId() ? defaultSchoolTrainingMissionTypeId($p) : $missionTypeId);
}
unset($p);

// Handle attendance update
if (isPost()) {
    verifyCsrf();
    $action = post('action');
    
    if ($action === 'update_attendance') {
        $participationId = post('participation_id');
        $attended = post('attended') ? 1 : 0;
        $participation = dbFetchOne(
            "SELECT pr.*, s.id AS shift_id, s.start_time, s.end_time
             FROM participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             WHERE pr.id = ?",
            [$participationId]
        );
        if (!$participation) {
            setFlash('error', 'Η συμμετοχή δεν βρέθηκε.');
            redirect('attendance.php?mission_id=' . $missionId);
        }

        $shiftHours = max(0, round((strtotime($participation['end_time']) - strtotime($participation['start_time'])) / 3600, 2));
        $postedHours = post('actual_hours');
        $actualHours = $attended ? ((float)$postedHours > 0 ? $postedHours : $shiftHours) : null;
        $actualStartTime = $attended ? (post('actual_start_time') ?: date('H:i:s', strtotime($participation['start_time']))) : null;
        $actualEndTime = $attended ? (post('actual_end_time') ?: date('H:i:s', strtotime($participation['end_time']))) : null;
        $adminNotes = post('admin_notes');

        $pdo = db();
        $pdo->beginTransaction();
        try {
            if (!$attended) {
                reverseShiftPointsForParticipation($participation);
            }

            dbExecute(
                "UPDATE participation_requests SET
                    attended = ?,
                    actual_hours = ?,
                    actual_start_time = ?,
                    actual_end_time = ?,
                    admin_notes = ?,
                    points_awarded = IF(? = 0, 0, points_awarded),
                    attendance_confirmed_at = NOW(),
                    attendance_confirmed_by = ?,
                    updated_at = NOW()
                 WHERE id = ?",
                [$attended, $actualHours, $actualStartTime, $actualEndTime, $adminNotes, $attended, $user['id'], $participationId]
            );
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            setFlash('error', 'Σφάλμα κατά την ενημέρωση παρουσίας.');
            redirect('attendance.php?mission_id=' . $missionId);
        }
        
        logAudit('update_attendance', 'participation_requests', $participationId);
        setFlash('success', 'Η παρουσία ενημερώθηκε.');
        redirect('attendance.php?mission_id=' . $missionId);
    }
    
    if ($action === 'bulk_attendance') {
        $shiftId = post('shift_id');
        $attendedIds = post('attended', []);
        
        // Get all approved for this shift
        $approvedIds = dbFetchAll(
            "SELECT pr.*, s.id AS shift_id, s.start_time, s.end_time
             FROM participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             WHERE pr.shift_id = ? AND pr.status = ?",
            [$shiftId, PARTICIPATION_APPROVED]
        );

        $attendedIdSet = array_flip(array_map('strval', $attendedIds));
        $pdo = db();
        $pdo->beginTransaction();
        try {
            foreach ($approvedIds as $row) {
                $attended = isset($attendedIdSet[(string)$row['id']]) ? 1 : 0;
                if ($attended) {
                    dbExecute(
                        "UPDATE participation_requests pr
                         JOIN shifts s ON s.id = pr.shift_id
                         SET pr.attended = 1,
                             pr.actual_hours = COALESCE(NULLIF(pr.actual_hours, 0), ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
                             pr.actual_start_time = COALESCE(pr.actual_start_time, TIME(s.start_time)),
                             pr.actual_end_time = COALESCE(pr.actual_end_time, TIME(s.end_time)),
                             pr.attendance_confirmed_at = NOW(),
                             pr.attendance_confirmed_by = ?,
                             pr.updated_at = NOW()
                         WHERE pr.id = ?",
                        [$user['id'], $row['id']]
                    );
                } else {
                    reverseShiftPointsForParticipation($row);
                    dbExecute(
                        "UPDATE participation_requests
                         SET attended = 0,
                             actual_hours = NULL,
                             actual_start_time = NULL,
                             actual_end_time = NULL,
                             points_awarded = 0,
                             attendance_confirmed_at = NOW(),
                             attendance_confirmed_by = ?,
                             updated_at = NOW()
                         WHERE id = ?",
                        [$user['id'], $row['id']]
                    );
                }
            }
            $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            setFlash('error', 'Σφάλμα κατά τη μαζική ενημέρωση παρουσιών.');
            redirect('attendance.php?mission_id=' . $missionId);
        }
        
        logAudit('bulk_attendance', 'shifts', $shiftId);
        setFlash('success', 'Οι παρουσίες αποθηκεύτηκαν.');
        redirect('attendance.php?mission_id=' . $missionId);
    }
    
    if ($action === 'award_points') {
        $shiftId = post('shift_id');
        
        // Get attended participants who haven't been awarded points yet
        $toAward = dbFetchAll(
            "SELECT pr.*, s.start_time, s.end_time
             FROM participation_requests pr
             JOIN shifts s ON pr.shift_id = s.id
             WHERE pr.shift_id = ? AND pr.status = ? AND pr.attended = 1 AND pr.points_awarded = 0 AND pr.is_training = 0",
            [$shiftId, PARTICIPATION_APPROVED]
        );
        
        $pointsAwarded = 0;
        $pdo = db();
        $pdo->beginTransaction();
        try {
        foreach ($toAward as $pr) {
            // Calculate hours
            $hours = $pr['actual_hours'];
            if (!$hours) {
                $start = new DateTime($pr['start_time']);
                $end = new DateTime($pr['end_time']);
                $hours = ($end->getTimestamp() - $start->getTimestamp()) / 3600;
            }
            
            // Base points
            $points = round($hours * POINTS_PER_HOUR);
            
            // Award points
            dbInsert(
                "INSERT INTO volunteer_points (user_id, points, reason, description, pointable_type, pointable_id, created_at) 
                 VALUES (?, ?, ?, ?, ?, ?, NOW())",
                [$pr['volunteer_id'], $points, 'SHIFT_COMPLETED', 'Βάρδια: ' . $mission['title'], 'App\\Models\\Shift', $shiftId]
            );
            
            // Update user total points
            dbExecute(
                "UPDATE users SET total_points = total_points + ?, monthly_points = monthly_points + ? WHERE id = ?",
                [$points, $points, $pr['volunteer_id']]
            );
            
            // Mark as awarded
            dbExecute("UPDATE participation_requests SET points_awarded = 1 WHERE id = ?", [$pr['id']]);
            
            $pointsAwarded++;
        }
        
        $pdo->commit();
        } catch (Exception $e) {
            $pdo->rollBack();
            setFlash('error', 'Σφάλμα κατά την απονομή πόντων.');
            redirect('attendance.php?mission_id=' . $missionId);
        }

        if ($pointsAwarded > 0) {
            setFlash('success', "Απονεμήθηκαν πόντοι σε $pointsAwarded εθελοντές.");
        } else {
            setFlash('info', 'Δεν υπάρχουν εθελοντές για απονομή πόντων.');
        }
        redirect('attendance.php?mission_id=' . $missionId);
    }

    if ($action === 'update_mission_type_override') {
        $participationId = post('participation_id');
        // Empty value = "Προεπιλογή (αυτόματο)" — clear the override and fall
        // back to the mission's own type / role-based default.
        $overrideTypeId = post('override_mission_type_id') !== '' ? (int) post('override_mission_type_id') : null;
        if ($overrideTypeId !== null && !dbFetchOne("SELECT id FROM mission_types WHERE id = ? AND is_active = 1", [$overrideTypeId])) {
            setFlash('error', 'Μη έγκυρος τύπος αποστολής.');
            redirect('attendance.php?mission_id=' . $missionId);
        }

        dbExecute(
            "UPDATE participation_requests pr
             JOIN shifts s ON s.id = pr.shift_id
             SET pr.override_mission_type_id = ?, pr.updated_at = NOW()
             WHERE pr.id = ? AND s.mission_id = ?",
            [$overrideTypeId, $participationId, $missionId]
        );
        logAudit('update_mission_type_override', 'participation_requests', $participationId);
        setFlash('success', 'Ο τύπος ωρών ενημερώθηκε.');
        redirect('attendance.php?mission_id=' . $missionId);
    }
}

$clockMission = $mission; // the clock strip names its prefecture (includes/clock-place.php)
include __DIR__ . '/includes/header.php';
?>

<style>
@media (max-width: 767.98px) {
    .attendance-page-header {
        flex-direction: column;
        align-items: stretch !important;
        gap: .75rem;
    }
    .attendance-page-header > .btn { width: 100%; }
    .attendance-mission-meta { margin-top: .75rem; text-align: left !important; }
    .attendance-shift-summary {
        flex-direction: column;
        align-items: flex-start !important;
        gap: .5rem;
    }
    .attendance-shift-summary > div { width: 100%; }
    .attendance-shift-summary .badge,
    .attendance-shift-summary .text-muted { margin-left: 0 !important; margin-right: .25rem; }
    .accordion-button { align-items: flex-start; }
    .accordion-body { padding: .85rem; }
    .attendance-table,
    .attendance-table tbody { display: block; width: 100%; }
    .attendance-table thead { display: none; }
    .attendance-table tbody { display: grid; gap: .75rem; }
    .attendance-table tr {
        display: block;
        border: 1px solid var(--bs-border-color);
        border-radius: .75rem;
        background: var(--bs-body-bg);
        padding: .25rem .85rem;
        box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .04);
    }
    .attendance-table td {
        display: block;
        position: relative;
        width: 100%;
        min-height: 2.6rem;
        padding: .65rem 0 .65rem 40% !important;
        text-align: right;
        border-bottom: 1px solid var(--bs-border-color);
        overflow-wrap: anywhere;
    }
    .attendance-table td:last-child { border-bottom: 0; }
    .attendance-table td::before {
        content: attr(data-label);
        position: absolute;
        top: .65rem;
        left: 0;
        width: 36%;
        color: var(--bs-secondary-color);
        font-weight: 600;
        text-align: left;
    }
    .attendance-table td small { text-align: right; }
    .attendance-table .badge { white-space: normal; }
    .attendance-save-actions,
    .attendance-save-actions .btn { width: 100%; }
}
</style>

<div class="d-flex justify-content-between align-items-center mb-4 attendance-page-header">
    <div>
        <h1 class="h3 mb-0">
            <i class="bi bi-clipboard-check me-2"></i>Διαχείριση Παρουσιών
        </h1>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-0">
                <li class="breadcrumb-item"><a href="missions.php">Αποστολές</a></li>
                <li class="breadcrumb-item"><a href="mission-view.php?id=<?= $missionId ?>"><?= h($mission['title']) ?></a></li>
                <li class="breadcrumb-item active">Παρουσίες</li>
            </ol>
        </nav>
    </div>
    <a href="mission-view.php?id=<?= $missionId ?>" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Πίσω
    </a>
</div>

<?= showFlash() ?>

<!-- Mission Summary -->
<div class="card mb-4">
    <div class="card-body">
        <div class="row align-items-center">
            <div class="col-md-6">
                <h4 class="mb-1"><?= h($mission['title']) ?></h4>
                <p class="text-muted mb-0">
                    <i class="bi bi-building me-1"></i><?= h($mission['department_name'] ?? '-') ?>
                    &nbsp;|&nbsp;
                    <i class="bi bi-geo-alt me-1"></i><?= h($mission['location']) ?>
                </p>
            </div>
            <div class="col-md-6 text-md-end attendance-mission-meta">
                <?= statusBadge($mission['status']) ?>
                <span class="ms-2 text-muted">
                    <?= formatDateTime($mission['start_datetime']) ?> - <?= formatDateTime($mission['end_datetime']) ?>
                </span>
            </div>
        </div>
    </div>
</div>

<!-- Shifts Accordion -->
<?php if (empty($shifts)): ?>
    <div class="alert alert-info">
        <i class="bi bi-info-circle me-2"></i>Δεν υπάρχουν βάρδιες σε αυτή την αποστολή.
    </div>
<?php else: ?>
    <div class="accordion" id="shiftsAccordion">
        <?php foreach ($shifts as $index => $shift): ?>
            <?php 
            $shiftParticipants = array_filter($participants, fn($p) => $p['shift_id'] == $shift['id']);
            $shiftStart = new DateTime($shift['start_time']);
            $shiftEnd = new DateTime($shift['end_time']);
            $shiftHours = round(($shiftEnd->getTimestamp() - $shiftStart->getTimestamp()) / 3600, 1);
            $isPast = $shiftEnd < new DateTime() || in_array($mission['status'], [STATUS_CLOSED, STATUS_COMPLETED]);
            ?>
            <div class="accordion-item">
                <h2 class="accordion-header">
                    <button class="accordion-button <?= $index > 0 ? 'collapsed' : '' ?>" type="button" 
                            data-bs-toggle="collapse" data-bs-target="#shift<?= $shift['id'] ?>">
                        <div class="d-flex justify-content-between align-items-center w-100 me-3 attendance-shift-summary">
                            <div>
                                <strong><?= formatDateGreek($shift['start_time']) ?></strong>
                                <span class="text-muted ms-2">
                                    <?= date('H:i', strtotime($shift['start_time'])) ?> - <?= date('H:i', strtotime($shift['end_time'])) ?>
                                </span>
                                <span class="badge bg-secondary ms-2"><?= $shiftHours ?> ώρες</span>
                            </div>
                            <div>
                                <span class="badge bg-primary"><?= $shift['approved_count'] ?> εγκεκριμένοι</span>
                                <span class="badge bg-success"><?= $shift['attended_count'] ?> παρόντες</span>
                            </div>
                        </div>
                    </button>
                </h2>
                <div id="shift<?= $shift['id'] ?>" class="accordion-collapse collapse <?= $index === 0 ? 'show' : '' ?>">
                    <div class="accordion-body">
                        <?php if (empty($shiftParticipants)): ?>
                            <p class="text-muted text-center py-3">Δεν υπάρχουν εγκεκριμένες συμμετοχές.</p>
                        <?php else: ?>
                            <!-- Bulk Actions -->
                            <?php if ($isPast): ?>
                            <div class="d-flex justify-content-between mb-3">
                                <?php if (getSetting('points_enabled', '1') === '1'): ?>
                                <form method="post" class="d-inline">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="award_points">
                                    <input type="hidden" name="shift_id" value="<?= $shift['id'] ?>">
                                    <button type="submit" class="btn btn-warning btn-sm" 
                                            onclick="return confirm('Απονομή πόντων σε όλους τους παρόντες;')">
                                        <i class="bi bi-star me-1"></i>Απονομή Πόντων
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                            
                            <!-- Participants Table -->
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="bulk_attendance">
                                <input type="hidden" name="shift_id" value="<?= $shift['id'] ?>">

                                <label class="btn btn-sm btn-outline-secondary d-md-none mb-3 text-start w-100">
                                    <input type="checkbox" class="form-check-input me-1"
                                           onchange="toggleAll(this, <?= $shift['id'] ?>)"> Επιλογή όλων
                                </label>
                                
                                <table class="table table-hover attendance-table">
                                    <thead>
                                        <tr>
                                            <th style="width: 50px;">
                                                <input type="checkbox" class="form-check-input" 
                                                       onchange="toggleAll(this, <?= $shift['id'] ?>)">
                                            </th>
                                            <th>Εθελοντής</th>
                                            <th>QR Συμμετοχής</th>
                                            <th>QR Παρουσίας</th>
                                            <th>Είδος Αποστολής</th>
                                            <th>Παρουσία</th>
                                            <?php if (getSetting('points_enabled', '1') === '1'): ?>
                                            <th>Πόντοι</th>
                                            <?php endif; ?>
                                            <th>Ενέργειες</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($shiftParticipants as $p): ?>
                                        <tr>
                                            <td data-label="Επιλογή">
                                                <input type="checkbox" class="form-check-input shift-<?= $shift['id'] ?>" 
                                                       name="attended[]" value="<?= $p['id'] ?>" 
                                                       <?= $p['attended'] ? 'checked' : '' ?>>
                                            </td>
                                            <td data-label="Εθελοντής">
                                                <strong><?= h($p['name']) ?></strong>
                                            </td>
                                            <?php $joinedByQr = !empty($p['decided_at']) && (int) ($p['decided_by'] ?? 0) === (int) $p['volunteer_id']; ?>
                                            <td data-label="QR Συμμετοχής">
                                                <?php if ($joinedByQr): ?>
                                                    <small style="color:#0d6efd;">
                                                        <i class="bi bi-qr-code me-1"></i><?= h(formatDateTime($p['decided_at'], 'H:i')) ?>
                                                        <br><?= h(formatDate($p['decided_at'])) ?>
                                                    </small>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="QR Παρουσίας">
                                                <?php if (!empty($p['attendance_confirmed_at'])): ?>
                                                    <?php $confirmedByVolunteer = (int) ($p['attendance_confirmed_by'] ?? 0) === (int) $p['volunteer_id']; ?>
                                                    <small class="<?= $confirmedByVolunteer ? '' : 'text-muted' ?>" style="<?= $confirmedByVolunteer ? 'color:#0dcaf0;' : '' ?>">
                                                        <i class="bi <?= $confirmedByVolunteer ? 'bi-qr-code' : 'bi-clipboard-check' ?> me-1"></i><?= h(formatDateTime($p['attendance_confirmed_at'], 'H:i')) ?>
                                                        <br><?= h(formatDate($p['attendance_confirmed_at'])) ?>
                                                    </small>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td data-label="Είδος Αποστολής">
                                                <form method="post" class="d-inline">
                                                    <?= csrfField() ?>
                                                    <input type="hidden" name="action" value="update_mission_type_override">
                                                    <input type="hidden" name="participation_id" value="<?= (int) $p['id'] ?>">
                                                    <select name="override_mission_type_id" class="form-select form-select-sm" style="font-size:.75rem; min-width: 150px;"
                                                            onchange="this.form.submit()" title="Τύπος ωρών για τα προσωπικά στατιστικά αυτού του ατόμου">
                                                        <option value="" <?= $p['override_mission_type_id'] === null ? 'selected' : '' ?>>
                                                            Προεπιλογή<?php
                                                                foreach ($missionTypeOptions as $mt) {
                                                                    if ((int) $mt['id'] === (int) $p['effective_mission_type_id']) {
                                                                        echo ' (' . h($mt['name']) . ')';
                                                                        break;
                                                                    }
                                                                }
                                                            ?></option>
                                                        <?php foreach ($missionTypeOptions as $mt): ?>
                                                        <option value="<?= (int) $mt['id'] ?>" <?= (int) ($p['override_mission_type_id'] ?? 0) === (int) $mt['id'] ? 'selected' : '' ?>><?= h($mt['name']) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </form>
                                            </td>
                                            <td data-label="Παρουσία">
                                                <?php if ($p['attended']): ?>
                                                    <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i>Παρών</span>
                                                    <?php if ($p['actual_hours']): ?>
                                                        <br><small class="text-muted"><?= $p['actual_hours'] ?> ώρες</small>
                                                    <?php endif; ?>
                                                <?php elseif (!empty($p['attendance_confirmed_at'])): ?>
                                                    <span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Απών</span>
                                                    <br><small class="text-muted">Ελέγχθηκε: <?= formatDateTime($p['attendance_confirmed_at']) ?></small>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">Εκκρεμεί</span>
                                                <?php endif; ?>
                                            </td>
                                            <?php if (getSetting('points_enabled', '1') === '1'): ?>
                                            <td data-label="Πόντοι">
                                                <?php if ($p['points_awarded']): ?>
                                                    <span class="badge bg-warning text-dark"><i class="bi bi-star-fill me-1"></i>Απονεμήθηκαν</span>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <?php endif; ?>
                                            <td data-label="Ενέργειες">
                                                <button type="button" class="btn btn-sm btn-outline-primary" 
                                                        data-bs-toggle="modal" data-bs-target="#editModal"
                                                        onclick="editAttendance(<?= htmlspecialchars(json_encode($p)) ?>, <?= $shiftHours ?>)">
                                                    <i class="bi bi-pencil"></i>
                                                </button>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                                
                                <?php if ($isPast): ?>
                                <div class="text-end attendance-save-actions">
                                    <button type="submit" class="btn btn-primary">
                                        <i class="bi bi-save me-1"></i>Αποθήκευση Παρουσιών
                                    </button>
                                </div>
                                <?php endif; ?>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<!-- Edit Attendance Modal -->
<div class="modal fade" id="editModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_attendance">
                <input type="hidden" name="participation_id" id="editParticipationId">
                
                <div class="modal-header">
                    <h5 class="modal-title">Επεξεργασία Παρουσίας</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-3"><strong id="editVolunteerName"></strong></p>
                    
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" name="attended" id="editAttended" value="1">
                        <label class="form-check-label" for="editAttended">Παρών/Παρούσα</label>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-4">
                            <label class="form-label">Πραγματικές Ώρες</label>
                            <input type="number" class="form-control" name="actual_hours" id="editActualHours" 
                                   step="0.01" min="0" max="24">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Ώρα Άφιξης</label>
                            <input type="time" class="form-control" name="actual_start_time" id="editStartTime">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Ώρα Αποχώρησης</label>
                            <input type="time" class="form-control" name="actual_end_time" id="editEndTime">
                        </div>
                    </div>
                    
                    <div class="mt-3">
                        <label class="form-label">Σημειώσεις Διαχειριστή</label>
                        <textarea class="form-control" name="admin_notes" id="editNotes" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-primary">Αποθήκευση</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function toggleAll(checkbox, shiftId) {
    document.querySelectorAll('.shift-' + shiftId).forEach(cb => {
        cb.checked = checkbox.checked;
    });
}

function editAttendance(p, defaultHours) {
    document.getElementById('editParticipationId').value = p.id;
    document.getElementById('editVolunteerName').textContent = p.name;
    document.getElementById('editAttended').checked = p.attended == 1;
    document.getElementById('editActualHours').value = p.actual_hours || defaultHours;
    document.getElementById('editStartTime').value = p.actual_start_time || '';
    document.getElementById('editEndTime').value = p.actual_end_time || '';
    document.getElementById('editNotes').value = p.admin_notes || '';
}
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
