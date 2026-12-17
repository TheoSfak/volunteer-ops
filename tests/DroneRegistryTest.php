<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneRegistryTest extends TestCase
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

    private function makeDrone(bool $active = true): int
    {
        return (int) dbInsert(
            "INSERT INTO drones (name, model, is_active, created_at) VALUES (?, ?, ?, NOW())",
            ['TESTDRONE Phantom', 'Phantom 4 Advanced', $active ? 1 : 0]
        );
    }

    public function test_active_drones_lists_only_active_ones(): void
    {
        $active = $this->makeDrone(true);
        $this->makeDrone(false);

        $ids = array_column(activeDrones(), 'id');

        $this->assertContains($active, $ids);
        $this->assertCount(1, $ids);
    }

    public function test_deactivate_then_reactivate_round_trips(): void
    {
        $id = $this->makeDrone(true);

        deactivateDrone($id);
        $this->assertSame(0, (int) dbFetchValue("SELECT COUNT(*) FROM drones WHERE id = ? AND is_active = 1", [$id]));

        reactivateDrone($id);
        $this->assertSame(1, (int) dbFetchValue("SELECT COUNT(*) FROM drones WHERE id = ? AND is_active = 1", [$id]));
    }
}
