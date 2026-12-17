<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * getSetting() keeps a per-process static cache that clearSettingsCache()
 * does not reset (see LivekitDroneRoomTest / DroneLiveWebhookTest for the
 * same note) - every method here needs a fresh process so the livekit_*
 * settings it inserts (or, in the second test, deletes) in this same test
 * method are actually what getSetting() sees.
 */
final class DroneViewerTokenTest extends TestCase
{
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
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    #[RunInSeparateProcess]
    public function test_returns_a_token_scoped_to_the_drones_own_room_not_any_mission_room(): void
    {
        $result = livekitDroneViewerToken(42, 7, 'Command');

        $this->assertNotNull($result);
        $this->assertSame('sitekey1-drone-42', $result['room']);
        $this->assertSame('wss://example.invalid', $result['url']);
    }

    #[RunInSeparateProcess]
    public function test_returns_null_when_livekit_is_not_configured(): void
    {
        dbExecute("DELETE FROM settings WHERE setting_key = 'livekit_api_secret'");
        clearSettingsCache();

        $this->assertNull(livekitDroneViewerToken(42, 7, 'Command'));
    }

    /**
     * Finding 1 (final whole-branch review): every viewer used to get the
     * SAME identity ('cdrone' . $droneId), so a second viewer joining (or the
     * first one reloading) evicted the other's connection and fired
     * participant_left, which handleDroneLiveWebhookEvent() read as the drone
     * itself going offline. The identity must now vary per viewing user.
     */
    #[RunInSeparateProcess]
    public function test_two_different_viewers_get_two_different_identities(): void
    {
        $tokenA = livekitDroneViewerToken(42, 7, 'Command A');
        $tokenB = livekitDroneViewerToken(42, 9, 'Command B');

        $identityA = $this->decodeIdentity($tokenA['token']);
        $identityB = $this->decodeIdentity($tokenB['token']);

        $this->assertSame('cdrone42_7', $identityA);
        $this->assertSame('cdrone42_9', $identityB);
        $this->assertNotSame($identityA, $identityB);
    }

    private function decodeIdentity(string $jwt): string
    {
        [, $payload] = explode('.', $jwt);
        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        return (string) $claims['sub'];
    }
}
