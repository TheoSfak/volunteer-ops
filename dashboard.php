<?php
/**
 * VolunteerOps - Dashboard
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/subscription-iris.php';
require_once __DIR__ . '/includes/shift-swap-functions.php';
require_once __DIR__ . '/includes/footprint.php';
requireLogin();

$pageTitle = 'Πίνακας Ελέγχου';
$user = getCurrentUser();
$year = (int) get('year', date('Y'));
// Range strings allow MySQL to use the idx_missions_start index (YEAR() prevents index use)
$yearStart = $year . '-01-01';
$yearEnd   = ($year + 1) . '-01-01';
$currentMonth = date('Y-m');
$previousMonth = date('Y-m', strtotime('-1 month'));

if (isPost() && in_array(post('action'), ['prepare_iris_renewal', 'report_iris_payment'], true)) {
    verifyCsrf();
    $subscription = dbFetchOne("SELECT * FROM volunteer_subscriptions WHERE user_id = ? ORDER BY expiry_date DESC, id DESC LIMIT 1", [$user['id']]);
    try {
        if (post('action') === 'prepare_iris_renewal') {
            $request = subscriptionIrisPrepare((int)$user['id'], $subscription ?: [], (int)post('coverage_years', 1));
            logAudit('prepare_subscription_iris_renewal', 'subscription_iris_requests', (int)$request['id']);
            $_SESSION['open_iris_renewal_modal'] = 1;
            setFlash('success', 'Εμφανίστηκαν οι οδηγίες πληρωμής IRIS για ' . (int)$request['coverage_years'] . ' έτη.');
        } else {
            $request = subscriptionIrisReportPayment((int)$user['id'], $subscription ?: []);
            logAudit('report_subscription_iris_payment', 'subscription_iris_requests', (int)$request['id']);
            setFlash('success', 'Η ενημέρωση πληρωμής IRIS στάλθηκε στη διοίκηση.');
        }
    } catch (RuntimeException $e) {
        setFlash('error', $e->getMessage());
    }
    redirect('dashboard.php');
}

// Shift swap requests are answered straight from the dashboard card, so the
// volunteer never has to go hunting for them in "Οι Αιτήσεις μου" first. Same
// handlers as my-participations.php — see includes/shift-swap-functions.php.
if (isPost() && in_array(post('action'), ['respond_swap', 'cancel_swap'], true)) {
    verifyCsrf();
    $result = post('action') === 'respond_swap'
        ? shiftSwapRespond((int) post('swap_id'), $user, (string) post('response'))
        : shiftSwapCancel((int) post('swap_id'), (int) $user['id']);
    setFlash($result['level'], $result['message']);
    redirect('dashboard.php');
}

// Τελική έγκριση/απόρριψη διαχειριστή — ίδιος κώδικας με shift-view.php.
// isAdmin() είναι ο ίδιος έλεγχος που κάνει και το $canManage εκεί.
if (isPost() && in_array(post('action'), ['approve_swap', 'reject_swap'], true)) {
    verifyCsrf();
    if (!isAdmin()) {
        setFlash('error', 'Δεν έχετε δικαίωμα για αυτή την ενέργεια.');
        redirect('dashboard.php');
    }
    $result = post('action') === 'approve_swap'
        ? shiftSwapAdminApprove((int) post('swap_id'), $user)
        : shiftSwapAdminReject((int) post('swap_id'), $user);
    setFlash($result['level'], $result['message']);
    redirect('dashboard.php');
}

if (isPost() && post('action') === 'bulk_complete_overdue') {
    verifyCsrf();
    requirePermission('missions_manage');

    $selectedMissionIds = normalizePositiveIntIds(post('mission_ids', []));
    $markAttendance = post('mark_attendance') ? true : false;
    $awardPoints = post('award_points') ? true : false;
    $completeMissions = post('complete_missions') ? true : false;

    if (empty($selectedMissionIds)) {
        setFlash('warning', 'Επιλέξτε τουλάχιστον μία εκκρεμή αποστολή.');
        redirect('dashboard.php');
    }

    $placeholders = implode(',', array_fill(0, count($selectedMissionIds), '?'));
    $bulkParams = $selectedMissionIds;
    $bulkParams[] = STATUS_OPEN;
    $bulkParams[] = STATUS_CLOSED;
    $deptSql = '';
    if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $user['department_id']) {
        $deptSql = ' AND m.department_id = ?';
        $bulkParams[] = $user['department_id'];
    } elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $deptSql = ' AND m.branch_id = ?';
        $bulkParams[] = $user['warehouse_id'];
    }

    $bulkMissions = dbFetchAll(
        "SELECT m.id, m.title, m.status
         FROM missions m
         WHERE m.id IN ($placeholders)
           AND m.status IN (?, ?)
           AND m.end_datetime < NOW()
           AND m.deleted_at IS NULL
           $deptSql",
        $bulkParams
    );

    if (empty($bulkMissions)) {
        setFlash('warning', 'Δεν βρέθηκαν έγκυρες εκκρεμείς αποστολές για μαζική ενέργεια.');
        redirect('dashboard.php');
    }

    $attendanceRows = 0;
    $pointsRows = 0;
    $completedRows = 0;
    $newlyEligibleForDebriefMissionIds = [];
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach ($bulkMissions as $bulkMission) {
            $missionId = (int)$bulkMission['id'];

            if ($markAttendance) {
                $attendanceRows += dbExecute(
                    "UPDATE participation_requests pr
                     JOIN shifts s ON s.id = pr.shift_id
                     SET pr.attended = 1,
                         pr.actual_hours = COALESCE(pr.actual_hours, ROUND(TIMESTAMPDIFF(MINUTE, s.start_time, s.end_time) / 60, 2)),
                         pr.actual_start_time = COALESCE(pr.actual_start_time, TIME(s.start_time)),
                         pr.actual_end_time = COALESCE(pr.actual_end_time, TIME(s.end_time)),
                         pr.attendance_confirmed_at = NOW(),
                         pr.attendance_confirmed_by = ?,
                         pr.updated_at = NOW()
                     WHERE s.mission_id = ?
                       AND pr.status = ?",
                    [$user['id'], $missionId, PARTICIPATION_APPROVED]
                );
                logAudit('bulk_mark_attendance', 'missions', $missionId);
            }

            if ($awardPoints && getSetting('points_enabled', '1') === '1') {
                $toAward = dbFetchAll(
                    "SELECT pr.id, pr.volunteer_id, pr.actual_hours, s.id AS shift_id, s.start_time, s.end_time
                     FROM participation_requests pr
                     JOIN shifts s ON s.id = pr.shift_id
                     WHERE s.mission_id = ?
                       AND pr.status = ?
                       AND pr.attended = 1
                       AND pr.points_awarded = 0
                       AND pr.is_training = 0",
                    [$missionId, PARTICIPATION_APPROVED]
                );

                foreach ($toAward as $pr) {
                    $hours = (float)($pr['actual_hours'] ?? 0);
                    if ($hours <= 0) {
                        $start = new DateTime($pr['start_time']);
                        $end = new DateTime($pr['end_time']);
                        $hours = max(0, ($end->getTimestamp() - $start->getTimestamp()) / 3600);
                    }
                    $points = (int)round($hours * POINTS_PER_HOUR);

                    dbInsert(
                        "INSERT INTO volunteer_points (user_id, points, reason, description, pointable_type, pointable_id, created_at)
                         VALUES (?, ?, ?, ?, ?, ?, NOW())",
                        [$pr['volunteer_id'], $points, 'SHIFT_COMPLETED', 'Βάρδια: ' . $bulkMission['title'], 'App\\Models\\Shift', $pr['shift_id']]
                    );
                    dbExecute(
                        "UPDATE users SET total_points = total_points + ?, monthly_points = monthly_points + ? WHERE id = ?",
                        [$points, $points, $pr['volunteer_id']]
                    );
                    dbExecute("UPDATE participation_requests SET points_awarded = 1, updated_at = NOW() WHERE id = ?", [$pr['id']]);
                    $pointsRows++;
                }
                logAudit('bulk_award_points', 'missions', $missionId, null, ['awarded' => count($toAward)]);
            }

            if ($completeMissions) {
                dbExecute(
                    "UPDATE missions SET status = ?, updated_at = NOW() WHERE id = ?",
                    [STATUS_COMPLETED, $missionId]
                );
                logAudit('bulk_complete_overdue', 'missions', $missionId, null, ['old_status' => $bulkMission['status']]);
                $completedRows++;
                // Only missions jumping straight OPEN->COMPLETED are newly
                // entering the debrief-eligible set here — a mission that was
                // already CLOSED was already notified when it became CLOSED.
                if ($bulkMission['status'] === STATUS_OPEN) {
                    $newlyEligibleForDebriefMissionIds[] = $missionId;
                }
            }
        }

        $pdo->commit();
    } catch (Exception $e) {
        $pdo->rollBack();
        setFlash('error', 'Η μαζική ενέργεια απέτυχε: ' . $e->getMessage());
        redirect('dashboard.php');
    }

    // Notify only after the transaction commits, so a mid-batch failure can
    // never send a notification for a row that ended up rolled back.
    foreach ($newlyEligibleForDebriefMissionIds as $eligibleMissionId) {
        notifyGuestsMissionDebriefEligible($eligibleMissionId);
    }

    setFlash(
        'success',
        'Μαζική ενέργεια ολοκληρώθηκε: ' .
        count($bulkMissions) . ' αποστολές επεξεργάστηκαν, ' .
        $attendanceRows . ' παρουσίες ενημερώθηκαν, ' .
        $pointsRows . ' απονομές πόντων, ' .
        $completedRows . ' αποστολές ολοκληρώθηκαν.'
    );
    redirect('dashboard.php');
}

// Get statistics based on role
if (isAdmin()) {
    // Admin statistics
    $departmentFilter = 'AND m.is_training = 0';
    $params = [];

    if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $user['department_id']) {
        $departmentFilter = 'AND m.department_id = ? AND m.is_training = 0';
        $params = [$user['department_id']];
    } elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $departmentFilter = 'AND m.branch_id = ? AND m.is_training = 0';
        $params = [$user['warehouse_id']];
    }

    // User-level department/branch scoping for the new admin widgets below —
    // same column convention volunteers.php uses for u.department_id / u.warehouse_id.
    $userDeptFilter = '';
    $userDeptParams = [];
    if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $user['department_id']) {
        $userDeptFilter = ' AND u.department_id = ?';
        $userDeptParams = [$user['department_id']];
    } elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $userDeptFilter = ' AND u.warehouse_id = ?';
        $userDeptParams = [$user['warehouse_id']];
    }

    // Department breakdown (Ανά Τμήμα widget) — SYSTEM_ADMIN only; department/
    // branch admins already see only their own department everywhere else.
    $departmentBreakdown = [];
    if ($user['role'] === ROLE_SYSTEM_ADMIN) {
        $departmentBreakdown = dbFetchAll(
            "SELECT d.name,
                    COALESCE(SUM(CASE WHEN m.id IS NOT NULL AND s.start_time >= ? AND s.start_time < ? THEN pr.actual_hours ELSE 0 END), 0) AS hours
             FROM departments d
             LEFT JOIN users u ON u.department_id = d.id AND u.deleted_at IS NULL
             LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
             LEFT JOIN shifts s ON s.id = pr.shift_id
             LEFT JOIN missions m ON m.id = s.mission_id AND m.deleted_at IS NULL
             WHERE d.is_active = 1
             GROUP BY d.id, d.name
             ORDER BY hours DESC",
            [$yearStart, $yearEnd]
        );
    }

    // Subscriptions expiring within 30 days or already expired (Συνδρομές widget).
    $subscriptionsExpiring = dbFetchAll(
        "SELECT u.id, u.name, vs.expiry_date
         FROM users u
         JOIN volunteer_subscriptions vs ON vs.id = (
             SELECT vs2.id FROM volunteer_subscriptions vs2
             WHERE vs2.user_id = u.id ORDER BY vs2.expiry_date DESC, vs2.id DESC LIMIT 1
         )
         WHERE u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0 AND u.is_mission_visitor = 0
           AND vs.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
           $userDeptFilter
         ORDER BY vs.expiry_date ASC
         LIMIT 8",
        $userDeptParams
    );
    $subscriptionsExpiringTotal = (int) dbFetchValue(
        "SELECT COUNT(*)
         FROM users u
         JOIN volunteer_subscriptions vs ON vs.id = (
             SELECT vs2.id FROM volunteer_subscriptions vs2
             WHERE vs2.user_id = u.id ORDER BY vs2.expiry_date DESC, vs2.id DESC LIMIT 1
         )
         WHERE u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0 AND u.is_mission_visitor = 0
           AND vs.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
           $userDeptFilter",
        $userDeptParams
    );

    // Πίσω στα Προαπαιτούμενα: who is below this year's attendance goal, and
    // which trainee rescuers are below the Τ.Ε.Π. hours goal. Same settings
    // and bucket thresholds the per-volunteer progress bars already use
    // further down this file (volunteer branch) — this is their admin rollup.
    // Calendar-year attendance only counts for regular (non-trainee) rescuers:
    // a trainee's own prerequisite window is their school year (cohort), which
    // straddles two calendar years, so they must not show up here as "behind".
    $currentYear = (int) date('Y');
    $attendanceGoal = (int) getSetting('prereq_attendance_goal', '10');
    $tepGoal = (int) getSetting('prereq_tep_hours_goal', '40');

    $prereqAttendanceLaggards = [];
    $prereqAttendanceTotal = 0;
    $attTypeIds = $attendanceGoal > 0 ? getAttendanceMissionTypeIds() : [];
    // Goal is on but no mission types are configured: nobody was checked, so the widget must not claim "everyone meets the goal".
    $attendanceMisconfigured = $attendanceGoal > 0 && empty($attTypeIds);
    // An empty mission-type list would render `IN ()` (SQL syntax error) on every admin dashboard load, so skip the query.
    if ($attendanceGoal > 0 && !empty($attTypeIds)) {
        $attPlaceholders = implode(',', array_fill(0, count($attTypeIds), '?'));
        $prereqAttendanceLaggards = dbFetchAll(
            "SELECT u.id, u.name, COUNT(DISTINCT m.id) AS attended
             FROM users u
             LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
             LEFT JOIN shifts s ON s.id = pr.shift_id
             LEFT JOIN missions m ON m.id = s.mission_id AND YEAR(m.start_datetime) = ? AND COALESCE(pr.override_mission_type_id, m.mission_type_id) IN ($attPlaceholders)
             WHERE u.role = ? AND u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0
               AND (u.volunteer_type IS NULL OR u.volunteer_type != ?)
               $userDeptFilter
             GROUP BY u.id, u.name
             HAVING attended < ?
             ORDER BY attended ASC, u.name ASC",
            array_merge([$currentYear], $attTypeIds, [ROLE_VOLUNTEER, VTYPE_TRAINEE], $userDeptParams, [$attendanceGoal])
        );
        // Full count for the header badge ("N behind"); only the first 8 rows are rendered.
        $prereqAttendanceTotal = count($prereqAttendanceLaggards);
        $prereqAttendanceLaggards = array_slice($prereqAttendanceLaggards, 0, 8);
    }

    $prereqTepLaggards = [];
    $prereqTepTotal = 0;
    if ($tepGoal > 0) {
        $prereqTepLaggards = dbFetchAll(
            "SELECT u.id, u.name,
                    COALESCE(SUM(CASE WHEN COALESCE(pr.override_mission_type_id, m.mission_type_id) = ? THEN COALESCE(pr.actual_hours, TIMESTAMPDIFF(HOUR, s.start_time, s.end_time)) ELSE 0 END), 0) AS hours
             FROM users u
             LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.status = ? AND pr.attended = 1 AND pr.is_training = 0
             LEFT JOIN shifts s ON s.id = pr.shift_id
             LEFT JOIN missions m ON m.id = s.mission_id
             WHERE u.role = ? AND u.volunteer_type = ? AND u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0
               $userDeptFilter
             GROUP BY u.id, u.name
             HAVING hours < ?
             ORDER BY hours ASC, u.name ASC",
            array_merge([getTepMissionTypeId(), PARTICIPATION_APPROVED, ROLE_VOLUNTEER, VTYPE_TRAINEE], $userDeptParams, [$tepGoal])
        );
        $prereqTepTotal = count($prereqTepLaggards);
        $prereqTepLaggards = array_slice($prereqTepLaggards, 0, 8);
    }

    // Νέα Μέλη & Onboarding — two literal day-window constants (no new
    // setting, per the design spec): 30 days = "recent", 14 days = "still
    // settling in, not yet worth a follow-up". The two lists are independent
    // queries on purpose: a member registered 15-30 days ago with no
    // attendance can appear in both (intentional overlap, no dedupe).
    $newMembersThreshold = date('Y-m-d H:i:s', strtotime('-30 days'));
    $stuckThreshold = date('Y-m-d H:i:s', strtotime('-14 days'));
    $recentMembers = dbFetchAll(
        "SELECT u.id, u.name, u.created_at,
                EXISTS(SELECT 1 FROM participation_requests pr WHERE pr.volunteer_id = u.id AND pr.attended = 1) AS has_attended
         FROM users u
         WHERE u.role = ? AND u.deleted_at IS NULL AND u.is_external = 0
           AND u.created_at >= ?
           $userDeptFilter
         ORDER BY u.created_at DESC
         LIMIT 8",
        array_merge([ROLE_VOLUNTEER, $newMembersThreshold], $userDeptParams)
    );
    $stuckMembers = dbFetchAll(
        "SELECT u.id, u.name, u.created_at
         FROM users u
         WHERE u.role = ? AND u.deleted_at IS NULL AND u.is_external = 0 AND u.is_active = 1
           AND u.created_at < ?
           AND NOT EXISTS(SELECT 1 FROM participation_requests pr WHERE pr.volunteer_id = u.id AND pr.attended = 1)
           $userDeptFilter
         ORDER BY u.created_at DESC
         LIMIT 8",
        array_merge([ROLE_VOLUNTEER, $stuckThreshold], $userDeptParams)
    );

    $stats = [
        'missions_total' => dbFetchValue(
            "SELECT COUNT(*) FROM missions m WHERE start_datetime >= ? AND start_datetime < ? AND m.deleted_at IS NULL AND m.status != ? $departmentFilter",
            array_merge([$yearStart, $yearEnd, STATUS_DRAFT], $params)
        ),
        'missions_open' => dbFetchValue(
            "SELECT COUNT(*) FROM missions m WHERE status = ? AND start_datetime >= ? AND start_datetime < ? AND m.deleted_at IS NULL $departmentFilter",
            array_merge([STATUS_OPEN, $yearStart, $yearEnd], $params)
        ),
        'missions_completed' => dbFetchValue(
            "SELECT COUNT(*) FROM missions m WHERE status = ? AND start_datetime >= ? AND start_datetime < ? AND m.deleted_at IS NULL $departmentFilter",
            array_merge([STATUS_COMPLETED, $yearStart, $yearEnd], $params)
        ),
        'volunteers_total' => dbFetchValue(
            "SELECT COUNT(*) FROM users WHERE role = ? AND deleted_at IS NULL",
            [ROLE_VOLUNTEER]
        ),
        'volunteers_active' => dbFetchValue(
            "SELECT COUNT(*) FROM users WHERE role = ? AND is_active = 1 AND deleted_at IS NULL",
            [ROLE_VOLUNTEER]
        ),
        'pending_requests' => dbFetchValue(
            "SELECT COUNT(*) FROM participation_requests pr 
             JOIN shifts s ON pr.shift_id = s.id 
             JOIN missions m ON s.mission_id = m.id 
             WHERE pr.status = ? AND m.deleted_at IS NULL $departmentFilter",
            array_merge([PARTICIPATION_PENDING], $params)
        ),
        'total_hours_this_month' => dbFetchValue(
            "SELECT COALESCE(SUM(pr.actual_hours), 0) FROM participation_requests pr
             JOIN shifts s ON pr.shift_id = s.id
             JOIN missions m ON s.mission_id = m.id
             WHERE pr.attended = 1 AND s.start_time >= ? AND s.start_time < ? + INTERVAL 1 MONTH AND m.deleted_at IS NULL $departmentFilter",
            array_merge([$currentMonth . '-01', $currentMonth . '-01'], $params)
        ),
        'total_hours_last_month' => dbFetchValue(
            "SELECT COALESCE(SUM(pr.actual_hours), 0) FROM participation_requests pr
             JOIN shifts s ON pr.shift_id = s.id
             JOIN missions m ON s.mission_id = m.id
             WHERE pr.attended = 1 AND s.start_time >= ? AND s.start_time < ? + INTERVAL 1 MONTH AND m.deleted_at IS NULL $departmentFilter",
            array_merge([$previousMonth . '-01', $previousMonth . '-01'], $params)
        ),
        'active_volunteers_this_month' => dbFetchValue(
            "SELECT COUNT(DISTINCT pr.volunteer_id) FROM participation_requests pr
             JOIN shifts s ON pr.shift_id = s.id
             JOIN missions m ON s.mission_id = m.id
             WHERE pr.attended = 1 AND s.start_time >= ? AND s.start_time < ? + INTERVAL 1 MONTH AND m.deleted_at IS NULL $departmentFilter",
            array_merge([$currentMonth . '-01', $currentMonth . '-01'], $params)
        ),
    ];
    
    // Calculate completion rate
    $completedThisMonth = dbFetchValue(
        "SELECT COUNT(*) FROM missions m 
         WHERE status = ? AND m.start_datetime >= ? AND m.start_datetime < ? + INTERVAL 1 MONTH AND m.deleted_at IS NULL $departmentFilter",
        array_merge([STATUS_COMPLETED, $currentMonth . '-01', $currentMonth . '-01'], $params)
    );
    $totalThisMonth = dbFetchValue(
        "SELECT COUNT(*) FROM missions m 
         WHERE m.start_datetime >= ? AND m.start_datetime < ? + INTERVAL 1 MONTH AND status != ? AND m.deleted_at IS NULL $departmentFilter",
        array_merge([$currentMonth . '-01', $currentMonth . '-01', STATUS_DRAFT], $params)
    );
    $stats['completion_rate'] = $totalThisMonth > 0 ? round(($completedThisMonth / $totalThisMonth) * 100) : 0;
    
    // Get monthly stats for chart (last 6 months) — 2 queries instead of 18
    $sixMonthsAgo = date('Y-m-01', strtotime('-5 months'));
    $nextMonth    = date('Y-m-01', strtotime('+1 month'));

    $missionRows = dbFetchAll(
        "SELECT DATE_FORMAT(start_datetime, '%Y-%m') as month, COUNT(*) as missions
         FROM missions m
         WHERE start_datetime >= ? AND start_datetime < ? AND m.deleted_at IS NULL AND m.status != ? $departmentFilter
         GROUP BY DATE_FORMAT(start_datetime, '%Y-%m')",
        array_merge([$sixMonthsAgo, $nextMonth, STATUS_DRAFT], $params)
    );
    $missionsMap = array_column($missionRows, 'missions', 'month');

    $prRows = dbFetchAll(
        "SELECT DATE_FORMAT(s.start_time, '%Y-%m') as month,
                COUNT(DISTINCT pr.volunteer_id) as volunteers,
                COALESCE(SUM(pr.actual_hours), 0) as hours
         FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON s.mission_id = m.id
         WHERE pr.attended = 1 AND s.start_time >= ? AND s.start_time < ? AND m.deleted_at IS NULL $departmentFilter
         GROUP BY DATE_FORMAT(s.start_time, '%Y-%m')",
        array_merge([$sixMonthsAgo, $nextMonth], $params)
    );
    $volunteersMap = array_column($prRows, 'volunteers', 'month');
    $hoursMap      = array_column($prRows, 'hours', 'month');

    $monthlyStats = [];
    for ($i = 5; $i >= 0; $i--) {
        $month = date('Y-m', strtotime("-$i months"));
        $monthlyStats[] = [
            'month'      => date('M Y', strtotime("-$i months")),
            'missions'   => (int)($missionsMap[$month]   ?? 0),
            'volunteers' => (int)($volunteersMap[$month] ?? 0),
            'hours'      => (float)($hoursMap[$month]    ?? 0),
        ];
    }

    // Ranked by volunteering hours, like the municipality report's volunteer
    // list — see hoursRankTop(). The rank card below uses the same board.
    $topVolunteers = hoursRankTop(5);
    
    // Recent missions
    $recentMissions = dbFetchAll(
        "SELECT m.*, d.name as department_name,
                COUNT(sh.id) as shift_count
         FROM missions m
         LEFT JOIN departments d ON m.department_id = d.id
         LEFT JOIN shifts sh ON sh.mission_id = m.id
         WHERE m.deleted_at IS NULL 
           AND m.title NOT LIKE '%test%'
           AND m.title NOT LIKE '%δοκιμ%'
           AND m.title NOT LIKE '%δοκή%'
           $departmentFilter
         GROUP BY m.id
         ORDER BY m.created_at DESC
         LIMIT 5",
        $params
    );
    
    // Pending participation requests
    
    // Overdue missions (past end date but still OPEN or CLOSED)
    $overdueMissions = dbFetchAll(
        "SELECT m.*, d.name as department_name,
                (SELECT COUNT(*) FROM shifts s WHERE s.mission_id = m.id) AS shift_count,
                (SELECT COALESCE(SUM(s.max_volunteers), 0) FROM shifts s WHERE s.mission_id = m.id) AS capacity_total,
                (SELECT COUNT(*)
                 FROM participation_requests pr
                 JOIN shifts s ON s.id = pr.shift_id
                 WHERE s.mission_id = m.id AND pr.status = ?) AS approved_count,
                (SELECT COUNT(*)
                 FROM participation_requests pr
                 JOIN shifts s ON s.id = pr.shift_id
                 WHERE s.mission_id = m.id AND pr.status = ? AND pr.attended = 1) AS attended_count,
                (SELECT COUNT(*)
                 FROM participation_requests pr
                 JOIN shifts s ON s.id = pr.shift_id
                 WHERE s.mission_id = m.id AND pr.status = ? AND pr.attendance_confirmed_at IS NULL) AS unconfirmed_count
         FROM missions m
         LEFT JOIN departments d ON m.department_id = d.id
         WHERE m.status IN (?,?)
           AND m.end_datetime < NOW()
           AND m.deleted_at IS NULL
           $departmentFilter
         ORDER BY m.end_datetime ASC",
        array_merge([PARTICIPATION_APPROVED, PARTICIPATION_APPROVED, PARTICIPATION_APPROVED, STATUS_OPEN, STATUS_CLOSED], $params)
    );
    
    $pendingRequests = dbFetchAll(
        "SELECT pr.*, u.name as volunteer_name, s.start_time, s.end_time, s.max_volunteers, m.title as mission_title,
                (SELECT COUNT(*) FROM participation_requests ap WHERE ap.shift_id = s.id AND ap.status = ?) AS shift_approved_count
         FROM participation_requests pr
         JOIN users u ON pr.volunteer_id = u.id
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON s.mission_id = m.id
         WHERE pr.status = ? $departmentFilter
         ORDER BY pr.created_at DESC
         LIMIT 10",
        array_merge([PARTICIPATION_APPROVED, PARTICIPATION_PENDING], $params)
    );
} else {
    // Volunteer statistics
    $dashboardSubscription = dbFetchOne(
        "SELECT * FROM volunteer_subscriptions WHERE user_id = ? ORDER BY expiry_date DESC, id DESC LIMIT 1",
        [$user['id']]
    );
    $stats = [
        'my_shifts' => dbFetchValue(
            "SELECT COUNT(*) FROM participation_requests WHERE volunteer_id = ? AND status = ? AND is_training = 0",
            [$user['id'], PARTICIPATION_APPROVED]
        ),
        'pending_requests' => dbFetchValue(
            "SELECT COUNT(*) FROM participation_requests WHERE volunteer_id = ? AND status = ?",
            [$user['id'], PARTICIPATION_PENDING]
        ),
        'total_hours' => dbFetchValue(
            "SELECT COALESCE(SUM(
                CASE WHEN pr.actual_hours IS NOT NULL THEN pr.actual_hours
                ELSE TIMESTAMPDIFF(HOUR, s.start_time, s.end_time) END
            ), 0)
            FROM participation_requests pr
            JOIN shifts s ON pr.shift_id = s.id
            WHERE pr.volunteer_id = ? AND pr.status = ? AND pr.attended = 1 AND pr.is_training = 0",
            [$user['id'], PARTICIPATION_APPROVED]
        ),
        'total_points' => $user['total_points'] ?? 0,
    ];

    // My upcoming shifts
    $myShifts = dbFetchAll(
        "SELECT s.*, m.title as mission_title, m.is_training, m.location, pr.status as participation_status
         FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON s.mission_id = m.id
         WHERE pr.volunteer_id = ? AND pr.status = ? AND s.start_time >= NOW()
         ORDER BY s.start_time ASC
         LIMIT 5",
        [$user['id'], PARTICIPATION_APPROVED]
    );

    // Available missions to join (TEP hidden from non-trainees)
    $availMissionsWhere = "m.status = ? AND m.end_datetime >= NOW() AND m.deleted_at IS NULL";
    $availMissionsParams = [STATUS_OPEN];
    if (!canSeeTep()) {
        $availMissionsWhere .= " AND (m.mission_type_id != ? OR m.responsible_user_id = ?)";
        $availMissionsParams[] = getTepMissionTypeId();
        $availMissionsParams[] = $user['id'];
    }
    $availableMissions = dbFetchAll(
        "SELECT m.*, d.name as department_name,
                COUNT(sh.id) as shift_count
         FROM missions m
         LEFT JOIN departments d ON m.department_id = d.id
         LEFT JOIN shifts sh ON sh.mission_id = m.id
         WHERE {$availMissionsWhere}
         GROUP BY m.id
         ORDER BY m.start_datetime ASC, m.id ASC
         LIMIT 5",
        $availMissionsParams
    );

    // Annual attendance progress (only Υγειονομική + Διασωστική count)
    $currentYear = date('Y');
    $attTypeIds = getAttendanceMissionTypeIds();
    $attPlaceholders = implode(',', array_fill(0, count($attTypeIds), '?'));
    $missionAttendance = (int) dbFetchValue(
        "SELECT COUNT(DISTINCT m.id)
         FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON s.mission_id = m.id
         WHERE pr.volunteer_id = ? AND pr.attended = 1 AND pr.is_training = 0
         AND YEAR(m.start_datetime) = ?
         AND m.mission_type_id IN ($attPlaceholders)",
        array_merge([$user['id'], $currentYear], $attTypeIds)
    );
    $attendanceGoal = (int) getSetting('prereq_attendance_goal', '10');
    $attendancePct = $attendanceGoal > 0 ? min(100, round(($missionAttendance / $attendanceGoal) * 100)) : 0;
    $attendanceColor = $missionAttendance >= $attendanceGoal ? 'success' : ($missionAttendance >= 7 ? 'info' : ($missionAttendance >= 4 ? 'warning' : 'danger'));

    // Τ.Ε.Π. hours progress (only for trainees)
    $tepHours = 0;
    $tepGoal = (int) getSetting('prereq_tep_hours_goal', '40');
    $tepPct = 0;
    $tepColor = 'danger';
    if (isTraineeRescuer()) {
        $tepHours = (float) dbFetchValue(
            "SELECT COALESCE(SUM(
                CASE WHEN pr.actual_hours IS NOT NULL THEN pr.actual_hours
                ELSE TIMESTAMPDIFF(HOUR, s.start_time, s.end_time) END
            ), 0)
            FROM participation_requests pr
            JOIN shifts s ON pr.shift_id = s.id
            JOIN missions m ON s.mission_id = m.id
            WHERE pr.volunteer_id = ? AND pr.status = ? AND pr.attended = 1 AND pr.is_training = 0
              AND m.mission_type_id = ?",
            [$user['id'], PARTICIPATION_APPROVED, getTepMissionTypeId()]
        );
        $tepPct = $tepGoal > 0 ? min(100, round(($tepHours / $tepGoal) * 100)) : 0;
        $tepColor = $tepHours >= $tepGoal ? 'success' : ($tepHours >= 25 ? 'info' : ($tepHours >= 10 ? 'warning' : 'danger'));
    }

    // Rank by volunteering hours — the measure the municipality report ranks by.
    // Null until the user has an attended participation. See hoursRankPosition().
    $hoursPosition = hoursRankPosition((int) $user['id']);
    $volunteerStreak = volunteerAttendanceStreak((int) $user['id']);
    $leaderboardRank = $hoursPosition['rank'] ?? 0;
    $leaderboardTotal = $hoursPosition['total'] ?? 0;
    $leaderboardHours = $hoursPosition['hours'] ?? 0.0;

    // Recent achievements & next to earn
    $recentAchievements = [];
    $nextAchievement = null;
    if (getSetting('achievements_enabled', '1') === '1') {
        $recentAchievements = dbFetchAll(
            "SELECT a.*, ua.earned_at FROM achievements a
             JOIN user_achievements ua ON a.id = ua.achievement_id
             WHERE ua.user_id = ?
             ORDER BY ua.earned_at DESC LIMIT 2",
            [$user['id']]
        );
        $nextAchievement = dbFetchOne(
            "SELECT * FROM achievements
             WHERE is_active = 1
               AND id NOT IN (SELECT achievement_id FROM user_achievements WHERE user_id = ?)
               AND required_points > 0
             ORDER BY required_points ASC LIMIT 1",
            [$user['id']]
        );
    }

    // Missions this user is personally responsible for whose time window has
    // passed but that are still not COMPLETED. Volunteer-side mirror of the
    // admin "Εκκρεμείς Αποστολές" alert — the responsible user can already
    // close, mark attendance and file the debrief, so they need the reminder.
    $myOverdueMissions = dbFetchAll(
        "SELECT m.id, m.title, m.status, m.end_datetime, m.is_training, d.name AS department_name,
                (SELECT COUNT(*) FROM shifts s WHERE s.mission_id = m.id) AS shift_count,
                (SELECT COALESCE(SUM(s.max_volunteers), 0) FROM shifts s WHERE s.mission_id = m.id) AS capacity_total,
                (SELECT COUNT(*)
                 FROM participation_requests pr
                 JOIN shifts s ON s.id = pr.shift_id
                 WHERE s.mission_id = m.id AND pr.status = ?) AS approved_count,
                (SELECT COUNT(*)
                 FROM participation_requests pr
                 JOIN shifts s ON s.id = pr.shift_id
                 WHERE s.mission_id = m.id AND pr.status = ? AND pr.attended = 1) AS attended_count,
                (SELECT COUNT(*)
                 FROM participation_requests pr
                 JOIN shifts s ON s.id = pr.shift_id
                 WHERE s.mission_id = m.id AND pr.status = ? AND pr.attendance_confirmed_at IS NULL) AS unconfirmed_count
         FROM missions m
         LEFT JOIN departments d ON m.department_id = d.id
         WHERE m.responsible_user_id = ?
           AND m.status IN (?, ?)
           AND m.end_datetime < NOW()
           AND m.deleted_at IS NULL
         ORDER BY m.end_datetime ASC",
        [PARTICIPATION_APPROVED, PARTICIPATION_APPROVED, PARTICIPATION_APPROVED, $user['id'], STATUS_OPEN, STATUS_CLOSED]
    );
}

include __DIR__ . '/includes/header.php';

// Check for active (LIVE) exams - shown to all users
$liveExams = dbFetchAll("
    SELECT te.*, tc.name as category_name, tc.icon as category_icon
    FROM training_exams te
    INNER JOIN training_categories tc ON te.category_id = tc.id
    WHERE te.is_active = 1 
      AND (te.available_from IS NULL OR te.available_from <= NOW())
      AND (te.available_until IS NULL OR te.available_until > NOW())
    ORDER BY te.available_from DESC
");
?>

<style>
/* ===== Dashboard Beautification ===== */
.dash-hero {
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    border-radius: 1rem;
    padding: 1.25rem 1.5rem;
    color: #fff;
    margin-bottom: 1.5rem;
    box-shadow: 0 8px 32px rgba(102,126,234,.22);
    position: relative;
    overflow: hidden;
}
.dash-hero::before {
    content: '';
    position: absolute;
    top: -60%;
    right: -15%;
    width: 320px;
    height: 320px;
    background: rgba(255,255,255,.06);
    border-radius: 50%;
    pointer-events: none;
}
.dash-hero::after {
    content: '';
    position: absolute;
    bottom: -40%;
    left: -10%;
    width: 200px;
    height: 200px;
    background: rgba(255,255,255,.04);
    border-radius: 50%;
    pointer-events: none;
}
.dash-hero .hero-controls .btn {
    border-color: rgba(255,255,255,.4);
    color: #fff;
    background: rgba(255,255,255,.1);
    backdrop-filter: blur(4px);
    font-size: .82rem;
}
.dash-hero .hero-controls .btn:hover { background: rgba(255,255,255,.25); border-color: rgba(255,255,255,.6); }
.dash-hero .hero-controls select { background: rgba(255,255,255,.15); color: #fff; border-color: rgba(255,255,255,.3); }
.dash-hero .hero-controls select option { color: #333; background: #fff; }
.ds-stat {
    border: none;
    border-radius: .85rem;
    box-shadow: 0 3px 15px rgba(0,0,0,.06);
    transition: transform .2s ease, box-shadow .2s ease;
    overflow: hidden;
    position: relative;
}
.ds-stat:hover {
    transform: translateY(-5px);
    box-shadow: 0 8px 25px rgba(0,0,0,.12);
}
.ds-stat .stat-icon-box {
    width: 52px;
    height: 52px;
    border-radius: .75rem;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 1.4rem;
    color: #fff;
    flex-shrink: 0;
}
.ds-stat .stat-number {
    font-size: 1.75rem;
    font-weight: 800;
    line-height: 1;
    background: linear-gradient(135deg, #333 0%, #555 100%);
    -webkit-background-clip: text;
    -webkit-text-fill-color: transparent;
    background-clip: text;
}
.ds-stat .stat-label {
    font-size: .78rem;
    color: #888;
    font-weight: 500;
    text-transform: uppercase;
    letter-spacing: .03em;
}
.ds-stat .stat-trend {
    font-size: .75rem;
    padding: .15rem .45rem;
    border-radius: .3rem;
    font-weight: 600;
}
.ds-stat .stat-trend.up { background: rgba(16,185,129,.1); color: #059669; }
.ds-stat .stat-trend.down { background: rgba(239,68,68,.1); color: #dc2626; }
.ds-stat .stat-trend.neutral { background: rgba(107,114,128,.1); color: #6b7280; }
.ds-widget {
    border: none;
    border-radius: .85rem;
    box-shadow: 0 3px 15px rgba(0,0,0,.05);
    transition: box-shadow .25s ease;
    overflow: hidden;
}
.ds-widget:hover { box-shadow: 0 6px 22px rgba(0,0,0,.1); }
.iris-renewal-disabled { position: relative; }
.iris-renewal-disabled:hover::after, .iris-renewal-disabled:focus-within::after { content: attr(data-tooltip); position: absolute; z-index: 1080; top: calc(100% + .45rem); right: 0; width: 250px; padding: .5rem .65rem; background: #fff5f5; border: 1px solid #dc3545; border-radius: .35rem; color: #dc3545; font-size: .8rem; font-weight: 700; line-height: 1.25; box-shadow: 0 .25rem .6rem rgba(0,0,0,.15); }
.ds-widget .card-header {
    background: #fff;
    border-bottom: 2px solid #eee;
    padding: .75rem 1rem;
}
.ds-widget .card-header h5 { font-size: .92rem; font-weight: 600; margin: 0; }
.ds-widget.accent-blue .card-header { border-bottom-color: #667eea; }
.ds-widget.accent-gold .card-header { border-bottom-color: #f59e0b; }
.ds-widget.accent-green .card-header { border-bottom-color: #10b981; }
.ds-widget.accent-red .card-header { border-bottom-color: #ef4444; }
.ds-widget.accent-cyan .card-header { border-bottom-color: #06b6d4; }
.ds-widget.accent-purple .card-header { border-bottom-color: #8b5cf6; }
/* Swap requests keep the same purple they carry on my-participations.php / shift-swap.php */
.ds-widget.accent-swap .card-header { border-bottom-color: #8e44ad; }
#dashboardSwapRequests .swap-row-incoming { border-left: 3px solid #8e44ad; }
#dashboardSwapRequests .swap-row-admin { border-left: 3px solid #dc3545; }
.ds-widget .card-header .widget-toggle { opacity: .4; transition: opacity .2s; }
.ds-widget .card-header:hover .widget-toggle { opacity: 1; }
/* Leaderboard list item */
.ds-leader-item {
    transition: background .15s;
    border-left: 3px solid transparent;
}
.ds-leader-item:hover { background: #f8f9ff; border-left-color: #667eea; }
.ds-leader-rank {
    width: 28px;
    height: 28px;
    border-radius: 50%;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-weight: 700;
    font-size: .78rem;
}
.ds-leader-rank.gold { background: linear-gradient(135deg, #fbbf24, #f59e0b); color: #fff; }
.ds-leader-rank.silver { background: linear-gradient(135deg, #d1d5db, #9ca3af); color: #fff; }
.ds-leader-rank.bronze { background: linear-gradient(135deg, #d97706, #b45309); color: #fff; }
.ds-leader-rank.default { background: #e5e7eb; color: #6b7280; }
.volunteer-shift-card {
    border-left: 4px solid #667eea;
    transition: transform .15s, box-shadow .15s;
}
.volunteer-shift-card:hover { transform: translateX(4px); box-shadow: 0 2px 12px rgba(0,0,0,.08); }
.pulse-dot {
    display: inline-block;
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: #ef4444;
    animation: pulseDot 1.5s infinite;
}
@keyframes pulseDot {
    0%, 100% { box-shadow: 0 0 0 0 rgba(239,68,68,.5); }
    50% { box-shadow: 0 0 0 6px rgba(239,68,68,0); }
}
@media (max-width: 768px) {
    .dash-hero { padding: 1rem; text-align: center; }
    .dash-hero .d-flex { flex-direction: column; gap: .5rem; }
    .dash-hero .hero-controls { flex-direction: row; flex-wrap: wrap; justify-content: center !important; width: 100%; }
    .ds-stat .stat-number { font-size: 1.35rem; }
    .ds-stat .stat-icon-box { width: 40px; height: 40px; font-size: 1.1rem; }
    .ds-widget .card-header { flex-wrap: wrap; gap: .5rem; }
    #dashboardSubscription .card-header > .d-flex { width: 100%; justify-content: stretch !important; }
    #dashboardSubscription .card-header > .d-flex form,
    #dashboardSubscription .card-header > .d-flex .iris-renewal-disabled,
    #dashboardSubscription .card-header > .d-flex .btn { width: 100%; }
    #dashboardSwapRequests .swap-actions { width: 100%; }
    #dashboardSwapRequests .swap-actions form { flex: 1 1 0; }
    #dashboardSwapRequests .swap-actions .btn { width: 100%; }
    .dashboard-progress-header { align-items: flex-start !important; flex-direction: column; gap: .75rem; }
    .dashboard-progress-header > .d-flex { width: 100%; flex-wrap: wrap; }
    .volunteer-shift-card > .d-flex { flex-direction: column; gap: .5rem; }
    .volunteer-shift-card .text-end { text-align: left !important; }
    .overdue-mission-row { flex-wrap: wrap; }
    .overdue-mission-row > .flex-grow-1 { min-width: 0; }
    .overdue-mission-actions {
        flex: 1 0 100%;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        width: 100%;
        min-width: 0 !important;
    }
    .overdue-mission-actions .btn { min-width: 0; white-space: normal; }
}

/* ===== New accent colors (department / subscriptions / prerequisites / onboarding widgets) ===== */
.ds-widget.accent-indigo .card-header { border-bottom-color: #6366f1; }
.ds-widget.accent-rose .card-header { border-bottom-color: #f43f5e; }
.ds-widget.accent-amber .card-header { border-bottom-color: #d97706; }
.ds-widget.accent-teal .card-header { border-bottom-color: #14b8a6; }

/* ===== Icon "chip": a light circular backdrop behind each widget header icon ===== */
.ds-widget .card-header h5 i {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: 50%;
    margin-right: .4rem;
    font-size: .92rem;
}
.ds-widget.accent-blue .card-header h5 i { background: rgba(102,126,234,.12); }
.ds-widget.accent-gold .card-header h5 i { background: rgba(245,158,11,.14); }
.ds-widget.accent-green .card-header h5 i { background: rgba(16,185,129,.12); }
.ds-widget.accent-red .card-header h5 i { background: rgba(239,68,68,.12); }
.ds-widget.accent-cyan .card-header h5 i { background: rgba(6,182,212,.12); }
.ds-widget.accent-purple .card-header h5 i { background: rgba(139,92,246,.12); }
.ds-widget.accent-swap .card-header h5 i { background: rgba(142,68,173,.12); }
.ds-widget.accent-indigo .card-header h5 i { background: rgba(99,102,241,.12); }
.ds-widget.accent-rose .card-header h5 i { background: rgba(244,63,94,.12); }
.ds-widget.accent-amber .card-header h5 i { background: rgba(217,119,6,.14); }
.ds-widget.accent-teal .card-header h5 i { background: rgba(20,184,166,.12); }

/* ===== Sparkline canvases inside stat cards (Task 3) ===== */
.stat-sparkline { max-height: 28px; width: 100%; }

/* ===== Staggered entrance; skipped entirely for reduced-motion users ===== */
@keyframes dashFadeUp {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
}
@media (prefers-reduced-motion: no-preference) {
    #statsCards .ds-stat, #draggableWidgets .widget-item > .ds-widget {
        animation: dashFadeUp .35s ease backwards;
    }
    #statsCards > *:nth-child(1) .ds-stat { animation-delay: .02s; }
    #statsCards > *:nth-child(2) .ds-stat { animation-delay: .06s; }
    #statsCards > *:nth-child(3) .ds-stat { animation-delay: .10s; }
    #statsCards > *:nth-child(4) .ds-stat { animation-delay: .14s; }
    #draggableWidgets .widget-item:nth-child(1) > .ds-widget { animation-delay: .04s; }
    #draggableWidgets .widget-item:nth-child(2) > .ds-widget { animation-delay: .08s; }
    #draggableWidgets .widget-item:nth-child(3) > .ds-widget { animation-delay: .12s; }
    #draggableWidgets .widget-item:nth-child(4) > .ds-widget { animation-delay: .16s; }
    #draggableWidgets .widget-item:nth-child(5) > .ds-widget { animation-delay: .20s; }
    #draggableWidgets .widget-item:nth-child(6) > .ds-widget { animation-delay: .24s; }
    #draggableWidgets .widget-item:nth-child(7) > .ds-widget { animation-delay: .28s; }
    #draggableWidgets .widget-item:nth-child(8) > .ds-widget { animation-delay: .32s; }
    #draggableWidgets .widget-item:nth-child(9) > .ds-widget { animation-delay: .36s; }
    #draggableWidgets .widget-item:nth-child(10) > .ds-widget { animation-delay: .40s; }
}
</style>

<!-- Dashboard Hero Header -->
<?php
// Time-based greeting
$hour = (int)date('H');
if ($hour < 12) {
    $greeting = 'Καλημέρα';
} elseif ($hour < 14) {
    $greeting = 'Καλό μεσημέρι';
} elseif ($hour < 18) {
    $greeting = 'Καλό απόγευμα';
} else {
    $greeting = 'Καλό βράδυ';
}

// Random motivational / funny quote
$quotes = [
    'Η επιτυχία δεν είναι οριστική, η αποτυχία δεν είναι μοιραία. Αυτό που μετράει είναι το θάρρος να συνεχίζεις.',
    'Πίστεψε πως μπορείς και έχεις ήδη διανύσει τη μισή διαδρομή.',
    'Ο μόνος τρόπος να κάνεις σπουδαία δουλειά είναι να αγαπάς αυτό που κάνεις.',
    'Μην περιμένεις την τέλεια στιγμή. Πάρε τη στιγμή και κάνε την τέλεια.',
    'Κάθε μέρα είναι μια νέα ευκαιρία για να γίνεις η καλύτερη εκδοχή του εαυτού σου.',
    'Οι δυσκολίες συχνά προετοιμάζουν τους συνηθισμένους ανθρώπους για ένα ασυνήθιστο πεπρωμένο.',
    'Το μέλλον ανήκει σε αυτούς που πιστεύουν στην ομορφιά των ονείρων τους.',
    'Μην κοιτάς το ρολόι. Κάνε ό,τι κάνει: συνέχισε να προχωράς.',
    'Είσαι πιο δυνατός από όσο νομίζεις και ικανός για πολλά περισσότερα.',
    'Το μεγαλύτερο ρίσκο είναι να μην παίρνεις κανένα ρίσκο.',
    'Κάνε το πρώτο βήμα με πίστη. Δεν χρειάζεται να δεις ολόκληρη τη σκάλα.',
    'Η διαφορά μεταξύ του αδύνατου και του δυνατού κρύβεται στην αποφασιστικότητα.',
    'Αν δεν χτίσεις το δικό σου όνειρο, κάποιος θα σε προσλάβει για να χτίσεις το δικό του.',
    'Ένα ταξίδι χιλίων χιλιομέτρων αρχίζει με ένα μόνο βήμα.',
    'Οτιδήποτε αξίζει να έχεις, αξίζει να περιμένεις και να δουλέψεις γι\' αυτό.',
    'Μην αφήνεις το χθες να καταναλώνει υπερβολικά μεγάλο μέρος του σήμερα.',
    'Το μυστικό της αλλαγής είναι να εστιάζεις όλη σου την ενέργεια στο χτίσιμο του νέου.',
    'Πέσε εφτά φορές, σήκω οκτώ.',
    'Η αληθινή επιτυχία είναι να πηγαίνεις από αποτυχία σε αποτυχία χωρίς να χάνεις τον ενθουσιασμό σου.',
    'Δούλεψε σκληρά στη σιωπή, άσε την επιτυχία σου να κάνει τον θόρυβο.',
    'Ο καλύτερος τρόπος να προβλέψεις το μέλλον είναι να το δημιουργήσεις.',
    'Ποτέ δεν είναι πολύ αργά για να γίνεις αυτό που θα μπορούσες να έχεις γίνει.',
    'Τα εμπόδια είναι εκείνα τα τρομακτικά πράγματα που βλέπεις όταν παίρνεις τα μάτια σου από τον στόχο.',
    'Ας μην επιτρέψουμε στους φόβους μας να αποφασίζουν για το μέλλον μας.',
    'Η πειθαρχία είναι η γέφυρα μεταξύ των στόχων και των επιτευγμάτων.',
    'Αν περνάς μέσα από την κόλαση, συνέχισε να περπατάς.',
    'Αυτό που μας φαίνεται ως πικρή δοκιμασία είναι συχνά μια μεταμφιεσμένη ευλογία.',
    'Ξεκίνα από εκεί που είσαι. Χρησιμοποίησε ό,τι έχεις. Κάνε ό,τι μπορείς.',
    'Δεν έχει σημασία πόσο αργά πηγαίνεις, αρκεί να μην σταματάς.',
    'Τα μεγάλα έργα δεν γίνονται με τη δύναμη, αλλά με την επιμονή.',
    'Η επιτυχία έρχεται όταν τα όνειρά σου γίνονται μεγαλύτερα από τις δικαιολογίες σου.',
    'Ό,τι το μυαλό μπορεί να συλλάβει και να πιστέψει, μπορεί και να το πετύχει.',
    'Κάθε επίτευγμα ξεκινά με την απόφαση να προσπαθήσεις.',
    'Η αμφιβολία σκοτώνει περισσότερα όνειρα από όσα θα σκοτώσει ποτέ η αποτυχία.',
    'Γίνε η αλλαγή που θέλεις να δεις στον κόσμο.',
    'Η κοινή λογική είναι σαν το αποσμητικό: αυτοί που το χρειάζονται περισσότερο, σπάνια το χρησιμοποιούν.',
    'Αν νομίζεις ότι είσαι πολύ μικρός για να κάνεις τη διαφορά, δοκίμασε να κοιμηθείς με ένα κουνούπι.',
    'Ένας έξυπνος άνθρωπος λύνει ένα πρόβλημα. Ένας σοφός το αποφεύγει.',
    'Η γνώση είναι να ξέρεις ότι η ντομάτα είναι φρούτο. Η σοφία είναι να μην τη βάζεις σε φρουτοσαλάτα.',
    'Το καλύτερο backup στη ζωή δεν αποθηκεύεται σε δίσκο, αλλά στις επιλογές που κάνεις κάθε μέρα.',
    'Η τύχη χτυπάει την πόρτα σου μία φορά, αλλά η ατυχία έχει αντικλείδι.',
    'Ποτέ μη διαφωνείς με έναν ανόητο. Θα σε ρίξει στο επίπεδό του και θα σε κερδίσει λόγω εμπειρίας.',
    'Το φως ταξιδεύει πιο γρήγορα από τον ήχο. Γι\' αυτό μερικοί φαίνονται λαμπροί μέχρι να μιλήσουν.',
    'Μην παίρνεις τη ζωή πολύ στα σοβαρά. Εξάλλου, κανείς δεν βγήκε ζωντανός από αυτή.',
    'Η τεμπελιά δεν είναι τίποτα άλλο από τη συνήθεια να ξεκουράζεσαι πριν προλάβεις να κουραστείς.',
    'Τα καλύτερα χιλιόμετρα της ζωής δεν τα μετράς με τον χρόνο, αλλά με τις στροφές πάνω σε δύο τροχούς.',
    'Η σιωπή είναι χρυσός, εκτός αν έχεις μικρά παιδιά στο σπίτι. Τότε η σιωπή είναι άκρως ύποπτη.',
    'Ποτέ δεν ξέρεις τι ακριβώς έχεις, μέχρι να αναγκαστείς να καθαρίσεις το δωμάτιό σου.',
    'Το να είσαι ενήλικας είναι σαν να διπλώνεις ένα σεντόνι με λάστιχο. Κανείς δεν ξέρει πώς γίνεται σωστά.',
    'Η ζωή δεν έχει πάντα τις σωστά γραμμένες νότες, αλλά στο χέρι σου είναι πώς θα κουρδίσεις τις χορδές.',
    'Ο χρόνος είναι ο καλύτερος δάσκαλος, αλλά δυστυχώς στο τέλος σκοτώνει όλους τους μαθητές του.',
    'Η εμπειρία είναι απλώς το όνομα που δίνουμε στα λάθη μας.',
    'Αν το σχέδιο Α δεν δουλέψει, μην ανησυχείς. Το αλφάβητο έχει άλλα 23 γράμματα.',
    'Ο εγκέφαλος είναι ένα εκπληκτικό όργανο: αρχίζει να δουλεύει μόλις ξυπνήσεις και σταματάει μόλις φτάσεις στη δουλειά.',
    'Ακόμα και ένα σταματημένο ρολόι λέει τη σωστή ώρα δύο φορές τη μέρα.',
    'Η πραγματικότητα είναι μια παραίσθηση που προκαλείται συνήθως από την έλλειψη καφέ.',
    'Το να κλέβεις ιδέες από έναν είναι λογοκλοπή. Το να κλέβεις από πολλούς λέγεται «έρευνα».',
    'Αν όλα γύρω σου δείχνουν να πηγαίνουν τέλεια, μάλλον έχεις παραβλέψει κάτι βασικό.',
    'Τα χρήματα δεν αγοράζουν την ευτυχία, αλλά σίγουρα κάνουν τη δυστυχία πολύ πιο άνετη.',
    'Η ευκαιρία πολλές φορές έρχεται μεταμφιεσμένη σε σκληρή δουλειά. Γι\' αυτό οι περισσότεροι την προσπερνούν.',
    'Η τεχνητή νοημοσύνη δεν θα μπορέσει ποτέ να νικήσει τη φυσική ανθρώπινη παραξενιά.',
    'Όποιος λέει ότι τίποτα δεν είναι αδύνατο, σίγουρα δεν έχει προσπαθήσει να περάσει κλωστή σε βελόνα με κλειστά μάτια.',
    'Ποτέ μην αναβάλλεις για αύριο αυτό που μπορείς να αποφύγεις εντελώς σήμερα.',
    'Μια συνείδηση χωρίς ενοχές είναι συνήθως το πρώτο σημάδι κακής μνήμης.',
    'Αν δεν πετύχεις με την πρώτη, τότε το σπορ της ελεύθερης πτώσης με αλεξίπτωτο μάλλον δεν είναι για σένα.',
    'Δεν είμαι πεισματάρης, απλώς οι δικές μου ιδέες τυχαίνει να είναι πολύ καλύτερες.',
    'Οι άνθρωποι που νομίζουν ότι τα ξέρουν όλα, είναι απίστευτα εκνευριστικοί για εμάς που πραγματικά τα ξέρουμε.',
    'Ο πιο γρήγορος τρόπος για να βρεις κάτι που έχασες, είναι απλώς να πας να αγοράσεις ένα καινούργιο.',
    'Κάθε δίκτυο σχέσεων έχει τις αστοχίες του, σημασία έχει να κάνεις γρήγορα επανεκκίνηση.',
    'Η υπομονή είναι μια σπουδαία αρετή, αλλά ποτέ δεν επισπεύδει την κίνηση στους δρόμους.',
    'Όταν κλείνει μια πόρτα, ανοίγει ένα παράθυρο. Αλλά συνήθως από εκεί μπαίνουν τα κουνούπια.',
    'Το χιούμορ είναι ο απόλυτος μηχανισμός άμυνας ενάντια στον παραλογισμό της καθημερινότητας.',
    'Δεν υπάρχει σωστό και λάθος σε ένα ελεύθερο σόλο, παρά μόνο το συναίσθημα που βγάζει το παίξιμό σου.',
    'Ακόμα και η μεγαλύτερη ανηφόρα, είναι απλώς η καλύτερη δικαιολογία για να απολαύσεις μετά την κατάβαση.',
    'Η ευγένεια είναι η μόνη γλώσσα που οι κωφοί μπορούν να ακούσουν και οι τυφλοί να δουν.',
    'Αν δανείσεις 50 ευρώ σε κάποιον και δεν τον ξαναδείς ποτέ, μάλλον άξιζε τα λεφτά.',
    'Οι αυστηροί κανόνες φτιάχτηκαν για όσους δεν έχουν μάθει ακόμα να αυτοσχεδιάζουν.',
    'Δεν μεγάλωσα ποτέ πραγματικά, απλώς έμαθα πώς να συμπεριφέρομαι όταν με κοιτάζουν.',
    'Κράτα τους φίλους σου κοντά, τους εχθρούς σου μακριά, και τον φορτιστή του κινητού σου ακόμα πιο κοντά.',
    'Το πρόβλημα με το να έχεις πάντα εντελώς ανοιχτό μυαλό είναι ότι μπορεί να πέσει μέσα το οτιδήποτε.',
    'Η πιο σύντομη λέξη είναι το «Εγώ», η πιο επικίνδυνη το «Θέλω», και η πιο δυνατή το «Μπορώ».',
    'Μην ακολουθείς τα χνάρια κανενός. Εκτός, βέβαια, αν έχεις χαθεί μέσα στο δάσος.',
    'Η διαφορά ανάμεσα στην ιδιοφυΐα και τη βλακεία είναι ότι η ιδιοφυΐα έχει τα όριά της.',
    'Όσο πιο άδειο είναι το κεφάλι, τόσο πιο πολύ θόρυβο κάνει η γλώσσα.',
    'Η ζωή είναι σαν το ποδήλατο: για να κρατήσεις την ισορροπία σου, πρέπει να συνεχίσεις να κινείσαι.',
    'Η ζωή είναι πολύ μικρή για να περνάς τον χρόνο σου ψάχνοντας το ταίρι από την κάλτσα σου.',
    'Ο μόνος άνθρωπος που θα συμφωνεί πάντα μαζί σου είναι ο εαυτός σου στον καθρέφτη.',
    'Κάθε φορά που νομίζω ότι έπιασα πάτο, η ζωή μου δίνει ένα φτυάρι.',
    'Δεν χρειάζεται να τα ξέρεις όλα. Αρκεί να έχεις το τηλέφωνο αυτού που τα ξέρει.',
    'Μια ισορροπημένη διατροφή σημαίνει να κρατάς από ένα σουβλάκι σε κάθε χέρι.',
    'Ο καλύτερος τρόπος για να θυμάσαι σημαντικές ημερομηνίες, είναι να τις ξεχάσεις μία φορά.',
    'Η αισιοδοξία είναι ένα υπέροχο χαρακτηριστικό, αρκεί να μην οδηγείς με κλειστά μάτια.',
    'Αν δεν μπορείς να πείσεις κάποιον με λογικά επιχειρήματα, απλώς προσπάθησε να τον μπερδέψεις.',
    'Το μεγαλύτερο ψέμα που λέμε στον εαυτό μας είναι: «Δεν χρειάζεται να το σημειώσω, θα το θυμάμαι».',
    'Όταν η ζωή σου δίνει λεμόνια, ψάξε να βρεις πού έκρυψε το αλάτι και την τεκίλα.',
    'Η διαφορά μεταξύ ενός παραγωγικού πρωινού και της απόλυτης καταστροφής, είναι συνήθως ένας διπλός καφές.',
    'Ποτέ δεν ξέρεις πόσο δυνατός είσαι, μέχρι να χρειαστεί να σηκωθείς από τον καναπέ ενώ έχεις βολευτεί τέλεια.',
    'Πάντα να δανείζεσαι από έναν απαισιόδοξο. Δεν περιμένει ποτέ να του τα επιστρέψεις.',
    'Το μυστικό της επιτυχίας είναι να ξέρεις κάτι που κανείς άλλος δεν ξέρει, και να μην το μαρτυρήσεις.',
    'Τελικά, η ζωή είναι μια σειρά από περίεργες συγκυρίες, μέχρι να βρεις επιτέλους κάπου να παρκάρεις.',
    'Η δύναμη δεν έρχεται από όσα μπορείς να κάνεις, αλλά από την υπέρβαση όσων πίστευες ότι δεν μπορούσες.',
    'Μικρά βήματα κάθε μέρα οδηγούν σε μεγάλες αλλαγές με τον καιρό.',
    'Η επιμονή νικά το ταλέντο, όταν το ταλέντο δεν επιμένει.',
    'Όσοι πιστεύουν ότι είναι πολύ τρελοί για να αλλάξουν τον κόσμο, συνήθως τον αλλάζουν.',
    'Το θάρρος δεν είναι η απουσία φόβου, αλλά η απόφαση ότι κάτι άλλο μετράει περισσότερο.',
    'Δεν χρειάζεται να βλέπεις όλο τον δρόμο, αρκεί να κάνεις το επόμενο βήμα.',
    'Η αλλαγή είναι δύσκολη στην αρχή, χαοτική στη μέση και υπέροχη στο τέλος.',
    'Η ευγνωμοσύνη μετατρέπει ό,τι έχουμε σε αρκετό.',
    'Όποιος φροντίζει κάποιον άλλον, φροντίζει τελικά και τον εαυτό του.',
    'Η ομάδα είναι πιο δυνατή από το άθροισμα των μελών της, όταν όλοι τραβούν προς τα εκεί.',
    'Το να βοηθάς δεν σου αφαιρεί τίποτα, σου προσθέτει νόημα.',
    'Κανείς δεν έγινε ποτέ φτωχός δίνοντας.',
    'Η καλοσύνη είναι μια γλώσσα που όλοι καταλαβαίνουν, ακόμα κι αν δεν μιλάνε την ίδια.',
    'Το χαμόγελο είναι το πιο φθηνό φάρμακο και το πιο αποτελεσματικό.',
    'Δεν χρειάζεται να είσαι ήρωας για να σώσεις μια μέρα, αρκεί να είσαι εκεί.',
    'Η πραγματική δύναμη δείχνεται στο πώς φέρεσαι σε όσους δεν μπορούν να σου ανταποδώσουν τίποτα.',
    'Μια μικρή πράξη καλοσύνης μπορεί να αλλάξει ολόκληρη μέρα κάποιου.',
    'Το να δίνεις τον χρόνο σου σε άλλους είναι το πιο πολύτιμο δώρο που υπάρχει.',
    'Η αλληλεγγύη δεν κοστίζει τίποτα, αλλά αξίζει τα πάντα.',
    'Δεν σώζουμε τον κόσμο όλοι μαζί, τον σώζουμε ένας ένας, μέρα με τη μέρα.',
    'Η υπομονή δεν είναι το να περιμένεις, είναι το πώς συμπεριφέρεσαι όσο περιμένεις.',
    'Το άγχος αφαιρεί το αύριο από τη δύναμή του, χωρίς να αδειάζει το σήμερα από τη θλίψη του.',
    'Δεν είναι η δύναμη του σώματος που μετράει, αλλά η δύναμη του πνεύματος.',
    'Κάθε κρίση κρύβει μέσα της μια ευκαιρία, αρκεί να έχεις τα μάτια ανοιχτά.',
    'Η ζωή σε δοκιμάζει όχι για να σε ρίξει, αλλά για να δεις πόσο ψηλά μπορείς να σταθείς.',
    'Το φως φαίνεται πιο έντονο μέσα στο σκοτάδι, όχι στη λάμψη της μέρας.',
    'Η ελπίδα είναι το μόνο πράγμα που δεν χρειάζεται απόδειξη για να λειτουργήσει.',
    'Όσο αναπνέεις, υπάρχει δρόμος μπροστά σου.',
    'Η δύναμη της θέλησης μετακινεί βουνά, αργά αλλά σταθερά.',
    'Ό,τι δεν σε σταματά, σε διδάσκει.',
    'Η αληθινή ομορφιά βρίσκεται στις πράξεις, όχι στα λόγια.',
    'Ο χρόνος δεν θεραπεύει τα πάντα, αλλά σου μαθαίνει πώς να ζεις μαζί τους.',
    'Η αγάπη δεν μετριέται σε λόγια, αλλά σε παρουσία.',
    'Η σιωπή μιας αγκαλιάς λέει περισσότερα από χίλιες λέξεις.',
    'Το πιο δυνατό «ευχαριστώ» είναι αυτό που δεν λέγεται, αλλά δείχνεται.',
    'Δεν χρειάζεται τέλειες συνθήκες για να κάνεις κάτι καλό, χρειάζεται μόνο διάθεση.',
    'Η γενναιοδωρία δεν αδειάζει την τσέπη, γεμίζει την καρδιά.',
    'Όποιος σκύβει να βοηθήσει κάποιον, στέκεται στην πραγματικότητα πιο ψηλά.',
    'Η ανθρωπιά δεν είναι επάγγελμα, είναι επιλογή που κάνεις κάθε μέρα.',
    'Ένα χέρι που απλώνεται έγκαιρα αξίζει πιο πολύ από χίλιες υποσχέσεις.',
    'Η πειθαρχία είναι η αγάπη που δείχνεις στον εαυτό σου όταν κανείς άλλος δεν κοιτάζει.',
    'Δεν χρειάζεται να τρέχεις πιο γρήγορα από όλους, αρκεί να μην σταματήσεις ποτέ.',
    'Το μεγαλείο κρύβεται συχνά στις μικρές, σιωπηλές πράξεις.',
    'Όσο πιο σκοτεινή η νύχτα, τόσο πιο κοντά είναι η αυγή.',
    'Η ζωή δεν σου χρωστάει τίποτα, αλλά εσύ της χρωστάς μια προσπάθεια.',
    'Το να πέφτεις δεν σε κάνει αποτυχημένο, το να μένεις κάτω σε κάνει.',
    'Η καλύτερη εκδίκηση είναι η τεράστια επιτυχία.',
    'Μην περιμένεις την κατάλληλη στιγμή, φτιάξε την εσύ.',
    'Η αυτοπεποίθηση δεν γεννιέται, χτίζεται με κάθε μικρή νίκη.',
    'Το αύριο ανήκει σε αυτούς που προετοιμάζονται σήμερα.',
    'Τα δάκρυα ποτίζουν τις ρίζες της δύναμης που θα δείξεις αύριο.',
    'Δεν υπάρχει χάρτης για το ταξίδι της ζωής, μόνο πυξίδα.',
    'Η αληθινή επιτυχία μετριέται από το πόσους ανθρώπους σήκωσες στον δρόμο σου.',
    'Όποιος φοβάται να αποτύχει, δεν τολμά ποτέ να προσπαθήσει.',
    'Η ζωή είναι πιο όμορφη όταν μοιράζεσαι το φορτίο της με άλλους.',
    'Το χειρότερο λάθος είναι να μην κάνεις τίποτα από φόβο μήπως κάνεις λάθος.',
    'Η δύναμη ενός ανθρώπου φαίνεται στο πόσες φορές σηκώθηκε, όχι στο πόσες έπεσε.',
    'Η καλύτερη ώρα για να φυτέψεις ένα δέντρο ήταν πριν από χρόνια. Η δεύτερη καλύτερη είναι τώρα.',
    'Μην αφήνεις τον φόβο της αποτυχίας να σε εμποδίσει από το να προσπαθήσεις.',
    'Η επιτυχία δεν είναι το τέλος, η αποτυχία δεν είναι καταστροφή. Αυτό που μετράει είναι το κουράγιο να συνεχίζεις.',
    'Η τελειότητα είναι εχθρός του καλού, αλλά φίλη του αναβλητικού.',
    'Ο καφές δεν λύνει τα προβλήματα, αλλά σου δίνει την ενέργεια να τα αγνοήσεις σωστά.',
    'Το «θα το κάνω αύριο» είναι η πιο σταθερή υπόσχεση που κρατάει κανείς στον εαυτό του.',
    'Όσοι λένε ότι τα χρήματα δεν φέρνουν ευτυχία, μάλλον δεν ξέρουν πού να ψωνίσουν.',
    'Η τελευταία φορά που είπα «δεν θα ξαναγίνει» ήταν... μάλλον ψέματα.',
    'Η δίαιτα ξεκινάει πάντα Δευτέρα. Η επόμενη Δευτέρα, φυσικά.',
    'Το μόνο σίγουρο στη ζωή είναι ότι το Wi-Fi θα κολλήσει τη στιγμή που το χρειάζεσαι περισσότερο.',
    'Δεν είμαι αργοπορημένος, απλώς έχω τη δική μου σχέση με τον χρόνο.',
    'Η υπομονή είναι αρετή, αλλά η ουρά στο ταμείο τη δοκιμάζει σκληρά.',
    'Το μυστικό της ηρεμίας είναι να μην ελέγχεις τα μηνύματά σου πριν τον πρωινό καφέ.',
    'Η ζωή είναι σαν πρόγραμμα υπολογιστή: συνέχεια χρειάζεται ενημερώσεις που κανείς δεν ζήτησε.',
    'Όσο πιο πολύ σχεδιάζεις, τόσο πιο πολύ γελάει το σύμπαν.',
    'Η τελειομανία είναι απλώς το άγχος που φοράει κοστούμι.',
    'Αν η άσκηση ήταν τόσο σημαντική, θα είχαμε γεννηθεί με οδηγίες χρήσης.',
    'Η καλύτερη ιδέα μου έρχεται πάντα τη στιγμή που κλείνω τα μάτια για ύπνο.',
    'Δεν ξεχνάω ποτέ ένα πρόσωπο, απλώς μερικές φορές κάνω μια εξαίρεση.',
    'Η οργάνωση είναι η τέχνη να βρίσκεις το χάος σου πιο γρήγορα.',
    'Όλοι έχουμε ένα σχέδιο, μέχρι να χτυπήσει το ξυπνητήρι.',
    'Η αισιοδοξία είναι να πιστεύεις ότι το τελευταίο κομμάτι τούρτας θα σε περιμένει.',
    'Δεν αναβάλλω, απλώς δίνω στον χρόνο την ευκαιρία να λύσει μόνος του το πρόβλημα.',
    'Η αλήθεια είναι σαν το λάδι, πάντα βγαίνει στην επιφάνεια - συνήθως τη λάθος στιγμή.',
    'Το μόνο πράγμα πιο σταθερό από τους νόμους της φυσικής είναι η ουρά στο σούπερ μάρκετ.',
    'Η δημιουργικότητα είναι η τέχνη να κρύβεις τις πηγές της έμπνευσής σου.',
    'Δεν είμαι τεμπέλης, απλώς εξοικονομώ ενέργεια για πράγματα που πραγματικά αξίζουν.',
    'Η καλύτερη άσκηση είναι να σηκώνεις τον εαυτό σου από τον καναπέ. Το υπόλοιπο είναι προαιρετικό.',
    'Η λογική λέει «σταμάτα», η καρδιά λέει «άλλο ένα κομμάτι».',
    'Το «απλά ρίξε μια ματιά» είναι η πιο επικίνδυνη φράση για το πορτοφόλι.',
    'Η μνήμη μου είναι σαν το Internet: γρήγορη, αλλά κάποιες φορές κολλάει χωρίς λόγο.',
    'Ο καλύτερος τρόπος να ξέρεις αν κάτι θα πάει στραβά, είναι να πεις δυνατά «τι να πάει στραβά τώρα;».',
    'Η υπευθυνότητα είναι να αναγνωρίζεις το λάθος σου. Η ωριμότητα είναι να μην το ξανακάνεις. Η πραγματικότητα είναι ότι θα το ξανακάνεις.',
    'Δεν χρειάζεται πλάνο Β όταν το πλάνο Α δεν υπήρξε ποτέ στην πραγματικότητα.',
    'Η καλύτερη απάντηση σε μια δύσκολη ερώτηση είναι ένα σοφό «θα σου πω αύριο».',
    'Η τύχη είναι εκεί που συναντιούνται η προετοιμασία και η ευκαιρία, αλλά και η σωστή ώρα στο ρολόι.',
    'Οι δυνατοί άνθρωποι δεν έχουν λιγότερα προβλήματα, έχουν απλώς καλύτερη διάθεση να τα αντιμετωπίσουν.',
    'Η αληθινή γνώση είναι να ξέρεις πόσο λίγα ξέρεις.',
    'Η σοφία έρχεται με την ηλικία, αλλά μερικές φορές η ηλικία έρχεται μόνη της.',
    'Το μόνο σταθερό στη ζωή είναι η αλλαγή, και τα απρόοπτα έξοδα.',
    'Η ευτυχία δεν είναι προορισμός, είναι ο τρόπος που ταξιδεύεις.',
    'Η ζωή είναι πολύ σύντομη για κακό κρασί και χειρότερη παρέα.',
    'Αν δεν μπορείς να αλλάξεις την κατεύθυνση του ανέμου, προσάρμοσε τα πανιά σου.',
    'Η καλύτερη εκδίκηση απέναντι σε μια κακή μέρα είναι μια καλή νύχτα ύπνου.',
    'Η ζωή σου δίνει ό,τι χρειάζεσαι, όχι πάντα ό,τι θέλεις, και είναι καλύτερα έτσι.',
    'Δεν χρειάζεται να τρέξεις γρηγορότερα από την καταιγίδα, αρκεί να βρεις καταφύγιο.',
    'Η γενναιότητα δεν βρυχάται πάντα, μερικές φορές είναι η ήσυχη φωνή στο τέλος της μέρας που λέει «θα ξαναπροσπαθήσω αύριο».',
    'Όσο πιο πολύ δίνεις, τόσο πιο πολύ σου μένει - παράξενο αλλά αληθινό.',
    'Η αγάπη για αυτό που κάνεις είναι το μόνο καύσιμο που δεν τελειώνει ποτέ.',
    'Δεν χρειάζεται να είσαι τέλειος για να κάνεις κάτι σπουδαίο, αρκεί να είσαι παρών.',
    'Η ζωή γράφεται με μολύβι, όχι με στυλό. Πάντα υπάρχει χώρος για διόρθωση.',
    'Η καλύτερη στιγμή να ξεκινήσεις ήταν χθες. Η δεύτερη καλύτερη είναι τώρα.',
    'Μικρές καθημερινές συνήθειες χτίζουν μεγάλες ζωές.',
    'Η ευτυχία πολλαπλασιάζεται όταν τη μοιράζεσαι.',
    'Το χειρότερο δεν είναι να πέσεις, είναι να μην προσπαθήσεις να σηκωθείς.',
    'Η καλοσύνη δεν κοστίζει τίποτα, αλλά αξίζει τα πάντα για όποιον τη λαμβάνει.',
    'Όποιος βοηθά χωρίς να περιμένει κάτι πίσω, έχει ήδη κερδίσει το πιο σημαντικό βραβείο.',
    'Δεν είναι η δύναμη που μας ενώνει, είναι η φροντίδα.',
    'Η πραγματική ηγεσία είναι να υπηρετείς, όχι να επικρατείς.',
    'Σε κάθε κρίση υπάρχει πάντα κάποιος που λέει «εγώ θα το αναλάβω». Να είσαι εσύ αυτός ο άνθρωπος.',
    'Η ανθρωπιά δεν μετριέται σε λόγια αλλά σε πράξεις, ειδικά όταν κανείς δεν κοιτάζει.',
    'Το πιο δύσκολο βήμα είναι το πρώτο προς τη βοήθεια κάποιου άλλου, αλλά και το πιο σημαντικό.',
    'Οι ήρωες δεν φοράνε πάντα κάπα, μερικές φορές φοράνε γιλέκο και βρέχονται στη βροχή για να βοηθήσουν.',
    'Δεν χρειάζεται να σώσεις όλον τον κόσμο, αρκεί να σώσεις τον κόσμο κάποιου.',
    'Η προσφορά δεν αδειάζει την καρδιά, τη γεμίζει.',
    'Κάθε φορά που απλώνεις χέρι βοήθειας, χτίζεις μια γέφυρα που κάποιος άλλος θα χρειαστεί κάποια μέρα.',
    'Η ομαδική δουλειά κάνει το αδύνατο, απλά δύσκολο.',
    'Μαζί μπορούμε πράγματα που μόνοι μας δεν θα τολμούσαμε καν να ονειρευτούμε.',
    'Η δύναμη μιας ομάδας είναι κάθε μεμονωμένο μέλος. Η δύναμη κάθε μέλους είναι η ομάδα.',
    'Δεν υπάρχει «εγώ» σε μια επιτυχημένη αποστολή, υπάρχει μόνο «εμείς».',
    'Η εμπιστοσύνη χτίζεται με χρόνια και χάνεται σε δευτερόλεπτα. Να την προσέχεις.',
    'Η καλύτερη προετοιμασία για το αύριο είναι να κάνεις το καλύτερο δυνατό σήμερα.',
    'Η ετοιμότητα δεν είναι τύχη, είναι συνήθεια.',
    'Όσο πιο δύσκολη η αποστολή, τόσο πιο μεγάλη η ικανοποίηση όταν ολοκληρωθεί.',
    'Η πειθαρχία στην εκπαίδευση σήμερα, σώζει ζωές αύριο.',
    'Κάθε δευτερόλεπτο μετράει όταν κάποιος άλλος περιμένει βοήθεια.',
    'Η ψυχραιμία είναι το πιο δυνατό εργαλείο σε μια κρίση.',
    'Δεν είναι το μέγεθος της ομάδας που μετράει, αλλά το μέγεθος της καρδιάς της.',
    'Η προετοιμασία είναι η γέφυρα ανάμεσα στον φόβο και στη δράση.',
    'Στις δύσκολες στιγμές δεν χρειαζόμαστε τέλειους ανθρώπους, χρειαζόμαστε παρόντες ανθρώπους.',
    'Η ελπίδα είναι το πρώτο πράγμα που δίνουμε, πριν ακόμα δώσουμε βοήθεια.',
    'Μια σταθερή φωνή μέσα στο χάος μπορεί να κάνει όλη τη διαφορά.',
    'Το να είσαι εκεί όταν δε σε περιμένει κανείς, είναι το πιο σπάνιο είδος αφοσίωσης.',
    'Η φροντίδα για τον άγνωστο είναι το πιο γνήσιο είδος αγάπης.',
    'Δεν ξέρεις ποτέ πόσο σημαντική ήταν η παρουσία σου, μέχρι να τη χρειαστεί κάποιος απεγνωσμένα.',
    'Η γενναιότητα δεν είναι η απουσία του φόβου, είναι η επιλογή να προχωρήσεις παρά τον φόβο.',
    'Το πιο δυνατό «σε έχω» είναι αυτό που αποδεικνύεται με πράξεις, όχι με λόγια.',
    'Όποιος υπηρετεί τους άλλους με όλη του την καρδιά, βρίσκει τελικά τον εαυτό του.',
    'Η αξία ενός ανθρώπου φαίνεται στο πόσο κάνει για όσους δεν μπορούν να του το ανταποδώσουν ποτέ.',
    'Δεν μετράμε τις μέρες, μετράμε τις ζωές που αγγίξαμε.',
    'Η πιο όμορφη ανταμοιβή είναι το χαμόγελο κάποιου που βοήθησες χωρίς να το περιμένει.',
    'Στο τέλος της ημέρας, αυτό που μένει είναι το καλό που κάναμε, όχι το πόσο κουραστήκαμε κάνοντάς το.',
    'Η πραγματική δύναμη δεν βρίσκεται στο πόσο σηκώνεις, αλλά στο πόσο σηκώνεις τους άλλους.',
];
$randomQuote = $quotes[array_rand($quotes)];
?>
<div class="dash-hero">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <?php if (($festiveTheme ?? null) === 'snowy'): ?>
            <div class="fx-wish"><?= h(t('gui.festive_wish')) ?></div>
            <?php endif; ?>
            <h1 class="h4 mb-1 text-white fw-bold">
                <?= $greeting ?>, <?= h(explode(' ', $user['name'])[0]) ?>! 
                <span style="font-size:.85rem;opacity:.7;">
                    <?php if (isAdmin()): ?>
                        <i class="bi bi-shield-check me-1"></i>Διαχειριστής
                    <?php else: ?>
                        <i class="bi bi-heart me-1"></i>Εθελοντής
                    <?php endif; ?>
                </span>
            </h1>
            <div style="opacity:.85;font-size:.88rem" class="mb-1">
                Ελπίζω να είσαι καλά!
            </div>
            <div style="opacity:.7;font-size:.82rem;font-style:italic;font-weight:bold;" class="mb-2">
                «<?= h($randomQuote) ?>»
            </div>
            <div style="opacity:.8;font-size:.88rem">
                <i class="bi bi-speedometer2 me-1"></i>Πίνακας Ελέγχου
                <span class="mx-2">·</span>
                <i class="bi bi-calendar3 me-1"></i><?= date('d/m/Y') ?>
                <?php if (isAdmin() && $stats['pending_requests'] > 0): ?>
                    <span class="ms-2 badge bg-danger" style="font-size:.72rem"><span class="pulse-dot me-1"></span><?= $stats['pending_requests'] ?> εκκρεμείς</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="hero-controls d-flex gap-2 flex-shrink-0">
            <button class="btn btn-sm" id="customizeBtn" title="Προσαρμογή Dashboard">
                <i class="bi bi-gear"></i><span class="d-none d-sm-inline"> Προσαρμογή</span>
            </button>
            <select class="form-select form-select-sm" onchange="location.href='?year='+this.value" style="width: auto;">
                <?php for ($y = date('Y'); $y >= date('Y') - 5; $y--): ?>
                    <option value="<?= $y ?>" <?= $year == $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </div>
    </div>
</div>

<?php
// Αιτήματα αντικατάστασης, αμέσως κάτω από το όνομα: και τα δύο σκέλη της ίδιας
// συζήτησης — αυτά που περιμένουν ΤΗ ΔΙΚΗ ΣΟΥ απάντηση, και αυτά που άνοιξες
// εσύ και περιμένουν κάποιον άλλο. Δεν είναι draggable widget: ένα αίτημα που
// αφορά βάρδια της επόμενης μέρας δεν πρέπει να μπορεί να κρυφτεί.
$swapIncoming = shiftSwapIncomingRequests((int) $user['id']);
$swapOutgoing = shiftSwapOutgoingRequests((int) $user['id']);
// Τρίτο σκέλος, μόνο για διαχειριστές: όσα έχουν ήδη αποδοχή εθελοντή και
// περιμένουν την τελική έγκριση. Μέχρι τώρα φαίνονταν μόνο μέσα στη σελίδα
// της βάρδιας — έπρεπε να ξέρεις ποια βάρδια να ανοίξεις για να τα βρεις.
$swapAwaitingMe = isAdmin()
    ? shiftSwapAwaitingAdmin(
        $user['role'] === ROLE_DEPARTMENT_ADMIN ? (int) $user['department_id'] : null,
        $user['role'] === ROLE_BRANCH_ADMIN ? (int) $user['warehouse_id'] : null
      )
    : [];
?>
<?php if ($swapIncoming || $swapOutgoing || $swapAwaitingMe): ?>
<div class="card ds-widget accent-swap mb-4" id="dashboardSwapRequests">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5>
            <i class="bi bi-arrow-left-right me-2" style="color:#8e44ad"></i>Αιτήματα Αντικατάστασης
            <?php if (!empty($swapIncoming)): ?>
                <span class="badge rounded-pill ms-1" style="background:#8e44ad"><?= count($swapIncoming) ?> προς εσάς</span>
            <?php endif; ?>
            <?php if (!empty($swapAwaitingMe)): ?>
                <span class="badge rounded-pill ms-1 bg-danger"><?= count($swapAwaitingMe) ?> για έγκριση</span>
            <?php endif; ?>
        </h5>
        <a href="my-participations.php" class="btn btn-sm btn-outline-secondary text-nowrap">
            <i class="bi bi-list-check me-1"></i>Οι Αιτήσεις μου
        </a>
    </div>
    <div class="list-group list-group-flush">

        <?php foreach ($swapAwaitingMe as $sa): ?>
        <div class="list-group-item swap-row-admin">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div class="flex-grow-1" style="min-width:min(100%, 18rem)">
                    <span class="badge bg-danger mb-1"><i class="bi bi-shield-exclamation me-1"></i>Αναμένει την έγκρισή σας</span>
                    <div>
                        <strong><?= h($sa['from_volunteer_name']) ?></strong> αντικαθίσταται από
                        <strong><?= h($sa['to_volunteer_name']) ?></strong>, που έχει ήδη αποδεχτεί:
                    </div>
                    <div class="mt-1 small">
                        <i class="bi bi-flag-fill text-primary me-1"></i><?= h($sa['mission_title']) ?><?= trainingMissionBadgeHtml($sa) ?>
                        <span class="mx-1 text-muted">·</span>
                        <i class="bi bi-calendar3 me-1 text-muted"></i><?= formatDateTime($sa['start_time'], 'd/m/Y') ?>
                        <span class="mx-1 text-muted">·</span>
                        <i class="bi bi-clock me-1 text-muted"></i><?= formatDateTime($sa['start_time'], 'H:i') ?>–<?= formatDateTime($sa['end_time'], 'H:i') ?>
                        <span class="mx-1 text-muted">·</span>
                        <a href="shift-view.php?id=<?= (int) $sa['shift_id'] ?>">Η βάρδια</a>
                    </div>
                    <?php if ($sa['message']): ?>
                    <div class="mt-2 p-2 rounded" style="background:#ede7f6;font-size:.85rem;border-left:3px solid #8e44ad">
                        <i class="bi bi-quote me-1"></i><?= h($sa['message']) ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="swap-actions d-flex gap-2 flex-shrink-0">
                    <form method="post" onsubmit="return confirm('Να εγκριθεί η αντικατάσταση; Ο αρχικός εθελοντής θα βγει από τη βάρδια και θα μπει ο αντικαταστάτης.')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="approve_swap">
                        <input type="hidden" name="swap_id" value="<?= (int) $sa['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check-lg me-1"></i>Έγκριση</button>
                    </form>
                    <form method="post" onsubmit="return confirm('Να απορριφθεί το αίτημα αντικατάστασης;')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="reject_swap">
                        <input type="hidden" name="swap_id" value="<?= (int) $sa['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg me-1"></i>Απόρριψη</button>
                    </form>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php foreach ($swapIncoming as $sr): ?>
        <div class="list-group-item swap-row-incoming">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div class="flex-grow-1" style="min-width:min(100%, 18rem)">
                    <span class="badge mb-1" style="background:#8e44ad"><i class="bi bi-hourglass-split me-1"></i>Χρειάζεται την απάντησή σας</span>
                    <div>
                        <strong><?= h($sr['requester_name']) ?></strong> σας ζητά να τον/την αντικαταστήσετε:
                    </div>
                    <div class="mt-1 small">
                        <i class="bi bi-flag-fill text-primary me-1"></i><?= h($sr['mission_title']) ?><?= trainingMissionBadgeHtml($sr) ?>
                        <span class="mx-1 text-muted">·</span>
                        <i class="bi bi-calendar3 me-1 text-muted"></i><?= formatDateTime($sr['start_time'], 'd/m/Y') ?>
                        <span class="mx-1 text-muted">·</span>
                        <i class="bi bi-clock me-1 text-muted"></i><?= formatDateTime($sr['start_time'], 'H:i') ?>–<?= formatDateTime($sr['end_time'], 'H:i') ?>
                        <?php if ($sr['location']): ?>
                            <span class="mx-1 text-muted">·</span>
                            <i class="bi bi-geo-alt me-1 text-muted"></i><?= h($sr['location']) ?>
                        <?php endif; ?>
                    </div>
                    <?php if ($sr['message']): ?>
                    <div class="mt-2 p-2 rounded" style="background:#ede7f6;font-size:.85rem;border-left:3px solid #8e44ad">
                        <i class="bi bi-quote me-1"></i><?= h($sr['message']) ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="swap-actions d-flex gap-2 flex-shrink-0">
                    <form method="post">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="respond_swap">
                        <input type="hidden" name="swap_id" value="<?= (int) $sr['id'] ?>">
                        <input type="hidden" name="response" value="accept">
                        <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-check-lg me-1"></i>Αποδοχή</button>
                    </form>
                    <form method="post" onsubmit="return confirm('Να αρνηθείτε το αίτημα αντικατάστασης;')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="respond_swap">
                        <input type="hidden" name="swap_id" value="<?= (int) $sr['id'] ?>">
                        <input type="hidden" name="response" value="decline">
                        <button type="submit" class="btn btn-sm btn-outline-danger"><i class="bi bi-x-lg me-1"></i>Άρνηση</button>
                    </form>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

        <?php foreach ($swapOutgoing as $sw): ?>
        <div class="list-group-item">
            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div class="flex-grow-1" style="min-width:min(100%, 18rem)">
                    <?php if ($sw['status'] === SWAP_ACCEPTED): ?>
                        <span class="badge bg-success mb-1"><i class="bi bi-check-circle me-1"></i>Αποδέχτηκε — αναμένει έγκριση διαχειριστή</span>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark mb-1"><i class="bi bi-hourglass-split me-1"></i>Σε αναμονή απάντησης</span>
                    <?php endif; ?>
                    <div>
                        Ζητήσατε από τον/την <strong><?= h($sw['to_volunteer_name']) ?></strong> να σας αντικαταστήσει:
                    </div>
                    <div class="mt-1 small">
                        <i class="bi bi-flag-fill text-primary me-1"></i><?= h($sw['mission_title']) ?><?= trainingMissionBadgeHtml($sw) ?>
                        <span class="mx-1 text-muted">·</span>
                        <i class="bi bi-calendar3 me-1 text-muted"></i><?= formatDateTime($sw['start_time'], 'd/m/Y') ?>
                        <span class="mx-1 text-muted">·</span>
                        <i class="bi bi-clock me-1 text-muted"></i><?= formatDateTime($sw['start_time'], 'H:i') ?>–<?= formatDateTime($sw['end_time'], 'H:i') ?>
                        <?php if ($sw['location']): ?>
                            <span class="mx-1 text-muted">·</span>
                            <i class="bi bi-geo-alt me-1 text-muted"></i><?= h($sw['location']) ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="swap-actions d-flex gap-2 flex-shrink-0">
                    <form method="post" onsubmit="return confirm('Να ακυρωθεί το αίτημα αντικατάστασης;')">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="cancel_swap">
                        <input type="hidden" name="swap_id" value="<?= (int) $sw['id'] ?>">
                        <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-x-circle me-1"></i>Ακύρωση αιτήματος</button>
                    </form>
                </div>
            </div>
        </div>
        <?php endforeach; ?>

    </div>
</div>
<?php endif; ?>

<?php
// Αποτύπωμα της χρονιάς: για διασώστες, όταν το ανοίξει ο διαχειριστής, ο οποίος
// μπορεί να το δει από πριν με ?footprint_preview=1.
$footprintPreview = get('footprint_preview') === '1' && isSystemAdmin();
if ($footprintPreview || (footprintEnabled() && footprintEligible($user))) {
    // Never on top of another popup; the claim counts only when it is shown.
    $footprintPopup = $footprintPreview || (
        empty($pendingAnnouncements)
        && empty($_SESSION['open_iris_renewal_modal'])
        && footprintClaimPopup((int) $user['id'], FOOTPRINT_YEAR, $_SESSION)
    );
    include __DIR__ . '/includes/footprint-dashboard.php';
}
?>

<?php if (!isAdmin()): ?>
    <?php $dashboardSubscriptionDays = $dashboardSubscription ? (int)floor((strtotime($dashboardSubscription['expiry_date']) - strtotime(date('Y-m-d'))) / 86400) : null; $dashboardSubscriptionColor = $dashboardSubscriptionDays === null ? 'secondary' : ($dashboardSubscriptionDays < 0 ? 'danger' : ($dashboardSubscriptionDays <= 7 ? 'danger' : ($dashboardSubscriptionDays <= 30 ? 'warning' : ($dashboardSubscriptionDays <= 90 ? 'info' : 'success')))); ?>
    <?php $dashboardIrisRequest = subscriptionIrisLatestRequest((int)$user['id']); $canDashboardIrisRenew = subscriptionIrisIsEligible($dashboardSubscription); $openDashboardIrisModal = !empty($_SESSION['open_iris_renewal_modal']); unset($_SESSION['open_iris_renewal_modal']); ?>
    <div class="card ds-widget accent-<?= $dashboardSubscriptionColor ?> mb-4" id="dashboardSubscription">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5><i class="bi bi-cash-coin text-<?= $dashboardSubscriptionColor ?> me-2"></i>Η Ετήσια Συνδρομή μου</h5>
            <div class="d-flex gap-2 flex-wrap justify-content-end"><?php if ($canDashboardIrisRenew): ?><button type="button" class="btn btn-primary btn-sm fw-bold" data-bs-toggle="modal" data-bs-target="#dashboardIrisRenewalModal"><i class="bi bi-arrow-repeat me-1"></i>Ανανέωση συνδρομής</button><form method="post" class="d-inline"><?= csrfField() ?><input type="hidden" name="action" value="report_iris_payment"><button class="btn btn-success btn-sm fw-bold" <?= !$dashboardIrisRequest || $dashboardIrisRequest['status'] !== 'PREPARED' ? 'disabled title="Επιλέξτε πρώτα τη διάρκεια ανανέωσης"' : '' ?>><i class="bi bi-check2-circle me-1"></i>Ενημέρωση πληρωμής</button></form><?php else: ?><span class="d-inline-block iris-renewal-disabled" tabindex="0" data-tooltip="Η ανανέωση ενεργοποιείται 3 μήνες πριν από τη λήξη της συνδρομής."><button type="button" class="btn btn-outline-secondary btn-sm fw-bold" disabled><i class="bi bi-arrow-repeat me-1"></i>Ανανέωση συνδρομής</button></span><?php endif; ?><a href="profile.php" class="btn btn-sm btn-outline-primary">Προφίλ</a></div>
        </div>
        <div class="card-body py-3">
            <?php if (!$dashboardSubscription): ?>
                <div class="alert alert-warning mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Δεν υπάρχει καταχωρημένη ετήσια συνδρομή. Επικοινωνήστε με τη διοίκηση.</div>
            <?php else: ?>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                    <div><strong>Λήξη: <?= formatDate($dashboardSubscription['expiry_date']) ?></strong><div class="small text-muted">Τελευταία πληρωμή: <?= formatDate($dashboardSubscription['payment_date']) ?></div></div>
                    <span class="badge bg-<?= $dashboardSubscriptionColor ?>"><?= $dashboardSubscriptionDays < 0 ? 'Ληγμένη' : ($dashboardSubscriptionDays === 0 ? 'Λήγει σήμερα' : 'Ενεργή για ' . $dashboardSubscriptionDays . ' ημέρες') ?></span>
                </div>
                <div class="progress" style="height:8px"><div class="progress-bar bg-<?= $dashboardSubscriptionColor ?>" style="width:<?= $dashboardSubscriptionDays < 0 ? 100 : min(100, max(8, round($dashboardSubscriptionDays / 365 * 100))) ?>%"></div></div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($canDashboardIrisRenew): ?>
    <div class="modal fade" id="dashboardIrisRenewalModal" tabindex="-1" aria-labelledby="dashboardIrisRenewalModalTitle" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content"><form method="post">
    <?= csrfField() ?><input type="hidden" name="action" value="prepare_iris_renewal"><div class="modal-header"><h5 class="modal-title" id="dashboardIrisRenewalModalTitle"><i class="bi bi-phone-vibrate me-2"></i>Ανανέωση με IRIS</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Κλείσιμο"></button></div>
    <div class="modal-body"><p class="mb-2">Η ανανέωση είναι διαθέσιμη έως <strong><?= subscriptionIrisRenewalDays() ?> ημέρες πριν από τη λήξη</strong> της συνδρομής, όχι νωρίτερα.</p><div class="alert alert-info"><div><strong>Πληρωμή IRIS στο ΑΦΜ:</strong> <span class="fs-5"><?= h(subscriptionIrisTaxId()) ?></span></div><?php if (subscriptionIrisPhone() !== ''): ?><div class="mt-1"><strong>ή στο τηλέφωνο:</strong> <span class="fs-5"><?= h(subscriptionIrisPhone()) ?></span></div><?php endif; ?></div><label class="form-label fw-semibold" for="dashboardIrisCoverageYears">Διάρκεια ανανέωσης</label><select class="form-select" id="dashboardIrisCoverageYears" name="coverage_years"><?php for ($dashboardIrisYear = 1; $dashboardIrisYear <= 5; $dashboardIrisYear++): ?><option value="<?= $dashboardIrisYear ?>" <?= (int)($dashboardIrisRequest['coverage_years'] ?? 1) === $dashboardIrisYear ? 'selected' : '' ?>><?= $dashboardIrisYear ?> <?= $dashboardIrisYear === 1 ? 'έτος' : 'έτη' ?></option><?php endfor; ?></select><div class="alert alert-success mt-3 mb-0"><strong>Ποσό προς πληρωμή: <span id="dashboardIrisRenewalAmount"></span></strong><div class="small mt-1"><?= number_format(subscriptionIrisAnnualAmount(), 2, ',', '.') ?> € ανά έτος.</div></div></div>
    <div class="alert alert-warning mx-3 mb-0"><i class="bi bi-exclamation-triangle-fill me-1"></i><strong>Σημαντικό:</strong> Μετά την πληρωμή IRIS, μην ξεχάσετε να πατήσετε το κουμπί «Ενημέρωση πληρωμής» στην κάρτα συνδρομής.</div>
    <?php if ($dashboardIrisRequest && $dashboardIrisRequest['status'] === 'PREPARED'): ?><div class="modal-footer"><button type="button" class="btn btn-primary fw-bold" data-bs-dismiss="modal"><i class="bi bi-check-lg me-1"></i>Κατάλαβα τις οδηγίες</button></div><?php else: ?><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Ακύρωση</button><button class="btn btn-primary fw-bold">Εμφάνιση οδηγιών IRIS</button></div><?php endif; ?></form></div></div></div>
    <script>document.addEventListener('DOMContentLoaded', () => { const years = document.getElementById('dashboardIrisCoverageYears'); const amount = document.getElementById('dashboardIrisRenewalAmount'); const annual = <?= json_encode(subscriptionIrisAnnualAmount()) ?>; const update = () => amount.textContent = (Number(years.value) * annual).toLocaleString('el-GR', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' €'; years.addEventListener('change', update); update(); <?php if ($openDashboardIrisModal): ?>bootstrap.Modal.getOrCreateInstance(document.getElementById('dashboardIrisRenewalModal')).show();<?php endif; ?> });</script>
    <?php endif; ?>
<?php endif; ?>

<?= showFlash() ?>

<?php if (!empty($liveExams)): ?>
    <?php foreach ($liveExams as $liveExam): ?>
        <?php
        $remainingMin = '';
        if (!empty($liveExam['available_until'])) {
            $secsLeft = strtotime($liveExam['available_until']) - time();
            if ($secsLeft > 0) {
                $remainingMin = ceil($secsLeft / 60);
            }
        }
        // Check if current user (volunteer) has already taken it
        $alreadyTaken = false;
        if (!isAdmin()) {
            $alreadyTaken = !canUserTakeExam($liveExam['id'], $user['id']);
        }
        ?>
        <div class="alert alert-warning border-warning shadow-sm mb-4" style="border-left: 5px solid #f59e0b !important; animation: pulse 2s infinite;">
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div>
                    <h5 class="mb-1">
                        <i class="bi bi-broadcast text-danger"></i>
                        <span class="badge bg-danger me-2">LIVE</span>
                        <?= h($liveExam['category_icon']) ?> <?= h($liveExam['title']) ?>
                    </h5>
                    <p class="mb-0 text-muted">
                        Κατηγορία: <?= h($liveExam['category_name']) ?>
                        | <?= $liveExam['questions_per_attempt'] ?> ερωτήσεις
                        | Όριο: <?= $liveExam['passing_percentage'] ?>%
                        <?php if ($remainingMin): ?>
                            | <strong class="text-danger">Απομένουν <?= $remainingMin ?> λεπτά</strong>
                        <?php endif; ?>
                    </p>
                </div>
                <div>
                    <?php if (isAdmin()): ?>
                        <span class="badge bg-success fs-6"><i class="bi bi-broadcast"></i> Σε Εξέλιξη</span>
                    <?php elseif ($alreadyTaken): ?>
                        <span class="badge bg-secondary fs-6">Ολοκληρώθηκε</span>
                    <?php elseif (!isTraineeRescuer()): ?>
                        <span class="badge bg-info fs-6">Μόνο για Εκπαιδευόμενους</span>
                    <?php else: ?>
                        <a href="exam-take.php?id=<?= $liveExam['id'] ?>" class="btn btn-danger btn-lg">
                            <i class="bi bi-play-fill"></i> Ξεκινήστε Τώρα!
                        </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<!-- Stats Cards -->
<div class="row g-3 mb-4" id="statsCards">
    <?php if (isAdmin()): ?>
        <div class="col-6 col-xl-3">
            <div class="card ds-stat h-100">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#667eea,#764ba2)">
                            <i class="bi bi-flag"></i>
                        </div>
                        <div class="flex-grow-1">
                            <div class="stat-label">Αποστολές</div>
                            <div class="stat-number"><?= $stats['missions_total'] ?></div>
                            <span class="stat-trend up">
                                <i class="bi bi-arrow-up-short"></i><?= $stats['missions_open'] ?> ανοιχτές
                            </span>
                            <canvas id="dashSparkMissions" class="stat-sparkline mt-2" height="28"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card ds-stat h-100">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#10b981,#059669)">
                            <i class="bi bi-check-circle"></i>
                        </div>
                        <div class="flex-grow-1">
                            <div class="stat-label">Ολοκληρωμένες</div>
                            <div class="stat-number"><?= $stats['missions_completed'] ?></div>
                            <span class="stat-trend up">
                                <i class="bi bi-percent"></i> <?= $stats['completion_rate'] ?>% ποσοστό
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card ds-stat h-100">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#f59e0b,#d97706)">
                            <i class="bi bi-people"></i>
                        </div>
                        <div class="flex-grow-1">
                            <div class="stat-label">Ενεργοί Εθελοντές</div>
                            <div class="stat-number"><?= $stats['volunteers_active'] ?></div>
                            <span class="stat-trend neutral">
                                <?= $stats['volunteers_active'] ?> / <?= $stats['volunteers_total'] ?> σύνολο
                            </span>
                            <canvas id="dashSparkVolunteers" class="stat-sparkline mt-2" height="28"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-xl-3">
            <div class="card ds-stat h-100">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#ef4444,#dc2626)">
                            <i class="bi bi-clock-history"></i>
                        </div>
                        <div class="flex-grow-1">
                            <div class="stat-label">Ώρες Μήνα</div>
                            <div class="stat-number"><?= number_format($stats['total_hours_this_month'], 0) ?></div>
                            <?php 
                            $hoursDiff = $stats['total_hours_this_month'] - $stats['total_hours_last_month'];
                            $hoursPercent = $stats['total_hours_last_month'] > 0 
                                ? round(($hoursDiff / $stats['total_hours_last_month']) * 100) 
                                : 0;
                            $hoursTrendCls = $hoursDiff >= 0 ? 'up' : 'down';
                            ?>
                            <span class="stat-trend <?= $hoursTrendCls ?>">
                                <i class="bi bi-arrow-<?= $hoursDiff >= 0 ? 'up' : 'down' ?>-short"></i>
                                <?= abs($hoursPercent) ?>% vs προηγ.
                            </span>
                            <canvas id="dashSparkHours" class="stat-sparkline mt-2" height="28"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php else: ?>
        <div class="col-6 col-md-6 col-lg-3">
            <div class="card ds-stat">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#667eea,#764ba2)">
                            <i class="bi bi-calendar-check"></i>
                        </div>
                        <div>
                            <div class="stat-label">Βάρδιες</div>
                            <div class="stat-number"><?= $stats['my_shifts'] ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-6 col-lg-3">
            <div class="card ds-stat">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#f59e0b,#d97706)">
                            <i class="bi bi-hourglass-split"></i>
                        </div>
                        <div>
                            <div class="stat-label">Εκκρεμείς</div>
                            <div class="stat-number"><?= $stats['pending_requests'] ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-6 col-lg-3">
            <div class="card ds-stat">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#10b981,#059669)">
                            <i class="bi bi-clock-history"></i>
                        </div>
                        <div>
                            <div class="stat-label">Ώρες</div>
                            <div class="stat-number"><?= number_format($stats['total_hours'], 1) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php if (getSetting('points_enabled', '1') === '1'): ?>
        <div class="col-6 col-md-6 col-lg-3">
            <div class="card ds-stat">
                <div class="card-body p-3">
                    <div class="d-flex align-items-start gap-3">
                        <div class="stat-icon-box" style="background:linear-gradient(135deg,#ef4444,#dc2626)">
                            <i class="bi bi-star-fill"></i>
                        </div>
                        <div>
                            <div class="stat-label">Πόντοι</div>
                            <div class="stat-number"><?= number_format($stats['total_points']) ?></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; // else (volunteer stats) ?>
</div>

<?php if (!isAdmin() && !empty($myOverdueMissions)): ?>
<!-- Overdue Missions I Am Responsible For -->
<div class="alert alert-danger shadow-sm mb-4" style="border-left: 5px solid #dc3545 !important;">
    <div class="d-flex align-items-center mb-2">
        <i class="bi bi-exclamation-triangle-fill fs-4 text-danger me-2"></i>
        <strong class="fs-5">Αποστολές σας που έχουν λήξει (<?= count($myOverdueMissions) ?>)</strong>
    </div>
    <p class="mb-3 text-danger">Είστε υπεύθυνος/η στις παρακάτω αποστολές. Ο χρόνος διεξαγωγής τους έχει παρέλθει αλλά δεν έχουν ολοκληρωθεί — ενημερώστε παρουσίες και κλείστε τις.</p>

    <div class="list-group">
        <?php foreach ($myOverdueMissions as $om): ?>
        <?php
            $capacity = (int)($om['capacity_total'] ?? 0);
            $approved = (int)($om['approved_count'] ?? 0);
            $attended = (int)($om['attended_count'] ?? 0);
            $coveragePct = $capacity > 0 ? min(100, round(($approved / $capacity) * 100)) : 0;
            $fullyCovered = $capacity > 0 && $approved >= $capacity;
            $elapsed = time() - strtotime($om['end_datetime']);
            $days = floor($elapsed / 86400);
            $hours = floor(($elapsed % 86400) / 3600);
            $et = '';
            if ($days > 0) $et .= $days . ' μέρ' . ($days == 1 ? 'α' : 'ες');
            if ($hours > 0) $et .= ($days > 0 ? ' και ' : '') . $hours . ' ώρ' . ($hours == 1 ? 'α' : 'ες');
            if (!$et) $et = 'Μόλις τώρα';
        ?>
        <div class="list-group-item list-group-item-danger">
            <div class="d-flex flex-wrap align-items-start gap-3">
                <div class="flex-grow-1">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <i class="bi bi-flag-fill"></i>
                        <strong><?= h($om['title']) ?></strong><?= trainingMissionBadgeHtml($om) ?>
                        <?= statusBadge($om['status']) ?>
                    </div>
                    <small class="d-block mt-1">
                        <?= h($om['department_name'] ?? '-') ?> &middot;
                        Λήξη: <?= formatDateTime($om['end_datetime']) ?> &middot;
                        <strong class="text-danger">πριν <?= h($et) ?></strong>
                    </small>
                    <div class="row g-2 mt-2">
                        <div class="col-sm-4">
                            <span class="badge bg-secondary"><?= (int)$om['shift_count'] ?> βάρδιες</span>
                            <span class="badge bg-primary"><?= $approved ?> εγκεκριμένοι</span>
                        </div>
                        <div class="col-sm-4">
                            <span class="badge bg-success"><?= $attended ?> παρόντες</span>
                            <?php if ((int)$om['unconfirmed_count'] > 0): ?>
                                <span class="badge bg-warning text-dark"><?= (int)$om['unconfirmed_count'] ?> χωρίς επιβεβαίωση</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-4">
                            <div class="d-flex align-items-center gap-2">
                                <small class="text-muted text-nowrap">Κάλυψη <?= $approved ?>/<?= $capacity ?></small>
                                <div class="progress flex-grow-1" style="height:8px;min-width:90px;">
                                    <div class="progress-bar bg-<?= $fullyCovered ? 'success' : 'warning' ?>"
                                         style="width:<?= $coveragePct ?>%"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <small class="d-block mt-2">
                        <i class="bi bi-arrow-right-short"></i>
                        <?php if ($om['status'] === STATUS_OPEN): ?>
                            Επόμενο βήμα: <strong>κλείστε τις αιτήσεις</strong> και μετά συμπληρώστε την αναφορά ολοκλήρωσης.
                        <?php else: ?>
                            Επόμενο βήμα: ελέγξτε τις παρουσίες και <strong>συμπληρώστε την αναφορά</strong> για να ολοκληρωθεί η αποστολή.
                        <?php endif; ?>
                    </small>
                </div>
                <div class="d-grid gap-1" style="min-width:170px;">
                    <?php if ($om['status'] === STATUS_OPEN): ?>
                    <form method="post" action="mission-view.php?id=<?= (int)$om['id'] ?>"
                          onsubmit="return confirm('Κλείσιμο αιτήσεων για αυτή την αποστολή;');">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="close">
                        <button type="submit" class="btn btn-sm btn-warning w-100">
                            <i class="bi bi-lock me-1"></i>Κλείσιμο Αιτήσεων
                        </button>
                    </form>
                    <?php else: ?>
                    <a href="mission-debrief.php?id=<?= (int)$om['id'] ?>" class="btn btn-sm btn-primary">
                        <i class="bi bi-journal-text me-1"></i>Αναφορά &amp; Ολοκλήρωση
                    </a>
                    <?php endif; ?>
                    <a href="attendance.php?mission_id=<?= (int)$om['id'] ?>" class="btn btn-sm btn-info">
                        <i class="bi bi-clipboard-check me-1"></i>Παρουσίες
                    </a>
                    <a href="mission-view.php?id=<?= (int)$om['id'] ?>" class="btn btn-sm btn-outline-danger">
                        <i class="bi bi-eye me-1"></i>Προβολή
                    </a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if (isAdmin()): ?>

<?php include __DIR__ . '/includes/training-gate-banner.php'; ?>

<?php if (!empty($overdueMissions)): ?>
<!-- Overdue Missions Alert -->
<div class="alert alert-danger shadow-sm mb-4" style="border-left: 5px solid #dc3545 !important;">
    <div class="d-flex align-items-center mb-2">
        <i class="bi bi-exclamation-triangle-fill fs-4 text-danger me-2"></i>
        <strong class="fs-5">Εκκρεμείς Αποστολές (<?= count($overdueMissions) ?>)</strong>
    </div>
    <p class="mb-3 text-danger">Οι παρακάτω αποστολές έχουν λήξει αλλά δεν έχουν ολοκληρωθεί. Μπορείτε να ενημερώσετε παρουσίες και να τις ολοκληρώσετε μαζικά.</p>
    <form method="post" id="bulkOverdueForm">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="bulk_complete_overdue">

        <div class="bg-white border rounded p-3 mb-3">
            <div class="row g-3 align-items-center">
                <div class="col-lg-5">
                    <div class="d-flex flex-wrap gap-2">
                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="toggleOverdueSelection(true)">
                            <i class="bi bi-check2-square me-1"></i>Επιλογή όλων
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="toggleOverdueSelection(false)">
                            <i class="bi bi-square me-1"></i>Καμία επιλογή
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-success" onclick="selectFullyCoveredMissions()">
                            <i class="bi bi-shield-check me-1"></i>Πλήρης κάλυψη
                        </button>
                    </div>
                    <small class="text-muted d-block mt-2">Η “Πλήρης κάλυψη” επιλέγει αποστολές όπου οι εγκεκριμένοι καλύπτουν όλη τη χωρητικότητα.</small>
                </div>
                <div class="col-lg-4">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="mark_attendance" id="bulkMarkAttendance" value="1" checked>
                        <label class="form-check-label" for="bulkMarkAttendance">Όλοι οι εγκεκριμένοι ως παρόντες</label>
                    </div>
                    <?php if (getSetting('points_enabled', '1') === '1'): ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="award_points" id="bulkAwardPoints" value="1" checked>
                        <label class="form-check-label" for="bulkAwardPoints">Απονομή πόντων όπου δεν έχουν δοθεί</label>
                    </div>
                    <?php endif; ?>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" name="complete_missions" id="bulkCompleteMissions" value="1" checked>
                        <label class="form-check-label" for="bulkCompleteMissions">Ολοκλήρωση επιλεγμένων αποστολών</label>
                    </div>
                </div>
                <div class="col-lg-3 text-lg-end">
                    <button type="submit" class="btn btn-danger"
                            onclick="return confirmBulkOverdueAction()">
                        <i class="bi bi-lightning-charge-fill me-1"></i>Μαζική ολοκλήρωση
                    </button>
                </div>
            </div>
        </div>

    <div class="list-group">
        <?php foreach ($overdueMissions as $om): ?>
        <?php
            $capacity = (int)($om['capacity_total'] ?? 0);
            $approved = (int)($om['approved_count'] ?? 0);
            $attended = (int)($om['attended_count'] ?? 0);
            $coveragePct = $capacity > 0 ? min(100, round(($approved / $capacity) * 100)) : 0;
            $fullyCovered = $capacity > 0 && $approved >= $capacity;
        ?>
        <div class="list-group-item list-group-item-danger">
            <div class="d-flex align-items-start gap-3 overdue-mission-row">
                <div class="pt-1">
                    <input class="form-check-input overdue-mission-check" type="checkbox"
                           name="mission_ids[]" value="<?= $om['id'] ?>"
                           data-fully-covered="<?= $fullyCovered ? '1' : '0' ?>">
                </div>
                <div class="flex-grow-1">
                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <i class="bi bi-flag-fill"></i>
                        <strong><?= h($om['title']) ?></strong>
                        <?= statusBadge($om['status']) ?>
                    </div>
                <br>
                <small>
                    <?= h($om['department_name'] ?? '-') ?> &middot; 
                    Λήξη: <?= formatDateTime($om['end_datetime']) ?>
                    <?php
                    $elapsed = time() - strtotime($om['end_datetime']);
                    $days = floor($elapsed / 86400);
                    $hours = floor(($elapsed % 86400) / 3600);
                    $et = '';
                    if ($days > 0) $et .= $days . ' μέρ' . ($days == 1 ? 'α' : 'ες');
                    if ($hours > 0) $et .= ($days > 0 ? ' και ' : '') . $hours . ' ώρ' . ($hours == 1 ? 'α' : 'ες');
                    if (!$et) $et = 'Μόλις τώρα';
                    ?>
                    &middot; <strong class="text-danger">πριν <?= h($et) ?></strong>
                </small>
                    <div class="row g-2 mt-2">
                        <div class="col-sm-4">
                            <span class="badge bg-secondary"><?= (int)$om['shift_count'] ?> βάρδιες</span>
                            <span class="badge bg-primary"><?= $approved ?> εγκεκριμένοι</span>
                        </div>
                        <div class="col-sm-4">
                            <span class="badge bg-success"><?= $attended ?> παρόντες</span>
                            <?php if ((int)$om['unconfirmed_count'] > 0): ?>
                                <span class="badge bg-warning text-dark"><?= (int)$om['unconfirmed_count'] ?> χωρίς επιβεβαίωση</span>
                            <?php endif; ?>
                        </div>
                        <div class="col-sm-4">
                            <div class="d-flex align-items-center gap-2">
                                <small class="text-muted text-nowrap">Κάλυψη <?= $approved ?>/<?= $capacity ?></small>
                                <div class="progress flex-grow-1" style="height:8px;min-width:90px;">
                                    <div class="progress-bar bg-<?= $fullyCovered ? 'success' : 'warning' ?>"
                                         style="width:<?= $coveragePct ?>%"></div>
                                </div>
                            </div>
                        </div>
                    </div>
            </div>
                <div class="d-grid gap-1 overdue-mission-actions" style="min-width:160px;">
                    <a href="attendance.php?mission_id=<?= $om['id'] ?>" class="btn btn-sm btn-info">
                        <i class="bi bi-clipboard-check me-1"></i>Παρουσίες
                    </a>
                    <a href="mission-view.php?id=<?= $om['id'] ?>" class="btn btn-sm btn-outline-danger">
                        <i class="bi bi-eye me-1"></i>Προβολή
                    </a>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    </form>
</div>
<?php endif; ?>

<!-- Interactive Charts & Widgets Section -->
<div id="draggableWidgets" class="widgets-container">
    <!-- Monthly Trends Chart -->
    <div class="widget-item mb-4" data-widget-id="monthly-trends">
        <div class="card ds-widget accent-blue h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-graph-up text-primary me-2"></i>Τάσεις Μηνός
                </h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <canvas id="monthlyTrendsChart" height="80"></canvas>
            </div>
        </div>
    </div>
    
    <!-- Top Volunteers Widget -->
    <div class="widget-item mb-4" data-widget-id="top-volunteers">
        <div class="card ds-widget accent-gold h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-trophy-fill text-warning me-2"></i>Κορυφαίοι Εθελοντές
                </h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body p-0">
                <?php if (empty($topVolunteers)): ?>
                    <p class="text-muted text-center py-4">Δεν υπάρχουν δεδομένα.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($topVolunteers as $idx => $vol):
                            $rankClass = $idx === 0 ? 'gold' : ($idx === 1 ? 'silver' : ($idx === 2 ? 'bronze' : 'default'));
                        ?>
                            <div class="list-group-item ds-leader-item d-flex align-items-center px-3 py-2">
                                <span class="ds-leader-rank <?= $rankClass ?> me-3"><?= $idx + 1 ?></span>
                                <div class="flex-grow-1">
                                    <strong class="d-block" style="font-size:.9rem"><?= h($vol['name']) ?></strong>
                                    <small class="text-muted">
                                        <?= number_format($vol['total_hours'], 1) ?>ω · 
                                        <?= $vol['shifts_count'] ?> βάρδιες
                                    </small>
                                </div>
                                <?php if (getSetting('points_enabled', '1') === '1'): ?>
                                <span class="badge bg-warning text-dark" style="font-size:.8rem">
                                    <i class="bi bi-star-fill me-1"></i><?= number_format($vol['total_points']) ?>
                                </span>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- Completion Rate Chart -->
    <div class="widget-item mb-4" data-widget-id="completion-rate">
        <div class="card ds-widget accent-green h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-pie-chart-fill text-success me-2"></i>Ποσοστό Ολοκλήρωσης
                </h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body d-flex justify-content-center">
                <canvas id="completionRateChart" width="300" height="300"></canvas>
            </div>
        </div>
    </div>
    
    <!-- Recent Activity Timeline -->
    <div class="widget-item mb-4" data-widget-id="recent-activity">
        <div class="card ds-widget accent-purple h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-activity text-purple me-2" style="color:#8b5cf6"></i>Πρόσφατη Δραστηριότητα
                </h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body" style="max-height: 350px; overflow-y: auto;">
                <?php
                // Fetch recent activity
                $recentActivity = dbFetchAll("
                    SELECT 
                        'mission' as type,
                        title as description,
                        created_at as timestamp,
                        status
                    FROM missions
                    WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                      AND deleted_at IS NULL AND status != 'DRAFT'
                    UNION ALL
                    SELECT 
                        'participation' as type,
                        CONCAT(u.name, ' αιτήθηκε για βάρδια') as description,
                        pr.created_at as timestamp,
                        pr.status
                    FROM participation_requests pr
                    JOIN users u ON pr.volunteer_id = u.id
                    WHERE pr.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                    ORDER BY timestamp DESC
                    LIMIT 10
                ");
                ?>
                <?php if (empty($recentActivity)): ?>
                    <p class="text-muted text-center">Δεν υπάρχει πρόσφατη δραστηριότητα.</p>
                <?php else: ?>
                    <div class="timeline">
                        <?php foreach ($recentActivity as $activity): ?>
                            <div class="d-flex mb-3">
                                <div class="me-3">
                                    <?php if ($activity['type'] === 'mission'): ?>
                                        <i class="bi bi-flag-fill text-primary"></i>
                                    <?php else: ?>
                                        <i class="bi bi-person-check-fill text-success"></i>
                                    <?php endif; ?>
                                </div>
                                <div class="flex-grow-1">
                                    <small class="text-muted"><?= formatDateTime($activity['timestamp']) ?></small>
                                    <p class="mb-1"><?= h($activity['description']) ?></p>
                                    <?= statusBadge($activity['status']) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- Recent Missions -->
    <div class="widget-item mb-4" data-widget-id="recent-missions">
        <div class="card ds-widget accent-cyan h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-flag-fill me-2" style="color:#06b6d4"></i>Πρόσφατες Αποστολές</h5>
                <div>
                    <a href="missions.php" class="btn btn-sm btn-outline-info me-1">Όλες</a>
                    <button type="button" class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this, event)">
                        <i class="bi bi-eye-slash"></i>
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($recentMissions)): ?>
                    <p class="text-muted text-center py-4">Δεν υπάρχουν αποστολές.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <tbody>
                                <?php foreach ($recentMissions as $mission): ?>
                                    <tr>
                                        <td>
                                            <a href="mission-view.php?id=<?= $mission['id'] ?>" class="text-decoration-none">
                                                <strong><?= h($mission['title']) ?></strong>
                                            </a>
                                            <br>
                                            <small class="text-muted">
                                                <?= h($mission['department_name'] ?? '-') ?> · 
                                                <?= formatDate($mission['start_datetime']) ?>
                                            </small>
                                        </td>
                                        <td class="text-end">
                                            <?= statusBadge($mission['status']) ?>
                                            <?php if (in_array($mission['status'], [STATUS_OPEN, STATUS_CLOSED]) && strtotime($mission['end_datetime']) < time()):
                                                $elapsed = time() - strtotime($mission['end_datetime']);
                                                $days = floor($elapsed / 86400);
                                                $hours = floor(($elapsed % 86400) / 3600);
                                                $et = '';
                                                if ($days > 0) $et .= $days . ' μέρ' . ($days == 1 ? 'α' : 'ες');
                                                if ($hours > 0) $et .= ($days > 0 ? ' και ' : '') . $hours . ' ώρ' . ($hours == 1 ? 'α' : 'ες');
                                                if (!$et) $et = 'Μόλις τώρα';
                                            ?>
                                                <br><span class="badge bg-danger" title="Έληξε πριν <?= h($et) ?>" data-bs-toggle="tooltip">
                                                    <i class="bi bi-clock-history me-1"></i>ΕΛΗΞΕ
                                                </span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <!-- Pending Requests -->
    <div class="widget-item mb-4" data-widget-id="pending-requests">
        <div class="card ds-widget accent-red h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-person-check-fill text-danger me-2"></i>Εκκρεμείς Αιτήσεις <?php if ($stats['pending_requests'] > 0): ?><span class="badge bg-danger ms-1"><?= $stats['pending_requests'] ?></span><?php endif; ?></h5>
                <div>
                    <a href="participations.php" class="btn btn-sm btn-outline-danger me-1">Όλες</a>
                    <button type="button" class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this, event)">
                        <i class="bi bi-eye-slash"></i>
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($pendingRequests)): ?>
                    <p class="text-muted text-center py-4">Δεν υπάρχουν εκκρεμείς αιτήσεις.</p>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <tbody>
                                <?php foreach ($pendingRequests as $request):
                                    // A request on a full shift is on the waiting list: approving it goes over the limit.
                                    $waitlisted = (int) $request['shift_approved_count'] >= (int) $request['max_volunteers'];
                                ?>
                                    <tr>
                                        <td>
                                            <strong><?= h($request['volunteer_name']) ?></strong>
                                            <?php if ($waitlisted): ?>
                                                <span class="badge bg-warning text-dark ms-1" title="Η βάρδια είναι πλήρης"><i class="bi bi-hourglass-split me-1"></i>Αναμονή</span>
                                            <?php endif; ?>
                                            <br>
                                            <small class="text-muted">
                                                <?= h($request['mission_title']) ?> ·
                                                <?= formatDateTime($request['start_time']) ?>
                                            </small>
                                        </td>
                                        <td class="text-end">
                                            <form method="post" action="participation-action.php" class="d-inline"<?= $waitlisted ? ' onsubmit="return confirm(\'Η βάρδια είναι πλήρης (' . (int) $request['shift_approved_count'] . '/' . (int) $request['max_volunteers'] . '). Έγκριση πάνω από το όριο θέσεων;\');"' : '' ?>>
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= $request['id'] ?>">
                                                <input type="hidden" name="action" value="approve">
                                                <?php if ($waitlisted): ?><input type="hidden" name="over_capacity" value="1"><?php endif; ?>
                                                <button type="submit" class="btn btn-sm btn-success" title="<?= $waitlisted ? 'Έγκριση πάνω από το όριο θέσεων' : 'Έγκριση' ?>">
                                                    <i class="bi bi-check"></i>
                                                </button>
                                            </form>
                                            <form method="post" action="participation-action.php" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="id" value="<?= $request['id'] ?>">
                                                <input type="hidden" name="action" value="reject">
                                                <button type="submit" class="btn btn-sm btn-danger" title="Απόρριψη">
                                                    <i class="bi bi-x"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
    <!-- Department Breakdown Chart (SYSTEM_ADMIN only) -->
    <div class="widget-item mb-4" data-widget-id="department-breakdown">
        <div class="card ds-widget accent-indigo h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-diagram-3 me-2" style="color:#6366f1"></i>Ανά Τμήμα
                </h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <?php if (empty($departmentBreakdown)): ?>
                    <p class="text-muted text-center py-4">Δεν υπάρχουν δεδομένα.</p>
                <?php else: ?>
                    <canvas id="departmentBreakdownChart" height="<?= max(120, count($departmentBreakdown) * 36) ?>"></canvas>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Subscriptions expiring/expired -->
    <div class="widget-item mb-4" data-widget-id="subscriptions-expiring">
        <div class="card ds-widget accent-rose h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-cash-coin me-2" style="color:#f43f5e"></i>Συνδρομές προς λήξη
                    <?php if ($subscriptionsExpiringTotal > 0): ?>
                        <span class="badge rounded-pill ms-1" style="background:#f43f5e"><?= $subscriptionsExpiringTotal ?></span>
                    <?php endif; ?>
                </h5>
                <div>
                    <a href="subscriptions.php" class="btn btn-sm btn-outline-danger me-1">Όλες</a>
                    <button type="button" class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this, event)">
                        <i class="bi bi-eye-slash"></i>
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($subscriptionsExpiring)): ?>
                    <p class="text-muted text-center py-4">Καμία συνδρομή προς λήξη.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($subscriptionsExpiring as $sub):
                            $subDays = (int) floor((strtotime($sub['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
                            $subBadgeClass = $subDays <= 7 ? 'bg-danger' : 'bg-warning text-dark';
                            $subLabel = $subDays < 0 ? 'Ληγμένη' : ($subDays === 0 ? 'Λήγει σήμερα' : ('σε ' . $subDays . ' ημέρες'));
                        ?>
                            <a href="volunteer-view.php?id=<?= (int) $sub['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-3 py-2">
                                <div>
                                    <strong style="font-size:.9rem"><?= h($sub['name']) ?></strong>
                                    <br><small class="text-muted"><?= formatDate($sub['expiry_date']) ?></small>
                                </div>
                                <span class="badge <?= $subBadgeClass ?>"><?= h($subLabel) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Πίσω στα Προαπαιτούμενα -->
    <div class="widget-item mb-4" data-widget-id="prereq-laggards">
        <div class="card ds-widget accent-amber h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-flag-fill me-2" style="color:#d97706"></i>Πίσω στα Προαπαιτούμενα</h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <h6 class="text-muted small text-uppercase mb-2">
                    Παρουσίες <?= $currentYear ?>
                    <?php if ($prereqAttendanceTotal > 0): ?>
                        <span class="badge rounded-pill bg-warning text-dark ms-1"><?= $prereqAttendanceTotal ?></span>
                        <?php if ($prereqAttendanceTotal > count($prereqAttendanceLaggards)): ?>
                            <span class="fw-normal text-lowercase">(εμφανίζονται <?= count($prereqAttendanceLaggards) ?> από <?= $prereqAttendanceTotal ?>)</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </h6>
                <?php if ($attendanceGoal <= 0): ?>
                    <p class="text-muted small mb-3">Ο στόχος παρουσιών είναι απενεργοποιημένος.</p>
                <?php elseif ($attendanceMisconfigured): ?>
                    <p class="text-warning small mb-3"><i class="bi bi-exclamation-triangle me-1"></i>Δεν έχουν οριστεί είδη αποστολών για τις παρουσίες.</p>
                <?php elseif (empty($prereqAttendanceLaggards)): ?>
                    <p class="text-success small mb-3"><i class="bi bi-check-circle me-1"></i>Όλοι καλύπτουν τον στόχο.</p>
                <?php else: ?>
                    <div class="mb-3">
                        <?php foreach ($prereqAttendanceLaggards as $lag):
                            $lagAttended = (int) $lag['attended'];
                            $lagPct = min(100, round(($lagAttended / $attendanceGoal) * 100));
                            $lagColor = $lagAttended >= 7 ? 'info' : ($lagAttended >= 4 ? 'warning' : 'danger');
                        ?>
                            <a href="volunteer-view.php?id=<?= (int) $lag['id'] ?>" class="d-block text-decoration-none text-reset mb-2">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span><?= h($lag['name']) ?></span>
                                    <span class="text-muted"><?= $lagAttended ?> / <?= $attendanceGoal ?></span>
                                </div>
                                <div class="progress" style="height:6px">
                                    <div class="progress-bar bg-<?= $lagColor ?>" style="width:<?= $lagPct ?>%"></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h6 class="text-muted small text-uppercase mb-2">
                    Ώρες Τ.Ε.Π.
                    <?php if ($prereqTepTotal > 0): ?>
                        <span class="badge rounded-pill bg-warning text-dark ms-1"><?= $prereqTepTotal ?></span>
                        <?php if ($prereqTepTotal > count($prereqTepLaggards)): ?>
                            <span class="fw-normal text-lowercase">(εμφανίζονται <?= count($prereqTepLaggards) ?> από <?= $prereqTepTotal ?>)</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </h6>
                <?php if ($tepGoal <= 0): ?>
                    <p class="text-muted small mb-0">Ο στόχος ωρών Τ.Ε.Π. είναι απενεργοποιημένος.</p>
                <?php elseif (empty($prereqTepLaggards)): ?>
                    <p class="text-success small mb-0"><i class="bi bi-check-circle me-1"></i>Όλοι καλύπτουν τον στόχο.</p>
                <?php else: ?>
                    <?php foreach ($prereqTepLaggards as $lag):
                        $lagHours = (float) $lag['hours'];
                        $lagPct = min(100, round(($lagHours / $tepGoal) * 100));
                        $lagColor = $lagHours >= 25 ? 'info' : ($lagHours >= 10 ? 'warning' : 'danger');
                    ?>
                        <a href="volunteer-view.php?id=<?= (int) $lag['id'] ?>" class="d-block text-decoration-none text-reset mb-2">
                            <div class="d-flex justify-content-between small mb-1">
                                <span><?= h($lag['name']) ?></span>
                                <span class="text-muted"><?= number_format($lagHours, 1) ?> / <?= $tepGoal ?> ώρες</span>
                            </div>
                            <div class="progress" style="height:6px">
                                <div class="progress-bar bg-<?= $lagColor ?>" style="width:<?= $lagPct ?>%"></div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Νέα Μέλη & Onboarding -->
    <div class="widget-item mb-4" data-widget-id="new-members">
        <div class="card ds-widget accent-teal h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-person-plus-fill me-2" style="color:#14b8a6"></i>Νέα Μέλη &amp; Onboarding</h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <h6 class="text-muted small text-uppercase mb-2">Πρόσφατες εγγραφές</h6>
                <?php if (empty($recentMembers)): ?>
                    <p class="text-muted small mb-3">Καμία πρόσφατη εγγραφή.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush mb-3">
                        <?php foreach ($recentMembers as $member): ?>
                            <a href="volunteer-view.php?id=<?= (int) $member['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-2 py-2">
                                <div>
                                    <strong style="font-size:.88rem"><?= h($member['name']) ?></strong>
                                    <br><small class="text-muted"><?= formatDate($member['created_at']) ?></small>
                                </div>
                                <?php if ($member['has_attended']): ?>
                                    <span class="badge bg-success">✓ έκανε βάρδια</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">καμία βάρδια ακόμα</span>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h6 class="text-muted small text-uppercase mb-2">Χρειάζονται προσοχή</h6>
                <?php if (empty($stuckMembers)): ?>
                    <p class="text-success small mb-0"><i class="bi bi-check-circle me-1"></i>Κανείς δεν χρειάζεται προσοχή.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($stuckMembers as $member): ?>
                            <a href="volunteer-view.php?id=<?= (int) $member['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-2 py-2">
                                <div>
                                    <strong style="font-size:.88rem"><?= h($member['name']) ?></strong>
                                    <br><small class="text-muted">Εγγραφή: <?= formatDate($member['created_at']) ?></small>
                                </div>
                                <span class="badge bg-warning text-dark">καμία βάρδια ακόμα</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<style>
.widgets-container {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(380px, 1fr));
    gap: 1rem;
}
.widget-item {
    min-height: 200px;
}
.draggable-card .card-header {
    cursor: move;
    cursor: grab;
    user-select: none;
}
.draggable-card .card-header:active {
    cursor: grabbing;
}
.sortable-ghost {
    opacity: 0.3;
    background: #f0f4ff;
    border: 2px dashed #667eea;
    border-radius: .85rem;
}
.sortable-drag {
    opacity: 0.85;
    box-shadow: 0 12px 40px rgba(0,0,0,.15);
}
@media (max-width: 768px) {
    .widgets-container {
        grid-template-columns: 1fr;
    }
}
</style>

<script>
// Initialize Chart.js charts
document.addEventListener('DOMContentLoaded', function() {
    // Monthly Trends Chart
    const monthlyTrendsCtx = document.getElementById('monthlyTrendsChart');
    if (monthlyTrendsCtx) {
        new Chart(monthlyTrendsCtx, {
            type: 'line',
            data: {
                labels: <?= json_encode(array_column($monthlyStats, 'month')) ?>,
                datasets: [
                    {
                        label: 'Αποστολές',
                        data: <?= json_encode(array_column($monthlyStats, 'missions')) ?>,
                        borderColor: 'rgb(54, 162, 235)',
                        backgroundColor: 'rgba(54, 162, 235, 0.1)',
                        tension: 0.4
                    },
                    {
                        label: 'Εθελοντές',
                        data: <?= json_encode(array_column($monthlyStats, 'volunteers')) ?>,
                        borderColor: 'rgb(255, 159, 64)',
                        backgroundColor: 'rgba(255, 159, 64, 0.1)',
                        tension: 0.4
                    },
                    {
                        label: 'Ώρες (x10)',
                        data: <?= json_encode(array_map(function($h) { return round($h/10); }, array_column($monthlyStats, 'hours'))) ?>,
                        borderColor: 'rgb(75, 192, 192)',
                        backgroundColor: 'rgba(75, 192, 192, 0.1)',
                        tension: 0.4
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                plugins: {
                    legend: {
                        position: 'bottom'
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true
                    }
                }
            }
        });
    }
    
    // Completion Rate Doughnut Chart
    const completionRateCtx = document.getElementById('completionRateChart');
    if (completionRateCtx) {
        const total = <?= $stats['missions_total'] ?>;
        const completed = <?= $stats['missions_completed'] ?>;
        const open = <?= $stats['missions_open'] ?>;
        const other = total - completed - open;
        
        new Chart(completionRateCtx, {
            type: 'doughnut',
            data: {
                labels: ['Ολοκληρωμένες', 'Ανοιχτές', 'Άλλες'],
                datasets: [{
                    data: [completed, open, other],
                    backgroundColor: [
                        'rgb(40, 167, 69)',
                        'rgb(0, 123, 255)',
                        'rgb(108, 117, 125)'
                    ]
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: true,
                plugins: {
                    legend: {
                        position: 'bottom'
                    }
                }
            }
        });
    }

    // Sparklines for the 3 stat cards that have a matching monthly series —
    // reuses $monthlyStats (Task 1), no extra query.
    [
        ['dashSparkMissions', <?= json_encode(array_column($monthlyStats, 'missions')) ?>, '#667eea'],
        ['dashSparkVolunteers', <?= json_encode(array_column($monthlyStats, 'volunteers')) ?>, '#f59e0b'],
        ['dashSparkHours', <?= json_encode(array_column($monthlyStats, 'hours')) ?>, '#ef4444']
    ].forEach(function (row) {
        var id = row[0], data = row[1], color = row[2];
        var ctx = document.getElementById(id);
        if (!ctx) return;
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: data.map(function () { return ''; }),
                datasets: [{
                    data: data,
                    borderColor: color,
                    backgroundColor: color + '22',
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: true,
                    tension: 0.35
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                scales: { x: { display: false }, y: { display: false } },
                plugins: { legend: { display: false }, tooltip: { enabled: false } }
            }
        });
    });

    // Department Breakdown bar chart (SYSTEM_ADMIN only). $departmentBreakdown is
    // only assigned for SYSTEM_ADMIN, so the PHP reads below must be gated too.
    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
    const deptCtx = document.getElementById('departmentBreakdownChart');
    if (deptCtx) {
        new Chart(deptCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode(array_column($departmentBreakdown, 'name')) ?>,
                datasets: [{
                    label: 'Ώρες',
                    data: <?= json_encode(array_map('floatval', array_column($departmentBreakdown, 'hours'))) ?>,
                    backgroundColor: '#6366f1',
                    borderRadius: 4
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: function (c) { return c.parsed.x.toFixed(1) + ' ώρες'; } } }
                },
                scales: { x: { beginAtZero: true } }
            }
        });
    }
    <?php endif; ?>

    // Initialize Sortable.js for draggable widgets
    const draggableContainer = document.getElementById('draggableWidgets');
    console.log('Draggable container:', draggableContainer);
    console.log('Sortable available:', typeof Sortable);
    
    if (draggableContainer && typeof Sortable !== 'undefined') {
        console.log('Initializing Sortable on widgets...');
        const sortable = new Sortable(draggableContainer, {
            animation: 200,
            handle: '.card-header',
            ghostClass: 'sortable-ghost',
            dragClass: 'sortable-drag',
            forceFallback: false,
            onStart: function(evt) {
                console.log('Drag started');
                evt.item.style.opacity = '0.8';
            },
            onEnd: function(evt) {
                console.log('Drag ended');
                evt.item.style.opacity = '1';
                // Save widget order to localStorage
                const order = Array.from(draggableContainer.children).map(el => 
                    el.getAttribute('data-widget-id')
                );
                localStorage.setItem('dashboardWidgetOrder', JSON.stringify(order));
            }
        });
        
        // Restore saved widget order
        const savedOrder = localStorage.getItem('dashboardWidgetOrder');
        if (savedOrder) {
            try {
                const order = JSON.parse(savedOrder);
                order.forEach(widgetId => {
                    const widget = draggableContainer.querySelector(`[data-widget-id="${widgetId}"]`);
                    if (widget) {
                        draggableContainer.appendChild(widget);
                    }
                });
            } catch (e) {
                console.error('Error restoring widget order:', e);
            }
        }
    }
});

// Toggle widget visibility
function toggleWidget(btn, event) {
    if (event) {
        event.preventDefault();
        event.stopPropagation();
    }
    console.log('Toggle clicked');
    const card = btn.closest('.card');
    const body = card.querySelector('.card-body');
    const icon = btn.querySelector('i');
    
    if (body.style.display === 'none') {
        body.style.display = 'block';
        icon.classList.remove('bi-eye');
        icon.classList.add('bi-eye-slash');
    } else {
        body.style.display = 'none';
        icon.classList.remove('bi-eye-slash');
        icon.classList.add('bi-eye');
    }
    
    // Save visibility state
    const widgetId = card.closest('[data-widget-id]').getAttribute('data-widget-id');
    const hidden = body.style.display === 'none';
    const hiddenWidgets = JSON.parse(localStorage.getItem('hiddenWidgets') || '[]');
    
    if (hidden && !hiddenWidgets.includes(widgetId)) {
        hiddenWidgets.push(widgetId);
    } else if (!hidden) {
        const index = hiddenWidgets.indexOf(widgetId);
        if (index > -1) hiddenWidgets.splice(index, 1);
    }
    
    localStorage.setItem('hiddenWidgets', JSON.stringify(hiddenWidgets));
}

// Restore hidden widgets on page load
document.addEventListener('DOMContentLoaded', function() {
    const hiddenWidgets = JSON.parse(localStorage.getItem('hiddenWidgets') || '[]');
    hiddenWidgets.forEach(widgetId => {
        const widget = document.querySelector(`[data-widget-id="${widgetId}"]`);
        if (widget) {
            const body = widget.querySelector('.card-body');
            const btn = widget.querySelector('.card-header button');
            const icon = btn.querySelector('i');
            
            body.style.display = 'none';
            icon.classList.remove('bi-eye-slash');
            icon.classList.add('bi-eye');
        }
    });
});
</script>
<?php endif; ?>

<!-- Customization Modal -->
<div class="modal fade" id="customizeModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title"><i class="bi bi-gear me-2"></i>Προσαρμογή Dashboard</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <h6 class="mb-3">Ορατότητα Widgets</h6>
                <div class="list-group mb-4">
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="monthly-trends" checked>
                        <div>
                            <i class="bi bi-graph-up text-primary me-2"></i>
                            <strong>Τάσεις Μηνός</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="top-volunteers" checked>
                        <div>
                            <i class="bi bi-trophy text-warning me-2"></i>
                            <strong>Κορυφαίοι Εθελοντές</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="completion-rate" checked>
                        <div>
                            <i class="bi bi-pie-chart text-success me-2"></i>
                            <strong>Ποσοστό Ολοκλήρωσης</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="recent-activity" checked>
                        <div>
                            <i class="bi bi-activity text-info me-2"></i>
                            <strong>Πρόσφατη Δραστηριότητα</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="recent-missions" checked>
                        <div>
                            <i class="bi bi-flag text-primary me-2"></i>
                            <strong>Πρόσφατες Αποστολές</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="pending-requests" checked>
                        <div>
                            <i class="bi bi-person-check text-danger me-2"></i>
                            <strong>Εκκρεμείς Αιτήσεις</strong>
                        </div>
                    </label>
                    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="department-breakdown" checked>
                        <div>
                            <i class="bi bi-diagram-3 text-primary me-2"></i>
                            <strong>Ανά Τμήμα</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                    <?php if (isAdmin()): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="subscriptions-expiring" checked>
                        <div>
                            <i class="bi bi-cash-coin text-danger me-2"></i>
                            <strong>Συνδρομές προς λήξη</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                    <?php if (isAdmin()): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="prereq-laggards" checked>
                        <div>
                            <i class="bi bi-flag-fill text-warning me-2"></i>
                            <strong>Πίσω στα Προαπαιτούμενα</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                    <?php if (isAdmin()): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="new-members" checked>
                        <div>
                            <i class="bi bi-person-plus-fill text-info me-2"></i>
                            <strong>Νέα Μέλη &amp; Onboarding</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                </div>

                <h6 class="mb-3">Ρυθμίσεις</h6>
                <button class="btn btn-outline-secondary w-100 mb-2" id="resetLayoutBtn">
                    <i class="bi bi-arrow-counterclockwise me-2"></i>Επαναφορά Διάταξης
                </button>
                <button class="btn btn-outline-danger w-100" id="clearPreferencesBtn">
                    <i class="bi bi-trash me-2"></i>Καθαρισμός Όλων των Προτιμήσεων
                </button>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Κλείσιμο</button>
                <button type="button" class="btn btn-primary" id="saveCustomizationBtn">
                    <i class="bi bi-check-lg me-2"></i>Αποθήκευση
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// Open customization modal
document.getElementById('customizeBtn')?.addEventListener('click', function() {
    // Load current visibility preferences
    const hiddenWidgets = JSON.parse(localStorage.getItem('hiddenWidgets') || '[]');
    document.querySelectorAll('[data-widget]').forEach(checkbox => {
        const widgetId = checkbox.getAttribute('data-widget');
        checkbox.checked = !hiddenWidgets.includes(widgetId);
    });
    
    new bootstrap.Modal(document.getElementById('customizeModal')).show();
});

// Save customization
document.getElementById('saveCustomizationBtn')?.addEventListener('click', function() {
    const hiddenWidgets = [];
    document.querySelectorAll('[data-widget]').forEach(checkbox => {
        const widgetId = checkbox.getAttribute('data-widget');
        const widget = document.querySelector(`[data-widget-id="${widgetId}"]`);
        
        if (!checkbox.checked) {
            hiddenWidgets.push(widgetId);
            if (widget) {
                widget.style.display = 'none';
            }
        } else {
            if (widget) {
                widget.style.display = 'block';
            }
        }
    });
    
    localStorage.setItem('hiddenWidgets', JSON.stringify(hiddenWidgets));
    bootstrap.Modal.getInstance(document.getElementById('customizeModal')).hide();
    
    // Show success message
    const alert = document.createElement('div');
    alert.className = 'alert alert-success alert-dismissible fade show position-fixed top-0 start-50 translate-middle-x mt-3';
    alert.style.zIndex = '9999';
    alert.style.top = 'var(--app-clock-h, 0px)';
    alert.innerHTML = '<i class="bi bi-check-circle me-2"></i>Οι προτιμήσεις αποθηκεύτηκαν! <button type="button" class="btn-close" data-bs-dismiss="alert"></button>';
    document.body.appendChild(alert);
    setTimeout(() => alert.remove(), 3000);
});

function toggleOverdueSelection(checked) {
    document.querySelectorAll('.overdue-mission-check').forEach(function(cb) {
        cb.checked = checked;
    });
}

function selectFullyCoveredMissions() {
    document.querySelectorAll('.overdue-mission-check').forEach(function(cb) {
        cb.checked = cb.dataset.fullyCovered === '1';
    });
}

function confirmBulkOverdueAction() {
    var selected = document.querySelectorAll('.overdue-mission-check:checked').length;
    if (!selected) {
        alert('Επιλέξτε τουλάχιστον μία εκκρεμή αποστολή.');
        return false;
    }

    var markAttendance = document.getElementById('bulkMarkAttendance')?.checked;
    var awardPoints = document.getElementById('bulkAwardPoints')?.checked;
    var completeMissions = document.getElementById('bulkCompleteMissions')?.checked;
    if (!markAttendance && !awardPoints && !completeMissions) {
        alert('Επιλέξτε τουλάχιστον μία μαζική ενέργεια.');
        return false;
    }

    var parts = [];
    if (markAttendance) parts.push('να σημειωθούν παρόντες όλοι οι εγκεκριμένοι');
    if (awardPoints) parts.push('να απονεμηθούν πόντοι όπου δεν έχουν δοθεί');
    if (completeMissions) parts.push('να ολοκληρωθούν οι αποστολές');

    return confirm('Θα εφαρμοστεί μαζική ενέργεια σε ' + selected + ' αποστολές: ' + parts.join(', ') + '.\n\nΣυνέχεια;');
}

// Reset layout
document.getElementById('resetLayoutBtn')?.addEventListener('click', function() {
    localStorage.removeItem('dashboardWidgetOrder');
    location.reload();
});

// Clear all preferences
document.getElementById('clearPreferencesBtn')?.addEventListener('click', function() {
    if (confirm('Θέλετε σίγουρα να διαγράψετε όλες τις προτιμήσεις σας;')) {
        localStorage.removeItem('dashboardWidgetOrder');
        localStorage.removeItem('hiddenWidgets');
        location.reload();
    }
});
</script>

<div class="row g-4 mt-4">
    <?php if (!isAdmin()): ?>

    <!-- Attendance Progress Bar -->
    <div class="col-12">
        <div class="card ds-widget" style="border-left: 4px solid var(--bs-<?= $attendanceColor ?>);">
            <div class="card-body py-3">
                <div class="dashboard-progress-header d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <i class="bi bi-calendar-check text-<?= $attendanceColor ?> me-1"></i>
                        <strong>Παρουσίες Αποστολών <?= $currentYear ?></strong>
                        <span class="text-muted ms-2">(στόχος: <?= $attendanceGoal ?>)</span>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-<?= $attendanceColor ?> fs-6"><?= $missionAttendance ?> / <?= $attendanceGoal ?></span>
                        <?php if ($volunteerStreak > 0): ?>
                            <span class="badge bg-dark fs-6" title="Σερί <?= $volunteerStreak ?> συνεχόμεν<?= $volunteerStreak === 1 ? 'ου μήνα' : 'ων μηνών' ?> με τουλάχιστον 1 παρουσία τον καθένα" data-bs-toggle="tooltip">🔥 <?= $volunteerStreak ?> <?= $volunteerStreak === 1 ? 'μήνας' : 'μήνες' ?></span>
                        <?php endif; ?>
                        <?php if ($missionAttendance >= $attendanceGoal): ?>
                            <i class="bi bi-check-circle-fill text-success" title="Πληροίτε τον στόχο!"></i>
                        <?php endif; ?>
                        <a href="profile.php" class="btn btn-sm btn-outline-secondary">Προφίλ</a>
                    </div>
                </div>
                <div class="progress" style="height: 20px;">
                    <div class="progress-bar bg-<?= $attendanceColor ?><?= $missionAttendance < $attendanceGoal ? ' progress-bar-striped progress-bar-animated' : '' ?>"
                         role="progressbar" style="width: <?= $attendancePct ?>%"
                         aria-valuenow="<?= $missionAttendance ?>" aria-valuemin="0" aria-valuemax="<?= $attendanceGoal ?>">
                        <?= $attendancePct ?>%
                    </div>
                </div>
                <?php if ($missionAttendance < $attendanceGoal): ?>
                    <small class="text-muted mt-1 d-block">Απομένουν <strong><?= $attendanceGoal - $missionAttendance ?></strong> παρουσίες για τον στόχο του <?= $currentYear ?></small>
                <?php else: ?>
                    <small class="text-success mt-1 d-block"><i class="bi bi-check-lg"></i> Πληροίτε την προϋπόθεση παραμονής ενεργού μέλους για το <?= $currentYear + 1 ?></small>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (isTraineeRescuer()): ?>
    <!-- Τ.Ε.Π. Hours Progress Bar (only for trainee rescuers) -->
    <div class="col-12">
        <div class="card ds-widget" style="border-left: 4px solid var(--bs-<?= $tepColor ?>);">
            <div class="card-body py-3">
                <div class="dashboard-progress-header d-flex justify-content-between align-items-center mb-2">
                    <div>
                        <i class="bi bi-hospital text-<?= $tepColor ?> me-1"></i>
                        <strong>Ώρες Τ.Ε.Π.</strong>
                        <span class="text-muted ms-2">(στόχος: <?= $tepGoal ?> ώρες)</span>
                        <span class="badge bg-secondary ms-1">Τμήμα Επειγόντων</span>
                    </div>
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-<?= $tepColor ?> fs-6"><?= number_format($tepHours, 1) ?> / <?= $tepGoal ?> ώρες</span>
                        <?php if ($tepHours >= $tepGoal): ?>
                            <i class="bi bi-check-circle-fill text-success" title="Ολοκλήρωσες τον στόχο!"></i>
                        <?php endif; ?>
                        <a href="my-participations.php" class="btn btn-sm btn-outline-secondary">Συμμετοχές</a>
                    </div>
                </div>
                <div class="progress" style="height: 20px;">
                    <div class="progress-bar bg-<?= $tepColor ?><?= $tepHours < $tepGoal ? ' progress-bar-striped progress-bar-animated' : '' ?>"
                         role="progressbar" style="width: <?= $tepPct ?>%"
                         aria-valuenow="<?= $tepHours ?>" aria-valuemin="0" aria-valuemax="<?= $tepGoal ?>">
                        <?= $tepPct ?>%
                    </div>
                </div>
                <?php if ($tepHours < $tepGoal): ?>
                    <small class="text-muted mt-1 d-block">Απομένουν <strong><?= number_format($tepGoal - $tepHours, 1) ?></strong> ώρες από τις <?= $tepGoal ?> απαιτούμενες για αποστολές Τ.Ε.Π.</small>
                <?php else: ?>
                    <small class="text-success mt-1 d-block"><i class="bi bi-check-lg"></i> Έχετε ολοκληρώσει τον στόχο των <?= $tepGoal ?> ωρών Τ.Ε.Π.!</small>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; // isTraineeRescuer ?>

    <!-- Rank + Achievements + Quick Actions -->
    <div class="col-md-4">
        <div class="card ds-widget accent-purple h-100">
            <div class="card-header">
                <h5><i class="bi bi-trophy text-warning me-2"></i>Κατάταξη</h5>
            </div>
            <div class="card-body text-center py-4">
                <?php if ($leaderboardRank > 0): ?>
                <div style="font-size:2.8rem; font-weight:800; color:#7c3aed; line-height:1;">#<?= $leaderboardRank ?></div>
                <div class="text-muted mt-1">από <?= $leaderboardTotal ?> εθελοντές</div>
                <div class="text-muted small">βάσει ωρών εθελοντισμού</div>
                <div class="mt-3">
                    <span class="badge bg-primary fs-6">
                        <i class="bi bi-clock-fill me-1"></i><?= number_format($leaderboardHours, 1) ?> ώρες
                    </span>
                </div>
                <?php else: ?>
                <div style="font-size:2.8rem; font-weight:800; color:#7c3aed; line-height:1;">—</div>
                <div class="text-muted mt-1">Δεν έχεις ακόμη καταγεγραμμένες ώρες</div>
                <div class="text-muted small">η κατάταξη είναι βάσει ωρών εθελοντισμού</div>
                <?php endif; ?>
                <?php if (getSetting('points_enabled', '1') === '1'): ?>
                <div class="mt-3">
                    <span class="badge bg-warning text-dark fs-6">
                        <i class="bi bi-star-fill me-1"></i><?= number_format($user['total_points'] ?? 0) ?> πόντοι
                    </span>
                </div>
                <?php endif; ?>
                <a href="leaderboard.php" class="btn btn-sm btn-outline-secondary mt-3">Κατάταξη πόντων</a>
            </div>
        </div>
    </div>

    <?php if (getSetting('achievements_enabled', '1') === '1'): ?>
    <div class="col-md-4">
        <div class="card ds-widget accent-gold h-100">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-award text-warning me-2"></i>Επιτεύγματα</h5>
                <a href="achievements.php" class="btn btn-sm btn-outline-warning">Όλα</a>
            </div>
            <div class="card-body">
                <?php if (empty($recentAchievements)): ?>
                    <p class="text-muted text-center py-2 mb-0">Δεν έχετε επιτεύγματα ακόμα.</p>
                <?php else: ?>
                    <?php foreach ($recentAchievements as $ach): ?>
                    <div class="d-flex align-items-center gap-2 mb-2">
                        <span style="font-size:1.4rem;"><?= h($ach['icon']) ?></span>
                        <div>
                            <div class="fw-semibold small"><?= h($ach['name']) ?></div>
                            <div class="text-muted" style="font-size:.75rem;"><?= formatDate($ach['earned_at']) ?></div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                <?php endif; ?>
                <?php if ($nextAchievement): ?>
                    <hr class="my-2">
                    <div class="text-muted small mb-1">Επόμενο:</div>
                    <div class="d-flex align-items-center gap-2">
                        <span style="font-size:1.2rem; opacity:.45;"><?= h($nextAchievement['icon']) ?></span>
                        <div>
                            <div class="fw-semibold small text-muted"><?= h($nextAchievement['name']) ?></div>
                            <div style="font-size:.75rem;" class="text-muted"><?= number_format($nextAchievement['required_points']) ?> πόντοι</div>
                        </div>
                        <?php $ptsNeeded = max(0, $nextAchievement['required_points'] - ($user['total_points'] ?? 0)); ?>
                        <span class="badge bg-light text-dark ms-auto"><?= number_format($ptsNeeded) ?> ακόμα</span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; // achievements_enabled ?>

    <div class="col-md-4">
        <div class="card ds-widget h-100">
            <div class="card-header">
                <h5><i class="bi bi-lightning-charge text-primary me-2"></i>Γρήγορες Ενέργειες</h5>
            </div>
            <div class="card-body d-flex flex-column gap-2 py-3">
                <a href="missions.php" class="btn btn-outline-success w-100 text-start">
                    <i class="bi bi-flag me-2"></i>Βρες Αποστολή
                </a>
                <a href="my-participations.php" class="btn btn-outline-primary w-100 text-start">
                    <i class="bi bi-list-check me-2"></i>Ιστορικό Συμμετοχών
                </a>
                <?php if (getSetting('points_enabled', '1') === '1'): ?>
                <a href="leaderboard.php" class="btn btn-outline-warning w-100 text-start">
                    <i class="bi bi-trophy me-2"></i>Leaderboard
                </a>
                <?php endif; ?>
                <?php if (getSetting('achievements_enabled', '1') === '1'): ?>
                <a href="achievements.php" class="btn btn-outline-secondary w-100 text-start">
                    <i class="bi bi-award me-2"></i>Τα Επιτεύγματά μου
                </a>
                <?php endif; ?>
                <a href="profile.php" class="btn btn-outline-dark w-100 text-start">
                    <i class="bi bi-person-circle me-2"></i>Το Προφίλ μου
                </a>
            </div>
        </div>
    </div>

        <!-- My Upcoming Shifts -->
        <div class="col-lg-6">
            <div class="card ds-widget accent-blue h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5><i class="bi bi-calendar-event text-primary me-2"></i>Επόμενες Βάρδιες</h5>
                    <a href="my-participations.php" class="btn btn-sm btn-outline-primary">Όλες</a>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($myShifts)): ?>
                        <div class="text-center py-5">
                            <i class="bi bi-calendar-x text-muted" style="font-size:2.5rem;opacity:.3"></i>
                            <p class="text-muted mt-2 mb-0">Δεν έχετε προγραμματισμένες βάρδιες.</p>
                        </div>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($myShifts as $shift): ?>
                                <div class="list-group-item volunteer-shift-card">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <strong><?= h($shift['mission_title']) ?></strong><?= trainingMissionBadgeHtml($shift) ?>
                                            <br>
                                            <small class="text-muted">
                                                <i class="bi bi-geo-alt"></i> <?= h($shift['location']) ?>
                                            </small>
                                        </div>
                                        <div class="text-end">
                                            <span class="badge bg-primary">
                                                <?= formatDateTime($shift['start_time'], 'd/m H:i') ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <!-- Available Missions -->
        <div class="col-lg-6">
            <div class="card ds-widget accent-green h-100">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5><i class="bi bi-flag-fill text-success me-2"></i>Διαθέσιμες Αποστολές</h5>
                    <a href="missions.php" class="btn btn-sm btn-outline-success">Όλες</a>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($availableMissions)): ?>
                        <div class="text-center py-5">
                            <i class="bi bi-flag text-muted" style="font-size:2.5rem;opacity:.3"></i>
                            <p class="text-muted mt-2 mb-0">Δεν υπάρχουν διαθέσιμες αποστολές.</p>
                        </div>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($availableMissions as $mission): ?>
                                <a href="mission-view.php?id=<?= $mission['id'] ?>" class="list-group-item list-group-item-action volunteer-shift-card" style="border-left-color:#10b981">
                                    <div class="d-flex justify-content-between align-items-start">
                                        <div>
                                            <strong><?= h($mission['title']) ?></strong><?= trainingMissionBadgeHtml($mission) ?>
                                            <br>
                                            <small class="text-muted">
                                                <?= h($mission['department_name'] ?? '-') ?> · 
                                                <?= $mission['shift_count'] ?> βάρδιες
                                            </small>
                                        </div>
                                        <span class="badge bg-success">
                                            <?= formatDate($mission['start_datetime']) ?>
                                        </span>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
