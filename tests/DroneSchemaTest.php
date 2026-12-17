<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Drone live video (migration 232). Spec: docs/superpowers/specs/2026-12-17-drone-live-video-design.md
 */
final class DroneSchemaTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    public function test_the_two_tables_exist_with_their_key_columns(): void
    {
        $expect = [
            'drones' => ['name', 'model', 'livekit_ingress_id', 'livekit_rtmp_url', 'livekit_stream_key', 'is_active', 'created_by'],
            'drone_live_sessions' => ['drone_id', 'requested_for_mission_id', 'pilot_user_id', 'order_id', 'status', 'started_at', 'ended_at', 'end_reason'],
        ];
        foreach ($expect as $table => $columns) {
            $have = array_column(dbFetchAll("SHOW COLUMNS FROM `$table`"), 'Field');
            foreach ($columns as $c) {
                $this->assertContains($c, $have, "$table.$c");
            }
        }
    }

    public function test_mission_teams_has_the_two_drone_role_columns(): void
    {
        $have = array_column(dbFetchAll("SHOW COLUMNS FROM `mission_teams`"), 'Field');
        $this->assertContains('drone_pilot_id', $have);
        $this->assertContains('drone_assistant_id', $have);
    }

    public function test_mission_orders_accepts_the_live_drone_order_type(): void
    {
        $row = dbFetchOne("SHOW COLUMNS FROM mission_orders WHERE Field = 'order_type'");
        $this->assertStringContainsString("'live_drone'", $row['Type']);
    }

    public function test_the_notification_setting_was_seeded(): void
    {
        $this->assertNotNull(dbFetchOne(
            "SELECT id FROM notification_settings WHERE code = 'mission_live_drone_request'"
        ));
    }
}
