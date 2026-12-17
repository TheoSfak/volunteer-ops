<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class LivekitDroneRoomTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    // getSetting() keeps a per-process static cache that clearSettingsCache()
    // does not reset, so in the full suite an earlier test would pin the cache
    // and hide this test's row. A fresh process makes the read honest.
    #[RunInSeparateProcess]
    public function test_room_name_is_prefixed_by_the_site_key_and_the_drone_id(): void
    {
        dbExecute(
            "INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES ('livekit_site_key', 'abc123', NOW(), NOW())
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
        );
        clearSettingsCache();

        $this->assertSame('abc123-drone-7', livekitDroneRoomName(7));
    }

    public function test_two_different_drones_never_share_a_room(): void
    {
        $this->assertNotSame(livekitDroneRoomName(1), livekitDroneRoomName(2));
    }
}
