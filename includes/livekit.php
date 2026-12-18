<?php
/**
 * VolunteerOps - LiveKit helpers (Action Room live video)
 *
 * Deliberately dependency-free: composer.json carries no runtime packages and
 * there is no official LiveKit PHP SDK, so the access token is built by hand.
 * That is less code than it sounds — a LiveKit token is a plain HS256 JWT and
 * the server API is one JSON POST — and it keeps the "no vendor runtime deps"
 * property this project has always had.
 *
 * Credentials live in `settings` (livekit_url / livekit_api_key /
 * livekit_api_secret), managed from settings.php alongside the weather
 * key. Everything here degrades to "not configured" rather than
 * throwing, so the Action Room cards can simply not render — see
 * livekitConfigured().
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/**
 * Room name: one room per mission, prefixed by a per-install key.
 *
 * The prefix is load-bearing, not cosmetic. Mission ids are per-database, so
 * yphresies.gr and epidrasis.iloveweb.gr each have their own mission 42. If the
 * two ever point at the same LiveKit project, an unprefixed name would drop
 * two different organisations into the SAME room — one's live incident footage
 * appearing in the other's Action Room. livekit_site_key is generated once by
 * migration v148 and never rotated (rotating it mid-mission would split a live
 * publisher from its viewers).
 */
function livekitRoomName(int $missionId): string {
    $siteKey = trim((string) getSetting('livekit_site_key', ''));
    if ($siteKey === '') {
        // Migration has not run, or the row was deleted by hand. Deriving from
        // BASE_URL is weaker (www/non-www would split rooms) but an
        // UNPREFIXED room is the one outcome that must never happen.
        $siteKey = substr(sha1(defined('BASE_URL') ? BASE_URL : 'volunteerops'), 0, 10);
    }
    return $siteKey . '-mission-' . $missionId;
}

/**
 * A drone's own, permanent LiveKit room — never one per mission. The whole
 * point is a stable RTMP destination the pilot configures once in DJI GO 4
 * and never touches again; see the design doc §2's accepted trade-off.
 */
function livekitDroneRoomName(int $droneId): string {
    $siteKey = trim((string) getSetting('livekit_site_key', ''));
    if ($siteKey === '') {
        $siteKey = substr(sha1(defined('BASE_URL') ? BASE_URL : 'volunteerops'), 0, 10);
    }
    return $siteKey . '-drone-' . $droneId;
}

/**
 * Technical detail from the most recent failed livekitCreateIngress()/
 * livekitDeleteIngress() call (HTTP code, curl transport error, or response
 * body) — settings.php's drone management is system-admin-only, so it is
 * safe to append this to the generic flash error: it is otherwise only
 * visible in the server's error_log, which an admin reporting a production
 * failure has no easy way to reach.
 */
function livekitLastErrorDetail(?string $set = null): string {
    static $detail = '';
    if ($set !== null) {
        $detail = $set;
    }
    return $detail;
}

/**
 * Creates a permanent RTMP Ingress bound to one drone's room. Called once,
 * from settings.php, when a drone is added — never per-mission, never per
 * live session. Returns null on any failure (unconfigured LiveKit, or the
 * API call itself failing) so the caller can show a flash error instead of
 * storing half-written credentials.
 *
 * @return array{ingressId:string,url:string,streamKey:string}|null
 */
function livekitCreateIngress(string $roomName, string $identity, string $name): ?array {
    $creds = livekitCreds();
    if ($creds === null) {
        return null;
    }
    // Same admin-token shape livekitRemoveParticipant() already uses for
    // RoomService; Ingress is a sibling Twirp service under the same
    // project, signed the same way. The service's proto name is "Ingress",
    // not "IngressService" (confirmed against livekit/protocol's
    // livekit_ingress.proto: `service Ingress { rpc CreateIngress(...) }`),
    // so the Twirp path is /twirp/livekit.Ingress/..., unlike RoomService's
    // own path below. Grant confirmed too: ingressAdmin is a boolean field
    // of the video grant (see https://docs.livekit.io/frontends/reference/tokens-grants.md).
    $token = livekitBuildToken(
        $creds['key'], $creds['secret'], 'server', 'server',
        ['roomAdmin' => true, 'room' => $roomName, 'ingressAdmin' => true],
        60
    );
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.Ingress/CreateIngress');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode([
            'input_type'          => 'RTMP_INPUT',
            'name'                => $name,
            'room_name'           => $roomName,
            'participant_identity' => $identity,
            'participant_name'    => $name,
        ]),
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($code !== 200) {
        $detail = $curlErr !== '' ? $curlErr : 'HTTP ' . $code . ': ' . substr((string) $body, 0, 300);
        error_log('livekitCreateIngress failed (' . $code . '): ' . ($curlErr !== '' ? $curlErr : $body));
        livekitLastErrorDetail($detail);
        return null;
    }
    $decoded = json_decode((string) $body, true);
    // Twirp's JSON encoding of a protobuf response is not guaranteed to be
    // camelCase in every LiveKit server build — accept either casing rather
    // than assume one, so a real success is never mistaken for a failure.
    $ingressId = is_array($decoded) ? ($decoded['ingressId'] ?? $decoded['ingress_id'] ?? null) : null;
    $streamKey = is_array($decoded) ? ($decoded['streamKey'] ?? $decoded['stream_key'] ?? null) : null;
    $url       = is_array($decoded) ? ($decoded['url'] ?? null) : null;
    if (empty($ingressId) || empty($url) || empty($streamKey)) {
        error_log('livekitCreateIngress: unexpected response shape: ' . $body);
        livekitLastErrorDetail('unexpected response shape: ' . substr((string) $body, 0, 300));
        // A 200 response means CreateIngress ran on LiveKit's side — the
        // Ingress object may genuinely exist even though we failed to
        // recognise its shape here. Leaving it would silently consume the
        // project's concurrent-Ingress quota on every such failure, with
        // no ingressId on our side to ever clean it up afterwards.
        if (!empty($ingressId)) {
            livekitDeleteIngress((string) $ingressId);
        }
        return null;
    }
    return [
        'ingressId' => (string) $ingressId,
        'url'       => (string) $url,
        'streamKey' => (string) $streamKey,
    ];
}

/** Deletes a drone's Ingress — only ever called from the "Νέο κλειδί" settings action, never on ordinary stop. */
function livekitDeleteIngress(string $ingressId): bool {
    $creds = livekitCreds();
    if ($creds === null) {
        return false;
    }
    $token = livekitBuildToken($creds['key'], $creds['secret'], 'server', 'server', ['ingressAdmin' => true], 60);
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.Ingress/DeleteIngress');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode(['ingress_id' => $ingressId]),
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($code !== 200) {
        $detail = $curlErr !== '' ? $curlErr : 'HTTP ' . $code . ': ' . substr((string) $body, 0, 300);
        error_log('livekitDeleteIngress failed (' . $code . '): ' . ($curlErr !== '' ? $curlErr : $body));
        livekitLastErrorDetail($detail);
        return false;
    }
    return true;
}

/**
 * Lists every Ingress object that currently exists on the LiveKit project —
 * used only by the admin "orphan cleanup" action in settings.php, to find
 * Ingress objects LiveKit still holds that no local drone row references
 * (left behind when CreateIngress succeeds on LiveKit's side but the local
 * code fails to recognise the response and never records the id — the exact
 * failure this cleanup exists to recover from). Each one permanently
 * occupies a slot against the project's concurrent-Ingress quota.
 *
 * @return array<int, array{ingressId:string, name:string}>|null null on failure
 */
function livekitListIngress(): ?array {
    $creds = livekitCreds();
    if ($creds === null) {
        return null;
    }
    $token = livekitBuildToken($creds['key'], $creds['secret'], 'server', 'server', ['ingressAdmin' => true], 60);
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.Ingress/ListIngress');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => '{}',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    if ($code !== 200) {
        $detail = $curlErr !== '' ? $curlErr : 'HTTP ' . $code . ': ' . substr((string) $body, 0, 300);
        error_log('livekitListIngress failed (' . $code . '): ' . ($curlErr !== '' ? $curlErr : $body));
        livekitLastErrorDetail($detail);
        return null;
    }
    $decoded = json_decode((string) $body, true);
    // The response field is "items" per livekit_ingress.proto's
    // ListIngressResponse — accept either casing for the per-entry id, same
    // as livekitCreateIngress(), rather than assume one.
    $items = is_array($decoded) ? ($decoded['items'] ?? null) : null;
    if (!is_array($items)) {
        return [];
    }
    $out = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $id = $item['ingressId'] ?? $item['ingress_id'] ?? null;
        if (!is_string($id) || $id === '') {
            continue;
        }
        $out[] = ['ingressId' => $id, 'name' => (string) ($item['name'] ?? '')];
    }
    return $out;
}

/**
 * Participant identity. The role prefix is not decoration — it is what lets
 * the viewer side tell a publishing volunteer from another watching admin
 * without a second lookup, and it keeps a user who is somehow both from
 * colliding with themselves.
 */
function livekitIdentity(int $userId, string $role): string {
    return ($role === 'publisher' ? 'v' : 'c') . $userId;
}

/**
 * Configured credentials, or null. Returns null if ANY of the three is
 * missing — a half-configured LiveKit is indistinguishable from an unusable
 * one, and silently building tokens against a blank secret would produce
 * tokens that fail at connect time with a far less obvious error.
 *
 * @return array{host:string, key:string, secret:string}|null
 */
function livekitCreds(): ?array {
    $url    = trim((string) getSetting('livekit_url', ''));
    $key    = trim((string) getSetting('livekit_api_key', ''));
    $secret = trim((string) getSetting('livekit_api_secret', ''));
    if ($url === '' || $key === '' || $secret === '') {
        return null;
    }
    return ['host' => $url, 'key' => $key, 'secret' => $secret];
}

function livekitConfigured(): bool {
    return livekitCreds() !== null;
}

/** base64url per RFC 7515 — JWT segments are not plain base64. */
function livekitB64Url(string $raw): string {
    return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
}

/**
 * Build a LiveKit access token.
 *
 * Kept credential-parameterised rather than reading settings itself so it can
 * be exercised standalone (scripts/one-off token generation) and unit-tested
 * without a database. livekitToken() below is the wrapper the app actually
 * calls.
 *
 * @param array $video the LiveKit VideoGrant, e.g.
 *        ['room' => 'mission-5', 'roomJoin' => true, 'canPublish' => true,
 *         'canSubscribe' => false, 'canPublishData' => false]
 */
function livekitBuildToken(
    string $apiKey, string $apiSecret, string $identity, string $name,
    array $video, int $ttlSeconds = 900
): string {
    $now = time();
    $header  = ['alg' => 'HS256', 'typ' => 'JWT'];
    $payload = [
        'iss'   => $apiKey,       // LiveKit identifies the project by the API key
        'sub'   => $identity,
        'name'  => $name,
        'nbf'   => $now - 10,     // small skew allowance; phones drift
        'exp'   => $now + $ttlSeconds,
        'video' => $video,
    ];

    $segments = [
        livekitB64Url(json_encode($header,  JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        livekitB64Url(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
    ];
    $signingInput = implode('.', $segments);
    $signature    = hash_hmac('sha256', $signingInput, $apiSecret, true);

    return $signingInput . '.' . livekitB64Url($signature);
}

/**
 * Token for a mission room using the configured credentials, or null when
 * LiveKit is not set up.
 *
 * The publish/subscribe split is the security boundary and it is enforced
 * here, server-side, inside the signed token: a volunteer gets canPublish
 * without canSubscribe (they broadcast, they never watch anyone), command
 * staff get the exact inverse. A tampered client cannot widen this.
 */
function livekitToken(
    int $missionId, int $userId, string $displayName, string $role, int $ttlSeconds = 900
): ?string {
    $creds = livekitCreds();
    if ($creds === null) {
        return null;
    }
    $isPublisher = ($role === 'publisher');
    return livekitBuildToken(
        $creds['key'], $creds['secret'],
        livekitIdentity($userId, $role), $displayName,
        [
            'room'           => livekitRoomName($missionId),
            'roomJoin'       => true,
            'canPublish'     => $isPublisher,
            'canSubscribe'   => !$isPublisher,
            'canPublishData' => false,
        ],
        $ttlSeconds
    );
}

/**
 * Viewer-only token for a drone's own permanent room — command staff only,
 * checked by the caller.
 *
 * The identity carries $userId (mirroring livekitIdentity()'s per-user 'c' .
 * $userId convention for mission rooms) rather than a single constant shared
 * by every viewer. LiveKit does not allow two live connections under the same
 * identity — it evicts the older one, firing participant_left for it — so a
 * shared 'cdrone' . $droneId identity meant a second command-staff viewer
 * opening the Action Room (or even the first one merely reloading the page)
 * would evict the "other" connection under that identity and fire
 * participant_left, which handleDroneLiveWebhookEvent() would misread as the
 * drone itself going offline. Each viewer now gets their own identity, so
 * their connections never collide with one another.
 */
function livekitDroneViewerToken(int $droneId, int $userId, string $displayName): ?array {
    $creds = livekitCreds();
    if ($creds === null) {
        return null;
    }
    $room = livekitDroneRoomName($droneId);
    $token = livekitBuildToken(
        $creds['key'], $creds['secret'], 'cdrone' . $droneId . '_' . $userId, $displayName,
        ['room' => $room, 'roomJoin' => true, 'canPublish' => false, 'canSubscribe' => true, 'canPublishData' => false],
        3600
    );
    return ['url' => $creds['host'], 'token' => $token, 'room' => $room];
}

/**
 * The three publish profiles offered in settings.php.
 *
 * maxBitrate is the load-bearing number, more than the resolution: an encoder
 * left to decide for itself will happily aim above what a mobile uplink can
 * actually sustain, and the result is the stutter you see rather than a
 * gracefully softer picture. Values are per top simulcast layer; LiveKit sends
 * two smaller layers alongside, so real total usage runs roughly 1.4x these.
 *
 * @return array{width:int, height:int, fps:int, maxBitrate:int, label:string}
 */
function livekitQualityProfile(?string $key = null): array {
    static $profiles = [
        '360' => ['width' => 640,  'height' => 360, 'fps' => 20, 'maxBitrate' => 500000],
        '540' => ['width' => 960,  'height' => 540, 'fps' => 24, 'maxBitrate' => 1200000],
        '720' => ['width' => 1280, 'height' => 720, 'fps' => 24, 'maxBitrate' => 2200000],
    ];
    $key = $key ?? (string) getSetting('livekit_quality', 'auto');
    // 'auto' starts from the middle profile and lets the client step the
    // ceiling down once if the link turns out not to sustain it. It is NOT a
    // different encoder setting — the continuous, second-by-second adaptation
    // happens either way; this only decides how high the encoder is allowed
    // to aim in the first place.
    $auto = ($key === 'auto');
    $base = $profiles[$auto ? '540' : $key] ?? $profiles['540'];
    $base['auto'] = $auto;
    $base['floor'] = $profiles['360'];

    // Codec travels with the profile purely so the publisher receives one
    // object; it is an independent choice, not a property of the resolution.
    $codec = (string) getSetting('livekit_codec', 'vp8');
    $base['codec'] = in_array($codec, ['vp8', 'vp9', 'h264'], true) ? $codec : 'vp8';

    return $base;
}

/** wss://x.livekit.cloud -> https://x.livekit.cloud (the REST API host). */
function livekitApiBase(string $wsUrl): string {
    return rtrim(preg_replace('#^wss?://#i', 'https://', trim($wsUrl)), '/');
}

/**
 * Verify a LiveKit webhook. LiveKit signs the request with the same API
 * secret: the Authorization header carries a JWT whose `sha256` claim is the
 * base64 SHA-256 of the raw body. Checking BOTH the signature and that hash
 * is what stops someone who has merely seen one valid header from replaying
 * it with a body of their choosing.
 *
 * Returns the decoded event payload, or null if anything fails to check out.
 */
function livekitVerifyWebhook(string $rawBody, string $authHeader): ?array {
    $creds = livekitCreds();
    if ($creds === null || $rawBody === '' || $authHeader === '') {
        return null;
    }
    $jwt = trim(preg_replace('/^Bearer\s+/i', '', $authHeader));
    $parts = explode('.', $jwt);
    if (count($parts) !== 3) {
        return null;
    }
    [$h, $p, $sig] = $parts;

    $expected = livekitB64Url(hash_hmac('sha256', $h . '.' . $p, $creds['secret'], true));
    if (!hash_equals($expected, $sig)) {
        return null;
    }

    $claims = json_decode(base64_decode(strtr($p, '-_', '+/')), true);
    if (!is_array($claims)) {
        return null;
    }
    if (isset($claims['exp']) && time() > (int) $claims['exp'] + 60) {
        return null;   // small grace for clock skew
    }
    $bodyHash = base64_encode(hash('sha256', $rawBody, true));
    if (empty($claims['sha256']) || !hash_equals((string) $claims['sha256'], $bodyHash)) {
        return null;
    }

    $event = json_decode($rawBody, true);
    return is_array($event) ? $event : null;
}

/**
 * Forcibly disconnect a participant. THIS is what "stop the stream" means —
 * a stop that only asks the phone to stop is not a stop: the device may be
 * wedged, out of signal, or backgrounded, and the feed would keep flowing.
 * Command authority has to live on the server.
 *
 * Returns false on any failure; the caller still marks the stream ended
 * locally, because a LiveKit that cannot be reached is not a reason to leave
 * a row looking live forever.
 */
/**
 * Cheap read-only call that proves URL + key + secret actually work together,
 * for the "Δοκιμή σύνδεσης" button in settings.php. Worth having as a button:
 * the alternative is discovering a typo'd secret during an incident, because
 * nothing else in the app touches LiveKit until someone asks for a stream.
 *
 * @return array{ok:bool, message:string}
 */
function livekitTestConnection(): array {
    $creds = livekitCreds();
    if ($creds === null) {
        return ['ok' => false, 'message' => 'Λείπουν στοιχεία (URL, key ή secret).'];
    }
    if (!preg_match('#^wss?://#i', $creds['host'])) {
        return ['ok' => false, 'message' => 'Το URL πρέπει να ξεκινά με wss://'];
    }

    $token = livekitBuildToken(
        $creds['key'], $creds['secret'], 'server', 'server',
        ['roomList' => true], 60
    );
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.RoomService/ListRooms');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => '{}',
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($code === 200) {
        $rooms = json_decode((string) $body, true);
        $n = is_array($rooms['rooms'] ?? null) ? count($rooms['rooms']) : 0;
        return ['ok' => true, 'message' => 'Επιτυχής σύνδεση. Ενεργά δωμάτια αυτή τη στιγμή: ' . $n . '.'];
    }
    if ($code === 401 || $code === 403) {
        return ['ok' => false, 'message' => 'Το LiveKit απέρριψε τα κλειδιά (' . $code . '). Ελέγξτε API key και secret.'];
    }
    if ($code === 0) {
        return ['ok' => false, 'message' => 'Δεν έγινε σύνδεση: ' . ($err ?: 'άγνωστο σφάλμα δικτύου') . '. Ελέγξτε το URL.'];
    }
    return ['ok' => false, 'message' => 'Σφάλμα ' . $code . ': ' . substr((string) $body, 0, 200)];
}

/**
 * The drone side of the LiveKit webhook: no "requested -> live" transition is
 * ever driven by anything our own code did (there is no browser accept step
 * for a drone — see mission-live.php's request_drone_video flow), so this is
 * the ONLY place a drone session ever becomes 'live'. An unsolicited stream
 * (the pilot started Live Broadcast without being asked) still creates a
 * 'live' row — the feed is never hidden for want of a request, matching the
 * rest of this app's field-truth-first philosophy (see the Μαζικό Συμβάν
 * triage comment in mission-triage.php).
 *
 * Lives here (rather than in mission-live-webhook.php, which is a top-level
 * script that executes and exits on load) so it is reachable both from that
 * script and from tests, which require this file through the app's ordinary
 * bootstrap chain without triggering the webhook script's own side effects.
 *
 * Returns true if $roomName was recognised as a drone room (whether or not
 * the specific $event type triggered any state change), so the caller knows
 * to stop processing rather than fall through to mission-room handling.
 */
function handleDroneLiveWebhookEvent(array $event, string $roomName): bool {
    $siteKey = trim((string) getSetting('livekit_site_key', ''));
    if ($siteKey === '' || !preg_match('/^' . preg_quote($siteKey, '/') . '-drone-(\d+)$/', $roomName, $m)) {
        return false;
    }
    $droneId = (int) $m[1];
    $type = (string) ($event['event'] ?? '');

    if ($type === 'track_published') {
        $open = dbFetchOne(
            "SELECT id FROM drone_live_sessions WHERE drone_id = ? AND status = 'requested' ORDER BY id DESC LIMIT 1",
            [$droneId]
        );
        if ($open) {
            dbExecute("UPDATE drone_live_sessions SET status = 'live', started_at = NOW() WHERE id = ?", [$open['id']]);
            $orderId = dbFetchValue("SELECT order_id FROM drone_live_sessions WHERE id = ?", [$open['id']]);
            if ($orderId) {
                dbExecute(
                    "UPDATE mission_order_recipients
                     SET acknowledged_at = COALESCE(acknowledged_at, NOW()), fulfilled_at = COALESCE(fulfilled_at, NOW())
                     WHERE order_id = ?",
                    [$orderId]
                );
            }
        } else {
            // No 'requested' row to flip. RTMP Ingress fires track_published once per
            // track (audio + video), so a single ordinary connection can trigger this
            // twice in quick succession - if a 'live' row already exists for this
            // drone, the first track_published already handled it; treat the second
            // as a no-op rather than inserting a duplicate 'live' row (two simultaneous
            // 'live' rows would break the one-live-session-per-drone invariant the
            // Action Room tile / stop action rely on).
            $alreadyLive = dbFetchOne(
                "SELECT id FROM drone_live_sessions WHERE drone_id = ? AND status = 'live' ORDER BY id DESC LIMIT 1",
                [$droneId]
            );
            if ($alreadyLive) {
                return true;
            }
            // Nobody asked - still goes live.
            dbInsert(
                "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
                [$droneId]
            );
        }
        logAudit('drone_live_started', 'drone_live_sessions', null, null, ['drone_id' => $droneId]);
        return true;
    }

    if (in_array($type, ['participant_left', 'track_unpublished'], true)) {
        // Mirror mission-live-webhook.php's endStreamByIdentity(): a viewer
        // (identity 'cdrone<id>_<userId>', from livekitDroneViewerToken())
        // leaving or losing a track is entirely normal — a second command
        // staff member joining evicts the first viewer's identity, and a
        // viewer simply closing the tab fires the same events — and means
        // nothing here. Only the PUBLISHER's own identity ('drone' . $droneId,
        // the one livekitCreateIngress() was given in createDrone()) leaving
        // means the RTMP feed itself actually stopped.
        $identity = (string) ($event['participant']['identity'] ?? '');
        if ($identity !== 'drone' . $droneId) {
            return true;
        }
    } elseif ($type !== 'room_finished') {
        return true; // recognised as a drone room, event just isn't one we act on
    }

    // room_finished means the whole room closed — unambiguous regardless of
    // which identity (if any) triggered it, same as the mission-room equivalent.
    $affected = dbExecute(
        "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'disconnect'
         WHERE drone_id = ? AND status <> 'ended'",
        [$droneId]
    );
    if ($affected) {
        logAudit('drone_live_ended', 'drone_live_sessions', null, null, ['drone_id' => $droneId]);
    }
    return true;
}

function livekitRemoveParticipant(int $missionId, string $identity): bool {
    $creds = livekitCreds();
    if ($creds === null) {
        return false;
    }
    $room = livekitRoomName($missionId);
    // roomAdmin (not roomJoin) is the grant the RoomService API checks.
    $token = livekitBuildToken(
        $creds['key'], $creds['secret'], 'server', 'server',
        ['room' => $room, 'roomAdmin' => true],
        60
    );

    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.RoomService/RemoveParticipant');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode(['room' => $room, 'identity' => $identity]),
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);

    if ($code !== 200) {
        error_log('livekitRemoveParticipant failed (' . $code . '): ' . ($err ?: $body));
        return false;
    }
    return true;
}

/** Same as livekitRemoveParticipant() but for an arbitrary room name — used for a drone's own room. */
function livekitRemoveParticipantFromRoom(string $room, string $identity): bool {
    $creds = livekitCreds();
    if ($creds === null) {
        return false;
    }
    $token = livekitBuildToken($creds['key'], $creds['secret'], 'server', 'server', ['room' => $room, 'roomAdmin' => true], 60);
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.RoomService/RemoveParticipant');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode(['room' => $room, 'identity' => $identity]),
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) {
        error_log('livekitRemoveParticipantFromRoom failed (' . $code . '): ' . $body);
        return false;
    }
    return true;
}
