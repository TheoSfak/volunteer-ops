<?php
/**
 * VolunteerOps - Header Template
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

require_once __DIR__ . '/sidebar-theme.php';
require_once __DIR__ . '/clock-place.php';
require_once __DIR__ . '/festive.php';

$currentUser = getCurrentUser();
$currentPage = basename($_SERVER['PHP_SELF'], '.php');
$clockLang = ($currentUser['language'] ?? DEFAULT_LANGUAGE) === 'en' ? 'en' : 'el';
// A page about one mission sets $clockMission (its row, with latitude and
// longitude) before including this file, and the clock names the
// prefecture that mission is in; every other page names the default.
$clockPlace = clockPlaceLabel(isset($clockMission) && is_array($clockMission) ? $clockMission : null, $clockLang);
// Holiday decorations: null outside the season, when an admin switched them
// off, and on the pages that always stay plain. footer.php reads it too.
$festiveTheme = festiveThemeFor($currentPage, festiveModeSetting(), festiveThemeSetting(), new DateTimeImmutable());

// Get app settings for header
$appName = getSetting('app_name', 'VolunteerOps');
$appLogo = getSetting('app_logo', '');
$appDescription = getSetting('app_description', '');

// Unread notifications count + latest 5 for bell dropdown
$unreadNotifCount = 0;
$latestNotifications = [];
if (isLoggedIn()) {
    $uid = getCurrentUserId();
    $unreadNotifCount = (int) dbFetchValue(
        "SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL", [$uid]
    );
    $latestNotifications = dbFetchAll(
        "SELECT id, type, title, message, data, created_at, read_at
         FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 5", [$uid]
    );
}

// Pending candidate applications count — sidebar badge on "Υποψήφιοι Εθελοντές"
$pendingApplicationsCount = 0;
if (isLoggedIn() && (isSystemAdmin() || hasPagePermission('volunteers_manage') || hasPagePermission('volunteers_view'))) {
    $pendingApplicationsCount = (int) dbFetchValue(
        "SELECT COUNT(*) FROM volunteer_applications WHERE status = 'NEW'"
    );
}

// "What's new" announcements — a popup shown ONCE per user (see announcements.php).
// Capped digest of the latest 3, none at all for partner guests and mission visitors,
// and footer.php records them as dealt with the moment it writes the popup out.
// All of that lives in loadPendingAnnouncementsForUser().
$pendingAnnouncements = [];
$earlierAnnouncementCount = 0;
if (isLoggedIn()) {
    $announcementDigest = loadPendingAnnouncementsForUser((int) $uid, isExternalGuest());
    $pendingAnnouncements = $announcementDigest['pending'];
    $earlierAnnouncementCount = $announcementDigest['earlier'];
}
?>
<!DOCTYPE html>
<html lang="<?= ($currentUser['language'] ?? DEFAULT_LANGUAGE) === 'en' ? 'en' : 'el' ?>"<?= $festiveTheme ? ' class="fx fx-theme-' . h($festiveTheme) . '"' : '' ?>>
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php if (isLoggedIn()): ?>
    <meta name="csrf-token" content="<?= h(csrfToken()) ?>">
    <?php endif; ?>
    <title><?= h($pageTitle ?? $appName) ?> - <?= h($appName) ?></title>
    
    <!-- PWA -->
    <link rel="manifest" href="<?= rtrim(BASE_URL, '/') ?>/manifest.json">
    <meta name="theme-color" content="#1e3c72">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="<?= h($appName) ?>">
    <link rel="apple-touch-icon" href="<?= rtrim(BASE_URL, '/') ?>/assets/icons/icon-192.png">
    <link rel="icon" type="image/png" href="<?= rtrim(BASE_URL, '/') ?>/assets/favicon.png">

    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-T3c6CoIi6uLrA9TneNEoa7RxnatzjcDSCmG1MXxSR1GAsXEV/Dwwykc2MPK8M2HN" crossorigin="anonymous">
    <!-- Bootstrap Icons -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet" integrity="sha384-4LISF5TTJX/fLmGSxO53rV4miRxdg84mZsxmO8Rx5jGtp/LbrixFETvWa5a6sESd" crossorigin="anonymous">
    <!-- Flatpickr for date/time pickers (version pinned so the SRI hash below stays valid — the
         old unversioned URL floated to whatever jsdelivr resolved "latest" to at request time) -->
    <link href="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.css" rel="stylesheet" integrity="sha384-RkASv+6KfBMW9eknReJIJ6b3UnjKOKC5bOUaNgIY778NFbQ8MtWq9Lr/khUgqtTt" crossorigin="anonymous">
    <!-- Google Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <!-- Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" integrity="sha384-9nhczxUqK87bcKHh20fSQcTGD4qq5GhayNYSYWqwBkINBhOfQLg/P5HG5lF1urn4" crossorigin="anonymous"></script>
    <!-- Sortable.js for drag and drop -->
    <script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.1/Sortable.min.js" integrity="sha384-qtc/K/67UaErkw0RSqYJTesfov/6RB6jr33tjDquXkK4SxbZO/ep3+NVgZzhf4Wz" crossorigin="anonymous"></script>
    
    <style>
        :root {
            --sidebar-width: 260px;
            /* Height of the clock strip pinned to the top of every
               page (#appClock below). Everything else that is fixed or sticky
               to the top of the viewport starts this far down instead of at 0,
               so the clock never covers anything and nothing covers it. */
            --app-clock-h: 22px;
            --primary-gradient: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            --sidebar-gradient: linear-gradient(180deg, #1e3c72 0%, #2a5298 50%, #1e3c72 100%);
            --accent-color: #667eea;
            --accent-hover: #5a6fd6;
            --success-color: #10b981;
            --warning-color: #f59e0b;
            --danger-color: #ef4444;
            --card-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1), 0 2px 4px -1px rgba(0, 0, 0, 0.06);
            --card-shadow-hover: 0 20px 25px -5px rgba(0, 0, 0, 0.1), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }
        
        * {
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
        }
        
        body {
            min-height: 100vh;
            background: linear-gradient(135deg, #f5f7fa 0%, #e4e8ec 100%);
        }
        
        /* Animated Gradient Sidebar */
        .sidebar {
            position: fixed;
            top: var(--app-clock-h);
            left: 0;
            width: var(--sidebar-width);
            height: calc(100vh - var(--app-clock-h));
            background: var(--sidebar-gradient);
            padding-top: 0;
            z-index: 1000;
            overflow-y: auto;
            box-shadow: 4px 0 15px rgba(0, 0, 0, 0.15);
        }
        
        .sidebar::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            bottom: 0;
            background: url("data:image/svg+xml,%3Csvg width='60' height='60' viewBox='0 0 60 60' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' fill-rule='evenodd'%3E%3Cg fill='%23ffffff' fill-opacity='0.03'%3E%3Ccircle cx='30' cy='30' r='2'/%3E%3C/g%3E%3C/g%3E%3C/svg%3E");
            pointer-events: none;
        }
        
        .sidebar .nav-link {
            color: rgba(255,255,255,0.85);
            padding: 0.85rem 1.5rem;
            border-radius: 0;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            font-weight: 500;
            font-size: 0.9rem;
            position: relative;
            overflow: hidden;
        }
        
        .sidebar .nav-link::before {
            content: '';
            position: absolute;
            left: 0;
            top: 0;
            height: 100%;
            width: 0;
            background: linear-gradient(90deg, rgba(255,255,255,0.15) 0%, transparent 100%);
            transition: width 0.3s ease;
        }
        
        .sidebar .nav-link:hover {
            color: #fff;
            background: rgba(255,255,255,0.1);
            transform: translateX(5px);
        }
        
        .sidebar .nav-link:hover::before {
            width: 100%;
        }
        
        .sidebar .nav-link.active {
            color: #fff;
            background: linear-gradient(90deg, rgba(255,255,255,0.2) 0%, rgba(255,255,255,0.05) 100%);
            border-left: 4px solid #fbbf24;
            box-shadow: inset 0 0 20px rgba(255,255,255,0.1);
        }
        
        .sidebar .nav-link i {
            width: 28px;
            margin-right: 0.75rem;
            font-size: 1.1rem;
        }
        
        .sidebar-brand {
            color: #fff;
            font-size: 1.4rem;
            font-weight: 700;
            padding: 1.5rem;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 0.75rem;
            background: rgba(0,0,0,0.2);
            margin-bottom: 0.5rem;
            letter-spacing: -0.5px;
        }
        
        .sidebar-brand:hover {
            color: #fff;
            background: rgba(0,0,0,0.25);
        }
        
        .sidebar-section {
            color: rgba(255,255,255,0.5);
            font-size: 0.7rem;
            text-transform: uppercase;
            padding: 1.25rem 1.5rem 0.5rem;
            letter-spacing: 1.5px;
            font-weight: 600;
        }
        
        /* --- Colour-coded, collapsible sidebar sections -------------------
           The menu markup below stays flat (one <ul>, heading <div>s between
           the <li>s) and the inline script after </nav> regroups it into one
           .sidebar-sec block per section. If that script never runs the menu
           just stays flat, which is why .sidebar-section above still styles a
           bare heading. Colours live here, keyed on data-sec, so the PHP only
           carries a section's name and not its palette. */
        .sidebar-sec {
            /* Two tones per section. --sc is the saturated hue the admin picked
               and only ever fills (every use of it is an rgba tint); --sl is
               derived from it by sidebarReadableTone() and is what gets READ
               against the navy - the edge, the heading, the icons. Nobody
               picks --sl by hand: the saturated end of most hues measures
               around 2,3:1 here, under the 4,5:1 a 0.7rem heading needs, so
               the helper lightens each colour just far enough to clear it and
               no further, which keeps the hue recognisable. The values below
               are only the fallback for a menu rendered before settings load. */
            --sc: 148,163,184;
            --sl: 203,213,225;
            list-style: none;
            margin: 0.4rem 0.5rem;
            background: rgba(var(--sc), 0.13);
            border-left: 3px solid rgb(var(--sl));
            border-radius: 0 10px 10px 0;
            overflow: hidden;
        }
<?php foreach (sidebarResolvedPalette() as $secKey => $secTones): ?>
        .sidebar-sec[data-sec="<?= h($secKey) ?>"] { --sc: <?= $secTones['fill'] ?>; --sl: <?= $secTones['read'] ?>; }
<?php endforeach; ?>
        .sidebar-sec--plain { background: rgba(255,255,255,0.07); }

        .sidebar-sec-h {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            width: 100%;
            padding: 0.6rem 0.9rem;
            border: 0;
            /* The tint plus a touch of black. Darkening the strip buys back
               enough contrast for the heading to keep a recognisable amount of
               its own hue; without it, clearing 4.5:1 washes every colour out
               to near-white and the sections stop being told apart by colour
               at all - which is the whole point of them having one. The 0.18
               here is one of the three layers sidebarHeadingBand() models. */
            background: linear-gradient(rgba(0,0,0,0.18), rgba(0,0,0,0.18)), rgba(var(--sc), 0.16);
            color: rgb(var(--sl));
            font-family: inherit;
            font-size: 0.7rem;
            font-weight: 600;
            letter-spacing: 1.2px;
            text-transform: uppercase;
            text-align: start;
            cursor: pointer;
            transition: background 0.2s ease;
        }
        .sidebar-sec-h:hover { background: linear-gradient(rgba(0,0,0,0.18), rgba(0,0,0,0.18)), rgba(var(--sc), 0.32); }
        .sidebar-sec-h .sec-t {
            flex: 1;
            min-width: 0;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .sidebar-sec-h .sec-count {
            font-size: 0.68rem;
            font-weight: 500;
            letter-spacing: 0;
            color: rgba(255,255,255,0.62);
            font-variant-numeric: tabular-nums;
        }
        .sidebar-sec-h .sec-chev {
            font-size: 0.85rem;
            color: rgba(255,255,255,0.65);
            transition: transform 0.2s ease;
        }
        .sidebar-sec.collapsed .sec-chev { transform: rotate(-90deg); }
        .sidebar-sec.collapsed .sidebar-sec-items { display: none; }
        /* Where you are, even folded. With the menu set to open collapsed the
           active link is out of sight, so the heading has to carry the marker
           instead - otherwise the one thing you always want to know, which
           part of the app you are in, is the one thing the menu stops saying. */
        /* Colour switched off: back to the single navy the menu wore before
           the sections were ever tinted. Written against an ancestor class
           rather than as a second palette so there is exactly one set of
           rules, and so settings.php can put the same class on its preview
           and show the real thing instead of an impression of it. Folding is
           a separate setting and deliberately survives this. */
        .sidebar-mono .sidebar-sec {
            margin: 0;
            background: transparent;
            border-left: 0;
            border-radius: 0;
        }
        .sidebar-mono .sidebar-sec-h {
            background: transparent;
            color: rgba(255,255,255,0.5);
            padding: 1rem 1.5rem 0.5rem;
            letter-spacing: 1.5px;
        }
        .sidebar-mono .sidebar-sec-h:hover { background: rgba(255,255,255,0.08); }
        .sidebar-mono .sidebar-sec .nav-link {
            padding: 0.85rem 1.5rem;
            font-size: 0.9rem;
        }
        .sidebar-mono .sidebar-sec .nav-link:hover {
            background: rgba(255,255,255,0.1);
            transform: translateX(5px);
        }
        .sidebar-mono .sidebar-sec .nav-link.active {
            background: linear-gradient(90deg, rgba(255,255,255,0.2) 0%, rgba(255,255,255,0.05) 100%);
            border-left: 4px solid #fbbf24;
            box-shadow: inset 0 0 20px rgba(255,255,255,0.1);
        }
        /* Let the per-item text-* classes and the default white come back
           through, instead of every icon wearing its section's colour. */
        .sidebar-mono .sidebar-sec .nav-link i,
        .sidebar-mono .sidebar-sec .nav-link.active i { color: inherit; }

        .sidebar-sec.is-here > .sidebar-sec-h .sec-t::before {
            content: '';
            display: inline-block;
            width: 6px;
            height: 6px;
            margin-right: 0.4rem;
            border-radius: 50%;
            background: currentColor;
            vertical-align: middle;
        }
        .sidebar-sec-items { padding-bottom: 0.2rem; }

        /* Inside a zone the link drops the hover slide: the block clips at
           overflow:hidden, so translateX would shave the text against its
           edge. The tint does the same job without moving anything. */
        .sidebar-sec .nav-link {
            padding: 0.55rem 0.9rem;
            font-size: 0.875rem;
        }
        .sidebar-sec .nav-link:hover {
            transform: none;
            background: rgba(var(--sc), 0.22);
        }
        .sidebar-sec .nav-link.active {
            border-left: 0;
            background: rgba(var(--sc), 0.32);
            box-shadow: inset 0 0 0 1px rgba(255,255,255,0.14);
            font-weight: 600;
        }
        /* Bootstrap's .text-success / .text-warning / .text-danger carry
           !important, so the mission-status flags and the two red entries keep
           their own colour and only the rest inherit the section's. */
        .sidebar-sec .nav-link i { color: rgba(var(--sl), 0.92); }
        .sidebar-sec .nav-link.active i { color: #fff; }
        .main-content {
            margin-left: var(--sidebar-width);
            min-height: calc(100vh - var(--app-clock-h));
            display: flex;
            flex-direction: column;
        }
        
        .content-wrapper {
            flex: 1;
            padding: 2rem;
        }
        
        /* Glassmorphism Top Navbar */
        .top-navbar {
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(10px);
            box-shadow: 0 1px 3px rgba(0,0,0,0.1);
            padding: 1rem 1.5rem;
            border-bottom: 1px solid rgba(255,255,255,0.3);
            position: sticky;
            top: var(--app-clock-h);
            z-index: 1020;
        }
        
        /* User Dropdown Styling */
        .top-navbar .dropdown {
            position: relative;
        }
        
        .top-navbar .dropdown-menu {
            position: absolute !important;
            right: 0 !important;
            left: auto !important;
            top: 100% !important;
            transform: none !important;
            z-index: 1050 !important;
            min-width: 220px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            border-radius: 8px;
            border: none;
            margin-top: 0.5rem;
        }
        
        .top-navbar .dropdown-toggle {
            font-weight: 500;
        }
        
        .top-navbar .dropdown-item {
            padding: 0.6rem 1rem;
        }
        
        .top-navbar .dropdown-item:hover {
            background-color: #f8f9fa;
        }
        
        /* Modern Cards */
        .card {
            border: none;
            border-radius: 16px;
            box-shadow: var(--card-shadow);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
            overflow: hidden;
        }
        
        .card:hover {
            box-shadow: var(--card-shadow-hover);
            transform: translateY(-2px);
        }
        
        .card-header {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
            border-bottom: 1px solid #e2e8f0;
            font-weight: 600;
            padding: 1rem 1.25rem;
        }
        
        .card-header[class*="bg-"] {
            background-image: none;
        }
        
        /* Stats Cards with Gradients */
        .stats-card {
            border-left: none !important;
            border-radius: 16px;
            position: relative;
            overflow: hidden;
        }
        
        .stats-card::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 6px;
            height: 100%;
            border-radius: 16px 0 0 16px;
        }
        
        .stats-card.primary::before { background: linear-gradient(180deg, #667eea 0%, #764ba2 100%); }
        .stats-card.success::before { background: linear-gradient(180deg, #10b981 0%, #059669 100%); }
        .stats-card.warning::before { background: linear-gradient(180deg, #f59e0b 0%, #d97706 100%); }
        .stats-card.danger::before { background: linear-gradient(180deg, #ef4444 0%, #dc2626 100%); }
        .stats-card.info::before { background: linear-gradient(180deg, #06b6d4 0%, #0891b2 100%); }
        
        .stats-card .stats-icon {
            width: 60px;
            height: 60px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.5rem;
            color: #fff;
        }
        
        .stats-card.primary .stats-icon { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); }
        .stats-card.success .stats-icon { background: linear-gradient(135deg, #10b981 0%, #059669 100%); }
        .stats-card.warning .stats-icon { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%); }
        .stats-card.danger .stats-icon { background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); }
        .stats-card.info .stats-icon { background: linear-gradient(135deg, #06b6d4 0%, #0891b2 100%); }
        
        /* Modern Buttons */
        .btn {
            border-radius: 10px;
            font-weight: 500;
            padding: 0.6rem 1.25rem;
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }
        
        .btn-primary {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(102, 126, 234, 0.4);
        }
        
        .btn-primary:hover {
            background: linear-gradient(135deg, #5a6fd6 0%, #6a4190 100%);
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(102, 126, 234, 0.5);
        }
        
        .btn-success {
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(16, 185, 129, 0.4);
        }
        
        .btn-success:hover {
            background: linear-gradient(135deg, #059669 0%, #047857 100%);
            transform: translateY(-2px);
        }
        
        .btn-danger {
            background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%);
            border: none;
            box-shadow: 0 4px 15px rgba(239, 68, 68, 0.4);
        }
        
        .btn-warning {
            background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%);
            border: none;
            color: #fff;
        }
        
        .btn-outline-primary {
            border: 2px solid var(--accent-color);
            color: var(--accent-color);
        }
        
        .btn-outline-primary:hover {
            background: var(--accent-color);
            border-color: var(--accent-color);
            transform: translateY(-2px);
        }
        
        /* Modern Badges */
        .badge {
            font-weight: 500;
            padding: 0.5em 0.85em;
            border-radius: 8px;
            font-size: 0.75rem;
            letter-spacing: 0.3px;
        }
        
        .badge.bg-success { background: linear-gradient(135deg, #10b981 0%, #059669 100%) !important; }
        .badge.bg-warning { background: linear-gradient(135deg, #f59e0b 0%, #d97706 100%) !important; color: #fff !important; }
        .badge.bg-danger { background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%) !important; }
        .badge.bg-primary { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%) !important; }
        .badge.bg-info { background: linear-gradient(135deg, #06b6d4 0%, #0891b2 100%) !important; }
        .badge.bg-secondary { background: linear-gradient(135deg, #64748b 0%, #475569 100%) !important; }
        
        /* Modern Tables */
        .table {
            border-collapse: separate;
            border-spacing: 0;
        }
        
        .table thead th {
            background: linear-gradient(135deg, #f8fafc 0%, #f1f5f9 100%);
            border-bottom: 2px solid #e2e8f0;
            font-weight: 600;
            font-size: 0.8rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #64748b;
            padding: 1rem;
        }
        
        .table tbody tr {
            transition: all 0.2s ease;
        }
        
        .table tbody tr:hover {
            background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
        }
        
        .table td {
            padding: 1rem;
            vertical-align: middle;
            border-bottom: 1px solid #f1f5f9;
        }
        
        /* Modern Form Controls */
        .form-control, .form-select {
            border-radius: 10px;
            border: 2px solid #e2e8f0;
            padding: 0.7rem 1rem;
            transition: all 0.3s ease;
        }
        
        .form-control:focus, .form-select:focus {
            border-color: var(--accent-color);
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.15);
        }
        
        .form-label {
            font-weight: 500;
            color: #374151;
            margin-bottom: 0.5rem;
        }
        
        /* Modern Alerts */
        .alert {
            border: none;
            border-radius: 12px;
            padding: 1rem 1.25rem;
            box-shadow: var(--card-shadow);
        }
        
        .alert-success {
            background: linear-gradient(135deg, rgba(16, 185, 129, 0.1) 0%, rgba(5, 150, 105, 0.1) 100%);
            color: #047857;
            border-left: 4px solid #10b981;
        }
        
        .alert-danger {
            background: linear-gradient(135deg, rgba(239, 68, 68, 0.1) 0%, rgba(220, 38, 38, 0.1) 100%);
            color: #b91c1c;
            border-left: 4px solid #ef4444;
        }
        
        .alert-warning {
            background: linear-gradient(135deg, rgba(245, 158, 11, 0.1) 0%, rgba(217, 119, 6, 0.1) 100%);
            color: #92400e;
            border-left: 4px solid #f59e0b;
        }
        
        .alert-info {
            background: linear-gradient(135deg, rgba(6, 182, 212, 0.1) 0%, rgba(8, 145, 178, 0.1) 100%);
            color: #0e7490;
            border-left: 4px solid #06b6d4;
        }
        
        /* Page Headings */
        h1, .h1, h2, .h2, h3, .h3 {
            font-weight: 700;
            color: #1e293b;
            letter-spacing: -0.5px;
        }
        
        /* Breadcrumb */
        .breadcrumb {
            background: transparent;
            padding: 0;
            margin: 0;
        }
        
        .breadcrumb-item a {
            color: var(--accent-color);
            text-decoration: none;
        }
        
        .breadcrumb-item.active {
            color: #64748b;
        }
        
        /* Avatar */
        .avatar {
            width: 40px;
            height: 40px;
            border-radius: 12px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            font-weight: 600;
            font-size: 1rem;
        }
        
        /* Dropdown */
        .dropdown-menu {
            border: none;
            border-radius: 12px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.15);
            padding: 0.5rem;
        }
        
        .dropdown-item {
            border-radius: 8px;
            padding: 0.6rem 1rem;
            font-weight: 500;
            transition: all 0.2s ease;
        }
        
        .dropdown-item:hover {
            background: linear-gradient(135deg, #f8fafc 0%, #eff6ff 100%);
        }
        
        /* Progress bars */
        .progress {
            border-radius: 10px;
            height: 10px;
            background: #e2e8f0;
        }
        
        .progress-bar {
            border-radius: 10px;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
        }
        
        /* Animations */
        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(20px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .card, .alert, .stats-card {
            animation: fadeInUp 0.4s ease-out;
        }
        
        /* Scrollbar */
        ::-webkit-scrollbar {
            width: 8px;
            height: 8px;
        }
        
        ::-webkit-scrollbar-track {
            background: #f1f5f9;
        }
        
        ::-webkit-scrollbar-thumb {
            background: linear-gradient(180deg, #667eea 0%, #764ba2 100%);
            border-radius: 4px;
        }
        
        ::-webkit-scrollbar-thumb:hover {
            background: linear-gradient(180deg, #5a6fd6 0%, #6a4190 100%);
        }
        
        /* Mobile sidebar toggle */
        .sidebar-toggle {
            display: none;
        }
        
        @media (max-width: 991.98px) {
            .sidebar {
                transform: translateX(-100%);
                transition: transform 0.3s;
            }
            
            .sidebar.show {
                transform: translateX(0);
            }
            
            .main-content {
                margin-left: 0;
            }
            
            .sidebar-toggle {
                display: block;
            }
            
            .sidebar-overlay {
                display: none;
                position: fixed;
                top: 0;
                left: 0;
                width: 100%;
                height: 100%;
                background: rgba(0,0,0,0.5);
                z-index: 999;
            }
            
            .sidebar-overlay.show {
                display: block;
            }
            
            .main-content {
                min-width: 0;
                width: 100%;
            }
            
            .top-navbar {
                padding: 0.6rem 0.8rem;
            }
            
            .top-navbar .dropdown-toggle {
                font-size: 0.85rem;
                padding: 0.25rem 0.4rem;
            }

            /* Notification dropdown: anchor to right edge of viewport on mobile */
            .top-navbar .dropdown .dropdown-menu.dropdown-menu-end {
                position: fixed !important;
                right: 0.5rem !important;
                left: auto !important;
                top: auto !important;
                transform: none !important;
            }

            .top-navbar .dropdown-toggle .user-name-text {
                overflow: hidden;
                text-overflow: ellipsis;
                white-space: nowrap;
                max-width: 30vw;
            }
            
            
            .content-wrapper {
                padding: 1rem;
            }
        }
        
        /* Shared mobile layout: page actions stack and data tables become cards. */
        @media (max-width: 767.98px) {
            .content-wrapper {
                min-width: 0;
            }

            .content-wrapper h1,
            .content-wrapper h2,
            .content-wrapper h3,
            .content-wrapper h4,
            .content-wrapper h5 {
                min-width: 0;
                overflow-wrap: anywhere;
            }

            .app-content-logo {
                margin-bottom: 1rem !important;
                padding: 0.5rem 0 !important;
            }

            .app-content-logo img {
                max-width: 88px !important;
                max-height: 88px !important;
                border-radius: 0.65rem !important;
            }

            .content-wrapper > .d-flex.justify-content-between,
            .content-wrapper > .d-flex.align-items-center.justify-content-between,
            .vo-page-header {
                align-items: stretch !important;
                flex-direction: column;
                flex-wrap: wrap;
                gap: 0.75rem !important;
            }

            .content-wrapper > .d-flex.justify-content-between > *,
            .vo-page-header > * {
                min-width: 0;
                max-width: 100%;
            }

            .content-wrapper > .d-flex.justify-content-between > .d-flex,
            .vo-page-header > .d-flex,
            .vo-page-actions {
                display: flex;
                flex-wrap: wrap;
                width: 100%;
                gap: 0.5rem !important;
            }

            .content-wrapper > .d-flex.justify-content-between > .d-flex > .btn,
            .vo-page-header > .d-flex > .btn,
            .vo-page-actions > .btn {
                flex: 1 1 10rem;
                min-width: 0;
                white-space: normal;
            }

            .card-header.d-flex.justify-content-between,
            .card-body > .d-flex.justify-content-between,
            .list-group-item > .d-flex.justify-content-between {
                align-items: flex-start !important;
                flex-wrap: wrap;
                gap: 0.5rem;
            }

            .breadcrumb {
                flex-wrap: wrap;
                overflow-wrap: anywhere;
            }

            .btn-group {
                flex-wrap: wrap;
            }

            .badge,
            .btn,
            .form-control,
            .form-select {
                max-width: 100%;
            }

            .vo-mobile-card-table {
                display: block;
                width: 100% !important;
                min-width: 0 !important;
                margin: 0;
                background: transparent !important;
                border: 0 !important;
            }

            .vo-mobile-card-table > thead {
                display: none;
            }

            .vo-mobile-card-table > tbody {
                display: block;
                width: 100%;
            }

            .vo-mobile-card-table > tbody > tr {
                display: block;
                width: 100%;
                margin-bottom: 0.85rem;
                overflow: hidden;
                background: #fff;
                border: 1px solid rgba(15, 23, 42, 0.12);
                border-radius: 0.75rem;
                box-shadow: 0 2px 8px rgba(15, 23, 42, 0.06);
            }

            .vo-mobile-card-table > tbody > tr > td,
            .vo-mobile-card-table > tbody > tr > th {
                display: grid;
                grid-template-columns: minmax(6.5rem, 38%) minmax(0, 1fr);
                align-items: start;
                gap: 0.65rem;
                width: 100% !important;
                min-width: 0 !important;
                max-width: 100% !important;
                padding: 0.65rem 0.75rem !important;
                overflow-wrap: anywhere;
                white-space: normal !important;
                text-align: left !important;
                border: 0;
                border-bottom: 1px solid rgba(15, 23, 42, 0.08);
            }

            .vo-mobile-card-table > tbody > tr > :last-child {
                border-bottom: 0;
            }

            .vo-mobile-card-table > tbody > tr > td::before,
            .vo-mobile-card-table > tbody > tr > th::before {
                content: attr(data-vo-label);
                color: #64748b;
                font-size: 0.7rem;
                font-weight: 700;
                letter-spacing: 0.035em;
                line-height: 1.4;
                text-transform: uppercase;
            }

            .vo-mobile-card-table > tbody > tr > [data-vo-span="true"],
            .vo-mobile-card-table > tbody > tr > [data-vo-label=""] {
                display: block;
            }

            .vo-mobile-card-table > tbody > tr > [data-vo-span="true"]::before,
            .vo-mobile-card-table > tbody > tr > [data-vo-label=""]::before {
                display: none;
            }

            .vo-mobile-card-table td .btn-group,
            .vo-mobile-card-table td .d-flex,
            .vo-mobile-card-table td form {
                min-width: 0;
                max-width: 100%;
            }

            .vo-mobile-card-table td .btn-group,
            .vo-mobile-card-table td .d-flex {
                flex-wrap: wrap;
            }

            .vo-mobile-card-table .badge {
                white-space: normal !important;
            }

            .table-responsive:has(> .vo-mobile-card-table) {
                overflow: visible;
            }

            .mobile-cards-container .mobile-card {
                border-radius: 0.5rem;
                margin-bottom: 0.75rem;
                box-shadow: 0 1px 3px rgba(0,0,0,0.08);
            }
            .mobile-cards-container .mobile-card .card-body {
                padding: 0.75rem;
            }
            .mobile-cards-container .mobile-card-label {
                font-size: 0.7rem;
                color: #6c757d;
                text-transform: uppercase;
                letter-spacing: 0.5px;
                margin-bottom: 0.1rem;
            }
            .mobile-cards-container .mobile-card-row {
                margin-bottom: 0.4rem;
            }
            .mobile-cards-container .mobile-card-actions {
                display: flex;
                flex-wrap: wrap;
                align-items: center;
                gap: 0.5rem;
                margin-top: 0.5rem;
                padding-top: 0.5rem;
                border-top: 1px solid rgba(0,0,0,0.08);
            }
            .mobile-cards-container .mobile-card-actions .btn {
                flex: 1;
            }
            /* The global .btn rule above (line ~493) sets a comfortable
               tap-target padding, but it ties in specificity with Bootstrap's
               own .btn-sm and comes later in the cascade — so it was winning
               over .btn-sm's compact padding here, making these "small"
               buttons render full-size. With 2-3 of them plus a status badge
               in one row, that's wide enough to overflow a phone screen and
               cut the last one off. Restore the actual Bootstrap .btn-sm
               sizing, scoped to this row only. */
            .mobile-cards-container .mobile-card-actions .btn-sm {
                padding: 0.25rem 0.5rem;
                font-size: 0.8rem;
            }
            /* A status badge mixed into this row (e.g. «Εγκεκριμένη» next to a
               Προβολή/Αντικατάσταση button pair) is not a .btn, so it never got
               flex:1 — but as a flex item it still defaulted to align-items:
               stretch, which stretched its box to the row's height and left its
               text sitting at the top instead of centered. Keep it at its own
               natural size and vertically centered instead. */
            .mobile-cards-container .mobile-card-actions .badge {
                flex: 0 0 auto;
                align-self: center;
            }
            .mobile-cards-container .mobile-card-header {
                display: flex;
                justify-content: space-between;
                align-items: flex-start;
                margin-bottom: 0.4rem;
            }
            .mobile-cards-container .mobile-card-header .card-title {
                font-size: 0.95rem;
                margin-bottom: 0;
                flex: 1;
                margin-right: 0.5rem;
            }
            .mobile-cards-container .mobile-card-meta {
                display: flex;
                flex-wrap: wrap;
                gap: 0.35rem;
                margin-bottom: 0.3rem;
            }
        }

        /* ── Summernote + Bootstrap 5 popup fix ── */
        .note-modal-backdrop { display: none !important; }
        .note-modal.open { display: flex !important; align-items: center; justify-content: center; background: rgba(0,0,0,.4); }
        .note-modal .note-modal-content { margin: auto; max-width: 600px; width: 90%; }
        .note-popover.popover { display: none; }
        .note-popover.popover.in, .note-popover.popover.show { display: block !important; z-index: 3050 !important; }
        .note-toolbar .dropdown-menu { z-index: 3060 !important; }
        .note-color .note-dropdown-menu,
        .note-table .note-dropdown-menu,
        .note-style .note-dropdown-menu,
        .note-para .note-dropdown-menu { z-index: 3060 !important; }
        .note-editor .note-toolbar .note-dropdown-toggle::after { display: none; }

        /* Guest (is_external) org/team-name badge — always-visible small pill
           riding top-right of the person's name, everywhere a name renders
           app-wide (Action Room participant/team/chat/media/dispatch/SOS/
           shortage lists, and the guest's own profile hero). Shared here
           rather than in war-room.php's own <style> block since it now also
           needs to work on profile.php. */
        .guest-org-badge {
            display: inline-block;
            font-size: .62em;
            font-weight: 700;
            color: #fff;
            background: #b45309;
            border-radius: 999px;
            padding: 1px 6px;
            margin-left: 4px;
            vertical-align: top;
            line-height: 1.4;
            white-space: nowrap;
            cursor: help;
        }

        /* Home-team badge (volunteer_teams — "Επίδρασις" for regular members,
           a partner org for guests) + country flag, riding at the upper-right
           of the name (same superscript position the old guest-only org badge
           always used) wherever guestNameHtml()'s new $teamColor/$countryCode
           args are supplied. Colored per-instance via inline style=. */
        .team-name-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: .62em;
            font-weight: 700;
            border-radius: 999px;
            padding: 1px 6px;
            margin-left: 4px;
            vertical-align: top;
            line-height: 1.4;
            white-space: nowrap;
            cursor: help;
        }
        .team-name-badge .flag-icon {
            width: 14px;
            height: 10.5px;
            border-radius: 2px;
            object-fit: cover;
            flex-shrink: 0;
        }
        /* Prominent standalone variant of .team-name-badge — bigger, bolder,
           with its own shadow — for a spot that wants more visual weight
           than the inline superscript (e.g. war-room.php's team leader line).
           Stays next to the specific name it describes rather than a row
           corner: a mission_teams squad can mix people from different home
           teams, so a corner tag would misread as the whole squad's org.
           See homeTeamCornerBadgeHtml() in functions-warroom.php. */
        .team-name-badge-corner {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: .72rem;
            font-weight: 700;
            border-radius: 999px;
            padding: 3px 9px;
            line-height: 1.4;
            white-space: nowrap;
            cursor: help;
            box-shadow: 0 1px 3px rgba(0,0,0,.35);
        }
        .team-name-badge-corner .flag-icon {
            width: 15px;
            height: 11px;
            border-radius: 2px;
            object-fit: cover;
            flex-shrink: 0;
        }

        /* K9 handler badge (users.is_dog_handler) — rides next to the name
           everywhere, same superscript position and pill sizing as
           .team-name-badge so a name carrying BOTH (team + flag + dog) still
           sits on one line instead of wrapping. Teal is deliberately outside
           the volunteer_teams palette: a team badge is per-team coloured, so
           the dog badge must never be mistaken for one more team.
           See k9BadgeHtml() in includes/functions-warroom.php. */
        .k9-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: .62em;
            font-weight: 700;
            color: #fff;
            background: #0f766e;
            border-radius: 999px;
            padding: 1px 6px;
            margin-left: 4px;
            vertical-align: top;
            line-height: 1.4;
            white-space: nowrap;
            cursor: help;
        }

        /* Settings landing tiles. The lift on hover is the only affordance
           telling you a whole card is clickable — without it the grid reads as
           a list of captions rather than a set of doors. */
        .settings-tile {
            transition: transform .12s ease, box-shadow .12s ease, border-color .12s ease;
            cursor: pointer;
        }
        .settings-tile:hover {
            transform: translateY(-2px);
            box-shadow: 0 .35rem .9rem rgba(0, 0, 0, .09);
            border-color: var(--bs-primary, #0d6efd);
        }
        .settings-tile.border-danger:hover { border-color: var(--bs-danger, #dc3545); }

        /* Settings sidebar. list-group-flush gives full-width dividers between
           every row, which turns the group headings into just more lines —
           borders off, and let the spacing do the grouping instead. */
        .settings-side .list-group-item {
            border: 0;
            border-radius: .375rem;
            background: transparent;
            font-size: .93rem;
        }
        .settings-side .list-group-item:hover { background: rgba(0, 0, 0, .04); }
        .settings-side .list-group-item.active {
            background: var(--bs-primary, #0d6efd);
            color: #fff;
            font-weight: 600;
        }
        /* .active wins over the danger text colour on the reset row, which is
           correct — a selected row is selected first, destructive second. */
        .settings-side .list-group-item.active.text-danger { color: #fff !important; }

        /* Live tile: the fullscreen toggle floats over the picture rather
           than taking a row of its own, because the Action Room sidebar is
           narrow and every vertical pixel there is competing with the map. */
        .live-video-wrap > .live-fs-btn {
            position: absolute;
            top: 6px;
            right: 6px;
            opacity: .75;
            padding: 2px 8px;
            line-height: 1.2;
        }
        .live-video-wrap > .live-fs-btn:hover { opacity: 1; }
        .live-video-wrap:fullscreen {
            background: #000;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        /* Let the picture use the whole screen: the 16/9 box that suits a
           sidebar card would otherwise letterbox it twice over. */
        .live-video-wrap:fullscreen > video {
            width: 100%;
            height: 100%;
            aspect-ratio: auto;
            object-fit: contain;
            border-radius: 0;
        }

        /* Live-video badge on a map pin (liveBadgeHtml() in war-room.php).
           Same pill geometry as .k9-badge so badges stack cleanly on one
           line, but red and gently pulsing: unlike the others this one is
           transient state, not an attribute of the person, and it needs to
           read as "happening right now" at a glance on a crowded map. */
        .live-pin-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: .62em;
            font-weight: 700;
            color: #fff;
            background: #dc2626;
            border-radius: 999px;
            padding: 1px 6px;
            margin-left: 4px;
            vertical-align: top;
            line-height: 1.4;
            white-space: nowrap;
            animation: livePinPulse 1.6s ease-in-out infinite;
        }
        @keyframes livePinPulse {
            0%, 100% { opacity: 1; }
            50%      { opacity: .55; }
        }
        /* Respect a reader who has asked the system to stop animating things. */
        @media (prefers-reduced-motion: reduce) {
            .live-pin-badge { animation: none; }
        }

        /* Home-team captain badge (users.is_team_captain) — same pill shape
           and sizing as .k9-badge so the two stack cleanly on one line, but a
           distinct gold/star treatment so it's never mistaken for the bare,
           unstyled ⭐ used elsewhere for mission_teams.leader_id (a completely
           different, per-mission Action Room concept — see captainBadgeHtml()
           in includes/functions-warroom.php). */
        .captain-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: .62em;
            font-weight: 700;
            color: #fff;
            background: #b8860b;
            border-radius: 999px;
            padding: 1px 6px;
            margin-left: 4px;
            vertical-align: top;
            line-height: 1.4;
            white-space: nowrap;
            cursor: help;
        }

        /* Rescuer heart rate (volunteer_vitals) — same pill geometry as
           .k9-badge/.captain-badge so a name carrying several badges still
           sits on one line. Unlike those two this one is LIVE data whose
           colour carries the meaning, so every zone is a flat, deliberately
           chosen background rather than a Bootstrap contextual class: all
           five clear 4.5:1 against the white text (green 5.0, amber 5.0,
           red 6.3, blue 6.3, grey 4.7), which the -subtle/-emphasis pairs
           would not at this 0.62em size.
           See vitalsBadgeHtml() in includes/functions-vitals.php. */
        .vitals-badge {
            display: inline-flex;
            align-items: center;
            gap: 3px;
            font-size: .62em;
            font-weight: 700;
            color: #fff;
            background: #6c757d;
            border-radius: 999px;
            padding: 1px 6px;
            margin-left: 4px;
            vertical-align: top;
            line-height: 1.4;
            white-space: nowrap;
            cursor: help;
        }
        /* The navbar's user block puts two badge families side by side on
           every page of the app: the name pills above (home org + flag, K9,
           captain — .62em, ~16px) and volunteerTypeBadge()'s plain Bootstrap
           .badge (~24px, square-ish, on the baseline). Eight pixels and two
           alignments apart, right next to each other, all day. A guest sees
           it too — their partner-org pill sits in exactly this spot.
           One height for both, centred. Scoped to the navbar so the same
           pills keep their own smaller superscript geometry everywhere they
           ride beside a name in a table or a list.
           A ~1px difference in optical centre survives this and is not worth
           chasing: it comes from the name text's own line box, not from the
           badges — measured, inline-flex on the button does not move it. */
        .top-navbar .user-name-text .team-name-badge,
        .top-navbar .user-name-text .k9-badge,
        .top-navbar .user-name-text .captain-badge,
        .top-navbar .user-type-badge .badge {
            height: 1.35rem;
            padding-top: 0;
            padding-bottom: 0;
            line-height: 1;
            display: inline-flex;
            align-items: center;
            vertical-align: middle;
            border-radius: 999px;
        }

        .vitals-zone-ok       { background: #15803d; }
        .vitals-zone-elevated { background: #b45309; }
        .vitals-zone-critical { background: #b91c1c; animation: vitalsPulse 1.4s ease-in-out infinite; }
        /* Blue, not a third shade of red: a dangerously LOW heart rate is a
           different emergency from a dangerously high one, and command staff
           must be able to tell which one they are looking at across a room. */
        .vitals-zone-low      { background: #1d4ed8; }
        /* Stale keeps the grey default and drops to the weight of a hint —
           the number is history at this point, not a reading. */
        .vitals-zone-stale    { background: #6c757d; opacity: .65; }

        @keyframes vitalsPulse {
            0%, 100% { opacity: 1; }
            50%      { opacity: .55; }
        }
        /* Respect a reader who has asked the system to stop animating things. */
        @media (prefers-reduced-motion: reduce) {
            .vitals-zone-critical { animation: none; }
        }

        /* Clock strip: «Δευτέρα 28/09/2026 - 00:14:05 Ηράκλειο», the same
           on a phone as on a desktop. Its own band across the full width,
           above the sidebar and the navbar, rather than a chip inside the
           navbar: the Action Room's top ticker covers the navbar outright
           and its fullscreen map covers everything, and the clock has to
           survive both. The top of the viewport simply starts
           var(--app-clock-h) lower for everything else (the spacer below,
           the sidebar, the sticky navbar, modals, and the Action Room's
           fixed layers), so the highest z-index on the page never sits on
           top of anything. Inter with tabular figures: the seconds tick
           without the digits shifting sideways. On a narrow phone a long
           place name («Αιτωλοακαρνανία») is what gives way, never the date
           or the time. */
        .app-clock {
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            height: var(--app-clock-h);
            z-index: 100000;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: .4em;
            padding: 0 8px;
            background: #042c53;
            color: #b5d4f4;
            font-size: 12px;
            line-height: 1;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            overflow: hidden;
            user-select: none;
        }
        .app-clock > span { flex: 0 0 auto; }
        .app-clock-time { color: #fff; font-weight: 700; font-size: 13px; letter-spacing: .02em; }
        .app-clock > .app-clock-place { flex: 0 1 auto; min-width: 0; overflow: hidden; text-overflow: ellipsis; }
        .app-clock-spacer { height: var(--app-clock-h); }
        @media (max-width: 359.98px) {
            .app-clock { font-size: 11px; gap: .3em; padding: 0 4px; }
            .app-clock-time { font-size: 12px; }
        }
        /* Bootstrap pins .modal to top:0 of the viewport; a fullscreen modal
           (the Action Room has seven) would otherwise start under the clock. */
        .modal { top: var(--app-clock-h); height: calc(100% - var(--app-clock-h)); }
        @media print {
            :root { --app-clock-h: 0px; }
            .app-clock, .app-clock-spacer { display: none; }
        }
    </style>
<?php if ($festiveTheme): ?>
    <link rel="stylesheet" href="<?= rtrim(BASE_URL, '/') ?>/assets/css/festive.css?v=<?= APP_VERSION ?>">
    <script>try { if (localStorage.getItem('vopsFestiveOff') === '1') document.documentElement.classList.add('fx-off'); } catch (e) {}</script>
<?php endif; ?>
</head>
<body>
<div id="appClock" class="app-clock" role="timer" aria-live="off" aria-label="<?= h(t('clock.label')) ?>" title="<?= h(t('clock.greece_time')) ?> (GMT+<?= intdiv((int) date('Z'), 3600) ?>)">
    <span data-clock="date"></span>
    <span aria-hidden="true">-</span>
    <span class="app-clock-time" data-clock="time"><?= date('H:i:s') ?></span>
<?php if ($clockPlace !== ''): ?>
    <span class="app-clock-place"><?= h($clockPlace) ?></span>
<?php endif; ?>
</div>
<div class="app-clock-spacer" aria-hidden="true"></div>
<?php if ($festiveTheme): ?>
<?= festiveMarkup($festiveTheme, festiveClaimSanta($festiveTheme, $currentPage, $_SESSION), rtrim(BASE_URL, '/')) ?>
<?php endif; ?>
<script>
(function () {
    var el = document.getElementById('appClock');
    if (!el || !window.Intl) return;
    // The server's clock, not the device's: a phone set a few minutes out
    // must not show the wrong time next to an order. Applied only past 3 s,
    // so a correctly set device is not made to lag by however long this
    // page took to arrive.
    var skew = <?= (int) round(microtime(true) * 1000) ?> - Date.now();
    if (Math.abs(skew) < 3000) skew = 0;
    var tz = 'Europe/Athens', locale = <?= json_encode($clockLang === 'en' ? 'en-GB' : 'el-GR') ?>;
    var tzName = <?= json_encode(t('clock.greece_time'), JSON_UNESCAPED_UNICODE) ?>;
    var fmtTime, fmtWeekday, fmtParts;
    try {
        fmtTime = new Intl.DateTimeFormat(locale, {timeZone: tz, hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23'});
        fmtWeekday = new Intl.DateTimeFormat(locale, {timeZone: tz, weekday: 'long'});
        fmtParts = new Intl.DateTimeFormat('en-US', {timeZone: tz, year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric', second: 'numeric', hourCycle: 'h23'});
    } catch (e) { return; }
    var timeEl = el.querySelector('[data-clock="time"]');
    var dateEl = el.querySelector('[data-clock="date"]');
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    // GMT+3 in summer, GMT+2 in winter, for the strip's tooltip: read off
    // the date itself rather than hardcoded, so the October and March
    // changeovers need nobody.
    function offsetLabel(d, p) {
        var asUtc = Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);
        var mins = Math.round((asUtc - Math.floor(d.getTime() / 1000) * 1000) / 60000);
        var h = Math.floor(Math.abs(mins) / 60), m = Math.abs(mins) % 60;
        return 'GMT' + (mins < 0 ? '-' : '+') + h + (m ? ':' + pad(m) : '');
    }
    function tick() {
        var d = new Date(Date.now() + skew), p = {};
        fmtParts.formatToParts(d).forEach(function (x) { p[x.type] = +x.value; });
        timeEl.textContent = fmtTime.format(d);
        // «Δευτέρα 28/09/2026»: the day and month always two digits, in this
        // order in both languages, rather than whatever a locale prefers.
        dateEl.textContent = fmtWeekday.format(d) + ' ' + pad(p.day) + '/' + pad(p.month) + '/' + p.year;
        var title = tzName + ' (' + offsetLabel(d, p) + ')';
        if (el.title !== title) el.title = title;
        // Lands just after each whole second, so the seconds never skip.
        setTimeout(tick, 1000 - ((Date.now() + skew) % 1000) + 20);
    }
    tick();
})();
</script>
<?php if (isPreviewMode()):
    $__pr = getPreviewRole();
    $__prName  = $__pr ? h($__pr['name'])  : 'Άγνωστος Ρόλος';
    $__prColor = $__pr ? h($__pr['color']) : '#6c757d';
?>
<div id="previewBanner" style="position:fixed;top:var(--app-clock-h);left:0;right:0;z-index:10000;background:#fff3cd;border-bottom:2px solid #ffc107;padding:8px 20px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 2px 6px rgba(0,0,0,.1);">
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <i class="bi bi-eye-fill text-warning fs-5"></i>
        <strong>Προεπισκόπηση Ρόλου:</strong>
        <span class="badge px-2 py-1" style="background-color:<?= $__prColor ?>;color:#fff;font-size:.85rem;"><?= $__prName ?></span>
        <small class="text-muted d-none d-sm-inline">— Όλες οι αλλαγές είναι αποκλεισμένες</small>
    </div>
    <a href="?exit_preview=1" class="btn btn-warning btn-sm ms-3 flex-shrink-0">
        <i class="bi bi-x-circle me-1"></i>Έξοδος Προεπισκόπησης
    </a>
</div>
<div id="previewSpacer" style="height:48px"></div>
<script>
(function(){
    var b=document.getElementById('previewBanner');
    var s=document.getElementById('previewSpacer');
    if(!b)return;
    var h=b.offsetHeight;
    if(s)s.style.height=h+'px';
    var sidebar=document.querySelector('.sidebar');
    if(sidebar)sidebar.style.marginTop=h+'px';
    var topnav=document.querySelector('.top-navbar');
    if(topnav){topnav.style.position='sticky';topnav.style.top='var(--app-clock-h)';}
})();
</script>
<?php unset($__pr,$__prName,$__prColor); endif; ?>
    <!-- Sidebar Overlay (mobile) -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    
    <!-- Sidebar -->
    <nav class="sidebar<?= sidebarColorsEnabled() ? '' : ' sidebar-mono' ?>" id="sidebar">
        <a href="dashboard.php" class="sidebar-brand">
            <i class="bi bi-heart-pulse"></i>
            <div style="flex: 1;">
                <div style="font-size: 1.4rem; font-weight: 700;"><?= h($appName) ?></div>
                <?php if (!empty($appDescription)): ?>
                    <div style="font-size: 0.75rem; font-weight: 400; opacity: 0.85; margin-top: 0.25rem; line-height: 1.3;"><?= h($appDescription === 'Σύστημα Διαχείρισης Εθελοντών' ? localizedLabel('gui.app_description', $appDescription) : $appDescription) ?></div>
                <?php endif; ?>
            </div>
        </a>
        
        <ul class="nav flex-column">
            <?php if (isExternalGuest()): ?>
            <?php if (isMissionVisitor($currentUser)): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'war-room' ? 'active' : '' ?>" href="war-room.php?id=<?= (int) ($currentUser['mission_visitor_mission_id'] ?? 0) ?>">
                    <i class="bi bi-broadcast-pin"></i> <?= t('visitor.nav_my_mission') ?>
                </a>
            </li>
            <li class="nav-item">
                <form action="logout.php" method="post" onsubmit="return confirm(<?= h(json_encode(t('visitor.logout_confirm'))) ?>)">
                    <?= csrfField() ?>
                    <button type="submit" class="nav-link border-0 bg-transparent text-start w-100">
                        <i class="bi bi-box-arrow-right"></i> <?= t('nav.logout') ?>
                    </button>
                </form>
            </li>
            <?php else: ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'missions' ? 'active' : '' ?>" href="missions.php">
                    <i class="bi bi-broadcast-pin"></i> <?= t('nav.my_missions') ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'profile' ? 'active' : '' ?>" href="profile.php">
                    <i class="bi bi-person"></i> <?= t('nav.my_account') ?>
                </a>
            </li>
            <li class="nav-item">
                <form action="logout.php" method="post">
                    <?= csrfField() ?>
                    <button type="submit" class="nav-link border-0 bg-transparent text-start w-100">
                        <i class="bi bi-box-arrow-right"></i> <?= t('nav.logout') ?>
                    </button>
                </form>
            </li>
            <?php endif; ?>
            <?php else: ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'dashboard' ? 'active' : '' ?>" href="dashboard.php">
                    <i class="bi bi-speedometer2"></i> Πίνακας Ελέγχου
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'notifications' ? 'active' : '' ?>" href="notifications.php">
                    <i class="bi bi-bell"></i> Ειδοποιήσεις
                    <?php if ($unreadNotifCount > 0): ?>
                        <span class="badge bg-danger ms-1"><?= $unreadNotifCount > 99 ? '99+' : $unreadNotifCount ?></span>
                    <?php endif; ?>
                </a>
            </li>

            <div class="sidebar-section" data-sec="missions">Αποστολές</div>
            
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'shift-calendar' ? 'active' : '' ?>" href="shift-calendar.php">
                    <i class="bi bi-calendar3"></i> Ημερολόγιο Βάρδιων
                </a>
            </li>
            <?php if (isSystemAdmin() || hasPagePermission('missions_view') || hasPagePermission('missions_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= ($currentPage === 'missions' && get('status') === 'DRAFT') ? 'active' : '' ?>" href="missions.php?status=DRAFT">
                    <i class="bi bi-file-earmark-text text-secondary"></i> Πρόχειρες Αποστολές
                </a>
            </li>
            <?php endif; ?>
            <li class="nav-item">
                <a class="nav-link <?= ($currentPage === 'missions' && get('status', 'OPEN') === 'OPEN') ? 'active' : '' ?>" href="missions.php?status=OPEN">
                    <i class="bi bi-flag-fill text-success"></i> Ενεργές Αποστολές
                </a>
            </li>
            <?php if (isSystemAdmin() || hasPagePermission('missions_view') || hasPagePermission('missions_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= ($currentPage === 'missions' && get('status') === 'CLOSED') ? 'active' : '' ?>" href="missions.php?status=CLOSED">
                    <i class="bi bi-flag text-warning"></i> Κλειστές Αποστολές
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= ($currentPage === 'missions' && get('status') === 'COMPLETED') ? 'active' : '' ?>" href="missions.php?status=COMPLETED">
                    <i class="bi bi-flag-fill text-primary"></i> Ολοκληρωμένες Αποστολές
                </a>
            </li>
            <?php endif; ?>
            <?php if (isActionRoomAdminAccount()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'mission-media' ? 'active' : '' ?>" href="mission-media.php">
                    <i class="bi bi-camera-reels"></i> Πολυμέσα Αποστολών
                </a>
            </li>
            <?php endif; ?>

            <?php if (isSystemAdmin() || hasPagePermission('ops_dashboard')): ?>
            <div class="sidebar-section" data-sec="ops">Επιχειρησιακό</div>

            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'ops-dashboard' ? 'active' : '' ?>" href="ops-dashboard.php">
                    <i class="bi bi-broadcast text-danger"></i> Επιχειρησιακό
                </a>
            </li>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'mission-visitor-tags' ? 'active' : '' ?>" href="mission-visitor-tags.php">
                    <i class="bi bi-person-badge"></i> Tags Επισκεπτών Αποστολής
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'mission-types' ? 'active' : '' ?>" href="mission-types.php">
                    <i class="bi bi-tags"></i> Τύποι Αποστολών
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'training-cases' || $currentPage === 'training-case-edit' ? 'active' : '' ?>" href="training-cases.php">
                    <i class="bi bi-clipboard2-pulse"></i> Περιστατικά Εκπαίδευσης
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'team-equipment-types' ? 'active' : '' ?>" href="team-equipment-types.php">
                    <i class="bi bi-bag-heart-fill"></i> Υλικό Ομάδων
                </a>
            </li>
            <?php endif; ?>
            <?php endif; // Επιχειρησιακό section ?>

            <?php $canFinance = isSystemAdmin() || hasPagePermission('finance_manage'); $canDues = isSystemAdmin() || hasPagePermission('subscriptions_manage'); ?>
            <?php if ($canFinance || $canDues): ?>
            <div class="sidebar-section" data-sec="finance">Οικονομικά</div>
            <?php if ($canFinance): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'finance' ? 'active' : '' ?>" href="finance.php">
                    <i class="bi bi-wallet2"></i> Επισκόπηση
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'finance-movements' ? 'active' : '' ?>" href="finance-movements.php">
                    <i class="bi bi-arrow-left-right"></i> Κινήσεις
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= in_array($currentPage, ['finance-documents', 'finance-document-form'], true) ? 'active' : '' ?>" href="finance-documents.php">
                    <i class="bi bi-receipt"></i> Παραστατικά
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'finance-payables' ? 'active' : '' ?>" href="finance-payables.php">
                    <i class="bi bi-hourglass-split"></i> Υποχρεώσεις
                </a>
            </li>
            <?php endif; ?>
            <?php if ($canDues): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'subscriptions' ? 'active' : '' ?>" href="subscriptions.php">
                    <i class="bi bi-cash-coin"></i> Ετήσιες Συνδρομές
                </a>
            </li>
            <?php endif; ?>
            <?php if ($canFinance): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'finance-reports' ? 'active' : '' ?>" href="finance-reports.php">
                    <i class="bi bi-graph-up-arrow"></i> Αναφορές
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'finance-settings' ? 'active' : '' ?>" href="finance-settings.php">
                    <i class="bi bi-gear"></i> Ρυθμίσεις Οικονομικών
                </a>
            </li>
            <?php endif; ?>
            <?php endif; // Οικονομικά section ?>

            <div class="sidebar-section" data-sec="manage">Διαχείριση</div>
            
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'tasks' ? 'active' : '' ?>" href="tasks.php">
                    <i class="bi bi-list-task"></i> Εργασίες
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'participations' ? 'active' : '' ?>" href="participations.php">
                    <i class="bi bi-person-check"></i> Συμμετοχές
                </a>
            </li>
            
            <div class="sidebar-section" data-sec="training">Εκπαίδευση</div>
            
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'training' ? 'active' : '' ?>" href="training.php">
                    <i class="bi bi-book"></i> Μαθήματα
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'training-materials' ? 'active' : '' ?>" href="training-materials.php">
                    <i class="bi bi-file-earmark-pdf"></i> Εκπαιδευτικό Υλικό
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'training-quizzes' ? 'active' : '' ?>" href="training-quizzes.php">
                    <i class="bi bi-puzzle"></i> Κουίζ
                </a>
            </li>
            <?php if (isAdmin() || isTraineeRescuer()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'training-exams' ? 'active' : '' ?>" href="training-exams.php">
                    <i class="bi bi-award"></i> Διαγωνίσματα
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (isSystemAdmin() || hasPagePermission('training_admin')): ?>
            <div class="sidebar-section" data-sec="training-admin">Διαχείριση Εκπαίδευσης</div>
            
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'training-admin' ? 'active' : '' ?>" href="training-admin.php">
                    <i class="bi bi-gear"></i> Κατηγορίες & Υλικό
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'exam-admin' ? 'active' : '' ?>" href="exam-admin.php">
                    <i class="bi bi-file-earmark-text"></i> Διαγωνίσματα & Κουίζ
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'exam-form' ? 'active' : '' ?>" href="exam-form.php">
                    <i class="bi bi-plus-circle"></i> Νέο Διαγώνισμα
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'quiz-form' ? 'active' : '' ?>" href="quiz-form.php">
                    <i class="bi bi-plus-circle"></i> Νέο Κουίζ
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'exam-statistics' ? 'active' : '' ?>" href="exam-statistics.php">
                    <i class="bi bi-bar-chart-line"></i> Στατιστικά Εξετάσεων
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= in_array($currentPage, ['questions-pool', 'exam-questions-admin', 'quiz-questions-admin']) ? 'active' : '' ?>" href="questions-pool.php">
                    <i class="bi bi-question-circle"></i> Διαχείριση Ερωτήσεων
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (isSystemAdmin() || hasPagePermission('volunteers_manage') || hasPagePermission('volunteers_view') || hasPagePermission('inactive_volunteers') || hasPagePermission('positions_manage') || hasPagePermission('skills_manage') || hasPagePermission('certificates_manage') || hasPagePermission('reports') || hasPagePermission('complaints_view') || hasPagePermission('complaints_manage')): ?>
            <div class="sidebar-section" data-sec="admin">Διοίκηση</div>
            
            <?php if (isSystemAdmin() || hasPagePermission('volunteers_manage') || hasPagePermission('volunteers_view')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'volunteer-applications' ? 'active' : '' ?>" href="volunteer-applications.php">
                    <i class="bi bi-person-plus"></i> Υποψήφιοι Εθελοντές
                    <?php if ($pendingApplicationsCount > 0): ?>
                        <span class="badge bg-danger ms-1"><?= $pendingApplicationsCount > 99 ? '99+' : $pendingApplicationsCount ?></span>
                    <?php endif; ?>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'volunteers' ? 'active' : '' ?>" href="volunteers.php">
                    <i class="bi bi-people"></i> Εθελοντές
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('inactive_volunteers')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inactive-volunteers' ? 'active' : '' ?>" href="inactive-volunteers.php">
                    <i class="bi bi-person-x"></i> Ανενεργοί Εθελοντές
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'departments' ? 'active' : '' ?>" href="departments.php">
                    <i class="bi bi-shield"></i> Σώματα
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'branches' ? 'active' : '' ?>" href="branches.php">
                    <i class="bi bi-geo-alt-fill"></i> Παραρτήματα
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'volunteer-teams' ? 'active' : '' ?>" href="volunteer-teams.php">
                    <i class="bi bi-flag"></i> Ομάδες Εθελοντών
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('positions_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'volunteer-positions' ? 'active' : '' ?>" href="volunteer-positions.php">
                    <i class="bi bi-person-badge"></i> Θέσεις Εθελοντών
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('skills_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'skills' ? 'active' : '' ?>" href="skills.php">
                    <i class="bi bi-stars"></i> Δεξιότητες
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('certificates_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'certificates' ? 'active' : '' ?>" href="certificates.php">
                    <i class="bi bi-award"></i> Πιστοποιητικά
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'certificate-types' ? 'active' : '' ?>" href="certificate-types.php">
                    <i class="bi bi-award-fill"></i> Τύποι Πιστοποιητικών
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('complaints_view') || hasPagePermission('complaints_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'complaints' ? 'active' : '' ?>" href="complaints.php">
                    <i class="bi bi-chat-left-dots"></i> Παράπονα
                </a>
            </li>
            <?php endif; ?>
            <?php endif; // Διοίκηση section ?>

            <?php if (!isTraineeRescuer()): ?>
            <div class="sidebar-section" data-sec="inventory">Απόθεμα</div>
            
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory' ? 'active' : '' ?>" href="inventory.php">
                    <i class="bi bi-box-seam"></i> Υλικά
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-kits' ? 'active' : '' ?>" href="inventory-kits.php">
                    <i class="bi bi-briefcase"></i> Σετ Εξοπλισμού
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-book' ? 'active' : '' ?>" href="inventory-book.php">
                    <i class="bi bi-upc-scan"></i> Χρέωση / Επιστροφή
                </a>
            </li>
            <?php if (isSystemAdmin() || hasPagePermission('inventory_manage') || hasPagePermission('inventory_view')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-shelf' ? 'active' : '' ?>" href="inventory-shelf.php">
                    <i class="bi bi-grid-3x3"></i> Υλικά Ραφιού
                </a>
            </li>
            <?php if (isSystemAdmin() || hasPagePermission('inventory_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-notes' ? 'active' : '' ?>" href="inventory-notes.php">
                    <i class="bi bi-sticky"></i> Σημειώσεις Υλικών
                </a>
            </li>
            <?php endif; ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-categories' ? 'active' : '' ?>" href="inventory-categories.php">
                    <i class="bi bi-tags"></i> Κατηγορίες Υλικών
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-locations' ? 'active' : '' ?>" href="inventory-locations.php">
                    <i class="bi bi-geo-alt"></i> Τοποθεσίες
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'inventory-warehouses' ? 'active' : '' ?>" href="inventory-warehouses.php">
                    <i class="bi bi-building"></i> Αποθήκες
                </a>
            </li>
            <?php endif; ?>
            <!-- Παραρτήματα: accessible via Διοίκηση → Παραρτήματα -->
            <?php endif; // !isTraineeRescuer ?>

            <?php if (isSystemAdmin() || hasPagePermission('fleet_manage') || hasPagePermission('fleet_view')): ?>
            <div class="sidebar-section" data-sec="fleet">Στόλος</div>

            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'vehicles' ? 'active' : '' ?>" href="vehicles.php">
                    <i class="bi bi-truck"></i> Οχήματα
                </a>
            </li>
            <?php if (isSystemAdmin() || hasPagePermission('fleet_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'vehicle-handover' ? 'active' : '' ?>" href="vehicle-handover.php">
                    <i class="bi bi-key"></i> Παραλαβή / Επιστροφή
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'vehicle-checklist' ? 'active' : '' ?>" href="vehicle-checklist.php">
                    <i class="bi bi-list-check"></i> Checklist Οχημάτων
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'vehicle-maintenance' ? 'active' : '' ?>" href="vehicle-maintenance.php">
                    <i class="bi bi-wrench-adjustable"></i> Συντήρηση Οχημάτων
                </a>
            </li>
            <?php endif; ?>
            <?php endif; ?>

            <div class="sidebar-section" data-sec="gamification">Gamification</div>
            
            <?php if (getSetting('points_enabled', '1') === '1'): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'leaderboard' ? 'active' : '' ?>" href="leaderboard.php">
                    <i class="bi bi-trophy"></i> Κατάταξη
                </a>
            </li>
            <?php endif; ?>
            <?php if (getSetting('achievements_enabled', '1') === '1'): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'achievements' ? 'active' : '' ?>" href="achievements.php">
                    <i class="bi bi-award"></i> Επιτεύγματα
                </a>
            </li>
            <?php endif; ?>
            
            <?php if (isSystemAdmin() || hasPagePermission('citizens_view') || hasPagePermission('citizens_manage')): ?>
            <div class="sidebar-section" data-sec="citizens">Πολίτες</div>
            
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'citizens' ? 'active' : '' ?>" href="citizens.php">
                    <i class="bi bi-person-vcard"></i> Λίστα πολιτών
                </a>
            </li>
            <?php if (isSystemAdmin() || hasPagePermission('citizens_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'citizen-certificates' ? 'active' : '' ?>" href="citizen-certificates.php">
                    <i class="bi bi-file-earmark-medical"></i> Πιστοποιητικά Πολιτών
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'citizen-certificate-types' ? 'active' : '' ?>" href="citizen-certificate-types.php">
                    <i class="bi bi-tags"></i> Τύποι Πιστοποιητικών
                </a>
            </li>
            <?php endif; ?>
            <?php endif; ?>

            <?php if (isSystemAdmin()): ?>
            <div class="sidebar-section" data-sec="comms">Επικοινωνία</div>
            
            <li class="nav-item">
                <a class="nav-link <?= in_array($currentPage, ['newsletters', 'newsletter-form', 'newsletter-view', 'newsletter-log', 'newsletter-templates', 'newsletter-template-form', 'newsletter-presets', 'newsletter-preset-form']) ? 'active' : '' ?>" href="newsletters.php">
                    <i class="bi bi-envelope-paper"></i> Ενημερωτικά
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= in_array($currentPage, ['newsletter-presets', 'newsletter-preset-form']) ? 'active' : '' ?>" href="newsletter-presets.php">
                    <i class="bi bi-file-earmark-text"></i> Πρότυπα Περιεχομένου
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'announcements' ? 'active' : '' ?>" href="announcements.php">
                    <i class="bi bi-megaphone"></i> Ανακοινώσεις
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'mobilization' ? 'active' : '' ?> text-danger" href="mobilization.php">
                    <i class="bi bi-broadcast"></i> Άμεση Κινητοποίηση
                </a>
            </li>
            <?php endif; // Επικοινωνία section ?>

            <?php /* Σύστημα is not gated as a whole: Αναφορές and Ειδοποιήσεις Εθελοντών
                     keep the page permissions they had under Διοίκηση, so a non-admin
                     who holds one still sees it here. The admin-only entries each
                     carry their own isSystemAdmin() check. */ ?>
            <div class="sidebar-section" data-sec="system">Σύστημα</div>

            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'roles' ? 'active' : '' ?>" href="roles.php">
                    <i class="bi bi-shield-lock"></i> Διαχείριση Ρόλων
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'report-municipality' ? 'active' : '' ?>" href="report-municipality.php">
                    <i class="bi bi-file-earmark-pdf"></i> Αναφορά <?= h(getSetting('app_name', APP_NAME)) ?>
                </a>
            </li>
            <?php if (canAccessAuditLog()): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'audit' ? 'active' : '' ?>" href="audit.php">
                    <i class="bi bi-journal-text"></i> Αρχείο Καταγραφής
                </a>
            </li>
            <?php endif; ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'email-logs' ? 'active' : '' ?>" href="email-logs.php">
                    <i class="bi bi-envelope-check"></i> Email Logs
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('volunteers_manage')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'volunteer-notifications' ? 'active' : '' ?>" href="volunteer-notifications.php">
                    <i class="bi bi-bell-slash"></i> Ειδοποιήσεις Εθελοντών
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin() || hasPagePermission('reports')): ?>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'reports' ? 'active' : '' ?>" href="reports.php">
                    <i class="bi bi-graph-up"></i> Αναφορές
                </a>
            </li>
            <?php endif; ?>
            <?php if (isSystemAdmin()): ?>
            <li class="nav-item">
                <a class="nav-link <?= in_array($currentPage, ['bug-reports', 'bug-report-view']) ? 'active' : '' ?>" href="bug-reports.php">
                    <i class="bi bi-bug"></i> Bug Reports
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?= $currentPage === 'settings' ? 'active' : '' ?>" href="settings.php">
                    <i class="bi bi-gear"></i> Ρυθμίσεις
                </a>
            </li>
            <?php endif; ?>
            <?php endif; ?>
        </ul>
    </nav>
    
    <script>
    /* Colour-coded, collapsible sidebar sections.
       The markup above is left flat on purpose: every entry sits behind its
       own permission check, so wrapping each section in PHP would mean
       threading a <div> through roughly thirty nested conditionals. Doing it
       here instead also gets the per-section counts and "which section am I
       in?" for free, and a section whose entries are all permission-hidden
       drops out with its heading rather than leaving an orphan. Inline and
       immediately after the markup, so the menu is never painted flat first;
       if it fails the menu degrades to exactly what it was before. */
    (function () {
        var sidebar = document.getElementById('sidebar');
        var list = sidebar && sidebar.querySelector('ul.nav');
        if (!list || !list.querySelector('.sidebar-section')) return;

        var groups = [];
        var current = { head: null, items: [] };
        Array.prototype.forEach.call(list.children, function (el) {
            if (el.classList.contains('sidebar-section')) {
                groups.push(current);
                current = { head: el, items: [] };
            } else {
                current.items.push(el);
            }
        });
        groups.push(current);

        list.innerHTML = '';
        groups.forEach(function (group, n) {
            if (!group.items.length) return;
            var block = document.createElement('li');
            block.className = 'sidebar-sec' + (group.head ? '' : ' sidebar-sec--plain');
            block.setAttribute('data-sec',
                group.head ? (group.head.getAttribute('data-sec') || '') : 'general');

            var items = document.createElement('ul');
            items.className = 'nav flex-column sidebar-sec-items';
            items.id = 'sidebarSec' + n;
            group.items.forEach(function (item) { items.appendChild(item); });

            if (group.head) {
                var head = document.createElement('button');
                head.type = 'button';
                head.className = 'sidebar-sec-h';
                head.setAttribute('aria-controls', items.id);
                head.innerHTML = '<span class="sec-t"></span>'
                               + '<span class="sec-count"></span>'
                               + '<i class="bi bi-chevron-down sec-chev"></i>';
                head.querySelector('.sec-t').textContent = group.head.textContent.trim();
                head.querySelector('.sec-count').textContent = group.items.length;
                block.appendChild(head);
            }
            block.appendChild(items);
            list.appendChild(block);
        });

        /* Which sections stay open is a reading preference, so it lives in the
           browser rather than on the account. The admin sets the starting
           point in Settings; what a person toggles themselves wins over it
           from then on. The stored choices carry the mode they were made
           against, so changing that setting takes effect for everyone rather
           than only for people who had never touched the menu - otherwise the
           setting would appear to do nothing for exactly the users who use the
           menu most. An unrecognised or older stored shape simply falls back
           to the mode, which is also how the pre-settings format retires. */
        var KEY = 'vo_sidebar_sections';
        var MODE = <?= json_encode(sidebarDefaultState()) ?>;
        var saved = {};
        try {
            var stored = JSON.parse(localStorage.getItem(KEY) || 'null');
            if (stored && stored.mode === MODE && stored.open) { saved = stored.open; }
        } catch (e) {}

        function persist() {
            try {
                localStorage.setItem(KEY, JSON.stringify({ mode: MODE, open: saved }));
            } catch (e) {}
        }

        Array.prototype.forEach.call(sidebar.querySelectorAll('.sidebar-sec'), function (block) {
            var head = block.querySelector('.sidebar-sec-h');
            if (!head) return;
            var key = block.getAttribute('data-sec');
            var here = !!block.querySelector('.nav-link.active');
            var open;

            block.classList.toggle('is-here', here);

            if (saved[key] === 1) {
                open = true;
            } else if (saved[key] === 0) {
                open = false;
            } else if (MODE === 'expanded') {
                open = true;
            } else if (MODE === 'collapsed') {
                open = false;
            } else {
                open = here;
            }

            block.classList.toggle('collapsed', !open);
            head.setAttribute('aria-expanded', open ? 'true' : 'false');

            head.addEventListener('click', function () {
                var nowOpen = !block.classList.toggle('collapsed');
                head.setAttribute('aria-expanded', nowOpen ? 'true' : 'false');
                saved[key] = nowOpen ? 1 : 0;
                persist();
            });
        });
    })();
    </script>
    <!-- Main Content -->
    <div class="main-content">
        <!-- Top Navbar -->
        <nav class="top-navbar d-flex align-items-center">
            <button class="btn btn-link sidebar-toggle p-0 me-2" onclick="toggleSidebar()">
                <i class="bi bi-list fs-4"></i>
            </button>
            <a href="dashboard.php" class="d-lg-none d-flex align-items-center text-decoration-none me-auto" style="gap:0.4rem;min-width:0;">
                <?php if (!empty($appLogo) && file_exists(__DIR__ . '/../uploads/logos/' . $appLogo)): ?>
                    <img src="uploads/logos/<?= h($appLogo) ?>" alt="" style="height:28px;width:auto;border-radius:6px;flex-shrink:0;">
                <?php else: ?>
                    <i class="bi bi-heart-pulse flex-shrink-0" style="font-size:1.3rem;color:var(--accent-color);"></i>
                <?php endif; ?>
                <span class="fw-bold text-truncate" style="font-size:0.95rem;color:#1e293b;"><?= h($appName) ?></span>
            </a>
            <div class="d-none d-lg-block me-auto"></div>
            
            <div class="d-flex align-items-center flex-shrink-0">
                <!-- Notification Bell -->
                <div class="dropdown me-3">
                    <a class="btn btn-link text-dark position-relative p-1" href="notifications.php" id="notifBell"
                       data-bs-toggle="dropdown" aria-expanded="false" title="<?= h(t('gui.notifications')) ?>">
                        <i class="bi bi-bell fs-5"></i>
                        <?php if ($unreadNotifCount > 0): ?>
                            <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger notif-badge" style="font-size:0.65rem;">
                                <?= $unreadNotifCount > 99 ? '99+' : $unreadNotifCount ?>
                            </span>
                        <?php endif; ?>
                    </a>
                    <div class="dropdown-menu dropdown-menu-end shadow-lg" style="width:min(360px, 95vw); max-height:420px; overflow-y:auto; right:0; left:auto;">
                        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
                            <h6 class="mb-0"><i class="bi bi-bell me-1"></i><?= h(t('gui.notifications')) ?></h6>
                            <?php if ($unreadNotifCount > 0): ?>
                                <a href="notifications.php?action=mark_all_read" class="text-decoration-none small"><?= h(t('gui.mark_all_read')) ?></a>
                            <?php endif; ?>
                        </div>
                        <?php if (empty($latestNotifications)): ?>
                            <div class="text-center text-muted py-4">
                                <i class="bi bi-bell-slash fs-3 d-block mb-2"></i>
                                <?= h(t('gui.no_notifications')) ?>
                            </div>
                        <?php else: ?>
                            <?php foreach ($latestNotifications as $notif): ?>
                                <?php $targetUrl = notificationTargetUrl($notif); ?>
                                <a href="notifications.php?<?= $targetUrl !== null ? 'open' : 'mark' ?>=<?= (int)$notif['id'] ?>" class="dropdown-item py-2 px-3 border-bottom <?= empty($notif['read_at']) ? 'bg-light' : '' ?>" style="white-space:normal;">
                                    <div class="d-flex align-items-start">
                                        <div class="me-2 mt-1">
                                            <?php
                                            $iconClass = match($notif['type'] ?? 'info') {
                                                'success' => 'bi-check-circle-fill text-success',
                                                'warning' => 'bi-exclamation-triangle-fill text-warning',
                                                'danger', 'error' => 'bi-x-circle-fill text-danger',
                                                default => 'bi-info-circle-fill text-primary',
                                            };
                                            ?>
                                            <i class="bi <?= $iconClass ?>"></i>
                                        </div>
                                        <div class="flex-grow-1">
                                            <div class="fw-semibold small"><?= h($notif['title']) ?></div>
                                            <div class="text-muted small text-truncate" style="max-width:280px;"><?= h($notif['message']) ?></div>
                                            <div class="text-muted" style="font-size:0.7rem;"><?= formatDateTime($notif['created_at']) ?></div>
                                        </div>
                                        <?php if (empty($notif['read_at'])): ?>
                                            <span class="ms-1 mt-1"><i class="bi bi-circle-fill text-primary" style="font-size:0.5rem;"></i></span>
                                        <?php endif; ?>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                            <div class="text-center py-2">
                                <a href="notifications.php" class="text-decoration-none small"><?= h(t('gui.view_all')) ?></a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <div class="dropdown">
                    <button class="btn btn-link text-dark dropdown-toggle text-decoration-none" type="button" id="userDropdown" data-bs-toggle="dropdown" aria-expanded="false">
                        <?php if (!empty($currentUser['profile_photo']) && file_exists(__DIR__ . '/../uploads/avatars/' . $currentUser['profile_photo'])): ?>
                            <img src="<?= BASE_URL ?>/uploads/avatars/<?= h($currentUser['profile_photo']) ?>" class="rounded-circle me-1 flex-shrink-0" style="width:30px;height:30px;object-fit:cover;" alt="">
                        <?php else: ?>
                            <i class="bi bi-person-circle me-1 flex-shrink-0"></i>
                        <?php endif; ?>
                        <span class="user-name-text d-none d-sm-inline"><?= $currentUser ? guestNameHtml($currentUser['name'], (bool)($currentUser['is_external'] ?? false), $currentUser['home_team_name'] ?? null, $currentUser['home_team_color'] ?? null, $currentUser['guest_country_code'] ?? null) . k9BadgeHtml((int)($currentUser['id'] ?? 0), true) . captainBadgeHtml((int)($currentUser['id'] ?? 0), true) : h('Χρήστης') ?></span>
                        <span class="user-type-badge d-none d-md-inline"><?= volunteerTypeBadge($currentUser['volunteer_type'] ?? VTYPE_RESCUER) ?></span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="userDropdown" style="right: 0; left: auto;">
                        <?php if (!isMissionVisitor($currentUser)): ?>
                        <li><a class="dropdown-item" href="profile.php"><i class="bi bi-person me-2"></i><?= t('nav.my_profile') ?></a></li>
                        <li><a class="dropdown-item" href="mobile-app-setup.php"><i class="bi bi-android2 me-2"></i><?= h(t('gui.android_app')) ?></a></li>
                        <?php endif; ?>
                        <?php if (!isExternalGuest()): ?>
                        <li><a class="dropdown-item" href="my-participations.php"><i class="bi bi-list-check me-2"></i><?= h(t('gui.my_applications')) ?></a></li>
                        <?php if (!empty($currentUser['custom_role_id'])): ?>
                        <li><a class="dropdown-item" href="my-permissions.php"><i class="bi bi-shield-check me-2"></i><?= h(t('gui.my_permissions')) ?></a></li>
                        <?php endif; ?>
                        <?php if (getSetting('points_enabled', '1') === '1'): ?>
                        <li><a class="dropdown-item" href="my-points.php"><i class="bi bi-star me-2"></i><?= h(t('gui.my_points')) ?></a></li>
                        <?php endif; ?>
                        <li><a class="dropdown-item" href="notification-preferences.php"><i class="bi bi-bell me-2"></i><?= h(t('gui.notification_settings')) ?></a></li>
                        <li><a class="dropdown-item" href="complaint-form.php"><i class="bi bi-exclamation-triangle me-2"></i><?= h(t('gui.file_complaint')) ?></a></li>
                        <li><a class="dropdown-item" href="my-complaints.php"><i class="bi bi-chat-left-dots me-2"></i><?= h(t('gui.my_complaints')) ?></a></li>
                        <li><a class="dropdown-item" href="bug-report.php"><i class="bi bi-bug me-2"></i><?= h(t('gui.report_bug')) ?></a></li>
                        <li><a class="dropdown-item" href="my-bug-reports.php"><i class="bi bi-list-ul me-2"></i><?= h(t('gui.my_bugs')) ?></a></li>
                        <?php endif; ?>
                        <?php if ($festiveTheme): ?>
                        <li><button type="button" class="dropdown-item" id="fxToggle"><i class="bi bi-toggle-on me-2"></i><?= h(t('gui.festive_decor')) ?></button></li>
                        <?php endif; ?>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <form action="logout.php" method="post" class="d-inline"<?php if (isMissionVisitor($currentUser)): ?> onsubmit="return confirm(<?= h(json_encode(t('visitor.logout_confirm'))) ?>)"<?php endif; ?>>
                                <?= csrfField() ?>
                                <button type="submit" class="dropdown-item text-danger">
                                    <i class="bi bi-box-arrow-right me-2"></i><?= h(t('gui.logout')) ?>
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>
        </nav>
<?php if ($festiveTheme === 'lights'): ?>
        <div class="fx-lights" aria-hidden="true"></div>
<?php endif; ?>
        
        <!-- Page Content -->
        <div class="content-wrapper">
            <?php
            $fxWishYear = festiveWishYear($festiveTheme, $currentPage, new DateTimeImmutable());
            $fxWish = $fxWishYear ? '<div class="fx-wish">' . h(t('gui.festive_wish', ['year' => $fxWishYear])) . '</div>' : '';
            ?>
            <?php if ($currentPage !== 'war-room' && !empty($appLogo) && file_exists(__DIR__ . '/../uploads/logos/' . $appLogo)): ?>
                <div class="app-content-logo text-center mb-4<?= festiveBannerClass($festiveTheme, festiveBannerSetting()) ?><?= $fxWish !== '' ? ' fx-has-wish' : '' ?>" style="padding: 2rem 0;">
                    <img src="uploads/logos/<?= h($appLogo) ?>" alt="<?= h($appName) ?>" style="max-width: 200px; max-height: 150px; width: auto; height: auto; border-radius: 12px; box-shadow: 0 8px 16px rgba(0,0,0,0.15);">
                    <?= $fxWish ?>
                </div>
            <?php elseif ($fxWish !== ''): ?>
                <div class="text-center mb-3"><?= $fxWish ?></div>
            <?php endif; ?>
            <?php displayFlash(); ?>
