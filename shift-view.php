<?php
/**
 * VolunteerOps - Shift View & Manage Participants
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/shift-swap-functions.php';
require_once __DIR__ . '/includes/fleet-functions.php';
requireLogin();

$id = (int) get('id');
if (!$id) {
    redirect('shifts.php');
}

$shift = dbFetchOne(
    "SELECT s.*, m.title as mission_title, m.status as mission_status, m.department_id,
            m.description, m.location, m.end_datetime as mission_end_datetime,
            m.mission_type_id, m.responsible_user_id, m.is_locked as mission_is_locked,
            m.latitude as mission_latitude, m.longitude as mission_longitude, m.is_training
     FROM shifts s
     JOIN missions m ON s.mission_id = m.id
     WHERE s.id = ?",
    [$id]
);

if (!$shift) {
    setFlash('error', 'Η βάρδια δεν βρέθηκε.');
    redirect('shifts.php');
}

// Participant-facing messages (email, in-app, calendar title) name a drill as such.
$missionLabel = trainingTitlePrefix($shift) . $shift['mission_title'];
$pageTitle = $shift['mission_title'] . ' - ' . formatDateTime($shift['start_time']);
$user = getCurrentUser();
$missionCompleted = ($shift['mission_status'] === STATUS_COMPLETED);

// Τ.Ε.Π.: αποκλεισμός βάρδιας Τ.Ε.Π. για μη-εξουσιοδοτημένους
$missionTypeId = (int) $shift['mission_type_id'];
$missionResponsible = (int) $shift['responsible_user_id'];
if (isTepMission($missionTypeId) && !canSeeTep($missionResponsible)) {
    setFlash('error', 'Δεν έχετε πρόσβαση σε βάρδιες αποστολών Τ.Ε.Π.');
    redirect('missions.php');
}
$canManage = isAdmin() && !$missionCompleted;

// Get participants
$participants = dbFetchAll(
    // The volunteer's own team (Επίδρασις, ΕΟΔ, a partner organisation...), the
    // same COALESCE(volunteer_teams, mission_visitor_tags) the volunteers list reads.
    "SELECT pr.*, u.name, u.email, u.phone, u.volunteer_type, u.is_external, u.guest_country_code, u.position_id,
            COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color
     FROM participation_requests pr
     JOIN users u ON pr.volunteer_id = u.id
     LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
     LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
     WHERE pr.shift_id = ?
     ORDER BY pr.status ASC, pr.created_at ASC",
    [$id]
);

// Per-participant mission-type override dropdown (card footer below): each
// participant's hours on THIS mission can count under a different
// mission_types row than the mission itself — defaults to the mission's own
// type, except on a «Εκπαίδευση Σχολής» mission where it defaults per the
// participant's role (see defaultSchoolTrainingMissionTypeId).
$missionTypeOptions = dbFetchAll("SELECT id, name FROM mission_types WHERE is_active = 1 ORDER BY sort_order");
foreach ($participants as &$p) {
    $p['effective_mission_type_id'] = $p['override_mission_type_id']
        ?: ($missionTypeId === getSchoolTrainingMissionTypeId() ? defaultSchoolTrainingMissionTypeId($p) : $missionTypeId);
}
unset($p);

$shiftVehicles = getShiftVehicles($id);

// QR check-in feature flag
$qrEnabled = getSetting('qr_checkin_enabled', '0') === '1';

// Check if current user has applied (checked for all roles including admin)
$myParticipation = null;
foreach ($participants as $p) {
    if ($p['volunteer_id'] == $user['id']) {
        $myParticipation = $p;
        break;
    }
}

// Handle actions
if (isPost()) {
    verifyCsrf();
    $action = post('action');
    $prId = post('participation_id');

    // Block all management actions when mission is COMPLETED
    $adminActions = ['approve', 'reject', 'reactivate', 'mark_attended', 'delete', 'add_volunteer', 'update_notes', 'update_mission_type_override', 'approve_swap', 'reject_swap', 'delete_participation', 'bulk_participation'];
    if ($missionCompleted && in_array($action, $adminActions)) {
        setFlash('error', 'Η αποστολή είναι ολοκληρωμένη. Αλλάξτε πρώτα την κατάσταση σε «Κλειστή» για να κάνετε αλλαγές.');
        redirect('shift-view.php?id=' . $id);
    }

    switch ($action) {
        case 'apply':
            $missionExpired = in_array($shift['mission_status'], [STATUS_OPEN, STATUS_CLOSED]) && strtotime($shift['mission_end_datetime']) < time();
            if ($missionExpired && !isAdmin()) {
                setFlash('error', 'Η αποστολή είναι ακόμα ανοιχτή αλλά ο χρόνος διεξαγωγής έχει παρέλθει. Δεν μπορείτε να υποβάλετε αίτηση.');
            } elseif (!empty($shift['mission_is_locked']) && !isAdmin()) {
                setFlash('error', 'Σε αυτή την αποστολή μόνο ο διαχειριστής μπορεί να προσθέσει εθελοντές.');
            } elseif ($shift['mission_status'] !== STATUS_OPEN) {
                setFlash('error', 'Η αποστολή δεν δέχεται αιτήσεις.');
            } elseif ($myParticipation) {
                setFlash('error', 'Έχετε ήδη υποβάλει αίτηση.');
            } else {
                dbInsert(
                    "INSERT INTO participation_requests 
                     (shift_id, volunteer_id, status, notes, created_at, updated_at)
                     VALUES (?, ?, ?, ?, NOW(), NOW())",
                    [$id, $user['id'], PARTICIPATION_PENDING, post('notes')]
                );
                logAudit('apply', 'participation_requests', null, "Shift $id");
                setFlash('success', 'Η αίτησή σας υποβλήθηκε.');
            }
            break;
            
        case 'cancel':
            if ($myParticipation && $myParticipation['status'] === PARTICIPATION_PENDING) {
                dbExecute(
                    "UPDATE participation_requests SET status = '" . PARTICIPATION_CANCELED_BY_USER . "', updated_at = NOW() WHERE id = ?",
                    [$myParticipation['id']]
                );
                logAudit('cancel', 'participation_requests', $myParticipation['id']);
                setFlash('success', 'Η αίτησή σας ακυρώθηκε.');
            }
            break;
            
        case 'approve':
            if ($canManage) {
                // Get participation and volunteer info for notification
                $prInfo = dbFetchOne(
                    "SELECT pr.volunteer_id, u.name, u.email 
                     FROM participation_requests pr 
                     JOIN users u ON pr.volunteer_id = u.id 
                     WHERE pr.id = ?",
                    [$prId]
                );
                
                dbExecute(
                    "UPDATE participation_requests SET status = ?, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
                    [PARTICIPATION_APPROVED, $user['id'], $prId]
                );
                
                // Send notification
                if ($prInfo && isNotificationEnabled('participation_approved')) {
                    $gcalLink = buildGcalLink($missionLabel, $shift['start_time'], $shift['end_time'], $shift['location'] ?: '');
                    // Send email
                    sendNotificationEmail('participation_approved', $prInfo['email'], [
                        'user_name'     => $prInfo['name'],
                        'mission_title' => $missionLabel,
                        'shift_date'    => formatDateTime($shift['start_time'], 'd/m/Y'),
                        'shift_time'    => formatDateTime($shift['start_time'], 'H:i'),
                        'location'      => $shift['location'] ?: 'Θα ανακοινωθεί',
                        'gcal_link'     => $gcalLink,
                    ]);
                    
                    // Send in-app notification
                    sendNotification(
                        $prInfo['volunteer_id'],
                        'Η αίτησή σας εγκρίθηκε',
                        'Η αίτησή σας για τη βάρδια "' . $missionLabel . '" στις ' . 
                        formatDateTime($shift['start_time']) . ' εγκρίθηκε.',
                        'success',
                        '',
                        ['url' => 'shift-view.php?id=' . $id]
                    );
                }
                
                logAudit('approve', 'participation_requests', $prId);
                setFlash('success', 'Η αίτηση εγκρίθηκε.');
            }
            break;
            
        case 'reject':
            if ($canManage) {
                $reason = post('reason');
                
                // Get volunteer info for notification
                $prInfo = dbFetchOne(
                    "SELECT pr.volunteer_id, u.name FROM participation_requests pr JOIN users u ON pr.volunteer_id = u.id WHERE pr.id = ?",
                    [$prId]
                );
                
                dbExecute(
                    "UPDATE participation_requests SET status = '" . PARTICIPATION_REJECTED . "', rejection_reason = ?, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
                    [$reason, $user['id'], $prId]
                );
                
                // Send notification to volunteer
                if ($prInfo && isNotificationEnabled('participation_rejected')) {
                    // Get volunteer email
                    $volunteer = dbFetchOne("SELECT name, email FROM users WHERE id = ?", [$prInfo['volunteer_id']]);
                    
                    // Send email
                    sendNotificationEmail('participation_rejected', $volunteer['email'], [
                        'user_name' => $volunteer['name'],
                        'mission_title' => $missionLabel,
                        'shift_date' => formatDateTime($shift['start_time'], 'd/m/Y'),
                        'rejection_reason' => $reason ?: 'Δεν αναφέρθηκε λόγος'
                    ]);
                    
                    // Send in-app notification
                    $message = 'Η αίτηση συμμετοχής σας στη βάρδια "' . $missionLabel . '" (' . formatDateTime($shift['start_time']) . ') απορρίφθηκε.';
                    if ($reason) {
                        $message .= ' Αιτία: ' . $reason;
                    }
                    dbInsert(
                        "INSERT INTO notifications (user_id, type, title, message, data, created_at) VALUES (?, 'participation_rejected', ?, ?, ?, NOW())",
                        [
                            $prInfo['volunteer_id'],
                            'Απόρριψη Αίτησης',
                            $message,
                            json_encode(['shift_id' => $id, 'reason' => $reason])
                        ]
                    );
                }
                
                logAudit('reject', 'participation_requests', $prId, $reason);
                setFlash('success', 'Η αίτηση απορρίφθηκε και ο εθελοντής ειδοποιήθηκε.');
            }
            break;

        case 'reactivate':
            if ($canManage) {
                $pr = dbFetchOne(
                    "SELECT pr.*, u.name, u.email FROM participation_requests pr JOIN users u ON pr.volunteer_id = u.id WHERE pr.id = ?",
                    [$prId]
                );

                if (!$pr) {
                    setFlash('error', 'Δεν βρέθηκε η αίτηση.');
                } else {
                    dbExecute(
                        "UPDATE participation_requests SET status = ?, rejection_reason = NULL, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
                        [PARTICIPATION_APPROVED, $user['id'], $prId]
                    );

                    // Send email notification (reuse participation_approved template)
                    if (isNotificationEnabled('participation_approved')) {
                        $gcalLink = buildGcalLink($missionLabel, $shift['start_time'], $shift['end_time'], $shift['location'] ?: '');
                        sendNotificationEmail('participation_approved', $pr['email'], [
                            'user_name'     => $pr['name'],
                            'mission_title' => $missionLabel,
                            'shift_date'    => formatDateTime($shift['start_time'], 'd/m/Y'),
                            'shift_time'    => formatDateTime($shift['start_time'], 'H:i'),
                            'location'      => $shift['location'] ?: 'Θα ανακοινωθεί',
                            'gcal_link'     => $gcalLink,
                        ]);
                    }

                    // In-app notification
                    sendNotification(
                        (int) $pr['volunteer_id'],
                        'Επανενεργοποίηση Συμμετοχής',
                        'Η συμμετοχή σας στη βάρδια "' . $missionLabel . '" (' . formatDateTime($shift['start_time']) . ') επανενεργοποιήθηκε και είναι πλέον εγκεκριμένη.',
                        'success',
                        '',
                        ['url' => 'shift-view.php?id=' . $id]
                    );

                    logAudit('reactivate', 'participation_requests', $prId, "Volunteer: {$pr['volunteer_id']}");
                    setFlash('success', 'Ο εθελοντής επανενεργοποιήθηκε και ειδοποιήθηκε.');
                }
            }
            break;
            
        case 'mark_attended':
            if ($canManage) {
                $actualHours = (float) post('actual_hours');

                // Only an approved sign-up of THIS shift, and only once: a repeated
                // POST used to award the points a second time.
                $pr = dbFetchOne(
                    "SELECT * FROM participation_requests WHERE id = ? AND shift_id = ? AND status = ?",
                    [(int) $prId, $id, PARTICIPATION_APPROVED]
                );
                if (!$pr) {
                    setFlash('error', 'Δεν βρέθηκε εγκεκριμένη συμμετοχή σε αυτή τη βάρδια.');
                    break;
                }
                if (!empty($pr['attended'])) {
                    setFlash('warning', 'Η παρουσία έχει ήδη καταγραφεί.');
                    break;
                }

                db()->beginTransaction();
                try {
                    recordManualAttendance((int) $prId, (int) $id, (int) $user['id'], $actualHours);

                    // Award points
                    if (getSetting('points_enabled', '1') === '1' && empty($pr['is_training'])) {
                        $hours = $actualHours ?: calculateShiftHours($shift);
                        $points = calculatePoints($shift, $hours);

                        dbInsert(
                            "INSERT INTO volunteer_points 
                             (user_id, points, reason, description, pointable_type, pointable_id, created_at)
                             VALUES (?, ?, ?, ?, 'App\\\\Models\\\\Shift', ?, NOW())",
                            [$pr['volunteer_id'], $points, 'shift_attendance', "Βάρδια: " . $shift['mission_title'], $id]
                        );

                        dbExecute(
                            "UPDATE users SET total_points = total_points + ? WHERE id = ?",
                            [$points, $pr['volunteer_id']]
                        );

                        logAudit('mark_attended', 'participation_requests', $prId, "Points: $points");
                    }
                    db()->commit();

                    // Check and award any newly earned achievements for the volunteer
                    if ($pr) {
                        checkAndAwardAchievements((int)$pr['volunteer_id']);
                    }

                    setFlash('success', !empty($pr['is_training']) ? 'Η παρουσία καταγράφηκε (εκπαιδευτική άσκηση, χωρίς πόντους).' : (getSetting('points_enabled', '1') === '1' ? 'Η παρουσία καταγράφηκε και δόθηκαν πόντοι.' : 'Η παρουσία καταγράφηκε επιτυχώς.'));
                } catch (Exception $e) {
                    db()->rollBack();
                    setFlash('error', 'Σφάλμα κατά την καταγραφή παρουσίας. Παρακαλώ δοκιμάστε ξανά.');
                }
            }
            break;

        case 'self_checkin':
            // Shift leader or admin self check-in via the "Είμαι Παρών" button
            if ($qrEnabled && isAdmin()) {
                $selfPr = dbFetchOne(
                    "SELECT * FROM participation_requests WHERE shift_id = ? AND volunteer_id = ? AND status = ?",
                    [$id, $user['id'], PARTICIPATION_APPROVED]
                );
                if ($selfPr && empty($selfPr['attendance_confirmed_at'])) {
                    dbExecute(
                        "UPDATE participation_requests pr
                         JOIN shifts s ON s.id = pr.shift_id
                         SET pr.attended = 1,
                             pr.actual_hours = COALESCE(pr.actual_hours, ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
                             pr.actual_start_time = COALESCE(pr.actual_start_time, TIME(s.start_time)),
                             pr.actual_end_time = COALESCE(pr.actual_end_time, TIME(s.end_time)),
                             pr.attendance_confirmed_at = NOW(),
                             pr.attendance_confirmed_by = ?,
                             pr.updated_at = NOW()
                         WHERE pr.id = ?",
                        [$user['id'], $selfPr['id']]
                    );
                    logAudit('self_checkin', 'participation_requests', $selfPr['id'], 'Shift leader self check-in');
                    setFlash('success', 'Η παρουσία σας καταγράφηκε με επιτυχία.');
                }
            }
            redirect('shift-view.php?id=' . $id);
            break;

        case 'delete':
            if ($canManage) {
                // Get all participants to notify them
                $affectedParticipants = dbFetchAll(
                    "SELECT pr.*, u.name, u.email 
                     FROM participation_requests pr 
                     JOIN users u ON pr.volunteer_id = u.id 
                     WHERE pr.shift_id = ? AND pr.status IN (?, ?)",
                    [$id, PARTICIPATION_PENDING, PARTICIPATION_APPROVED]
                );
                
                db()->beginTransaction();
                try {
                    // Send bulk notification to affected volunteers
                    if (isNotificationEnabled('mission_cancelled') && !empty($affectedParticipants)) {
                        $userIds = array_column($affectedParticipants, 'volunteer_id');
                        sendBulkNotifications(
                            $userIds,
                            'Ακύρωση Βάρδιας',
                            'Η βάρδια στην αποστολή "' . $missionLabel . '" (' . formatDateTime($shift['start_time']) . ') διαγράφηκε. Η αίτησή σας ακυρώθηκε αυτόματα.'
                        );
                    }
                    
                    // Delete participation requests first
                    dbExecute("DELETE FROM participation_requests WHERE shift_id = ?", [$id]);
                    
                    // Delete the shift
                    dbExecute("DELETE FROM shifts WHERE id = ?", [$id]);
                    logAudit('delete', 'shifts', $id, 'Notified ' . count($affectedParticipants) . ' volunteers');
                    
                    db()->commit();
                    
                    $msg = 'Η βάρδια διαγράφηκε.';
                    if (count($affectedParticipants) > 0) {
                        $msg .= ' Ειδοποιήθηκαν ' . count($affectedParticipants) . ' εθελοντές.';
                    }
                    setFlash('success', $msg);
                } catch (Exception $e) {
                    db()->rollBack();
                    setFlash('error', 'Σφάλμα κατά τη διαγραφή της βάρδιας.');
                }
                redirect('mission-view.php?id=' . $shift['mission_id']);
            }
            break;
            
        case 'add_volunteer':
            if ($canManage) {
                $volunteerId = post('volunteer_id');
                $notes = post('admin_notes');
                
                // Check if already in this shift (any status)
                $exists = dbFetchOne(
                    "SELECT id, status FROM participation_requests WHERE shift_id = ? AND volunteer_id = ?",
                    [$id, $volunteerId]
                );
                
                if ($exists && in_array($exists['status'], [PARTICIPATION_APPROVED, PARTICIPATION_PENDING])) {
                    // Already active — block
                    setFlash('error', 'Ο εθελοντής έχει ήδη ενεργή αίτηση σε αυτή τη βάρδια.');
                } else {
                    if ($exists) {
                        // Reactivate existing rejected/canceled record
                        dbExecute(
                            "UPDATE participation_requests 
                             SET status = ?, rejection_reason = NULL, admin_notes = ?, 
                                 decided_by = ?, decided_at = NOW(), updated_at = NOW() 
                             WHERE id = ?",
                            [PARTICIPATION_APPROVED, $notes, $user['id'], $exists['id']]
                        );
                    } else {
                        // Insert new record
                        dbInsert(
                            "INSERT INTO participation_requests 
                             (shift_id, volunteer_id, status, admin_notes, decided_by, decided_at, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, NOW(), NOW(), NOW())",
                            [$id, $volunteerId, PARTICIPATION_APPROVED, $notes, $user['id']]
                        );
                    }
                    
                    // Fetch volunteer info for notification
                    $volunteerInfo = dbFetchOne("SELECT name, email FROM users WHERE id = ?", [$volunteerId]);
                    
                    // Send email notification
                    if ($volunteerInfo && !empty($volunteerInfo['email']) && isNotificationEnabled('admin_added_volunteer')) {
                        $gcalLink = buildGcalLink($missionLabel, $shift['start_time'], $shift['end_time'], $shift['location'] ?: '');
                        sendNotificationEmail(
                            'admin_added_volunteer',
                            $volunteerInfo['email'],
                            [
                                'user_name'     => $volunteerInfo['name'],
                                'mission_title' => $missionLabel,
                                'shift_date'    => formatDateTime($shift['start_time'], 'd/m/Y'),
                                'shift_time'    => formatDateTime($shift['start_time'], 'H:i') . ' - ' . formatDateTime($shift['end_time'], 'H:i'),
                                'location'      => $shift['location'] ?: 'Θα ανακοινωθεί',
                                'admin_notes'   => $notes ?: 'Προστεθήκατε από τον διαχειριστή.',
                                'gcal_link'     => $gcalLink,
                            ]
                        );
                    }
                    
                    // In-app notification
                    sendNotification(
                        (int) $volunteerId,
                        'Τοποθετήθηκατε σε βάρδια',
                        'Ο διαχειριστής σας τοποθέτησε στη βάρδια: ' . $missionLabel . ' - ' . formatDateTime($shift['start_time']),
                        'success',
                        '',
                        ['url' => 'shift-view.php?id=' . $id]
                    );
                    
                    logAudit('add_volunteer', 'participation_requests', null, "Shift $id, User $volunteerId");
                    setFlash('success', 'Ο εθελοντής προστέθηκε στη βάρδια και ενημερώθηκε με email.');
                }
            }
            break;
            
        case 'mass_add_volunteers':
            if ($canManage) {
                $volunteerIds = post('volunteer_ids');
                $notes = post('admin_notes');
                
                if (empty($volunteerIds) || !is_array($volunteerIds)) {
                    setFlash('error', 'Δεν επιλέξατε κανέναν εθελοντή.');
                    redirect('shift-view.php?id=' . $id);
                }
                
                $addedCount = 0;
                $skippedCount = 0;
                
                foreach ($volunteerIds as $volunteerId) {
                    $volunteerId = (int) $volunteerId;
                    if (!$volunteerId) continue;
                    
                    // Check if already in this shift (any status)
                    $exists = dbFetchOne(
                        "SELECT id, status FROM participation_requests WHERE shift_id = ? AND volunteer_id = ?",
                        [$id, $volunteerId]
                    );
                    
                    if ($exists && in_array($exists['status'], [PARTICIPATION_APPROVED, PARTICIPATION_PENDING])) {
                        // Already active — skip
                        $skippedCount++;
                        continue;
                    }
                    
                    if ($exists) {
                        // Reactivate existing rejected/canceled record
                        dbExecute(
                            "UPDATE participation_requests 
                             SET status = ?, rejection_reason = NULL, admin_notes = ?, 
                                 decided_by = ?, decided_at = NOW(), updated_at = NOW() 
                             WHERE id = ?",
                            [PARTICIPATION_APPROVED, $notes, $user['id'], $exists['id']]
                        );
                    } else {
                        // Insert new record
                        dbInsert(
                            "INSERT INTO participation_requests 
                             (shift_id, volunteer_id, status, admin_notes, decided_by, decided_at, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, NOW(), NOW(), NOW())",
                            [$id, $volunteerId, PARTICIPATION_APPROVED, $notes, $user['id']]
                        );
                    }
                    
                    $addedCount++;
                    
                    // Fetch volunteer info for notification
                    $volunteerInfo = dbFetchOne("SELECT name, email FROM users WHERE id = ?", [$volunteerId]);
                    
                    // Send email notification
                    if ($volunteerInfo && !empty($volunteerInfo['email']) && isNotificationEnabled('admin_added_volunteer')) {
                        $gcalLink = buildGcalLink($missionLabel, $shift['start_time'], $shift['end_time'], $shift['location'] ?: '');
                        sendNotificationEmail(
                            'admin_added_volunteer',
                            $volunteerInfo['email'],
                            [
                                'user_name'     => $volunteerInfo['name'],
                                'mission_title' => $missionLabel,
                                'shift_date'    => formatDateTime($shift['start_time'], 'd/m/Y'),
                                'shift_time'    => formatDateTime($shift['start_time'], 'H:i') . ' - ' . formatDateTime($shift['end_time'], 'H:i'),
                                'location'      => $shift['location'] ?: 'Θα ανακοινωθεί',
                                'admin_notes'   => $notes ?: 'Προστεθήκατε από τον διαχειριστή.',
                                'gcal_link'     => $gcalLink,
                            ]
                        );
                    }
                    
                    // In-app notification
                    sendNotification(
                        (int) $volunteerId,
                        'Τοποθετήθηκατε σε βάρδια',
                        'Ο διαχειριστής σας τοποθέτησε στη βάρδια: ' . $missionLabel . ' - ' . formatDateTime($shift['start_time']),
                        'success',
                        '',
                        ['url' => 'shift-view.php?id=' . $id]
                    );
                }
                
                if ($addedCount > 0) {
                    logAudit('mass_add_volunteers', 'participation_requests', null, "Shift $id, Added $addedCount users");
                    $msg = "Προστέθηκαν επιτυχώς $addedCount εθελοντές.";
                    if ($skippedCount > 0) {
                        $msg .= " Παραλείφθηκαν $skippedCount που ήταν ήδη στη βάρδια.";
                    }
                    setFlash('success', $msg);
                } else {
                    setFlash('warning', 'Δεν προστέθηκε κανένας εθελοντής (ήταν όλοι ήδη στη βάρδια).');
                }
            }
            break;
            
        case 'delete_participation':
            // A sign-up that should never have existed (somebody was added by
            // mistake): the row is removed and the volunteer is told nothing -
            // no email, no notification. Refused once attendance is recorded,
            // because hours and points hang on it.
            if ($canManage) {
                $pr = dbFetchOne(
                    "SELECT pr.id, pr.volunteer_id, pr.attended, u.name
                     FROM participation_requests pr JOIN users u ON u.id = pr.volunteer_id
                     WHERE pr.id = ? AND pr.shift_id = ?",
                    [(int) $prId, $id]
                );
                if (!$pr) {
                    setFlash('error', 'Δεν βρέθηκε η συμμετοχή.');
                } elseif ($pr['attended']) {
                    setFlash('error', 'Έχει καταγραφεί παρουσία για τη συμμετοχή αυτή και δεν μπορεί να διαγραφεί.');
                } else {
                    dbExecute("DELETE FROM participation_requests WHERE id = ? AND shift_id = ?", [(int) $prId, $id]);
                    logAudit('delete_participation_silent', 'participation_requests', (int) $prId, "Shift $id, Volunteer {$pr['volunteer_id']} ({$pr['name']}), no notification");
                    setFlash('success', 'Η συμμετοχή του/της ' . $pr['name'] . ' διαγράφηκε χωρίς ειδοποίηση.');
                }
            }
            break;

        case 'bulk_participation':
            // Cancel or (re)activate the ticked sign-ups in one go. The shift id
            // is part of every lookup, so a forged id from another shift is
            // skipped; anybody already marked present is left alone.
            if ($canManage) {
                $ids = post('participation_ids');
                $ids = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids)))) : [];
                $bulk = post('bulk_action');
                $notify = post('notify') === '1' && $bulk !== 'delete';

                if (!$ids || !in_array($bulk, ['cancel', 'activate', 'delete'], true)) {
                    setFlash('error', 'Δεν επιλέξατε συμμετοχές.');
                } else {
                    $changed = 0;
                    $skipped = 0;
                    foreach ($ids as $bulkId) {
                        $pr = dbFetchOne(
                            "SELECT id, volunteer_id, status, attended FROM participation_requests WHERE id = ? AND shift_id = ?",
                            [$bulkId, $id]
                        );
                        if (!$pr || $pr['attended']) { $skipped++; continue; }

                        if ($bulk === 'delete') {
                            // Same as the single silent delete: no email, no
                            // notification, whatever the "notify" box says.
                            dbExecute("DELETE FROM participation_requests WHERE id = ? AND shift_id = ?", [$bulkId, $id]);
                        } elseif ($bulk === 'cancel') {
                            if (!in_array($pr['status'], [PARTICIPATION_PENDING, PARTICIPATION_APPROVED], true)) { $skipped++; continue; }
                            dbExecute(
                                "UPDATE participation_requests SET status = ?, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
                                [PARTICIPATION_CANCELED_BY_ADMIN, $user['id'], $bulkId]
                            );
                            if ($notify) {
                                sendNotification(
                                    (int) $pr['volunteer_id'],
                                    'Ακύρωση Συμμετοχής',
                                    'Η συμμετοχή σας στη βάρδια "' . $missionLabel . '" (' . formatDateTime($shift['start_time']) . ') ακυρώθηκε από τον διαχειριστή.',
                                    'warning',
                                    '',
                                    ['url' => 'shift-view.php?id=' . $id]
                                );
                            }
                        } else {
                            if ($pr['status'] === PARTICIPATION_APPROVED) { $skipped++; continue; }
                            dbExecute(
                                "UPDATE participation_requests SET status = ?, rejection_reason = NULL, decided_by = ?, decided_at = NOW(), updated_at = NOW() WHERE id = ?",
                                [PARTICIPATION_APPROVED, $user['id'], $bulkId]
                            );
                            if ($notify) {
                                sendNotification(
                                    (int) $pr['volunteer_id'],
                                    'Ενεργοποίηση Συμμετοχής',
                                    'Η συμμετοχή σας στη βάρδια "' . $missionLabel . '" (' . formatDateTime($shift['start_time']) . ') είναι πλέον εγκεκριμένη.',
                                    'success',
                                    '',
                                    ['url' => 'shift-view.php?id=' . $id]
                                );
                            }
                        }
                        $changed++;
                    }
                    logAudit('bulk_participation', 'participation_requests', null, "Shift $id, $bulk, $changed changed, $skipped skipped, notify=" . ($notify ? 'yes' : 'no'));
                    setFlash(
                        $changed > 0 ? 'success' : 'error',
                        ['cancel' => 'Ακυρώθηκαν ', 'activate' => 'Ενεργοποιήθηκαν ', 'delete' => 'Διαγράφηκαν '][$bulk] . $changed . ' συμμετοχές'
                            . ($skipped ? " ($skipped παραλείφθηκαν: ήδη στην κατάσταση αυτή ή με καταγεγραμμένη παρουσία)" : '')
                            . ($notify ? ' και ειδοποιήθηκαν οι εθελοντές.' : ' χωρίς ειδοποίηση.')
                    );
                }
            }
            break;

        case 'update_notes':
            if ($canManage) {
                $newNotes = post('admin_notes');
                dbExecute(
                    "UPDATE participation_requests SET admin_notes = ?, updated_at = NOW() WHERE id = ?",
                    [$newNotes ?: null, $prId]
                );
                logAudit('update_notes', 'participation_requests', $prId);
                setFlash('success', 'Το σχόλιο ενημερώθηκε.');
            }
            break;

        case 'update_mission_type_override':
            if ($canManage) {
                // Empty value = "Προεπιλογή (αυτόματο)" — clear the override
                // and fall back to the mission's own type / role-based default.
                $overrideTypeId = post('override_mission_type_id') !== '' ? (int) post('override_mission_type_id') : null;
                if ($overrideTypeId !== null && !dbFetchOne("SELECT id FROM mission_types WHERE id = ? AND is_active = 1", [$overrideTypeId])) {
                    setFlash('error', 'Μη έγκυρος τύπος αποστολής.');
                    redirect('shift-view.php?id=' . $id);
                }
                dbExecute(
                    "UPDATE participation_requests SET override_mission_type_id = ?, updated_at = NOW() WHERE id = ? AND shift_id = ?",
                    [$overrideTypeId, $prId, $id]
                );
                logAudit('update_mission_type_override', 'participation_requests', $prId);
                setFlash('success', 'Ο τύπος ωρών ενημερώθηκε.');
            }
            break;

        // Shared with dashboard.php — see includes/shift-swap-functions.php
        case 'approve_swap':
            if ($canManage) {
                $result = shiftSwapAdminApprove((int) post('swap_id'), $user, $id);
                setFlash($result['level'], $result['message']);
            }
            break;

        case 'reject_swap':
            if ($canManage) {
                $result = shiftSwapAdminReject((int) post('swap_id'), $user, $id);
                setFlash($result['level'], $result['message']);
            }
            break;
    }
    
    redirect('shift-view.php?id=' . $id);
}

// Helpers
function calculateShiftHours($shift) {
    return (strtotime($shift['end_time']) - strtotime($shift['start_time'])) / 3600;
}

function calculatePoints($shift, $hours) {
    $points = $hours * POINTS_PER_HOUR;
    
    // Weekend multiplier
    $dayOfWeek = date('N', strtotime($shift['start_time']));
    if ($dayOfWeek >= 6) {
        $points *= WEEKEND_MULTIPLIER;
    }
    
    // Night multiplier (shifts starting after 22:00 or before 06:00)
    $hour = (int) date('H', strtotime($shift['start_time']));
    if ($hour >= 22 || $hour < 6) {
        $points *= NIGHT_MULTIPLIER;
    }
    
    return round($points);
}

// Counts
$approvedCount = 0;
$pendingCount = 0;
foreach ($participants as $p) {
    if ($p['status'] === PARTICIPATION_APPROVED) $approvedCount++;
    if ($p['status'] === PARTICIPATION_PENDING) $pendingCount++;
}

$isPast = strtotime($shift['end_time']) < time();
$isActive = strtotime($shift['start_time']) <= time() && strtotime($shift['end_time']) >= time();
$missionOverdue = in_array($shift['mission_status'], [STATUS_OPEN, STATUS_CLOSED]) && strtotime($shift['mission_end_datetime']) < time();

// Swap history for this shift — all statuses, visible to all users
$swapHistory = dbFetchAll(
    "SELECT ssr.*, fu.name as from_name, tu.name as to_name
     FROM shift_swap_requests ssr
     JOIN users fu ON ssr.from_volunteer_id = fu.id
     JOIN users tu ON ssr.to_volunteer_id = tu.id
     WHERE ssr.shift_id = ?
     ORDER BY ssr.created_at DESC",
    [$id]
);
// Pending swap requests awaiting admin approval (both parties agreed)
$pendingSwaps = [];
if ($canManage) {
    $pendingSwaps = array_values(array_filter($swapHistory, fn($s) => $s['status'] === SWAP_ACCEPTED));
}

// Get available volunteers for manual add (exclude only PENDING/APPROVED — rejected/canceled can be re-added)
$availableVolunteers = [];
if ($canManage) {
    $activeIds = [];
    foreach ($participants as $p) {
        if (in_array($p['status'], [PARTICIPATION_PENDING, PARTICIPATION_APPROVED])) {
            $activeIds[] = (int) $p['volunteer_id'];
        }
    }
    $excludeClause = '';
    if (!empty($activeIds)) {
        $excludeClause = 'AND u.id NOT IN (' . implode(',', $activeIds) . ')';
    }
    $availableVolunteers = dbFetchAll(
        "SELECT u.id, u.name, u.email, u.role, u.is_external, u.guest_org_name, u.guest_country_code,
                COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color
         FROM users u
         LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
         LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
         WHERE u.is_active = 1
           $excludeClause
         ORDER BY u.name"
    );
}

// Lazy-generate QR token for this shift if not yet set (admin/leader only)
if ($qrEnabled && $canManage && empty($shift['qr_token'])) {
    $token = bin2hex(random_bytes(32));
    dbExecute("UPDATE shifts SET qr_token = ? WHERE id = ?", [$token, $id]);
    $shift['qr_token'] = $token;
}

// the clock strip names the mission's prefecture (includes/clock-place.php)
$clockMission = ['id' => $shift['mission_id'], 'latitude' => $shift['mission_latitude'], 'longitude' => $shift['mission_longitude']];
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-0"><?= h($pageTitle) ?></h1>
        <small class="text-muted">
            Αποστολή: <a href="mission-view.php?id=<?= $shift['mission_id'] ?>"><?= h($shift['mission_title']) ?></a>
        </small>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <?php if ($qrEnabled && $canManage && !empty($shift['qr_token'])): ?>
            <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#qrModal">
                <i class="bi bi-qr-code me-1"></i>QR Παρουσίας
            </button>
        <?php endif; ?>
        <?php if (isAdmin() || hasPagePermission('missions_manage') || (int) $shift['responsible_user_id'] === (int) $user['id']): ?>
            <a href="shift-participants-print.php?id=<?= $id ?>" target="_blank" class="btn btn-outline-secondary">
                <i class="bi bi-printer me-1"></i>Εκτύπωση συμμετεχόντων
            </a>
        <?php endif; ?>
        <?php if ($canManage): ?>
            <a href="shift-form.php?id=<?= $id ?>" class="btn btn-outline-primary">
                <i class="bi bi-pencil me-1"></i>Επεξεργασία
            </a>
        <?php endif; ?>
        <a href="mission-view.php?id=<?= $shift['mission_id'] ?>" class="btn btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Πίσω
        </a>
    </div>
</div>

<?= showFlash() ?>

<?php if ($missionCompleted && isAdmin()): ?>
<div class="alert alert-warning d-flex align-items-center gap-2 mb-4">
    <i class="bi bi-lock-fill fs-5"></i>
    <div>
        <strong>Η αποστολή είναι ολοκληρωμένη.</strong>
        Δεν μπορείτε να προσθέσετε/αφαιρέσετε εθελοντές ή να αλλάξετε παρουσίες.
        <a href="mission-view.php?id=<?= $shift['mission_id'] ?>" class="alert-link">Αλλάξτε πρώτα την κατάσταση σε «Κλειστή»</a> για να κάνετε αλλαγές.
    </div>
</div>
<?php endif; ?>

<div class="row">
    <div class="col-lg-8">
        <!-- Shift Details -->
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-clock me-1"></i>Στοιχεία Βάρδιας</h5>
                <?php if ($isActive): ?>
                    <span class="badge bg-success fs-6"><i class="bi bi-play-fill me-1"></i>Σε εξέλιξη</span>
                <?php elseif ($isPast): ?>
                    <span class="badge bg-secondary fs-6"><i class="bi bi-check me-1"></i>Ολοκληρώθηκε</span>
                <?php else: ?>
                    <span class="badge bg-primary fs-6"><i class="bi bi-clock me-1"></i>Επερχόμενη</span>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (!empty($shift['description'])): ?>
                    <p><?= nl2br(h($shift['description'])) ?></p>
                <?php endif; ?>
                
                <div class="row">
                    <div class="col-md-6">
                        <p><strong><i class="bi bi-calendar me-1"></i>Έναρξη:</strong><br>
                        <?= formatDateTime($shift['start_time']) ?></p>
                    </div>
                    <div class="col-md-6">
                        <p><strong><i class="bi bi-calendar-check me-1"></i>Λήξη:</strong><br>
                        <?= formatDateTime($shift['end_time']) ?></p>
                    </div>
                </div>
                
                <p><strong><i class="bi bi-hourglass me-1"></i>Διάρκεια:</strong> 
                    <?= number_format(calculateShiftHours($shift), 1) ?> ώρες</p>
                
                <?php if (!empty($shift['location'])): ?>
                    <p><strong><i class="bi bi-geo-alt me-1"></i>Τοποθεσία:</strong> <?= h($shift['location']) ?></p>
                <?php endif; ?>
                
                <p><strong><i class="bi bi-people me-1"></i>Εθελοντές:</strong> 
                    <?= $approvedCount ?> / <?= $shift['max_volunteers'] ?>
                    (ελάχ. <?= $shift['min_volunteers'] ?>)
                </p>
                
                <?php if (!empty($shift['required_skills'])): 
                    $skillIds = json_decode($shift['required_skills'], true);
                    if ($skillIds):
                        $shiftSkills = dbFetchAll(
                            "SELECT name FROM skills WHERE id IN (" . implode(',', array_map('intval', $skillIds)) . ")"
                        );
                ?>
                    <p><strong><i class="bi bi-tools me-1"></i>Απαιτούμενες Δεξιότητες:</strong><br>
                        <?php foreach ($shiftSkills as $sk): ?>
                            <span class="badge bg-info"><?= h($sk['name']) ?></span>
                        <?php endforeach; ?>
                    </p>
                <?php endif; endif; ?>

                <?php if (!empty($shiftVehicles)): ?>
                    <p><strong><i class="bi bi-truck me-1"></i>Οχήματα:</strong><br>
                        <?php foreach ($shiftVehicles as $veh): ?>
                            <span class="badge bg-secondary">
                                <i class="bi <?= getVehicleTypeIcon($veh['type']) ?> me-1"></i><?= h($veh['label']) ?>
                                <?php if ($veh['status'] !== 'available'): ?> (σε συντήρηση)<?php endif; ?>
                            </span>
                        <?php endforeach; ?>
                    </p>
                <?php endif; ?>

                <?php if ($shift['notes'] && $canManage): ?>
                    <div class="alert alert-secondary">
                        <strong>Σημειώσεις:</strong><br>
                        <?= nl2br(h($shift['notes'])) ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- Participants -->
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">
                    <i class="bi bi-people me-1"></i>Εθελοντές
                    <?php if ($pendingCount > 0): ?>
                        <span class="badge bg-warning"><?= $pendingCount ?> εκκρεμεί</span>
                    <?php endif; ?>
                </h5>
            </div>
            <div class="card-body">
                <?php if (empty($participants)): ?>
                    <p class="text-muted">Δεν υπάρχουν αιτήσεις.</p>
                <?php else: ?>
                    <?php
                    // Filters: the volunteer teams and categories actually present on this shift.
                    $filterTeams = [];
                    foreach ($participants as $fp) {
                        $ft = trim((string) ($fp['home_team_name'] ?? ''));
                        if ($ft !== '') $filterTeams[$ft] = true;
                    }
                    ksort($filterTeams, SORT_NATURAL | SORT_FLAG_CASE);
                    $filterTypes = [VTYPE_RESCUER => VOLUNTEER_TYPE_LABELS[VTYPE_RESCUER], VTYPE_TRAINEE => VOLUNTEER_TYPE_LABELS[VTYPE_TRAINEE]];
                    $filterStatuses = [
                        PARTICIPATION_APPROVED => 'Εγκεκριμένοι',
                        PARTICIPATION_PENDING => 'Εκκρεμείς',
                        PARTICIPATION_REJECTED => 'Απορριφθέντες',
                        PARTICIPATION_CANCELED_BY_ADMIN => 'Ακυρωμένοι από διαχειριστή',
                        PARTICIPATION_CANCELED_BY_USER => 'Ακυρωμένοι από τον εθελοντή',
                    ];
                    // Check-in: "yes" = present (attended, or the volunteer's own QR scan); "no" = approved
                    // but neither. Pending / rejected / cancelled sign-ups are in neither list.
                    $participantCheckin = function (array $row): string {
                        if (!empty($row['attended'])
                            || (!empty($row['attendance_confirmed_at']) && (int) ($row['attendance_confirmed_by'] ?? 0) === (int) $row['volunteer_id'])) {
                            return 'yes';
                        }
                        return $row['status'] === PARTICIPATION_APPROVED ? 'no' : '';
                    };
                    $checkinCounts = ['yes' => 0, 'no' => 0];
                    foreach ($participants as $fp) {
                        $fc = $participantCheckin($fp);
                        if ($fc !== '') $checkinCounts[$fc]++;
                    }
                    ?>
                    <div class="row g-2 mb-3" id="participantFilters">
                        <div class="col-12 col-sm-6 col-lg-3">
                            <select class="form-select form-select-sm" id="filterTeam" aria-label="Εθελοντική ομάδα">
                                <option value="">Όλες οι ομάδες</option>
                                <?php foreach (array_keys($filterTeams) as $ft): ?>
                                <option value="<?= h($ft) ?>"><?= h($ft) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-3">
                            <select class="form-select form-select-sm" id="filterType" aria-label="Κατηγορία">
                                <option value="">Όλες οι κατηγορίες</option>
                                <?php foreach ($filterTypes as $ftKey => $ftLabel): ?>
                                <option value="<?= h($ftKey) ?>"><?= h($ftLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-3">
                            <select class="form-select form-select-sm" id="filterStatus" aria-label="Κατάσταση">
                                <option value="">Όλες οι καταστάσεις</option>
                                <?php foreach ($filterStatuses as $fsKey => $fsLabel): ?>
                                <option value="<?= h($fsKey) ?>"><?= h($fsLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12 col-sm-6 col-lg-3">
                            <select class="form-select form-select-sm" id="filterCheckin" aria-label="Παρουσία" title="Έκαναν παρουσία: παρόντες ή με QR Παρουσίας. Δεν έκαναν: εγκεκριμένοι χωρίς καταγεγραμμένη παρουσία.">
                                <option value="">Όλοι (παρουσία)</option>
                                <option value="yes">Με παρουσία (<?= (int) $checkinCounts['yes'] ?>)</option>
                                <option value="no">Χωρίς παρουσία (<?= (int) $checkinCounts['no'] ?>)</option>
                            </select>
                        </div>
                        <div class="col-12 small text-muted" id="filterCount"></div>
                    </div>

                    <?php if ($canManage): ?>
                    <!-- Bulk actions: the cards' checkboxes belong to this form through form="bulkForm" -->
                    <form method="post" id="bulkForm" class="border rounded p-2 mb-3 bg-light d-flex flex-wrap align-items-center gap-2">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="bulk_participation">
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" id="bulkSelectAll">
                            <label class="form-check-label small" for="bulkSelectAll">Επιλογή όλων (όσων φαίνονται)</label>
                        </div>
                        <span class="badge bg-secondary" id="bulkCount">0 επιλεγμένοι</span>
                        <div class="form-check mb-0 ms-md-2">
                            <input class="form-check-input" type="checkbox" id="bulkNotify" name="notify" value="1" checked>
                            <label class="form-check-label small" for="bulkNotify">Ειδοποίηση εθελοντών</label>
                        </div>
                        <div class="ms-auto d-flex gap-2 flex-wrap">
                            <button type="submit" name="bulk_action" value="activate" class="btn btn-sm btn-success" data-bulk-label="ενεργοποίηση">
                                <i class="bi bi-check-all me-1"></i>Ενεργοποίηση επιλεγμένων
                            </button>
                            <button type="submit" name="bulk_action" value="cancel" class="btn btn-sm btn-outline-danger" data-bulk-label="ακύρωση">
                                <i class="bi bi-x-circle me-1"></i>Ακύρωση επιλεγμένων
                            </button>
                            <button type="submit" name="bulk_action" value="delete" class="btn btn-sm btn-outline-dark" data-bulk-label="διαγραφή (χωρίς ειδοποίηση, οριστική)" data-bulk-silent="1">
                                <i class="bi bi-trash me-1"></i>Διαγραφή επιλεγμένων
                            </button>
                        </div>
                    </form>
                    <?php endif; ?>
                    <?php
                    // Determine border accent colour per participation status
                    $statusBorderMap = [
                        PARTICIPATION_APPROVED           => '#198754',  // green
                        PARTICIPATION_PENDING            => '#f0ad4e',  // yellow
                        PARTICIPATION_REJECTED           => '#dc3545',  // red
                        PARTICIPATION_CANCELED_BY_USER   => '#6c757d',  // grey
                        PARTICIPATION_CANCELED_BY_ADMIN  => '#6c757d',  // grey
                    ];
                    ?>
                    <div class="row row-cols-1 row-cols-sm-2 row-cols-xl-3 g-3">
                        <?php foreach ($participants as $p):
                            $accentColor = $statusBorderMap[$p['status']] ?? '#6c757d';
                        ?>
                        <div class="col part-col" data-team="<?= h(trim((string) ($p['home_team_name'] ?? ''))) ?>" data-type="<?= h($p['volunteer_type'] ?? VTYPE_RESCUER) ?>" data-status="<?= h($p['status']) ?>" data-checkin="<?= $participantCheckin($p) ?>">
                            <div class="card h-100 shadow-sm" style="border-left:4px solid <?= $accentColor ?>;border-radius:.6rem;">
                                <div class="card-body pb-2">
                                    <!-- Name row -->
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                        <div style="min-width:0;">
                                            <div class="fw-bold fs-6"><?php if ($canManage): ?><input class="form-check-input part-check me-1" type="checkbox" name="participation_ids[]" value="<?= (int) $p['id'] ?>" form="bulkForm" aria-label="Επιλογή <?= h($p['name']) ?>"><?php endif; ?><?= guestNameHtml($p['name'], (bool) $p['is_external'], $p['home_team_name'], $p['home_team_color'] ?? '#6c757d', $p['guest_country_code']) ?></div>
                                            <div><?= volunteerTypeBadge($p['volunteer_type'] ?? VTYPE_RESCUER) ?></div>
                                        </div>
                                        <div class="d-flex flex-column align-items-end gap-1" style="flex-shrink:0;min-width:max-content;">
                                            <?= statusBadge($p['status'], 'participation') ?>
                                            <?php if ($p['attended']): ?>
                                                <span class="badge bg-success"><i class="bi bi-check2-circle me-1"></i>Παρών</span>
                                            <?php elseif (!empty($p['attendance_confirmed_at']) && (int)($p['attendance_confirmed_by'] ?? 0) === (int)$p['volunteer_id']): ?>
                                                <span class="badge bg-info text-dark" title="QR Παρουσίας: <?= h(formatDateTime($p['attendance_confirmed_at'])) ?>"><i class="bi bi-qr-code me-1"></i>QR ✓</span>
                                            <?php elseif (!empty($p['attendance_confirmed_at'])): ?>
                                                <span class="badge bg-danger"><i class="bi bi-x-circle me-1"></i>Απών</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>

                                    <!-- Phone (visible to all) -->
                                    <?php if ($p['phone']): ?>
                                    <div class="small mb-1">
                                        <i class="bi bi-telephone me-1 text-muted"></i><a href="tel:<?= h($p['phone']) ?>" class="text-decoration-none"><?= h($p['phone']) ?></a>
                                    </div>
                                    <?php endif; ?>
                                    <!-- Email (admins/shift leaders only) -->
                                    <?php if ($canManage): ?>
                                    <div class="text-muted small mb-1">
                                        <i class="bi bi-envelope me-1"></i><?= h($p['email']) ?>
                                    </div>
                                    <?php endif; ?>

                                    <!-- Application date -->
                                    <div class="text-muted small">
                                        <i class="bi bi-calendar3 me-1"></i><?= formatDate($p['created_at']) ?>
                                    </div>

                                    <!-- Volunteer notes -->
                                    <?php if ($p['notes']): ?>
                                    <div class="mt-2 p-2 rounded small" style="background:#f8f9fa;border-left:3px solid #adb5bd">
                                        <i class="bi bi-quote me-1 text-muted"></i><?= h($p['notes']) ?>
                                    </div>
                                    <?php endif; ?>

                                    <!-- Admin notes -->
                                    <?php if ($canManage && $p['admin_notes']): ?>
                                    <div class="mt-2 p-2 rounded small" style="background:#fff8e1;border-left:3px solid #f0ad4e">
                                        <i class="bi bi-chat-left-text me-1 text-warning"></i><?= h($p['admin_notes']) ?>
                                    </div>
                                    <?php endif; ?>

                                    <!-- Actual hours (if attended) -->
                                    <?php if ($p['attended'] && $p['actual_hours']): ?>
                                    <div class="mt-2 text-success small fw-semibold">
                                        <i class="bi bi-clock me-1"></i><?= number_format($p['actual_hours'], 1) ?> ώρες καταγράφηκαν
                                    </div>
                                    <?php endif; ?>

                                    <!-- Per-person mission-type override: whose hours this person's
                                         participation counts as, for their own personal statistics only -->
                                    <?php if ($canManage): ?>
                                    <form method="post" class="mt-2 d-flex align-items-center gap-1">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="update_mission_type_override">
                                        <input type="hidden" name="participation_id" value="<?= (int) $p['id'] ?>">
                                        <i class="bi bi-tags text-muted" title="Τύπος ωρών (προσωπικά στατιστικά)"></i>
                                        <select name="override_mission_type_id" class="form-select form-select-sm" style="font-size:.75rem;"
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
                                    <?php endif; ?>

                                    <!-- QR Συμμετοχής timestamp: when this participation was auto-approved by the
                                         volunteer's own scan of the mission's QR Συμμετοχής (recordQrJoin sets
                                         decided_by to the volunteer's own id only in that case) -->
                                    <?php $joinedByQr = !empty($p['decided_at']) && (int) ($p['decided_by'] ?? 0) === (int) $p['volunteer_id']; ?>
                                    <?php if ($canManage && $joinedByQr): ?>
                                    <div class="mt-2 small" style="color:#0d6efd;">
                                        <i class="bi bi-qr-code me-1"></i>QR Συμμετοχής:
                                        <strong><?= h(formatDateTime($p['decided_at'], 'H:i')) ?></strong>
                                        &middot; <?= h(formatDate($p['decided_at'])) ?> <?= h(formatDayShort($p['decided_at'])) ?>
                                    </div>
                                    <?php endif; ?>

                                    <!-- Joined via QR Συμμετοχής but the shift is over and attendance was never
                                         confirmed (no QR Παρουσίας scan, no manual check) — flag it so the shift
                                         leader notices and confirms attendance by hand (the "Παρουσία" button below). -->
                                    <?php if ($canManage && $joinedByQr && $isPast && empty($p['attendance_confirmed_at'])): ?>
                                    <div class="mt-1 small text-danger fw-semibold">
                                        <i class="bi bi-exclamation-triangle-fill me-1"></i>Δεν έγινε QR Παρουσίας! Να επιβεβαιωθεί η παρουσία από τον διαχειριστή.
                                    </div>
                                    <?php endif; ?>

                                    <!-- Attendance confirmation timestamp (visible to admin/leader) -->
                                    <?php if ($canManage && !empty($p['attendance_confirmed_at'])): ?>
                                    <?php $confirmedByVolunteer = (int)($p['attendance_confirmed_by'] ?? 0) === (int)$p['volunteer_id']; ?>
                                    <div class="mt-2 small <?= $confirmedByVolunteer ? '' : 'text-muted' ?>" style="<?= $confirmedByVolunteer ? 'color:#0dcaf0;' : '' ?>">
                                        <i class="bi <?= $confirmedByVolunteer ? 'bi-qr-code' : 'bi-clipboard-check' ?> me-1"></i>
                                        <?= $confirmedByVolunteer ? 'QR Παρουσίας' : 'Έλεγχος παρουσίας' ?>:
                                        <strong><?= h(formatDateTime($p['attendance_confirmed_at'], 'H:i')) ?></strong>
                                        &middot; <?= h(formatDate($p['attendance_confirmed_at'])) ?> <?= h(formatDayShort($p['attendance_confirmed_at'])) ?>
                                    </div>
                                    <?php endif; ?>
                                </div>

                                <!-- Action footer (admins/shift leaders only) -->
                                <?php if ($canManage): ?>
                                <div class="card-footer bg-transparent pt-2 pb-2 d-flex gap-2 flex-wrap align-items-center">
                                    <!-- Admin notes button -->
                                    <button type="button" class="btn btn-sm btn-outline-secondary edit-notes-btn"
                                            data-id="<?= $p['id'] ?>"
                                            data-name="<?= h($p['name']) ?>"
                                            data-notes="<?= h($p['admin_notes']) ?>"
                                            title="Σχόλιο διαχειριστή">
                                        <i class="bi bi-chat-left-text <?= $p['admin_notes'] ? 'text-info' : '' ?>"></i>
                                    </button>
                                    <?php if (!$p['attended']): ?>
                                    <!-- Silent delete: removes the sign-up, tells the volunteer nothing -->
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_participation">
                                        <input type="hidden" name="participation_id" value="<?= (int) $p['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-dark" title="Διαγραφή συμμετοχής χωρίς ειδοποίηση"
                                                onclick="return confirm('Οριστική διαγραφή της συμμετοχής του/της <?= h(addslashes($p['name'])) ?>; Ο εθελοντής ΔΕΝ θα ειδοποιηθεί.');">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>

                                    <?php if ($p['status'] === PARTICIPATION_PENDING): ?>
                                        <?php $overCapacity = $approvedCount >= $shift['max_volunteers']; ?>
                                        <form method="post" class="d-inline"<?= $overCapacity ? ' onsubmit="return confirm(\'Η βάρδια είναι πλήρης (' . (int) $approvedCount . '/' . (int) $shift['max_volunteers'] . '). Έγκριση πάνω από το όριο θέσεων;\');"' : '' ?>>
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="approve">
                                            <input type="hidden" name="participation_id" value="<?= $p['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-success" title="<?= $overCapacity ? 'Έγκριση πάνω από το όριο θέσεων' : 'Έγκριση' ?>">
                                                <i class="bi bi-check-lg me-1"></i>Έγκριση
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-sm btn-danger reject-btn"
                                                data-id="<?= $p['id'] ?>"
                                                data-name="<?= h($p['name']) ?>"
                                                data-type="reject"
                                                title="Απόρριψη">
                                            <i class="bi bi-x-lg me-1"></i>Απόρριψη
                                        </button>
                                    <?php elseif ($p['status'] === PARTICIPATION_APPROVED && !$p['attended']): ?>
                                        <?php if ($isPast): ?>
                                        <button type="button" class="btn btn-sm btn-primary attend-btn"
                                                data-id="<?= $p['id'] ?>"
                                                data-name="<?= h($p['name']) ?>"
                                                data-hours="<?= number_format(calculateShiftHours($shift), 1) ?>">
                                            <i class="bi bi-check2-circle me-1"></i>Παρουσία
                                        </button>
                                        <?php endif; ?>
                                        <button type="button" class="btn btn-sm btn-outline-danger reject-btn"
                                                data-id="<?= $p['id'] ?>"
                                                data-name="<?= h($p['name']) ?>"
                                                data-type="cancel"
                                                title="Ακύρωση έγκρισης">
                                            <i class="bi bi-x-lg me-1"></i>Ακύρωση
                                        </button>
                                    <?php elseif (in_array($p['status'], [PARTICIPATION_REJECTED, PARTICIPATION_CANCELED_BY_ADMIN, PARTICIPATION_CANCELED_BY_USER]) && !$p['attended']): ?>
                                        <button type="button" class="btn btn-sm btn-outline-success reactivate-btn"
                                                data-id="<?= $p['id'] ?>"
                                                data-name="<?= h($p['name']) ?>"
                                                title="Επανενεργοποίηση">
                                            <i class="bi bi-arrow-clockwise me-1"></i>Επανενεργοποίηση
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <div class="col-lg-4">
        <!-- Apply / My Status -->
        <?php if (!isAdmin()): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0"><i class="bi bi-hand-index me-1"></i>Η Αίτησή μου</h5>
                </div>
                <div class="card-body">
                    <?php if ($myParticipation): ?>
                        <p>Κατάσταση: <?= statusBadge($myParticipation['status']) ?></p>
                        
                        <?php if ($myParticipation['status'] === PARTICIPATION_PENDING): ?>
                            <?php if ($approvedCount >= $shift['max_volunteers']): ?>
                                <p class="small text-muted">
                                    <i class="bi bi-hourglass-split me-1"></i>Η βάρδια είναι πλήρης, οπότε η αίτησή σας είναι σε αναμονή μέχρι να αποφασίσει ο διαχειριστής.
                                </p>
                            <?php endif; ?>
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="cancel">
                                <button type="submit" class="btn btn-outline-danger w-100" 
                                        onclick="return confirm('Ακύρωση της αίτησής σας;')">
                                    <i class="bi bi-x-circle me-1"></i>Ακύρωση Αίτησης
                                </button>
                            </form>
                        <?php elseif ($myParticipation['status'] === PARTICIPATION_APPROVED): ?>
                            <?php if (!empty($myParticipation['attendance_confirmed_at'])): ?>
                                <div class="alert alert-success mb-2">
                                    <i class="bi bi-qr-code me-1"></i>
                                    Παρουσία: <strong><?= formatDateTime($myParticipation['attendance_confirmed_at']) ?></strong>
                                </div>
                            <?php elseif ($qrEnabled && isAdmin()): ?>
                                <div class="alert alert-success mb-2">
                                    <i class="bi bi-check-circle me-1"></i>
                                    Η συμμετοχή σας έχει εγκριθεί!
                                </div>
                                <form method="post">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="self_checkin">
                                    <button type="submit" class="btn btn-success w-100">
                                        <i class="bi bi-person-check me-1"></i>Είμαι Παρών
                                    </button>
                                </form>
                            <?php else: ?>
                                <div class="alert alert-success mb-0">
                                    <i class="bi bi-check-circle me-1"></i>
                                    Η συμμετοχή σας έχει εγκριθεί!
                                </div>
                            <?php endif; ?>
                        <?php elseif ($myParticipation['status'] === PARTICIPATION_REJECTED): ?>
                            <div class="alert alert-danger mb-0">
                                <i class="bi bi-x-circle me-1"></i>
                                Η αίτηση απορρίφθηκε.
                                <?php if ($myParticipation['rejection_reason']): ?>
                                    <br><small><?= h($myParticipation['rejection_reason']) ?></small>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                    <?php elseif (!empty($shift['mission_is_locked']) && !isAdmin()): ?>
                        <div class="alert alert-secondary mb-0">
                            <i class="bi bi-lock-fill me-1"></i>
                            Σε αυτή την αποστολή μόνο ο διαχειριστής μπορεί να προσθέσει εθελοντές.
                        </div>
                    <?php elseif ($shift['mission_status'] === STATUS_OPEN && !$isPast && !$missionOverdue): ?>
                        <?php $shiftIsFull = $approvedCount >= $shift['max_volunteers']; ?>
                        <?php if ($shiftIsFull): ?>
                            <div class="alert alert-warning">
                                <i class="bi bi-hourglass-split me-1"></i>
                                Η βάρδια είναι πλήρης. Μπορείτε να υποβάλετε αίτηση σε <strong>αναμονή</strong>: δεν καταλαμβάνει θέση και θα εγκριθεί μόνο αν αποφασίσει ο διαχειριστής να προσθέσει κι άλλα άτομα.
                            </div>
                        <?php endif; ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="apply">
                            <div class="mb-3">
                                <label class="form-label">Σημειώσεις (προαιρετικά)</label>
                                <textarea class="form-control" name="notes" rows="2"></textarea>
                            </div>
                            <button type="submit" class="btn <?= $shiftIsFull ? 'btn-outline-warning' : 'btn-primary' ?> w-100">
                                <i class="bi <?= $shiftIsFull ? 'bi-hourglass-split' : 'bi-send' ?> me-1"></i><?= $shiftIsFull ? 'Υποβολή Αίτησης σε Αναμονή' : 'Υποβολή Αίτησης' ?>
                            </button>
                        </form>
                    <?php elseif ($missionOverdue && !isAdmin()): ?>
                        <div class="alert alert-warning mb-0">
                            <i class="bi bi-clock-history me-1"></i>
                            Η αποστολή είναι ακόμα ανοιχτή αλλά <strong>ο χρόνος διεξαγωγής έχει παρέλθει</strong>. Δεν μπορείτε να υποβάλετε αίτηση.
                        </div>
                    <?php else: ?>
                        <p class="text-muted mb-0">Δεν μπορείτε να υποβάλετε αίτηση αυτή τη στιγμή.</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        
        <?php if (getSetting('points_enabled', '1') === '1'): ?>
        <!-- Points Preview -->
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-star me-1"></i>Πόντοι</h5>
            </div>
            <div class="card-body text-center">
                <h2 class="text-warning"><?= calculatePoints($shift, calculateShiftHours($shift)) ?></h2>
                <small class="text-muted">πόντοι για αυτή τη βάρδια</small>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- Pending Swap Requests -->
        <?php if ($canManage && !empty($pendingSwaps)): ?>
        <div class="card mb-4 border-warning">
            <div class="card-header bg-warning text-dark">
                <h5 class="mb-0"><i class="bi bi-arrow-left-right me-1"></i>Αιτήματα Αντικατάστασης &mdash; Αναμένουν Έγκριση (<?= count($pendingSwaps) ?>)</h5>
            </div>
            <div class="list-group list-group-flush">
                <?php foreach ($pendingSwaps as $sw): ?>
                <div class="list-group-item">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <strong><?= h($sw['from_name']) ?></strong>
                            <i class="bi bi-arrow-right mx-2 text-muted"></i>
                            <strong><?= h($sw['to_name']) ?></strong>
                            <?php if ($sw['message']): ?>
                            <div class="mt-1 p-2 rounded" style="background:#fff8e1;font-size:.85rem;border-left:3px solid #f0ad4e">
                                <i class="bi bi-quote me-1"></i><?= h($sw['message']) ?>
                            </div>
                            <?php endif; ?>
                            <small class="text-muted d-block mt-1">Απαντήθηκε: <?= $sw['to_volunteer_responded_at'] ? formatDateTime($sw['to_volunteer_responded_at']) : '&mdash;' ?></small>
                        </div>
                        <div class="d-flex gap-2">
                            <form method="post">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="approve_swap">
                                <input type="hidden" name="swap_id" value="<?= $sw['id'] ?>">
                                <button class="btn btn-sm btn-success">
                                    <i class="bi bi-check-lg me-1"></i>Έγκριση
                                </button>
                            </form>
                            <form method="post" onsubmit="return confirm('Απόρριψη αιτήματος;')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="reject_swap">
                                <input type="hidden" name="swap_id" value="<?= $sw['id'] ?>">
                                <button class="btn btn-sm btn-outline-danger">
                                    <i class="bi bi-x-lg me-1"></i>Απόρριψη
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Swap History (visible to all users) -->
        <?php if (!empty($swapHistory)): ?>
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="mb-0"><i class="bi bi-arrow-left-right me-1"></i>Ιστορικό Αντικαταστάσεων</h5>
            </div>
            <div class="list-group list-group-flush">
                <?php 
                $swapStatusLabels = [
                    SWAP_PENDING_RESPONSE => ['label' => 'Αναμονή αποδοχής', 'class' => 'bg-secondary'],
                    SWAP_ACCEPTED         => ['label' => 'Αναμένει έγκριση',  'class' => 'bg-warning text-dark'],
                    SWAP_APPROVED         => ['label' => 'Εγκρίθηκε',         'class' => 'bg-success'],
                    SWAP_REJECTED         => ['label' => 'Απορρίφθηκε',       'class' => 'bg-danger'],
                    SWAP_CANCELED         => ['label' => 'Ακυρώθηκε',         'class' => 'bg-secondary'],
                ];
                foreach ($swapHistory as $sw): 
                    $sl = $swapStatusLabels[$sw['status']] ?? ['label' => $sw['status'], 'class' => 'bg-secondary'];
                ?>
                <div class="list-group-item">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-1 mb-1">
                        <small>
                            <strong><?= h($sw['from_name']) ?></strong>
                            <i class="bi bi-arrow-right mx-1 text-muted"></i>
                            <strong><?= h($sw['to_name']) ?></strong>
                        </small>
                        <span class="badge <?= $sl['class'] ?>"><?= $sl['label'] ?></span>
                    </div>
                    <?php if ($sw['message'] && ($canManage || $sw['from_volunteer_id'] == getCurrentUserId() || $sw['to_volunteer_id'] == getCurrentUserId())): ?>
                    <div class="p-2 rounded mt-1" style="background:#fff8e1;font-size:.8rem;border-left:3px solid #f0ad4e">
                        <i class="bi bi-quote me-1 text-muted"></i><?= h($sw['message']) ?>
                    </div>
                    <?php endif; ?>
                    <small class="text-muted d-block mt-1"><?= formatDateTime($sw['created_at']) ?></small>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- Admin Actions -->
        <?php if ($canManage): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0"><i class="bi bi-person-plus me-1"></i>Προσθήκη Εθελοντών</h5>
                </div>
                <div class="card-body">
                    <?php if (empty($availableVolunteers)): ?>
                        <p class="text-muted mb-0">Δεν υπάρχουν διαθέσιμοι εθελοντές.</p>
                    <?php elseif ($approvedCount >= $shift['max_volunteers']): ?>
                        <p class="text-warning mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Η βάρδια είναι πλήρης.</p>
                    <?php else: ?>
                        <div class="d-grid gap-2">
                            <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addVolunteerModal">
                                <i class="bi bi-person-plus me-1"></i>Μεμονωμένη Προσθήκη
                            </button>
                            <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#massAddVolunteerModal">
                                <i class="bi bi-people me-1"></i>Μαζική Προσθήκη
                            </button>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="card border-danger">
                <div class="card-header bg-danger text-white">
                    <h5 class="mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Επικίνδυνες Ενέργειες</h5>
                </div>
                <div class="card-body">
                    <button type="button" class="btn btn-outline-danger w-100" data-bs-toggle="modal" data-bs-target="#deleteShiftModal">
                        <i class="bi bi-trash me-1"></i>Διαγραφή Βάρδιας
                    </button>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add Volunteer Modal -->
<?php if ($canManage && !empty($availableVolunteers)): ?>
<div class="modal fade" id="addVolunteerModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="add_volunteer">
                
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-person-plus me-1"></i>Προσθήκη Εθελοντή</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <link href="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css" rel="stylesheet" integrity="sha384-OXVF05DQEe311p6ohU11NwlnX08FzMCsyoXzGOaL+83dKAb3qS17yZJxESl8YrJQ" crossorigin="anonymous" />
                    <link href="https://cdn.jsdelivr.net/npm/select2-bootstrap-5-theme@1.3.0/dist/select2-bootstrap-5-theme.min.css" rel="stylesheet" integrity="sha384-IrMr0LFnIMa9H6HhC5VVqVuWNEIwspnRLKQc0SUyPj4Cy4s02DiWDZEoJOo5WNK6" crossorigin="anonymous" />
                    <div class="mb-3">
                        <label class="form-label">Επιλογή Χρήστη <span class="text-danger">*</span></label>
                        <select class="form-select" name="volunteer_id" required id="volunteerSelect">
                            <option value="">Αναζήτηση χρήστη...</option>
                            <?php foreach ($availableVolunteers as $v): ?>
                                <option value="<?= $v['id'] ?>"><?= h($v['name']) ?> (<?= h($v['email']) ?>) — <?= h(ROLE_LABELS[$v['role']] ?? $v['role']) ?><?= !empty($v['is_external']) ? ' — GUEST: ' . h($v['guest_org_name'] ?: '—') : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Σημειώσεις</label>
                        <textarea class="form-control" name="admin_notes" rows="2" placeholder="Λόγος χειροκίνητης ανάθεσης..."></textarea>
                    </div>
                    <div class="alert alert-info mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Ο εθελοντής θα προστεθεί απευθείας ως <strong>ΕΓΚΕΚΡΙΜΕΝΟΣ</strong>.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-success">Προσθήκη</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Mass Add Volunteers Modal -->
<div class="modal fade" id="massAddVolunteerModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mass_add_volunteers">
                
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-people me-1"></i>Μαζική Προσθήκη Εθελοντών</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <input type="text" class="form-control" id="massAddSearch" placeholder="Αναζήτηση με όνομα ή email...">
                    </div>
                    
                    <div class="mb-3 d-flex justify-content-between align-items-center">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="selectAllVolunteers">
                            <label class="form-check-label fw-bold" for="selectAllVolunteers">
                                Επιλογή Όλων
                            </label>
                        </div>
                        <span class="badge bg-primary" id="selectedCountBadge">0 επιλεγμένοι</span>
                    </div>
                    
                    <div class="list-group mb-3" style="max-height: 300px; overflow-y: auto;" id="massAddList">
                        <?php foreach ($availableVolunteers as $v): ?>
                            <label class="list-group-item d-flex gap-2 align-items-center volunteer-item">
                                <input class="form-check-input flex-shrink-0 volunteer-checkbox" type="checkbox" name="volunteer_ids[]" value="<?= $v['id'] ?>">
                                <span>
                                    <span class="volunteer-name fw-bold"><?= guestNameHtml($v['name'], (bool) $v['is_external'], $v['home_team_name'], $v['home_team_color'], $v['guest_country_code']) ?><?= k9BadgeHtml((int) $v['id']) ?><?= captainBadgeHtml((int) $v['id']) ?></span>
                                    <small class="text-muted volunteer-email d-block"><?= h($v['email']) ?> — <?= h(ROLE_LABELS[$v['role']] ?? $v['role']) ?></small>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Σημειώσεις (κοινές για όλους)</label>
                        <textarea class="form-control" name="admin_notes" rows="2" placeholder="Λόγος χειροκίνητης ανάθεσης..."></textarea>
                    </div>
                    <div class="alert alert-info mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Οι εθελοντές θα προστεθούν απευθείας ως <strong>ΕΓΚΕΚΡΙΜΕΝΟΙ</strong> και θα λάβουν ειδοποίηση.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-success" id="massAddSubmitBtn" disabled>Προσθήκη Επιλεγμένων</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Single Notes Modal -->
<?php if ($canManage): ?>
<div class="modal fade" id="editNotesModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" id="notesForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="update_notes">
                <input type="hidden" name="participation_id" id="notesParticipationId">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-chat-left-text me-1"></i>Σχόλιο Διαχειριστή</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Σχόλιο για: <strong id="notesVolunteerName"></strong></p>
                    <textarea class="form-control" name="admin_notes" id="notesTextarea" rows="3" 
                              placeholder="Σχόλιο διαχειριστή..."></textarea>
                    <small class="text-muted">Αφήστε κενό για διαγραφή του σχολίου.</small>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-primary">Αποθήκευση</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Single Reject Modal -->
<div class="modal fade" id="rejectModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" id="rejectForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reject">
                <input type="hidden" name="participation_id" id="rejectParticipationId">
                <div class="modal-header">
                    <h5 class="modal-title" id="rejectModalTitle">Απόρριψη Αίτησης</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p id="rejectModalText">Απόρριψη αίτησης του <strong id="rejectVolunteerName"></strong>;</p>
                    <div class="mb-3">
                        <label class="form-label">Αιτιολογία (προαιρετική)</label>
                        <textarea class="form-control" name="reason" id="rejectReason" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-danger" id="rejectSubmitBtn">Ακύρωση Συμμετοχής</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Single Attendance Modal -->
<div class="modal fade" id="attendModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" id="attendForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="mark_attended">
                <input type="hidden" name="participation_id" id="attendParticipationId">
                <div class="modal-header">
                    <h5 class="modal-title">Καταγραφή Παρουσίας</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Καταγραφή παρουσίας για <strong id="attendVolunteerName"></strong></p>
                    <div class="mb-3">
                        <label class="form-label">Πραγματικές Ώρες</label>
                        <input type="number" step="0.01" min="0" class="form-control" name="actual_hours" id="attendHours">
                        <small class="text-muted">Προγραμματισμένες: <span id="attendScheduledHours"></span> ώρες</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-success">Καταγραφή</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Reactivate Volunteer Modal -->
<div class="modal fade" id="reactivateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post" id="reactivateForm">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="reactivate">
                <input type="hidden" name="participation_id" id="reactivateParticipationId">
                <div class="modal-header bg-success text-white">
                    <h5 class="modal-title"><i class="bi bi-arrow-clockwise me-1"></i>Επανενεργοποίηση Εθελοντή</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Θέλετε να επανενεργοποιήσετε τη συμμετοχή του <strong id="reactivateVolunteerName"></strong>;</p>
                    <div class="alert alert-info mb-0">
                        <i class="bi bi-info-circle me-1"></i>
                        Η αίτηση θα οριστεί ως <strong>ΕΓΚΕΚΡΙΜΕΝΗ</strong> και ο εθελοντής θα ειδοποιηθεί με email.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Άκυρο</button>
                    <button type="submit" class="btn btn-success">
                        <i class="bi bi-arrow-clockwise me-1"></i>Επανενεργοποίηση
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Delete Shift Confirmation Modal -->
<?php 
$activeParticipants = array_filter($participants, function($p) {
    return in_array($p['status'], [PARTICIPATION_PENDING, PARTICIPATION_APPROVED]);
});
?>
<div class="modal fade" id="deleteShiftModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="bi bi-exclamation-triangle me-1"></i>Διαγραφή Βάρδιας</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-circle me-1"></i>
                        <strong>Προσοχή!</strong> Αυτή η ενέργεια δεν μπορεί να αναιρεθεί.
                    </div>
                    
                    <?php if (count($activeParticipants) > 0): ?>
                        <div class="alert alert-warning">
                            <i class="bi bi-people me-1"></i>
                            <strong>Οι παρακάτω <?= count($activeParticipants) ?> αιτήσεις θα ακυρωθούν:</strong>
                        </div>
                        <ul class="list-group mb-3">
                            <?php foreach ($activeParticipants as $p): ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center">
                                    <span>
                                        <i class="bi bi-person me-1"></i><?= h($p['name']) ?>
                                    </span>
                                    <?php if ($p['status'] === PARTICIPATION_APPROVED): ?>
                                        <span class="badge bg-success">Εγκεκριμένη</span>
                                    <?php else: ?>
                                        <span class="badge bg-warning">Εκκρεμεί</span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <p class="text-muted mb-0">
                            <i class="bi bi-bell me-1"></i>
                            Οι εθελοντές θα ειδοποιηθούν αυτόματα για την ακύρωση.
                        </p>
                    <?php else: ?>
                        <p class="mb-0">Η βάρδια δεν έχει ενεργές αιτήσεις συμμετοχής.</p>
                    <?php endif; ?>
                    
                    <hr>
                    <p class="mb-0"><strong>Είστε σίγουροι ότι θέλετε να διαγράψετε τη βάρδια;</strong></p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-danger">
                        <i class="bi bi-trash me-1"></i>Διαγραφή
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($qrEnabled && $canManage && !empty($shift['qr_token'])): ?>
<!-- QR Παρουσίας Modal -->
<div class="modal fade" id="qrModal" tabindex="-1" aria-labelledby="qrModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="qrModalLabel"><i class="bi bi-qr-code me-2"></i>QR Παρουσίας</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <?php
                $checkinUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                    . '://' . $_SERVER['HTTP_HOST']
                    . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/checkin.php?token='
                    . urlencode($shift['qr_token']);
                ?>
                <p class="text-muted small mb-3">
                    <strong><?= h($shift['mission_title']) ?></strong><br>
                    <?= formatDateTime($shift['start_time']) ?> – <?= date('H:i', strtotime($shift['end_time'])) ?>
                </p>
                <div class="d-inline-block p-2 border rounded-3 bg-white shadow-sm mb-3" id="qrImageWrapper">
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=220x220&ecc=M&data=<?= urlencode($checkinUrl) ?>"
                         width="220" height="220" alt="QR Παρουσίας"
                         class="d-block mx-auto">
                </div>
                <p class="text-muted" style="font-size:.8rem; word-break:break-all;">
                    <i class="bi bi-link-45deg me-1"></i><?= h($checkinUrl) ?>
                </p>
                <?php if ($myParticipation && $myParticipation['status'] === PARTICIPATION_APPROVED): ?>
                <hr class="my-2">
                <?php if (!empty($myParticipation['attendance_confirmed_at'])): ?>
                    <div class="alert alert-success py-2 mb-0 small">
                        <i class="bi bi-check-circle-fill me-1"></i>Η παρουσία καταγράφηκε: <strong><?= formatDateTime($myParticipation['attendance_confirmed_at']) ?></strong>
                    </div>
                <?php else: ?>
                    <form method="post" class="mt-2">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="self_checkin">
                        <button type="submit" class="btn btn-success w-100" data-bs-dismiss="modal">
                            <i class="bi bi-person-check me-1"></i>Είμαι Παρών
                        </button>
                    </form>
                <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-secondary" onclick="window.print()">
                    <i class="bi bi-printer me-1"></i>Εκτύπωση
                </button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Κλείσιμο</button>
            </div>
        </div>
    </div>
</div>
<style>
@media print {
    body > *:not(#qrPrintArea) { display: none !important; }
    .modal { display: block !important; position: static !important; }
    .modal-dialog { box-shadow: none; }
    .modal-footer, .modal-header .btn-close { display: none !important; }
}
</style>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>

<script>
// Participant filters (team / category / status) and bulk selection.
(function() {
    var cols = document.querySelectorAll('.part-col');
    if (!cols.length) return;
    var fTeam = document.getElementById('filterTeam');
    var fType = document.getElementById('filterType');
    var fStatus = document.getElementById('filterStatus');
    var fCheckin = document.getElementById('filterCheckin');
    var countEl = document.getElementById('filterCount');
    var bulkCount = document.getElementById('bulkCount');
    var selectAll = document.getElementById('bulkSelectAll');
    var bulkForm = document.getElementById('bulkForm');

    function visibleChecks() {
        return Array.prototype.filter.call(document.querySelectorAll('.part-check'), function(cb) {
            return !cb.closest('.part-col').classList.contains('d-none');
        });
    }
    function updateBulk() {
        if (!bulkCount) return;
        var checked = document.querySelectorAll('.part-check:checked').length;
        bulkCount.textContent = checked + (checked === 1 ? ' επιλεγμένος' : ' επιλεγμένοι');
        var vis = visibleChecks();
        if (selectAll) selectAll.checked = vis.length > 0 && vis.every(function(cb) { return cb.checked; });
    }
    function applyFilters() {
        var team = fTeam.value, type = fType.value, status = fStatus.value, checkin = fCheckin.value, shown = 0;
        cols.forEach(function(col) {
            var ok = (!team || col.dataset.team === team)
                && (!type || col.dataset.type === type)
                && (!status || col.dataset.status === status)
                && (!checkin || col.dataset.checkin === checkin);
            col.classList.toggle('d-none', !ok);
            if (ok) {
                shown++;
            } else {
                // A card that is hidden must never be acted on by the bulk buttons.
                var cb = col.querySelector('.part-check');
                if (cb) cb.checked = false;
            }
        });
        countEl.textContent = (team || type || status || checkin) ? ('Εμφανίζονται ' + shown + ' από ' + cols.length) : '';
        updateBulk();
    }
    [fTeam, fType, fStatus, fCheckin].forEach(function(el) { el.addEventListener('change', applyFilters); });
    document.querySelectorAll('.part-check').forEach(function(cb) { cb.addEventListener('change', updateBulk); });
    if (selectAll) {
        selectAll.addEventListener('change', function() {
            visibleChecks().forEach(function(cb) { cb.checked = selectAll.checked; });
            updateBulk();
        });
    }
    if (bulkForm) {
        bulkForm.addEventListener('submit', function(e) {
            var n = document.querySelectorAll('.part-check:checked').length;
            var label = (e.submitter && e.submitter.dataset.bulkLabel) || 'ενέργεια';
            if (!n) {
                e.preventDefault();
                alert('Δεν έχετε επιλέξει κανέναν εθελοντή.');
                return;
            }
            var silent = e.submitter && e.submitter.dataset.bulkSilent;
            var notify = (!silent && document.getElementById('bulkNotify').checked) ? 'Οι εθελοντές θα ειδοποιηθούν.' : 'Οι εθελοντές ΔΕΝ θα ειδοποιηθούν.';
            if (!confirm('Μαζική ' + label + ' για ' + n + ' εθελοντές;\n' + notify)) e.preventDefault();
        });
    }
    updateBulk();
})();
</script>

<?php if ($canManage): ?>
<script>
document.querySelectorAll('.edit-notes-btn').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        var id = this.getAttribute('data-id');
        var name = this.getAttribute('data-name');
        var notes = this.getAttribute('data-notes');
        
        document.getElementById('notesParticipationId').value = id;
        document.getElementById('notesVolunteerName').textContent = name;
        document.getElementById('notesTextarea').value = notes || '';
        
        var modal = new bootstrap.Modal(document.getElementById('editNotesModal'));
        modal.show();
    });
});

// Reject buttons
document.querySelectorAll('.reject-btn').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        var id = this.getAttribute('data-id');
        var name = this.getAttribute('data-name');
        var type = this.getAttribute('data-type');
        
        document.getElementById('rejectParticipationId').value = id;
        document.getElementById('rejectVolunteerName').textContent = name;
        document.getElementById('rejectReason').value = '';
        
        if (type === 'cancel') {
            document.getElementById('rejectModalTitle').textContent = 'Ακύρωση Έγκρισης';
            document.getElementById('rejectSubmitBtn').textContent = 'Ακύρωση';
        } else {
            document.getElementById('rejectModalTitle').textContent = 'Απόρριψη Αίτησης';
            document.getElementById('rejectSubmitBtn').textContent = 'Απόρριψη';
        }
        
        var modal = new bootstrap.Modal(document.getElementById('rejectModal'));
        modal.show();
    });
});

// Reactivate buttons
document.querySelectorAll('.reactivate-btn').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();

        document.getElementById('reactivateParticipationId').value = this.getAttribute('data-id');
        document.getElementById('reactivateVolunteerName').textContent = this.getAttribute('data-name');

        new bootstrap.Modal(document.getElementById('reactivateModal')).show();
    });
});

// Attend buttons
document.querySelectorAll('.attend-btn').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        
        var id = this.getAttribute('data-id');
        var name = this.getAttribute('data-name');
        var hours = this.getAttribute('data-hours');
        
        document.getElementById('attendParticipationId').value = id;
        document.getElementById('attendVolunteerName').textContent = name;
        document.getElementById('attendHours').value = hours;
        document.getElementById('attendScheduledHours').textContent = hours;
        
        var modal = new bootstrap.Modal(document.getElementById('attendModal'));
        modal.show();
    });
});
</script>
<?php endif; ?>

<?php if ($canManage && !empty($availableVolunteers)): ?>
<script src="https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js" integrity="sha384-d3UHjPdzJkZuk5H3qKYMLRyWLAQBJbby2yr2Q58hXXtAGF8RSNO9jpLDlKKPv5v3" crossorigin="anonymous"></script>
<script>
$(document).ready(function() {
    $('#volunteerSelect').select2({
        theme: 'bootstrap-5',
        dropdownParent: $('#addVolunteerModal'),
        placeholder: 'Πληκτρολογήστε για αναζήτηση...',
        allowClear: true,
        language: {
            noResults: function() { return 'Δεν βρέθηκαν αποτελέσματα'; },
            searching: function() { return 'Αναζήτηση...'; }
        }
    });
});

// Mass Add Volunteers Logic
document.addEventListener('DOMContentLoaded', function() {
    const searchInput = document.getElementById('massAddSearch');
    const selectAllCheckbox = document.getElementById('selectAllVolunteers');
    const volunteerCheckboxes = document.querySelectorAll('.volunteer-checkbox');
    const volunteerItems = document.querySelectorAll('.volunteer-item');
    const selectedCountBadge = document.getElementById('selectedCountBadge');
    const submitBtn = document.getElementById('massAddSubmitBtn');

    if (!searchInput) return;

    // Filter volunteers
    searchInput.addEventListener('input', function() {
        const term = this.value.toLowerCase();
        volunteerItems.forEach(item => {
            const name = item.querySelector('.volunteer-name').textContent.toLowerCase();
            const email = item.querySelector('.volunteer-email').textContent.toLowerCase();
            if (name.includes(term) || email.includes(term)) {
                item.style.display = '';
            } else {
                item.style.display = 'none';
            }
        });
        updateSelectAllState();
    });

    // Select All (only visible items)
    selectAllCheckbox.addEventListener('change', function() {
        const isChecked = this.checked;
        volunteerItems.forEach(item => {
            if (item.style.display !== 'none') {
                const cb = item.querySelector('.volunteer-checkbox');
                cb.checked = isChecked;
            }
        });
        updateCount();
    });

    // Individual checkbox change
    volunteerCheckboxes.forEach(cb => {
        cb.addEventListener('change', function() {
            updateCount();
            updateSelectAllState();
        });
    });

    function updateCount() {
        const count = document.querySelectorAll('.volunteer-checkbox:checked').length;
        selectedCountBadge.textContent = count + (count === 1 ? ' επιλεγμένος' : ' επιλεγμένοι');
        submitBtn.disabled = count === 0;
    }

    function updateSelectAllState() {
        const visibleItems = Array.from(volunteerItems).filter(item => item.style.display !== 'none');
        const visibleChecked = visibleItems.filter(item => item.querySelector('.volunteer-checkbox').checked);
        
        if (visibleItems.length === 0) {
            selectAllCheckbox.checked = false;
            selectAllCheckbox.indeterminate = false;
        } else if (visibleChecked.length === visibleItems.length) {
            selectAllCheckbox.checked = true;
            selectAllCheckbox.indeterminate = false;
        } else if (visibleChecked.length > 0) {
            selectAllCheckbox.checked = false;
            selectAllCheckbox.indeterminate = true;
        } else {
            selectAllCheckbox.checked = false;
            selectAllCheckbox.indeterminate = false;
        }
    }
});
</script>
<?php endif; ?>
