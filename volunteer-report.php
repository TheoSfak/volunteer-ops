<?php
/**
 * VolunteerOps - Volunteer Activity Report (Printable / Save as PDF)
 */
require_once __DIR__ . '/bootstrap.php';
requireLogin();

$id = (int) get('id');
if (!$id) {
    redirect('dashboard.php');
}

// Access control: volunteers can only see their own report
if (!isAdmin() && !hasRole(ROLE_SHIFT_LEADER) && (int)getCurrentUserId() !== $id) {
    setFlash('error', 'Δεν έχετε πρόσβαση σε αυτή την αναφορά.');
    redirect('dashboard.php');
}

// ── Volunteer info ────────────────────────────────────────────────────────────
$volunteer = dbFetchOne(
    "SELECT u.*, d.name AS department_name
     FROM users u
     LEFT JOIN departments d ON u.department_id = d.id
     WHERE u.id = ?",
    [$id]
);
if (!$volunteer) {
    setFlash('error', 'Ο εθελοντής δεν βρέθηκε.');
    redirect('volunteers.php');
}

$greekMonths = [
    1  => 'Ιανουάριος', 2  => 'Φεβρουάριος', 3  => 'Μάρτιος',
    4  => 'Απρίλιος',   5  => 'Μάιος',        6  => 'Ιούνιος',
    7  => 'Ιούλιος',    8  => 'Αύγουστος',    9  => 'Σεπτέμβριος',
    10 => 'Οκτώβριος',  11 => 'Νοέμβριος',   12 => 'Δεκέμβριος',
];
// Short labels for the monthly chart — mb_substr(…, 0, 3) collides for Ιούνιος/Ιούλιος (both "Ιού").
$greekMonthsShort = [
    1 => 'Ιαν', 2 => 'Φεβ', 3 => 'Μάρ', 4 => 'Απρ', 5 => 'Μάι', 6 => 'Ιούν',
    7 => 'Ιούλ', 8 => 'Αύγ', 9 => 'Σεπ', 10 => 'Οκτ', 11 => 'Νοέ', 12 => 'Δεκ',
];

// ── Report period ─────────────────────────────────────────────────────────────
// Everything below the volunteer's lifetime totals (type breakdown, monthly
// breakdown, shift history, the training record) is scoped to this period.
// Lifetime points/achievements stay as-is — they are not naturally period-
// scoped data (see the stat cards below).
$availableYears = array_map('intval', array_column(dbFetchAll(
    "SELECT DISTINCT YEAR(s.start_time) AS yr
     FROM participation_requests pr
     JOIN shifts s ON pr.shift_id = s.id
     WHERE pr.volunteer_id = ? AND pr.attended = 1 AND pr.is_training = 0
     ORDER BY yr DESC",
    [$id]
), 'yr'));
if (!$availableYears) {
    $availableYears = [(int) date('Y')];
}

$period     = get('period', 'all');
$yearParam  = (int) get('year', date('Y'));
$yearParam  = max(2000, min(((int) date('Y')) + 1, $yearParam));
$monthParam = (int) get('month', date('n'));
if ($monthParam < 1 || $monthParam > 12) {
    $monthParam = (int) date('n');
}
$from = trim((string) get('from', ''));
$to   = trim((string) get('to', ''));

$periodStart = null;
$periodEnd   = null;
$periodLabel = 'Όλο το ιστορικό';

switch ($period) {
    case 'year':
        $periodStart = new DateTime(sprintf('%04d-01-01 00:00:00', $yearParam));
        $periodEnd   = new DateTime(sprintf('%04d-12-31 23:59:59', $yearParam));
        $periodLabel = 'Έτος ' . $yearParam;
        break;
    case 'month':
        $periodStart = new DateTime(sprintf('%04d-%02d-01 00:00:00', $yearParam, $monthParam));
        $periodEnd   = (clone $periodStart)->modify('last day of this month')->setTime(23, 59, 59);
        $periodLabel = $greekMonths[$monthParam] . ' ' . $yearParam;
        break;
    case 'custom':
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            try {
                $s = new DateTime($from . ' 00:00:00');
                $e = new DateTime($to . ' 23:59:59');
                if ($s > $e) { [$s, $e] = [$e, $s]; }
                $periodStart = $s;
                $periodEnd   = $e;
                $periodLabel = formatDate($from) . ' – ' . formatDate($to);
            } catch (Exception $ex) {
                $period = 'all';
            }
        } else {
            $period = 'all';
        }
        break;
    default:
        $period = 'all';
}

$periodSql    = '';
$periodParams = [];
if ($periodStart && $periodEnd) {
    $periodSql    = ' AND s.start_time BETWEEN ? AND ?';
    $periodParams = [$periodStart->format('Y-m-d H:i:s'), $periodEnd->format('Y-m-d H:i:s')];
}

// ── Effective mission type per participation ─────────────────────────────────
// A per-participant override (shift-view.php) lets one volunteer's hours on a
// mission count under a different mission_types row than the mission itself;
// see effectiveMissionTypeSql()'s own doc comment for the School Training
// special case. Same idiom profile.php / volunteer-view.php already use.
$schoolFallbackTypeId = defaultSchoolTrainingMissionTypeId($volunteer);
$effectiveMissionType  = effectiveMissionTypeSql($schoolFallbackTypeId);

$missionTypesById = [];
foreach (dbFetchAll("SELECT id, name, color, icon FROM mission_types ORDER BY sort_order") as $mt) {
    $missionTypesById[(int) $mt['id']] = $mt;
}

// ── Attended shifts (full detail) ────────────────────────────────────────────
$attendedShifts = dbFetchAll(
    "SELECT pr.actual_hours, pr.actual_start_time, pr.actual_end_time,
            s.start_time, s.end_time,
            m.title AS mission_title, m.location,
            $effectiveMissionType AS type_id
     FROM participation_requests pr
     JOIN shifts s ON pr.shift_id = s.id
     JOIN missions m ON s.mission_id = m.id
     WHERE pr.volunteer_id = ?
       AND pr.attended = 1 AND pr.is_training = 0 $periodSql
     ORDER BY s.start_time DESC",
    array_merge([$id], $periodParams)
);

// ── Breakdown by mission type ─────────────────────────────────────────────────
$typeBreakdown = dbFetchAll(
    "SELECT $effectiveMissionType AS type_id,
            COUNT(*) AS shifts_count,
            COALESCE(SUM(pr.actual_hours), 0) AS total_hours
     FROM participation_requests pr
     JOIN shifts s ON pr.shift_id = s.id
     JOIN missions m ON s.mission_id = m.id
     WHERE pr.volunteer_id = ?
       AND pr.attended = 1 AND pr.is_training = 0 $periodSql
     GROUP BY type_id
     ORDER BY total_hours DESC",
    array_merge([$id], $periodParams)
);

// ── Monthly breakdown ─────────────────────────────────────────────────────────
$monthlyBreakdown = dbFetchAll(
    "SELECT YEAR(s.start_time) AS yr, MONTH(s.start_time) AS mo,
            COUNT(*) AS shifts_count,
            COALESCE(SUM(pr.actual_hours), 0) AS total_hours
     FROM participation_requests pr
     JOIN shifts s ON pr.shift_id = s.id
     WHERE pr.volunteer_id = ?
       AND pr.attended = 1 AND pr.is_training = 0 $periodSql
     GROUP BY YEAR(s.start_time), MONTH(s.start_time)
     ORDER BY yr DESC, mo DESC",
    array_merge([$id], $periodParams)
);

// ── Achievements (lifetime — not period-scoped) ──────────────────────────────
$achievements = dbFetchAll(
    "SELECT a.name, a.description, a.icon, a.category, ua.earned_at
     FROM achievements a
     JOIN user_achievements ua ON a.id = ua.achievement_id
     WHERE ua.user_id = ?
     ORDER BY ua.earned_at ASC",
    [$id]
);

// ── Totals (period-scoped, except points/achievements — see stat cards) ─────
$totalHours  = array_sum(array_column($attendedShifts, 'actual_hours'));
$totalShifts = count($attendedShifts);
$totalPoints = (int) $volunteer['total_points'];
$totalAchievements = count($achievements);

// ── Training record (drills), filtered to the same period ───────────────────
$trainingRecord = getVolunteerTrainingRecord((int) $id);
if ($periodStart && $periodEnd) {
    $rangeStart = $periodStart->getTimestamp();
    $rangeEnd   = $periodEnd->getTimestamp();
    $filteredRows = array_values(array_filter($trainingRecord['rows'], function ($r) use ($rangeStart, $rangeEnd) {
        $t = strtotime((string) $r['first_start']);
        return $t !== false && $t >= $rangeStart && $t <= $rangeEnd;
    }));
    $trainingRecord = [
        'drills' => count($filteredRows),
        'hours'  => array_sum(array_column($filteredRows, 'hours')),
        'rows'   => $filteredRows,
    ];
}

// ── Organization logo ─────────────────────────────────────────────────────────
$logoFile = getSetting('app_logo', '');
$logoUrl  = '';
if (!empty($logoFile)) {
    $logoUrl = rtrim(BASE_URL, '/') . '/uploads/logos/' . $logoFile;
}

$appName   = getSetting('app_name', APP_NAME);
$printDate = date('d/m/Y H:i');
?>
<!DOCTYPE html>
<html lang="el">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Αναφορά Εθελοντή — <?= h($volunteer['name']) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet" integrity="sha384-XGjxtQfXaH2tnPFa9x+ruJTuLE3Aa6LhHSWRr1XeTyhezb4abCG4ccI5AkVDxqC+" crossorigin="anonymous">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        :root {
            --vops-accent: #4F46E5;
            --vops-accent-dark: #3730A3;
            --vops-ink: #0F172A;
            --vops-muted: #64748B;
            --vops-border: #E2E8F0;
            --vops-bg: #F8FAFC;
        }
        body {
            font-family: 'Inter', 'Helvetica Neue', Arial, sans-serif;
            background: var(--vops-bg);
            color: var(--vops-ink);
        }
        .report-wrapper {
            max-width: 1040px;
            margin: 32px auto;
            background: #fff;
            border-radius: 20px;
            box-shadow: 0 10px 40px rgba(15,23,42,0.08);
            overflow: hidden;
            border: 1px solid var(--vops-border);
        }
        /* ── Header ── */
        .report-header {
            background: var(--vops-accent);
            color: #fff;
            padding: 32px 48px;
        }
        .report-header h1 { font-size: 26px; font-weight: 800; margin: 0 0 4px; letter-spacing: -.02em; color: #fff; }
        .report-header .subtitle { color: #C7D2FE; font-size: 13px; }
        .report-logo-badge {
            width: 58px; height: 58px; border-radius: 14px; flex: none;
            background: #fff; display: flex; align-items: center; justify-content: center;
            padding: 6px; overflow: hidden;
        }
        .report-logo { max-height: 100%; max-width: 100%; object-fit: contain; }
        .org-name { font-size: 11px; letter-spacing: 2px; text-transform: uppercase; color: #C7D2FE; font-weight: 700; margin-bottom: 6px; }
        .period-chip {
            display: inline-flex; align-items: center; gap: 6px;
            background: rgba(255,255,255,.16); border: 1px solid rgba(255,255,255,.3); color: #fff;
            border-radius: 20px; padding: 5px 14px; font-size: 12px; font-weight: 700;
        }
        .report-header-meta { text-align: right; font-size: 11px; color: #C7D2FE; flex: none; }
        .report-header-meta strong { color: #fff; font-size: 12px; display: block; margin-bottom: 2px; }

        /* ── Stat cards ── */
        .stat-cards-row { margin-top: -28px; position: relative; z-index: 1; }
        .stat-card {
            border-radius: 16px;
            padding: 18px 20px;
            background: #fff;
            border: 1px solid var(--vops-border);
            box-shadow: 0 10px 24px -10px rgba(15,23,42,.18);
            transition: box-shadow .15s ease;
        }
        .stat-card:hover { box-shadow: 0 14px 28px -10px rgba(15,23,42,.22); }
        .stat-card .stat-icon {
            width: 36px; height: 36px; border-radius: 10px;
            display: flex; align-items: center; justify-content: center;
            font-size: 16px; margin-bottom: 12px;
        }
        .stat-card .num { font-size: 28px; font-weight: 800; line-height: 1; color: var(--vops-ink); }
        .stat-card .lbl { font-size: 12.5px; color: var(--vops-muted); margin-top: 5px; font-weight: 600; }
        .stat-card .lifetime-note { font-size: 10px; color: #94a3b8; margin-top: 2px; }

        /* ── Section titles ── */
        .section-title {
            font-size: 15px;
            font-weight: 700;
            color: var(--vops-ink);
            padding-bottom: 8px;
            margin: 36px 0 16px;
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            justify-content: space-between;
            gap: 4px 12px;
        }
        .section-title .hint { font-size: 11.5px; font-weight: 400; color: #94a3b8; white-space: normal; }

        /* ── Mission-type breakdown cards ── */
        .type-card {
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 2px;
            background: #fff;
            border: 1.5px solid var(--vops-border);
            border-radius: 16px;
            padding: 16px;
            width: 100%;
            cursor: pointer;
            transition: transform .15s ease, box-shadow .15s ease, border-color .15s ease;
        }
        .type-card:hover { transform: translateY(-3px); box-shadow: 0 12px 24px -8px rgba(15,23,42,.14); }
        .type-card.active { border-color: var(--type-color); box-shadow: 0 0 0 2px var(--type-color) inset; }
        .type-card-icon {
            width: 34px; height: 34px; border-radius: 9px;
            background: var(--type-color); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-size: 15px; margin-bottom: 8px;
        }
        .type-card-name { font-size: 12.5px; font-weight: 700; color: #374151; line-height: 1.25; min-height: 2.2em; }
        .type-card-hours { font-size: 21px; font-weight: 800; color: var(--vops-ink); margin-top: 2px; }
        .type-card-hours .unit { font-size: 11px; font-weight: 600; color: #94a3b8; margin-left: 3px; }
        .type-card-meta { font-size: 11px; color: #94a3b8; }
        .type-card-bar { width: 100%; height: 6px; border-radius: 3px; background: #F1F5F9; margin-top: 10px; overflow: hidden; }
        .type-card-bar span { display: block; height: 100%; background: var(--type-color); border-radius: 3px; }
        .type-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; margin-right: 6px; vertical-align: middle; flex: 0 0 auto; }

        /* ── Monthly chart ── */
        .month-chart {
            background: #fff; border: 1px solid var(--vops-border); border-radius: 16px;
            padding: 22px 18px 10px; margin-bottom: 18px;
        }
        .month-chart-bars { display: flex; align-items: flex-end; gap: 8px; height: 120px; }
        .month-chart-col { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; height: 100%; gap: 6px; min-width: 0; }
        .month-chart-val { font-size: 10.5px; color: #94a3b8; white-space: nowrap; }
        .month-chart-bar { width: 100%; border-radius: 5px 5px 0 0; background: #C7D2FE; transition: opacity .15s; min-height: 3px; }
        .month-chart-bar.is-peak { background: var(--vops-accent); }
        .month-chart-bar:hover { opacity: .8; }
        .month-chart-labels { display: flex; gap: 8px; margin-top: 8px; }
        .month-chart-labels span { flex: 1; text-align: center; font-size: 10.5px; color: var(--vops-muted); min-width: 0; }

        /* ── Period filter ── */
        .period-form { flex-wrap: wrap; }
        .period-form .form-select, .period-form .form-control { font-size: 12.5px; }

        /* ── Table ── */
        .report-table { border-collapse: separate; border-spacing: 0; }
        .report-table th { background: var(--vops-bg); font-size: 12px; font-weight: 700; color: var(--vops-muted); text-transform: uppercase; letter-spacing: .04em; border-bottom: 1px solid var(--vops-border); }
        .report-table td { font-size: 13px; vertical-align: middle; border-bottom: 1px solid #F1F5F9; }

        /* ── Achievement badge ── */
        .ach-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: #fff;
            border: 1px solid var(--vops-border);
            border-radius: 16px;
            padding: 8px 14px;
            font-size: 13px;
            margin: 4px;
            transition: box-shadow .15s;
        }
        .ach-badge:hover { box-shadow: 0 8px 16px -6px rgba(15,23,42,.16); }
        .ach-badge .icon {
            font-size: 15px; width: 28px; height: 28px; border-radius: 999px;
            background: #FFFBEB; color: #D97706;
            display: inline-flex; align-items: center; justify-content: center;
        }

        /* ── Buttons / accent ── */
        .btn-primary { background: var(--vops-accent); border-color: var(--vops-accent); }
        .btn-primary:hover, .btn-primary:focus { background: var(--vops-accent-dark); border-color: var(--vops-accent-dark); }
        .period-chip i, a { color: inherit; }
        a.btn-outline-secondary { color: var(--vops-muted); border-color: var(--vops-border); }

        /* ── Toolbar ── */
        .toolbar {
            background: #fff;
            border-bottom: 1px solid var(--vops-border);
            padding: 12px 48px;
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        @media (max-width: 767.98px) {
            .toolbar { padding: 12px; flex-wrap: wrap; }
            .toolbar .btn { white-space: normal; }
            .toolbar .text-muted { width: 100%; margin-left: 0 !important; }
            .period-form { width: 100%; }
            .report-wrapper { margin: 0; border-radius: 0; box-shadow: none; }
            .report-header { padding: 24px 18px; }
            .report-header > .d-flex { flex-direction: column; gap: 1rem; }
            .report-header-meta { text-align: left !important; }
            .stat-cards-row { margin-top: 12px; }
            .report-table thead { display: none; }
            .report-table, .report-table tbody, .report-table tr, .report-table td { display: block; width: 100%; }
            .report-table tr { margin-bottom: .75rem; padding: .35rem .7rem; border: 1px solid #e5e7eb; border-radius: .65rem; background: #fff; }
            .report-table td { display: flex; justify-content: space-between; gap: 1rem; padding: .4rem 0; border: 0; border-bottom: 1px solid #e5e7eb; text-align: right !important; white-space: normal !important; overflow-wrap: anywhere; }
            .report-table td:last-child { border: 0; }
            .report-table td::before { flex: 0 0 38%; color: #6b7280; font-weight: 600; text-align: left; }
            .monthly-report-table td:nth-child(1)::before { content: "Μήνας"; }
            .monthly-report-table td:nth-child(2)::before { content: "Βάρδιες"; }
            .monthly-report-table td:nth-child(3)::before { content: "Ώρες"; }
            .shift-report-table td:nth-child(1)::before { content: "Αποστολή"; }
            .shift-report-table td:nth-child(2)::before { content: "Ημερομηνία"; }
            .shift-report-table td:nth-child(3)::before { content: "Ώρες βάρδιας"; }
            .shift-report-table td:nth-child(4)::before { content: "Πραγμ. ώρες"; }
            .shift-report-table td:nth-child(5)::before { content: "Τοποθεσία"; }
            .report-table tfoot { display: none; }
            .month-chart-bars { height: 90px; }
        }

        /* ── Print styles ── */
        @media print {
            body { background: #fff; }
            .toolbar, .no-print { display: none !important; }
            .report-wrapper {
                max-width: 100%;
                margin: 0;
                box-shadow: none;
                border-radius: 0;
            }
            .report-header { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .stat-card     { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .type-card     { -webkit-print-color-adjust: exact; print-color-adjust: exact; break-inside: avoid; cursor: default; }
            .type-card:hover { transform: none; box-shadow: none; }
            .month-chart   { -webkit-print-color-adjust: exact; print-color-adjust: exact; break-inside: avoid; }
            .page-break    { page-break-before: always; }
            a { text-decoration: none !important; color: inherit !important; }
        }
    </style>
</head>
<body>

<!-- Print toolbar (hidden on print) -->
<div class="toolbar no-print">
    <button class="btn btn-primary btn-sm" onclick="window.print()">
        <i class="bi bi-printer me-1"></i>Εκτύπωση / Αποθήκευση ως PDF
    </button>
    <?php if (isAdmin() || hasRole(ROLE_SHIFT_LEADER)): ?>
        <a href="volunteer-view.php?id=<?= $id ?>" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Πίσω στο Προφίλ
        </a>
    <?php else: ?>
        <a href="my-participations.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Πίσω
        </a>
    <?php endif; ?>

    <form method="get" class="period-form d-flex align-items-center gap-2 ms-2" id="periodForm">
        <input type="hidden" name="id" value="<?= $id ?>">
        <label class="small text-muted mb-0 fw-semibold"><i class="bi bi-calendar-range me-1"></i>Περίοδος:</label>
        <select name="period" id="periodSelect" class="form-select form-select-sm w-auto" onchange="vopsPeriodChange(this.value)">
            <option value="all" <?= $period === 'all' ? 'selected' : '' ?>>Όλο το ιστορικό</option>
            <option value="year" <?= $period === 'year' ? 'selected' : '' ?>>Συγκεκριμένο έτος</option>
            <option value="month" <?= $period === 'month' ? 'selected' : '' ?>>Συγκεκριμένος μήνας</option>
            <option value="custom" <?= $period === 'custom' ? 'selected' : '' ?>>Προσαρμοσμένο διάστημα</option>
        </select>
        <span id="yearPicker" class="d-flex align-items-center gap-1" style="<?= ($period === 'year' || $period === 'month') ? '' : 'display:none;' ?>">
            <select name="year" class="form-select form-select-sm w-auto">
                <?php foreach ($availableYears as $y): ?>
                <option value="<?= $y ?>" <?= $yearParam === (int) $y ? 'selected' : '' ?>><?= $y ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span id="monthPicker" class="d-flex align-items-center gap-1" style="<?= $period === 'month' ? '' : 'display:none;' ?>">
            <select name="month" class="form-select form-select-sm w-auto">
                <?php foreach ($greekMonths as $mNum => $mName): ?>
                <option value="<?= $mNum ?>" <?= $monthParam === $mNum ? 'selected' : '' ?>><?= h($mName) ?></option>
                <?php endforeach; ?>
            </select>
        </span>
        <span id="customPicker" class="d-flex align-items-center gap-1" style="<?= $period === 'custom' ? '' : 'display:none;' ?>">
            <input type="date" name="from" class="form-control form-control-sm" value="<?= h($from) ?>" style="width:142px;">
            <span class="text-muted small">έως</span>
            <input type="date" name="to" class="form-control form-control-sm" value="<?= h($to) ?>" style="width:142px;">
        </span>
        <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Εφαρμογή</button>
        <?php if ($period !== 'all'): ?>
        <a href="volunteer-report.php?id=<?= $id ?>" class="btn btn-sm btn-outline-secondary" title="Καθαρισμός φίλτρου"><i class="bi bi-x-lg"></i></a>
        <?php endif; ?>
    </form>

    <span class="text-muted small ms-2">
        <i class="bi bi-info-circle me-1"></i>
        Στο παράθυρο εκτύπωσης επιλέξτε «Αποθήκευση ως PDF» για να αποθηκεύσετε.
    </span>
</div>

<div class="report-wrapper">

    <!-- ── Header ── -->
    <div class="report-header">
        <div class="d-flex justify-content-between align-items-start">
            <div class="d-flex align-items-center gap-3">
                <?php if ($logoUrl): ?>
                    <div class="report-logo-badge">
                        <img src="<?= h($logoUrl) ?>" alt="<?= h($appName) ?>" class="report-logo">
                    </div>
                <?php endif; ?>
                <div>
                    <div class="org-name"><?= h($appName) ?></div>
                    <h1><?= h($volunteer['name']) ?></h1>
                    <div class="subtitle">
                        <?php if ($volunteer['department_name']): ?>
                            <i class="bi bi-building me-1"></i><?= h($volunteer['department_name']) ?> &nbsp;&bull;&nbsp;
                        <?php endif; ?>
                        <i class="bi bi-envelope me-1"></i><?= h($volunteer['email']) ?>
                        <?php if ($volunteer['phone']): ?>
                            &nbsp;&bull;&nbsp;<i class="bi bi-telephone me-1"></i><?php if ($volunteer['phone']): ?><a href="tel:<?= h($volunteer['phone']) ?>"><?= h($volunteer['phone']) ?></a><?php else: ?>-<?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="d-flex flex-column align-items-end gap-2">
                <div class="period-chip"><i class="bi bi-calendar-range"></i><?= h($periodLabel) ?></div>
                <div class="report-header-meta">
                    <strong>Αναφορά Δραστηριότητας</strong>
                    <div>Εκτυπώθηκε: <?= $printDate ?></div>
                </div>
            </div>
        </div>
    </div>

    <div class="px-4 px-md-5 pb-5">

        <!-- ── Summary stats ── -->
        <div class="row g-3 stat-cards-row">
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#EEF2FF; color:#4F46E5;"><i class="bi bi-calendar-check"></i></div>
                    <div class="num"><?= $totalShifts ?></div>
                    <div class="lbl">Βάρδιες</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#ECFDF5; color:#059669;"><i class="bi bi-clock-history"></i></div>
                    <div class="num"><?= number_format($totalHours, 1) ?></div>
                    <div class="lbl">Ώρες Προσφοράς</div>
                </div>
            </div>
            <?php if (getSetting('points_enabled', '1') === '1'): ?>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#FFFBEB; color:#D97706;"><i class="bi bi-star-fill"></i></div>
                    <div class="num"><?= number_format($totalPoints) ?></div>
                    <div class="lbl">Πόντοι</div>
                    <?php if ($period !== 'all'): ?><div class="lifetime-note">(συνολικά, όλων των περιόδων)</div><?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
            <div class="col-6 col-md-3">
                <div class="stat-card">
                    <div class="stat-icon" style="background:#FDF2F8; color:#DB2777;"><i class="bi bi-trophy-fill"></i></div>
                    <div class="num"><?= $totalAchievements ?></div>
                    <div class="lbl">Επιτεύγματα</div>
                    <?php if ($period !== 'all'): ?><div class="lifetime-note">(συνολικά, όλων των περιόδων)</div><?php endif; ?>
                </div>
            </div>
        </div>

        <?php if (!empty($typeBreakdown)): ?>
        <!-- ── Breakdown by mission type ── -->
        <div class="section-title">
            <span><i class="bi bi-diagram-3 me-1"></i>Ανάλυση ανά Τύπο Αποστολής</span>
            <span class="hint no-print">πατήστε για φιλτράρισμα του ιστορικού</span>
        </div>
        <div class="row g-3">
            <?php foreach ($typeBreakdown as $tb):
                $typeId = (int) $tb['type_id'];
                $mt     = $missionTypesById[$typeId] ?? ['name' => 'Άλλο', 'color' => 'secondary', 'icon' => 'bi-question-circle'];
                $hex    = MISSION_TYPE_COLOR_HEX[$mt['color']] ?? '#6c757d';
                $pct    = $totalHours > 0 ? round(((float) $tb['total_hours'] / $totalHours) * 100) : 0;
            ?>
            <div class="col-6 col-md-4 col-lg-3">
                <button type="button" class="type-card" data-type-id="<?= $typeId ?>" style="--type-color: <?= h($hex) ?>;">
                    <div class="type-card-icon"><i class="bi <?= h($mt['icon']) ?>"></i></div>
                    <div class="type-card-name"><?= h($mt['name']) ?></div>
                    <div class="type-card-hours"><?= number_format((float) $tb['total_hours'], 1) ?><span class="unit">ώρες</span></div>
                    <div class="type-card-meta"><?= (int) $tb['shifts_count'] ?> βάρδιες &middot; <?= $pct ?>%</div>
                    <div class="type-card-bar"><span style="width:<?= $pct ?>%"></span></div>
                </button>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($monthlyBreakdown)):
            $chartMonths     = array_reverse($monthlyBreakdown);
            $maxMonthlyHours = max(array_column($chartMonths, 'total_hours')) ?: 1;
        ?>
        <!-- ── Monthly breakdown ── -->
        <div class="section-title"><i class="bi bi-bar-chart me-1"></i>Ανάλυση ανά Μήνα</div>
        <div class="month-chart">
            <div class="month-chart-bars">
                <?php foreach ($chartMonths as $cm):
                    $barPct = round(((float) $cm['total_hours'] / $maxMonthlyHours) * 100);
                    $isPeak = (float) $cm['total_hours'] === (float) $maxMonthlyHours;
                ?>
                <div class="month-chart-col" title="<?= h(($greekMonths[(int)$cm['mo']] ?? '') . ' ' . $cm['yr']) ?>: <?= number_format($cm['total_hours'], 1) ?> ώρες">
                    <span class="month-chart-val"><?= number_format($cm['total_hours'], 0) ?></span>
                    <div class="month-chart-bar<?= $isPeak ? ' is-peak' : '' ?>" style="height:<?= max($barPct, 3) ?>%"></div>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="month-chart-labels">
                <?php foreach ($chartMonths as $cm): ?>
                <span><?= h($greekMonthsShort[(int)$cm['mo']] ?? '') ?></span>
                <?php endforeach; ?>
            </div>
        </div>
        <table class="table table-sm table-hover report-table monthly-report-table table-mobile-opt-out">
            <thead>
                <tr>
                    <th>Μήνας</th>
                    <th class="text-center">Βάρδιες</th>
                    <th class="text-center">Ώρες</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($monthlyBreakdown as $row): ?>
                <tr>
                    <td><?= h($greekMonths[(int)$row['mo']] ?? $row['mo']) ?> <?= $row['yr'] ?></td>
                    <td class="text-center"><?= $row['shifts_count'] ?></td>
                    <td class="text-center"><?= number_format($row['total_hours'], 1) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
            <tfoot>
                <tr class="fw-bold">
                    <td>Σύνολο</td>
                    <td class="text-center"><?= $totalShifts ?></td>
                    <td class="text-center"><?= number_format($totalHours, 1) ?></td>
                </tr>
            </tfoot>
        </table>
        <?php endif; ?>

        <?php if (!empty($attendedShifts)): ?>
        <!-- ── Detailed shift history ── -->
        <div class="section-title page-break"><i class="bi bi-list-check me-1"></i>Αναλυτικό Ιστορικό Βαρδιών</div>
        <table class="table table-sm table-hover report-table shift-report-table table-mobile-opt-out" id="shiftHistoryTable">
            <thead>
                <tr>
                    <th>Αποστολή</th>
                    <th>Ημερομηνία</th>
                    <th>Ώρες Βάρδιας</th>
                    <th class="text-center">Πραγμ. Ώρες</th>
                    <th>Τοποθεσία</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($attendedShifts as $s):
                    $rowTypeId = (int) $s['type_id'];
                    $rowMt     = $missionTypesById[$rowTypeId] ?? null;
                    $rowHex    = $rowMt ? (MISSION_TYPE_COLOR_HEX[$rowMt['color']] ?? '#6c757d') : '#6c757d';
                ?>
                <tr data-type-id="<?= $rowTypeId ?>">
                    <td>
                        <?php if ($rowMt): ?><span class="type-dot" style="background:<?= h($rowHex) ?>;" title="<?= h($rowMt['name']) ?>"></span><?php endif; ?>
                        <strong><?= h($s['mission_title']) ?></strong>
                    </td>
                    <td><?= formatDate($s['start_time']) ?></td>
                    <td style="white-space:nowrap;">
                        <?= date('H:i', strtotime($s['start_time'])) ?>
                        &ndash;
                        <?= date('H:i', strtotime($s['end_time'])) ?>
                    </td>
                    <td class="text-center">
                        <?php if ($s['actual_hours']): ?>
                            <strong><?= number_format((float)$s['actual_hours'], 1) ?>h</strong>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-muted" style="font-size:12px;"><?= h($s['location'] ?: '—') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php else: ?>
        <div class="text-muted text-center py-4">
            <i class="bi bi-inbox fs-3 d-block mb-2"></i>
            <?= $period !== 'all' ? 'Δεν υπάρχουν καταγεγραμμένες παρουσίες για αυτή την περίοδο.' : 'Δεν υπάρχουν καταγεγραμμένες παρουσίες ακόμα.' ?>
        </div>
        <?php endif; ?>

        <?php if (!empty($trainingRecord['rows'])): ?>
        <div class="section-title"><i class="bi bi-mortarboard me-1"></i>Εκπαιδευτικές Ασκήσεις</div>
        <p class="small text-muted mb-2">Δεν περιλαμβάνονται στις ώρες εθελοντισμού παραπάνω.
            Σύνολο: <?= (int) $trainingRecord['drills'] ?> ασκήσεις, <?= number_format($trainingRecord['hours'], 1) ?> ώρες.</p>
        <table class="table table-sm">
            <?php foreach ($trainingRecord['rows'] as $row): ?>
                <tr>
                    <td><?= formatDate($row['first_start']) ?></td>
                    <td><?= h($row['title']) ?></td>
                    <td class="text-end"><?= number_format($row['hours'], 1) ?>h</td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php endif; ?>

        <?php if (!empty($achievements)): ?>
        <!-- ── Achievements ── -->
        <div class="section-title"><i class="bi bi-trophy me-1"></i>Επιτεύγματα</div>
        <div class="mb-3">
            <?php foreach ($achievements as $a): ?>
                <span class="ach-badge" title="<?= h($a['description']) ?> — <?= formatDate($a['earned_at']) ?>">
                    <span class="icon"><?= h($a['icon']) ?></span>
                    <span><?= h($a['name']) ?></span>
                    <span class="text-muted" style="font-size:11px;"><?= formatDate($a['earned_at']) ?></span>
                </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- ── Footer ── -->
        <div class="mt-5 pt-3 border-top text-muted" style="font-size:11px;">
            <div class="d-flex justify-content-between">
                <span><?= h($appName) ?> &bull; Σύστημα Διαχείρισης Εθελοντών</span>
                <span>Αυτόματη αναφορά &bull; <?= $printDate ?></span>
            </div>
        </div>

    </div><!-- /px-4 -->
</div><!-- /report-wrapper -->

<script>
function vopsPeriodChange(val) {
    document.getElementById('yearPicker').style.display = (val === 'year' || val === 'month') ? '' : 'none';
    document.getElementById('monthPicker').style.display = (val === 'month') ? '' : 'none';
    document.getElementById('customPicker').style.display = (val === 'custom') ? '' : 'none';
}
(function () {
    var cards = document.querySelectorAll('.type-card');
    var table = document.getElementById('shiftHistoryTable');
    if (!cards.length || !table) return;
    var rows = table.querySelectorAll('tbody tr');
    var active = null;
    cards.forEach(function (card) {
        card.addEventListener('click', function () {
            var typeId = card.getAttribute('data-type-id');
            active = (active === typeId) ? null : typeId;
            cards.forEach(function (c) { c.classList.toggle('active', active !== null && c.getAttribute('data-type-id') === active); });
            rows.forEach(function (r) { r.style.display = (active === null || r.getAttribute('data-type-id') === active) ? '' : 'none'; });
        });
    });
})();
</script>

<?php require __DIR__ . '/includes/inactivity-timeout.php'; ?>
</body>
</html>
