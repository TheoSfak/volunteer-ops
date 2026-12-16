<?php
/**
 * VolunteerOps - Missions List
 */

require_once __DIR__ . '/bootstrap.php';
requireLogin();

$user = getCurrentUser();

// Handle duplicate action
if (isPost() && post('action') === 'duplicate' && isAdmin()) {
    verifyCsrf();
    $srcId = (int)post('mission_id');
    $src = dbFetchOne(
        "SELECT * FROM missions WHERE id = ? AND deleted_at IS NULL",
        [$srcId]
    );
    if ($src && (int) $src['is_training'] === 1 && !trainingMissionsAvailable()) {
        // Fail closed, same rule as creating a drill: never copy it into a mission the trigger cannot isolate.
        setFlash('error', 'Η δημιουργία εκπαιδευτικής άσκησης δεν είναι διαθέσιμη: η βάση δεδομένων δεν έχει ενεργό τον μηχανισμό (trigger) που απομονώνει τις ασκήσεις από τα πραγματικά στατιστικά. Ενημερώστε τον διαχειριστή συστήματος.');
        redirect('missions.php');
    }
    if ($src) {
        $newId = dbInsert(
            "INSERT INTO missions
             (title, description, mission_type_id, department_id, branch_id, location, location_details,
              latitude, longitude, start_datetime, end_datetime, requirements, notes,
              is_urgent, is_training, status, responsible_user_id, created_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
            [
                t('missions_page.duplicate_prefix', ['title' => $src['title']]),
                $src['description'],
                $src['mission_type_id'],
                $src['department_id'],
                $src['branch_id'],
                $src['location'],
                $src['location_details'],
                $src['latitude'],
                $src['longitude'],
                $src['start_datetime'],
                $src['end_datetime'],
                $src['requirements'],
                $src['notes'],
                $src['is_urgent'],
                $src['is_training'],
                STATUS_DRAFT,
                $src['responsible_user_id'],
                $user['id'],
            ]
        );
        logAudit('duplicate', 'missions', $newId, null, ['source_id' => $srcId]);
        setFlash('success', t('missions_page.duplicated_flash'));
        redirect('mission-form.php?id=' . $newId);
    }
    setFlash('error', t('missions_page.mission_not_found_alt'));
    redirect('missions.php');
}

// Filters
$status = get('status', STATUS_OPEN);

// Non-admins can only see OPEN missions
if (!isAdmin() && $status !== STATUS_OPEN) {
    $status = STATUS_OPEN;
}

$department = get('department');
$branch = get('branch');
$missionType = (int)get('mission_type', 0);
$trainingFilter = get('training'); // '' = all, '0' = operational only, '1' = training only
$search = get('search');
$page = max(1, (int)get('page', 1));
$perPage = 20;

// Dynamic page title
$statusTitles = [
    STATUS_OPEN => t('missions_page.status_title_open'),
    STATUS_CLOSED => t('missions_page.status_title_closed'),
    STATUS_COMPLETED => t('missions_page.status_title_completed'),
    STATUS_DRAFT => t('missions_page.status_title_draft'),
    STATUS_CANCELED => t('missions_page.status_title_canceled'),
];
$pageTitle = $statusTitles[$status] ?? t('missions_page.title');

// Build query
$where = ['m.deleted_at IS NULL'];
$params = [];

if ($status) {
    $where[] = 'm.status = ?';
    $params[] = $status;
}

if ($department) {
    $where[] = 'm.department_id = ?';
    $params[] = $department;
}

if ($branch) {
    $where[] = 'm.branch_id = ?';
    $params[] = $branch;
}

if ($search) {
    $where[] = '(m.title LIKE ? OR m.description LIKE ? OR m.location LIKE ?)';
    $searchTerm = '%' . dbEscape($search) . '%';
    $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
}

if ($missionType) {
    $where[] = 'm.mission_type_id = ?';
    $params[] = $missionType;
}
if ($trainingFilter === '1') {
    $where[] = 'm.is_training = 1';
} elseif ($trainingFilter === '0') {
    $where[] = 'm.is_training = 0';
}

// Τ.Ε.Π. αποστολές: ορατές μόνο σε admins, δόκιμους και υπεύθυνο αποστολής
if (!canSeeTep()) {
    $where[] = '(m.mission_type_id != ? OR m.responsible_user_id = ?)';
    $params[] = getTepMissionTypeId();
    $params[] = $user['id'];
}

// Department admin can only see their department (Σώμα); branch admin, only
// their own branch (Παράρτημα) — independent axes.
if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $user['department_id']) {
    $where[] = 'm.department_id = ?';
    $params[] = $user['department_id'];
} elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
    $where[] = 'm.branch_id = ?';
    $params[] = $user['warehouse_id'];
}

// External/guest accounts (partner rescue teams) only see mission(s) they're an approved participant of
if (isExternalGuest()) {
    $where[] = 'm.id IN (SELECT s.mission_id FROM participation_requests pr JOIN shifts s ON pr.shift_id = s.id WHERE pr.volunteer_id = ? AND pr.status = ?)';
    $params[] = $user['id'];
    $params[] = PARTICIPATION_APPROVED;
}

$whereClause = implode(' AND ', $where);
$orderBy = 'm.start_datetime DESC, m.id DESC';
if ($status === STATUS_OPEN) {
    $orderBy = 'CASE WHEN m.end_datetime < NOW() THEN 1 ELSE 0 END ASC, m.start_datetime ASC, m.id ASC';
}

// Count total
$total = dbFetchValue("SELECT COUNT(*) FROM missions m WHERE $whereClause", $params);
$pagination = paginate($total, $page, $perPage);

// Fetch missions
$missions = dbFetchAll(
    "SELECT m.*, d.name as department_name, br.name as branch_name, u.name as creator_name,
            mt.name as type_name, mt.color as type_color, mt.icon as type_icon,
            m.recurrence_id,
            COUNT(DISTINCT sh.id) as shift_count,
            COUNT(DISTINCT CASE WHEN pr.status = '" . PARTICIPATION_APPROVED . "' THEN pr.id END) as volunteer_count,
            (SELECT COALESCE(SUM(s2.max_volunteers), 0) FROM shifts s2 WHERE s2.mission_id = m.id) as max_volunteers
     FROM missions m
     LEFT JOIN departments d ON m.department_id = d.id
     LEFT JOIN departments br ON m.branch_id = br.id
     LEFT JOIN users u ON m.created_by = u.id
     LEFT JOIN mission_types mt ON m.mission_type_id = mt.id
     LEFT JOIN shifts sh ON sh.mission_id = m.id
     LEFT JOIN participation_requests pr ON pr.shift_id = sh.id
     WHERE $whereClause
     GROUP BY m.id
     ORDER BY $orderBy
     LIMIT {$pagination['per_page']} OFFSET {$pagination['offset']}",
    $params
);

// Get departments (Σώματα) and branches (Παραρτήματα) for the filters — two
// independent axes on the same `departments` table, split by has_inventory.
$departments = dbFetchAll("SELECT id, name FROM departments WHERE (has_inventory = 0 OR has_inventory IS NULL) AND is_active = 1 ORDER BY name");
$branches = dbFetchAll("SELECT id, name FROM departments WHERE has_inventory = 1 AND is_active = 1 ORDER BY name");

// Get mission types for filter (TEP hidden from regular volunteers)
$tepMissionTypeId = getTepMissionTypeId();
if (canSeeTep()) {
    $missionTypesFilter = dbFetchAll("SELECT id, name FROM mission_types WHERE is_active = 1 ORDER BY sort_order");
} else {
    $missionTypesFilter = dbFetchAll("SELECT id, name FROM mission_types WHERE is_active = 1 AND id != ? ORDER BY sort_order", [$tepMissionTypeId]);
}

// External guests can't reach mission-view.php (Action Room only) — link straight there instead
$missionLinkBase = isExternalGuest() ? 'war-room.php' : 'mission-view.php';

include __DIR__ . '/includes/header.php';
?>

<style>
.vol-pill {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
    padding: 3px 10px;
    border-radius: 50px;
    font-weight: 700;
    font-size: 0.8rem;
    color: #fff;
    white-space: nowrap;
    transition: all .3s ease;
    text-shadow: 0 1px 3px rgba(0,0,0,.35);
}
.vol-pill .vol-num {
    font-size: 0.85rem;
    letter-spacing: 0.5px;
}
.vol-pill .bi {
    font-size: 0.82rem;
}
.vol-pill-danger {
    background: linear-gradient(90deg, #dc3545 var(--fill), #6c2029 var(--fill));
    box-shadow: 0 2px 8px rgba(220,53,69,.3);
}
.vol-pill-warning {
    background: linear-gradient(90deg, #fd7e14 var(--fill), #7a3d0a var(--fill));
    box-shadow: 0 2px 8px rgba(253,126,20,.3);
}
.vol-pill-success {
    background: linear-gradient(90deg, #198754 var(--fill), #0a4a2e var(--fill));
    box-shadow: 0 3px 12px rgba(25,135,84,.35);
    animation: pill-glow 1.5s ease-in-out infinite;
}
@keyframes pill-glow {
    0%, 100% { box-shadow: 0 2px 8px rgba(25,135,84,.3); }
    50% { box-shadow: 0 4px 20px rgba(32,201,151,.6); }
}
.vol-label {
    font-size: 0.7rem;
    font-weight: 600;
    margin-top: 2px;
    display: flex;
    align-items: center;
    gap: 3px;
}
@media (max-width: 767.98px) {
    .missions-page-header { align-items: stretch !important; }
    .missions-page-header > .d-flex { display: grid !important; grid-template-columns: 1fr; width: 100%; }
    .missions-page-header .btn { width: 100%; white-space: normal; }
}
</style>

<div class="missions-page-header d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
    <h1 class="h3 mb-0">
        <i class="bi bi-flag me-2"></i><?= t('missions_page.title') ?>
    </h1>
    <?php if (isAdmin()): ?>
        <div class="d-flex flex-wrap gap-2">
            <a href="exports/export-missions.php?status=<?= h($status) ?>&department_id=<?= h($department) ?>&branch_id=<?= h($branch) ?>&search=<?= h($search) ?>&mission_type=<?= h($missionType) ?>&training=<?= h($trainingFilter) ?>"
               class="btn btn-outline-success">
                <i class="bi bi-download me-1"></i><?= t('missions_page.export_csv') ?>
            </a>
            <a href="exports/export-missions.php"
               class="btn btn-outline-secondary" title="<?= t('missions_page.export_all_title') ?>">
                <i class="bi bi-download me-1"></i><?= t('missions_page.export_all_btn') ?>
            </a>
            <a href="mission-form.php" class="btn btn-primary">
                <i class="bi bi-plus-lg me-1"></i><?= t('missions_page.new_mission_btn') ?>
            </a>
        </div>
    <?php endif; ?>
</div>

<!-- Filters -->
<div class="card mb-4">
    <div class="card-body">
        <form method="get" class="row g-2">
            <div class="col-md-3">
                <input type="text" class="form-control form-control-sm" name="search" placeholder="<?= t('missions_page.search_placeholder') ?>"
                       value="<?= h($search) ?>">
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="status">
                    <option value=""><?= t('missions_page.all_statuses') ?></option>
                    <?php foreach ($GLOBALS['STATUS_LABELS'] as $key => $label): $label = localizedLabel('gui.status.' . $key, $label); ?>
                        <option value="<?= $key ?>" <?= $status === $key ? 'selected' : '' ?>>
                            <?= h($label) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="mission_type">
                    <option value=""><?= t('missions_page.all_types') ?></option>
                    <?php foreach ($missionTypesFilter as $mtf): ?>
                        <option value="<?= $mtf['id'] ?>" <?= $missionType == $mtf['id'] ? 'selected' : '' ?>>
                            <?= h($mtf['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="training">
                    <option value="">Όλες</option>
                    <option value="0" <?= $trainingFilter === '0' ? 'selected' : '' ?>>Επιχειρησιακές</option>
                    <option value="1" <?= $trainingFilter === '1' ? 'selected' : '' ?>>Εκπαιδευτικές</option>
                </select>
            </div>
            <div class="col-md-3">
                <select class="form-select form-select-sm" name="department">
                    <option value=""><?= t('missions_page.all_departments') ?></option>
                    <?php foreach ($departments as $dept): ?>
                        <option value="<?= $dept['id'] ?>" <?= $department == $dept['id'] ? 'selected' : '' ?>>
                            <?= h($dept['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select form-select-sm" name="branch">
                    <option value=""><?= t('missions_page.all_branches') ?></option>
                    <?php foreach ($branches as $br): ?>
                        <option value="<?= $br['id'] ?>" <?= $branch == $br['id'] ? 'selected' : '' ?>>
                            <?= h($br['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-outline-primary w-100">
                    <i class="bi bi-search me-1"></i><?= t('missions_page.filter_btn') ?>
                </button>
            </div>
            <div class="col-md-2">
                <a href="missions.php" class="btn btn-outline-secondary w-100"><?= t('dispatch.clear_btn') ?></a>
            </div>
        </form>
    </div>
</div>

<!-- Results -->
<div class="card">
    <div class="card-body p-0">
        <?php if (empty($missions)): ?>
            <p class="text-muted text-center py-5"><?= t('missions_page.empty') ?></p>
        <?php else: ?>
            <!-- Desktop/Tablet table view (hidden on portrait phones) -->
            <div class="table-responsive d-none d-sm-block">
                <table class="table table-hover table-sm align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th><?= t('missions_page.col_title') ?></th>
                            <th><?= t('missions_page.col_type') ?></th>
                            <th><?= t('missions_page.col_department') ?></th>
                            <th><?= t('missions_page.col_branch') ?></th>
                            <th><?= t('missions_page.col_date') ?></th>
                            <th><?= t('missions_page.col_shifts') ?></th>
                            <th><?= t('missions_page.col_volunteers') ?></th>
                            <th><?= t('missions_page.col_status') ?></th>
                            <th class="text-end"><?= t('missions_page.col_actions') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($missions as $mission): ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        <?php if (!empty($mission['banner_image'])): ?>
                                            <img src="<?= BASE_URL ?>/uploads/mission-banners/<?= h($mission['banner_image']) ?>" alt=""
                                                 class="rounded flex-shrink-0" style="width:32px;height:32px;object-fit:cover;">
                                        <?php endif; ?>
                                        <div>
                                            <a href="<?= $missionLinkBase ?>?id=<?= $mission['id'] ?>" class="text-decoration-none">
                                                <strong><?= h($mission['title']) ?></strong><?= trainingMissionBadgeHtml($mission) ?>
                                            </a>
                                            <?php if ($mission['is_urgent']): ?>
                                                <span class="badge bg-danger ms-1"><?= t('missions_page.urgent_badge') ?></span>
                                            <?php endif; ?>
                                            <?php if (!empty($mission['is_locked'])): ?>
                                                <span class="badge bg-secondary ms-1" title="<?= t('missions_page.locked_title') ?>" data-bs-toggle="tooltip">
                                                    <i class="bi bi-lock-fill"></i>
                                                </span>
                                            <?php endif; ?>
                                            <?php if ($mission['recurrence_id']): ?>
                                                <span class="badge bg-info text-dark ms-1" title="<?= t('missions_page.recurring_title') ?>">
                                                    <i class="bi bi-arrow-repeat me-1"></i><?= t('missions_page.recurring_badge') ?>
                                                </span>
                                            <?php endif; ?>
                                            <br>
                                            <small class="text-muted">
                                                <i class="bi bi-geo-alt"></i> <?= h($mission['location']) ?>
                                            </small>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <?php if (!empty($mission['type_name'])): ?>
                                        <span class="badge bg-<?= h($mission['type_color'] ?? 'secondary') ?>">
                                            <i class="bi <?= h($mission['type_icon'] ?? 'bi-flag') ?>"></i>
                                            <?= h($mission['type_name']) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td style="max-width:100px;font-size:.82rem;word-break:break-word;"><?= h($mission['department_name'] ?? '-') ?></td>
                                <td style="max-width:100px;font-size:.82rem;word-break:break-word;"><?= h($mission['branch_name'] ?? '-') ?></td>
                                <td class="text-nowrap" style="font-size:.82rem;">
                                    <span class="text-muted"><?= formatDayShort($mission['start_datetime']) ?></span>
                                    <?= formatDate($mission['start_datetime']) ?>
                                    <span class="text-muted"> · <?= formatDateTime($mission['start_datetime'], 'H:i') ?></span>
                                </td>
                                <td><span class="badge bg-secondary"><?= $mission['shift_count'] ?></span></td>
                                <td><span class="badge bg-info"><?= $mission['volunteer_count'] ?></span></td>
                                <td style="min-width: 140px;">
                                    <?php if ($mission['status'] === STATUS_OPEN && $mission['max_volunteers'] > 0):
                                        $vPct = min(100, round(($mission['volunteer_count'] / $mission['max_volunteers']) * 100));
                                        $vColor = $vPct >= 100 ? 'success' : ($vPct >= 50 ? 'warning' : 'danger');
                                    ?>
                                        <div class="text-center">
                                            <span class="vol-pill vol-pill-<?= $vColor ?>" style="--fill: <?= $vPct ?>%;">
                                                <span class="vol-num"><?= $mission['volunteer_count'] ?>/<?= $mission['max_volunteers'] ?></span>
                                                <i class="bi bi-people-fill"></i>
                                            </span>
                                            <div class="vol-label justify-content-center text-<?= $vColor ?>">
                                                <?php if ($vPct >= 100): ?>
                                                    <i class="bi bi-check-circle-fill"></i> <?= t('missions_page.full_badge') ?>
                                                <?php elseif ($vPct == 0): ?>
                                                    <i class="bi bi-exclamation-triangle-fill"></i> <?= t('missions_page.need_volunteers') ?>
                                                <?php else: ?>
                                                    <i class="bi bi-hourglass-split"></i> <?= t('missions_page.remaining_prefix', ['count' => $mission['max_volunteers'] - $mission['volunteer_count']]) ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    <?php else: ?>
                                        <?= statusBadge($mission['status']) ?>
                                    <?php endif; ?>
                                    <?php
                                    // Show overdue badge for OPEN/CLOSED missions past their end date
                                    if (in_array($mission['status'], [STATUS_OPEN, STATUS_CLOSED]) && strtotime($mission['end_datetime']) < time()):
                                        $elapsed = time() - strtotime($mission['end_datetime']);
                                        $days = floor($elapsed / 86400);
                                        $hours = floor(($elapsed % 86400) / 3600);
                                        $elapsedText = '';
                                        if ($days > 0) $elapsedText .= $days . ' ' . t($days == 1 ? 'missions_page.days_singular' : 'missions_page.days_plural');
                                        if ($hours > 0) $elapsedText .= ($days > 0 ? t('missions_page.and_connector') : '') . $hours . ' ' . t($hours == 1 ? 'missions_page.hours_singular' : 'missions_page.hours_plural');
                                        if (!$elapsedText) $elapsedText = t('missions_page.just_now');
                                    ?>
                                        <br>
                                        <span class="badge bg-danger mt-1 d-block mx-auto" style="font-size:.7rem;width:fit-content;" title="<?= t('missions_page.overdue_since_prefix', ['elapsed' => h($elapsedText)]) ?>" data-bs-toggle="tooltip">
                                            <i class="bi bi-clock-history"></i> <?= t('missions_page.overdue_badge') ?>
                                        </span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end">
                                    <a href="<?= $missionLinkBase ?>?id=<?= $mission['id'] ?>" class="btn btn-sm btn-outline-primary" title="<?= t('missions_page.view_btn') ?>">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    <?php if (isAdmin()): ?>
                                        <a href="mission-form.php?id=<?= $mission['id'] ?>" class="btn btn-sm btn-outline-secondary" title="<?= t('common.edit') ?>">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <form method="post" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="duplicate">
                                            <input type="hidden" name="mission_id" value="<?= $mission['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-info" title="<?= t('missions_page.duplicate_btn') ?>">
                                                <i class="bi bi-copy"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- Mobile card view (visible only on portrait phones <576px) -->
            <div class="d-sm-none mobile-cards-container p-2">
                <?php foreach ($missions as $mission): ?>
                    <div class="card mobile-card">
                        <div class="card-body">
                            <div class="mobile-card-header">
                                <div>
                                    <?php if (!empty($mission['banner_image'])): ?>
                                        <img src="<?= BASE_URL ?>/uploads/mission-banners/<?= h($mission['banner_image']) ?>" alt=""
                                             class="rounded me-1" style="width:24px;height:24px;object-fit:cover;vertical-align:middle;">
                                    <?php endif; ?>
                                    <a href="<?= $missionLinkBase ?>?id=<?= $mission['id'] ?>" class="text-decoration-none">
                                        <strong><?= h($mission['title']) ?></strong><?= trainingMissionBadgeHtml($mission) ?>
                                    </a>
                                    <?php if ($mission['is_urgent']): ?>
                                        <span class="badge bg-danger ms-1"><?= t('missions_page.urgent_badge') ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($mission['is_locked'])): ?>
                                        <span class="badge bg-secondary ms-1" title="<?= t('missions_page.locked_title') ?>">
                                            <i class="bi bi-lock-fill"></i>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div>
                                    <?= statusBadge($mission['status']) ?>
                                    <?php
                                    if (in_array($mission['status'], [STATUS_OPEN, STATUS_CLOSED]) && strtotime($mission['end_datetime']) < time()):
                                        $elapsed = time() - strtotime($mission['end_datetime']);
                                        $days = floor($elapsed / 86400);
                                        $hours = floor(($elapsed % 86400) / 3600);
                                        $elapsedText = '';
                                        if ($days > 0) $elapsedText .= $days . ' ' . t($days == 1 ? 'missions_page.days_singular' : 'missions_page.days_plural');
                                        if ($hours > 0) $elapsedText .= ($days > 0 ? t('missions_page.and_connector') : '') . $hours . ' ' . t($hours == 1 ? 'missions_page.hours_singular' : 'missions_page.hours_plural');
                                        if (!$elapsedText) $elapsedText = t('missions_page.just_now');
                                    ?>
                                        <span class="badge bg-danger d-block mx-auto" style="font-size:.7rem;width:fit-content;" title="<?= t('missions_page.overdue_since_prefix', ['elapsed' => h($elapsedText)]) ?>">
                                            <i class="bi bi-clock-history"></i> <?= t('missions_page.overdue_badge') ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            
                            <div class="mobile-card-meta">
                                <?php if (!empty($mission['type_name'])): ?>
                                    <span class="badge bg-<?= h($mission['type_color'] ?? 'secondary') ?>">
                                        <i class="bi <?= h($mission['type_icon'] ?? 'bi-flag') ?>"></i>
                                        <?= h($mission['type_name']) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($mission['department_name'])): ?>
                                    <span class="badge bg-light text-dark border"><?= h($mission['department_name']) ?></span>
                                <?php endif; ?>
                                <?php if (!empty($mission['branch_name'])): ?>
                                    <span class="badge bg-light text-dark border"><i class="bi bi-geo-alt me-1"></i><?= h($mission['branch_name']) ?></span>
                                <?php endif; ?>
                            </div>
                            
                            <div class="mobile-card-row">
                                <small class="text-muted">
                                    <i class="bi bi-geo-alt me-1"></i><?= h($mission['location']) ?>
                                </small>
                            </div>
                            <div class="mobile-card-row">
                                <small>
                                    <i class="bi bi-calendar me-1 text-muted"></i><span class="text-muted"><?= formatDayShort($mission['start_datetime']) ?></span> <?= formatDate($mission['start_datetime']) ?>
                                    <span class="text-muted ms-1"><?= formatDateTime($mission['start_datetime'], 'H:i') ?></span>
                                </small>
                            </div>
                            <?php if ($mission['status'] === STATUS_OPEN && $mission['max_volunteers'] > 0):
                                $mPct = min(100, round(($mission['volunteer_count'] / $mission['max_volunteers']) * 100));
                                $mColor = $mPct >= 100 ? 'success' : ($mPct >= 50 ? 'warning' : 'danger');
                            ?>
                            <div class="mobile-card-row">
                                <span class="vol-pill vol-pill-<?= $mColor ?>" style="--fill: <?= $mPct ?>%;">
                                    <span class="vol-num"><?= $mission['volunteer_count'] ?>/<?= $mission['max_volunteers'] ?></span>
                                    <i class="bi bi-people-fill"></i>
                                </span>
                                <span class="vol-label d-inline-flex ms-2 text-<?= $mColor ?>">
                                    <?php if ($mPct >= 100): ?>
                                        <i class="bi bi-check-circle-fill"></i> <?= t('missions_page.full_badge') ?>
                                    <?php elseif ($mPct == 0): ?>
                                        <i class="bi bi-exclamation-triangle-fill"></i> <?= t('missions_page.empty_slots') ?>
                                    <?php else: ?>
                                        <i class="bi bi-hourglass-split"></i> -<?= $mission['max_volunteers'] - $mission['volunteer_count'] ?>
                                    <?php endif; ?>
                                </span>
                            </div>
                            <div class="mobile-card-row">
                                <small>
                                    <span class="badge bg-secondary"><?= $mission['shift_count'] ?></span>
                                    <span class="text-muted ms-1"><?= t('missions_page.shifts_label') ?></span>
                                </small>
                            </div>
                            <?php else: ?>
                            <div class="mobile-card-row">
                                <small>
                                    <span class="badge bg-secondary"><?= $mission['shift_count'] ?></span>
                                    <span class="text-muted ms-1"><?= t('missions_page.shifts_label') ?></span>
                                    <span class="badge bg-info ms-2"><?= $mission['volunteer_count'] ?></span>
                                    <span class="text-muted ms-1"><?= t('missions_page.volunteers_label') ?></span>
                                </small>
                            </div>
                            <?php endif; ?>

                            <div class="mobile-card-actions">
                                <a href="<?= $missionLinkBase ?>?id=<?= $mission['id'] ?>" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-eye me-1"></i><?= t('missions_page.view_btn') ?>
                                </a>
                                <?php if (isAdmin()): ?>
                                    <a href="mission-form.php?id=<?= $mission['id'] ?>" class="btn btn-sm btn-outline-secondary">
                                        <i class="bi bi-pencil me-1"></i><?= t('common.edit') ?>
                                    </a>
                                    <form method="post" class="d-inline">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="duplicate">
                                        <input type="hidden" name="mission_id" value="<?= $mission['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-info">
                                            <i class="bi bi-copy me-1"></i><?= t('missions_page.duplicate_btn') ?>
                                        </button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    
    <?php if ($pagination['total_pages'] > 1): ?>
        <div class="card-footer">
            <?= paginationLinks($pagination, '?status=' . urlencode($status) . '&department=' . urlencode($department) . '&branch=' . urlencode($branch) . '&search=' . urlencode($search) . '&') ?>
        </div>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
