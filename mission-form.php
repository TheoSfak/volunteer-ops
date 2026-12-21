<?php
/**
 * VolunteerOps - Mission Create/Edit Form
 */

require_once __DIR__ . '/bootstrap.php';
requirePermission('missions_manage');

$id = (int) get('id');
$isEdit = !empty($id);
$pageTitle = $isEdit ? 'Επεξεργασία Αποστολής' : 'Νέα Αποστολή';

$user = getCurrentUser();
// Σώματα (functional, e.g. Διασωστών) and Παραρτήματα (geographic branches,
// e.g. Ηράκλειο/Μάλια) are both rows of `departments`, split by has_inventory
// — kept as two separate dropdowns/columns so a mission's Σώμα and Παράρτημα
// are picked independently instead of from one mixed list.
$departments = dbFetchAll("SELECT id, name FROM departments WHERE (has_inventory = 0 OR has_inventory IS NULL) AND is_active = 1 ORDER BY name");
// Branch admins can only tag missions with their own branch
if ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
    $branches = dbFetchAll("SELECT id, name FROM departments WHERE has_inventory = 1 AND is_active = 1 AND id = ? ORDER BY name", [$user['warehouse_id']]);
} else {
    $branches = dbFetchAll("SELECT id, name FROM departments WHERE has_inventory = 1 AND is_active = 1 ORDER BY name");
}
$missionTypes = dbFetchAll("SELECT id, name, color, icon FROM mission_types WHERE is_active = 1 ORDER BY sort_order");
$operationalDefaultTypeIds = array_map('intval', array_column(
    dbFetchAll("SELECT id FROM mission_types WHERE name IN ('Υγειονομική', 'Διασωστική')"),
    'id'
));

// Get all active volunteers for responsible selection
// is_external = 0: guest/partner-org accounts must never be selectable as a
// mission's responsible person — that grants full Action Room admin powers
// (canManageActionRoom() in functions.php), which would defeat the point of
// locking guests down to a single mission's Action Room in the first place.
$allVolunteers = dbFetchAll("SELECT id, name, role FROM users WHERE is_active = 1 AND is_external = 0 AND role IN (?, ?, ?, ?, ?) ORDER BY name",
    [ROLE_VOLUNTEER, ROLE_SHIFT_LEADER, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN, ROLE_SYSTEM_ADMIN]);

$mission = null;
if ($isEdit) {
    $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$id]);
    if (!$mission) {
        setFlash('error', 'Η αποστολή δεν βρέθηκε.');
        redirect('missions.php');
    }
    
    // Check permission (Σώμα for department admins, Παράρτημα for branch admins — independent axes)
    if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $mission['department_id'] != $user['department_id']) {
        setFlash('error', 'Δεν έχετε δικαίωμα επεξεργασίας αυτής της αποστολής.');
        redirect('missions.php');
    }
    if ($user['role'] === ROLE_BRANCH_ADMIN && $mission['branch_id'] != $user['warehouse_id']) {
        setFlash('error', 'Δεν έχετε δικαίωμα επεξεργασίας αυτής της αποστολής.');
        redirect('missions.php');
    }
}

$errors = [];

/**
 * Resize an uploaded poster/banner to fit within $maxW x $maxH (never upscale,
 * aspect ratio preserved) and store it as a JPEG under uploads/mission-banners/.
 * Composited onto a white background so a transparent PNG/GIF doesn't turn black.
 *
 * The box is generous (both sides equal) so it only caps genuinely huge photos —
 * a 400px-tall box used to crush any non-panoramic upload (e.g. a portrait phone
 * photo) down to a few hundred pixels wide.
 */
function handleMissionBannerUpload(array $file, int $maxW = 1920, int $maxH = 1920): array {
    $allowedMime = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = finfo_file($finfo, $file['tmp_name']);
    finfo_close($finfo);

    if (!in_array($mime, $allowedMime, true)) {
        return ['ok' => false, 'error' => 'Μη έγκυρος τύπος αρχείου αφίσας (επιτρέπονται JPG, PNG, GIF, WEBP).'];
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Η αφίσα-banner υπερβαίνει τα 5MB.'];
    }

    $src = match ($mime) {
        'image/jpeg' => imagecreatefromjpeg($file['tmp_name']),
        'image/png'  => imagecreatefrompng($file['tmp_name']),
        'image/gif'  => imagecreatefromgif($file['tmp_name']),
        'image/webp' => imagecreatefromwebp($file['tmp_name']),
        default      => false,
    };
    if (!$src) {
        return ['ok' => false, 'error' => 'Η επεξεργασία της αφίσας-banner απέτυχε.'];
    }

    $srcW = imagesx($src);
    $srcH = imagesy($src);
    $scale = min(1, $maxW / $srcW, $maxH / $srcH);
    $dstW = max(1, (int) round($srcW * $scale));
    $dstH = max(1, (int) round($srcH * $scale));

    $dst = imagecreatetruecolor($dstW, $dstH);
    $white = imagecolorallocate($dst, 255, 255, 255);
    imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $white);
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

    $bannerDir = __DIR__ . '/uploads/mission-banners/';
    if (!is_dir($bannerDir)) {
        mkdir($bannerDir, 0755, true);
    }
    $filename = 'banner_' . bin2hex(random_bytes(8)) . '.jpg';
    imagejpeg($dst, $bannerDir . $filename, 85);
    imagedestroy($src);
    imagedestroy($dst);

    return ['ok' => true, 'filename' => $filename];
}

if (isPost()) {
    verifyCsrf();

    // A recurring series creates many mission rows at once — a single uploaded
    // file has no unambiguous single row to belong to, and deleting one
    // instance's banner later would delete the file out from under the rest,
    // so the banner picker is simply not offered for that path (see the form).
    $isRecurringSeries = !$isEdit && isset($_POST['is_recurring']);

    $oldBannerImage = $mission['banner_image'] ?? null;
    $bannerImage = $oldBannerImage;
    if (!$isRecurringSeries && !empty($_FILES['banner_image']['name']) && $_FILES['banner_image']['error'] === UPLOAD_ERR_OK) {
        $bannerUpload = handleMissionBannerUpload($_FILES['banner_image']);
        if ($bannerUpload['ok']) {
            $bannerImage = $bannerUpload['filename'];
        } else {
            $errors[] = $bannerUpload['error'];
        }
    } elseif (post('delete_banner_image') === '1') {
        $bannerImage = null;
    }

    $data = [
        'title' => post('title'),
        'description' => post('description'),
        'banner_image' => $bannerImage,
        'mission_type_id' => (int)post('mission_type_id', 1),
        'department_id' => post('department_id') ?: null,
        'branch_id' => post('branch_id') ?: null,
        'location' => post('location'),
        'location_details' => post('location_details'),
        'latitude' => post('latitude') ?: null,
        'longitude' => post('longitude') ?: null,
        'start_datetime' => post('start_datetime'),
        'end_datetime' => post('end_datetime'),
        'requirements' => post('requirements'),
        'notes' => post('notes'),
        'is_urgent' => isset($_POST['is_urgent']) ? 1 : 0,
        'is_special_mission' => isset($_POST['is_special_mission']) ? 1 : 0,
        'is_locked' => isset($_POST['is_locked']) ? 1 : 0,
        'is_training' => trainingMissionFlagForSave($mission, $_POST),
        'show_in_ops' => isset($_POST['show_in_ops']) ? 1 : 0,
        'status' => post('status') ?: STATUS_DRAFT,
        'responsible_user_id' => post('responsible_user_id') ?: null,
    ];

    // Branch admins can only tag their own branch, regardless of what was posted
    if ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $data['branch_id'] = $user['warehouse_id'];
    }

    // Validation
    if (empty($data['title'])) $errors[] = 'Ο τίτλος είναι υποχρεωτικός.';
    if (empty($data['location'])) $errors[] = 'Η τοποθεσία είναι υποχρεωτική.';
    if (empty($data['start_datetime'])) $errors[] = 'Η ημερομηνία έναρξης είναι υποχρεωτική.';
    if (empty($data['end_datetime'])) $errors[] = 'Η ημερομηνία λήξης είναι υποχρεωτική.';
    // Fail closed: a drill is only created while the trigger that isolates its participations exists.
    // A forged or stale POST must never fall through and create a REAL mission instead.
    if (!$isEdit && !empty($_POST['is_training']) && !trainingMissionsAvailable()) {
        $errors[] = 'Η δημιουργία εκπαιδευτικής άσκησης δεν είναι διαθέσιμη: η βάση δεδομένων δεν έχει ενεργό τον μηχανισμό (trigger) που απομονώνει τις ασκήσεις από τα πραγματικά στατιστικά. Ενημερώστε τον διαχειριστή συστήματος.';
    }

    // Recurring fields (create-only)
    $isRecurring = $isRecurringSeries;
    $recurType    = post('recur_type');      // 'weekly' | 'random_days' | 'interval'
    $recurEndDate = post('recur_end_date');  // Y-m-d
    if ($isRecurring) {
        if (!in_array($recurType, ['weekly', 'random_days', 'interval'])) {
            $errors[] = 'Επιλέξτε έγκυρο τύπο επανάληψης.';
        }
        if (empty($recurEndDate)) {
            $errors[] = 'Η ημερομηνία λήξης σειράς είναι υποχρεωτική.';
        }
    }
    
    // Convert date format
    if (!empty($data['start_datetime'])) {
        $data['start_datetime'] = DateTime::createFromFormat('d/m/Y H:i', $data['start_datetime'])->format('Y-m-d H:i:s');
    }
    if (!empty($data['end_datetime'])) {
        $data['end_datetime'] = DateTime::createFromFormat('d/m/Y H:i', $data['end_datetime'])->format('Y-m-d H:i:s');
    }
    
    if (empty($errors)) {
        try {
            if ($isEdit) {
                $missionTimeChanged = $data['start_datetime'] !== $mission['start_datetime']
                                    || $data['end_datetime']   !== $mission['end_datetime'];
                $shiftCountBeforeUpdate = (int) dbFetchValue("SELECT COUNT(*) FROM shifts WHERE mission_id = ?", [$id]);

                db()->beginTransaction();
                try {
                    $sql = "UPDATE missions SET
                            title = ?, description = ?, banner_image = ?, mission_type_id = ?, department_id = ?, branch_id = ?,
                            location = ?, location_details = ?, latitude = ?, longitude = ?,
                            start_datetime = ?, end_datetime = ?, requirements = ?, notes = ?,
                            is_urgent = ?, is_special_mission = ?, is_locked = ?, show_in_ops = ?, status = ?, responsible_user_id = ?, updated_at = NOW()
                            WHERE id = ?";
                    dbExecute($sql, [
                        $data['title'], $data['description'], $data['banner_image'], $data['mission_type_id'], $data['department_id'], $data['branch_id'],
                        $data['location'], $data['location_details'], $data['latitude'], $data['longitude'],
                        $data['start_datetime'], $data['end_datetime'], $data['requirements'], $data['notes'],
                        $data['is_urgent'], $data['is_special_mission'], $data['is_locked'], $data['show_in_ops'], $data['status'], $data['responsible_user_id'], $id
                    ]);

                    // Exactly one shift: unambiguous which shift should move, so mirror
                    // the mission's new start/end onto it directly — same convention as
                    // the auto-created shift below, which always equals the mission's own
                    // datetime. More than one shift: which shift(s) should change — and by
                    // how much — is no longer unambiguous, so leave them untouched and flag
                    // it for the admin instead of guessing on their behalf.
                    $updatedShifts = 0;
                    $shiftsNeedManualUpdate = false;
                    if ($missionTimeChanged && $shiftCountBeforeUpdate === 1) {
                        $updatedShifts = dbExecute(
                            "UPDATE shifts SET start_time = ?, end_time = ?, updated_at = NOW() WHERE mission_id = ?",
                            [$data['start_datetime'], $data['end_datetime'], $id]
                        );
                    } elseif ($missionTimeChanged && $shiftCountBeforeUpdate > 1) {
                        $shiftsNeedManualUpdate = true;
                    }

                    // Auto-create a default shift matching the mission's date/time if it's
                    // (now) Open and still has none — same convention as the create flow
                    // and the "publish" action on mission-view.php.
                    $autoCreatedShift = false;
                    if ($data['status'] === STATUS_OPEN && $shiftCountBeforeUpdate === 0) {
                        dbInsert(
                            "INSERT INTO shifts (mission_id, start_time, end_time, max_volunteers, min_volunteers, created_at, updated_at)
                             VALUES (?, ?, ?, 5, 1, NOW(), NOW())",
                            [$id, $data['start_datetime'], $data['end_datetime']]
                        );
                        $autoCreatedShift = true;
                    }

                    db()->commit();
                } catch (Throwable $e) {
                    if (db()->inTransaction()) {
                        db()->rollBack();
                    }
                    throw $e;
                }

                // Old banner replaced or removed: delete the file now that the
                // new value is safely committed, never before.
                if ($oldBannerImage && $oldBannerImage !== $data['banner_image']) {
                    $oldBannerPath = __DIR__ . '/uploads/mission-banners/' . $oldBannerImage;
                    if (file_exists($oldBannerPath)) unlink($oldBannerPath);
                }

                logAudit('update', 'missions', $id, $mission, $data);
                $message = 'Η αποστολή ενημερώθηκε επιτυχώς.';
                if ($updatedShifts > 0) {
                    $message .= ' Ενημερώθηκε αυτόματα η ημερομηνία/ώρα της βάρδιας.';
                } elseif ($autoCreatedShift) {
                    logAudit('auto_create_shift', 'shifts', $id, 'Αυτόματη δημιουργία βαρδίας κατά την ενημέρωση αποστολής');
                    $message .= ' Δημιουργήθηκε αυτόματα μία βάρδια.';
                }
                // A Πρόχειρο saved as Ανοιχτή from this form goes live exactly as
                // if Δημοσίευση had been pressed on mission-view.php, so it gets
                // that same notification. An already-open mission being edited
                // does not — re-blasting everyone over a typo fix is the wrong
                // call, which is also why the picker is not rendered in that case.
                $updateFlash = 'success';
                if ($mission['status'] === STATUS_DRAFT && $data['status'] === STATUS_OPEN
                    && isset($_POST['notify_volunteers'])) {
                    $notify = sendMissionOpenedNotifications($id, $data, $_POST);
                    if (!empty($notify['notify_blocked'])) {
                        $updateFlash = 'warning';
                    }
                    $message .= missionNotifySummary($notify);
                }
                setFlash($updateFlash, $message);
                if ($shiftsNeedManualUpdate) {
                    setFlash('warning', 'Η αποστολή έχει ' . $shiftCountBeforeUpdate . ' βάρδιες, οπότε οι ημερομηνίες/ώρες τους ΔΕΝ ενημερώθηκαν αυτόματα. Ελέγξτε και ενημερώστε τις χειροκίνητα από τη σελίδα της αποστολής.');
                }
            } else {
                if ($isRecurring) {
                    // ── RECURRING MISSIONS ──────────────────────────────────────────
                    $startDT       = new DateTime($data['start_datetime']);
                    $endDT         = new DateTime($data['end_datetime']);
                    $startDateOnly = new DateTime($startDT->format('Y-m-d'));
                    $endDateSeries = new DateTime($recurEndDate);
                    $startTime     = $startDT->format('H:i:s');
                    $endTime       = $endDT->format('H:i:s');
                    $recurDates    = [];
                    $meta          = [];

                    if ($recurType === 'weekly') {
                        $rawWeekdays = array_unique(array_map('intval', array_filter(
                            (array)($_POST['recur_weekdays'] ?? []),
                            fn($d) => $d >= 1 && $d <= 7
                        )));
                        if (empty($rawWeekdays)) {
                            throw new Exception('Επιλέξτε τουλάχιστον μία ημέρα εβδομάδας.');
                        }
                        $cursor = clone $startDateOnly;
                        while ($cursor <= $endDateSeries) {
                            if (in_array((int)$cursor->format('N'), $rawWeekdays)) {
                                $recurDates[] = $cursor->format('Y-m-d');
                            }
                            $cursor->modify('+1 day');
                        }
                        $meta = ['weekdays' => array_values($rawWeekdays)];

                    } elseif ($recurType === 'random_days') {
                        $rawDates = post('recur_random_dates');
                        foreach (array_filter(array_map('trim', explode(',', $rawDates))) as $d) {
                            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                                $dt = new DateTime($d);
                                if ($dt >= $startDateOnly && $dt <= $endDateSeries) {
                                    $recurDates[] = $dt->format('Y-m-d');
                                }
                            }
                        }
                        $recurDates = array_values(array_unique($recurDates));
                        sort($recurDates);
                        if (empty($recurDates)) {
                            throw new Exception('Επιλέξτε τουλάχιστον μία ημερομηνία στο καθορισμένο εύρος.');
                        }
                        $meta = ['random_dates' => $recurDates];

                    } else { // interval
                        $intervalDays = max(1, min(6, (int)post('recur_interval_days', 1)));
                        $cursor = clone $startDateOnly;
                        while ($cursor <= $endDateSeries) {
                            $recurDates[] = $cursor->format('Y-m-d');
                            $cursor->modify('+' . $intervalDays . ' days');
                        }
                        $meta = [
                            'interval_days'       => $intervalDays,
                            'interval_start_date' => $startDateOnly->format('Y-m-d'),
                        ];
                    }

                    if (count($recurDates) > 100) {
                        throw new Exception('Υπέρβαση ορίου 100 αποστολών ανά σειρά (βρέθηκαν ' . count($recurDates) . '). Μειώστε το εύρος ημερομηνιών.');
                    }
                    if (empty($recurDates)) {
                        throw new Exception('Δεν βρέθηκαν ημερομηνίες στο εύρος που ορίσατε.');
                    }

                    // Insert recurrence record
                    $recurrenceId = dbInsert(
                        "INSERT INTO mission_recurrences (type, weekdays, random_dates, interval_days, interval_start_date, end_date, created_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?)",
                        [
                            $recurType,
                            isset($meta['weekdays'])      ? json_encode($meta['weekdays'])      : null,
                            isset($meta['random_dates'])  ? json_encode($meta['random_dates'])  : null,
                            isset($meta['interval_days']) ? $meta['interval_days']              : null,
                            isset($meta['interval_start_date']) ? $meta['interval_start_date']  : null,
                            $recurEndDate,
                            $user['id'],
                        ]
                    );

                    // Insert one mission + one default shift per date
                    $createdCount = 0;
                    foreach ($recurDates as $instanceDate) {
                        $instStart = $instanceDate . ' ' . $startTime;
                        $instEnd   = $instanceDate . ' ' . $endTime;
                        $missionId = dbInsert(
                            "INSERT INTO missions
                             (title, description, mission_type_id, department_id, branch_id, location, location_details,
                              latitude, longitude, start_datetime, end_datetime, requirements, notes,
                              is_urgent, is_special_mission, is_locked, is_training, show_in_ops, status, responsible_user_id, created_by, recurrence_id, recurrence_instance_date, created_at, updated_at)
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
                            [
                                $data['title'], $data['description'], $data['mission_type_id'], $data['department_id'], $data['branch_id'],
                                $data['location'], $data['location_details'], $data['latitude'], $data['longitude'],
                                $instStart, $instEnd, $data['requirements'], $data['notes'],
                                $data['is_urgent'], $data['is_special_mission'], $data['is_locked'], $data['is_training'], $data['show_in_ops'], STATUS_OPEN, $data['responsible_user_id'], $user['id'],
                                $recurrenceId, $instanceDate,
                            ]
                        );
                        dbInsert(
                            "INSERT INTO shifts (mission_id, start_time, end_time, max_volunteers, min_volunteers, created_at, updated_at)
                             VALUES (?, ?, ?, 5, 1, NOW(), NOW())",
                            [$missionId, $instStart, $instEnd]
                        );
                        logAudit('create', 'missions', $missionId, null, [
                            'title'        => $data['title'],
                            'recurrence_id' => $recurrenceId,
                        ]);
                        $createdCount++;
                    }

                    $firstDate = formatDateGreek($recurDates[0]);
                    $lastDate  = formatDateGreek(end($recurDates));
                    setFlash('success', 'Δημιουργήθηκαν ' . $createdCount . ' αποστολές σε νέα σειρά (' . $firstDate . ' – ' . $lastDate . ').');
                    redirect('missions.php');

                } else {
                    // ── SINGLE MISSION ───────────────────────────────────────────────
                    $sql = "INSERT INTO missions
                            (title, description, banner_image, mission_type_id, department_id, branch_id, location, location_details,
                             latitude, longitude, start_datetime, end_datetime, requirements, notes,
                             is_urgent, is_special_mission, is_locked, is_training, show_in_ops, status, responsible_user_id, created_by, created_at, updated_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())";
                    $newId = dbInsert($sql, [
                        $data['title'], $data['description'], $data['banner_image'], $data['mission_type_id'], $data['department_id'], $data['branch_id'],
                        $data['location'], $data['location_details'], $data['latitude'], $data['longitude'],
                        $data['start_datetime'], $data['end_datetime'], $data['requirements'], $data['notes'],
                        $data['is_urgent'], $data['is_special_mission'], $data['is_locked'], $data['is_training'], $data['show_in_ops'], $data['status'], $data['responsible_user_id'], $user['id']
                    ]);

                    // Auto-create a default shift matching the mission's own date/time,
                    // same convention as the recurring-mission path and the publish action.
                    if ($data['status'] === STATUS_OPEN) {
                        dbInsert(
                            "INSERT INTO shifts (mission_id, start_time, end_time, max_volunteers, min_volunteers, created_at, updated_at)
                             VALUES (?, ?, ?, 5, 1, NOW(), NOW())",
                            [$newId, $data['start_datetime'], $data['end_datetime']]
                        );
                        logAudit('auto_create_shift', 'shifts', $newId, 'Αυτόματη δημιουργία βαρδίας κατά τη δημιουργία αποστολής');
                    }

                    logAudit('create', 'missions', $newId, null, $data);
                    // A mission created straight as Ανοιχτή is live from this
                    // moment and never passes through mission-view.php's
                    // Δημοσίευση button, so it fires that button's notification
                    // here instead, off the same recipient picker. Gated on the
                    // resulting status, not the checkbox alone: the picker is only
                    // hidden by JS when Πρόχειρο is selected, so it still posts.
                    // The recurring branch above deliberately never reaches this.
                    $createMessage = 'Η αποστολή δημιουργήθηκε επιτυχώς.';
                    $createFlash   = 'success';
                    if ($data['status'] === STATUS_OPEN && isset($_POST['notify_volunteers'])) {
                        $notify = sendMissionOpenedNotifications($newId, $data, $_POST);
                        // Only a real delivery failure downgrades this to a
                        // warning; opt-outs are reported but stay 'success'.
                        if ($notify['failed'] > 0 || !empty($notify['notify_blocked'])) {
                            $createFlash = 'warning';
                        }
                        $createMessage .= missionNotifySummary($notify);
                    }
                    setFlash($createFlash, $createMessage);
                    redirect('mission-view.php?id=' . $newId);
                }
            }
            
            redirect('missions.php');
        } catch (Exception $e) {
            $errors[] = 'Σφάλμα αποθήκευσης: ' . $e->getMessage();
        }
    }
}

// Format dates for form
$startDate = '';
$endDate = '';
$startDateIso = '';
$endDateIso = '';
if ($mission) {
    $startDate = formatDateTime($mission['start_datetime'], 'd/m/Y H:i');
    $endDate   = formatDateTime($mission['end_datetime'],   'd/m/Y H:i');
    $startDateIso = date('Y-m-d\TH:i', strtotime($mission['start_datetime']));
    $endDateIso   = date('Y-m-d\TH:i', strtotime($mission['end_datetime']));
}
$selectedMissionTypeId = (int)($mission['mission_type_id'] ?? post('mission_type_id', 1));
$showInOpsChecked = isPost()
    ? isset($_POST['show_in_ops'])
    : ($isEdit ? !empty($mission['show_in_ops']) : in_array($selectedMissionTypeId, $operationalDefaultTypeIds, true));

$clockMission = $mission; // the clock strip names its prefecture (includes/clock-place.php)
include __DIR__ . '/includes/header.php';
?>

<!-- Summernote CSS -->
<link href="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/summernote-bs5.min.css" rel="stylesheet" integrity="sha384-hqv27sxmxAI2L4eughLkUpjS75/Z3/hg9DOWIl0PJWE4B6GJqM2Kx72ZPoQzsUpF" crossorigin="anonymous">

<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0">
        <i class="bi bi-flag me-2"></i><?= h($pageTitle) ?>
    </h1>
    <a href="missions.php" class="btn btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Πίσω
    </a>
</div>

<?php if (!empty($errors)): ?>
    <div class="alert alert-danger">
        <ul class="mb-0">
            <?php foreach ($errors as $error): ?>
                <li><?= h($error) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if (isAdmin()) { include __DIR__ . '/includes/training-gate-banner.php'; } ?>

<form method="post" action="" enctype="multipart/form-data">
    <?= csrfField() ?>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">Βασικές Πληροφορίες</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="title" class="form-label">Τίτλος *</label>
                        <input type="text" class="form-control" id="title" name="title" 
                               value="<?= h($mission['title'] ?? post('title')) ?>" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="description" class="form-label">Περιγραφή</label>
                        <textarea class="form-control summernote-basic" id="description" name="description"><?= h($mission['description'] ?? post('description')) ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label for="banner_image" class="form-label">Αφίσα / Banner Αποστολής</label>
                        <?php $existingBannerPath = !empty($mission['banner_image']) ? __DIR__ . '/uploads/mission-banners/' . $mission['banner_image'] : null; ?>
                        <?php if ($existingBannerPath && file_exists($existingBannerPath)): ?>
                            <div class="mb-2">
                                <img src="<?= BASE_URL ?>/uploads/mission-banners/<?= h($mission['banner_image']) ?>?t=<?= filemtime($existingBannerPath) ?>"
                                     alt="" class="rounded border d-block" style="max-width:100%;max-height:150px;object-fit:cover;">
                                <div class="form-check mt-2">
                                    <input class="form-check-input" type="checkbox" id="delete_banner_image" name="delete_banner_image" value="1">
                                    <label class="form-check-label" for="delete_banner_image">Διαγραφή τρέχουσας αφίσας</label>
                                </div>
                            </div>
                        <?php endif; ?>
                        <input type="file" class="form-control" id="banner_image" name="banner_image" accept="image/jpeg,image/png,image/gif,image/webp">
                        <div class="form-text">
                            Προαιρετικό. Εμφανίζεται ως μικρό εικονίδιο στη λίστα αποστολών και ως banner στη σελίδα της αποστολής — γίνεται αυτόματα resize ώστε να χωράει όμορφα.
                            <?php if (!$isEdit): ?>Δεν ισχύει όταν δημιουργείτε σειρά επαναλαμβανόμενων αποστολών.<?php endif; ?>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="mission_type_id" class="form-label">Τύπος Αποστολής</label>
                            <select class="form-select" id="mission_type_id" name="mission_type_id">
                                <?php foreach ($missionTypes as $mt): ?>
                                    <option value="<?= $mt['id'] ?>" <?= ($mission['mission_type_id'] ?? post('mission_type_id', 1)) == $mt['id'] ? 'selected' : '' ?>>
                                        <?= h($mt['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="department_id" class="form-label">Σώμα</label>
                            <select class="form-select" id="department_id" name="department_id">
                                <option value="">-- Επιλέξτε --</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?= $dept['id'] ?>" <?= ($mission['department_id'] ?? post('department_id')) == $dept['id'] ? 'selected' : '' ?>>
                                        <?= h($dept['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="branch_id" class="form-label">Παράρτημα</label>
                            <select class="form-select" id="branch_id" name="branch_id">
                                <option value="">-- Όλα (κοινή αποστολή) --</option>
                                <?php foreach ($branches as $br): ?>
                                    <option value="<?= $br['id'] ?>" <?= ($mission['branch_id'] ?? post('branch_id')) == $br['id'] ? 'selected' : '' ?>>
                                        <?= h($br['name']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">Τοποθεσία & Χρόνος</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="location" class="form-label">Τοποθεσία *</label>
                        <input type="text" class="form-control" id="location" name="location" 
                               value="<?= h($mission['location'] ?? post('location')) ?>" required>
                    </div>
                    
                    <div class="mb-3">
                        <label for="location_details" class="form-label">Λεπτομέρειες Τοποθεσίας</label>
                        <input type="text" class="form-control" id="location_details" name="location_details" 
                               value="<?= h($mission['location_details'] ?? post('location_details')) ?>"
                               placeholder="π.χ. Είσοδος από την οδό...">
                    </div>
                    
                    <div class="mb-3">
                        <label for="maps_link" class="form-label">
                            <i class="bi bi-geo-alt-fill text-danger me-1"></i>Σύνδεσμος Google Maps
                        </label>
                        <div class="input-group">
                            <input type="url" class="form-control" id="maps_link" name="maps_link"
                                   placeholder="https://maps.app.goo.gl/... ή https://www.google.com/maps?q=..."
                                   value="<?= h($mission['maps_link'] ?? post('maps_link')) ?>">
                            <button type="button" class="btn btn-outline-secondary" id="parseMapsBtn" title="Εξαγωγή συντεταγμένων">
                                <i class="bi bi-crosshair"></i>
                            </button>
                            <button type="button" class="btn btn-outline-primary" id="pickMapBtn" title="Επιλογή σημείου από χάρτη">
                                <i class="bi bi-map me-1"></i>Χάρτης
                            </button>
                        </div>
                        <div class="form-text">Επικολλήστε έναν σύνδεσμο από Google Maps ή πατήστε «Χάρτης» για να διαλέξετε το σημείο πάνω στον χάρτη. Οι συντεταγμένες συμπληρώνονται αυτόματα και χρησιμοποιούνται για ακριβή πρόβλεψη καιρού.</div>
                        <div id="mapsParseStatus" class="mt-1"></div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="latitude" class="form-label">Γεωγραφικό Πλάτος</label>
                            <input type="text" class="form-control" id="latitude" name="latitude"
                                   value="<?= h($mission['latitude'] ?? post('latitude')) ?>">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="longitude" class="form-label">Γεωγραφικό Μήκος</label>
                            <input type="text" class="form-control" id="longitude" name="longitude"
                                   value="<?= h($mission['longitude'] ?? post('longitude')) ?>">
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Έναρξη *</label>
                            <div class="input-group">
                                <input type="hidden" id="start_datetime" name="start_datetime"
                                       value="<?= h($startDate ?: post('start_datetime')) ?>" required>
                                <input type="text" id="start_datetime_display" class="form-control bg-white"
                                       value="<?= h($startDate ?: post('start_datetime')) ?>"
                                       placeholder="ηη/μμ/εεεε ωω:λλ" readonly
                                       style="cursor:pointer;" onclick="openDateModal('start')" required>
                                <button type="button" class="btn btn-outline-secondary" onclick="openDateModal('start')" tabindex="-1">
                                    <i class="bi bi-calendar3"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Λήξη *</label>
                            <div class="input-group">
                                <input type="hidden" id="end_datetime" name="end_datetime"
                                       value="<?= h($endDate ?: post('end_datetime')) ?>" required>
                                <input type="text" id="end_datetime_display" class="form-control bg-white"
                                       value="<?= h($endDate ?: post('end_datetime')) ?>"
                                       placeholder="ηη/μμ/εεεε ωω:λλ" readonly
                                       style="cursor:pointer;" onclick="openDateModal('end')" required>
                                <button type="button" class="btn btn-outline-secondary" onclick="openDateModal('end')" tabindex="-1">
                                    <i class="bi bi-calendar3"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">Επιπλέον Πληροφορίες</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="requirements" class="form-label">Απαιτήσεις</label>
                        <textarea class="form-control" id="requirements" name="requirements" rows="3"
                                  placeholder="π.χ. Απαιτείται ιατρική εκπαίδευση..."><?= h($mission['requirements'] ?? post('requirements')) ?></textarea>
                    </div>
                    
                    <div class="mb-3">
                        <label for="notes" class="form-label">Σημειώσεις</label>
                        <textarea class="form-control" id="notes" name="notes" rows="3"><?= h($mission['notes'] ?? post('notes')) ?></textarea>
                    </div>
                </div>
            </div>

        </div>
        
        <div class="col-lg-4">
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="mb-0">Κατάσταση</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label for="status" class="form-label">Κατάσταση</label>
                        <select class="form-select" id="status" name="status" onchange="toggleMissionNotify()">
                            <?php 
                            $allowedStatuses = [STATUS_DRAFT, STATUS_OPEN];
                            if ($isEdit && in_array($mission['status'], [STATUS_CLOSED, STATUS_COMPLETED, STATUS_CANCELED])) {
                                $allowedStatuses[] = $mission['status'];
                            }
                            foreach ($allowedStatuses as $s): ?>
                                <option value="<?= $s ?>" <?= ($mission['status'] ?? post('status', STATUS_DRAFT)) === $s ? 'selected' : '' ?>>
                                    <?= h($GLOBALS['STATUS_LABELS'][$s]) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <?php if (!$isEdit || $mission['status'] === STATUS_DRAFT): ?>
                    <!-- Recipient picker for a mission that goes live straight from
                         this form. Shown only while Ανοιχτή is selected: a Πρόχειρο
                         notifies nobody yet (mission-view.php's Δημοσίευση button
                         does that later, with this same partial), and a recurring
                         series would mean one blast per generated mission. Hidden
                         entirely on an already-open mission so an ordinary edit can
                         never re-notify everyone. -->
                    <div id="missionNotifyWrap" style="display:none;">
                        <?php include __DIR__ . '/includes/mission-notify-fields.php'; ?>
                    </div>
                    <script>
                    function toggleMissionNotify() {
                        var wrap = document.getElementById('missionNotifyWrap');
                        if (!wrap) return;
                        var statusEl = document.getElementById('status');
                        var recurEl  = document.getElementById('is_recurring');
                        var live = statusEl && statusEl.value === '<?= STATUS_OPEN ?>';
                        wrap.style.display = (live && !(recurEl && recurEl.checked)) ? '' : 'none';
                    }
                    toggleMissionNotify();
                    document.addEventListener('DOMContentLoaded', toggleMissionNotify);
                    </script>
                    <?php endif; ?>
                    
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="is_urgent" name="is_urgent" 
                               <?= ($mission['is_urgent'] ?? post('is_urgent')) ? 'checked' : '' ?>>
                        <label class="form-check-label" for="is_urgent">
                            <i class="bi bi-exclamation-triangle text-danger"></i> Επείγουσα Αποστολή
                        </label>
                    </div>

                    <div class="form-check mb-3 border rounded p-3 bg-light">
                        <input class="form-check-input" type="checkbox" id="show_in_ops" name="show_in_ops"
                               <?= $showInOpsChecked ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="show_in_ops">
                            <i class="bi bi-broadcast-pin text-danger me-1"></i>Εμφάνιση στο Επιχειρησιακό
                        </label>
                        <div class="form-text">Οι Υγειονομικές και Διασωστικές αποστολές επιλέγονται αυτόματα. Για κάθε άλλο τύπο, επιλέξτε το μόνο όταν απαιτείται ζωντανή επιχειρησιακή παρακολούθηση.</div>
                    </div>

                    <div class="form-check mb-3 border rounded p-3 bg-light">
                        <input class="form-check-input" type="checkbox" id="is_special_mission" name="is_special_mission"
                               <?= ($mission['is_special_mission'] ?? post('is_special_mission')) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="is_special_mission">
                            <i class="bi bi-signpost-2 text-primary me-1"></i>Ειδική Αποστολή (Σύνδεσμος Ενημέρωσης Ομάδων)
                        </label>
                        <div class="form-text">Ενεργοποιεί για κάθε ομάδα μία σελίδα ενημέρωσης χωρίς σύνδεση (σημείο συνάντησης, ασύρματος, συντονιστής, ρόστερ) — για αποστολές με ομάδες ή εθελοντές από το εξωτερικό. Το σημείο συνάντησης και ο ασύρματος ρυθμίζονται αργότερα από το Επιχειρησιακό.</div>
                    </div>

                    <div class="form-check mb-3 border rounded p-3 bg-light">
                        <input class="form-check-input" type="checkbox" id="is_locked" name="is_locked"
                               <?= ($mission['is_locked'] ?? post('is_locked')) ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="is_locked">
                            <i class="bi bi-lock-fill text-secondary me-1"></i>Κλειδωμένες Θέσεις
                        </label>
                        <div class="form-text">Οι εθελοντές θα βλέπουν την αποστολή αλλά δεν θα μπορούν να υποβάλουν αίτηση συμμετοχής μόνοι τους — μόνο ο διαχειριστής μπορεί να τους προσθέσει σε βάρδια. Εμφανίζεται με 🔒 στη λίστα αποστολών.</div>
                    </div>

                    <?php if (!$isEdit && !trainingMissionsAvailable()): ?>
                    <div class="mb-3 border rounded p-3 bg-light small text-muted">
                        <i class="bi bi-mortarboard-fill text-secondary me-1"></i>Η δημιουργία εκπαιδευτικής άσκησης δεν είναι διαθέσιμη: η βάση δεδομένων δεν έχει ενεργό τον μηχανισμό (trigger) που απομονώνει τις ασκήσεις από τα πραγματικά στατιστικά. Ενημερώστε τον διαχειριστή συστήματος.
                    </div>
                    <?php elseif (!$isEdit): ?>
                    <div class="form-check mb-3 border rounded p-3 bg-light">
                        <input class="form-check-input" type="checkbox" id="is_training" name="is_training" value="1"
                               <?= post('is_training') ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="is_training">
                            <i class="bi bi-mortarboard-fill text-warning me-1"></i>Εκπαιδευτική Άσκηση (δοκιμαστική αποστολή)
                        </label>
                        <div class="form-text">Δεν επηρεάζει στατιστικά, πόντους, επιτεύγματα ή αναφορές. Οι εθελοντές που συμμετέχουν παίρνουν εκπαιδευτικές ώρες και βεβαίωση. <strong>Δεν αλλάζει μετά τη δημιουργία.</strong></div>
                    </div>
                    <?php else: ?>
                    <div class="mb-3 border rounded p-3 bg-light small">
                        <i class="bi bi-mortarboard-fill text-warning me-1"></i>
                        <?= !empty($mission['is_training']) ? 'Αυτή είναι εκπαιδευτική άσκηση.' : 'Αυτή είναι πραγματική αποστολή.' ?>
                        Η επιλογή αυτή ορίζεται κατά τη δημιουργία και δεν αλλάζει.
                    </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="responsible_user_id" class="form-label">Υπεύθυνος Αποστολής</label>
                        <select class="form-select" id="responsible_user_id" name="responsible_user_id">
                            <option value="">Χωρίς υπεύθυνο</option>
                            <?php foreach ($allVolunteers as $v): ?>
                                <option value="<?= $v['id'] ?>" <?= ($mission['responsible_user_id'] ?? '') == $v['id'] ? 'selected' : '' ?>>
                                    <?= h($v['name']) ?> (<?= h($GLOBALS['ROLE_LABELS'][$v['role']]) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Επιλέξτε υπεύθυνο για την αποστολή</small>
                    </div>
                </div>
            </div>

            <?php if (!$isEdit): ?>
            <div class="card mb-4 border-info" id="recurringCard">
                <div class="card-header bg-info bg-opacity-10">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" id="is_recurring" name="is_recurring"
                               onchange="toggleRecurring(this.checked)">
                        <label class="form-check-label fw-semibold" for="is_recurring">
                            <i class="bi bi-arrow-repeat me-1 text-info"></i>Επαναλαμβανόμενη Αποστολή
                        </label>
                        <small class="text-muted d-block ms-4">Δημιουργεί αυτόματα πολλές αποστολές με βάση χρονοδιάγραμμα</small>
                    </div>
                </div>
                <div class="card-body" id="recurringBody" style="display:none;">

                    <!-- Type selector -->
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Τύπος Επανάληψης</label>
                        <div class="d-flex flex-wrap gap-2">
                            <div class="form-check form-check-inline border rounded px-3 py-2">
                                <input class="form-check-input" type="radio" name="recur_type" id="recurTypeWeekly"
                                       value="weekly" checked onchange="switchRecurType('weekly')">
                                <label class="form-check-label" for="recurTypeWeekly">
                                    <i class="bi bi-calendar-week me-1"></i>Εβδομαδιαία
                                </label>
                            </div>
                            <div class="form-check form-check-inline border rounded px-3 py-2">
                                <input class="form-check-input" type="radio" name="recur_type" id="recurTypeRandom"
                                       value="random_days" onchange="switchRecurType('random_days')">
                                <label class="form-check-label" for="recurTypeRandom">
                                    <i class="bi bi-calendar3 me-1"></i>Επιλεγμένες ημερομηνίες
                                </label>
                            </div>
                            <div class="form-check form-check-inline border rounded px-3 py-2">
                                <input class="form-check-input" type="radio" name="recur_type" id="recurTypeInterval"
                                       value="interval" onchange="switchRecurType('interval')">
                                <label class="form-check-label" for="recurTypeInterval">
                                    <i class="bi bi-arrow-right-circle me-1"></i>Κάθε N ημέρες
                                </label>
                            </div>
                        </div>
                    </div>

                    <!-- Weekly panel -->
                    <div id="recurPanelWeekly" class="mb-3">
                        <label class="form-label fw-semibold">Ημέρες Εβδομάδας</label>
                        <div class="d-flex flex-wrap gap-2" id="weekdayChips">
                            <?php
                            $greekDays = [1=>'Δευτ',2=>'Τρίτ',3=>'Τετ',4=>'Πέμπ',5=>'Παρ',6=>'Σάββ',7=>'Κυρ'];
                            foreach ($greekDays as $iso => $label): ?>
                            <button type="button" class="btn btn-outline-secondary rounded-pill px-3 wday-chip"
                                    data-day="<?= $iso ?>" onclick="toggleWeekday(this)">
                                <?= $label ?>
                            </button>
                            <?php endforeach; ?>
                        </div>
                        <div id="weekdayHiddenInputs"></div>
                    </div>

                    <!-- Random days panel (calendar) -->
                    <div id="recurPanelRandom" class="mb-3" style="display:none;">
                        <label class="form-label fw-semibold">Επιλέξτε Ημερομηνίες</label>
                        <input type="hidden" id="recur_random_dates" name="recur_random_dates">
                        <div id="recurCalContainer"></div>
                    </div>

                    <!-- Interval panel -->
                    <div id="recurPanelInterval" class="mb-3" style="display:none;">
                        <label class="form-label fw-semibold">Επανάληψη κάθε</label>
                        <div class="d-flex align-items-center gap-2" style="max-width:260px;">
                            <select class="form-select" name="recur_interval_days" id="recurIntervalDays">
                                <option value="1">1 ημέρα (καθημερινά)</option>
                                <option value="2">2 ημέρες</option>
                                <option value="3">3 ημέρες</option>
                                <option value="4">4 ημέρες</option>
                                <option value="5">5 ημέρες</option>
                                <option value="6">6 ημέρες</option>
                            </select>
                        </div>
                    </div>

                    <!-- Series end date -->
                    <div class="mb-2">
                        <label for="recur_end_date_display" class="form-label fw-semibold">
                            <i class="bi bi-calendar-x me-1 text-danger"></i>Τέλος σειράς
                        </label>
                        <input type="hidden" id="recur_end_date" name="recur_end_date">
                        <div class="input-group" style="max-width:220px;">
                            <input type="text" id="recur_end_date_display" class="form-control bg-white"
                                   placeholder="ηη/μμ/εεεε" readonly style="cursor:pointer;"
                                   onclick="openRecurEndDateModal()">
                            <button type="button" class="btn btn-outline-secondary" onclick="openRecurEndDateModal()" tabindex="-1">
                                <i class="bi bi-calendar3"></i>
                            </button>
                        </div>
                        <small class="text-muted">Τελευταία ημερομηνία για δημιουργία αποστολών</small>
                    </div>

                    <div class="alert alert-info py-2 mb-0 mt-3" id="recurPreviewAlert" style="display:none;">
                        <i class="bi bi-info-circle me-1"></i>
                        <span id="recurPreviewText"></span>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <div class="d-grid gap-2">
                <button type="submit" class="btn btn-primary btn-lg">
                    <i class="bi bi-check-lg me-1"></i>
                    <?= $isEdit ? 'Αποθήκευση Αλλαγών' : 'Δημιουργία Αποστολής' ?>
                </button>
                <a href="missions.php" class="btn btn-outline-secondary">Ακύρωση</a>
            </div>
        </div>
    </div>
</form>

<!-- Google Maps Link Parser -->
<script>
(function() {
    var csrfToken = '<?= csrfToken() ?>';
    function extractLatLng(url) {
        if (!url) return null;

        // Pattern 1 (HIGHEST PRIORITY): !3d<lat>!4d<lng> — exact pin coordinates in place URLs
        // e.g. /maps/place/Name/@35.33,25.13,13z/data=...!3d35.3387!4d25.1442
        // This MUST be checked before @ because @ is the map VIEW center, not the pin.
        var m = url.match(/!3d(-?\d+\.?\d*)!4d(-?\d+\.?\d*)/);
        if (m) return { lat: m[1], lng: m[2] };

        // Pattern 2: ?q=lat,lng or &q=lat,lng  e.g. ?q=37.9716,23.7257
        m = url.match(/[?&]q=(-?\d+\.\d+),(-?\d+\.\d+)/);
        if (m) return { lat: m[1], lng: m[2] };

        // Pattern 3: ll=lat,lng parameter
        m = url.match(/[?&]ll=(-?\d+\.\d+),(-?\d+\.\d+)/);
        if (m) return { lat: m[1], lng: m[2] };

        // Pattern 4 (LOWER PRIORITY): @lat,lng in path — map view center, used only as fallback
        // e.g. /@37.9716,23.7257,15z
        m = url.match(/@(-?\d+\.\d+),(-?\d+\.\d+)/);
        if (m) return { lat: m[1], lng: m[2] };

        return null;
    }

    function applyCoords(coords, source) {
        document.getElementById('latitude').value  = coords.lat;
        document.getElementById('longitude').value = coords.lng;
        var status = document.getElementById('mapsParseStatus');
        status.innerHTML = '<small class="text-success"><i class="bi bi-check-circle me-1"></i>' +
            'Συντεταγμένα: ' + parseFloat(coords.lat).toFixed(5) + ', ' + parseFloat(coords.lng).toFixed(5) + '</small>';
    }

    // Short link (maps.app.goo.gl, goo.gl, etc.) — resolved server-side.
    // Resolves to {lat, lng}; rejects with an Error whose message is shown to the user.
    function resolveShortLink(url) {
        return fetch('api-resolve-maps.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: 'url=' + encodeURIComponent(url) + '&csrf_token=' + encodeURIComponent(csrfToken)
        })
        .then(function(r) { return r.json(); })
        .catch(function() { throw new Error('Αποτυχία επεξεργασίας συνδέσμου.'); })
        .then(function(data) {
            if (data.lat && data.lng) return { lat: data.lat, lng: data.lng };
            throw new Error(data.error || 'Δεν βρέθηκαν συντεταγμένα στον σύνδεσμο.');
        });
    }

    function handleMapsInput(url) {
        url = url.trim();
        if (!url) return;

        var coords = extractLatLng(url);
        if (coords) {
            applyCoords(coords, 'direct');
            return;
        }

        if (/goo\.gl|maps\.app\.goo\.gl/.test(url)) {
            var status = document.getElementById('mapsParseStatus');
            status.innerHTML = '<small class="text-muted"><i class="bi bi-hourglass-split me-1"></i>Επεξεργασία συνδέσμου...</small>';
            resolveShortLink(url)
            .then(function(resolved) {
                applyCoords(resolved, 'resolved');
            })
            .catch(function(err) {
                status.innerHTML = '<small class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>' +
                    err.message + '</small>';
            });
            return;
        }

        document.getElementById('mapsParseStatus').innerHTML =
            '<small class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>' +
            'Δεν βρέθηκαν συντεταγμένα. Χρησιμοποιήστε τον κανονικό σύνδεσμο από Google Maps (Κοινή χρήση &rarr; Αντιγραφή συνδέσμου).</small>';
    }

    // Shared with the map point picker below.
    window.VolunteerOpsMapsLink = {
        extractLatLng: extractLatLng,
        applyCoords: applyCoords,
        resolveShortLink: resolveShortLink
    };

    document.addEventListener('DOMContentLoaded', function() {
        var input = document.getElementById('maps_link');
        var btn   = document.getElementById('parseMapsBtn');

        // Auto-parse on paste
        input.addEventListener('paste', function(e) {
            setTimeout(function() { handleMapsInput(input.value); }, 50);
        });

        // Parse on button click
        btn.addEventListener('click', function() {
            handleMapsInput(input.value);
        });

        // If editing & lat/lng already set, show confirmation
        <?php if (!empty($mission['latitude']) && !empty($mission['longitude'])): ?>
        document.getElementById('mapsParseStatus').innerHTML =
            '<small class="text-success"><i class="bi bi-check-circle me-1"></i>' +
            'Συντεταγμένα: <?= $mission['latitude'] ?>, <?= $mission['longitude'] ?></small>';
        <?php endif; ?>
    });
}());
</script>

<!-- Map point picker (opened from the Google Maps link field) -->
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha384-sHL9NAb7lN7rfvG5lfHpm643Xkcjzp4jFvuavGOndn6pjVqS6ny56CAt3nsEVT4H" crossorigin="anonymous">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha384-cxOPjt7s7Iz04uaHJceBmS+qpjv2JkIHNVcuOrM+YHwZOmJGBXI00mdUXEq65HTH" crossorigin="anonymous"></script>
<script src="<?= rtrim(BASE_URL, '/') ?>/assets/js/esri-imagery.js?v=<?= APP_VERSION ?>"></script>
<style>
    /* z-index:0 makes the map its own stacking context, so Leaflet's panes and
       controls (z-index up to 1000) can never paint over the search results list. */
    #mapPickerMap { position: relative; z-index: 0; height: clamp(280px, calc(100vh - 335px), 620px); border-radius: .375rem; cursor: crosshair; }
    /* Below lg the modal is full-screen and the search row wraps to two lines, so it needs more room. */
    @media (max-width: 991.98px) { #mapPickerMap { height: clamp(260px, calc(100vh - 390px), 620px); } }
    #mapPickerResults { z-index: 5; max-height: 40vh; overflow-y: auto; }
</style>
<div class="modal fade" id="mapPickerModal" tabindex="-1" aria-labelledby="mapPickerModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-centered modal-fullscreen-lg-down">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="mapPickerModalLabel">
                    <i class="bi bi-geo-alt-fill text-danger me-2"></i>Επιλογή σημείου από χάρτη
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Κλείσιμο"></button>
            </div>
            <div class="modal-body">
                <div class="position-relative mb-2">
                    <!-- On a phone the two map buttons wrap under the search box instead of squeezing it -->
                    <div class="d-flex flex-wrap gap-2">
                        <div class="input-group flex-grow-1" style="min-width: min(100%, 260px);">
                            <input type="text" class="form-control" id="mapPickerSearch" autocomplete="off"
                                   placeholder="Περιοχή, διεύθυνση, συντεταγμένες ή σύνδεσμος Google">
                            <button type="button" class="btn btn-primary" id="mapPickerSearchBtn">
                                <i class="bi bi-search me-1"></i>Αναζήτηση
                            </button>
                        </div>
                        <div class="btn-group flex-shrink-0 ms-auto" role="group">
                            <button type="button" class="btn btn-outline-secondary" id="mapPickerGpsBtn" title="Η τοποθεσία μου">
                                <i class="bi bi-bullseye"></i><span class="d-sm-none ms-1">Η θέση μου</span>
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="mapPickerLayerBtn">
                                <i class="bi bi-globe-americas"></i>
                            </button>
                        </div>
                    </div>
                    <div class="list-group position-absolute start-0 end-0 shadow d-none" id="mapPickerResults"></div>
                </div>
                <div class="small text-muted text-truncate mb-2" id="mapPickerStatus" role="status">
                    Κλικ στον χάρτη για να βάλετε το σημείο· σύρετέ το για να το μετακινήσετε.
                </div>
                <div id="mapPickerMap"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <div class="small fw-semibold" id="mapPickerCoords">Δεν έχει επιλεγεί σημείο</div>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                    <button type="button" class="btn btn-success" id="mapPickerConfirm" disabled>
                        <i class="bi bi-check-lg me-1"></i>Επιλογή σημείου
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
(function() {
    var api      = window.VolunteerOpsMapsLink;
    var modalEl  = document.getElementById('mapPickerModal');
    var openBtn  = document.getElementById('pickMapBtn');
    if (!api || !modalEl || !openBtn) return;

    var searchEl  = document.getElementById('mapPickerSearch');
    var resultsEl = document.getElementById('mapPickerResults');
    var statusEl  = document.getElementById('mapPickerStatus');
    var coordsEl  = document.getElementById('mapPickerCoords');
    var confirmEl = document.getElementById('mapPickerConfirm');
    var gpsBtn    = document.getElementById('mapPickerGpsBtn');
    var layerBtn  = document.getElementById('mapPickerLayerBtn');

    var DEFAULT_VIEW = { center: [38.6, 24.8], zoom: 6 };   // all of Greece
    var map = null, marker = null, layers = null, layerKey = 'street';
    var picked = null;        // {lat, lng} currently under the pin
    var pickedName = '';      // place name from a search hit, while the pin is still on it
    var searchSeq = 0;        // drops the answer of a search that has since been replaced

    function el(id) { return document.getElementById(id); }

    function setStatus(text, kind) {
        statusEl.className = 'small mb-2 text-truncate text-' + (kind || 'muted');
        statusEl.textContent = text;
        statusEl.title = text;
    }

    function fmt(n) { return Number(n).toFixed(6); }

    function validLatLng(lat, lng) {
        return isFinite(lat) && isFinite(lng) && Math.abs(lat) <= 90 && Math.abs(lng) <= 180;
    }

    function getJson(url) {
        return fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function(r) {
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return r.json();
            });
    }

    // ---- base layers (street / satellite) ----------------------------------
    function savedLayer() {
        try { if (localStorage.getItem('mission_form_map_layer') === 'satellite') return 'satellite'; } catch (e) {}
        return 'street';
    }

    function updateLayerBtn() {
        // The button offers the layer you are NOT looking at.
        var toSatellite = layerKey === 'street';
        layerBtn.title = toSatellite ? 'Δορυφορικός χάρτης' : 'Απλός χάρτης';
        layerBtn.innerHTML = toSatellite
            ? '<i class="bi bi-globe-americas"></i><span class="d-sm-none ms-1">Δορυφόρος</span>'
            : '<i class="bi bi-map"></i><span class="d-sm-none ms-1">Χάρτης</span>';
    }

    function toggleLayer() {
        if (!map) return;
        map.removeLayer(layers[layerKey]);
        layerKey = layerKey === 'street' ? 'satellite' : 'street';
        layers[layerKey].addTo(map);
        try { localStorage.setItem('mission_form_map_layer', layerKey); } catch (e) {}
        updateLayerBtn();
    }

    // ---- map + pin ----------------------------------------------------------
    function initMap() {
        map = L.map('mapPickerMap', { zoomControl: true, maxZoom: 21 });
        layers = {
            street: L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
                attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
                maxNativeZoom: 19, maxZoom: 21
            }),
            // The aerial photo has no text on it, and this map is where an
            // address gets turned into a point — so the satellite view carries
            // Esri's road-name and place-name layers over the photo.
            satellite: L.layerGroup([
                voEsriImagery({
                    attribution: 'Tiles &copy; Esri',
                    maxNativeZoom: 19, maxZoom: 21
                }),
                L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Transportation/MapServer/tile/{z}/{y}/{x}', {
                    maxNativeZoom: 19, maxZoom: 21, zIndex: 2
                }),
                L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}', {
                    attribution: 'Labels &copy; Esri',
                    maxNativeZoom: 19, maxZoom: 21, zIndex: 3
                })
            ])
        };
        layerKey = savedLayer();
        layers[layerKey].addTo(map);
        updateLayerBtn();
        map.on('click', function(e) {
            var ll = e.latlng.wrap();
            pickedName = '';
            setPoint(ll.lat, ll.lng);
        });
    }

    function setPoint(lat, lng) {
        picked = { lat: lat, lng: lng };
        if (!marker) {
            marker = L.marker([lat, lng], { draggable: true }).addTo(map);
            marker.on('dragend', function() {
                var ll = marker.getLatLng().wrap();
                pickedName = '';
                setPoint(ll.lat, ll.lng);
            });
        } else {
            marker.setLatLng([lat, lng]);
        }
        coordsEl.textContent = 'Σημείο: ' + fmt(lat) + ', ' + fmt(lng);
        confirmEl.disabled = false;
    }

    function clearPoint() {
        picked = null;
        pickedName = '';
        if (marker) { map.removeLayer(marker); marker = null; }
        coordsEl.textContent = 'Δεν έχει επιλεγεί σημείο';
        confirmEl.disabled = true;
    }

    // The point the form already holds: lat/lng fields first, then the pasted link.
    function currentFormPoint() {
        var lat = parseFloat(el('latitude').value);
        var lng = parseFloat(el('longitude').value);
        if (validLatLng(lat, lng)) return { lat: lat, lng: lng };
        var c = api.extractLatLng(el('maps_link').value.trim());
        if (c) {
            lat = parseFloat(c.lat); lng = parseFloat(c.lng);
            if (validLatLng(lat, lng)) return { lat: lat, lng: lng };
        }
        return null;
    }

    // ---- search -------------------------------------------------------------
    // "35.3387, 25.1442" or "35,3387 25,1442" (Greek decimal comma, space between).
    function parseCoordsText(q) {
        var m = q.match(/^(-?\d+(?:\.\d+)?)\s*[,;]?\s*(-?\d+(?:\.\d+)?)$/) ||
                q.match(/^(-?\d+,\d+)\s*[;\s]\s*(-?\d+,\d+)$/);
        if (!m) return null;
        var lat = parseFloat(m[1].replace(',', '.'));
        var lng = parseFloat(m[2].replace(',', '.'));
        return validLatLng(lat, lng) ? { lat: lat, lng: lng } : null;
    }

    function hideResults() {
        resultsEl.classList.add('d-none');
        resultsEl.textContent = '';
    }

    function showResults(list) {
        resultsEl.textContent = '';
        list.forEach(function(item) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'list-group-item list-group-item-action small';
            var icon = document.createElement('i');
            icon.className = 'bi bi-geo-alt-fill text-danger me-2';
            b.appendChild(icon);
            b.appendChild(document.createTextNode(item.display_name));
            b.addEventListener('click', function() { selectResult(item); });
            resultsEl.appendChild(b);
        });
        resultsEl.classList.remove('d-none');
        setStatus('Επιλέξτε ένα από τα αποτελέσματα.', 'muted');
    }

    function selectResult(item) {
        hideResults();
        if (item.bbox && item.bbox.length === 4) {
            // Nominatim bbox order: south, north, west, east.
            map.fitBounds([[item.bbox[0], item.bbox[2]], [item.bbox[1], item.bbox[3]]], { maxZoom: 17 });
        } else {
            map.setView([item.lat, item.lng], 16);
        }
        setPoint(item.lat, item.lng);
        pickedName = String(item.display_name || '').split(',').slice(0, 2).join(',').trim();
        setStatus(item.display_name + ' — κάντε κλικ στον χάρτη για να διορθώσετε το σημείο.', 'muted');
    }

    function goToPoint(lat, lng, text) {
        hideResults();
        pickedName = '';
        map.setView([lat, lng], 17);
        setPoint(lat, lng);
        setStatus(text, 'success');
    }

    function runSearch() {
        var q = searchEl.value.trim();
        hideResults();
        if (!q || !map) return;
        var seq = ++searchSeq;

        var xy = parseCoordsText(q);
        if (xy) { goToPoint(xy.lat, xy.lng, 'Συντεταγμένες: ' + fmt(xy.lat) + ', ' + fmt(xy.lng)); return; }

        if (/^https?:\/\//i.test(q)) {
            var c = api.extractLatLng(q);
            if (c) { goToPoint(parseFloat(c.lat), parseFloat(c.lng), 'Σημείο από τον σύνδεσμο Google.'); return; }
            if (/goo\.gl/.test(q)) {
                setStatus('Επεξεργασία συνδέσμου...', 'muted');
                api.resolveShortLink(q).then(function(r) {
                    if (seq !== searchSeq) return;
                    goToPoint(parseFloat(r.lat), parseFloat(r.lng), 'Σημείο από τον σύνδεσμο Google.');
                }).catch(function(err) {
                    if (seq !== searchSeq) return;
                    setStatus(err.message, 'warning');
                });
                return;
            }
            setStatus('Δεν βρέθηκαν συντεταγμένα στον σύνδεσμο.', 'warning');
            return;
        }

        setStatus('Αναζήτηση...', 'muted');
        getJson('geocode-address.php?limit=5&q=' + encodeURIComponent(q)).then(function(data) {
            if (seq !== searchSeq) return;
            if (!data.ok || !data.results || !data.results.length) {
                setStatus(data.error || 'Δεν βρέθηκε η περιοχή.', 'warning');
                return;
            }
            if (data.results.length === 1) { selectResult(data.results[0]); return; }
            showResults(data.results);
        }).catch(function() {
            if (seq !== searchSeq) return;
            setStatus('Αποτυχία αναζήτησης. Δοκιμάστε ξανά.', 'warning');
        });
    }

    // ---- "my location" ------------------------------------------------------
    function useMyLocation() {
        if (!navigator.geolocation) {
            setStatus('Ο περιηγητής δεν υποστηρίζει εντοπισμό θέσης.', 'warning');
            return;
        }
        gpsBtn.disabled = true;
        setStatus('Εντοπισμός θέσης...', 'muted');
        navigator.geolocation.getCurrentPosition(function(pos) {
            gpsBtn.disabled = false;
            var acc = Math.round(pos.coords.accuracy || 0);
            goToPoint(pos.coords.latitude, pos.coords.longitude,
                'Η τοποθεσία σας' + (acc ? ' (ακρίβεια ~' + acc + ' μ.)' : '') + '.');
        }, function(err) {
            gpsBtn.disabled = false;
            var msg = err && err.code === 1 ? 'Δεν δόθηκε άδεια πρόσβασης στην τοποθεσία.'
                    : err && err.code === 3 ? 'Λήξη χρόνου εντοπισμού θέσης. Δοκιμάστε ξανά.'
                    : 'Η τοποθεσία σας δεν είναι διαθέσιμη.';
            setStatus(msg, 'warning');
        }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 });
    }

    // ---- confirm: fill link + coordinates (+ the address if «Τοποθεσία» is empty)
    function applyPicked(name) {
        var lat = fmt(picked.lat), lng = fmt(picked.lng);
        el('maps_link').value = 'https://www.google.com/maps?q=' + lat + ',' + lng;
        api.applyCoords({ lat: lat, lng: lng }, 'map');
        var loc = el('location');
        if (name && !loc.value.trim()) loc.value = name;
        ['maps_link', 'latitude', 'longitude', 'location'].forEach(function(id) {
            el(id).dispatchEvent(new Event('input', { bubbles: true }));
        });
        bootstrap.Modal.getOrCreateInstance(modalEl).hide();
    }

    function confirmPoint() {
        if (!picked) return;
        if (el('location').value.trim()) { applyPicked(''); return; }

        // «Τοποθεσία» is required and still empty: fetch the address of the pin.
        var original = confirmEl.innerHTML;
        confirmEl.disabled = true;
        confirmEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Διεύθυνση...';
        function done(name) {
            confirmEl.innerHTML = original;
            confirmEl.disabled = false;
            applyPicked(name);
        }
        getJson('geocode-address.php?lat=' + encodeURIComponent(picked.lat) + '&lng=' + encodeURIComponent(picked.lng))
            .then(function(data) { done(data.ok && data.short_name ? data.short_name : pickedName); })
            .catch(function() { done(pickedName); });
    }

    // ---- wiring -------------------------------------------------------------
    openBtn.addEventListener('click', function() {
        if (typeof L === 'undefined') {
            el('mapsParseStatus').innerHTML = '<small class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>' +
                'Ο χάρτης δεν φορτώθηκε. Ελέγξτε τη σύνδεσή σας και ανανεώστε τη σελίδα.</small>';
            return;
        }
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });

    modalEl.addEventListener('shown.bs.modal', function() {
        if (!map) initMap();
        map.invalidateSize();
        hideResults();
        searchEl.value = '';
        setStatus('Κλικ στον χάρτη για να βάλετε το σημείο· σύρετέ το για να το μετακινήσετε.', 'muted');

        var existing = currentFormPoint();
        if (existing) {
            map.setView([existing.lat, existing.lng], 16);
            setPoint(existing.lat, existing.lng);
        } else {
            clearPoint();
            map.setView(DEFAULT_VIEW.center, DEFAULT_VIEW.zoom);
        }
        // A touch screen would pop the keyboard over the map.
        if (window.matchMedia && window.matchMedia('(pointer: fine)').matches) searchEl.focus();
    });

    modalEl.addEventListener('hidden.bs.modal', function() {
        searchSeq++;
        hideResults();
    });

    el('mapPickerSearchBtn').addEventListener('click', runSearch);
    searchEl.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') { e.preventDefault(); runSearch(); }
    });
    searchEl.addEventListener('input', hideResults);
    modalEl.addEventListener('click', function(e) {
        if (!resultsEl.contains(e.target) && e.target !== searchEl) hideResults();
    });
    gpsBtn.addEventListener('click', useMyLocation);
    layerBtn.addEventListener('click', toggleLayer);
    confirmEl.addEventListener('click', confirmPoint);
}());
</script>

<!-- Summernote JS -->
<script src="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/summernote-bs5.min.js" integrity="sha384-VuY5PEOHfx/+RyPd+UmHCqDU8d9IM8bhIrXbbli+OpDD0A9G/YaovME4NwAzOyxt" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/summernote@0.8.20/dist/lang/summernote-el-GR.min.js" integrity="sha384-kK5iVyc0Cb94fn4ALwu+ZERH29vmL9zyDcrUDH2rS6I1wGCmajfDaCTbEtvU8y5c" crossorigin="anonymous"></script>

<!-- Date/Time Picker Modal -->
<div class="modal fade" id="datePickerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" style="max-width:480px">
        <div class="modal-content border-0 shadow-lg overflow-hidden">
            <!-- Gradient header -->
            <div class="modal-header border-0 text-white py-4 px-4"
                 style="background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%);">
                <div class="d-flex align-items-center gap-3">
                    <div class="rounded-circle d-flex align-items-center justify-content-center"
                         style="width:42px;height:42px;background:rgba(255,255,255,0.2);">
                        <i class="bi bi-calendar3 fs-5"></i>
                    </div>
                    <div>
                        <h5 class="modal-title mb-0 fw-bold" id="datePickerModalLabel">Επιλογή Ημερομηνίας &amp; Ώρας</h5>
                        <small class="opacity-75" id="datePickerModalSub">Κάντε κλικ για να επιλέξετε</small>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white ms-auto" data-bs-dismiss="modal"></button>
            </div>
            <!-- Body -->
            <div class="modal-body px-4 py-4" style="background:#f8f7ff;">
                <div class="row g-3">
                    <div class="col-7">
                        <label class="form-label text-muted small fw-semibold text-uppercase mb-2">
                            <i class="bi bi-calendar3 me-1"></i>Ημερομηνία
                        </label>
                        <input type="date" id="modalDatePart"
                               class="form-control form-control-lg text-center fw-semibold"
                               style="font-size:1.1rem; border:2px solid #e0ddff; border-radius:12px;
                                      background:#fff; color:#4f46e5; padding:14px 10px;
                                      box-shadow:0 2px 8px rgba(79,70,229,0.08); transition:border-color .2s,box-shadow .2s;"
                               onfocus="this.style.borderColor='#4f46e5';this.style.boxShadow='0 0 0 4px rgba(79,70,229,0.15)'"
                               onblur="this.style.borderColor='#e0ddff';this.style.boxShadow='0 2px 8px rgba(79,70,229,0.08)'">
                    </div>
                    <div class="col-5" id="modalTimeCol">
                        <label class="form-label text-muted small fw-semibold text-uppercase mb-2">
                            <i class="bi bi-clock me-1"></i>Ώρα
                        </label>
                        <input type="time" id="modalTimePart"
                               class="form-control form-control-lg text-center fw-semibold"
                               step="900"
                               style="font-size:1.1rem; border:2px solid #e0ddff; border-radius:12px;
                                      background:#fff; color:#4f46e5; padding:14px 10px;
                                      box-shadow:0 2px 8px rgba(79,70,229,0.08); transition:border-color .2s,box-shadow .2s;"
                               onfocus="this.style.borderColor='#4f46e5';this.style.boxShadow='0 0 0 4px rgba(79,70,229,0.15)'"
                               onblur="this.style.borderColor='#e0ddff';this.style.boxShadow='0 2px 8px rgba(79,70,229,0.08)'">
                    </div>
                </div>

                <!-- Duration section — shown only for Έναρξη -->
                <div id="durationSection" style="display:none;">
                    <hr class="my-3" style="border-color:#e0ddff;">
                    <label class="form-label text-muted small fw-semibold text-uppercase mb-2">
                        <i class="bi bi-hourglass-split me-1"></i>Διάρκεια αποστολής
                        <span class="text-muted fw-normal text-lowercase">(προαιρετικά — συμπληρώνει αυτόματα τη Λήξη)</span>
                    </label>
                    <!-- Quick-select pills -->
                    <div class="d-flex flex-wrap gap-2 mb-3" id="durationPills">
                        <?php foreach ([1,2,3,4,6,8,12,24] as $h): ?>
                        <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3 dp-pill"
                                data-hours="<?= $h ?>">
                            <?= $h ?>ώρ
                        </button>
                        <?php endforeach; ?>
                    </div>
                    <!-- Custom hours input -->
                    <div class="input-group input-group-sm" style="max-width:180px;">
                        <span class="input-group-text bg-white" style="border:2px solid #e0ddff; border-right:0; border-radius:10px 0 0 10px;">
                            <i class="bi bi-pencil text-muted"></i>
                        </span>
                        <input type="number" id="durationCustom" min="0.5" max="72" step="0.5"
                               class="form-control text-center fw-semibold"
                               style="border:2px solid #e0ddff; border-left:0; border-radius:0 10px 10px 0; color:#4f46e5;"
                               placeholder="π.χ. 4.5">
                        <span class="input-group-text bg-white ms-1 border-0 text-muted small">ώρες</span>
                    </div>
                </div>

                <div class="text-center mt-3">
                    <button type="button" class="btn btn-sm btn-link text-danger text-decoration-none p-0" id="clearDateBtn">
                        <i class="bi bi-x-circle me-1"></i>Καθαρισμός επιλογής
                    </button>
                </div>
            </div>
            <!-- Footer -->
            <div class="modal-footer border-0 px-4 pb-4 pt-0 gap-2" style="background:#f8f7ff;">
                <button type="button" class="btn btn-outline-secondary flex-fill py-2 rounded-3" data-bs-dismiss="modal">
                    Ακύρωση
                </button>
                <button type="button" class="btn flex-fill py-2 rounded-3 fw-semibold text-white" id="confirmDateBtn"
                        style="background: linear-gradient(135deg, #4f46e5 0%, #7c3aed 100%); border:none;">
                    <i class="bi bi-check-lg me-1"></i>Επιλογή
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// Pre-fill ISO values from PHP for edit mode
const _isoStart = <?= json_encode($startDateIso) ?>;
const _isoEnd   = <?= json_encode($endDateIso) ?>;
if (_isoStart && !document.getElementById('start_datetime').value) {
    document.getElementById('start_datetime').value = '';
}

window._dpField = null;
window._dpModal = null;
window._dpDateOnly = false;

function openRecurEndDateModal() {
    window._dpDateOnly = true;
    const currentVal = document.getElementById('recur_end_date').value; // Y-m-d
    document.getElementById('modalDatePart').value = currentVal || '';
    document.getElementById('modalTimePart').value = '00:00';
    document.getElementById('datePickerModalLabel').textContent = 'Τέλος Σειράς Αποστολών';
    document.getElementById('datePickerModalSub').textContent = 'Τελευταία ημερομηνία δημιουργίας';
    document.getElementById('durationSection').style.display = 'none';
    document.getElementById('modalTimeCol').style.display = 'none';
    if (!window._dpModal) window._dpModal = new bootstrap.Modal(document.getElementById('datePickerModal'));
    window._dpModal.show();
    document.getElementById('datePickerModal').addEventListener('shown.bs.modal', function focusIt() {
        document.getElementById('modalDatePart').focus();
        document.getElementById('datePickerModal').removeEventListener('shown.bs.modal', focusIt);
    });
}

function openDateModal(field) {
    window._dpDateOnly = false;
    document.getElementById('modalTimeCol').style.display = '';
    window._dpField = field;
    const hiddenId = field + '_datetime';
    const currentVal = document.getElementById(hiddenId).value;
    const isoVal = dmyToIso(currentVal); // yyyy-mm-ddTHH:ii
    document.getElementById('modalDatePart').value = isoVal ? isoVal.slice(0,10) : '';
    document.getElementById('modalTimePart').value = isoVal ? isoVal.slice(11,16) : '';
    document.getElementById('datePickerModalLabel').textContent =
        field === 'start' ? 'Ημερομηνία Έναρξης' : 'Ημερομηνία Λήξης';
    document.getElementById('datePickerModalSub').textContent =
        field === 'start' ? 'Πότε ξεκινά η αποστολή;' : 'Πότε λήγει η αποστολή;';
    // Show/hide duration section
    const durSection = document.getElementById('durationSection');
    durSection.style.display = field === 'start' ? '' : 'none';
    // Reset duration selection
    document.getElementById('durationCustom').value = '';
    document.querySelectorAll('.dp-pill').forEach(function(b) {
        b.classList.remove('btn-primary', 'text-white');
        b.classList.add('btn-outline-secondary');
    });
    if (!window._dpModal) window._dpModal = new bootstrap.Modal(document.getElementById('datePickerModal'));
    window._dpModal.show();
    document.getElementById('datePickerModal').addEventListener('shown.bs.modal', function focusIt() {
        document.getElementById('modalDatePart').focus();
        document.getElementById('datePickerModal').removeEventListener('shown.bs.modal', focusIt);
    });
}

// Duration pill click
document.getElementById('durationPills').addEventListener('click', function(e) {
    const btn = e.target.closest('.dp-pill');
    if (!btn) return;
    document.querySelectorAll('.dp-pill').forEach(function(b) {
        b.classList.remove('btn-primary', 'text-white');
        b.classList.add('btn-outline-secondary');
    });
    btn.classList.remove('btn-outline-secondary');
    btn.classList.add('btn-primary', 'text-white');
    document.getElementById('durationCustom').value = btn.dataset.hours;
});

// Custom input clears pill selection
document.getElementById('durationCustom').addEventListener('input', function() {
    document.querySelectorAll('.dp-pill').forEach(function(b) {
        b.classList.remove('btn-primary', 'text-white');
        b.classList.add('btn-outline-secondary');
    });
    // Re-highlight matching pill if value matches
    const v = parseFloat(this.value);
    document.querySelectorAll('.dp-pill').forEach(function(b) {
        if (parseFloat(b.dataset.hours) === v) {
            b.classList.remove('btn-outline-secondary');
            b.classList.add('btn-primary', 'text-white');
        }
    });
});

document.getElementById('confirmDateBtn').addEventListener('click', function() {
    const datePart = document.getElementById('modalDatePart').value; // yyyy-mm-dd
    if (window._dpDateOnly) {
        if (!datePart) return;
        document.getElementById('recur_end_date').value = datePart;
        const p = datePart.split('-');
        document.getElementById('recur_end_date_display').value = p[2] + '/' + p[1] + '/' + p[0];
        window._dpModal.hide();
        updateRecurPreview();
        return;
    }
    const timePart = document.getElementById('modalTimePart').value; // HH:ii
    if (!datePart || !timePart) { return; }
    const isoVal = datePart + 'T' + timePart;
    const dmy = isoToDmy(isoVal);
    document.getElementById(window._dpField + '_datetime').value = dmy;
    document.getElementById(window._dpField + '_datetime_display').value = dmy;
    // Auto-fill end datetime if duration is set and we're setting start
    if (window._dpField === 'start') {
        const hours = parseFloat(document.getElementById('durationCustom').value);
        if (hours > 0) {
            const startMs = new Date(isoVal).getTime();
            const endDate = new Date(startMs + hours * 3600 * 1000);
            const pad = n => String(n).padStart(2, '0');
            const endIso = endDate.getFullYear() + '-' + pad(endDate.getMonth()+1) + '-' + pad(endDate.getDate()) + 'T' + pad(endDate.getHours()) + ':' + pad(endDate.getMinutes());
            const endDmy = isoToDmy(endIso);
            document.getElementById('end_datetime').value = endDmy;
            document.getElementById('end_datetime_display').value = endDmy;
        }
    }
    window._dpModal.hide();
});

document.getElementById('clearDateBtn').addEventListener('click', function() {
    document.getElementById('modalDatePart').value = '';
    document.getElementById('modalTimePart').value = '';
    if (window._dpDateOnly) {
        document.getElementById('recur_end_date').value = '';
        document.getElementById('recur_end_date_display').value = '';
    } else {
        document.getElementById(window._dpField + '_datetime').value = '';
        document.getElementById(window._dpField + '_datetime_display').value = '';
    }
    window._dpModal.hide();
});

document.getElementById('modalTimePart').addEventListener('keydown', function(e) {
    if (e.key === 'Enter') { e.preventDefault(); document.getElementById('confirmDateBtn').click(); }
});

// Helpers: convert between d/m/Y H:i and Y-m-dTH:i
function dmyToIso(dmy) {
    if (!dmy) return '';
    // expected: dd/mm/yyyy hh:ii
    const m = dmy.match(/^(\d{2})\/(\d{2})\/(\d{4})\s(\d{2}):(\d{2})/);
    if (!m) return '';
    return m[3] + '-' + m[2] + '-' + m[1] + 'T' + m[4] + ':' + m[5];
}
function isoToDmy(iso) {
    if (!iso) return '';
    // expected: yyyy-mm-ddThh:ii
    const m = iso.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/);
    if (!m) return '';
    return m[3] + '/' + m[2] + '/' + m[1] + ' ' + m[4] + ':' + m[5];
}
</script>

<script>
$(document).ready(function() {
    $('.summernote-basic').summernote({
        height: 200,
        lang: 'el-GR',
        dialogsInBody: true,
        toolbar: [
            ['style', ['bold', 'italic', 'underline']],
            ['para', ['ul', 'ol', 'paragraph']],
            ['insert', ['link']],
            ['view', ['codeview']]
        ],

    });
});
</script>

<style>
/* ── Recurring Calendar ─────────────────────────── */
.recur-cal-wrap { display: flex; flex-wrap: wrap; gap: 20px; }
.recur-cal-month { min-width: 210px; }
.recur-cal-grid  { display: grid; grid-template-columns: repeat(7, 1fr); gap: 2px; }
.recur-cal-hdr   { text-align:center; font-size:.68rem; font-weight:600; color:#6c757d; padding:3px 1px; }
.recur-cal-day   { text-align:center; padding:5px 2px; font-size:.78rem; border-radius:5px; cursor:pointer; transition:background .15s; }
.recur-cal-day:hover         { background:#dbeafe; }
.recur-cal-day.selected      { background:#4f46e5; color:#fff; font-weight:600; }
.recur-cal-day.disabled      { color:#ccc; cursor:default; pointer-events:none; }
.recur-cal-day.today         { outline:2px solid #4f46e5; outline-offset:-2px; }
.recur-cal-month-header      { display:flex; justify-content:space-between; align-items:center; margin-bottom:6px; font-size:.85rem; font-weight:600; }
</style>

<?php
// Every function in this block belongs to the recurring-missions card, which
// the markup above renders only on a create page — so the whole block is
// gated the same way rather than null-guarding each element it touches. It
// used to run unconditionally, and the two bare addEventListener calls below
// threw on every edit page, killing the rest of the block silently from there
// down (updateRecurPreview, hidePreview and class RecurCalendar never got
// defined). Nothing on an edit page called them, so the only visible symptom
// was a console error — but anything appended here would have been dead code
// on edit pages with no warning.
if (!$isEdit):
?>
<script>
// ══ RECURRING MISSIONS JS ════════════════════════════════════════════════════

function toggleRecurring(on) {
    document.getElementById('recurringBody').style.display = on ? '' : 'none';
    if (on && window._recurCalInstance) window._recurCalInstance.render();
    if (on) updateRecurPreview();
    if (typeof toggleMissionNotify === 'function') toggleMissionNotify();
}

function switchRecurType(type) {
    document.getElementById('recurPanelWeekly').style.display   = type === 'weekly'      ? '' : 'none';
    document.getElementById('recurPanelRandom').style.display   = type === 'random_days' ? '' : 'none';
    document.getElementById('recurPanelInterval').style.display = type === 'interval'    ? '' : 'none';
    if (type === 'random_days') {
        if (!window._recurCalInstance) {
            window._recurCalInstance = new RecurCalendar('recurCalContainer', 'recur_random_dates');
        } else {
            window._recurCalInstance.render();
        }
    }
    updateRecurPreview();
}

// ── Weekday chips ───────────────────────────────────────────────────────────
function toggleWeekday(btn) {
    btn.classList.toggle('btn-primary');
    btn.classList.toggle('text-white');
    btn.classList.toggle('btn-outline-secondary');
    rebuildWeekdayInputs();
    updateRecurPreview();
}

function rebuildWeekdayInputs() {
    const wrap = document.getElementById('weekdayHiddenInputs');
    wrap.innerHTML = '';
    document.querySelectorAll('.wday-chip.btn-primary').forEach(function(b) {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = 'recur_weekdays[]';
        inp.value = b.dataset.day;
        wrap.appendChild(inp);
    });
}

// ── Count preview ────────────────────────────────────────────────────────────
document.getElementById('recur_end_date').addEventListener('change', updateRecurPreview);
document.getElementById('recurIntervalDays').addEventListener('change', updateRecurPreview);

function getSeriesStartDate() {
    const startVal = document.getElementById('start_datetime').value;
    if (!startVal) return null;
    const m = startVal.match(/^(\d{2})\/(\d{2})\/(\d{4})/);
    if (!m) return null;
    return new Date(parseInt(m[3]), parseInt(m[2])-1, parseInt(m[1]));
}

function updateRecurPreview() {
    const endDateVal = document.getElementById('recur_end_date').value;
    if (!endDateVal) { hidePreview(); return; }
    const endDate = new Date(endDateVal + 'T00:00:00');
    const startDate = getSeriesStartDate();
    if (!startDate || endDate < startDate) { hidePreview(); return; }

    const type = document.querySelector('input[name="recur_type"]:checked')?.value;
    let count = 0;

    if (type === 'weekly') {
        const selectedDays = Array.from(document.querySelectorAll('.wday-chip.btn-primary'))
                                  .map(b => parseInt(b.dataset.day));
        if (!selectedDays.length) { hidePreview(); return; }
        const cursor = new Date(startDate);
        while (cursor <= endDate) {
            const dow = cursor.getDay() === 0 ? 7 : cursor.getDay(); // ISO
            if (selectedDays.includes(dow)) count++;
            cursor.setDate(cursor.getDate() + 1);
            if (count > 100) break;
        }
    } else if (type === 'random_days') {
        const raw = document.getElementById('recur_random_dates').value;
        count = raw ? raw.split(',').filter(Boolean).length : 0;
    } else if (type === 'interval') {
        const n = parseInt(document.getElementById('recurIntervalDays').value) || 1;
        const cursor = new Date(startDate);
        while (cursor <= endDate) {
            count++;
            cursor.setDate(cursor.getDate() + n);
            if (count > 100) break;
        }
    }

    if (count === 0) { hidePreview(); return; }
    const alert = document.getElementById('recurPreviewAlert');
    alert.style.display = '';
    if (count > 100) {
        alert.className = 'alert alert-danger py-2 mb-0 mt-3';
        document.getElementById('recurPreviewText').textContent = 'Υπέρβαση ορίου: > 100 αποστολές. Μειώστε το εύρος.';
    } else {
        alert.className = 'alert alert-info py-2 mb-0 mt-3';
        document.getElementById('recurPreviewText').textContent = 'Θα δημιουργηθούν ' + count + ' αποστολές.';
    }
}

function hidePreview() {
    document.getElementById('recurPreviewAlert').style.display = 'none';
}

// ══ VANILLA JS CALENDAR ══════════════════════════════════════════════════════
class RecurCalendar {
    constructor(containerId, hiddenInputId) {
        this.container = document.getElementById(containerId);
        this.hidden    = document.getElementById(hiddenInputId);
        this.selected  = new Set(this.hidden.value ? this.hidden.value.split(',').filter(Boolean) : []);
        const now = new Date();
        this.year  = now.getFullYear();
        this.month = now.getMonth(); // 0-based
        this.render();
    }

    getStartLimit() {
        const d = getSeriesStartDate();
        return d;
    }

    getEndLimit() {
        const v = document.getElementById('recur_end_date').value;
        return v ? new Date(v + 'T00:00:00') : null;
    }

    renderMonth(year, month) {
        const startLimit = this.getStartLimit();
        const endLimit   = this.getEndLimit();
        const firstDay   = new Date(year, month, 1);
        const lastDay    = new Date(year, month + 1, 0);
        const monthNames = ['Ιανουάριος','Φεβρουάριος','Μάρτιος','Απρίλιος','Μάιος','Ιούνιος',
                            'Ιούλιος','Αύγουστος','Σεπτέμβριος','Οκτώβριος','Νοέμβριος','Δεκέμβριος'];
        const dayNames = ['Δε','Τρ','Τε','Πε','Πα','Σα','Κυ'];
        const today    = new Date(); today.setHours(0,0,0,0);
        const pad = n => String(n).padStart(2,'0');
        const self = this;

        let html = '<div class="recur-cal-month"><div class="recur-cal-month-header">';
        html += '<strong>' + monthNames[month] + ' ' + year + '</strong></div>';
        html += '<div class="recur-cal-grid">';
        dayNames.forEach(function(d) { html += '<div class="recur-cal-hdr">' + d + '</div>'; });

        // Leading blanks (Mon=0)
        let startDow = firstDay.getDay();
        startDow = startDow === 0 ? 6 : startDow - 1;
        for (let i = 0; i < startDow; i++) html += '<div></div>';

        for (let d = 1; d <= lastDay.getDate(); d++) {
            const dt  = new Date(year, month, d);
            const key = year + '-' + pad(month+1) + '-' + pad(d);
            const isToday    = dt.getTime() === today.getTime();
            const isPast     = (startLimit && dt < startLimit) || (endLimit && dt > endLimit);
            const isSelected = self.selected.has(key);
            let cls = 'recur-cal-day';
            if (isPast) cls += ' disabled';
            else if (isSelected) cls += ' selected';
            if (isToday) cls += ' today';
            const click = isPast ? '' : ' onclick="window._recurCalInstance.toggle(\'' + key + '\')"';
            html += '<div class="' + cls + '" data-date="' + key + '"' + click + '>' + d + '</div>';
        }
        html += '</div></div>';
        return html;
    }

    render() {
        let nm = this.month + 1, ny = this.year;
        if (nm > 11) { nm = 0; ny++; }

        let html = '<div class="recur-cal-wrap">';
        html += this.renderMonth(this.year, this.month);
        html += this.renderMonth(ny, nm);
        html += '</div>';
        html += '<div class="mt-2 d-flex gap-2 align-items-center flex-wrap">';
        html += '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="window._recurCalInstance.prevMonths()"><i class="bi bi-chevron-left"></i> Προηγ.</button>';
        html += '<button type="button" class="btn btn-sm btn-outline-secondary" onclick="window._recurCalInstance.nextMonths()">Επόμ. <i class="bi bi-chevron-right"></i></button>';
        if (this.selected.size > 0) {
            html += '<button type="button" class="btn btn-sm btn-outline-danger ms-1" onclick="window._recurCalInstance.clearAll()"><i class="bi bi-x-circle me-1"></i>Καθαρισμός</button>';
        }
        html += '<span class="ms-auto text-muted small">' + this.selected.size + ' επιλεγμένες</span>';
        html += '</div>';
        this.container.innerHTML = html;
        updateRecurPreview();
    }

    toggle(key) {
        if (this.selected.has(key)) this.selected.delete(key);
        else this.selected.add(key);
        this.hidden.value = Array.from(this.selected).sort().join(',');
        this.render();
    }

    clearAll() {
        this.selected.clear();
        this.hidden.value = '';
        this.render();
    }

    prevMonths() {
        this.month--;
        if (this.month < 0) { this.month = 11; this.year--; }
        this.render();
    }

    nextMonths() {
        this.month++;
        if (this.month > 11) { this.month = 0; this.year++; }
        this.render();
    }
}
</script>
<?php endif; ?>
<script>
(() => {
    const typeSelect = document.getElementById('mission_type_id');
    const showInOps = document.getElementById('show_in_ops');
    const isNewMission = <?= $isEdit ? 'false' : 'true' ?>;
    const defaultOperationalTypes = <?= json_encode($operationalDefaultTypeIds) ?>.map(String);
    if (typeSelect && showInOps && isNewMission) {
        typeSelect.addEventListener('change', () => {
            showInOps.checked = defaultOperationalTypes.includes(typeSelect.value);
        });
    }
})();
</script>
<?php include __DIR__ . '/includes/footer.php'; ?>
