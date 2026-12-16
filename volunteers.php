<?php
/**
 * VolunteerOps - Volunteers Management
 */

require_once __DIR__ . '/bootstrap.php';
requirePermission('volunteers_manage');

$user = getCurrentUser();

// Guests (partner-org accounts, is_external=1) tab — separates them from the
// org's own volunteers, which is the default view (previously they were
// mixed together undifferentiated in the same list).
$isGuestTab = get('is_external', '') === '1';
$pageTitle = $isGuestTab ? 'Επισκέπτες' : 'Εθελοντές';

// Within the guest tab, is_external mixes two very different lifespans:
// persistent partner-org accounts and disposable single-mission walk-up
// Mission Visitors (see visitor-join.php). Sub-filter only shown/applied on
// that tab so the plain volunteers list is unaffected.
$guestKind = $isGuestTab ? get('guest_kind', '') : '';

// Filters
$search = get('search', '');
$volunteerType = get('volunteer_type', '');
$cohortYear = get('cohort_year', '');
$departmentId = get('department_id', '');
$warehouseId = get('warehouse_id', '');
$status = get('status', '');
$skillId = (int) get('skill_id', 0);
$teamFilter = get('team_id', '');
// Clickable column headers (sortLink() further down) all write to these same
// sort/dir params, so the "Ταξινόμηση" dropdown below and the header links
// stay in sync — whichever one the admin used last wins.
$allowedSorts = ['name', 'team', 'role', 'department', 'warehouse', 'cohort_year', 'shifts'];
$sort = in_array(get('sort', 'name'), $allowedSorts, true) ? get('sort', 'name') : 'name';
$sortDir = strtolower(get('dir', '')) === 'desc' ? 'DESC' : 'ASC';
// K9 handlers — the question an admin asks while staffing a search mission
// ("who can bring a dog?"), so it filters on both tabs, volunteers and guests.
$dogHandler = get('dog_handler', '') === '1';
$page = max(1, (int) get('page', 1));
$allowedPerPage = [10, 20, 30, 50, 100];
$perPage = (int) get('per_page', 50);
if (!in_array($perPage, $allowedPerPage)) $perPage = 50;

// Build query — always show active users that haven't been soft-deleted
$where = ['u.is_active = 1', 'u.deleted_at IS NULL', 'u.is_external = ?'];
$params = [$isGuestTab ? 1 : 0];

if ($guestKind === 'partner') {
    $where[] = 'u.is_mission_visitor = 0';
} elseif ($guestKind === 'visitor') {
    $where[] = 'u.is_mission_visitor = 1';
}

if ($search) {
    $where[] = "(u.name LIKE ? OR u.email LIKE ? OR u.phone LIKE ?)";
    $params[] = '%' . dbEscape($search) . '%';
    $params[] = '%' . dbEscape($search) . '%';
    $params[] = '%' . dbEscape($search) . '%';
}

if ($volunteerType) {
    $where[] = "u.volunteer_type = ?";
    $params[] = $volunteerType;
}

if ($cohortYear) {
    $where[] = "u.cohort_year = ?";
    $params[] = $cohortYear;
}

if ($departmentId) {
    $where[] = "u.department_id = ?";
    $params[] = $departmentId;
}

if ($warehouseId) {
    $where[] = "u.warehouse_id = ?";
    $params[] = $warehouseId;
}

if ($dogHandler) {
    $where[] = "u.is_dog_handler = 1";
}

// Team/org filter. Prefixed value ("team:2" / "tag:3") because a guest can
// be classified through EITHER table — real data has both in live use (a
// registered partner org sits in volunteer_teams same as internal teams,
// while an ad hoc walk-up visitor gets a mission_visitor_tags row instead),
// so the guest tab can't assume just one, unlike the plain volunteer tab
// (confirmed: no is_external=0 user has ever had mission_visitor_tag_id
// set). Same COALESCE(vt.name, mvt.label) this page already reads for the
// name-badge below.
if ($teamFilter !== '') {
    [$teamFilterType, $teamFilterId] = array_pad(explode(':', $teamFilter, 2), 2, '');
    if ($teamFilterType === 'tag') {
        $where[] = "u.mission_visitor_tag_id = ?";
        $params[] = (int) $teamFilterId;
    } elseif ($teamFilterType === 'team') {
        $where[] = "u.volunteer_team_id = ?";
        $params[] = (int) $teamFilterId;
    }
}

// Skill filter — JOIN user_skills when a skill is selected
$skillJoin = '';
if ($skillId) {
    $skillJoin = "INNER JOIN user_skills usk ON usk.user_id = u.id AND usk.skill_id = ?";
    array_unshift($params, $skillId);
}

// Dept admins see only their department (Σώμα); branch admins see only their
// own branch (Παράρτημα) — independent axes, same scoping pattern.
if ($user['role'] === ROLE_DEPARTMENT_ADMIN) {
    $where[] = "u.department_id = ?";
    $params[] = $user['department_id'];
} elseif ($user['role'] === ROLE_BRANCH_ADMIN) {
    $where[] = "u.warehouse_id = ?";
    $params[] = $user['warehouse_id'];
}

$whereClause = implode(' AND ', $where);
$volunteerSurnameOrder = "LOWER(TRIM(SUBSTRING_INDEX(TRIM(u.name), ' ', 1)))";
$volunteerNameOrder = "LOWER(TRIM(u.name))";
$volunteerTieBreak = "{$volunteerSurnameOrder} ASC, {$volunteerNameOrder} ASC, u.id ASC";

// Column-header sort (sortLink() further down). department_name,
// warehouse_name, home_team_name, shifts_count are all SELECT aliases below —
// MySQL resolves an ORDER BY against them fine, same as the pre-existing
// "team" branch already relied on.
$orderBy = match ($sort) {
    // NULLS-last: an unassigned volunteer/guest sorting to the very top of a
    // "sort by X" view is the one case actually worth special-casing here —
    // everyone else already reads fine on a plain direction.
    'team'        => "(home_team_name IS NULL) ASC, LOWER(home_team_name) $sortDir, $volunteerTieBreak",
    'role'        => "u.role $sortDir, $volunteerTieBreak",
    'department'  => "(department_name IS NULL) ASC, LOWER(department_name) $sortDir, $volunteerTieBreak",
    'warehouse'   => "(warehouse_name IS NULL) ASC, LOWER(warehouse_name) $sortDir, $volunteerTieBreak",
    'cohort_year' => "(u.cohort_year IS NULL) ASC, u.cohort_year $sortDir, $volunteerTieBreak",
    'shifts'      => "shifts_count $sortDir, $volunteerTieBreak",
    default       => "{$volunteerSurnameOrder} $sortDir, {$volunteerNameOrder} $sortDir, u.id ASC",
};

// Count total
$total = dbFetchValue("SELECT COUNT(*) FROM users u $skillJoin WHERE $whereClause", $params);
$pagination = paginate($total, $page, $perPage);

// Get volunteers (optimized with JOINs)
$volunteers = dbFetchAll(
    "SELECT u.*, d.name as department_name, wh.name as warehouse_name,
            vp.name as position_name,
            cr.name as custom_role_name, cr.color as custom_role_color,
            COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color,
            COALESCE(pr_stats.shifts_count, 0) as shifts_count,
            COALESCE(pr_stats.total_hours, 0) as total_hours
     FROM users u
     $skillJoin
     LEFT JOIN departments d ON u.department_id = d.id
     LEFT JOIN departments wh ON u.warehouse_id = wh.id
     LEFT JOIN volunteer_positions vp ON u.position_id = vp.id
     LEFT JOIN custom_roles cr ON u.custom_role_id = cr.id
     LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
     LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
     LEFT JOIN (
         SELECT volunteer_id, 
                COUNT(*) as shifts_count,
                COALESCE(SUM(actual_hours), 0) as total_hours
         FROM participation_requests 
         WHERE (status = ? OR attended = 1) AND is_training = 0
         GROUP BY volunteer_id
     ) pr_stats ON u.id = pr_stats.volunteer_id
     WHERE $whereClause
     ORDER BY $orderBy
     LIMIT {$pagination['offset']}, {$pagination['per_page']}",
    array_merge([PARTICIPATION_APPROVED], $params)
);

// Get departments for filter
$departments = dbFetchAll("SELECT id, name FROM departments ORDER BY name");

// Get σειρές (cohort years) for filter — lets the admin tell last year's
// trainees apart from this year's new ones when both are TRAINEE_RESCUER.
$cohortYears = dbFetchAll("SELECT DISTINCT cohort_year FROM users WHERE cohort_year IS NOT NULL ORDER BY cohort_year DESC");

// Get warehouses for filter
$warehouses = dbFetchAll("SELECT id, name FROM departments WHERE has_inventory = 1 AND is_active = 1 ORDER BY name");

// Get all skills for filter dropdown (grouped)
$allSkillsForFilter = dbFetchAll("SELECT * FROM skills ORDER BY category, name");

// Team/org filter options — see the $teamFilter WHERE clause above for why
// both sources are offered on the guest tab but only volunteer_teams on the
// plain one.
$teamsForFilter = array_map(fn($t) => ['value' => 'team:' . $t['id'], 'name' => $t['name']],
    dbFetchAll("SELECT id, name FROM volunteer_teams ORDER BY name"));
if ($isGuestTab) {
    $teamsForFilter = array_merge($teamsForFilter, array_map(fn($t) => ['value' => 'tag:' . $t['id'], 'name' => $t['name']],
        dbFetchAll("SELECT id, label AS name FROM mission_visitor_tags ORDER BY label")));
}

// Handle actions
if (isPost()) {
    verifyCsrf();
    $action = post('action');
    $userId = post('user_id');
    
    switch ($action) {
        case 'toggle_active':
            $targetUser = dbFetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
            if ($targetUser) {
                // Can't deactivate self or higher roles
                if ($targetUser['id'] == $user['id']) {
                    setFlash('error', 'Δεν μπορείτε να απενεργοποιήσετε τον εαυτό σας.');
                } elseif ($targetUser['role'] === ROLE_SYSTEM_ADMIN && $user['role'] !== ROLE_SYSTEM_ADMIN) {
                    setFlash('error', 'Δεν έχετε δικαίωμα σε αυτή την ενέργεια.');
                } else {
                    $newStatus = $targetUser['is_active'] ? 0 : 1;
                    dbExecute("UPDATE users SET is_active = ?, updated_at = NOW() WHERE id = ?", [$newStatus, $userId]);
                    logAudit($newStatus ? 'activate_user' : 'deactivate_user', 'users', $userId);
                    setFlash('success', $newStatus ? 'Ο χρήστης ενεργοποιήθηκε.' : 'Ο χρήστης απενεργοποιήθηκε.');
                }
            }
            break;
            
        case 'change_role':
            $newRole = post('new_role');
            $targetUser = dbFetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
            
            if ($targetUser && in_array($newRole, [ROLE_VOLUNTEER, ROLE_SHIFT_LEADER, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN, ROLE_SYSTEM_ADMIN])) {
                // Only system admin can create other system admins
                if ($newRole === ROLE_SYSTEM_ADMIN && $user['role'] !== ROLE_SYSTEM_ADMIN) {
                    setFlash('error', 'Μόνο διαχειριστές συστήματος μπορούν να δημιουργήσουν άλλους.');
                } elseif ($targetUser['id'] == $user['id']) {
                    setFlash('error', 'Δεν μπορείτε να αλλάξετε τον δικό σας ρόλο.');
                } else {
                    dbExecute("UPDATE users SET role = ?, updated_at = NOW() WHERE id = ?", [$newRole, $userId]);
                    logAudit('change_role', 'users', $userId, "New role: $newRole");
                    setFlash('success', 'Ο ρόλος άλλαξε.');
                }
            }
            break;
            
        case 'promote_to_rescuer':
            $targetUser = dbFetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
            if (!$targetUser) {
                setFlash('error', 'Ο χρήστης δεν βρέθηκε.');
            } elseif (($targetUser['volunteer_type'] ?? VTYPE_RESCUER) !== VTYPE_TRAINEE) {
                setFlash('error', 'Ο χρήστης δεν είναι εκπαιδευόμενος εθελοντής.');
            } else {
                dbExecute("UPDATE users SET volunteer_type = ?, updated_at = NOW() WHERE id = ?", [VTYPE_RESCUER, $userId]);
                logAudit('promote_to_rescuer', 'users', $userId);
                sendNotification($userId, 'Συγχαρητήρια!', 'Προαχθήκατε σε Εθελοντή Διασώστη.', 'success');
                setFlash('success', 'Ο/Η ' . h($targetUser['name']) . ' προάχθηκε σε Εθελοντή Διασώστη.');
            }
            break;

        case 'change_department':
            $newDeptId = post('new_department_id');
            dbExecute("UPDATE users SET department_id = ?, updated_at = NOW() WHERE id = ?", [$newDeptId ?: null, $userId]);
            logAudit('change_department', 'users', $userId);
            setFlash('success', 'Το τμήμα άλλαξε.');
            break;

        case 'delete_user':
            if ($user['role'] !== ROLE_SYSTEM_ADMIN) {
                setFlash('error', 'Δεν έχετε δικαίωμα σε αυτή την ενέργεια.');
                break;
            }
            $targetUser = dbFetchOne("SELECT * FROM users WHERE id = ? AND deleted_at IS NULL", [$userId]);
            if ($targetUser) {
                if ($targetUser['id'] == $user['id']) {
                    setFlash('error', 'Δεν μπορείτε να διαγράψετε τον εαυτό σας.');
                } elseif ($targetUser['role'] === ROLE_SYSTEM_ADMIN) {
                    setFlash('error', 'Δεν μπορείτε να διαγράψετε διαχειριστή συστήματος.');
                } else {
                    dbExecute(
                        "UPDATE users SET deleted_at = NOW(), deleted_by = ?, is_active = 0, updated_at = NOW() WHERE id = ?",
                        [$user['id'], $userId]
                    );
                    logAudit('soft_delete_user', 'users', $userId);
                    setFlash('success', 'Ο χρήστης διαγράφηκε. Τα δεδομένα του διατηρούνται.');
                }
            } else {
                setFlash('error', 'Ο χρήστης δεν βρέθηκε.');
            }
            break;

        case 'approve_registration':
            if (!isSystemAdmin()) {
                setFlash('error', 'Δεν έχετε δικαίωμα σε αυτή την ενέργεια.');
                break;
            }
            $targetUser = dbFetchOne("SELECT * FROM users WHERE id = ? AND deleted_at IS NULL", [$userId]);
            if ($targetUser && $targetUser['approval_status'] === APPROVAL_PENDING) {
                dbExecute(
                    "UPDATE users SET approval_status = ?, is_active = 1, updated_at = NOW() WHERE id = ?",
                    [APPROVAL_APPROVED, $userId]
                );
                // Notify user (in-app)
                sendNotification($userId, 'Η εγγραφή σας εγκρίθηκε!', 'Καλωσήρθατε! Ο λογαριασμός σας εγκρίθηκε. Μπορείτε τώρα να συνδεθείτε.', 'success');
                // Email notification
                $appName = getSetting('app_name', 'VolunteerOps');
                $proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                $host    = $_SERVER['HTTP_HOST'] ?? 'localhost';
                $path    = dirname($_SERVER['SCRIPT_NAME'] ?? '/volunteerops');
                $baseUrl = getSetting('app_url', $proto . '://' . $host . rtrim($path, '/'));
                $loginUrl = rtrim($baseUrl, '/') . '/login.php';
                $body = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px">
  <h2 style="color:#27ae60">✅ Η εγγραφή σας εγκρίθηκε!</h2>
  <p>Γεια σας <strong>' . htmlspecialchars($targetUser['name']) . '</strong>,</p>
  <p>Ο λογαριασμός σας στο <strong>' . htmlspecialchars($appName) . '</strong> εγκρίθηκε από τον διαχειριστή.</p>
  <p style="text-align:center;margin:2rem 0">
    <a href="' . $loginUrl . '" style="background:#27ae60;color:white;padding:14px 32px;text-decoration:none;border-radius:6px;display:inline-block">
      Σύνδεση τώρα
    </a>
  </p>
</div>';
                sendEmail($targetUser['email'], 'Η εγγραφή σας εγκρίθηκε — ' . $appName, $body);
                logAudit('approve_registration', 'users', $userId);
                setFlash('success', 'Η εγγραφή του ' . h($targetUser['name']) . ' εγκρίθηκε και ειδοποιήθηκε.');
            }
            break;

        case 'reject_registration':
            if (!isSystemAdmin()) {
                setFlash('error', 'Δεν έχετε δικαίωμα σε αυτή την ενέργεια.');
                break;
            }
            $targetUser = dbFetchOne("SELECT * FROM users WHERE id = ? AND deleted_at IS NULL", [$userId]);
            if ($targetUser && $targetUser['approval_status'] === APPROVAL_PENDING) {
                dbExecute(
                    "UPDATE users SET approval_status = ?, is_active = 0, updated_at = NOW() WHERE id = ?",
                    [APPROVAL_REJECTED, $userId]
                );
                $appName = getSetting('app_name', 'VolunteerOps');
                $body = '<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px">
  <h2 style="color:#e74c3c">Αίτηση εγγραφής</h2>
  <p>Γεια σας <strong>' . htmlspecialchars($targetUser['name']) . '</strong>,</p>
  <p>Λυπούμαστε, η αίτηση εγγραφής σας στο <strong>' . htmlspecialchars($appName) . '</strong> δεν εγκρίθηκε. Για περισσότερες πληροφορίες επικοινωνήστε με τον διαχειριστή.</p>
</div>';
                sendEmail($targetUser['email'], 'Αίτηση εγγραφής — ' . $appName, $body);
                logAudit('reject_registration', 'users', $userId);
                setFlash('warning', 'Η εγγραφή του ' . h($targetUser['name']) . ' απορρίφθηκε.');
            }
            break;
    }
    
    redirect('volunteers.php?' . http_build_query($_GET));
}

// Pending approval users (for system admin only)
$pendingUsers = [];
if (isSystemAdmin()) {
    $pendingUsers = dbFetchAll(
        "SELECT u.*, d.name as department_name
         FROM users u
         LEFT JOIN departments d ON u.department_id = d.id
         WHERE u.approval_status = ? AND u.email_verified_at IS NOT NULL AND u.deleted_at IS NULL
         ORDER BY LOWER(TRIM(SUBSTRING_INDEX(TRIM(u.name), ' ', 1))) ASC, LOWER(TRIM(u.name)) ASC, u.id ASC",
        [APPROVAL_PENDING]
    );
}

include __DIR__ . '/includes/header.php';
?>

<style>
.table { font-size: 0.82rem; }
.table th { font-size: 0.78rem; text-transform: uppercase; letter-spacing: 0.3px; padding: 6px 8px !important; }
.table td { padding: 5px 8px !important; }
.badge { font-size: 0.72rem; }
.btn-sm { font-size: 0.75rem; padding: 2px 8px; }
.dropdown-menu { font-size: 0.82rem; }
@media (max-width: 767.98px) {
    .volunteers-page-header {
        flex-direction: column;
        align-items: stretch !important;
        gap: .75rem;
    }
    .volunteers-page-actions {
        display: grid !important;
        grid-template-columns: 1fr;
    }
    .volunteers-page-actions .btn { width: 100%; }
    .pending-registrations-header {
        flex-wrap: wrap;
        align-items: flex-start !important;
    }
    .pending-registrations-header small {
        flex-basis: 100%;
        margin-left: 0 !important;
    }
    .volunteers-table,
    .volunteers-table tbody,
    .pending-registrations-table,
    .pending-registrations-table tbody { display: block; width: 100%; }
    .volunteers-table thead,
    .pending-registrations-table thead { display: none; }
    .volunteers-table tbody,
    .pending-registrations-table tbody {
        display: grid;
        gap: .75rem;
        padding: .75rem;
    }
    .volunteers-table tr,
    .pending-registrations-table tr {
        display: block;
        border: 1px solid var(--bs-border-color);
        border-radius: .75rem;
        background: var(--bs-body-bg);
        padding: .25rem .85rem;
        box-shadow: 0 .125rem .25rem rgba(0, 0, 0, .04);
    }
    .volunteers-table tr.table-secondary { background: var(--bs-secondary-bg); }
    .volunteers-table td,
    .pending-registrations-table td {
        display: block;
        position: relative;
        width: 100%;
        min-height: 2.6rem;
        padding: .65rem 0 .65rem 38% !important;
        text-align: right !important;
        border-bottom: 1px solid var(--bs-border-color);
        overflow-wrap: anywhere;
    }
    .volunteers-table td:last-child,
    .pending-registrations-table td:last-child { border-bottom: 0; }
    .volunteers-table td::before,
    .pending-registrations-table td::before {
        content: attr(data-label);
        position: absolute;
        top: .65rem;
        left: 0;
        width: 34%;
        color: var(--bs-secondary-color);
        font-weight: 600;
        text-align: left;
    }
    .volunteers-table .badge,
    .pending-registrations-table .badge { white-space: normal; }
    .volunteers-table .mobile-card-actions > .dropdown { display: inline-block; }
}
</style>

<div class="d-flex justify-content-between align-items-center mb-4 volunteers-page-header">
    <h1 class="h3 mb-0">
        <i class="bi bi-people me-2"></i><?= h($pageTitle) ?>
    </h1>
    <div class="d-flex gap-2 volunteers-page-actions">
        <a href="import-volunteers.php" class="btn btn-outline-primary">
            <i class="bi bi-upload me-1"></i>Εισαγωγή CSV
        </a>
        <a href="exports/export-volunteers.php?<?= h(http_build_query($_GET)) ?>"
           class="btn btn-outline-success">
            <i class="bi bi-download me-1"></i>Εξαγωγή CSV
        </a>
        <a href="volunteer-form.php" class="btn btn-primary">
            <i class="bi bi-plus-lg me-1"></i>Νέος Εθελοντής
        </a>
    </div>
</div>

<ul class="nav nav-tabs mb-4">
    <li class="nav-item">
        <a class="nav-link<?= !$isGuestTab ? ' active' : '' ?>" href="volunteers.php">
            <i class="bi bi-people me-1"></i>Εθελοντές
        </a>
    </li>
    <li class="nav-item">
        <a class="nav-link<?= $isGuestTab ? ' active' : '' ?>" href="volunteers.php?is_external=1">
            <i class="bi bi-globe2 me-1"></i>Επισκέπτες
        </a>
    </li>
</ul>

<?php if (!empty($pendingUsers)): ?>
<!-- Pending Registration Approvals -->
<div class="card border-warning mb-4">
    <div class="card-header bg-warning text-dark d-flex align-items-center gap-2 pending-registrations-header">
        <i class="bi bi-hourglass-split"></i>
        <strong>Αναμονή Έγκρισης Εγγραφής</strong>
        <span class="badge bg-dark ms-1"><?= count($pendingUsers) ?></span>
        <small class="ms-auto">Οι παρακάτω χρήστες επιβεβαίωσαν το email τους και αναμένουν έγκριση</small>
    </div>
    <div class="card-body p-0">
        <table class="table table-sm table-hover mb-0 pending-registrations-table">
            <thead class="table-light">
                <tr>
                    <th>Όνομα / Email</th>
                    <th>Τηλέφωνο</th>
                    <th>Τμήμα</th>
                    <th>Εγγραφή</th>
                    <th class="text-end">Ενέργειες</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($pendingUsers as $pu): ?>
                <tr>
                    <td data-label="Όνομα / Email">
                        <strong><?= h($pu['name']) ?></strong><br>
                        <small class="text-muted"><?= h($pu['email']) ?></small>
                    </td>
                    <td data-label="Τηλέφωνο"><?= $pu['phone'] ? h($pu['phone']) : '<span class="text-muted">-</span>' ?></td>
                    <td data-label="Τμήμα"><?= $pu['department_name'] ? h($pu['department_name']) : '<span class="text-muted">-</span>' ?></td>
                    <td data-label="Εγγραφή"><small class="text-muted"><?= formatDateTime($pu['created_at']) ?></small></td>
                    <td class="text-end mobile-card-actions" data-label="Ενέργειες">
                        <form method="post" class="d-inline">
                            <?= csrfField() ?>
                            <input type="hidden" name="user_id" value="<?= $pu['id'] ?>">
                            <input type="hidden" name="action" value="approve_registration">
                            <button type="submit" class="btn btn-sm btn-success"
                                    onclick="return confirm('Έγκριση εγγραφής για <?= h(addslashes($pu['name'])) ?>;')">
                                <i class="bi bi-check-lg"></i> Έγκριση
                            </button>
                        </form>
                        <form method="post" class="d-inline ms-1">
                            <?= csrfField() ?>
                            <input type="hidden" name="user_id" value="<?= $pu['id'] ?>">
                            <input type="hidden" name="action" value="reject_registration">
                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                    onclick="return confirm('Απόρριψη εγγραφής για <?= h(addslashes($pu['name'])) ?>;')">
                                <i class="bi bi-x-lg"></i> Απόρριψη
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body">
        <form method="get" class="row g-3">
            <?php if ($isGuestTab): ?>
            <input type="hidden" name="is_external" value="1">
            <?php endif; ?>
            <div class="col-md-4">
                <label class="form-label">Αναζήτηση</label>
                <input type="text" class="form-control" name="search" value="<?= h($search) ?>" placeholder="Όνομα, email, τηλέφωνο...">
            </div>
            <?php if (!$isGuestTab): ?>
            <div class="col-md-2">
                <label class="form-label">Τύπος Εθελοντή</label>
                <select name="volunteer_type" class="form-select">
                    <option value="">Όλοι</option>
                    <?php foreach (VOLUNTEER_TYPE_LABELS as $vt => $label): ?>
                        <option value="<?= $vt ?>" <?= $volunteerType === $vt ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if (!empty($cohortYears)): ?>
            <div class="col-md-2">
                <label class="form-label">Σειρά</label>
                <select name="cohort_year" class="form-select">
                    <option value="">Όλες</option>
                    <?php foreach ($cohortYears as $cy): ?>
                        <option value="<?= h($cy['cohort_year']) ?>" <?= $cohortYear == $cy['cohort_year'] ? 'selected' : '' ?>><?= h(cohortLabel($cy['cohort_year'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <?php endif; ?>
            <?php if ($isGuestTab): ?>
            <div class="col-md-2">
                <label class="form-label">Τύπος</label>
                <select name="guest_kind" class="form-select">
                    <option value="">Όλοι</option>
                    <option value="partner" <?= $guestKind === 'partner' ? 'selected' : '' ?>>Συνεργάτες</option>
                    <option value="visitor" <?= $guestKind === 'visitor' ? 'selected' : '' ?>>Επισκέπτες Αποστολής</option>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-md-2">
                <label class="form-label">Ομάδα</label>
                <select name="team_id" class="form-select">
                    <option value="">Όλες</option>
                    <?php foreach ($teamsForFilter as $t): ?>
                        <option value="<?= h($t['value']) ?>" <?= $teamFilter === $t['value'] ? 'selected' : '' ?>>
                            <?= h($t['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($user['role'] === ROLE_SYSTEM_ADMIN && !$isGuestTab): ?>
            <div class="col-md-2">
                <label class="form-label">Σώμα</label>
                <select name="department_id" class="form-select">
                    <option value="">Όλα</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= $d['id'] ?>" <?= $departmentId == $d['id'] ? 'selected' : '' ?>>
                            <?= h($d['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Παράρτημα</label>
                <select name="warehouse_id" class="form-select">
                    <option value="">Όλες</option>
                    <?php foreach ($warehouses as $wh): ?>
                        <option value="<?= $wh['id'] ?>" <?= $warehouseId == $wh['id'] ? 'selected' : '' ?>>
                            <?= h($wh['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-md-3">
                <label class="form-label">Δεξιότητα</label>
                <select name="skill_id" class="form-select">
                    <option value="">Όλες οι δεξιότητες</option>
                    <?php
                    $currentCat = '';
                    foreach ($allSkillsForFilter as $sk):
                        $cat = $sk['category'] ?: 'Γενικά';
                        if ($cat !== $currentCat):
                            if ($currentCat !== '') echo '</optgroup>';
                            $currentCat = $cat;
                            echo '<optgroup label="' . h($cat) . '">';
                        endif;
                    ?>
                        <option value="<?= $sk['id'] ?>" <?= $skillId == $sk['id'] ? 'selected' : '' ?>>
                            <?= h($sk['name']) ?>
                        </option>
                    <?php endforeach; ?>
                    <?php if ($currentCat !== '') echo '</optgroup>'; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">Ταξινόμηση</label>
                <select name="sort" class="form-select" onchange="this.form.submit()">
                    <option value="name" <?= $sort === 'name' ? 'selected' : '' ?>>Όνομα</option>
                    <option value="team" <?= $sort === 'team' ? 'selected' : '' ?>>Ομάδα</option>
                </select>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <div class="form-check pb-2">
                    <input class="form-check-input" type="checkbox" name="dog_handler" value="1" id="dogHandlerFilter"
                           <?= $dogHandler ? 'checked' : '' ?> onchange="this.form.submit()">
                    <label class="form-check-label text-nowrap" for="dogHandlerFilter">
                        🐕 Χειριστές σκύλου
                    </label>
                </div>
            </div>
            <div class="col-md-2 d-flex align-items-end">
                <button type="submit" class="btn btn-outline-primary w-100">
                    <i class="bi bi-search me-1"></i>Αναζήτηση
                </button>
            </div>
            <?php if ($search || $volunteerType || $cohortYear || $departmentId || $warehouseId || $skillId || $guestKind || $dogHandler): ?>
            <div class="col-md-1 d-flex align-items-end">
                <a href="volunteers.php" class="btn btn-outline-secondary w-100" title="Καθαρισμός φίλτρων">
                    <i class="bi bi-x-lg"></i>
                </a>
            </div>
            <?php endif; ?>
            <div class="col-md-2 d-flex align-items-end">
                <select name="per_page" class="form-select" onchange="this.form.submit()" title="Εγγραφές ανά σελίδα">
                    <?php foreach ([10, 20, 30, 50, 100] as $pp): ?>
                        <option value="<?= $pp ?>" <?= $perPage == $pp ? 'selected' : '' ?>><?= $pp ?> ανά σελίδα</option>
                    <?php endforeach; ?>
                </select>
            </div>
        </form>
    </div>
</div>

<?= showFlash() ?>

<?php if (empty($volunteers)): ?>
    <div class="alert alert-info">
        <i class="bi bi-info-circle me-2"></i>Δεν βρέθηκαν εθελοντές.
    </div>
<?php else: ?>
    <div class="d-flex justify-content-between align-items-center mb-2 small text-muted">
        <span>Σύνολο: <strong><?= $pagination['total'] ?></strong> εθελοντές</span>
        <span>Σελίδα <?= $pagination['current_page'] ?> από <?= $pagination['total_pages'] ?></span>
    </div>
    <div class="table-responsive">
        <table class="table table-sm table-hover align-middle volunteers-table">
<?php
// Sort helper: builds an href toggling direction, preserving every current
// filter — same convention as citizens.php's sortLink(). Κατάσταση has no
// link: active/inactive is a filter of its own ($status), not something
// worth sorting by.
function volunteersSortLink(string $col, string $label, string $currentSort, string $currentDir, array $filters): string {
    $isActive = ($col === $currentSort);
    $newDir = ($isActive && $currentDir === 'DESC') ? 'asc' : 'desc';
    $indicator = '';
    if ($isActive) {
        $indicator = ' ' . ($currentDir === 'ASC' ? '&#9650;' : '&#9660;');
    }
    $qs = http_build_query(array_merge($filters, ['sort' => $col, 'dir' => $newDir]));
    return '<a href="volunteers.php?' . h($qs) . '" class="text-dark text-decoration-none d-inline-block" style="white-space:nowrap">'
         . h($label) . $indicator . '</a>';
}
$__f = [
    'search' => $search, 'volunteer_type' => $volunteerType, 'cohort_year' => $cohortYear,
    'department_id' => $departmentId, 'warehouse_id' => $warehouseId, 'status' => $status,
    'skill_id' => $skillId ?: '', 'team_id' => $teamFilter, 'dog_handler' => $dogHandler ? '1' : '',
    'per_page' => $perPage,
];
if ($isGuestTab) {
    $__f['is_external'] = '1';
    $__f['guest_kind'] = $guestKind;
}
?>
            <thead class="table-light">
                <tr>
                    <th><?= volunteersSortLink('name', 'Εθελοντής', $sort, $sortDir, $__f) ?></th>
                    <th><?= volunteersSortLink('role', 'Ρόλος', $sort, $sortDir, $__f) ?></th>
                    <th><?= volunteersSortLink('department', 'Σώμα', $sort, $sortDir, $__f) ?></th>
                    <th><?= volunteersSortLink('warehouse', 'Παράρτημα', $sort, $sortDir, $__f) ?></th>
                    <th class="text-center"><?= volunteersSortLink('cohort_year', 'Χρονιά', $sort, $sortDir, $__f) ?></th>
                    <th class="text-center"><?= volunteersSortLink('shifts', 'Βάρδιες', $sort, $sortDir, $__f) ?></th>
                    <?php if (getSetting('points_enabled', '1') === '1'): ?>
                    <th class="text-center">Πόντοι</th>
                    <?php endif; ?>
                    <th>Κατάσταση</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($volunteers as $v): ?>
                    <?php
                        // Υπολογίζεται μία φορά ανά γραμμή (όχι μέσα στο "αν έχει
                        // cohort_year" block παρακάτω) ώστε να μην "κολλήσει" η
                        // τιμή προηγούμενης γραμμής σε δόκιμο χωρίς cohort_year.
                        $vCompletion = ($v['volunteer_type'] ?? VTYPE_RESCUER) === VTYPE_TRAINEE
                            ? getTraineeCompletionStatus((int) $v['id'], $v)
                            : null;
                    ?>
                    <tr class="<?= !$v['is_active'] ? 'table-secondary text-muted' : '' ?>">
                        <td data-label="Εθελοντής">
                            <a href="volunteer-view.php?id=<?= $v['id'] ?>" class="text-decoration-none fw-semibold">
                                <?= guestNameHtml($v['name'], (bool)$v['is_external'], $v['home_team_name'], $v['home_team_color'], $v['guest_country_code']) ?><?= k9BadgeHtml((int) $v['id']) ?><?= captainBadgeHtml((int) $v['id']) ?>
                            </a><?= volunteerTypeBadge($v['volunteer_type'] ?? VTYPE_RESCUER) ?><?= positionBadge($v['position_name'] ?? '') ?>
                            <br><small class="text-muted"><?= h($v['email']) ?><?= $v['phone'] ? ' · ' . h($v['phone']) : '' ?></small>
                        </td>
                        <td data-label="Ρόλος">
                            <?= roleBadge($v['role']) ?>
                            <?php if (!empty($v['custom_role_name'])): ?>
                                <span class="badge rounded-pill ms-1"
                                      style="background-color:<?= h($v['custom_role_color']) ?>;color:#fff;font-size:0.75rem;">
                                    <?= h($v['custom_role_name']) ?>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Σώμα"><?= h($v['department_name'] ?? '-') ?></td>
                        <td data-label="Παράρτημα">
                            <?php if ($v['warehouse_name']): ?>
                                <span class="badge bg-info"><i class="bi bi-building me-1"></i><?= h($v['warehouse_name']) ?></span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center" data-label="Χρονιά">
                            <?php if ($v['cohort_year']): ?>
                                <?= trim(cohortStatusBadge($v['cohort_year'], $v['volunteer_type'] ?? VTYPE_RESCUER, $vCompletion)) ?>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center" data-label="Βάρδιες">
                            <?= $v['shifts_count'] ?>
                            <?php if ($v['total_hours'] > 0): ?>
                                <br><small class="text-muted"><?= number_format($v['total_hours'], 1) ?> ώρ.</small>
                            <?php endif; ?>
                        </td>
                        <?php if (getSetting('points_enabled', '1') === '1'): ?>
                        <td class="text-center" data-label="Πόντοι">
                            <span class="badge bg-warning text-dark"><?= number_format($v['total_points']) ?></span>
                        </td>
                        <?php endif; ?>
                        <td data-label="Κατάσταση">
                            <?php if ($v['is_active']): ?>
                                <span class="badge bg-success">Ενεργός</span>
                            <?php else: ?>
                                <span class="badge bg-secondary">Ανενεργός</span>
                            <?php endif; ?>
                        </td>
                        <td class="mobile-card-actions" data-label="Ενέργειες">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                    <i class="bi bi-three-dots"></i>
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    <li>
                                        <a class="dropdown-item" href="volunteer-view.php?id=<?= $v['id'] ?>">
                                            <i class="bi bi-eye me-1"></i>Προβολή
                                        </a>
                                    </li>
                                    <li>
                                        <a class="dropdown-item" href="volunteer-report.php?id=<?= $v['id'] ?>" target="_blank">
                                            <i class="bi bi-file-earmark-text me-1"></i>Αναφορά
                                        </a>
                                    </li>
                                    <li>
                                        <a class="dropdown-item" href="volunteer-form.php?id=<?= $v['id'] ?>">
                                            <i class="bi bi-pencil me-1"></i>Επεξεργασία
                                        </a>
                                    </li>
                                    <li><hr class="dropdown-divider"></li>
                                    <?php if ($v['id'] != $user['id']): ?>
                                        <li>
                                            <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#roleModal<?= $v['id'] ?>">
                                                <i class="bi bi-person-gear me-1"></i>Αλλαγή Ρόλου
                                            </a>
                                        </li>
                                        <?php if (($v['volunteer_type'] ?? VTYPE_RESCUER) === VTYPE_TRAINEE): ?>
                                        <li>
                                            <a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#promoteModal<?= $v['id'] ?>">
                                                <i class="bi bi-arrow-up-circle me-1"></i>Προαγωγή σε Διασώστη
                                            </a>
                                        </li>
                                        <?php endif; ?>
                                        <li>
                                            <form method="post" class="d-inline">
                                                <?= csrfField() ?>
                                                <input type="hidden" name="action" value="toggle_active">
                                                <input type="hidden" name="user_id" value="<?= $v['id'] ?>">
                                                <button type="submit" class="dropdown-item">
                                                    <?php if ($v['is_active']): ?>
                                                        <i class="bi bi-x-circle me-1"></i>Απενεργοποίηση
                                                    <?php else: ?>
                                                        <i class="bi bi-check-circle me-1"></i>Ενεργοποίηση
                                                    <?php endif; ?>
                                                </button>
                                            </form>
                                        </li>
                                        <?php if (isSystemAdmin() && $v['role'] !== ROLE_SYSTEM_ADMIN): ?>
                                        <li><hr class="dropdown-divider"></li>
                                        <li>
                                            <a class="dropdown-item text-danger" href="#" data-bs-toggle="modal" data-bs-target="#deleteModal<?= $v['id'] ?>">
                                                <i class="bi bi-trash me-1"></i>Διαγραφή
                                            </a>
                                        </li>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </ul>
                            </div>
                            
                            <!-- Role Change Modal -->
                            <div class="modal fade" id="roleModal<?= $v['id'] ?>">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="change_role">
                                            <input type="hidden" name="user_id" value="<?= $v['id'] ?>">
                                            <div class="modal-header">
                                                <h5 class="modal-title">Αλλαγή Ρόλου</h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body">
                                                <p>Αλλαγή ρόλου για <strong><?= h($v['name']) ?></strong></p>
                                                <select class="form-select" name="new_role" required>
                                                    <?php foreach (ROLE_LABELS as $r => $label): ?>
                                                        <?php if ($r !== ROLE_SYSTEM_ADMIN || $user['role'] === ROLE_SYSTEM_ADMIN): ?>
                                                        <?php if (in_array($r, [ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN, ROLE_SHIFT_LEADER])) continue; ?>
                                                            <option value="<?= $r ?>" <?= $v['role'] === $r ? 'selected' : '' ?>>
                                                                <?= $label ?>
                                                            </option>
                                                        <?php endif; ?>
                                                    <?php endforeach; ?>
                                                </select>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                                                <button type="submit" class="btn btn-primary">Αποθήκευση</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>

                            <?php if (($v['volunteer_type'] ?? VTYPE_RESCUER) === VTYPE_TRAINEE): ?>
                            <!-- Promote to Rescuer Modal -->
                            <div class="modal fade" id="promoteModal<?= $v['id'] ?>">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="promote_to_rescuer">
                                            <input type="hidden" name="user_id" value="<?= $v['id'] ?>">
                                            <div class="modal-header">
                                                <h5 class="modal-title"><i class="bi bi-arrow-up-circle me-2 text-success"></i>Προαγωγή σε Διασώστη</h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body">
                                                <p>Ο/Η <strong><?= h($v['name']) ?></strong> θα αλλάξει από <strong>Εκπαιδευόμενος Εθελοντής</strong> σε <strong>Εθελοντής Διασώστης</strong>.</p>
                                                <?php if ($vCompletion): ?>
                                                    <?php if ($vCompletion['meets_prereqs']): ?>
                                                    <div class="alert alert-success py-2 mb-0">
                                                        <i class="bi bi-check-circle me-1"></i>Έχει καλύψει τα προαπαιτούμενα
                                                        (<?= $vCompletion['attendance'] ?>/<?= $vCompletion['attendance_goal'] ?> παρουσίες,
                                                        <?= round($vCompletion['tep_hours'], 1) ?>/<?= $vCompletion['tep_goal'] ?> ώρες Τ.Ε.Π.)
                                                    </div>
                                                    <?php else: ?>
                                                    <?php
                                                        $missingParts = [];
                                                        $missingAtt = $vCompletion['attendance_goal'] - $vCompletion['attendance'];
                                                        if ($missingAtt > 0) {
                                                            $missingParts[] = $missingAtt . ' ' . ($missingAtt === 1 ? 'παρουσία' : 'παρουσίες');
                                                        }
                                                        $missingTep = $vCompletion['tep_goal'] - $vCompletion['tep_hours'];
                                                        if ($missingTep > 0) {
                                                            $missingParts[] = round($missingTep, 1) . ' ώρες Τ.Ε.Π.';
                                                        }
                                                    ?>
                                                    <div class="alert alert-warning py-2 mb-0">
                                                        <i class="bi bi-exclamation-triangle me-1"></i>Λείπουν ακόμα: <strong><?= h(implode(' και ', $missingParts)) ?></strong> —
                                                        μπορείτε να προχωρήσετε αν κρίνετε ότι είναι δικαιολογημένο.
                                                    </div>
                                                    <?php endif; ?>
                                                <?php endif; ?>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Ακύρωση</button>
                                                <button type="submit" class="btn btn-success">Προαγωγή</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                            <?php endif; ?>

                            <?php if (isSystemAdmin() && $v['id'] != $user['id'] && $v['role'] !== ROLE_SYSTEM_ADMIN): ?>
                            <!-- Soft Delete Confirmation Modal -->
                            <div class="modal fade" id="deleteModal<?= $v['id'] ?>">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <form method="post">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= $v['id'] ?>">
                                            <div class="modal-header bg-danger text-white">
                                                <h5 class="modal-title"><i class="bi bi-exclamation-triangle me-2"></i>Διαγραφή Εθελοντή</h5>
                                                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body">
                                                <div class="alert alert-warning mb-3">
                                                    <i class="bi bi-shield-check me-1"></i>
                                                    <strong>Τα δεδομένα διατηρούνται!</strong><br>
                                                    Ο χρήστης κρύβεται από όλες τις σελίδες αλλά το ιστορικό του μένει ανέπαφο.
                                                </div>
                                                <p>Πρόκειται να διαγράψετε τον/την <strong><?= h($v['name']) ?></strong>:</p>
                                                <ul>
                                                    <li>Συμμετοχές σε βάρδιες: <strong><?= $v['shifts_count'] ?></strong></li>
                                                    <li>Συνολικοί πόντοι: <strong><?= number_format($v['total_points']) ?></strong></li>
                                                </ul>
                                                <p class="text-danger mb-0"><i class="bi bi-info-circle me-1"></i>Ο χρήστης θα μπορεί να αποκατασταθεί από τη σελίδα <em>Διαγραμμένοι Χρήστες</em>.</p>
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
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    
    <?= paginationLinks($pagination) ?>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
