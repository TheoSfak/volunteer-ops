<?php
/**
 * VolunteerOps - Core Helper Functions
 * App-wide utilities: HTTP/flash/formatting/badges, CSRF, input
 * sanitization & validation, settings cache, pagination, audit log.
 * War Room (Action Room) domain logic lives in functions-warroom.php.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/**
 * Does this database actually have $table.$column / $table?
 *
 * Deliberately a "SELECT <column> FROM <table> LIMIT 0" probe rather than the
 * INFORMATION_SCHEMA.COLUMNS lookup these replaced. Same answer, but asking
 * the table itself costs 0,3ms where asking the data dictionary costs 17ms
 * locally — and information_schema is slower still on shared hosting, where a
 * single MySQL instance carries every customer's tables. That mattered
 * because the callers run on polled screens: war-room.php's $hasFieldStatus
 * check fires on every 5s Action Room poll, ops-dashboard.php's pair on every
 * 15s refresh. At small data sizes the war-room one measured as the single
 * most expensive query in the entire poll.
 *
 * Memoised per request — the schema cannot change underneath a running
 * request, and more than one caller asks about the same column.
 *
 * $table/$column are interpolated, not bound, because placeholders cannot
 * stand in for identifiers. Every caller passes a literal; the identifier
 * guard is here so that stays true if one ever does not.
 */
function dbColumnExists(string $table, string $column): bool {
    static $cache = [];
    $key = $table . '.' . $column;
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table) || !preg_match('/^[A-Za-z0-9_]+$/', $column)) {
        return $cache[$key] = false;
    }
    try {
        db()->query("SELECT `{$column}` FROM `{$table}` LIMIT 0");
        return $cache[$key] = true;
    } catch (PDOException $e) {
        // Unknown column, or the table itself is missing — either way the
        // caller's question ("can I select this?") is answered with no.
        return $cache[$key] = false;
    }
}

/**
 * Table-level twin of dbColumnExists() above — same reasoning, same tradeoffs.
 */
function dbTableExists(string $table): bool {
    static $cache = [];
    if (isset($cache[$table])) {
        return $cache[$table];
    }
    if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return $cache[$table] = false;
    }
    try {
        db()->query("SELECT 1 FROM `{$table}` LIMIT 0");
        return $cache[$table] = true;
    } catch (PDOException $e) {
        return $cache[$table] = false;
    }
}

/**
 * Redirect to a page.
 * Relative paths are resolved against BASE_URL so the Location header
 * is always an absolute URI (required by RFC 7231).
 */
function redirect($url) {
    // The Action Room console posts its orders through fetch and wants the
    // outcome, not a page (war-room.php sets this for console_ajax=1 only).
    // ok is false for an error and for a warning (nothing was sent), so the
    // caller can tell "done" from "asked, but nothing went out".
    if (!empty($GLOBALS['WR_JSON_REDIRECT'])) {
        $flash = getFlash();
        header('Content-Type: application/json');
        echo json_encode(['ok' => empty($flash['error']) && empty($flash['warning']), 'flash' => $flash], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!preg_match('/^https?:\/\//i', $url)) {
        $url = rtrim(BASE_URL, '/') . '/' . ltrim($url, '/');
    }
    header("Location: $url");
    exit;
}

/**
 * Set flash message
 */
function setFlash($type, $message) {
    $_SESSION['flash'][$type] = $message;
}

/**
 * Get and clear flash messages
 */
function getFlash() {
    $flash = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $flash;
}

/**
 * Display flash messages as Bootstrap alerts
 */
function displayFlash() {
    $flash = getFlash();
    foreach ($flash as $type => $message) {
        $alertClass = $type === 'error' ? 'danger' : $type;
        echo '<div class="alert alert-' . h($alertClass) . ' alert-dismissible fade show">';
        echo h($message);
        echo '<button type="button" class="btn-close" data-bs-dismiss="alert"></button>';
        echo '</div>';
    }
}

/**
 * Return flash messages as HTML string
 */
function showFlash() {
    ob_start();
    displayFlash();
    return ob_get_clean();
}

/**
 * Escape HTML
 */
function h($string) {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * The language the signed-in person reads the interface in; 'el' when nobody is
 * signed in (a cron job, an email). Greek is the source language: every helper
 * below hands back the Greek text untouched for 'el'.
 */
function uiLang(): string {
    $user = function_exists('getCurrentUser') ? getCurrentUser() : null;
    return (string) ($user['language'] ?? 'el');
}

/** The text for $key in the person's language, or $greek when that is Greek or nothing is translated. */
function localizedLabel(string $key, string $greek): string {
    $lang = uiLang();
    if ($lang === 'el' || !function_exists('t')) {
        return $greek;
    }
    $text = t($key, [], $lang);
    return $text === $key ? $greek : $text;
}

/**
 * Format date in Greek
 */
function formatDate($date, $format = 'd/m/Y') {
    if (empty($date)) return '-';
    $dt = is_string($date) ? new DateTime($date) : $date;
    return $dt->format($format);
}

/**
 * Return short Greek day name (Δευ, Τρι, Τετ, Πεμ, Παρ, Σαβ, Κυρ)
 */
function formatDayShort($date) {
    if (empty($date)) return '';
    if (uiLang() !== 'el') return (is_string($date) ? new DateTime($date) : $date)->format('l');
    $dt = is_string($date) ? new DateTime($date) : $date;
    $days = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];
    return $days[(int)$dt->format('w')];
}

/**
 * Format datetime in Greek
 */
function formatDateTime($date, $format = 'd/m/Y H:i') {
    if (empty($date)) return '-';
    $dt = is_string($date) ? new DateTime($date) : $date;
    return $dt->format($format);
}

/**
 * Format date with Greek day name
 */
function formatDateGreek($date) {
    if (empty($date)) return '-';
    if (uiLang() !== 'el') return (is_string($date) ? new DateTime($date) : $date)->format('l, j F Y');
    $dt = is_string($date) ? new DateTime($date) : $date;
    
    $days = ['Κυριακή', 'Δευτέρα', 'Τρίτη', 'Τετάρτη', 'Πέμπτη', 'Παρασκευή', 'Σάββατο'];
    $months = ['', 'Ιανουαρίου', 'Φεβρουαρίου', 'Μαρτίου', 'Απριλίου', 'Μαΐου', 'Ιουνίου', 
               'Ιουλίου', 'Αυγούστου', 'Σεπτεμβρίου', 'Οκτωβρίου', 'Νοεμβρίου', 'Δεκεμβρίου'];
    
    $dayName = $days[(int)$dt->format('w')];
    $day = $dt->format('j');
    $month = $months[(int)$dt->format('n')];
    $year = $dt->format('Y');
    
    return "$dayName, $day $month $year";
}

/**
 * Calculate hours between two times
 */
function calculateHours($start, $end) {
    $startDt = new DateTime($start);
    $endDt = new DateTime($end);
    $diff = $startDt->diff($endDt);
    return round($diff->h + ($diff->days * 24) + ($diff->i / 60), 2);
}

/**
 * Build a Google Calendar "Add Event" link for a shift.
 */
function buildGcalLink(string $title, string $startTime, string $endTime, string $location = ''): string {
    return 'https://calendar.google.com/calendar/render?action=TEMPLATE'
        . '&text=' . rawurlencode($title)
        . '&dates=' . date('Ymd\THis', strtotime($startTime)) . '/' . date('Ymd\THis', strtotime($endTime))
        . '&details=' . rawurlencode('Βάρδια εθελοντισμού')
        . '&location=' . rawurlencode($location);
}

/**
 * Get status badge HTML
 */
function statusBadge($status, $type = 'status') {
    if ($type === 'participation') {
        $colors = PARTICIPATION_COLORS;
        $labels = PARTICIPATION_LABELS;
    } else {
        $colors = STATUS_COLORS;
        $labels = STATUS_LABELS;
    }

    $color = $colors[$status] ?? 'secondary';
    $label = $labels[$status] ?? $status;
    $label = localizedLabel(($type === 'participation' ? 'gui.part.' : 'gui.status.') . $status, $label);

    return '<span class="badge bg-' . $color . '" style="white-space:nowrap">' . h($label) . '</span>';
}

/**
 * Get role badge HTML
 */
function roleBadge($role) {
    $colors = [
        ROLE_SYSTEM_ADMIN     => 'danger',
        ROLE_DEPARTMENT_ADMIN => 'warning',
        ROLE_BRANCH_ADMIN     => 'warning',
        ROLE_SHIFT_LEADER     => 'info',
        ROLE_VOLUNTEER        => 'primary',
    ];

    $color = $colors[$role] ?? 'secondary';
    $label = ROLE_LABELS[$role] ?? $role;
    $label = localizedLabel('gui.role.' . $role, $label);

    return '<span class="badge bg-' . $color . '">' . h($label) . '</span>';
}

/**
 * Get volunteer type badge HTML (returns empty string for plain VOLUNTEER)
 */
function volunteerTypeBadge($type) {
    if (empty($type)) {
        return '';
    }
    $color = VOLUNTEER_TYPE_COLORS[$type] ?? 'secondary';
    $icon = VOLUNTEER_TYPE_ICONS[$type] ?? '';
    $label = VOLUNTEER_TYPE_LABELS[$type] ?? $type;
    $label = localizedLabel('gui.vtype.' . $type, $label);
    
    return ' <span class="badge bg-' . $color . '">' . $icon . ' ' . h($label) . '</span>';
}

function positionBadge($name) {
    if (empty($name)) return '';
    return ' <span class="badge" style="background-color:#6f42c1" title="Θέση στην ομάδα"><i class="bi bi-award-fill"></i> ' . h($name) . '</span>';
}

/**
 * Check if user is a trainee rescuer
 */
function isTraineeRescuer($user = null) {
    if ($user === null) {
        $user = getCurrentUser();
    }
    return ($user['volunteer_type'] ?? VTYPE_RESCUER) === VTYPE_TRAINEE;
}

/**
 * Check if user is a rescuer (graduated)
 */
function isRescuer($user = null) {
    if ($user === null) {
        $user = getCurrentUser();
    }
    return ($user['volunteer_type'] ?? VTYPE_RESCUER) === VTYPE_RESCUER;
}

/**
 * "Σειρά 2025-26" label for a cohort_year (η σχολή ξεκινάει τον Οκτώβριο
 * εκείνης της χρονιάς). Null αν δεν υπάρχει cohort_year.
 */
function cohortLabel($cohortYear) {
    if (empty($cohortYear)) {
        return null;
    }
    $cohortYear = (int) $cohortYear;
    return 'Σειρά ' . $cohortYear . '-' . substr((string) ($cohortYear + 1), 2, 2);
}

/**
 * Προαπαιτούμενα ολοκλήρωσης δοκιμασίας για έναν δόκιμο διασώστη: παρουσίες
 * αποστολών + ώρες Τ.Ε.Π. έναντι των στόχων στο Settings → Προαπαιτούμενα.
 * Ίδιες queries με το profile.php (δεν τις ξαναγράφουμε εκεί) — μία πηγή
 * αλήθειας ώστε profile.php, volunteer-view.php και τα badges λιστών να
 * δείχνουν πάντα το ίδιο ποσοστό/αποτέλεσμα.
 */
function getTraineeCompletionStatus($userId, $user = null) {
    if ($user === null) {
        $user = dbFetchOne("SELECT * FROM users WHERE id = ?", [$userId]);
    }
    $schoolFallbackTypeId = defaultSchoolTrainingMissionTypeId($user);
    $effectiveMissionType = effectiveMissionTypeSql($schoolFallbackTypeId);
    $currentYear = date('Y');

    $attTypeIds = getAttendanceMissionTypeIds();
    $attPlaceholders = implode(',', array_fill(0, count($attTypeIds), '?'));
    $attendance = (int) dbFetchValue(
        "SELECT COUNT(DISTINCT m.id)
         FROM participation_requests pr
         JOIN shifts s ON pr.shift_id = s.id
         JOIN missions m ON s.mission_id = m.id
         WHERE pr.volunteer_id = ? AND pr.attended = 1 AND pr.is_training = 0
         AND YEAR(m.start_datetime) = ?
         AND $effectiveMissionType IN ($attPlaceholders)",
        array_merge([$userId, $currentYear], $attTypeIds)
    );
    $attendanceGoal = (int) getSetting('prereq_attendance_goal', '10');

    $tepHours = (float) dbFetchValue(
        "SELECT COALESCE(SUM(
            CASE WHEN pr.actual_hours IS NOT NULL THEN pr.actual_hours
            ELSE TIMESTAMPDIFF(HOUR, s.start_time, s.end_time) END
        ), 0)
        FROM participation_requests pr
        JOIN shifts s ON pr.shift_id = s.id
        JOIN missions m ON s.mission_id = m.id
        WHERE pr.volunteer_id = ? AND pr.status = ? AND pr.attended = 1 AND pr.is_training = 0
          AND $effectiveMissionType = ?",
        [$userId, PARTICIPATION_APPROVED, getTepMissionTypeId()]
    );
    $tepGoal = (int) getSetting('prereq_tep_hours_goal', '40');

    // A category marked "Προαιρετικό" in Settings → Προαπαιτούμενα still
    // counts and displays normally, it just stops gating completion.
    $attendanceRequired = getSetting('prereq_attendance_required', '1') === '1';
    $tepRequired = getSetting('prereq_tep_required', '1') === '1';

    return [
        'attendance' => $attendance,
        'attendance_goal' => $attendanceGoal,
        'tep_hours' => $tepHours,
        'tep_goal' => $tepGoal,
        'meets_prereqs' => (!$attendanceRequired || $attendance >= $attendanceGoal)
                         && (!$tepRequired || $tepHours >= $tepGoal),
    ];
}

/**
 * Cohort badge για λίστες: δείχνει σε ποια σειρά ανήκει ο εθελοντής και, αν
 * είναι ακόμα δόκιμος, αν έχει ήδη καλύψει τα προαπαιτούμενα ολοκλήρωσης —
 * αυτό ξεχωρίζει οπτικά τις 2 ταυτόχρονες σειρές (Οκτώβριος-Δεκέμβριος): η
 * νέα σειρά "σε εξέλιξη" vs η περσινή "ολοκλήρωσε, εκκρεμεί προαγωγή".
 * $completion: αποτέλεσμα getTraineeCompletionStatus(), null αν δεν έχει
 * υπολογιστεί (π.χ. ο εθελοντής δεν είναι TRAINEE_RESCUER).
 */
function cohortStatusBadge($cohortYear, $volunteerType, $completion = null) {
    $label = cohortLabel($cohortYear);
    if ($label === null) {
        return '';
    }
    if ($volunteerType !== VTYPE_TRAINEE) {
        return ' <span class="badge bg-secondary">' . h($label) . '</span>';
    }
    if ($completion && $completion['meets_prereqs']) {
        return ' <span class="badge bg-warning text-dark" title="Κάλυψε τις προϋποθέσεις ολοκλήρωσης — εκκρεμεί προαγωγή σε Διασώστη">'
             . h($label) . ' · ολοκλήρωσε, εκκρεμεί προαγωγή</span>';
    }
    $pct = '';
    if ($completion) {
        $attPct = $completion['attendance_goal'] > 0 ? min(100, round($completion['attendance'] / $completion['attendance_goal'] * 100)) : 0;
        $tepPct = $completion['tep_goal'] > 0 ? min(100, round($completion['tep_hours'] / $completion['tep_goal'] * 100)) : 0;
        $pct = ' · ' . $attPct . '% παρ. / ' . $tepPct . '% Τ.Ε.Π.';
    }
    return ' <span class="badge bg-info" title="Σε εξέλιξη">' . h($label) . $pct . '</span>';
}

/**
 * CSRF token generation
 */
function csrfToken() {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * CSRF token input field
 */
function csrfField() {
    return '<input type="hidden" name="csrf_token" value="' . csrfToken() . '">';
}

/**
 * True only if both tokens are non-empty strings that match.
 *
 * hash_equals('', '') === true, so a session that never got a token (a
 * state-changing request landing before any page called csrfToken()) would
 * let an attacker-submitted empty csrf_token through a bare hash_equals()
 * check. Also rejects a non-string token (e.g. a tampered csrf_token[]=x)
 * instead of letting it reach hash_equals() and throw a TypeError, or reach
 * a (string) cast and trigger "Array to string conversion".
 */
function isValidCsrfToken(mixed $sessionToken, mixed $postToken): bool {
    return is_string($sessionToken) && $sessionToken !== ''
        && is_string($postToken) && $postToken !== ''
        && hash_equals($sessionToken, $postToken);
}

/**
 * Verify CSRF token.
 */
function verifyCsrf() {
    // Block all writes during role preview mode
    if (function_exists('isPreviewMode') && isPreviewMode()) {
        setFlash('error', 'Δεν μπορείτε να κάνετε αλλαγές κατά τη διάρκεια προεπισκόπησης ρόλου.');
        redirect('dashboard.php');
    }
    if (!isValidCsrfToken($_SESSION['csrf_token'] ?? null, $_POST['csrf_token'] ?? null)) {
        setFlash('error', 'Μη έγκυρο αίτημα. Παρακαλώ δοκιμάστε ξανά.');
        // Do NOT use HTTP_REFERER — it is attacker-controlled and enables open redirect
        redirect('dashboard.php');
    }
}

/**
 * Sanitize input — trims whitespace only.
 * Do NOT strip HTML here: data must be stored as-is and escaped at output
 * with h(). Stripping tags here corrupts rich-text fields (email templates,
 * mission descriptions with formatting, etc.).
 */
function sanitize($input) {
    if (is_array($input)) {
        return array_map('sanitize', $input);
    }
    return trim($input ?? '');
}

/**
 * Get POST value
 */
function post($key, $default = '') {
    return isset($_POST[$key]) ? sanitize($_POST[$key]) : $default;
}

/**
 * Get GET value
 */
function get($key, $default = '') {
    return isset($_GET[$key]) ? sanitize($_GET[$key]) : $default;
}

/**
 * Log audit trail
 */
function logAudit($action, $tableName = null, $recordId = null, $oldData = null, $newData = null) {
    $userId = getCurrentUserId();
    
    // If newData is provided, convert both oldData and newData to JSON for notes
    $notes = null;
    if ($newData !== null) {
        $notes = json_encode(['old' => $oldData, 'new' => $newData]);
    } elseif (is_array($oldData)) {
        // If oldData is array but no newData, treat oldData as additional data
        $notes = json_encode($oldData);
    } else {
        // Otherwise, oldData is just notes text
        $notes = $oldData;
    }
    
    try {
        dbInsert(
            "INSERT INTO audit_logs (user_id, action, table_name, record_id, notes, ip_address, user_agent, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, NOW())",
            [
                $userId,
                $action,
                $tableName,
                $recordId,
                $notes,
                $_SERVER['REMOTE_ADDR'] ?? null,
                mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000)
            ]
        );
    } catch (Exception $e) {
        // Don't crash the app if audit_logs table is missing or broken
        error_log("[logAudit] Failed: " . $e->getMessage());
    }
}

/**
 * Pagination helper
 */
function paginate($totalItems, $currentPage = 1, $perPage = 20) {
    $totalPages = ceil($totalItems / $perPage);
    $currentPage = max(1, min($currentPage, $totalPages));
    $offset = ($currentPage - 1) * $perPage;
    
    return [
        'total' => $totalItems,
        'per_page' => $perPage,
        'current_page' => $currentPage,
        'total_pages' => $totalPages,
        'offset' => $offset,
        'has_prev' => $currentPage > 1,
        'has_next' => $currentPage < $totalPages,
    ];
}

/**
 * Render pagination links.
 * Automatically preserves all current GET query parameters so filters are
 * never lost when clicking to a different page.
 * The legacy $baseUrl parameter is accepted but ignored.
 */
function paginationLinks($pagination, $baseUrl = null) {
    if ($pagination['total_pages'] <= 1) return '';

    // Build base URL from current request, stripping any existing 'page' param
    $params = $_GET;
    unset($params['page']);
    $base = '?' . ($params ? http_build_query($params) . '&' : '');

    $html  = '<nav aria-label="Σελιδοποίηση"><ul class="pagination justify-content-center">';

    // Previous
    if ($pagination['has_prev']) {
        $html .= '<li class="page-item"><a class="page-link" href="' . h($base) . 'page=' . ($pagination['current_page'] - 1) . '">«</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">«</span></li>';
    }

    // Pages — collapse long ranges with ellipsis
    $current    = $pagination['current_page'];
    $total      = $pagination['total_pages'];
    $showAlways = [1, $total];

    for ($i = 1; $i <= $total; $i++) {
        $near = abs($i - $current) <= 2;
        if (!$near && !in_array($i, $showAlways)) {
            // Show a single ellipsis placeholder (only once per gap)
            if ($i === 2 || $i === $total - 1) {
                $html .= '<li class="page-item disabled"><span class="page-link">…</span></li>';
            }
            continue;
        }
        if ($i === $current) {
            $html .= '<li class="page-item active"><span class="page-link">' . $i . '</span></li>';
        } else {
            $html .= '<li class="page-item"><a class="page-link" href="' . h($base) . 'page=' . $i . '">' . $i . '</a></li>';
        }
    }

    // Next
    if ($pagination['has_next']) {
        $html .= '<li class="page-item"><a class="page-link" href="' . h($base) . 'page=' . ($pagination['current_page'] + 1) . '">»</a></li>';
    } else {
        $html .= '<li class="page-item disabled"><span class="page-link">»</span></li>';
    }

    $html .= '</ul></nav>';
    return $html;
}

/**
 * Check if request is POST
 */
function isPost() {
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

/**
 * Check if request is AJAX
 */
function isAjax() {
    return !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && 
           strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
}

/**
 * JSON response
 */
function jsonResponse($data, $statusCode = 200) {
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Get application setting from database (with per-request static cache)
 * Using static instead of $_SESSION prevents stale values across users
 * when an admin updates settings.
 */
function getSetting($key, $default = null) {
    static $cache = null;

    if ($cache === null) {
        $cache = [];
        try {
            $rows = dbFetchAll("SELECT setting_key, setting_value FROM settings");
            foreach ($rows as $row) {
                $cache[$row['setting_key']] = $row['setting_value'];
            }
        } catch (Exception $e) {
            // Database might not be ready
            return $default;
        }
    }

    return $cache[$key] ?? $default;
}

/** An answer from another server slower than this is worth a log line even when it succeeded. */
if (!defined('EXTERNAL_CALL_SLOW_MS')) define('EXTERNAL_CALL_SLOW_MS', 3000);

/**
 * One diagnostic line for a request this server sent to somebody else (a map
 * server, a weather service, GitHub, a push service): what kind it was, who
 * answered, with which status, how long it took and the limit it was given. A
 * hang that ends at the limit then reads as "ms equals timeout", which is how
 * a stuck dependency is told from a slow page in the host's error log.
 *
 * Only failures and slow answers are written, so a healthy site stays quiet.
 * It takes the HOST, never the URL, and the note is stripped of anything that
 * looks like a key or a token: the URLs of these services carry API keys in
 * their query strings, and cURL's own error text can repeat them. No cookie,
 * header, body or user data is ever passed in.
 *
 * @param int $status HTTP status, or 0 when there was no answer at all
 */
function externalCallLog(string $type, string $host, int $status, float $startedAt, int $timeoutSeconds, string $note = ''): void {
    $ms = (int) round((microtime(true) - $startedAt) * 1000);
    if ($status >= 200 && $status < 300 && $ms < EXTERNAL_CALL_SLOW_MS) return;

    $note = preg_replace('/([?&](?:appid|api_?key|key|token|access_token|secret)=)[^&\s]+/i', '$1[hidden]', $note);
    $note = trim((string) preg_replace('/\s+/', ' ', (string) $note));
    error_log(sprintf(
        '[ext] type=%s host=%s status=%d ms=%d timeout=%ds%s',
        preg_replace('/[^a-z0-9_-]/i', '', $type),
        preg_replace('/[^a-z0-9.\-]/i', '', $host),
        $status,
        $ms,
        $timeoutSeconds,
        $note !== '' ? ' note=' . mb_substr($note, 0, 120) : ''
    ));
}

/**
 * The pause that keeps a struggling outside service from being asked again and
 * again. A request that calls out holds a PHP worker and a database connection
 * for as long as the other side takes, and a shared host has only a handful of
 * each: when a call fails, every request on the site answers without asking for
 * a while, instead of each one waiting out the same timeout.
 *
 * One settings row per service holds "do not ask until" (a Unix time). It is
 * read straight from the database on purpose: a pause set by another request a
 * moment ago must be seen at once, and getSetting() keeps its answer for the
 * whole request.
 */
function externalBreakerPausedUntil(string $key): int {
    $until = (int) dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]);
    return $until > time() ? $until : 0;
}

/** A call failed: leave the service alone for $seconds. */
function externalBreakerTrip(string $key, int $seconds): void {
    dbExecute(
        "INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES (?, ?, NOW(), NOW())
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()",
        [$key, (string) (time() + $seconds)]
    );
}

/** The service answered: it is back, whatever the pause said. Writes nothing when there is no pause to lift. */
function externalBreakerClear(string $key): void {
    $row = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = ?", [$key]);
    if ($row !== false && $row !== null && (int) $row > 0) {
        dbExecute("UPDATE settings SET setting_value = '0', updated_at = NOW() WHERE setting_key = ?", [$key]);
    }
}

/**
 * Column order for the "latest ping per volunteer" GROUP BY.
 *
 * `SELECT user_id, shift_id, MAX(id) FROM volunteer_pings WHERE shift_id IN (...)
 * GROUP BY ... has two possible orders. user_id, shift_id loose-scans
 * idx_pings_user_shift, so its cost grows with every volunteer who has EVER
 * pinged. shift_id, user_id loose-scans idx_pings_shift_user (migration 179),
 * bounded by the volunteers of THIS mission. Same rows either way; but the
 * second order without that index is about 7x slower, so it is only used once
 * the migration that creates the index has been recorded. A stale (lower)
 * value is harmless: it just keeps the old order.
 */
function pingLatestGroupBy(): string {
    return ((int) getSetting('db_schema_version', '0') >= 179) ? 'shift_id, user_id' : 'user_id, shift_id';
}

/**
 * Which Android app belongs to the site serving this request.
 *
 * Matched on host rather than on a setting an admin has to remember to set:
 * offering the wrong organisation's app is a silent failure that only shows up
 * as a confused volunteer, so it must not depend on anyone doing anything.
 * The host is normalised (port stripped, leading www. dropped) because the
 * same deployment answers on more than one form of its own name.
 *
 * @return array{slug:string, version:string, label:string, file:string, exists:bool}
 */
function androidAppForThisSite(): array {
    $host = strtolower($_SERVER['HTTP_HOST'] ?? '');
    $host = preg_replace('/:\d+$/', '', $host);
    $host = preg_replace('/^www\./', '', $host);

    $apps = ANDROID_APPS;
    $app = $apps[$host] ?? $apps[ANDROID_APP_DEFAULT];

    $app['file'] = $app['slug'] . '-' . $app['version'] . '.apk';
    // Checked rather than assumed: a deployment that has not had the APK
    // uploaded yet should say so, not hand out a link that 404s.
    $app['exists'] = is_file(__DIR__ . '/../assets/downloads/' . $app['file']);
    return $app;
}

/**
 * Clear settings cache (forces reload on next getSetting() call)
 */
function clearSettingsCache() {
    // No-op for backward compatibility — static cache auto-resets per request.
    // Call getSetting() after saving settings; new request will fetch fresh data.
}

/**
 * Input validation helpers
 */
function validateRequired($value, $fieldName = 'Πεδίο') {
    if (empty($value)) {
        return "$fieldName είναι υποχρεωτικό";
    }
    return null;
}

function validateEmail($email) {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return "Μη έγκυρη διεύθυνση email";
    }
    return null;
}

function validateLength($value, $min, $max, $fieldName = 'Πεδίο') {
    $len = mb_strlen($value);
    if ($len < $min) {
        return "$fieldName πρέπει να είναι τουλάχιστον $min χαρακτήρες";
    }
    if ($len > $max) {
        return "$fieldName δεν μπορεί να υπερβαίνει τους $max χαρακτήρες";
    }
    return null;
}

function validateNumber($value, $min = null, $max = null, $fieldName = 'Πεδίο') {
    if (!is_numeric($value)) {
        return "$fieldName πρέπει να είναι αριθμός";
    }
    $num = (float)$value;
    if ($min !== null && $num < $min) {
        return "$fieldName πρέπει να είναι τουλάχιστον $min";
    }
    if ($max !== null && $num > $max) {
        return "$fieldName δεν μπορεί να υπερβαίνει το $max";
    }
    return null;
}

function validateDate($date, $fieldName = 'Ημερομηνία') {
    $d = DateTime::createFromFormat('Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date) {
        return "$fieldName δεν είναι έγκυρη";
    }
    return null;
}

function validateDateTime($datetime, $fieldName = 'Ημερομηνία/Ώρα') {
    $d = DateTime::createFromFormat('Y-m-d H:i', $datetime);
    if (!$d || $d->format('Y-m-d H:i') !== $datetime) {
        return "$fieldName δεν είναι έγκυρη";
    }
    return null;
}

/**
 * Validate multiple fields and return all errors
 */
function validateFields($validations) {
    $errors = [];
    foreach ($validations as $validation) {
        $error = call_user_func_array($validation[0], array_slice($validation, 1));
        if ($error !== null) {
            $errors[] = $error;
        }
    }
    return $errors;
}

/**
 * Get all application settings.
 * Reuses getSetting()'s per-request cache — no duplicate DB query.
 */
function getSettings() {
    $defaults = [
        'app_name' => 'VolunteerOps',
        'app_description' => 'Σύστημα Διαχείρισης Εθελοντών',
        'app_logo' => '',
        'admin_email' => '',
        'timezone' => 'Europe/Athens',
        'date_format' => 'd/m/Y',
    ];
    
    $result = [];
    foreach ($defaults as $key => $defaultValue) {
        $result[$key] = getSetting($key, $defaultValue);
    }
    return $result;
}

// Training module functions moved to includes/training-functions.php

/**
 * Return mission_type IDs from a CSV setting key, with fallback DB lookup.
 */
function getPrereqMissionTypeIds(string $settingKey, string $fallbackSql = '', array $fallbackParams = []): array {
    static $cache = [];
    if (isset($cache[$settingKey])) return $cache[$settingKey];

    $csv = getSetting($settingKey, '');
    if ($csv !== '') {
        $cache[$settingKey] = array_map('intval', array_filter(explode(',', $csv), 'strlen'));
    } elseif ($fallbackSql) {
        $cache[$settingKey] = array_map('intval', array_column(dbFetchAll($fallbackSql, $fallbackParams), 'id'));
    } else {
        $cache[$settingKey] = [];
    }
    return $cache[$settingKey];
}

/**
 * Return the mission_type id for Τ.Ε.Π. (cached per request).
 */
function getTepMissionTypeId(): int {
    $ids = getPrereqMissionTypeIds('prereq_tep_mission_types', "SELECT id FROM mission_types WHERE name = 'Τ.Ε.Π.' LIMIT 1");
    return $ids[0] ?? 0;
}

/**
 * Return the mission_type id for Επανεκπαίδευση Εθελοντών missions (cached per request).
 */
function getEduMissionTypeId(): int {
    $ids = getPrereqMissionTypeIds('prereq_edu_mission_types', "SELECT id FROM mission_types WHERE name = 'Επανεκπαίδευση Εθελοντών' LIMIT 1");
    return $ids[0] ?? 0;
}

/**
 * Return mission_type IDs that count for annual attendance (Υγειονομική + Διασωστική).
 */
function getAttendanceMissionTypeIds(): array {
    return getPrereqMissionTypeIds('prereq_mission_types', "SELECT id FROM mission_types WHERE name IN ('Υγειονομική', 'Διασωστική')");
}

/**
 * Return true if the given mission_type_id is the Τ.Ε.Π. type.
 */
function isTepMission(int $missionTypeId): bool {
    return $missionTypeId === getTepMissionTypeId();
}

/**
 * Return true if the current user can see Τ.Ε.Π. missions.
 * Every user can (v3.369.0); until then it was admins, trainees and the
 * responsible person only. Kept as a function so all the list/calendar/view
 * call sites stay the single switch if the restriction ever returns.
 */
function canSeeTep(?int $responsibleUserId = null): bool {
    return true;
}

/**
 * Return the mission_type id for «Εκπαίδευση Σχολής» missions (cached per request).
 */
function getSchoolTrainingMissionTypeId(): int {
    $ids = getPrereqMissionTypeIds('prereq_school_training_mission_types', "SELECT id FROM mission_types WHERE name = 'Εκπαίδευση Σχολής' LIMIT 1");
    return $ids[0] ?? 0;
}

/**
 * Return the mission_type id for «Ώρες Εκπαιδευτή» (cached per request).
 */
function getInstructorMissionTypeId(): int {
    $ids = getPrereqMissionTypeIds('prereq_instructor_mission_types', "SELECT id FROM mission_types WHERE name = 'Ώρες Εκπαιδευτή' LIMIT 1");
    return $ids[0] ?? 0;
}

/**
 * Return the mission_type id for «Εθελοντική» (cached per request).
 */
function getVolunteerMissionTypeId(): int {
    $ids = getPrereqMissionTypeIds('prereq_volunteer_mission_types', "SELECT id FROM mission_types WHERE name = 'Εθελοντική' LIMIT 1");
    return $ids[0] ?? 0;
}

/**
 * Return the volunteer_positions id for «Εκπαιδευτής» (cached per request).
 */
function getInstructorPositionId(): int {
    static $id = null;
    if ($id === null) {
        $id = (int) dbFetchValue("SELECT id FROM volunteer_positions WHERE name = 'Εκπαιδευτής' LIMIT 1");
    }
    return $id;
}

/**
 * Check if the user currently holds the «Εκπαιδευτής» team position.
 * This is the global, profile-level position (users.position_id), not a
 * per-mission role — there is no per-mission role concept in this app.
 */
function isInstructor($user = null): bool {
    if ($user === null) {
        $user = getCurrentUser();
    }
    $positionId = (int) ($user['position_id'] ?? 0);
    return $positionId > 0 && $positionId === getInstructorPositionId();
}

/**
 * The mission_type id a participant's hours on a «Εκπαίδευση Σχολής» mission
 * default to, absent an explicit per-participant override: instructors earn
 * instructor hours, trainees keep the school-training credit itself (it's
 * the mandatory hours they need to graduate), everyone else (plain rescuers/
 * assistants helping out) earns ordinary volunteer hours.
 */
function defaultSchoolTrainingMissionTypeId($user = null): int {
    if ($user === null) {
        $user = getCurrentUser();
    }
    if (isInstructor($user)) {
        return getInstructorMissionTypeId();
    }
    if (isTraineeRescuer($user)) {
        return getSchoolTrainingMissionTypeId();
    }
    return getVolunteerMissionTypeId();
}

/**
 * SQL expression for a participant's EFFECTIVE mission_type_id in a stats
 * query scoped to one known volunteer: an explicit per-participant override
 * (participation_requests.override_mission_type_id) always wins; failing
 * that, a «Εκπαίδευση Σχολής» mission resolves per that volunteer's role
 * (see defaultSchoolTrainingMissionTypeId — pass its result as
 * $roleFallbackTypeId, computed once by the caller since every row in a
 * single-volunteer query shares the same role); any other mission type is
 * simply itself. $prAlias/$missionAlias must match the query's own aliases
 * for participation_requests / missions.
 */
function effectiveMissionTypeSql(int $roleFallbackTypeId, string $prAlias = 'pr', string $missionAlias = 'm'): string {
    $schoolTypeId = getSchoolTrainingMissionTypeId();
    return "COALESCE($prAlias.override_mission_type_id, IF($missionAlias.mission_type_id = $schoolTypeId, $roleFallbackTypeId, $missionAlias.mission_type_id))";
}

/**
 * CSV formula-injection guard.
 *
 * Excel, LibreOffice and Google Sheets evaluate any cell whose text begins
 * with = + - @ (or a leading tab/CR that they strip first) as a FORMULA, not
 * as text. Almost every column this app exports is user-typed: volunteer and
 * citizen names, chat messages, activity text, department names. The worst
 * case is not even a registered volunteer - visitor-join.php creates an
 * account from an UNAUTHENTICATED form with no character restriction on the
 * name, and that name lands in the mission chat export a coordinator then
 * opens in Excel.
 *
 * A leading apostrophe is the standard neutraliser: spreadsheets treat the
 * cell as literal text and do not display the apostrophe itself.
 *
 * Numeric cells are returned untouched, which is what keeps this from
 * mangling real data: "-5" is a negative number and must stay one, while
 * "-5+cmd|'/c calc'!A0" is not numeric and does get quoted.
 */
function csvSafeCell($value): string {
    $s = (string) $value;
    if ($s === '' || is_numeric($s)) {
        return $s;
    }
    return strpos("=+-@\t\r", $s[0]) !== false ? "'" . $s : $s;
}

/**
 * Drop-in replacement for fputcsv() that runs every cell through
 * csvSafeCell() first. Call sites keep their exact shape - only the function
 * name changes - so this cannot reorder or drop a column by accident.
 *
 * $escape is passed explicitly and defaults to '' (no escaping). PHP 8.4
 * deprecates calling fputcsv() without it, and on a live site running 8.4
 * that deprecation is printed straight into the download — every row of
 * every CSV export came out interleaved with "Deprecated: fputcsv(): the
 * $escape parameter must be provided", server path included. A CSV writer
 * emitting warnings into its own stream corrupts the file it is producing,
 * so this is not a cosmetic notice.
 *
 * '' rather than the historical '\\' because RFC 4180 has no escape
 * character and Excel does not understand one: a backslash-escaped quote is
 * exactly how a field ending in \ breaks the quoting for everything after
 * it. It is also the value PHP itself intends to make the default. Call
 * sites that deliberately want the legacy behaviour can still pass '\\'.
 *
 * The separator/enclosure/escape parameters exist because two call sites
 * (citizens.php, citizen-certificates.php) were already passing ';' and had
 * been doing nothing at all: the old two-argument signature swallowed them
 * silently, so those exports shipped comma-delimited while their code said
 * semicolon. They now get the delimiter they always asked for.
 */
function fputcsvSafe($handle, array $row, string $separator = ',', string $enclosure = '"', string $escape = '') {
    return fputcsv($handle, array_map('csvSafeCell', $row), $separator, $enclosure, $escape);
}

/**
 * Creates an upload directory if it is missing and, just as importantly, makes
 * sure Apache will refuse to serve anything out of it directly.
 *
 * Every gated file under uploads/ has its gate in PHP - mission-photo-view.php,
 * mission-voice-play.php, volunteer-doc-download.php. Apache knows nothing about
 * any of it: handed a URL it recognises, it serves the bytes and the gate never
 * runs. The stored names carry a timestamp plus four random bytes, but obscurity
 * is not the access control these files deserve, and the names are not secret
 * either - they appear in audit log payloads.
 *
 * Written from PHP rather than committed to the repo because uploads/ is
 * gitignored, so a committed .htaccess would never reach a deployment.
 *
 * Both syntaxes are emitted: the app runs on Apache 2.4 (mod_authz_core), but
 * the existing uploads/.htaccess is 2.2-style, so mod_access_compat is in play
 * on at least some hosts and the fallback costs four lines. A child .htaccess
 * overrides the parent per-extension rules - verified against uploads/.htaccess,
 * which explicitly allows jpe?g|png|gif|webp from all.
 *
 * PHP reads these files straight off disk, so every gated endpoint is unaffected;
 * only Apache is. Both filesystem calls are silenced on purpose: this runs on the
 * photo-serving path, display_errors is on in production, and a warning printed
 * into an image stream corrupts the image it is attached to.
 */
function ensurePrivateUploadDir(string $dir): void {
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    // Deliberately not nested inside the branch above. On every existing
    // deployment the directory is already there, so a guard written only when
    // the directory is created would never be written at all.
    $guard = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($guard)) {
        @file_put_contents(
            $guard,
            "Require all denied\n<IfModule !mod_authz_core.c>\n    Order Deny,Allow\n    Deny from all\n</IfModule>\n"
        );
    }
}

/**
 * Where somebody stands on the volunteers' leaderboard, and out of how many.
 *
 * ONE definition for every page that shows a rank (leaderboard.php, the
 * dashboard card, my-points.php). They used to count three different crowds:
 * the leaderboard counted every active user who is not deleted, the dashboard
 * only volunteers and shift leaders, and my-points.php every active user
 * INCLUDING soft-deleted ones — so a volunteer could be 2nd on the leaderboard
 * and 5th on their own page because three people who had left stood above them
 * on one and not on the other.
 *
 * The crowd is the leaderboard's own list: active, not deleted. Ties are broken
 * by name, exactly as that list is sorted (total_points DESC, name ASC), so the
 * number shown is the position they hold in the list rather than "the best of a
 * tie" — two people on equal points used to both read as the same rank while
 * the list put one under the other.
 *
 * Returns ['rank' => int, 'total' => int, 'points' => int], or null for
 * somebody who is not on the board (inactive, deleted, unknown).
 */
function leaderboardPosition(int $userId): ?array {
    $me = dbFetchOne(
        "SELECT name, total_points FROM users WHERE id = ? AND is_active = 1 AND deleted_at IS NULL",
        [$userId]
    );
    if (!$me) {
        return null;
    }
    $ahead = (int) dbFetchValue(
        "SELECT COUNT(*) FROM users
         WHERE is_active = 1 AND deleted_at IS NULL
           AND (total_points > ? OR (total_points = ? AND name < ?))",
        [$me['total_points'], $me['total_points'], $me['name']]
    );
    $total = (int) dbFetchValue("SELECT COUNT(*) FROM users WHERE is_active = 1 AND deleted_at IS NULL");
    return ['rank' => $ahead + 1, 'total' => $total, 'points' => (int) $me['total_points']];
}

/**
 * The first rows of the leaderboard, in the order leaderboard.php lists them
 * (total_points DESC, name ASC; active, not deleted, any role) — for the
 * dashboard's «Κορυφαίοι Εθελοντές».
 *
 * That widget used to run its own query for role = VOLUNTEER only, with no
 * deleted_at test and no tie-break, so somebody could be 2nd in it because the
 * shift leaders and administrators above them were left out, and 5th on the
 * leaderboard and on their own page. Same list as the leaderboard now, so the
 * number beside a name in the widget is that person's rank everywhere.
 * Hours and shifts are lifetime, as the widget always actually computed them.
 */
function leaderboardTop(int $limit = 5): array {
    $limit = max(1, min(100, $limit));
    return dbFetchAll(
        // The top N users are picked first and only they are joined to
        // participation_requests, instead of counting every volunteer's shifts
        // and then throwing all but N rows away.
        "SELECT t.id, t.name, t.total_points,
                COUNT(DISTINCT pr.id) AS shifts_count,
                COALESCE(SUM(pr.actual_hours), 0) AS total_hours
         FROM (SELECT id, name, total_points
                 FROM users
                WHERE is_active = 1 AND deleted_at IS NULL
                ORDER BY total_points DESC, name ASC
                LIMIT {$limit}) t
         LEFT JOIN participation_requests pr ON pr.volunteer_id = t.id AND pr.attended = 1 AND pr.is_training = 0
         GROUP BY t.id, t.name, t.total_points
         ORDER BY t.total_points DESC, t.name ASC"
    );
}

/**
 * Lifetime hours per volunteer: the same measure the municipality report ranks
 * by (attended participations in missions that are not deleted, summed
 * actual_hours), over all time. Only people with at least one attended
 * participation appear, exactly like that report's volunteer list.
 *
 * NO is_active / deleted_at test on users, on purpose: the report has none, and
 * the whole point of this board is that its crowd and position equal the
 * report's. (v3.368.3 filtered them out and read 52 of 55 against the report's
 * 53 of 58 — the three missing were people no longer active.)
 *
 * SQL derived table shared by hoursRankPosition() and hoursRankTop(), so the
 * dashboard's rank card and its top list cannot drift apart.
 */
function hoursRankSql(): string {
    return "SELECT u.id, u.name, u.total_points,
                   COUNT(DISTINCT pr.id) AS shifts_count,
                   COALESCE(SUM(pr.actual_hours), 0) AS total_hours
              FROM users u
              JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
              JOIN shifts s ON pr.shift_id = s.id
              JOIN missions m ON s.mission_id = m.id AND m.deleted_at IS NULL
             GROUP BY u.id, u.name, u.total_points";
}

/**
 * Where somebody stands by volunteering hours, and out of how many people have
 * any. Order is total_hours DESC, name ASC — the municipality report's order.
 *
 * Returns ['rank' => int, 'total' => int, 'hours' => float], or null for
 * somebody with no attended participation yet (not on this board).
 */
function hoursRankPosition(int $userId): ?array {
    $board = hoursRankSql();
    $me = dbFetchOne("SELECT name, total_hours FROM ({$board}) b WHERE b.id = ?", [$userId]);
    if (!$me) {
        return null;
    }
    $ahead = (int) dbFetchValue(
        "SELECT COUNT(*) FROM ({$board}) b
          WHERE b.total_hours > ? OR (b.total_hours = ? AND b.name < ?)",
        [$me['total_hours'], $me['total_hours'], $me['name']]
    );
    $total = (int) dbFetchValue("SELECT COUNT(*) FROM ({$board}) b");
    return ['rank' => $ahead + 1, 'total' => $total, 'hours' => (float) $me['total_hours']];
}

/**
 * The first rows of the hours ranking, in the order hoursRankPosition() counts
 * them, for the dashboard's «Κορυφαίοι Εθελοντές».
 */
function hoursRankTop(int $limit = 5): array {
    $limit = max(1, min(100, $limit));
    return dbFetchAll(hoursRankSql() . " ORDER BY total_hours DESC, u.name ASC LIMIT {$limit}");
}

/**
 * Consecutive calendar months, counting back from the current month, with at
 * least one attended non-training participation. An incomplete current month
 * with zero attendance so far never breaks or starts the streak — the walk
 * begins at the previous month instead, so a volunteer isn't penalized on the
 * 1st of the month for not having volunteered yet today.
 */
function volunteerAttendanceStreak(int $userId): int {
    $months = dbFetchAll(
        "SELECT DISTINCT DATE_FORMAT(s.start_time, '%Y-%m') AS ym
         FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE pr.volunteer_id = ? AND pr.attended = 1 AND pr.is_training = 0",
        [$userId]
    );
    $attendedSet = array_flip(array_column($months, 'ym'));

    $cursor = new DateTime('first day of this month');
    if (!isset($attendedSet[$cursor->format('Y-m')])) {
        $cursor->modify('-1 month');
    }

    $streak = 0;
    while (isset($attendedSet[$cursor->format('Y-m')])) {
        $streak++;
        $cursor->modify('-1 month');
    }
    return $streak;
}

/**
 * The «Νέα ανακοίνωση» popup: what this user is to be shown on this page load
 * (v3.396.0).
 *
 * Partner-organisation guests and mission visitors (is_external) are never
 * shown any. They are on the app to work one operation, and the popup used to
 * come back on every refresh for them for a plain reason: their account may
 * only reach the Action Room's own scripts (bootstrap.php's guest gate), so the
 * «Κατάλαβα» request to announcement-dismiss.php was answered with a 302 to the
 * war room, the dismissal was never written, and the next page load showed the
 * same popup again. Nothing is read or written for them here.
 *
 * Everybody else sees only the latest three, newest first; anything older than
 * that is dismissed on the spot (these are "check this out" notices, not a
 * mandatory read, so somebody back after a long absence never faces a wall of
 * popups). 'earlier' says how many were folded away.
 *
 * @return array{pending: array, earlier: int}
 */
function loadPendingAnnouncementsForUser(int $userId, bool $isExternalGuest): array {
    if ($isExternalGuest) {
        return ['pending' => [], 'earlier' => 0];
    }
    $all = dbFetchAll(
        "SELECT a.id, a.version, a.title, a.body, a.created_at
         FROM announcements a
         LEFT JOIN announcement_dismissals ad ON ad.announcement_id = a.id AND ad.user_id = ?
         WHERE a.is_active = 1 AND ad.id IS NULL
         ORDER BY a.created_at DESC, a.id DESC",
        [$userId]
    );
    $older = array_slice($all, 3);
    markAnnouncementsDismissed($userId, array_column($older, 'id'));
    return ['pending' => array_slice($all, 0, 3), 'earlier' => count($older)];
}

/**
 * Records that this user has dealt with these announcements, for good and for
 * every device and tab: the row is per user, not per browser. Idempotent.
 *
 * footer.php calls this at the moment it writes the popup into the page, not
 * when «Κατάλαβα» is pressed. Waiting for the button meant the popup returned
 * on every refresh whenever that request did not arrive: a phone in the field
 * with a poor signal, a tab closed or refreshed with the popup still open, or
 * the Action Room reloading itself under it. An announcement is shown once.
 */
function markAnnouncementsDismissed(int $userId, array $announcementIds): void {
    foreach (array_filter(array_map('intval', $announcementIds)) as $announcementId) {
        dbExecute(
            "INSERT IGNORE INTO announcement_dismissals (announcement_id, user_id, dismissed_at) VALUES (?, ?, NOW())",
            [$announcementId, $userId]
        );
    }
}

/**
 * Check whether a URL is an allowed Google Maps link safe to fetch server-side.
 * Exact host match (no regex-prefix matching) with userinfo, backslash, and
 * non-standard port rejection so bypasses like maps.google.com.evil.com or
 * goo.gl@127.0.0.1 cannot pass.
 */
function isAllowedMapsUrl(string $url): bool {
    $url = trim($url);
    if ($url === '' || str_contains($url, '\\')) {
        return false;
    }

    $parts = parse_url($url);
    if ($parts === false) {
        return false;
    }

    $scheme = strtolower($parts['scheme'] ?? '');
    if ($scheme !== 'http' && $scheme !== 'https') {
        return false;
    }

    if (isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }

    if (isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true)) {
        return false;
    }

    $host = strtolower($parts['host'] ?? '');
    if ($host === '') {
        return false;
    }

    // consent.google.com is allowed as a pass-through hop because EU/GR requests
    // to maps.google.com can 302-bounce through Google's GDPR consent interstitial
    // before landing back on www.google.com/maps; the next hop is still re-validated.
    if (in_array($host, ['maps.app.goo.gl', 'goo.gl', 'maps.google.com', 'consent.google.com'], true)) {
        return true;
    }

    if ($host === 'www.google.com') {
        $path = $parts['path'] ?? '';
        return $path === '/maps' || str_starts_with($path, '/maps/');
    }

    return false;
}

/**
 * Resolve a redirect Location header against the current URL for Google Maps
 * link resolution. Returns null if the target cannot be constructed.
 */
function resolveMapsRedirectUrl(string $currentUrl, string $location): ?string {
    $location = trim($location);
    if ($location === '') {
        return null;
    }

    // Already has an explicit scheme (let isAllowedMapsUrl accept/reject it).
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
        return $location;
    }

    $base = parse_url($currentUrl);
    if ($base === false || empty($base['scheme']) || empty($base['host'])) {
        return null;
    }

    $scheme = strtolower($base['scheme']);
    // Protocol-relative redirect (e.g. //maps.google.com/...)
    if (str_starts_with($location, '//')) {
        return $scheme . ':' . $location;
    }

    $portPart = isset($base['port']) ? ':' . (int) $base['port'] : '';
    $origin = $scheme . '://' . $base['host'] . $portPart;

    if (str_starts_with($location, '/')) {
        return $origin . $location;
    }

    $basePath = $base['path'] ?? '/';
    $dir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
    return $origin . ($dir !== '' ? $dir : '/') . $location;
}

/**
 * Normalize a raw POST/GET value (expected to be an array of IDs) into a
 * deduped list of positive integer IDs. Rejects non-array input instead of
 * letting array_map('intval', ...) crash on a scalar, and rejects non-scalar
 * elements and non-numeric strings instead of letting intval() silently cast
 * them — e.g. a crafted ids[][]=x would otherwise intval() to 1 and target
 * whatever row has that ID.
 */
function normalizePositiveIntIds(mixed $raw): array {
    if (!is_array($raw)) {
        return [];
    }

    $ids = [];
    foreach ($raw as $value) {
        if (!is_scalar($value) || filter_var($value, FILTER_VALIDATE_INT) === false) {
            continue;
        }
        $id = (int) $value;
        if ($id > 0) {
            $ids[] = $id;
        }
    }

    return array_values(array_unique($ids));
}

/**
 * Keep only elements of a raw POST/GET value that are strings present in
 * $allowlist, deduped. Rejects non-array input and any non-string or
 * unrecognized element instead of letting it reach a SQL bind (a nested
 * array element binds as "Array to string conversion") or get stored as if
 * it were a real, recognized value.
 */
function normalizeAllowedStrings(mixed $raw, array $allowlist): array {
    if (!is_array($raw)) {
        return [];
    }

    $result = [];
    foreach ($raw as $value) {
        if (is_string($value) && in_array($value, $allowlist, true)) {
            $result[] = $value;
        }
    }

    return array_values(array_unique($result));
}
