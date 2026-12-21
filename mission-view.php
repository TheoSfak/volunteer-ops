<?php
/**
 * VolunteerOps - View Mission
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

$id = (int) get('id');
if (!$id) {
    redirect('missions.php');
}

$mission = dbFetchOne(
    "SELECT m.*, d.name as department_name, br.name as branch_name, u.name as creator_name, r.name as responsible_name,
            mt.name as type_name, mt.color as type_color, mt.icon as type_icon
     FROM missions m
     LEFT JOIN departments d ON m.department_id = d.id
     LEFT JOIN departments br ON m.branch_id = br.id
     LEFT JOIN users u ON m.created_by = u.id
     LEFT JOIN users r ON m.responsible_user_id = r.id
     LEFT JOIN mission_types mt ON m.mission_type_id = mt.id
     WHERE m.id = ?",
    [$id]
);

if (!$mission) {
    setFlash('error', 'Η αποστολή δεν βρέθηκε.');
    redirect('missions.php');
}

// Participant-facing messages (email, in-app) name a drill as such.
$missionLabel = trainingTitlePrefix($mission) . $mission['title'];
$pageTitle = $mission['title'];
$user = getCurrentUser();

// Load series siblings if this mission belongs to a recurrence series
$seriesMissions = [];
$recurrenceInfo = null;
if (!empty($mission['recurrence_id'])) {
    $seriesMissions = dbFetchAll(
        "SELECT id, title, start_datetime, end_datetime, recurrence_instance_date, status
         FROM missions
         WHERE recurrence_id = ? AND deleted_at IS NULL
         ORDER BY start_datetime ASC",
        [$mission['recurrence_id']]
    );
    $recurrenceInfo = dbFetchOne(
        "SELECT type, weekdays, random_dates, interval_days, end_date FROM mission_recurrences WHERE id = ?",
        [$mission['recurrence_id']]
    );
}

// Τ.Ε.Π.: αποκλεισμός για μη-δόκιμους / μη-admins που δεν είναι υπεύθυνοι αποστολής
if (isTepMission((int)($mission['mission_type_id'] ?? 0)) && !canSeeTep($mission['responsible_user_id'])) {
    setFlash('error', 'Δεν έχετε πρόσβαση σε αποστολές Τ.Ε.Π.');
    redirect('missions.php');
}

// Permission flags for this page
$canViewAllMissions = hasPagePermission('missions_view');   // see draft/closed/completed
$canManageMissions  = hasPagePermission('missions_manage'); // edit/status/delete
$canManageShifts    = hasPagePermission('shifts_manage');   // approve/reject participants

// QR feature flags: two independent mission-level QR codes.
// «QR Παρουσίας» auto-matches the scan to whichever shift the volunteer is
// already approved on (pickMissionShiftForCheckin, used by checkin.php).
// «QR Συμμετοχής» signs the scanning volunteer up for a shift they are not
// on yet (pickMissionShiftForJoin, used by mission-join.php).
$qrEnabled     = getSetting('qr_checkin_enabled', '0') === '1';
$joinQrEnabled = getSetting('qr_join_enabled', '0') === '1';
$canShowQr     = $qrEnabled && $canManageMissions && $mission['status'] !== STATUS_COMPLETED;
$canShowJoinQr = $joinQrEnabled && $canManageMissions && $mission['status'] !== STATUS_COMPLETED;

// Check if user has approved participation (for chat access, and for a
// completed mission below)
$isApprovedParticipant = false;
if (!$canViewAllMissions) {
    $isApprovedParticipant = dbFetchValue(
        "SELECT COUNT(*) FROM participation_requests pr
         INNER JOIN shifts s ON pr.shift_id = s.id
         WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?",
        [$id, $user['id'], PARTICIPATION_APPROVED]
    ) > 0;
}

// Non-admins can only view OPEN missions; users with missions_view see all statuses.
// A COMPLETED mission stays open to the people who took part in it: that is
// where its debrief is shown, and the "mission completed" email and
// notification (mission-debrief.php) link every participant straight here.
// Without this they were bounced to missions.php, so the button in that email
// led nowhere.
$allowedStatuses = [STATUS_OPEN, STATUS_CLOSED];
$isResponsible = !empty($mission['responsible_user_id']) && $mission['responsible_user_id'] == $user['id'];
$isMissingPersonMission = ((int)($mission['mission_type_id'] ?? 0) === missingPersonMissionTypeId());
$participantSeesCompleted = $isApprovedParticipant && $mission['status'] === STATUS_COMPLETED;
if (!$canViewAllMissions && !$isResponsible && !$participantSeesCompleted && !in_array($mission['status'], $allowedStatuses)) {
    setFlash('error', 'Δεν έχετε πρόσβαση σε αυτή την αποστολή.');
    redirect('missions.php');
}

// Get shifts
$shifts = dbFetchAll(
    "SELECT s.*,
            (SELECT COUNT(*) FROM participation_requests WHERE shift_id = s.id AND status = ?) as approved_count,
            (SELECT COUNT(*) FROM participation_requests WHERE shift_id = s.id AND status = ?) as pending_count
     FROM shifts s
     WHERE s.mission_id = ?
     ORDER BY s.start_time ASC",
    [PARTICIPATION_APPROVED, PARTICIPATION_PENDING, $id]
);

// Check if current user has applied to any shift
$userParticipations = [];
if (!$canViewAllMissions) {
    $rawParts = dbFetchAll(
        "SELECT id, shift_id, status FROM participation_requests WHERE volunteer_id = ? AND shift_id IN (SELECT id FROM shifts WHERE mission_id = ?)",
        [$user['id'], $id]
    );
    $userParticipations = [];
    foreach ($rawParts as $rp) {
        $userParticipations[$rp['shift_id']] = ['status' => $rp['status'], 'id' => $rp['id']];
    }
}

$canAccessChat = $canViewAllMissions || $isApprovedParticipant;

// Get chat messages if user has access
$chatMessages = [];
if ($canAccessChat) {
    $chatMessages = dbFetchAll(
        "SELECT m.*, u.name as user_name 
         FROM mission_chat_messages m
         INNER JOIN users u ON m.user_id = u.id
         WHERE m.mission_id = ?
         ORDER BY m.created_at ASC",
        [$id]
    );
}

// Get available volunteers for admin manual add
$availableVolunteers = [];
if ($canManageMissions) {
    $availableVolunteers = dbFetchAll(
        "SELECT id, name, email, role, is_external, guest_org_name, is_dog_handler, dog_name, is_team_captain FROM users
         WHERE is_active = 1
         ORDER BY name"
    );
}

// Get debrief if it exists (even if status is not completed yet, e.g. reopened)
$debrief = dbFetchOne(
    "SELECT md.*, COALESCE(u.name, 'Άγνωστος') as submitter_name 
     FROM mission_debriefs md
     LEFT JOIN users u ON md.submitted_by = u.id
     WHERE md.mission_id = ?",
    [$id]
);

// Weather forecast (null if not applicable or no API key configured)
require_once __DIR__ . '/includes/weather.php';
$weather = getWeatherForMission($mission);

// Handle actions
if (isPost()) {
    verifyCsrf();
    $action = post('action');
    
    switch ($action) {
        case 'delete_chat_message':
            if ($canManageMissions && $canAccessChat) {
                $messageId = post('message_id');
                if ($messageId) {
                    dbExecute("DELETE FROM mission_chat_messages WHERE id = ? AND mission_id = ?", [$messageId, $id]);
                    setFlash('success', 'Το μήνυμα διαγράφηκε.');
                }
                redirect('mission-view.php?id=' . $id . '#chat');
            }
            break;
            
        case 'send_chat_message':
            if ($canAccessChat) {
                $message = trim(post('message'));
                if (!empty($message)) {
                    dbInsert(
                        "INSERT INTO mission_chat_messages (mission_id, user_id, message) VALUES (?, ?, ?)",
                        [$id, $user['id'], $message]
                    );
                    setFlash('success', 'Το μήνυμα στάλθηκε.');
                }
                redirect('mission-view.php?id=' . $id . '#chat');
            }
            break;
            
        case 'resend_email':
            if ($canManageMissions && $mission['status'] === STATUS_OPEN) {
                // Same audience rules as when the mission first went live
                // (includes/mission-notify-fields.php, read by the shared
                // getMissionNotifyRecipients()): All / by Role / by Volunteer
                // Type / by Position, always excluding guests and mission
                // visitors. A reminder that ignored the original targeting
                // would reach people the admin deliberately left out the
                // first time.
                $audience   = getMissionNotifyRecipients($_POST);
                if (!empty($audience['notify_blocked'])) {
                    setFlash('warning', 'Δεν στάλθηκε υπενθύμιση: ' . $audience['label'] . '.');
                    break;
                }
                $recipients = $audience['volunteers'];
                $missionUrl = rtrim(BASE_URL, '/') . '/mission-view.php?id=' . $id;
                $appName = getSetting('app_name', 'VolunteerOps');
                $sent = 0;

                $userIds = array_column($recipients, 'id');
                if (!empty($userIds)) {
                    sendBulkNotifications(
                        $userIds,
                        'Υπενθύμιση Αποστολής: ' . $missionLabel,
                        'Η αποστολή είναι ακόμα ανοιχτή και αναζητά εθελοντές. Δείτε τις διαθέσιμες βάρδιες.',
                        'info',
                        '',
                        ['url' => 'mission-view.php?id=' . $id]
                    );
                }

                foreach ($recipients as $v) {
                    if (!empty($v['email'])) {
                        sendNotificationEmail('mission_reminder', $v['email'], [
                            'user_name'           => $v['name'],
                            'mission_title'       => $missionLabel,
                            'mission_description' => $mission['description'] ?? '',
                            'mission_url'         => $missionUrl,
                            'app_name'            => $appName,
                        ]);
                        $sent++;
                    }
                }
                logAudit('resend_mission_email', 'missions', $id);
                setFlash('success', 'Στάλθηκε υπενθύμιση σε ' . $sent . ' χρήστες (' . $audience['label'] . ').');
            }
            break;

        case 'publish':
            if ($canManageMissions && $mission['status'] === STATUS_DRAFT) {
                dbExecute("UPDATE missions SET status = ?, updated_at = NOW() WHERE id = ?", [STATUS_OPEN, $id]);
                logAudit('publish', 'missions', $id);

                // Auto-create a shift if none exist
                $shiftCount = (int) dbFetchValue("SELECT COUNT(*) FROM shifts WHERE mission_id = ?", [$id]);
                if ($shiftCount === 0) {
                    dbInsert(
                        "INSERT INTO shifts (mission_id, start_time, end_time, max_volunteers, min_volunteers, created_at, updated_at)
                         VALUES (?, ?, ?, 5, 1, NOW(), NOW())",
                        [$id, $mission['start_datetime'], $mission['end_datetime']]
                    );
                    logAudit('auto_create_shift', 'shifts', $id, 'Αυτόματη δημιουργία βαρδίας κατά τη δημοσίευση');
                }

                // Notify volunteers based on the targeting selection. Both
                // the audience rules and the send itself live in one place
                // now (sendMissionOpenedNotifications, includes/email.php):
                // mission-form.php's "save straight as Ανοιχτή" path calls
                // the very same function with the very same field names.
                if (isset($_POST['notify_volunteers'])) {
                    $notify = sendMissionOpenedNotifications($id, $mission, $_POST);
                    // Only a real delivery failure warrants a warning here;
                    // opt-outs are reported inside the summary but stay success.
                    setFlash(($notify['failed'] > 0 || !empty($notify['notify_blocked'])) ? 'warning' : 'success',
                        'Η αποστολή δημοσιεύτηκε.' . missionNotifySummary($notify));
                } else {
                    setFlash('success', 'Η αποστολή δημοσιεύτηκε.');
                }

                redirect('mission-view.php?id=' . $id);
            }
            break;
            
        case 'close':
            if (($canManageMissions || $isResponsible) && $mission['status'] === STATUS_OPEN) {
                dbExecute("UPDATE missions SET status = ?, updated_at = NOW() WHERE id = ?", [STATUS_CLOSED, $id]);
                logAudit('close', 'missions', $id);
                // A mission that is over must not leave a camera running on
                // someone. Runs before the debrief notice purely so a failure
                // here cannot swallow that notification.
                $endedLive = endAllLiveStreamsForMission($id, (int) $user['id']);
                if ($endedLive > 0) {
                    logAudit('end_live_on_mission_close', 'missions', $id, null, ['ended' => $endedLive]);
                }
                notifyGuestsMissionDebriefEligible($id);
                setFlash('success', 'Η αποστολή έκλεισε.');
                redirect('mission-view.php?id=' . $id);
            }
            break;
            
        case 'complete':
            if ($canManageMissions && $mission['status'] === STATUS_CLOSED) {
                // Redirect to debrief form instead of completing immediately
                redirect('mission-debrief.php?id=' . $id);
            }
            break;
            
        case 'complete_only':
            if ($canManageMissions && $mission['status'] === STATUS_CLOSED) {
                dbExecute("UPDATE missions SET status = ?, updated_at = NOW() WHERE id = ?", [STATUS_COMPLETED, $id]);
                logAudit('complete_only', 'missions', $id);
                setFlash('success', 'Η αποστολή ολοκληρώθηκε (χωρίς αλλαγή στην αναφορά).');
                redirect('mission-view.php?id=' . $id);
            }
            break;
            
        case 'reopen_to_closed':
            if ($canManageMissions && $mission['status'] === STATUS_COMPLETED) {
                dbExecute("UPDATE missions SET status = ?, updated_at = NOW() WHERE id = ?", [STATUS_CLOSED, $id]);
                logAudit('reopen_to_closed', 'missions', $id);
                setFlash('success', 'Η αποστολή επέστρεψε σε «Κλειστή». Μπορείτε να αλλάξετε παρουσίες και εθελοντές.');
                redirect('mission-view.php?id=' . $id);
            }
            break;
            
        case 'cancel':
            if ($canManageMissions && in_array($mission['status'], [STATUS_DRAFT, STATUS_OPEN])) {
                $reason = post('cancellation_reason');
                
                db()->beginTransaction();
                try {
                    dbExecute(
                        "UPDATE missions SET status = ?, cancellation_reason = ?, canceled_by = ?, canceled_at = NOW(), updated_at = NOW() WHERE id = ?",
                        [STATUS_CANCELED, $reason, $user['id'], $id]
                    );
                    logAudit('cancel', 'missions', $id, null, ['reason' => $reason]);

                    // Notify all volunteers with PENDING or APPROVED participation in any shift
                    $cancelShifts = dbFetchAll("SELECT id FROM shifts WHERE mission_id = ?", [$id]);
                    $cancelShiftIds = array_column($cancelShifts, 'id');
                    $notifiedCancel = [];
                    if (!empty($cancelShiftIds)) {
                        $ph = implode(',', array_fill(0, count($cancelShiftIds), '?'));
                        $cancelParticipants = dbFetchAll(
                            "SELECT DISTINCT pr.volunteer_id, u.name, u.email
                             FROM participation_requests pr
                             JOIN users u ON pr.volunteer_id = u.id
                             WHERE pr.shift_id IN ($ph) AND pr.status IN (?,?)",
                            array_merge($cancelShiftIds, [PARTICIPATION_PENDING, PARTICIPATION_APPROVED])
                        );
                        
                        $userIds = array_column($cancelParticipants, 'volunteer_id');
                        if (!empty($userIds)) {
                            sendBulkNotifications(
                                $userIds,
                                'Ακύρωση Αποστολής: ' . $missionLabel,
                                'Η αποστολή ακυρώθηκε' . ($reason ? '. Λόγος: ' . $reason : '') . '. Οι αιτήσεις σας ακυρώθηκαν αυτόματα.',
                                'warning',
                                '',
                                ['url' => 'mission-view.php?id=' . $id]
                            );
                        }
                        
                        foreach ($cancelParticipants as $cp) {
                            if (in_array($cp['volunteer_id'], $notifiedCancel)) continue;
                            $notifiedCancel[] = $cp['volunteer_id'];
                            // Email
                            if (!empty($cp['email'])) {
                                sendNotificationEmail('mission_canceled', $cp['email'], [
                                    'user_name'     => $cp['name'],
                                    'mission_title' => $missionLabel,
                                    'reason'        => $reason ?: 'Δεν δόθηκε αιτιολογία.',
                                ]);
                            }
                        }
                    }
                    
                    db()->commit();
                    
                    $msg = 'Η αποστολή ακυρώθηκε.';
                    if (!empty($notifiedCancel)) {
                        $msg .= ' Ειδοποιήθηκαν ' . count($notifiedCancel) . ' εθελοντές.';
                    }
                    setFlash('success', $msg);
                } catch (Exception $e) {
                    db()->rollBack();
                    setFlash('error', 'Σφάλμα κατά την ακύρωση της αποστολής.');
                }
                redirect('missions.php');
            }
            break;
            
        case 'delete':
            if ($canManageMissions) {
                // Get all shifts for this mission
                $missionShifts = dbFetchAll("SELECT id FROM shifts WHERE mission_id = ?", [$id]);
                $shiftIds = array_column($missionShifts, 'id');
                $notifiedUsers = [];

                db()->beginTransaction();
                try {
                    if (!empty($shiftIds)) {
                        // Get all affected participants (PENDING or APPROVED)
                        $placeholders = implode(',', array_fill(0, count($shiftIds), '?'));
                        $affectedParticipants = dbFetchAll(
                            "SELECT DISTINCT pr.volunteer_id, u.name, u.email
                             FROM participation_requests pr 
                             JOIN users u ON pr.volunteer_id = u.id 
                             WHERE pr.shift_id IN ($placeholders) AND pr.status IN (?,?)",
                            array_merge($shiftIds, [PARTICIPATION_PENDING, PARTICIPATION_APPROVED])
                        );
                        
                        // Bulk in-app notification
                        $notifiedUsers = array_column($affectedParticipants, 'volunteer_id');
                        if (!empty($notifiedUsers)) {
                            sendBulkNotifications(
                                $notifiedUsers,
                                'Διαγραφή Αποστολής: ' . $missionLabel,
                                'Η αποστολή "' . $missionLabel . '" διαγράφηκε. Όλες οι αιτήσεις σας ακυρώθηκαν αυτόματα.'
                            );
                        }
                        
                        // Email each affected volunteer
                        foreach ($affectedParticipants as $participant) {
                            if (!empty($participant['email'])) {
                                sendNotificationEmail('mission_canceled', $participant['email'], [
                                    'user_name'     => $participant['name'],
                                    'mission_title' => $missionLabel,
                                    'reason'        => 'Η αποστολή διαγράφηκε από διαχειριστή.',
                                ]);
                            }
                        }
                        
                        // Delete participation requests
                        dbExecute("DELETE FROM participation_requests WHERE shift_id IN ($placeholders)", $shiftIds);
                        
                        // Delete shifts
                        dbExecute("DELETE FROM shifts WHERE mission_id = ?", [$id]);
                    }
                    
                    // Soft delete mission
                    dbExecute("UPDATE missions SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?", [$id]);
                    logAudit('delete', 'missions', $id, 'Notified ' . count($notifiedUsers) . ' volunteers');
                    
                    db()->commit();
                    
                    $msg = 'Η αποστολή διαγράφηκε.';
                    if (!empty($notifiedUsers)) {
                        $msg .= ' Ειδοποιήθηκαν ' . count($notifiedUsers) . ' εθελοντές.';
                    }
                    setFlash('success', $msg);
                } catch (Exception $e) {
                    db()->rollBack();
                    setFlash('error', 'Σφάλμα κατά τη διαγραφή της αποστολής.');
                }
                redirect('missions.php');
            }
            break;
            
        case 'apply':
            $shiftId = post('shift_id');
            $volunteerNotes = post('volunteer_notes');
            // Block volunteer apply if mission has expired
            $missionExpired = in_array($mission['status'], [STATUS_OPEN, STATUS_CLOSED]) && strtotime($mission['end_datetime']) < time();
            if ($missionExpired && !$canManageMissions) {
                setFlash('error', 'Η αποστολή είναι ακόμα ανοιχτή αλλά ο χρόνος διεξαγωγής έχει παρέλθει. Δεν μπορείτε να υποβάλετε αίτηση.');
                redirect('mission-view.php?id=' . $id);
            }
            if (!empty($mission['is_locked']) && !$canManageMissions) {
                setFlash('error', 'Σε αυτή την αποστολή μόνο ο διαχειριστής μπορεί να προσθέσει εθελοντές.');
                redirect('mission-view.php?id=' . $id);
            }
            if ($shiftId && !$canManageMissions) {
                // Check if already applied
                $existing = dbFetchValue(
                    "SELECT COUNT(*) FROM participation_requests WHERE volunteer_id = ? AND shift_id = ?",
                    [$user['id'], $shiftId]
                );
                
                if (!$existing) {
                    dbInsert(
                        "INSERT INTO participation_requests (volunteer_id, shift_id, status, notes, created_at, updated_at) VALUES (?, ?, ?, ?, NOW(), NOW())",
                        [$user['id'], $shiftId, PARTICIPATION_PENDING, $volunteerNotes ?: null]
                    );
                    logAudit('apply', 'participation_requests', null, null, ['shift_id' => $shiftId]);
                    setFlash('success', 'Η αίτησή σας υποβλήθηκε.');
                } else {
                    setFlash('error', 'Έχετε ήδη υποβάλει αίτηση για αυτή τη βάρδια.');
                }
                redirect('mission-view.php?id=' . $id);
            }
            break;
            
        case 'manual_add_volunteer':
            if ($canManageMissions && $mission['status'] !== STATUS_COMPLETED) {
                $shiftIds = post('shift_ids', []); // Array of shift IDs
                $volunteerId = post('volunteer_id');
                $adminNotes = post('admin_notes');
                
                if (!empty($shiftIds) && $volunteerId) {
                    $addedCount = 0;
                    $skippedCount = 0;
                    
                    // Get volunteer info once
                    $volunteer = dbFetchOne("SELECT name, email FROM users WHERE id = ?", [$volunteerId]);
                    
                    foreach ($shiftIds as $shiftId) {
                        // Check if already has an active (PENDING/APPROVED) participation
                        $existingPr = dbFetchOne(
                            "SELECT id, status FROM participation_requests WHERE volunteer_id = ? AND shift_id = ?",
                            [$volunteerId, $shiftId]
                        );
                        
                        if ($existingPr && in_array($existingPr['status'], [PARTICIPATION_PENDING, PARTICIPATION_APPROVED])) {
                            // Already active — skip
                            $skippedCount++;
                        } else {
                            if ($existingPr) {
                                // Reactivate existing rejected/canceled record
                                dbExecute(
                                    "UPDATE participation_requests 
                                     SET status = ?, rejection_reason = NULL, admin_notes = ?, 
                                         decided_by = ?, decided_at = NOW(), updated_at = NOW() 
                                     WHERE id = ?",
                                    [PARTICIPATION_APPROVED, $adminNotes, $user['id'], $existingPr['id']]
                                );
                                $prId = $existingPr['id'];
                            } else {
                                // Insert new record
                                $prId = dbInsert(
                                    "INSERT INTO participation_requests 
                                     (volunteer_id, shift_id, status, admin_notes, decided_by, decided_at, created_at, updated_at) 
                                     VALUES (?, ?, ?, ?, ?, NOW(), NOW(), NOW())",
                                    [$volunteerId, $shiftId, PARTICIPATION_APPROVED, $adminNotes, $user['id']]
                                );
                            }
                            
                            // Get shift info with mission details
                            $shift = dbFetchOne(
                                "SELECT s.*, m.title as mission_title, m.location, m.is_training 
                                 FROM shifts s 
                                 JOIN missions m ON s.mission_id = m.id 
                                 WHERE s.id = ?",
                                [$shiftId]
                            );
                            
                            $shiftLabel = trainingTitlePrefix($shift) . $shift['mission_title'];
                            // Send notification email
                            if ($volunteer && !empty($volunteer['email']) && isNotificationEnabled('admin_added_volunteer')) {
                                $gcalLink = buildGcalLink($shiftLabel, $shift['start_time'], $shift['end_time'], $shift['location'] ?: '');
                                sendNotificationEmail(
                                    'admin_added_volunteer',
                                    $volunteer['email'],
                                    [
                                        'user_name'     => $volunteer['name'],
                                        'mission_title' => $shiftLabel,
                                        'shift_date'    => formatDateTime($shift['start_time'], 'd/m/Y'),
                                        'shift_time'    => formatDateTime($shift['start_time'], 'H:i') . ' - ' . formatDateTime($shift['end_time'], 'H:i'),
                                        'location'      => $shift['location'] ?: 'Θα ανακοινωθεί',
                                        'admin_notes'   => $adminNotes ?: 'Προστεθήκατε από τον διαχειριστή.',
                                        'gcal_link'     => $gcalLink,
                                    ]
                                );
                            }
                            
                            // Send in-app notification
                            sendNotification(
                                $volunteerId,
                                'Τοποθετήθηκατε σε βάρδια',
                                'Ο διαχειριστής σας τοποθέτησε στη βάρδια: ' . $shiftLabel . ' - ' . formatDateTime($shift['start_time']),
                                'success',
                                '',
                                ['url' => 'mission-view.php?id=' . $id]
                            );
                            
                            logAudit('manual_add_volunteer', 'participation_requests', $prId);
                            $addedCount++;
                        }
                    }
                    
                    $message = '';
                    if ($addedCount > 0) {
                        $message = "Ο εθελοντής προστέθηκε σε {$addedCount} βάρδια/ες.";
                    }
                    if ($skippedCount > 0) {
                        $message .= " {$skippedCount} βάρδια/ες παραλείφθηκαν (ήδη συμμετέχει).";
                    }
                    
                    setFlash($addedCount > 0 ? 'success' : 'warning', $message);
                }
                redirect('mission-view.php?id=' . $id);
            }
            break;
    }
}

// Detect overdue mission (past end date but not closed/completed/canceled)
$isOverdue = in_array($mission['status'], [STATUS_OPEN, STATUS_CLOSED])
    && strtotime($mission['end_datetime']) < time();

// Lazy-generate the mission-level QR tokens (admin/manager only)
if ($canShowQr && empty($mission['qr_token'])) {
    $token = bin2hex(random_bytes(32));
    dbExecute("UPDATE missions SET qr_token = ? WHERE id = ?", [$token, $id]);
    $mission['qr_token'] = $token;
}
if ($canShowJoinQr && empty($mission['join_qr_token'])) {
    $joinToken = bin2hex(random_bytes(32));
    dbExecute("UPDATE missions SET join_qr_token = ? WHERE id = ?", [$joinToken, $id]);
    $mission['join_qr_token'] = $joinToken;
}

$clockMission = $mission; // the clock strip names its prefecture (includes/clock-place.php)
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-0">
            <?= h($mission['title']) ?>
            <?= trainingMissionBadgeHtml($mission) ?>
            <?php if (!empty($mission['type_name'])): ?>
                <span class="badge bg-<?= h($mission['type_color'] ?? 'secondary') ?>">
                    <i class="bi <?= h($mission['type_icon'] ?? 'bi-flag') ?>"></i>
                    <?= h($mission['type_name']) ?>
                </span>
            <?php endif; ?>
            <?php if ($mission['is_urgent']): ?>
                <span class="badge bg-danger">Επείγον</span>
            <?php endif; ?>
            <?php if (!empty($mission['is_locked'])): ?>
                <span class="badge bg-secondary" title="Μόνο ο διαχειριστής μπορεί να προσθέσει εθελοντές σε αυτή την αποστολή" data-bs-toggle="tooltip">
                    <i class="bi bi-lock-fill"></i> Κλειδωμένη
                </span>
            <?php endif; ?>
        </h1>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-0">
                <li class="breadcrumb-item"><a href="missions.php">Αποστολές</a></li>
                <li class="breadcrumb-item active"><?= h($mission['title']) ?></li>
            </ol>
        </nav>
    </div>
    <div>
        <?php // Same gate as war-room.php itself (v3.389.1): command staff are admin accounts only, so a
              // responsible volunteer or a ΤΕΠ role holder gets the button only as an approved participant.
        if (!empty($mission['show_in_ops']) && $mission['status'] === STATUS_OPEN
            && (canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, (int) getCurrentUserId()) || $isApprovedParticipant)): ?>
            <a href="war-room.php?id=<?= $mission['id'] ?>" class="btn btn-danger">
                <i class="bi bi-broadcast-pin me-1"></i>Action Room
            </a>
        <?php endif; ?>
        <?php // A finished mission's Action Room is its read-only archive (mission-archive.php),
              // command staff only — the same gate as the page itself.
        if (!empty($mission['show_in_ops']) && in_array($mission['status'], [STATUS_CLOSED, STATUS_COMPLETED], true)
            && canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, (int) getCurrentUserId())): ?>
            <a href="mission-archive.php?id=<?= $mission['id'] ?>" class="btn btn-outline-danger">
                <i class="bi bi-archive me-1"></i><?= h(t('archive.btn_open')) ?>
            </a>
        <?php endif; ?>
        <?php // Ποιότητα GPS: also for a CLOSED mission — that is when a drill is
              // analysed, and a closed mission's Action Room redirects here, so
              // without this the page was reachable only by typing its URL. Same
              // gate as the page itself, so nobody sees a button that refuses them.
        if (!empty($mission['show_in_ops'])
            && canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, (int) getCurrentUserId())): ?>
            <a href="mission-gps-quality.php?id=<?= $mission['id'] ?>" target="_blank" rel="noopener" class="btn btn-outline-dark">
                <i class="bi bi-crosshair me-1"></i>Ποιότητα GPS
            </a>
        <?php endif; ?>
        <?php if ($isMissingPersonMission): ?>
            <a href="missing-person-guide.php?mission_id=<?= $mission['id'] ?>" target="_blank" class="btn btn-outline-info">
                <i class="bi bi-question-circle me-1"></i>Οδηγός SAR
            </a>
        <?php endif; ?>
        <?php if ($canManageMissions || $isResponsible):
            $missionClosedOrDone = in_array($mission['status'], [STATUS_CLOSED, STATUS_COMPLETED], true);
        ?>
            <?php if ($missionClosedOrDone): ?>
                <button type="button" class="btn btn-outline-secondary" onclick="window.open('mission-report-print.php?mission_id=<?= $mission['id'] ?>', '_blank')">
                    <i class="bi bi-printer me-1"></i>Αναφορά PDF
                </button>
                <a href="mission-stats.php?id=<?= $mission['id'] ?>" class="btn btn-outline-primary">
                    <i class="bi bi-graph-up-arrow me-1"></i>Στατιστικά
                </a>
                <a href="mission-certificates.php?mission_id=<?= $mission['id'] ?>" class="btn btn-outline-success">
                    <i class="bi bi-patch-check me-1"></i>Βεβαιώσεις
                </a>
            <?php else: ?>
                <span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip" title="Διαθέσιμο μετά το κλείσιμο της αποστολής">
                    <button type="button" class="btn btn-outline-secondary" disabled><i class="bi bi-printer me-1"></i>Αναφορά PDF</button>
                </span>
                <span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip" title="Διαθέσιμο μετά το κλείσιμο της αποστολής">
                    <button type="button" class="btn btn-outline-primary" disabled><i class="bi bi-graph-up-arrow me-1"></i>Στατιστικά</button>
                </span>
                <span class="d-inline-block" tabindex="0" data-bs-toggle="tooltip" title="Διαθέσιμο μετά το κλείσιμο της αποστολής">
                    <button type="button" class="btn btn-outline-success" disabled><i class="bi bi-patch-check me-1"></i>Βεβαιώσεις</button>
                </span>
            <?php endif; ?>
        <?php endif; ?>
        <?php
        $hasAttendanceQr = $canShowQr && !empty($mission['qr_token']);
        $hasJoinQr       = $canShowJoinQr && !empty($mission['join_qr_token']);
        $qrButtonTarget  = ($hasAttendanceQr && $hasJoinQr) ? '#qrChoiceModal' : ($hasJoinQr ? '#qrJoinModal' : '#qrModal');
        ?>
        <?php if ($hasAttendanceQr || $hasJoinQr): ?>
            <button type="button" class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="<?= $qrButtonTarget ?>">
                <i class="bi bi-qr-code me-1"></i>QR
            </button>
        <?php endif; ?>
        <?php if ($canManageMissions): ?>
            <a href="mission-form.php?id=<?= $mission['id'] ?>" class="btn btn-outline-primary">
                <i class="bi bi-pencil me-1"></i>Επεξεργασία
            </a>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($mission['banner_image'])):
    $bannerPath = __DIR__ . '/uploads/mission-banners/' . $mission['banner_image'];
    if (file_exists($bannerPath)):
        $bannerUrl = BASE_URL . '/uploads/mission-banners/' . rawurlencode($mission['banner_image']) . '?t=' . filemtime($bannerPath);
    ?>
<div class="mb-4 text-center">
    <button type="button" class="btn d-block w-100 p-0 border-0 bg-body-secondary rounded shadow-sm position-relative" style="cursor:zoom-in;overflow:hidden;"
            data-bs-toggle="modal" data-bs-target="#bannerImageModal" title="Προβολή αφίσας σε πλήρη ανάλυση">
        <img src="<?= $bannerUrl ?>" alt="<?= h($mission['title']) ?>"
             class="img-fluid d-block mx-auto" style="max-height:280px;width:100%;object-fit:contain;">
        <span class="position-absolute bottom-0 end-0 m-2 px-2 py-1 rounded-circle bg-dark bg-opacity-50 text-white">
            <i class="bi bi-arrows-angle-expand"></i>
        </span>
    </button>
</div>
<div class="modal fade" id="bannerImageModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content bg-dark">
            <div class="modal-header border-0">
                <h6 class="modal-title text-white"><?= h($mission['title']) ?></h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center p-0 pb-3" style="overflow:hidden;">
                <div id="bannerZoomWrap" style="touch-action:none;max-height:85vh;overflow:hidden;display:flex;align-items:center;justify-content:center;">
                    <img id="bannerZoomImg" src="<?= $bannerUrl ?>" alt="<?= h($mission['title']) ?>" class="img-fluid" style="max-height:85vh;object-fit:contain;touch-action:none;">
                </div>
            </div>
        </div>
    </div>
</div>
<script>
(function () {
    // Pinch-to-zoom / pan / double-tap-to-zoom for the banner modal image.
    // Relies on our own pointer handling rather than the browser's page-zoom
    // gesture, which is unreliable inside the app's webview and the modal.
    var modalEl = document.getElementById('bannerImageModal');
    var wrap = document.getElementById('bannerZoomWrap');
    var img = document.getElementById('bannerZoomImg');
    if (!modalEl || !wrap || !img) return;

    var scale = 1, panX = 0, panY = 0;
    var pointers = new Map();
    var pinchStartDist = 0, pinchStartScale = 1;
    var dragStart = null;
    var lastTapTime = 0;

    function apply() {
        img.style.transform = 'translate(' + panX + 'px,' + panY + 'px) scale(' + scale + ')';
    }
    function reset() {
        scale = 1; panX = 0; panY = 0;
        pointers.clear();
        pinchStartDist = 0;
        dragStart = null;
        apply();
    }
    function dist(a, b) {
        return Math.hypot(a.x - b.x, a.y - b.y);
    }
    function midpoint(a, b) {
        return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
    }
    function zoomAt(point, newScale) {
        newScale = Math.min(4, Math.max(1, newScale));
        var rect = wrap.getBoundingClientRect();
        var cx = point.x - rect.left - rect.width / 2;
        var cy = point.y - rect.top - rect.height / 2;
        panX = cx - (cx - panX) * (newScale / scale);
        panY = cy - (cy - panY) * (newScale / scale);
        scale = newScale;
        if (scale === 1) { panX = 0; panY = 0; }
        apply();
    }

    wrap.addEventListener('pointerdown', function (e) {
        wrap.setPointerCapture(e.pointerId);
        pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
        if (pointers.size === 2) {
            var pts = Array.from(pointers.values());
            pinchStartDist = dist(pts[0], pts[1]);
            pinchStartScale = scale;
        } else if (pointers.size === 1) {
            dragStart = { x: e.clientX, y: e.clientY, panX: panX, panY: panY };
        }
    });

    wrap.addEventListener('pointermove', function (e) {
        if (!pointers.has(e.pointerId)) return;
        pointers.set(e.pointerId, { x: e.clientX, y: e.clientY });
        if (pointers.size === 2) {
            var pts = Array.from(pointers.values());
            var d = dist(pts[0], pts[1]);
            if (pinchStartDist > 0) {
                zoomAt(midpoint(pts[0], pts[1]), pinchStartScale * (d / pinchStartDist));
            }
        } else if (pointers.size === 1 && dragStart && scale > 1) {
            panX = dragStart.panX + (e.clientX - dragStart.x);
            panY = dragStart.panY + (e.clientY - dragStart.y);
            apply();
        }
    });

    function endPointer(e) {
        if (pointers.size === 0) return;
        var wasSinglePointer = pointers.size === 1;
        var point = { x: e.clientX, y: e.clientY };
        pointers.delete(e.pointerId);
        if (pointers.size < 2) pinchStartDist = 0;
        if (pointers.size === 0) {
            dragStart = null;
            if (wasSinglePointer) {
                var now = Date.now();
                if (now - lastTapTime < 300) {
                    zoomAt(point, scale > 1 ? 1 : 2.5);
                }
                lastTapTime = now;
            }
        }
    }
    wrap.addEventListener('pointerup', endPointer);
    wrap.addEventListener('pointercancel', endPointer);
    wrap.addEventListener('pointerleave', endPointer);

    modalEl.addEventListener('hidden.bs.modal', reset);
})();
</script>
<?php endif; endif; ?>

<?php if (!empty($mission['is_training'])): ?>
<div class="alert alert-warning d-flex align-items-center mb-4">
    <i class="bi bi-mortarboard-fill fs-4 me-3"></i>
    <div><strong>Εκπαιδευτική άσκηση - δεν επηρεάζει τα στατιστικά.</strong>
    Οι ώρες σας καταγράφονται ως εκπαιδευτικές και δεν δίνουν πόντους ή επιτεύγματα.</div>
</div>
<?php endif; ?>

<?php if ($isOverdue && !$canManageMissions): ?>
<div class="alert alert-warning d-flex align-items-center gap-2 mb-4">
    <i class="bi bi-clock-history fs-4 text-warning"></i>
    <div>
        Η αποστολή είναι ακόμα ανοιχτή αλλά <strong>ο χρόνος διεξαγωγής έχει παρέλθει</strong>.
        Δεν μπορείτε να υποβάλετε αίτηση συμμετοχής.
    </div>
</div>
<?php endif; ?>

<?php if ($isOverdue && $canManageMissions):
    $elapsed = time() - strtotime($mission['end_datetime']);
    $days = floor($elapsed / 86400);
    $hours = floor(($elapsed % 86400) / 3600);
    $elapsedText = '';
    if ($days > 0) $elapsedText .= $days . ' μέρ' . ($days == 1 ? 'α' : 'ες');
    if ($hours > 0) $elapsedText .= ($days > 0 ? ' και ' : '') . $hours . ' ώρ' . ($hours == 1 ? 'α' : 'ες');
    if (!$elapsedText) $elapsedText = 'Μόλις τώρα';
?>
<div class="alert alert-danger d-flex align-items-center gap-2 mb-4 shadow-sm border-danger" style="border-left: 5px solid #dc3545 !important;">
    <i class="bi bi-exclamation-triangle-fill fs-4 text-danger"></i>
    <div>
        <strong>Η αποστολή έχει λήξει!</strong>
        Η ημερομηνία λήξης (<?= formatDateTime($mission['end_datetime']) ?>) έχει παρέλθει — <strong class="text-danger">πριν <?= h($elapsedText) ?></strong>.
        <?php if ($mission['status'] === STATUS_OPEN): ?>
            Παρακαλώ <strong>κλείστε</strong> την αποστολή και στη συνέχεια <strong>ολοκληρώστε</strong> την.
        <?php else: ?>
            Παρακαλώ <strong>ολοκληρώστε</strong> την αποστολή.
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($mission['status'] === STATUS_COMPLETED && $canManageMissions): ?>
<div class="alert alert-info d-flex align-items-center gap-2 mb-4">
    <i class="bi bi-lock-fill fs-5"></i>
    <div>
        <strong>Η αποστολή είναι ολοκληρωμένη.</strong>
        Δεν μπορείτε να προσθέσετε εθελοντές ή να αλλάξετε παρουσίες. Αλλάξτε την κατάσταση σε «Κλειστή» για αλλαγές.
    </div>
</div>
<?php endif; ?>

<div class="row">
    <div class="col-lg-8">
        <!-- Mission Details -->
        <?php
        $startDt = new DateTime($mission['start_datetime']);
        $endDt   = new DateTime($mission['end_datetime']);
        $diff    = $startDt->diff($endDt);
        $totalHours = round(($diff->days * 24) + $diff->h + ($diff->i / 60), 1);
        ?>
        <div class="card mb-4" style="border:2px solid #0d6efd;border-radius:10px;overflow:hidden">
            <div class="card-header d-flex justify-content-between align-items-center py-2" style="background:linear-gradient(135deg,#dbeafe 0%,#eff6ff 100%);border-bottom:2px solid #0d6efd">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-info-circle-fill me-2 text-primary"></i>Λεπτομέρειες</h6>
                <?= statusBadge($mission['status']) ?>
            </div>
            <div class="card-body py-3 px-3">

                <?php if ($mission['status'] === STATUS_CANCELED && $mission['cancellation_reason']): ?>
                    <div class="alert alert-danger py-2 mb-3">
                        <i class="bi bi-x-circle-fill me-1"></i>
                        <strong>Λόγος Ακύρωσης:</strong> <?= h($mission['cancellation_reason']) ?>
                    </div>
                <?php endif; ?>

                <?php if ($mission['description']): ?>
                    <div class="mb-3 p-2 rounded-2 text-dark" style="background:#f0f6ff;border:1px solid #bfdbfe;font-size:.93rem">
                        <?= nl2br(h($mission['description'])) ?>
                    </div>
                <?php endif; ?>

                <!-- Info grid -->
                <div class="row g-2 mb-3">
                    <!-- Location -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#f8faff;border:1px solid #dbeafe">
                            <div class="text-primary mt-1" style="font-size:1.1rem"><i class="bi bi-geo-alt-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Τοποθεσία</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= h($mission['location']) ?></div>
                                <?php if ($mission['location_details']): ?>
                                    <div class="text-muted" style="font-size:.8rem"><?= h($mission['location_details']) ?></div>
                                <?php endif; ?>
                                <?php if (!empty($mission['latitude']) && !empty($mission['longitude'])): ?>
                                    <a href="https://www.google.com/maps?q=<?= urlencode($mission['latitude'] . ',' . $mission['longitude']) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm mt-1 py-0 px-2" style="font-size:.75rem">
                                        <i class="bi bi-map me-1"></i>Χάρτης
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <!-- Department -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#f8faff;border:1px solid #dbeafe">
                            <div class="text-primary mt-1" style="font-size:1.1rem"><i class="bi bi-building-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Σώμα</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= h($mission['department_name'] ?? '-') ?></div>
                            </div>
                        </div>
                    </div>
                    <?php if (!empty($mission['branch_name'])): ?>
                    <!-- Branch -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#f8faff;border:1px solid #dbeafe">
                            <div class="text-primary mt-1" style="font-size:1.1rem"><i class="bi bi-geo-alt-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Παράρτημα</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= h($mission['branch_name']) ?></div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <!-- Type -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#f8faff;border:1px solid #dbeafe">
                            <div class="text-primary mt-1" style="font-size:1.1rem"><i class="bi bi-tag-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Τύπος</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= h($mission['type_name'] ?? $mission['type'] ?? 'Άγνωστος') ?></div>
                            </div>
                        </div>
                    </div>
                    <!-- Creator -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#f8faff;border:1px solid #dbeafe">
                            <div class="text-primary mt-1" style="font-size:1.1rem"><i class="bi bi-person-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Δημιουργός</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= h($mission['creator_name'] ?? '-') ?></div>
                            </div>
                        </div>
                    </div>
                    <!-- Start datetime -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-success mt-1" style="font-size:1.1rem"><i class="bi bi-calendar-event-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Έναρξη</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= formatDateGreek($mission['start_datetime']) ?></div>
                                <div class="text-success fw-bold" style="font-size:.9rem"><?= formatDateTime($mission['start_datetime'], 'H:i') ?></div>
                            </div>
                        </div>
                    </div>
                    <!-- End datetime -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#fff7ed;border:1px solid #fed7aa">
                            <div class="text-warning mt-1" style="font-size:1.1rem"><i class="bi bi-calendar-check-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Λήξη</div>
                                <div class="fw-semibold text-dark" style="font-size:.9rem"><?= formatDateGreek($mission['end_datetime']) ?></div>
                                <div class="fw-bold" style="font-size:.9rem;color:#d97706"><?= formatDateTime($mission['end_datetime'], 'H:i') ?></div>
                            </div>
                        </div>
                    </div>
                    <?php if ($mission['responsible_user_id']): ?>
                    <!-- Responsible -->
                    <div class="col-sm-6">
                        <div class="d-flex align-items-start gap-2 p-2 rounded-2 h-100" style="background:#fefce8;border:1px solid #fde68a">
                            <div class="mt-1" style="font-size:1.1rem;color:#d97706"><i class="bi bi-star-fill"></i></div>
                            <div>
                                <div class="text-muted small fw-semibold text-uppercase" style="letter-spacing:.05em;font-size:.72rem">Υπεύθυνος</div>
                                <span class="badge bg-warning text-dark mt-1"><?= h($mission['responsible_name']) ?></span>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>

                <!-- Hours banner -->
                <div class="d-flex align-items-center justify-content-center gap-2 rounded-2 py-2 px-3" style="background:linear-gradient(90deg,#0d6efd18 0%,#0d6efd0a 100%);border:1.5px solid #bfdbfe">
                    <i class="bi bi-clock-fill text-primary" style="font-size:1.1rem"></i>
                    <span class="fw-bold text-primary" style="font-size:1rem">Διάρκεια Αποστολής:</span>
                    <span class="badge bg-primary px-3 py-2" style="font-size:.95rem"><?= $totalHours ?> ώρες</span>
                </div>

                <?php if ($mission['requirements']): ?>
                    <div class="mt-3">
                        <div class="text-muted small fw-semibold mb-1 text-uppercase" style="letter-spacing:.05em"><i class="bi bi-list-check me-1"></i>Απαιτήσεις</div>
                        <div class="p-2 rounded-2 text-dark" style="background:#f8faff;border:1px solid #dbeafe;font-size:.93rem">
                            <?= nl2br(h($mission['requirements'])) ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($mission['notes']): ?>
                    <div class="mt-3">
                        <div class="text-muted small fw-semibold mb-1 text-uppercase" style="letter-spacing:.05em"><i class="bi bi-sticky-fill me-1"></i>Σημειώσεις</div>
                        <div class="p-2 rounded-2 text-dark" style="background:#fffdf0;border-left:3px solid #fbbf24;font-size:.93rem">
                            <?= nl2br(h($mission['notes'])) ?>
                        </div>
                    </div>
                <?php endif; ?>

            </div>
        </div>
        
        <?php if ($debrief): ?>
        <!-- Mission Debrief (#debrief: the completion email links here) -->
        <div class="card mb-4" id="debrief" style="border:2px solid #198754;border-radius:10px;overflow:hidden;scroll-margin-top:80px">
            <div class="card-header d-flex justify-content-between align-items-center py-2" style="background:linear-gradient(135deg,#d1f0e0 0%,#eafaf1 100%);border-bottom:2px solid #198754">
                <h6 class="mb-0 fw-bold text-dark"><i class="bi bi-clipboard-check-fill me-2 text-success"></i>Αναφορά Μετά την Αποστολή (Debrief)</h6>
                <span class="badge text-dark fw-normal" style="background:#b7e4c7;font-size:0.78rem"><i class="bi bi-person-fill me-1"></i><?= h($debrief['submitter_name']) ?></span>
            </div>
            <div class="card-body py-3 px-3">
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <div class="p-2 rounded-2 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1">Επίτευξη Στόχων</div>
                            <?php if ($debrief['objectives_met'] === 'YES'): ?>
                                <span class="badge bg-success px-2 py-1"><i class="bi bi-check-circle-fill me-1"></i>Πλήρως</span>
                            <?php elseif ($debrief['objectives_met'] === 'PARTIAL'): ?>
                                <span class="badge bg-warning text-dark px-2 py-1"><i class="bi bi-exclamation-circle-fill me-1"></i>Μερικώς</span>
                            <?php else: ?>
                                <span class="badge bg-danger px-2 py-1"><i class="bi bi-x-circle-fill me-1"></i>Όχι</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="p-2 rounded-2 text-center" style="background:#f0fdf4;border:1px solid #bbf7d0">
                            <div class="text-muted small mb-1">Αξιολόγηση</div>
                            <span class="text-warning fw-bold" style="font-size:1rem;letter-spacing:1px"><?= str_repeat('★', $debrief['rating']) ?><span style="opacity:.3"><?= str_repeat('★', 5 - $debrief['rating']) ?></span></span>
                            <span class="text-muted small ms-1"><?= $debrief['rating'] ?>/5</span>
                        </div>
                    </div>
                </div>

                <div class="mb-2">
                    <div class="text-muted small fw-semibold mb-1 text-uppercase" style="letter-spacing:.05em"><i class="bi bi-text-paragraph me-1"></i>Σύνοψη</div>
                    <div class="p-2 rounded-2 text-dark" style="background:#f8fffe;border:1px solid #d1f0e0;font-size:.93rem">
                        <?= nl2br(h($debrief['summary'])) ?>
                    </div>
                </div>

                <?php if ($debrief['incidents']): ?>
                <div class="mb-2">
                    <div class="text-danger small fw-semibold mb-1 text-uppercase" style="letter-spacing:.05em"><i class="bi bi-exclamation-triangle-fill me-1"></i>Συμβάντα / Ατυχήματα</div>
                    <div class="p-2 rounded-2 text-dark" style="background:#fff5f5;border-left:3px solid #dc3545;font-size:.93rem">
                        <?= nl2br(h($debrief['incidents'])) ?>
                    </div>
                </div>
                <?php endif; ?>

                <?php if ($debrief['equipment_issues']): ?>
                <div class="mb-2">
                    <div class="small fw-semibold mb-1 text-uppercase" style="letter-spacing:.05em;color:#856404"><i class="bi bi-tools me-1"></i>Προβλήματα Εξοπλισμού</div>
                    <div class="p-2 rounded-2 text-dark" style="background:#fffdf0;border-left:3px solid #ffc107;font-size:.93rem">
                        <?= nl2br(h($debrief['equipment_issues'])) ?>
                    </div>
                </div>
                <?php endif; ?>

                <div class="text-muted mt-2" style="font-size:.78rem;text-align:right">
                    <i class="bi bi-clock me-1"></i>Υποβλήθηκε: <?= formatDateTime($debrief['created_at']) ?>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- Shifts -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5 class="mb-0"><i class="bi bi-calendar3 me-1"></i>Βάρδιες</h5>
                <?php if ($canManageMissions && $mission['status'] !== STATUS_COMPLETED): ?>
                    <a href="shift-form.php?mission_id=<?= $mission['id'] ?>" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-lg"></i> Νέα Βάρδια
                    </a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <?php if (empty($shifts)): ?>
                    <p class="text-muted text-center py-4">Δεν υπάρχουν βάρδιες.</p>
                <?php else: ?>
                    <!-- Desktop/Tablet table view (hidden on portrait phones) -->
                    <div class="table-responsive d-none d-sm-block">
                        <table class="table table-hover mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>Ώρες</th>
                                    <th>Θέσεις</th>
                                    <th>Κατάσταση</th>
                                    <th class="text-end">Ενέργειες</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($shifts as $shift): ?>
                                    <tr>
                                        <td>
                                            <strong><?= formatDateTime($shift['start_time'], 'd/m/Y') ?></strong><br>
                                            <small><?= formatDateTime($shift['start_time'], 'H:i') ?> - <?= formatDateTime($shift['end_time'], 'H:i') ?></small>
                                        </td>
                                        <td>
                                            <span class="badge bg-success"><?= $shift['approved_count'] ?></span>
                                            <span class="text-muted">/</span>
                                            <span class="badge bg-secondary"><?= $shift['max_volunteers'] ?></span>
                                            <?php if ($shift['pending_count'] > 0): ?>
                                                <span class="badge bg-warning ms-1"><?= $shift['pending_count'] ?> εκκρεμείς</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <?php
                                            $isFull = $shift['approved_count'] >= $shift['max_volunteers'];
                                            $isPast = strtotime($shift['end_time']) < time();
                                            
                                            if ($isPast) {
                                                echo '<span class="badge bg-secondary">Ολοκληρώθηκε</span>';
                                            } elseif ($isFull) {
                                                echo '<span class="badge bg-danger">Πλήρης</span>';
                                            } else {
                                                echo '<span class="badge bg-success">Διαθέσιμη</span>';
                                            }
                                            ?>
                                        </td>
                                        <td class="text-end">
                                            <?php if (!$canManageMissions): ?>
                                                <div class="d-flex gap-1 justify-content-end flex-wrap align-items-center">
                                                    <a href="shift-view.php?id=<?= $shift['id'] ?>" class="btn btn-sm btn-outline-primary" title="Προβολή βάρδιας">
                                                        <i class="bi bi-eye"></i>
                                                    </a>
                                                    <?php if (isset($userParticipations[$shift['id']])): ?>
                                                        <?= statusBadge($userParticipations[$shift['id']]['status'], 'participation') ?>
                                                        <?php if ($userParticipations[$shift['id']]['status'] === PARTICIPATION_APPROVED && !$isPast): ?>
                                                            <a href="shift-swap.php?participation_id=<?= $userParticipations[$shift['id']]['id'] ?>"
                                                               class="btn btn-sm btn-outline-secondary" title="Αίτημα Αντικατάστασης">
                                                                <i class="bi bi-arrow-left-right"></i>
                                                            </a>
                                                        <?php endif; ?>
                                                    <?php elseif (!empty($mission['is_locked'])): ?>
                                                        <span class="badge bg-secondary" title="Μόνο ο διαχειριστής μπορεί να προσθέσει εθελοντές σε αυτή την αποστολή" data-bs-toggle="tooltip">
                                                            <i class="bi bi-lock-fill me-1"></i>Κλειδωμένη
                                                        </span>
                                                    <?php elseif (!$isPast && $mission['status'] === STATUS_OPEN && !$isOverdue): ?>
                                                        <button type="button" class="btn btn-sm <?= $isFull ? 'btn-outline-warning' : 'btn-primary' ?> apply-btn"
                                                                data-shift-id="<?= $shift['id'] ?>"
                                                                data-shift-full="<?= $isFull ? '1' : '0' ?>"
                                                                <?= $isFull ? 'title="Η βάρδια είναι πλήρης - η αίτηση μπαίνει σε αναμονή" data-bs-toggle="tooltip"' : '' ?>
                                                                data-shift-date="<?= formatDateTime($shift['start_time'], 'd/m/Y H:i') ?>">
                                                            <i class="bi <?= $isFull ? 'bi-hourglass-split' : 'bi-hand-index' ?>"></i> <?= $isFull ? 'Αναμονή' : 'Αίτηση' ?>
                                                        </button>
                                                    <?php elseif ($isOverdue && $mission['status'] === STATUS_OPEN): ?>
                                                        <span class="badge bg-secondary" title="Ο χρόνος διεξαγωγής έχει παρέλθει" data-bs-toggle="tooltip">
                                                            <i class="bi bi-clock-history me-1"></i>Έληξε
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                            <?php else: ?>
                                                <a href="shift-view.php?id=<?= $shift['id'] ?>" class="btn btn-sm btn-outline-primary">
                                                    <i class="bi bi-eye"></i>
                                                </a>
                                                <a href="shift-form.php?id=<?= $shift['id'] ?>" class="btn btn-sm btn-outline-secondary">
                                                    <i class="bi bi-pencil"></i>
                                                </a>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    
                    <!-- Mobile card view (visible only on portrait phones <576px) -->
                    <div class="d-sm-none mobile-cards-container p-2">
                        <?php foreach ($shifts as $shift): ?>
                            <?php
                            $isFull = $shift['approved_count'] >= $shift['max_volunteers'];
                            $isPast = strtotime($shift['end_time']) < time();
                            ?>
                            <div class="card mobile-card <?= $isPast ? 'border-secondary' : '' ?>">
                                <div class="card-body <?= $isPast ? 'text-muted' : '' ?>">
                                    <div class="mobile-card-header">
                                        <div>
                                            <strong><?= formatDateTime($shift['start_time'], 'd/m/Y') ?></strong>
                                            <br><small><?= formatDateTime($shift['start_time'], 'H:i') ?> - <?= formatDateTime($shift['end_time'], 'H:i') ?></small>
                                        </div>
                                        <div>
                                            <?php if ($isPast): ?>
                                                <span class="badge bg-secondary">Ολοκληρώθηκε</span>
                                            <?php elseif ($isFull): ?>
                                                <span class="badge bg-danger">Πλήρης</span>
                                            <?php else: ?>
                                                <span class="badge bg-success">Διαθέσιμη</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                    
                                    <div class="mobile-card-row">
                                        <div class="mobile-card-label">Θέσεις</div>
                                        <span class="badge bg-success"><?= $shift['approved_count'] ?></span>
                                        <span class="text-muted">/</span>
                                        <span class="badge bg-secondary"><?= $shift['max_volunteers'] ?></span>
                                        <?php if ($shift['pending_count'] > 0): ?>
                                            <span class="badge bg-warning ms-1"><?= $shift['pending_count'] ?> εκκρεμείς</span>
                                        <?php endif; ?>
                                    </div>
                                    
                                    <div class="mobile-card-actions">
                                        <?php if (!$canManageMissions): ?>
                                            <a href="shift-view.php?id=<?= $shift['id'] ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-eye me-1"></i>Προβολή
                                            </a>
                                            <?php if (isset($userParticipations[$shift['id']])): ?>
                                                <?= statusBadge($userParticipations[$shift['id']]['status'], 'participation') ?>
                                                <?php if ($userParticipations[$shift['id']]['status'] === PARTICIPATION_APPROVED && !$isPast): ?>
                                                    <a href="shift-swap.php?participation_id=<?= $userParticipations[$shift['id']]['id'] ?>"
                                                       class="btn btn-sm btn-outline-secondary">
                                                        <i class="bi bi-arrow-left-right me-1"></i>Αντικατάσταση
                                                    </a>
                                                <?php endif; ?>
                                            <?php elseif (!empty($mission['is_locked'])): ?>
                                                <span class="badge bg-secondary" title="Μόνο ο διαχειριστής μπορεί να προσθέσει εθελοντές σε αυτή την αποστολή">
                                                    <i class="bi bi-lock-fill me-1"></i>Κλειδωμένη
                                                </span>
                                            <?php elseif (!$isPast && $mission['status'] === STATUS_OPEN && !$isOverdue): ?>
                                                <button type="button" class="btn btn-sm <?= $isFull ? 'btn-outline-warning' : 'btn-primary' ?> apply-btn"
                                                        data-shift-id="<?= $shift['id'] ?>"
                                                        data-shift-full="<?= $isFull ? '1' : '0' ?>"
                                                        data-shift-date="<?= formatDateTime($shift['start_time'], 'd/m/Y H:i') ?>">
                                                    <i class="bi <?= $isFull ? 'bi-hourglass-split' : 'bi-hand-index' ?> me-1"></i><?= $isFull ? 'Αναμονή' : 'Αίτηση' ?>
                                                </button>
                                            <?php elseif ($isOverdue && $mission['status'] === STATUS_OPEN): ?>
                                                <span class="badge bg-secondary" title="Ο χρόνος διεξαγωγής έχει παρέλθει">
                                                    <i class="bi bi-clock-history me-1"></i>Έληξε
                                                </span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <a href="shift-view.php?id=<?= $shift['id'] ?>" class="btn btn-sm btn-outline-primary">
                                                <i class="bi bi-eye me-1"></i>Προβολή
                                            </a>
                                            <a href="shift-form.php?id=<?= $shift['id'] ?>" class="btn btn-sm btn-outline-secondary">
                                                <i class="bi bi-pencil me-1"></i>Επεξεργασία
                                            </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <div class="col-lg-4">
        <!-- Actions -->
        <?php if ($canManageMissions || $isResponsible): ?>
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">Ενέργειες</h5>
                </div>
                <div class="card-body d-grid gap-2">
                    <?php if ($canManageMissions && $mission['status'] !== STATUS_COMPLETED): ?>
                    <button type="button" class="btn btn-success w-100" data-bs-toggle="modal" data-bs-target="#addVolunteerModal">
                        <i class="bi bi-person-plus me-1"></i>Προσθήκη Εθελοντή
                    </button>
                    <?php endif; ?>

                    <?php if ($canManageMissions && $mission['status'] === STATUS_DRAFT): ?>
                        <form method="post" id="publishForm">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="publish">

                            <?php include __DIR__ . '/includes/mission-notify-fields.php'; ?>

                            <button type="submit" class="btn btn-success w-100">
                                <i class="bi bi-send me-1"></i>Δημοσίευση
                            </button>
                        </form>
                    <?php endif; ?>
                    
                    <?php if ($mission['status'] === STATUS_OPEN): ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="close">
                            <button type="submit" class="btn btn-warning w-100">
                                <i class="bi bi-lock me-1"></i>Κλείσιμο Αιτήσεων
                            </button>
                        </form>
                        <?php if ($canManageMissions): ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="resend_email">

                            <?php $missionNotifyShowToggle = false; include __DIR__ . '/includes/mission-notify-fields.php'; ?>

                            <button type="submit" class="btn btn-outline-primary w-100">
                                <i class="bi bi-envelope-arrow-up me-1"></i>Επαναποστολή Email
                            </button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($mission['status'] === STATUS_CLOSED): ?>
                        <a href="attendance.php?mission_id=<?= $mission['id'] ?>" class="btn btn-info w-100">
                            <i class="bi bi-clipboard-check me-1"></i>Διαχείριση Παρουσιών
                        </a>
                        <?php if ($canManageMissions): ?>
                            <?php if ($debrief): ?>
                                <button type="button" class="btn btn-primary w-100" onclick="confirmDebriefEdit()">
                                    <i class="bi bi-check-circle me-1"></i>Ολοκλήρωση & Αναφορά
                                </button>
                                <script>
                                function confirmDebriefEdit() {
                                    if (confirm('Υπάρχει ήδη αναφορά (debrief) για αυτή την αποστολή.\n\nΘέλετε να την επεξεργαστείτε;\n\nΠατήστε "OK" για επεξεργασία, ή "Ακύρωση" για απλή ολοκλήρωση της αποστολής χωρίς αλλαγή στην αναφορά.')) {
                                        window.location.href = 'mission-debrief.php?id=<?= $mission['id'] ?>';
                                    } else {
                                        document.getElementById('completeOnlyForm').submit();
                                    }
                                }
                                </script>
                                <form id="completeOnlyForm" method="post" style="display:none;">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="complete_only">
                                </form>
                            <?php else: ?>
                                <form method="post">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="complete">
                                    <button type="submit" class="btn btn-primary w-100">
                                        <i class="bi bi-check-circle me-1"></i>Ολοκλήρωση & Αναφορά
                                    </button>
                                </form>
                            <?php endif; ?>
                        <?php elseif ($isResponsible): ?>
                            <a href="mission-debrief.php?id=<?= $mission['id'] ?>" class="btn btn-primary w-100">
                                <i class="bi bi-journal-text me-1"></i>Συμπλήρωση Αναφοράς
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($mission['status'] === STATUS_COMPLETED): ?>
                        <?php if ($canManageMissions): ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="reopen_to_closed">
                            <button type="submit" class="btn btn-warning w-100">
                                <i class="bi bi-unlock me-1"></i>Επαναφορά σε «Κλειστή»
                            </button>
                        </form>
                        <?php endif; ?>
                        <?php if ($isResponsible && !$canManageMissions): ?>
                            <a href="mission-debrief.php?id=<?= $mission['id'] ?>" class="btn btn-outline-primary w-100">
                                <i class="bi bi-journal-text me-1"></i>Επεξεργασία Αναφοράς
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if ($canManageMissions): ?>
                    <?php if (in_array($mission['status'], [STATUS_DRAFT, STATUS_OPEN])): ?>
                        <hr>
                        <button type="button" class="btn btn-outline-danger w-100 mb-2" data-bs-toggle="modal" data-bs-target="#cancelModal">
                            <i class="bi bi-x-circle me-1"></i>Ακύρωση Αποστολής
                        </button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-danger w-100" data-bs-toggle="modal" data-bs-target="#deleteMissionModal">
                        <i class="bi bi-trash me-1"></i>Διαγραφή Αποστολής
                    </button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
        
        <!-- Quick Stats -->
        <div class="card">
            <div class="card-header">
                <h5 class="mb-0">Στατιστικά</h5>
            </div>
            <div class="card-body">
                <div class="d-flex justify-content-between mb-2">
                    <span>Σύνολο Βαρδιών:</span>
                    <strong><?= count($shifts) ?></strong>
                </div>
                <div class="d-flex justify-content-between mb-2">
                    <span>Εγκεκριμένοι Εθελοντές:</span>
                    <strong><?= array_sum(array_column($shifts, 'approved_count')) ?></strong>
                </div>
                <div class="d-flex justify-content-between">
                    <span>Εκκρεμείς Αιτήσεις:</span>
                    <strong><?= array_sum(array_column($shifts, 'pending_count')) ?></strong>
                </div>
            </div>
        </div>

        <!-- Weather Widget -->
        <?php if ($weather !== null): ?>
        <div class="card mt-4">
            <?php if ($weather['status'] === 'ok'): ?>
            <div class="card-header py-2 <?= $weather['severity'] === 'danger' ? 'bg-danger bg-opacity-10' : ($weather['severity'] === 'warning' ? 'bg-warning bg-opacity-10' : 'bg-light') ?>">
                <h6 class="mb-0"><i class="bi bi-cloud-sun me-1 text-primary"></i>Καιρός Αποστολής</h6>
            </div>
            <div class="card-body py-2 px-3">
                <div class="d-flex align-items-center gap-2 mb-2">
                    <img src="https://openweathermap.org/img/wn/<?= h($weather['icon']) ?>@2x.png"
                         width="50" height="50" alt="<?= h($weather['description']) ?>"
                         style="margin:-6px 0 -6px -4px;">
                    <div>
                        <div class="fw-bold" style="font-size:1.3rem;"><?= $weather['temp'] ?>&deg;C</div>
                        <div class="text-muted small"><?= h($weather['description']) ?></div>
                    </div>
                </div>
                <div class="d-flex gap-3 small text-muted mb-2">
                    <span title="Αίσθηση"><i class="bi bi-thermometer-half"></i> <?= $weather['feels_like'] ?>&deg;C</span>
                    <span><i class="bi bi-wind"></i> <?= $weather['wind_speed'] ?> m/s</span>
                    <span><i class="bi bi-droplet-half"></i> <?= $weather['humidity'] ?>%</span>
                </div>
                <?php if (!empty($weather['warnings'])): ?>
                <div class="alert alert-<?= $weather['severity'] === 'danger' ? 'danger' : 'warning' ?> py-2 px-3 mb-2 small">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                    <?php foreach ($weather['warnings'] as $warn): ?>
                        <div><?= h($warn) ?></div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($weather['fallback_location'])): ?>
                <div class="alert alert-info py-1 px-2 mb-2 small">
                    <i class="bi bi-geo-alt me-1"></i>Δεν έχει οριστεί σημείο στο χάρτη. Εμφανίζεται πρόβλεψη για <strong>Ηράκλειο Κρήτης</strong>.
                </div>
                <?php endif; ?>
                <div class="text-muted" style="font-size:0.68rem;">
                    Πρόβλεψη για <?= date('d/m H:i', $weather['forecast_dt']) ?> &middot; Πηγή: OpenWeatherMap
                </div>
            </div>
            <?php elseif ($weather['status'] === 'too_far'): ?>
            <div class="card-header py-2 bg-light">
                <h6 class="mb-0"><i class="bi bi-cloud-sun me-1 text-muted"></i>Καιρός Αποστολής</h6>
            </div>
            <div class="card-body py-2 px-3">
                <p class="text-muted small mb-0">
                    <i class="bi bi-calendar3 me-1"></i>Πρόβλεψη διαθέσιμη από <strong><?= h($weather['available_from']) ?></strong>
                </p>
            </div>
            <?php elseif ($canManageMissions && $weather['status'] === 'api_error'): ?>
            <div class="card-header py-2 bg-light">
                <h6 class="mb-0"><i class="bi bi-cloud-slash me-1 text-muted"></i>Καιρός Αποστολής</h6>
            </div>
            <div class="card-body py-2 px-3">
                <p class="text-muted small mb-0"><i class="bi bi-exclamation-circle me-1"></i><?= h($weather['message'] ?? 'Σφάλμα λήψης καιρού') ?></p>
            </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($mission['latitude']) && !empty($mission['longitude'])): ?>
        <!-- Mission Location Map -->
        <div class="card mt-4">
            <div class="card-header py-2 bg-light d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="bi bi-map me-1 text-primary"></i>Χάρτης Τοποθεσίας</h6>
                <a href="https://www.google.com/maps?q=<?= urlencode($mission['latitude'] . ',' . $mission['longitude']) ?>"
                   target="_blank" rel="noopener noreferrer"
                   class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:.75rem">
                    <i class="bi bi-box-arrow-up-right me-1"></i>Google Maps
                </a>
            </div>
            <div class="card-body p-0">
                <div id="missionMap" style="height:220px;border-radius:0 0 .375rem .375rem;"></div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (!empty($seriesMissions)): ?>
        <!-- ── Series Panel ─────────────────────────────────────────────── -->
        <div class="card mt-4">
            <div class="card-header bg-info bg-opacity-10 d-flex justify-content-between align-items-center"
                 style="cursor:pointer;" data-bs-toggle="collapse" data-bs-target="#seriesCollapse">
                <h6 class="mb-0">
                    <i class="bi bi-arrow-repeat me-2 text-info"></i>Σειρά Αποστολών
                    <span class="badge bg-info text-dark ms-1"><?= count($seriesMissions) ?></span>
                </h6>
                <i class="bi bi-chevron-down text-muted"></i>
            </div>
            <div class="collapse show" id="seriesCollapse">
                <div class="card-body p-0">
                    <?php if ($recurrenceInfo): ?>
                    <div class="px-3 py-2 border-bottom bg-light small text-muted">
                        <?php
                        $typeLabels = ['weekly' => 'Εβδομαδιαία', 'random_days' => 'Επιλεγμένες ημερομηνίες', 'interval' => 'Σταθερό διάστημα'];
                        echo h($typeLabels[$recurrenceInfo['type']] ?? $recurrenceInfo['type']);
                        if ($recurrenceInfo['interval_days']) {
                            echo ' · κάθε ' . (int)$recurrenceInfo['interval_days'] . ' ημέρες';
                        }
                        echo ' · έως ' . formatDateGreek($recurrenceInfo['end_date']);
                        ?>
                    </div>
                    <?php endif; ?>
                    <ul class="list-group list-group-flush" style="max-height:320px;overflow-y:auto;">
                        <?php foreach ($seriesMissions as $sm):
                            $isCurrent = $sm['id'] == $id;
                        ?>
                        <li class="list-group-item px-3 py-2<?= $isCurrent ? ' bg-info bg-opacity-10 fw-semibold' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <?php if ($isCurrent): ?>
                                        <i class="bi bi-arrow-right-circle-fill text-info me-1"></i>
                                    <?php endif; ?>
                                    <a href="mission-view.php?id=<?= $sm['id'] ?>" class="text-decoration-none">
                                        <?= formatDate($sm['start_datetime']) ?>
                                    </a>
                                    <small class="text-muted ms-1"><?= formatDateTime($sm['start_datetime'], 'H:i') ?></small>
                                </div>
                                <?= statusBadge($sm['status']) ?>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php endif; ?>

    </div>
</div>

<!-- Cancel Modal -->
<div class="modal fade" id="cancelModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="cancel">
                <div class="modal-header">
                    <h5 class="modal-title">Ακύρωση Αποστολής</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        Η ακύρωση θα ειδοποιήσει όλους τους εγγεγραμμένους εθελοντές.
                    </div>
                    <div class="mb-3">
                        <label for="cancellation_reason" class="form-label">Λόγος Ακύρωσης</label>
                        <textarea class="form-control" id="cancellation_reason" name="cancellation_reason" rows="3" required></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Κλείσιμο</button>
                    <button type="submit" class="btn btn-danger">Ακύρωση Αποστολής</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Delete Mission Modal -->
<?php
$allMissionParticipants = [];
$shiftIds = array_column($shifts, 'id');
if (!empty($shiftIds)) {
    $placeholders = implode(',', array_fill(0, count($shiftIds), '?'));
    $allMissionParticipants = dbFetchAll(
        "SELECT DISTINCT u.name, pr.status 
         FROM participation_requests pr 
         JOIN users u ON pr.volunteer_id = u.id 
         WHERE pr.shift_id IN ($placeholders) AND pr.status IN (?,?)",
        array_merge($shiftIds, [PARTICIPATION_PENDING, PARTICIPATION_APPROVED])
    );
}
?>
<div class="modal fade" id="deleteMissionModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="bi bi-exclamation-triangle me-1"></i>Διαγραφή Αποστολής</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="alert alert-danger">
                        <i class="bi bi-exclamation-circle me-1"></i>
                        <strong>Προσοχή!</strong> Αυτή η ενέργεια δεν μπορεί να αναιρεθεί.
                    </div>
                    
                    <?php if (count($allMissionParticipants) > 0): ?>
                        <div class="alert alert-warning">
                            <i class="bi bi-people me-1"></i>
                            <strong>Οι παρακάτω <?= count($allMissionParticipants) ?> αιτήσεις θα ακυρωθούν:</strong>
                        </div>
                        <ul class="list-group mb-3" style="max-height: 200px; overflow-y: auto;">
                            <?php foreach ($allMissionParticipants as $p): ?>
                                <li class="list-group-item d-flex justify-content-between align-items-center py-2">
                                    <span>
                                        <i class="bi bi-person me-1"></i><?= h($p['name']) ?>
                                    </span>
                                    <?php if ($p['status'] === 'APPROVED'): ?>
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
                        <p>Η αποστολή δεν έχει ενεργές αιτήσεις συμμετοχής.</p>
                    <?php endif; ?>
                    
                    <hr>
                    <p class="mb-0"><strong>Είστε σίγουροι ότι θέλετε να διαγράψετε την αποστολή "<?= h($mission['title']) ?>";</strong></p>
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

<!-- Apply Modal (for volunteers) -->
<?php if (!$canManageMissions): ?>
<div class="modal fade" id="applyModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="apply">
                <input type="hidden" name="shift_id" id="applyShiftId">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-hand-index me-1"></i>Αίτηση Συμμετοχής</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Αίτηση για τη βάρδια: <strong id="applyShiftDate"></strong></p>
                    <div class="alert alert-warning d-none" id="applyShiftFullNote">
                        <i class="bi bi-hourglass-split me-1"></i>
                        Η βάρδια είναι πλήρης. Η αίτησή σας μπαίνει σε <strong>αναμονή</strong>: δεν καταλαμβάνει θέση και θα εγκριθεί μόνο αν ο διαχειριστής αποφασίσει να προσθέσει κι άλλα άτομα.
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Σημειώσεις (προαιρετικά)</label>
                        <textarea class="form-control" name="volunteer_notes" rows="3" 
                                  placeholder="Π.χ. διαθεσιμότητα, εμπειρία, ειδικές δεξιότητες..."></textarea>
                        <small class="text-muted">Οι σημειώσεις θα είναι ορατές στους διαχειριστές.</small>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-send me-1"></i>Υποβολή Αίτησης
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.apply-btn').forEach(function(btn) {
    btn.addEventListener('click', function() {
        document.getElementById('applyShiftId').value = this.getAttribute('data-shift-id');
        document.getElementById('applyShiftDate').textContent = this.getAttribute('data-shift-date');
        document.getElementById('applyShiftFullNote').classList.toggle('d-none', this.getAttribute('data-shift-full') !== '1');
        var modal = new bootstrap.Modal(document.getElementById('applyModal'));
        modal.show();
    });
});
</script>
<?php endif; ?>

<!-- Add Volunteer Modal (for admins) -->
<?php if ($canManageMissions): ?>
<div class="modal fade" id="addVolunteerModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="manual_add_volunteer">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-person-plus me-1"></i>Προσθήκη Εθελοντή</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Επιλογή Χρήστη</label>
                        <select class="form-select" name="volunteer_id" required>
                            <option value="">-- Επιλέξτε χρήστη --</option>
                            <?php foreach ($availableVolunteers as $vol): ?>
                                <option value="<?= $vol['id'] ?>">
                                    <?php // <option> can't hold markup, so the K9/captain flags are plain
                                          // text here rather than k9BadgeHtml()/captainBadgeHtml() — this
                                          // is the list an admin picks from when staffing a search, exactly
                                          // where it needs to show. ?>
                                    <?= h($vol['name']) ?> (<?= h($vol['email']) ?>) — <?= h(ROLE_LABELS[$vol['role']] ?? $vol['role']) ?><?= !empty($vol['is_external']) ? ' — GUEST: ' . h($vol['guest_org_name'] ?: '—') : '' ?><?= !empty($vol['is_dog_handler']) ? ' — 🐕 ' . h($vol['dog_name'] ?: 'Σκύλος') : '' ?><?= !empty($vol['is_team_captain']) ? ' — ⭐ Ομαδάρχης' : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <hr>
                    
                    <div class="mb-3">
                        <label class="form-label"><strong>Επιλογή Βαρδιών</strong> (μπορείτε να επιλέξετε πολλές)</label>
                        <?php if (empty($shifts)): ?>
                            <p class="text-muted">Δεν υπάρχουν διαθέσιμες βάρδιες.</p>
                        <?php else: ?>
                            <div class="list-group" style="max-height: 300px; overflow-y: auto;">
                                <?php foreach ($shifts as $shift): ?>
                                    <label class="list-group-item d-flex align-items-start">
                                        <input class="form-check-input me-2 mt-1" type="checkbox" 
                                               name="shift_ids[]" value="<?= $shift['id'] ?>">
                                        <div class="flex-grow-1">
                                            <div><strong><?= formatDateTime($shift['start_time'], 'd/m/Y') ?></strong></div>
                                            <small class="text-muted">
                                                <?= formatDateTime($shift['start_time'], 'H:i') ?> - 
                                                <?= formatDateTime($shift['end_time'], 'H:i') ?>
                                                | <?= $shift['approved_count'] ?>/<?= $shift['max_volunteers'] ?> εθελοντές
                                            </small>
                                        </div>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">Σημειώσεις Διαχειριστή (προαιρετικά)</label>
                        <textarea class="form-control" name="admin_notes" rows="2" 
                                  placeholder="Λόγος χειροκίνητης ανάθεσης..."></textarea>
                    </div>
                    
                    <div class="alert alert-info">
                        <i class="bi bi-info-circle me-1"></i>
                        Ο εθελοντής θα προστεθεί αυτόματα ως <strong>εγκεκριμένος</strong> σε όλες τις επιλεγμένες βάρδιες και θα λάβει ειδοποιήσεις.
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="bi bi-x me-1"></i>Ακύρωση
                    </button>
                    <button type="submit" class="btn btn-success">
                        <i class="bi bi-person-plus me-1"></i>Προσθήκη σε Επιλεγμένες Βάρδιες
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Mission Chat Section -->
<?php if ($canAccessChat): ?>
<div class="card shadow-sm mb-4" id="chat">
    <div class="card-header bg-primary text-white">
        <h5 class="mb-0">
            <i class="bi bi-chat-dots me-2"></i>Συζήτηση Αποστολής
            <?php if (!$canViewAllMissions): ?>
                <small class="ms-2">(Μόνο εγκεκριμένοι εθελοντές)</small>
            <?php endif; ?>
        </h5>
    </div>
    <div class="card-body">
        <div class="chat-messages mb-3" style="max-height: 400px; overflow-y: auto; border: 1px solid #dee2e6; border-radius: 8px; padding: 15px; background: #f8f9fa;">
            <?php if (empty($chatMessages)): ?>
                <p class="text-muted text-center mb-0">
                    <i class="bi bi-chat-square-text me-2"></i>Δεν υπάρχουν μηνύματα ακόμα. Ξεκινήστε τη συζήτηση!
                </p>
            <?php else: ?>
                <?php foreach ($chatMessages as $msg): ?>
                    <div class="chat-message mb-3 <?= $msg['user_id'] == $user['id'] ? 'text-end' : '' ?>">
                        <div class="d-inline-block position-relative <?= $msg['user_id'] == $user['id'] ? 'bg-primary text-white' : 'bg-white border' ?>" 
                             style="max-width: 70%; padding: 10px 15px; border-radius: 15px; box-shadow: 0 1px 2px rgba(0,0,0,0.1);">
                            <?php if ($canManageMissions): ?>
                                <form method="post" class="position-absolute" style="top: 5px; right: 5px;" onsubmit="return confirm('Θέλετε να διαγράψετε αυτό το μήνυμα;');">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_chat_message">
                                    <input type="hidden" name="message_id" value="<?= $msg['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-danger" style="padding: 2px 6px; font-size: 0.7rem;">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>
                            <?php endif; ?>
                            <div class="fw-bold mb-1" style="font-size: 0.85rem;">
                                <?= h($msg['user_name']) ?>
                                <?= $msg['user_id'] == $user['id'] ? '(Εσείς)' : '' ?>
                            </div>
                            <div style="word-wrap: break-word;"><?= nl2br(h($msg['message'])) ?></div>
                            <div class="text-<?= $msg['user_id'] == $user['id'] ? 'white-50' : 'muted' ?> mt-1" style="font-size: 0.75rem;">
                                <?= formatDateTime($msg['created_at']) ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
            <div id="chatEnd"></div>
        </div>
        
        <form method="post" id="chatForm">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="send_chat_message">
            <div class="mb-2">
                <textarea class="form-control" name="message" id="chatMessage" rows="3" placeholder="Γράψτε το μήνυμά σας..." required style="resize: vertical;"></textarea>
            </div>
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-send"></i> Αποστολή
            </button>
        </form>
    </div>
</div>

<script>
// Auto-scroll to bottom of chat on load
document.addEventListener('DOMContentLoaded', function() {
    const chatMessages = document.querySelector('.chat-messages');
    if (chatMessages) {
        chatMessages.scrollTop = chatMessages.scrollHeight;
    }
    
    // Scroll to chat if hash is #chat
    if (window.location.hash === '#chat') {
        document.getElementById('chat').scrollIntoView({ behavior: 'smooth' });
    }
});
</script>
<?php endif; ?>

<?php if (!empty($mission['latitude']) && !empty($mission['longitude'])): ?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
<script>
(function () {
    var lat = <?= (float)$mission['latitude'] ?>;
    var lng = <?= (float)$mission['longitude'] ?>;
    var label = <?= json_encode($mission['location']) ?>;
    var map = L.map('missionMap', { zoomControl: true, scrollWheelZoom: false }).setView([lat, lng], 15);
    L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
        maxZoom: 19
    }).addTo(map);
    L.marker([lat, lng]).addTo(map).bindPopup(label).openPopup();
})();
</script>
<?php endif; ?>

<?php if ($hasAttendanceQr && $hasJoinQr): ?>
<!-- QR Choice Modal: one "QR" button, pick which of the two to show -->
<div class="modal fade" id="qrChoiceModal" tabindex="-1" aria-labelledby="qrChoiceModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="qrChoiceModalLabel">Επιλογή QR</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-primary w-100 h-100 py-4" data-bs-toggle="modal" data-bs-target="#qrJoinModal" data-bs-dismiss="modal">
                            <i class="bi bi-person-plus fs-1 d-block mb-2"></i>
                            <span class="fw-semibold d-block">QR συμμετοχής</span>
                            <span class="small text-muted">Αυτόματη εγγραφή στην αποστολή</span>
                        </button>
                    </div>
                    <div class="col-6">
                        <button type="button" class="btn btn-outline-success w-100 h-100 py-4" data-bs-toggle="modal" data-bs-target="#qrModal" data-bs-dismiss="modal">
                            <i class="bi bi-clipboard-check fs-1 d-block mb-2"></i>
                            <span class="fw-semibold d-block">QR παρουσίας</span>
                            <span class="small text-muted">Καταγραφή παρουσίας στη βάρδια</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($hasAttendanceQr): ?>
<!-- QR Παρουσίας Modal: one code for the whole mission, auto-matched per shift on scan -->
<div class="modal fade" id="qrModal" tabindex="-1" aria-labelledby="qrModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title" id="qrModalLabel"><i class="bi bi-clipboard-check me-2"></i>QR Παρουσίας Αποστολής</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <?php
                $checkinUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                    . '://' . $_SERVER['HTTP_HOST']
                    . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/checkin.php?token='
                    . urlencode($mission['qr_token']);
                ?>
                <p class="text-muted small mb-3">
                    <strong><?= h($mission['title']) ?></strong><br>
                    <?= formatDateTime($mission['start_datetime']) ?> – <?= date('H:i', strtotime($mission['end_datetime'])) ?>
                </p>
                <div class="d-inline-block p-2 border rounded-3 bg-white shadow-sm mb-3">
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=220x220&ecc=M&data=<?= urlencode($checkinUrl) ?>"
                         width="220" height="220" alt="QR Παρουσίας"
                         class="d-block mx-auto">
                </div>
                <p class="text-muted" style="font-size:.8rem; word-break:break-all;">
                    <i class="bi bi-link-45deg me-1"></i><?= h($checkinUrl) ?>
                </p>
                <p class="text-muted small mb-0">
                    <i class="bi bi-info-circle me-1"></i>Ίδιο QR για όλες τις βάρδιες — κάθε εθελοντής αντιστοιχίζεται αυτόματα στη δική του.
                </p>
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
<?php endif; ?>

<?php if ($hasJoinQr): ?>
<!-- QR Συμμετοχής Modal: scanning it signs the volunteer up on a shift automatically -->
<div class="modal fade" id="qrJoinModal" tabindex="-1" aria-labelledby="qrJoinModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="qrJoinModalLabel"><i class="bi bi-person-plus me-2"></i>QR Συμμετοχής Αποστολής</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <?php
                $joinUrl = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http')
                    . '://' . $_SERVER['HTTP_HOST']
                    . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/mission-join.php?token='
                    . urlencode($mission['join_qr_token']);
                ?>
                <p class="text-muted small mb-3">
                    <strong><?= h($mission['title']) ?></strong><br>
                    <?= formatDateTime($mission['start_datetime']) ?> – <?= date('H:i', strtotime($mission['end_datetime'])) ?>
                </p>
                <div class="d-inline-block p-2 border rounded-3 bg-white shadow-sm mb-3">
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=220x220&ecc=M&data=<?= urlencode($joinUrl) ?>"
                         width="220" height="220" alt="QR Συμμετοχής"
                         class="d-block mx-auto">
                </div>
                <p class="text-muted" style="font-size:.8rem; word-break:break-all;">
                    <i class="bi bi-link-45deg me-1"></i><?= h($joinUrl) ?>
                </p>
                <p class="text-muted small mb-0">
                    <i class="bi bi-info-circle me-1"></i>Όποιος το σκανάρει εγγράφεται αυτόματα στην αποστολή — εγκρίνεται αμέσως αν υπάρχει χώρος, αλλιώς μπαίνει σε αναμονή.
                </p>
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
<?php endif; ?>

<?php if ($hasAttendanceQr || $hasJoinQr): ?>
<style>
@media print {
    body > *:not(.modal) { display: none !important; }
    .modal { display: block !important; position: static !important; }
    .modal-dialog { box-shadow: none; }
    .modal-footer, .modal-header .btn-close { display: none !important; }
}
</style>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
