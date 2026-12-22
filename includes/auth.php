<?php
/**
 * VolunteerOps - Authentication Functions
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/**
 * Start secure session
 */
// The set of scripts that make up an active War Room (Action Room) session:
// war-room.php itself plus every AJAX/JSON endpoint it calls from a long-open
// tab. TWO independent things key off this one list — that's deliberate, not
// incidental — because keeping it as a single constant is what fixes a bug
// class this codebase already shipped twice: mission-route.php and then
// mission-incident.php were each added to only ONE of what used to be two
// separately hand-maintained arrays (this timeout exemption here, and
// bootstrap.php's external-guest allow-list), silently breaking the other
// behavior until someone noticed. Add a new War Room endpoint to THIS array
// once and both behaviors below follow automatically:
//   1. initSession() below exempts these scripts from the idle-timeout (see
//      the incident this fixed, described in the next comment block).
//   2. bootstrap.php's external-guest gate does
//      array_merge(WAR_ROOM_ACTION_SCRIPTS, [...guest-only pages...]) to
//      build the pages a partner-org guest account may navigate to.
//
// Action Room and everything it depends on (GPS ping, chat, dispatch, SOS,
// etc.) are exempt from the idle-timeout below. Real incident: a mobile
// phone's screen was kept on via the Keep Awake button the whole time, but the
// OS still throttled background JS/network activity (Android Doze-style
// battery optimization applies independently of a screen wake lock — the lock
// only stops the screen from sleeping, it does not exempt the tab from
// background throttling) for longer than session_timeout_minutes. The next
// request after execution resumed found last_activity stale, force-logged the
// volunteer out mid-mission, and GPS auto-ping silently started failing with
// no warning to anyone. As long as the PHP session itself is still valid, one
// of these pages never force-logs-out purely for elapsed time.
define('WAR_ROOM_ACTION_SCRIPTS', [
    'war-room.php', 'ping-location.php', 'volunteer-status.php',
    'mission-chat.php', 'mission-photo.php', 'mission-photo-view.php',
    'mission-dispatch.php',
    // training-case.php (a training case played from the dispatch card of a
    // drill, v3.505.0) is called from the same long-open Action Room tab by
    // every approved participant, partner-org guests and mission visitors
    // included, so it needs the same JSON-not-redirect treatment and the same
    // idle-timeout exemption as mission-dispatch.php above.
    'training-case.php',
    'mission-order.php', 'mission-sos.php',
    'mission-shortage.php', 'mission-history.php', 'mission-response-report.php',
    'mission-track.php', 'geocode-address.php', 'api-push-subscribe.php',
    // mission-incident.php (Action Room incident/casualty log, added alongside
    // mission-shortage.php/mission-route.php above) — same background-throttling
    // force-logout risk as every other War Room AJAX endpoint on this list.
    'mission-incident.php',
    // Route Orders (mission-route.php, shipped v3.124.0, well after this list
    // was first built) was missed entirely — every depart/arrive/complete/skip
    // tap hit the same background-throttling-triggered force-logout this list
    // exists to prevent everywhere else. Real report: a volunteer tapping
    // "Ξεκίνησε" got the exact "session expired, GPS stopped sending" banner
    // this comment already describes, repeatedly, on their phone.
    'mission-route.php',
    // api-war-room-layout.php (drag-and-drop card layout save) — same risk as
    // every other endpoint on this list: called from within a long-open
    // war-room.php tab, so it needs the same exemption. Not "mission-"
    // prefixed, but neither is api-push-subscribe.php above, already on this
    // list for the identical reason. Previously absent from bootstrap.php's
    // separate guest allow-list (a guest UI never renders the drag/reorder
    // controls, so this was never reachable for them in practice); now
    // included there too via the shared constant, which is safe regardless —
    // the endpoint enforces its own canManageAnyActionRoom() check no matter
    // how the request got routed to it.
    'api-war-room-layout.php',
    // mission-sector.php (search-area coverage tracking) — same background-
    // throttling force-logout risk as every other War Room AJAX endpoint
    // here, and this one matters especially given the multi-country drill
    // this feature was built for: partner-org guest accounts polling it
    // from the field need both this exemption and (via bootstrap.php's
    // $__extAllowed, which derives from this array) guest access itself.
    'mission-sector.php',
    // mission-restricted-area.php (hazard/danger-zone polygons + breach
    // ack/resolve) — same risk and same need for guest access as
    // mission-sector.php just above: its GET poll is read by every approved
    // participant (not just admins) so their own device can drive the
    // personalized full-screen breach alarm.
    'mission-restricted-area.php',
    // mission-sector-coverage.php (Verified Coverage — GPS ground-truth
    // grid-sample against sector polygons) — read-only, but still opened
    // from within a long-open war-room.php tab like every other endpoint on
    // this list, same background-throttling force-logout risk.
    'mission-sector-coverage.php',
    // «Δεν περνιέται εδώ» (SAR phase 5b): the sector screen's GET and POST.
    'mission-impassable-report.php',
    // war-room-keepalive.php — the ONE poll on this page that isn't gated on
    // `!document.hidden` (see its own docblock), so it's also the one whose
    // exemption matters most: a delayed ping landing right as the timeout
    // elapses must still refresh last_activity and return normally instead
    // of hitting the idle check itself and logging the session out.
    'war-room-keepalive.php',
    // mission-gps-error.php (v3.315.0, "why has this phone stopped reporting")
    // shipped without being added here, so a partner-org guest's report was
    // redirected by bootstrap.php's guest gate and lost without a trace —
    // and guests are the volunteers the command post knows least about.
    'mission-gps-error.php',
    // mission-triage.php (Μαζικό Συμβάν / mass-casualty triage) is tapped
    // from a phone in the middle of an incident, often after minutes with the
    // screen locked, and partner-org guests triage too. The handover page is
    // opened from the same tab by command.
    'mission-triage.php',
    'mission-triage-handover.php',
    // mission-decline.php («Δεν μπορώ» on an order, v3.334.0) is pressed from
    // the same phone, often after it sat locked, and partner-org guests get
    // orders too.
    'mission-decline.php',
    // mission-measure.php (the live map's «Απόσταση από εδώ / Έως εδώ»,
    // right-click or long-press) is used from the same long-open tab and the
    // same phones, partner-org guests included.
    'mission-measure.php',
    // mission-command-post.php (the Συντονιστικό on the live map, v3.346.0) is
    // moved from the same long-open tab, often from a tablet in the vehicle
    // the command post is in.
    'mission-command-post.php',
    // mission-map-points.php (imported reference points on the live map,
    // v3.361.0) is called from the same long-open tab: command's edits, and
    // every participant's refresh when the list changes.
    'mission-map-points.php',
    // mission-osm.php (the OpenStreetMap layer on the live map, v3.352.0) is
    // asked from the same long-open tab every time the map is moved, and
    // partner-org guests use the map like everyone else.
    'mission-osm.php',
    // The four below are called by the volunteer's own phone from inside the
    // open war-room.php tab and were on NEITHER list, so a partner-org guest
    // or a mission visitor (approved participants like anyone else, shown the
    // same buttons) got bootstrap.php's 302 to war-room.php instead of JSON:
    //   · mission-voice.php  — «Φωνητικό» push-to-talk; r.json() threw and the
    //     button said «η αποστολή απέτυχε» every single time. SOS was fine.
    //   · mission-live.php   — a volunteer accepting a live-video request.
    //   · vitals-ingest.php  — the heart-rate strap's session-authed uploads
    //     (its bearer branch has no session, so it never met the gate).
    //   · mobile-debug-log.php — the page's own diagnostic uploads, which are
    //     most wanted from exactly the guest phones nobody has tested.
    'mission-voice.php', 'mission-live.php', 'vitals-ingest.php', 'mobile-debug-log.php',
    // war-room-floor-baseline.php (the «Επίπεδο εδάφους» window of the barometer
    // floor, v3.426.0) is used from the same long-open tab; command staff only,
    // which the endpoint itself checks.
    'war-room-floor-baseline.php',
    // mesh-ingest.php (the LoRa gateway at the command post, v3.427.0) is called
    // from the same long-open tab, for hours, by the page that holds the radio
    // on its USB cable; command staff only, which the endpoint itself checks.
    'mesh-ingest.php',
    // mission-coverage-heat.php (the heat layer of the «Πίνακας» console look, v3.431.0)
    // is asked every half minute from the same long-open tab while the layer is on;
    // command staff only, which the endpoint itself checks.
    'mission-coverage-heat.php',
    // mission-team-equipment.php (which equipment a team carries - AED, a stretcher, ...
    // v3.488.0) is called from the same long-open tab: command staff for any team, but
    // also any member of a team for THEIR OWN team alone, and that member may well be a
    // partner-org guest or a mission visitor - the same two account types every other
    // self-service endpoint on this list already had to be added for.
    'mission-team-equipment.php',
    // mission-locate-link.php / mission-board-link.php (the «Σύνδεσμοι» share
    // links - a missing person's own-phone locate consent, and the read-only
    // «Οθόνη τοίχου» kiosk mirror - v3.499.0) are command-staff-only actions
    // called from the same long-open tab; the endpoints enforce
    // canManageActionRoom() themselves regardless of how they're reached.
    // locate.php and board-view.php (the PUBLIC pages the links open) are
    // deliberately NOT on this list: they're reached by an anonymous phone
    // with no session at all, not from an open war-room.php tab.
    'mission-locate-link.php', 'mission-board-link.php',
    // mission-par.php (automatic PAR / dead-man's switch, v3.501.0) is called
    // from the same long-open tab: command staff save the checkbox+interval,
    // but every Action Room participant (partner-org guests and mission
    // visitors included) presses «Είμαστε ΟΚ» on their own check-in — same
    // mixed shape as mission-team-equipment.php above, each action's own
    // permission enforced inside the endpoint.
    'mission-par.php',
]);

// Pages (not AJAX) a partner-org guest AND a mission visitor may open, on top
// of WAR_ROOM_ACTION_SCRIPTS. Kept apart from that constant on purpose: these
// are not called from a long-open tab, so they gain nothing from the idle-
// timeout exemption it also buys. bootstrap.php merges this into both guest
// lists, and tests/GuestAccessTest.php fails when a page the Action Room links
// to is on neither — the gap that hid the three below until a guest hit them.
define('WAR_ROOM_GUEST_PAGES', [
    // The header bell lists the guest's own notifications, and this is the only
    // script that marks one read. Off the list, the badge counted up forever and
    // every item in the dropdown bounced back to the Action Room unread.
    'notifications.php',
    // The «?» on the missing-person card, shown to every approved participant.
    'missing-person-guide.php',
    // Public team briefing sheet (token in the URL). The gate applies to anyone
    // logged in, so a guest who is a team leader and opens the link on the
    // phone they are signed in on was thrown back to the map.
    'briefing-view.php',
    // The page the shift's attendance QR opens. Off the list, a guest who
    // scanned it was thrown into the Action Room by bootstrap.php before the
    // page ran: nothing said their attendance was (or was not) recorded.
    'checkin.php',
]);

// Pages only a partner-org guest gets (a mission visitor's list is narrower by
// design — see bootstrap.php). Moved out of bootstrap.php so the test above can
// read the one list instead of a copy.
define('WAR_ROOM_PARTNER_GUEST_PAGES', [
    'missions.php', 'profile.php', 'logout.php',
    'mission-certificate-print.php', 'certificate-verify.php',
    'mission-guest-debrief.php', 'export-mission-activity.php', 'export-mission-chat.php',
    // mobile-token-issue.php — native Android app requests its
    // background-ping bearer token here, session-authed like everything
    // else on this list. Guest/partner-org volunteers are exactly who
    // field GPS reliability matters most for, so they need this too.
    // (mobile-ping-location.php itself is NOT on this list: it's
    // bearer-token-authed with no session at all, so isLoggedIn() is
    // false and the guest gate never runs for it.)
    'mobile-token-issue.php', 'mobile-app-setup.php', 'mobile-token-check.php',
]);

// The endpoints the Android app's background service calls with its bearer
// token ALONE (v3.420.3). The service runs in the same process as the app's
// WebView, and Capacitor gives its HttpURLConnection the WebView's cookie jar,
// so every one of these requests also carries the volunteer's logged-in session
// cookie. For an ordinary volunteer that is harmless. For a partner-org guest
// (users.is_external) it is not: bootstrap.php's guest gate sees a logged-in
// guest asking for a page outside their short allow-list and answers with a
// redirect to their landing page, which the service follows and reads as a
// 200 HTML page. The order-alert poll then died on «Value <!DOCTYPE … cannot
// be converted to JSONObject» (alert_poll_failed in the mobile debug log) and
// the positions it posted were never stored, so the Action Room showed the
// page's own pings («Το στίγμα στάλθηκε από τη σελίδα») and the screen-off phone
// was silent. The maintenance-mode gate does the same to any non-admin.
//
// Listed here ONLY the scripts that need no session at all. The ones that mix
// the two (mobile-token-check.php asks who the logged-in user is,
// mobile-debug-log.php and vitals-ingest.php take either) must keep it.
define('MOBILE_BEARER_ONLY_SCRIPTS', [
    'mobile-ping-location.php', 'mobile-alerts.php', 'mobile-order-ack.php', 'mobile-gps-error.php',
    // Fleet M4: a vehicle tracker (phone or dedicated hardware) authenticates
    // with its own vehicle-scoped bearer token, never a user session - same
    // v3.420.3 reason as the other four: a shared cookie jar must not make
    // this request "logged in" as whoever last used the browser/WebView.
    'vehicle-ping.php',
]);

/**
 * True for a request to one of MOBILE_BEARER_ONLY_SCRIPTS that carries a bearer
 * token: the session, and every gate that hangs off it, is then not started.
 */
function isBearerOnlyMobileRequest() {
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    if (!in_array($script, MOBILE_BEARER_ONLY_SCRIPTS, true)) {
        return false;
    }
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    return (bool) preg_match('/^Bearer\s+\S+$/', trim((string) $header));
}

function initSession() {
    if (isBearerOnlyMobileRequest()) {
        // No session_start(): no cookie is read, none is renewed or sent back,
        // no session row is written (the phone polls every 30 s), and
        // isLoggedIn() is false for the guest and maintenance gates.
        $_SESSION = [];
        return;
    }
    if (session_status() === PHP_SESSION_NONE) {
        $currentScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
        $isWarRoomExempt = in_array($currentScript, WAR_ROOM_ACTION_SCRIPTS, true);

        // Second layer of defense, independent of the app's own timeout check
        // below: PHP's own session garbage collector can delete a session
        // file server-side once it's gone untouched longer than
        // session.gc_maxlifetime (a php.ini default, often far shorter than
        // this app's own configurable timeout) — raise it generously, set
        // before session_start() so it actually takes effect for this session.
        //
        // Raised on EVERY request, not just the War Room ones it was first
        // added for. PHP's GC is probabilistic and runs inside whichever
        // request happens to trigger it, sweeping with THAT request's
        // gc_maxlifetime — so a dashboard.php hit landing on the 1-in-1000
        // roll swept with php.ini's value (1440s = 24 minutes, both locally
        // and on the live hosts) and deleted the session file of an Action
        // Room tab that had merely been backgrounded on a locked phone for
        // half an hour. Exactly the force-logout this ini_set exists to
        // prevent, arriving from a completely unrelated page, which is why
        // limiting it to the War Room scripts could never actually hold.
        // Nothing is weakened by the longer file life: idle is still enforced
        // below against $_SESSION['last_activity'], so a surviving file grants
        // no access it did not already have — it only stops the file being
        // deleted out from under a session the app still considers valid.
        ini_set('session.gc_maxlifetime', 86400); // 24 hours

        // Read the configured inactivity window BEFORE starting the session,
        // so the cookie's own lifetime just below can be driven by it too —
        // previously this was computed only AFTER session_set_cookie_params()
        // had already locked the cookie to the hardcoded SESSION_LIFETIME
        // (2 hours), so setting_value above 120 minutes in Settings was
        // silently capped: the browser discarded the cookie itself at the
        // 2-hour mark no matter what admins configured, regardless of
        // ongoing activity. Clamped to the same 5–1440 minute range
        // settings.php's own form advertises (min="5" max="1440"), matching
        // the equivalent clamp now enforced at save time — defense in depth
        // in case an older/manually-edited row still holds something outside it.
        $timeoutSeconds = SESSION_LIFETIME;
        try {
            $dbTimeout = dbFetchValue("SELECT setting_value FROM settings WHERE setting_key = 'session_timeout_minutes'");
            if ($dbTimeout !== null && $dbTimeout !== false && (int)$dbTimeout > 0) {
                $timeoutSeconds = max(300, min(86400, (int)$dbTimeout * 60));
            }
        } catch (Exception $e) {
            // DB not ready yet (install phase), use constant
        }

        // War Room pages get the same generous cookie lifetime as their
        // session.gc_maxlifetime override above (24h) rather than the
        // possibly much shorter configured value — otherwise a short
        // app-wide timeout would reintroduce, via the cookie itself
        // expiring client-side, the exact background-throttling force-
        // logout this whole exemption list exists to prevent (see the
        // WAR_ROOM_ACTION_SCRIPTS docblock above).
        $cookieLifetime = $isWarRoomExempt ? 86400 : $timeoutSeconds;

        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        session_set_cookie_params([
            'lifetime' => $cookieLifetime,
            'path'     => '/',
            'secure'   => $isSecure,
            'httponly'  => true,
            'samesite' => 'Lax',
        ]);
        session_name(SESSION_NAME);
        session_start();

        // «Να με θυμάσαι»: no signed-in session but a remember cookie — sign
        // the device back in before anything below looks at the session.
        if (empty($_SESSION['user_id']) && isset($_COOKIE[REMEMBER_COOKIE])) {
            restoreRememberedLogin();
        }

        // Stamped by every War Room script, read by every other one below.
        if ($isWarRoomExempt) {
            $_SESSION['war_room_at'] = time();
        }

        // A session that has been used for an operation within the last day is
        // treated as operational everywhere, not only on the War Room scripts
        // themselves. Both rules below key off this rather than off
        // $isWarRoomExempt, because the exemption is per-SCRIPT and the
        // session is shared by every tab — which is precisely how it kept
        // failing. Caught by a direct test of the fix above: with the cookie
        // now re-issued on every request, a single dashboard.php load in a
        // second tab rewrote the Action Room's 24h cookie back down to the
        // configured 2h, so opening the app's home page in another tab
        // silently re-armed the very logout this is meant to stop.
        $warRoomProtected = isset($_SESSION['war_room_at'])
            && (time() - $_SESSION['war_room_at']) < 86400;
        if ($warRoomProtected) {
            $cookieLifetime = 86400;
        }

        // Slide the cookie's expiry forward on every request.
        //
        // session_set_cookie_params() above only ever reaches the browser on
        // the request that CREATES the session id: PHP emits Set-Cookie there
        // and never again for an id that arrived in the request (verified
        // directly — three consecutive requests to the same script, only the
        // first carried the header). Every session in this app is minted by
        // session_regenerate_id(true) inside loginUser()/
        // establishMissionVisitorSession(), i.e. on login.php or
        // visitor-join.php — neither of which is War-Room-exempt. So the
        // cookie was always stamped with the configured inactivity window
        // (120 minutes by default) counted from the moment of login, and the
        // 86400 branch above was dead code that had never once applied to a
        // real session.
        //
        // The effect in the field: exactly two hours after logging in, no
        // matter how continuously the app was being used, the BROWSER itself
        // discarded the cookie and the next request arrived anonymous. In the
        // Action Room that surfaces as the red "session expired — GPS ping
        // stopped sending" banner mid-operation; everywhere else it is a
        // sudden bounce to the login page. That is the "random logouts"
        // volunteers have been reporting.
        //
        // Re-issuing it here makes the window sliding instead of fixed, and
        // makes the War Room's 24h exemption real for the first time. Safe to
        // do unconditionally: the idle rule itself is still enforced below
        // against $_SESSION['last_activity'], server-side, where a browser
        // cannot argue with it. logout() sets its own deletion cookie later
        // in the same response and a browser applies Set-Cookie headers in
        // order, so the last one for this name — the deletion — still wins.
        if (isset($_COOKIE[SESSION_NAME]) && !headers_sent()) {
            setcookie(SESSION_NAME, session_id(), [
                'expires'  => time() + $cookieLifetime,
                'path'     => '/',
                'secure'   => $isSecure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        // $warRoomProtected (computed above, right after session_start) also
        // governs the idle timeout: a session used for an operation is not
        // idle-timed-out, no matter which page the next request comes from.
        //
        // The exemption on the line below is per-SCRIPT, and that was never
        // enough, because logout() destroys the one session every tab shares.
        // The failure documented in includes/inactivity-timeout.php is real
        // and was reported from live testing: Action Room open on a phone, a
        // second tab (or the app's own dashboard) idle in the background, the
        // phone locked in a pocket so every timer on the page is frozen by
        // Android's battery throttling — then the screen comes back on, the
        // idle tab's request lands first, finds last_activity stale and kills
        // the session out from under the Action Room, which was exempt and
        // still open. The volunteer is logged out mid-mission by a page they
        // were not even looking at.
        //
        // 86400 deliberately matches the cookie lifetime and gc_maxlifetime
        // the War Room already gets above, so all three say the same thing:
        // once someone is in an operation, this app keeps them signed in for
        // the day. Ordinary sessions that never touched the Action Room are
        // unaffected and still expire on the configured schedule.
        //
        // A remembered device is not idle-timed-out either: logging it out
        // would only send it to login.php to be signed straight back in. The
        // token is re-checked here (only when the idle rule would fire, so it
        // costs one query per timeout, not per request) so a device forgotten
        // by a password change elsewhere does NOT keep its session forever.
        if (!$isWarRoomExempt && !$warRoomProtected && isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeoutSeconds
            && !rememberedDeviceStillValid()) {
            logout();
            session_start();
            rememberLoginReturnTo();
            setFlash('warning', 'Η συνεδρία σας έληξε. Παρακαλώ συνδεθείτε ξανά.');
            redirect('login.php');
        }
        $_SESSION['last_activity'] = time();
    }
}

/**
 * Check if user is logged in
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

/**
 * Get current user data
 */
function getCurrentUser() {
    if (!isLoggedIn()) {
        return null;
    }
    
    static $user = null;
    if ($user === null) {
        $user = dbFetchOne(
            "SELECT u.*, COALESCE(vt.name, mvt.label) AS home_team_name, COALESCE(vt.color, mvt.color) AS home_team_color
             FROM users u
             LEFT JOIN volunteer_teams vt ON vt.id = u.volunteer_team_id
             LEFT JOIN mission_visitor_tags mvt ON mvt.id = u.mission_visitor_tag_id
             WHERE u.id = ? AND u.is_active = 1",
            [$_SESSION['user_id']]
        );
    }
    return $user;
}

/**
 * Get current user ID
 */
function getCurrentUserId() {
    return $_SESSION['user_id'] ?? null;
}

/**
 * Require authentication - redirect to login if not logged in
 */
function requireLogin() {
    if (!isLoggedIn()) {
        rememberLoginReturnTo();
        setFlash('error', 'Παρακαλώ συνδεθείτε για να συνεχίσετε.');
        redirect('login.php');
    }
    
    // Check if user still exists and is active
    $user = getCurrentUser();
    if (!$user) {
        logout();
        setFlash('error', 'Η συνεδρία σας έληξε. Παρακαλώ συνδεθείτε ξανά.');
        redirect('login.php');
    }
}

/**
 * Where a signed-out visitor was headed, so login.php can send them on to it
 * rather than to the dashboard. Every link the app emails out (a completed
 * mission's debrief, a mission reminder, ...) is opened as often as not in a
 * browser that is not signed in — a phone's mail app above all — and without
 * this the person logged in and landed on the dashboard, the page they were
 * sent to simply lost. That is how "the button in the email goes nowhere".
 *
 * Only a page the person themselves navigated to is kept: a background
 * fetch() or poll that finds the session gone must not become where the next
 * login lands. Stored as an app-relative path and checked again on the way
 * out by safeLoginReturnTo(), so it can never point off-site.
 */
function rememberLoginReturnTo(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        return;
    }
    $fetchDest = $_SERVER['HTTP_SEC_FETCH_DEST'] ?? '';
    $isPageLoad = $fetchDest !== ''
        ? $fetchDest === 'document'
        : stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'text/html') !== false;
    if (!$isPageLoad) {
        return;
    }

    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $basePath = rtrim((string) parse_url(BASE_URL, PHP_URL_PATH), '/');
    if ($basePath !== '') {
        if (strpos($uri, $basePath . '/') !== 0) {
            return;
        }
        $uri = substr($uri, strlen($basePath));
    }
    $target = safeLoginReturnTo(ltrim($uri, '/'));
    if ($target !== null) {
        $_SESSION['login_return_to'] = $target;
    }
}

/**
 * The stored destination, removed as it is read so it is used exactly once;
 * null when there is none or it no longer passes the check.
 */
function takeLoginReturnTo(): ?string {
    $target = $_SESSION['login_return_to'] ?? null;
    unset($_SESSION['login_return_to']);
    return is_string($target) ? safeLoginReturnTo($target) : null;
}

/**
 * An app-relative "page.php" or "dir/page.php?query" and nothing else: no
 * scheme, no leading or doubled slash, no "..", no whitespace (so no header
 * injection), no fragment. Pages that end or restart a session are refused,
 * or logging in would send someone straight back out.
 */
function safeLoginReturnTo(string $path): ?string {
    if ($path === '' || strlen($path) > 1000) {
        return null;
    }
    if (!preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*\.php(?:\?[^\s#\\\\]*)?$~D', $path)) {
        return null;
    }
    $script = strtolower(basename((string) parse_url($path, PHP_URL_PATH)));
    if (in_array($script, ['login.php', 'logout.php', 'register.php', 'visitor-join.php', 'index.php'], true)) {
        return null;
    }
    return $path;
}

/**
 * Require specific role(s)
 */
function requireRole($roles) {
    requireLogin();
    
    if (!is_array($roles)) {
        $roles = [$roles];
    }
    
    $user = getCurrentUser();
    if (!in_array($user['role'], $roles)) {
        setFlash('error', 'Δεν έχετε δικαίωμα πρόσβασης σε αυτή τη σελίδα.');
        redirect('dashboard.php');
    }
}

/**
 * Check if current system admin is in role preview mode.
 */
function isPreviewMode(): bool {
    if (empty($_SESSION['preview_role_id'])) return false;
    $user = getCurrentUser();
    return $user && $user['role'] === ROLE_SYSTEM_ADMIN;
}

/**
 * Get the role being previewed (null if not in preview mode or role deleted).
 */
function getPreviewRole(): ?array {
    if (!isPreviewMode()) return null;
    static $cache = null;
    if ($cache === null) {
        $cache = dbFetchOne("SELECT * FROM custom_roles WHERE id = ?", [(int)$_SESSION['preview_role_id']]) ?: false;
    }
    return $cache ?: null;
}

/**
 * Check if current user is admin.
 * Returns false during role preview so the UI renders as the previewed role.
 */
function isAdmin() {
    if (isPreviewMode()) return false;
    $user = getCurrentUser();
    if (!$user) return false;
    if (in_array($user['role'], [ROLE_SYSTEM_ADMIN, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN])) return true;
    return !empty($user['custom_role_id']);
}

/**
 * Check if current user is system admin.
 * Returns false during role preview so the sidebar renders as the previewed role.
 */
function isSystemAdmin() {
    if (isPreviewMode()) return false;
    $user = getCurrentUser();
    return $user && $user['role'] === ROLE_SYSTEM_ADMIN;
}

/**
 * Partner/guest rescue-team account — locked down to Action Room
 * for the mission(s) an admin has approved them on, nothing else.
 */
function isExternalGuest() {
    $user = getCurrentUser();
    return $user && !empty($user['is_external']);
}

/**
 * Walk-up, single-mission Action Room visitor (police/citizen/etc. who
 * self-registered via a QR link) — a narrower sub-type of isExternalGuest(),
 * always is_external=1 AND is_mission_visitor=1. See mission_visitor_tag_id /
 * mission_visitor_mission_id on users, and visitor-join.php.
 */
function isMissionVisitor($user = null) {
    if ($user === null) $user = getCurrentUser();
    return $user && !empty($user['is_mission_visitor']);
}

/**
 * Check if user has specific role
 */
function hasRole($role) {
    $user = getCurrentUser();
    return $user && $user['role'] === $role;
}

/**
 * Login user — with DB-backed brute-force protection (5 attempts / 15 minutes per IP)
 * and session fixation prevention.
 */
function login($email, $password) {
    $ip  = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    // --- DB-backed rate limiting (survives session reset) ---
    $recentFails = (int) dbFetchValue(
        "SELECT COUNT(*) FROM audit_logs 
         WHERE action = 'login_failed' AND ip_address = ? AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)",
        [$ip]
    );

    if ($recentFails >= 5) {
        return [
            'success' => false,
            'message' => "Πολλές αποτυχημένες συνδέσεις. Παρακαλώ περιμένετε 15 λεπτά και δοκιμάστε ξανά.",
        ];
    }

    // --- Lookup user ---
    $user = dbFetchOne("SELECT * FROM users WHERE email = ?", [$email]);

    if (!$user || !password_verify($password, $user['password'])) {
        // Log failed attempt to DB with IP
        logAudit('login_failed', 'users', 0, null, ['ip' => $ip, 'email' => $email]);
        return ['success' => false, 'message' => 'Λάθος email ή κωδικός.'];
    }

    // Mission Visitors never get a real email/password (synthetic values
    // generated by visitor-join.php, never shown to them) — this branch is
    // defense in depth, not the normal path in. They can only ever get a
    // session via establishMissionVisitorSession() below.
    if (!empty($user['is_mission_visitor'])) {
        return ['success' => false, 'message' => 'Αυτός ο λογαριασμός δεν συνδέεται με email/κωδικό.'];
    }

    // Check email verification (skip for admins created by system)
    if (empty($user['email_verified_at']) && ($user['approval_status'] ?? 'APPROVED') !== 'APPROVED') {
        return ['success' => false, 'message' => 'Παρακαλώ επιβεβαιώστε πρώτα την ηλεκτρονική σας διεύθυνση. Ελέγξτε τα εισερχόμενά σας.'];
    }

    // Check approval status
    $approvalStatus = $user['approval_status'] ?? 'APPROVED';
    if ($approvalStatus === 'PENDING') {
        return ['success' => false, 'message' => 'Η εγγραφή σας είναι σε αναμονή έγκρισης από τον διαχειριστή. Θα ειδοποιηθείτε μόλις εγκριθεί.'];
    }
    if ($approvalStatus === 'REJECTED') {
        return ['success' => false, 'message' => 'Η αίτηση εγγραφής σας έχει απορριφθεί. Επικοινωνήστε με τον διαχειριστή για περισσότερες πληροφορίες.'];
    }

    if (!$user['is_active']) {
        return ['success' => false, 'message' => 'Ο λογαριασμός σας είναι απενεργοποιημένος.'];
    }

    // --- Success: regenerate session, set data ---
    startAuthenticatedSession($user);

    // Log action
    logAudit('login', 'users', $user['id'], null, ['ip' => $ip]);

    return ['success' => true, 'user' => $user];
}

/**
 * The session-establishing half of login(), shared with
 * restoreRememberedLogin() so a remembered device ends up with exactly the
 * session a typed password would have given it.
 */
function startAuthenticatedSession(array $user): void {
    // Prevent session fixation: bind the session to the new authenticated user
    session_regenerate_id(true);
    // Regenerate CSRF token for the new session
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $_SESSION['user_id']    = $user['id'];
    $_SESSION['user_name']  = $user['name'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_role']  = $user['role'];
    $_SESSION['login_time'] = time();

    // Update last login
    dbExecute("UPDATE users SET updated_at = NOW() WHERE id = ?", [$user['id']]);
}

// ─── «Να με θυμάσαι» ─────────────────────────────────────────────────────
//
// A ticked box on login.php stores a long-lived cookie, selector:validator.
// The selector finds the row in user_remember_tokens; the validator is the
// secret, and only its SHA-256 is stored, so a copy of the table cannot be
// turned back into a working cookie. The password itself is never stored
// anywhere — filling it in is the browser's password manager's job (login.php
// marks the fields up so it offers to).
//
// When the session is gone (idle timeout, browser closed, cookie expired),
// initSession() calls restoreRememberedLogin() and the device is signed back
// in with the same checks login() applies. A remembered session is also not
// idle-timed-out, because doing so would only bounce the user to login.php
// to be signed straight back in.
//
// Forgotten by: logout() on this device (every logout path, including the
// maintenance-mode one — otherwise a restore on login.php and a logout on the
// next page would redirect forever), a password change or reset (every
// device), a deactivated/unapproved account (checked on every restore), and
// remember_me_days = 0 in Settings (every restore refuses).
define('REMEMBER_COOKIE', 'vo_remember');
// The last email that signed in successfully on this device, so login.php can
// fill it in. Not a secret and grants nothing; kept across logouts on purpose.
define('LAST_EMAIL_COOKIE', 'vo_last_email');
// A mission visitor's phone is remembered too, so that leaving the Action Room
// by mistake does not mean scanning the QR again. The real limit is the mission
// itself (rememberedLoginAllowed()); this only bounds the cookie.
define('VISITOR_REMEMBER_DAYS', 30);

function rememberMeDays(): int {
    try {
        return max(0, min(365, (int) getSetting('remember_me_days', '30')));
    } catch (Throwable $e) {
        return 0;
    }
}

/** A visitor's return does not depend on the «Να με θυμάσαι» setting. */
function rememberDaysFor(bool $isMissionVisitor, int $settingDays): int {
    return $isMissionVisitor ? VISITOR_REMEMBER_DAYS : $settingDays;
}

/** The gates a remembered device must pass, on top of its cookie. Pure. */
function rememberedLoginAllowed(array $user, bool $visitorMissionOpen): bool {
    if (!$user['is_active'] || ($user['approval_status'] ?? 'APPROVED') !== 'APPROVED') {
        return false;
    }
    return empty($user['is_mission_visitor']) || $visitorMissionOpen;
}

/**
 * A signed-in visitor scanned the QR of a different mission: the guest gate
 * would send them back to the old one, so they must be signed out of it first.
 */
function visitorScannedAnotherMission(string $script, ?int $scannedMissionId, int $ownMissionId): bool {
    return $script === 'visitor-join.php' && $scannedMissionId !== null && $scannedMissionId !== $ownMissionId;
}

function setAuthCookie(string $name, string $value, int $expires): void {
    if (headers_sent()) {
        return;
    }
    setcookie($name, $value, [
        'expires'  => $expires,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

/** [selector, validator] from this request's cookie, or null if absent/malformed. */
function readRememberCookie(): ?array {
    $raw = $_COOKIE[REMEMBER_COOKIE] ?? '';
    if (!is_string($raw) || !preg_match('/^([a-f0-9]{24}):([a-f0-9]{64})$/', $raw, $m)) {
        return null;
    }
    return [$m[1], $m[2]];
}

function clearRememberCookie(): void {
    unset($_COOKIE[REMEMBER_COOKIE]);
    setAuthCookie(REMEMBER_COOKIE, '', time() - 42000);
}

function issueRememberToken(int $userId, ?int $days = null): void {
    $days = $days ?? rememberMeDays();
    if ($days <= 0) {
        return;
    }
    $selector  = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $expires   = time() + $days * 86400;
    try {
        // Housekeeping for this user only — cheap, and keeps the table from
        // collecting every expired device forever.
        dbExecute("DELETE FROM user_remember_tokens WHERE user_id = ? AND expires_at <= NOW()", [$userId]);
        dbInsert(
            "INSERT INTO user_remember_tokens (user_id, selector, validator_hash, user_agent, created_at, last_used_at, expires_at)
             VALUES (?, ?, ?, ?, NOW(), NOW(), FROM_UNIXTIME(?))",
            [$userId, $selector, hash('sha256', $validator), mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255), $expires]
        );
    } catch (Throwable $e) {
        // Table not there yet (migration pending) — a normal login still works.
        return;
    }
    setAuthCookie(REMEMBER_COOKIE, $selector . ':' . $validator, $expires);
    $_SESSION['remember_selector'] = $selector;
}

/**
 * Sign this device back in from its remember cookie. Returns true when a
 * session was established. Any cookie that does not check out is deleted, so
 * a bad one costs one lookup and never again.
 */
function restoreRememberedLogin(): bool {
    $parts = readRememberCookie();
    if (!$parts) {
        if (isset($_COOKIE[REMEMBER_COOKIE])) {
            clearRememberCookie();
        }
        return false;
    }
    [$selector, $validator] = $parts;

    try {
        $row = dbFetchOne(
            "SELECT t.id AS token_id, t.validator_hash, u.mission_visitor_mission_id,
                    u.id, u.name, u.email, u.role, u.is_active, u.approval_status, u.is_mission_visitor
               FROM user_remember_tokens t
               JOIN users u ON u.id = t.user_id
              WHERE t.selector = ? AND t.expires_at > NOW()",
            [$selector]
        );
    } catch (Throwable $e) {
        return false;
    }

    if (!$row || !hash_equals($row['validator_hash'], hash('sha256', $validator))) {
        clearRememberCookie();
        return false;
    }

    // The same gates login() applies to a typed password; for a visitor, also
    // that their mission is still open.
    $days = rememberDaysFor(!empty($row['is_mission_visitor']), rememberMeDays());
    $missionOpen = !empty($row['is_mission_visitor']) && missionVisitorMissionIsOpen((int) $row['mission_visitor_mission_id']);
    if ($days <= 0 || !rememberedLoginAllowed($row, $missionOpen)) {
        dbExecute("DELETE FROM user_remember_tokens WHERE id = ?", [$row['token_id']]);
        clearRememberCookie();
        return false;
    }
    // Maintenance mode lets admins in only — refuse without forgetting the
    // device, so it signs straight back in once maintenance is over.
    if (getSetting('maintenance_mode', '0') && !in_array($row['role'], [ROLE_SYSTEM_ADMIN, ROLE_DEPARTMENT_ADMIN, ROLE_BRANCH_ADMIN], true)) {
        return false;
    }

    startAuthenticatedSession($row);
    $_SESSION['remember_selector'] = $selector;

    // Sliding: every use buys the device another full period, so someone who
    // opens the app at least once a month is never asked for the password.
    $expires = time() + $days * 86400;
    dbExecute(
        "UPDATE user_remember_tokens SET last_used_at = NOW(), expires_at = FROM_UNIXTIME(?) WHERE id = ?",
        [$expires, $row['token_id']]
    );
    setAuthCookie(REMEMBER_COOKIE, $selector . ':' . $validator, $expires);

    logAudit('login_remembered', 'users', $row['id'], null, ['ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown']);
    return true;
}

/** Is this session's remembered device still valid (not revoked or expired)? */
function rememberedDeviceStillValid(): bool {
    $selector = $_SESSION['remember_selector'] ?? '';
    if ($selector === '' || rememberDaysFor((bool) isMissionVisitor(), rememberMeDays()) <= 0) {
        return false;
    }
    try {
        return (bool) dbFetchValue(
            "SELECT COUNT(*) FROM user_remember_tokens WHERE selector = ? AND user_id = ? AND expires_at > NOW()",
            [$selector, $_SESSION['user_id'] ?? 0]
        );
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Forget every remembered device of a user — after a password change or
 * reset, so a stolen phone's cookie stops working the moment the password is
 * changed. $exceptSelector keeps the device the change was made from.
 */
function revokeRememberTokens(int $userId, ?string $exceptSelector = null): void {
    try {
        if ($exceptSelector) {
            dbExecute("DELETE FROM user_remember_tokens WHERE user_id = ? AND selector <> ?", [$userId, $exceptSelector]);
        } else {
            dbExecute("DELETE FROM user_remember_tokens WHERE user_id = ?", [$userId]);
        }
    } catch (Throwable $e) {
        // Table not there yet — nothing to revoke.
    }
}

/** Fill the login form's email next time; called on a successful login. */
function rememberLoginEmail(string $email): void {
    setAuthCookie(LAST_EMAIL_COOKIE, $email, time() + 365 * 86400);
}

/** The email to pre-fill on login.php, or '' if none/invalid. */
function lastLoginEmail(): string {
    $email = $_COOKIE[LAST_EMAIL_COOKIE] ?? '';
    return (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL)) ? $email : '';
}

/**
 * Establish a session for a Mission Visitor (visitor-join.php's
 * register/resume actions) — same session-fixation-safe block as login(),
 * minus the password/rate-limit/approval checks that don't apply to a
 * walk-up, phone-only, single-mission account.
 */
function establishMissionVisitorSession(int $userId, string $name, string $email): void {
    session_regenerate_id(true);
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    $_SESSION['user_id']    = $userId;
    $_SESSION['user_name']  = $name;
    $_SESSION['user_email'] = $email;
    $_SESSION['user_role']  = ROLE_VOLUNTEER;
    $_SESSION['login_time'] = time();

    dbExecute("UPDATE users SET updated_at = NOW() WHERE id = ?", [$userId]);
    issueRememberToken($userId, VISITOR_REMEMBER_DAYS);
}

/**
 * Logout user
 */
function logout() {
    if (isLoggedIn()) {
        logAudit('logout', 'users', $_SESSION['user_id']);
    }

    // Forget this device, not the user's other ones. Both sources, because a
    // session restored from the cookie and one that just set it may each hold
    // only one of them.
    $selector = $_SESSION['remember_selector'] ?? (readRememberCookie()[0] ?? null);
    if ($selector) {
        try {
            dbExecute("DELETE FROM user_remember_tokens WHERE selector = ?", [$selector]);
        } catch (Throwable $e) {}
    }
    if (isset($_COOKIE[REMEMBER_COOKIE])) {
        clearRememberCookie();
    }

    $_SESSION = [];
    
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    
    session_destroy();
}

/**
 * Register new user
 */
function registerUser($data) {
    // Check if email exists
    $exists = dbFetchValue("SELECT COUNT(*) FROM users WHERE email = ?", [$data['email']]);
    if ($exists) {
        return ['success' => false, 'message' => 'Αυτό το email χρησιμοποιείται ήδη.'];
    }
    
    // Hash password
    $hashedPassword = password_hash($data['password'], PASSWORD_DEFAULT);
    $verificationToken = bin2hex(random_bytes(32));
    
    // Determine approval status based on system setting
    $requireApproval = getSetting('require_approval', '0');
    $approvalStatus = $requireApproval ? 'PENDING' : 'APPROVED';
    $isActive = $requireApproval ? 0 : 1;
    
    // Insert user
    $userId = dbInsert(
        "INSERT INTO users (name, email, password, phone, role, department_id, is_active, approval_status, email_verification_token, created_at, updated_at) 
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())",
        [
            $data['name'],
            $data['email'],
            $hashedPassword,
            $data['phone'] ?? null,
            ROLE_VOLUNTEER,
            $data['department_id'] ?? null,
            $isActive,
            $approvalStatus,
            $verificationToken
        ]
    );
    
    if ($userId) {
        // Create volunteer profile
        dbInsert(
            "INSERT INTO volunteer_profiles (user_id, created_at, updated_at) VALUES (?, NOW(), NOW())",
            [$userId]
        );
        
        logAudit('register', 'users', $userId);
        
        // Build verification URL
        $appName = getSetting('app_name', 'VolunteerOps');
        $proto   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host    = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $path    = dirname($_SERVER['SCRIPT_NAME'] ?? '/volunteerops');
        $baseUrl = getSetting('app_url', $proto . '://' . $host . rtrim($path, '/'));
        $verifyUrl = rtrim($baseUrl, '/') . '/verify-email.php?token=' . $verificationToken;
        
        // Send verification email
        $subject = 'Επιβεβαίωση Email - ' . $appName;
        $body = '
<div style="font-family:Arial,sans-serif;max-width:600px;margin:0 auto;padding:20px">
  <h2 style="color:#2c3e50">Καλωσήρθατε στο ' . htmlspecialchars($appName) . '!</h2>
  <p>Γεια σας <strong>' . htmlspecialchars($data['name']) . '</strong>,</p>
  <p>Ευχαριστούμε για την εγγραφή σας. Παρακαλώ επιβεβαιώστε την ηλεκτρονική σας διεύθυνση κάνοντας κλικ στον παρακάτω σύνδεσμο:</p>
  <p style="text-align:center;margin:2rem 0">
    <a href="' . $verifyUrl . '" style="background:#27ae60;color:white;padding:14px 32px;text-decoration:none;border-radius:6px;display:inline-block;font-size:16px">
      ✉ Επιβεβαίωση Email
    </a>
  </p>
  <p>Ή αντιγράψτε αυτό το link στον browser σας:<br><small style="color:#666">' . $verifyUrl . '</small></p>
  <hr style="border:1px solid #eee;margin:1.5rem 0">
  <p style="color:#888;font-size:13px">Αν δεν ζητήσατε εγγραφή στο ' . htmlspecialchars($appName) . ', αγνοήστε αυτό το email.</p>
</div>';
        
        sendEmail($data['email'], $subject, $body);
        
        return ['success' => true, 'user_id' => $userId];
    }
    
    return ['success' => false, 'message' => 'Σφάλμα κατά την εγγραφή.'];
}

/**
 * Validate password strength
 * Returns error message string or null if valid
 */
function validatePasswordStrength(string $password): ?string {
    if (strlen($password) < 8) {
        return 'Ο κωδικός πρέπει να έχει τουλάχιστον 8 χαρακτήρες.';
    }
    if (!preg_match('/[A-Z]/', $password)) {
        return 'Ο κωδικός πρέπει να περιέχει τουλάχιστον ένα κεφαλαίο γράμμα.';
    }
    if (!preg_match('/[a-z]/', $password)) {
        return 'Ο κωδικός πρέπει να περιέχει τουλάχιστον ένα πεζό γράμμα.';
    }
    if (!preg_match('/[0-9]/', $password)) {
        return 'Ο κωδικός πρέπει να περιέχει τουλάχιστον ένα ψηφίο.';
    }
    return null;
}

/**
 * Update user password
 */
function updatePassword($userId, $currentPassword, $newPassword) {
    $user = dbFetchOne("SELECT password FROM users WHERE id = ?", [$userId]);
    
    if (!$user || !password_verify($currentPassword, $user['password'])) {
        return ['success' => false, 'message' => 'Ο τρέχων κωδικός είναι λάθος.'];
    }
    
    // Enforce password strength
    $pwError = validatePasswordStrength($newPassword);
    if ($pwError) {
        return ['success' => false, 'message' => $pwError];
    }
    
    $hashed = password_hash($newPassword, PASSWORD_DEFAULT);
    dbExecute("UPDATE users SET password = ?, updated_at = NOW() WHERE id = ?", [$hashed, $userId]);

    // Every other remembered device must type the new password; the one the
    // change was made from stays remembered.
    $keep = ((int) ($_SESSION['user_id'] ?? 0) === (int) $userId) ? ($_SESSION['remember_selector'] ?? null) : null;
    revokeRememberTokens((int) $userId, $keep);

    logAudit('password_change', 'users', $userId);
    
    return ['success' => true];
}

/**
 * Check if the current user has permission to access a page/section.
 *
 * Rules:
 *  - SYSTEM_ADMIN → always true (full access)
 *  - Any user with no custom_role_id → false (plain volunteer, no elevated access)
 *  - User with custom_role_id → check custom_role_permissions table
 *
 * Pages restricted to SYSTEM_ADMIN only (audit, settings, branches, etc.)
 * never call this function — they use requireRole([ROLE_SYSTEM_ADMIN]) directly.
 */
function hasPagePermission(string $slug): bool {
    $user = getCurrentUser();
    if (!$user) return false;

    // Normal mode: SYSTEM_ADMIN can access everything (bypass skipped during preview)
    if (!isPreviewMode() && $user['role'] === ROLE_SYSTEM_ADMIN) return true;

    // Determine which role ID to load permissions from
    if (isPreviewMode()) {
        $roleId = (int) $_SESSION['preview_role_id'];
    } else {
        if (empty($user['custom_role_id'])) return false;
        $roleId = (int) $user['custom_role_id'];
    }

    static $permCache = [];
    if (!isset($permCache[$roleId])) {
        try {
            $rows = dbFetchAll(
                "SELECT page_slug FROM custom_role_permissions WHERE role_id = ?",
                [$roleId]
            );
            $permCache[$roleId] = array_column($rows, 'page_slug');
        } catch (Exception $e) {
            $permCache[$roleId] = [];
        }
    }

    // Direct grant
    if (in_array($slug, $permCache[$roleId], true)) return true;

    // Implication rules: manage → implies view
    $implications = [
        'missions_view'   => ['missions_manage'],
        'complaints_view' => ['complaints_manage'],
        'training_view'   => ['training_manage', 'questions_manage'],
        'citizens_view'   => ['citizens_manage'],
        'inventory_view'  => ['inventory_manage'],
        'volunteers_view' => ['volunteers_manage'],
        'fleet_view'      => ['fleet_manage'],
    ];

    if (isset($implications[$slug])) {
        foreach ($implications[$slug] as $grantingSlug) {
            if (in_array($grantingSlug, $permCache[$roleId], true)) return true;
        }
    }

    return false;
}

/**
 * The audit log contains security-sensitive information and is intentionally
 * restricted to one explicitly authorised account, regardless of role.
 */
function canAccessAuditLog(): bool {
    $user = getCurrentUser();
    return $user
        && isset($user['email'])
        && strcasecmp(trim((string)$user['email']), 'sfakianakis.theodore@gmail.com') === 0;
}

/**
 * Require a page permission — redirect to dashboard if not authorised.
 * Internally calls requireLogin(), so no need to call it separately.
 */
function requirePermission(string $slug): void {
    requireLogin();
    if (!hasPagePermission($slug)) {
        setFlash('error', 'Δεν έχετε δικαίωμα πρόσβασης σε αυτή τη σελίδα.');
        redirect('dashboard.php');
    }
}
