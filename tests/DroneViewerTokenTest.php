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
        $result = livekitDroneViewerToken(42, 'Command');

        $this->assertNotNull($result);
        $this->assertSame('sitekey1-drone-42', $result['room']);
        $this->assertSame('wss://example.invalid', $result['url']);
    }

    #[RunInSeparateProcess]
    public function test_returns_null_when_livekit_is_not_configured(): void
    {
        dbExecute("DELETE FROM settings WHERE setting_key = 'livekit_api_secret'");
        clearSettingsCache();

        $this->assertNull(livekitDroneViewerToken(42, 'Command'));
    }
}
