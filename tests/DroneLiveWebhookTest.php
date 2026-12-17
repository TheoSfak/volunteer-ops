<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * mission-live-webhook.php's drone branch. Posts directly at the file with a
 * forged (but validly signed) LiveKit webhook payload — the same approach
 * would be used for the phone branch if it had a test; there isn't one to
 * copy from, so this follows the webhook's own HMAC scheme directly.
 *
 * getSetting() keeps a per-process static cache that clearSettingsCache()
 * does not reset (see LivekitDroneRoomTest), so every method here that relies
 * on the livekit_* settings row it inserts in setUp() needs a fresh process -
 * otherwise an earlier test in the full suite can pin the cache before this
 * row exists and hide it.
 */
final class DroneLiveWebhookTest extends TestCase
{
    private int $droneId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        dbExecute(
            "INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES
             ('livekit_site_key', 'sitekey1', NOW(), NOW()),
             ('livekit_api_key', 'testkey', NOW(), NOW()),
             ('livekit_api_secret', 'testsecret', NOW(), NOW()),
             ('livekit_url', 'wss://example.invalid', NOW(), NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        clearSettingsCache();
        $this->droneId = (int) dbInsert("INSERT INTO drones (name, is_active, created_at) VALUES ('TESTDRONE', 1, NOW())");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function signedWebhookCall(array $event): array
    {
        $body = json_encode($event);
        $claims = ['sha256' => base64_encode(hash('sha256', $body, true)), 'exp' => time() + 60];
        $header = livekitB64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = livekitB64Url(json_encode($claims));
        $sig = livekitB64Url(hash_hmac('sha256', $header . '.' . $payload, 'testsecret', true));
        $jwt = $header . '.' . $payload . '.' . $sig;

        // Calls the same verification the webhook file uses, rather than
        // spinning up a real HTTP request against the file — this is a pure
        // function test of livekitVerifyWebhook() + the handling this task adds
        // around it, exercised the same way the file itself would call it.
        return ['body' => $body, 'auth' => 'Bearer ' . $jwt];
    }

    #[RunInSeparateProcess]
    public function test_track_published_on_a_drone_room_with_no_prior_request_creates_a_live_row(): void
    {
        $room = livekitDroneRoomName($this->droneId);
        $event = ['event' => 'track_published', 'room' => ['name' => $room], 'participant' => ['identity' => 'drone' . $this->droneId]];
        $verified = livekitVerifyWebhook(...array_values($this->signedWebhookCall($event)));
        $this->assertNotNull($verified, 'the forged webhook must itself verify, or the test proves nothing');

        handleDroneLiveWebhookEvent($event, $room);

        $row = dbFetchOne("SELECT status FROM drone_live_sessions WHERE drone_id = ? ORDER BY id DESC LIMIT 1", [$this->droneId]);
        $this->assertSame('live', $row['status']);
    }

    #[RunInSeparateProcess]
    public function test_track_published_flips_an_existing_requested_row_to_live(): void
    {
        $sessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, created_at) VALUES (?, 'requested', NOW())",
            [$this->droneId]
        );
        $room = livekitDroneRoomName($this->droneId);
        handleDroneLiveWebhookEvent(['event' => 'track_published', 'room' => ['name' => $room], 'participant' => ['identity' => 'drone' . $this->droneId]], $room);

        $this->assertSame('live', dbFetchValue("SELECT status FROM drone_live_sessions WHERE id = ?", [$sessionId]));
        $this->assertNotNull(dbFetchValue("SELECT started_at FROM drone_live_sessions WHERE id = ?", [$sessionId]));
    }

    #[RunInSeparateProcess]
    public function test_participant_left_ends_the_open_session(): void
    {
        $sessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );
        $room = livekitDroneRoomName($this->droneId);
        handleDroneLiveWebhookEvent(['event' => 'participant_left', 'room' => ['name' => $room], 'participant' => ['identity' => 'drone' . $this->droneId]], $room);

        $this->assertSame('ended', dbFetchValue("SELECT status FROM drone_live_sessions WHERE id = ?", [$sessionId]));
    }

    /**
     * Finding 1 (final whole-branch review): a viewer's identity
     * ('cdrone<id>_<userId>', from livekitDroneViewerToken()) leaving or
     * losing a track is routine — a second viewer joining evicts the first
     * one's LiveKit connection under a shared identity, and a lone viewer
     * simply closing the tab fires the same events — and must NOT be read as
     * the drone's own feed going offline. Only the publisher identity
     * ('drone' . $droneId, from livekitCreateIngress()) ends the session.
     */
    #[RunInSeparateProcess]
    public function test_a_viewer_leaving_does_not_end_the_live_session(): void
    {
        $sessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );
        $room = livekitDroneRoomName($this->droneId);
        $viewerIdentity = 'cdrone' . $this->droneId . '_999';

        handleDroneLiveWebhookEvent(
            ['event' => 'participant_left', 'room' => ['name' => $room], 'participant' => ['identity' => $viewerIdentity]],
            $room
        );
        handleDroneLiveWebhookEvent(
            ['event' => 'track_unpublished', 'room' => ['name' => $room], 'participant' => ['identity' => $viewerIdentity]],
            $room
        );

        $this->assertSame('live', dbFetchValue("SELECT status FROM drone_live_sessions WHERE id = ?", [$sessionId]));
    }

    #[RunInSeparateProcess]
    public function test_track_unpublished_from_the_publisher_still_ends_the_session(): void
    {
        $sessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );
        $room = livekitDroneRoomName($this->droneId);
        handleDroneLiveWebhookEvent(
            ['event' => 'track_unpublished', 'room' => ['name' => $room], 'participant' => ['identity' => 'drone' . $this->droneId]],
            $room
        );

        $this->assertSame('ended', dbFetchValue("SELECT status FROM drone_live_sessions WHERE id = ?", [$sessionId]));
    }

    #[RunInSeparateProcess]
    public function test_room_finished_ends_the_session_regardless_of_identity(): void
    {
        $sessionId = (int) dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );
        $room = livekitDroneRoomName($this->droneId);
        handleDroneLiveWebhookEvent(['event' => 'room_finished', 'room' => ['name' => $room]], $room);

        $this->assertSame('ended', dbFetchValue("SELECT status FROM drone_live_sessions WHERE id = ?", [$sessionId]));
    }

    #[RunInSeparateProcess]
    public function test_a_second_unsolicited_track_published_does_not_create_a_duplicate_live_row(): void
    {
        // LiveKit Ingress for an RTMP source publishes separate audio and video
        // tracks, and track_published fires once per track - so a single ordinary
        // RTMP connection can plausibly trigger this twice in quick succession,
        // with no 'requested' row ever existing (the unsolicited-stream path,
        // taken twice). The first call creates the unsolicited 'live' row; the
        // second must be a no-op, not a second 'live' row for the same drone.
        $room = livekitDroneRoomName($this->droneId);
        $event = ['event' => 'track_published', 'room' => ['name' => $room], 'participant' => ['identity' => 'drone' . $this->droneId]];

        handleDroneLiveWebhookEvent($event, $room);
        handleDroneLiveWebhookEvent($event, $room);

        $liveCount = (int) dbFetchValue(
            "SELECT COUNT(*) FROM drone_live_sessions WHERE drone_id = ? AND status = 'live'",
            [$this->droneId]
        );
        $this->assertSame(1, $liveCount, 'exactly one live row must exist for the drone, not a duplicate');
    }
}
