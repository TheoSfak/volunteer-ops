<?php
/**
 * VolunteerOps - Bootstrap file
 * Include this at the top of every page
 */

define('VOLUNTEEROPS', true);

// Load configuration
require_once __DIR__ . '/config.php';

// Load core includes
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/countries.php';
require_once __DIR__ . '/includes/functions-core.php';
require_once __DIR__ . '/includes/functions-warroom.php';
require_once __DIR__ . '/includes/functions-drones.php';
require_once __DIR__ . '/includes/functions-warroom-assistant.php';
require_once __DIR__ . '/includes/functions-vitals.php';
require_once __DIR__ . '/includes/functions-vitals-report.php';
require_once __DIR__ . '/includes/functions-triage.php';
require_once __DIR__ . '/includes/functions-command-post.php';
require_once __DIR__ . '/includes/functions-map-points.php';
require_once __DIR__ . '/includes/functions-baro.php';
require_once __DIR__ . '/includes/functions-mesh.php';
require_once __DIR__ . '/includes/functions-coverage-heat.php';
require_once __DIR__ . '/includes/functions-team-arcs.php';
require_once __DIR__ . '/includes/functions-scenario.php';
require_once __DIR__ . '/includes/functions-training-missions.php';
require_once __DIR__ . '/includes/functions-training-cases.php';
require_once __DIR__ . '/includes/functions-training-case-runs.php';
require_once __DIR__ . '/includes/functions-mission-teams.php';
require_once __DIR__ . '/includes/functions-locate-links.php';
require_once __DIR__ . '/includes/functions-board-links.php';
require_once __DIR__ . '/includes/functions-mobilization.php';
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/i18n.php';
require_once __DIR__ . '/includes/permissions.php';
require_once __DIR__ . '/includes/email.php';
require_once __DIR__ . '/includes/livekit.php';
// Provider client + config only. The heavier observer/digest layer
// (includes/ai-observer.php) is required by the three pages that use it, not
// on every request.
require_once __DIR__ . '/includes/ai.php';
require_once __DIR__ . '/includes/webpush.php';
require_once __DIR__ . '/includes/telegram.php';
require_once __DIR__ . '/includes/newsletter-functions.php';
require_once __DIR__ . '/includes/training-functions.php';
require_once __DIR__ . '/includes/achievements-functions.php';
// inventory-functions.php is loaded on-demand by inventory pages and branches.php only

// Migrations: only load the heavy 180KB file if schema needs updating.
// IMPORTANT: Update this number whenever you add a new migration!
define('LATEST_MIGRATION_VERSION', DB_SCHEMA_VERSION);
try {
    $__schemaVer = (int) dbFetchValue(
        "SELECT setting_value FROM settings WHERE setting_key = 'db_schema_version'"
    );
    if ($__schemaVer < LATEST_MIGRATION_VERSION) {
        require_once __DIR__ . '/includes/migrations.php';
    }
} catch (Exception $e) {
    // Fresh install or settings table missing — load migrations to bootstrap the DB
    require_once __DIR__ . '/includes/migrations.php';
}
unset($__schemaVer);
// Prevent PHP's default Session Garbage Collection from causing intermittent 5-7s pauses on shared hosting
ini_set('session.gc_probability', 0);
// Start session
initSession();

// Security headers — prevent clickjacking, MIME-sniffing, XSS
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
// microphone=(self), not the empty allowlist it used to be: Action Room live
// video publishes audio (with a mute button the volunteer controls), and an
// empty allowlist blocks getUserMedia's audio track outright — before any
// permission prompt, with an error that does not mention this header at all.
header('Permissions-Policy: camera=(self), microphone=(self), geolocation=(self)');

// LiveKit needs two origins added to connect-src: https for the pre-flight
// validate call and TURN, wss for the signalling socket. Derived from the
// configured URL rather than a hardcoded *.livekit.cloud wildcard, so moving
// to a self-hosted server later is a settings change and not a code change —
// and so an install with no live video widens nothing at all.
$livekitCsp = '';
$livekitHost = trim((string) getSetting('livekit_url', ''));
if ($livekitHost !== '') {
    // https:// as well as wss://: the LiveKit dashboard shows a wss:// URL, but
    // an admin pasting the https:// form used to leave this whole clause empty
    // — the host failed the check below as "https:" — and CSP then blocked
    // LiveKit outright. A typo in a settings field should not be a silent,
    // unexplainable connection failure.
    $livekitHost = explode('/', preg_replace('#^(wss?|https?)://#i', '', $livekitHost))[0];
    // Host-only, and only if it looks like one — never interpolate raw
    // settings text straight into a security header.
    if (preg_match('/^[A-Za-z0-9.-]+(:[0-9]+)?$/', $livekitHost)) {
        $livekitCsp = ' https://' . $livekitHost . ' wss://' . $livekitHost;
        // LiveKit Cloud does not keep you on the host you dialled: the client
        // fetches a region list and can fail over to a DIFFERENT hostname
        // (<project>.<region>.production.livekit.cloud). Under the exact-host
        // rule above, that failover is blocked by CSP — which looks like a
        // network problem on a flaky uplink, exactly when the failover is
        // needed most. Widened only for the known provider domain, so a
        // self-hosted host keeps the strict exact-host treatment.
        if (preg_match('/(^|\.)livekit\.cloud$/i', explode(':', $livekitHost)[0])) {
            $livekitCsp .= ' https://*.livekit.cloud wss://*.livekit.cloud';
        }
    }
}
// media-src carries `mediastream:` because WebKit — unlike Chrome — checks a
// <video>'s srcObject against this directive. Without it an iPhone renders a
// permanently black box for a live stream that is otherwise working perfectly,
// and the only trace is a securitypolicyviolation event nobody is watching.
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval' https://cdn.jsdelivr.net https://unpkg.com; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://unpkg.com https://fonts.googleapis.com; img-src 'self' data: https:; media-src 'self' blob: mediastream:; font-src 'self' https://cdn.jsdelivr.net https://fonts.gstatic.com; connect-src 'self' blob: https://cdn.jsdelivr.net https://unpkg.com https://*.push.services.mozilla.com https://fcm.googleapis.com https://updates.push.services.mozilla.com" . $livekitCsp . "; worker-src 'self' blob:");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// Maintenance mode — only admins can access
$__currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
$__maintenanceExcluded = ['login.php', 'logout.php', 'install.php', 'cron_daily.php', 'cron_shift_reminders.php', 'cron_task_reminders.php', 'cron_certificate_expiry.php', 'cron_citizen_cert_expiry.php', 'cron_shelf_expiry.php', 'cron_incomplete_missions.php', 'cron_osm_prewarm.php', 'cron_session_cleanup.php'];
if (getSetting('maintenance_mode', '0') && !in_array($__currentScript, $__maintenanceExcluded)) {
    if (isLoggedIn()) {
        $__mUser = getCurrentUser();
        if ($__mUser && $__mUser['role'] !== ROLE_SYSTEM_ADMIN) {
            setFlash('warning', 'Το σύστημα βρίσκεται σε συντήρηση. Παρακαλώ δοκιμάστε αργότερα.');
            logout();
            redirect('login.php');
        }
    } elseif ($__currentScript !== 'login.php') {
        setFlash('warning', 'Το σύστημα βρίσκεται σε συντήρηση. Παρακαλώ δοκιμάστε αργότερα.');
        redirect('login.php');
    }
}
unset($__currentScript, $__maintenanceExcluded);

// Role preview mode: handle exit request
if (isLoggedIn() && isset($_GET['exit_preview'])) {
    unset($_SESSION['preview_role_id']);
    redirect('roles.php');
}

// External/guest accounts (partner rescue teams, users.is_external): locked down
// to Action Room for their own approved mission(s) only. Everything outside this
// allow-list — including the app's own dashboard/leaderboard/training/etc. — redirects
// away. The AJAX/JSON endpoints below already carry their own per-mission auth checks
// (isApprovedParticipant / canManageWarRoom), so allow-listing them just lets those
// existing checks answer normally instead of this gate intercepting the request first.
//
// Built from WAR_ROOM_ACTION_SCRIPTS (includes/auth.php) plus a few guest-only
// pages below, rather than its own separately hand-maintained array — that's
// what this used to be, and mission-incident.php then mission-route.php each
// shipped to only one of the two lists, silently breaking guest access (or
// the guest's session timeout) until the gap was noticed and patched. A new
// War Room AJAX endpoint now only needs adding to WAR_ROOM_ACTION_SCRIPTS
// once to cover both behaviors — see that constant's docblock for the history.
if (isLoggedIn() && isExternalGuest()) {
    $__extUser = getCurrentUser();
    $__isMissionVisitor = isMissionVisitor($__extUser);

    // Mission Visitors (users.is_mission_visitor=1, a narrower sub-type of
    // is_external — see includes/auth.php) are scoped to exactly one OPEN
    // mission. Enforced read-time, right here, rather than hooked onto the
    // several places missions.status changes (close_mission, publish/cancel
    // in mission-view.php, quick-close in ops-dashboard.php) — a write-time
    // hook is exactly the "one call site forgets it" bug class this same
    // guest gate has already been bitten by twice (see the docblock above).
    // Every mission-visitor request passes through here anyway, so this
    // can't drift out of sync with a future close/cancel code path.
    if ($__isMissionVisitor) {
        $__vMissionId = (int) ($__extUser['mission_visitor_mission_id'] ?? 0);
        if (!missionVisitorMissionIsOpen($__vMissionId)) {
            dbExecute("UPDATE users SET deleted_at = NOW(), is_active = 0, updated_at = NOW() WHERE id = ?", [$__extUser['id']]);
            logAudit('soft_delete_user', 'users', $__extUser['id']);
            // logout() destroys the session (session_destroy()) before this
            // redirect happens, so a setFlash() here would be writing into a
            // session that's already gone — it would silently never reach
            // the next request. Pass the message via query param instead,
            // which survives the logout cleanly.
            logout();
            redirect('visitor-join.php?ended=1');
        }
    }

    $__extScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if ($__isMissionVisitor && $__extScript === 'visitor-join.php') {
        $__scanned = dbFetchValue("SELECT id FROM missions WHERE visitor_join_token = ? AND deleted_at IS NULL", [trim((string) get('token', ''))]);
        if (visitorScannedAnotherMission($__extScript, $__scanned ? (int) $__scanned : null, (int) ($__extUser['mission_visitor_mission_id'] ?? 0))) {
            $__again = 'visitor-join.php?token=' . urlencode(trim((string) get('token', '')));
            logout();
            redirect($__again);
        }
    }
    // Mission Visitors get a strictly narrower allow-list than a partner-org
    // guest: no profile.php (no profile page, by design), no missions.php
    // (they only ever have the one mission — nothing else to list), and no
    // mobile-token-issue.php/mobile-app-setup.php (that issues a long-lived
    // native-app bearer token — more standing access than a disposable,
    // unvetted, single-mission walk-up account should get).
    // mobile-token-check.php is on BOTH lists: it grants nothing, it only
    // says whether the token already on this phone is the logged-in user's
    // and revokes it when it belongs to somebody else — which matters just as
    // much when a visitor is handed a phone that was somebody's before.
    // WAR_ROOM_GUEST_PAGES / WAR_ROOM_PARTNER_GUEST_PAGES live in
    // includes/auth.php beside WAR_ROOM_ACTION_SCRIPTS (with the reasoning for
    // each entry) so tests/GuestAccessTest.php reads the same lists this does.
    $__extAllowed = $__isMissionVisitor
        ? array_merge(WAR_ROOM_ACTION_SCRIPTS, WAR_ROOM_GUEST_PAGES, ['logout.php', 'mobile-token-check.php'])
        : array_merge(WAR_ROOM_ACTION_SCRIPTS, WAR_ROOM_GUEST_PAGES, WAR_ROOM_PARTNER_GUEST_PAGES);
    if (!in_array($__extScript, $__extAllowed, true)) {
        if ($__isMissionVisitor) {
            redirect(!empty($__extUser['mission_visitor_mission_id'])
                ? ('war-room.php?id=' . (int) $__extUser['mission_visitor_mission_id'])
                : 'visitor-join.php');
        }
        // The live mission wins over the history: a partner team that was on
        // an earlier exercise has two missions on its account, and counting
        // all of them sent it to the list instead of into the operation.
        redirect(externalGuestLandingUrl(
            getExternalGuestMissionIds(getCurrentUserId()),
            getExternalGuestLiveMissionIds(getCurrentUserId())
        ));
    }
    unset($__extScript, $__extAllowed, $__extUser, $__isMissionVisitor);
}
