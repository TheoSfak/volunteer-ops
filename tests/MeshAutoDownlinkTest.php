<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * v3.516.0: the LoRa gateway's automatic downlink. meshAutoPending() decides,
 * for the command post's laptop, who is offline (no Action Room poll for
 * MESH_AUTO_OFFLINE_SECONDS) and which of their orders were made after their
 * phone last reached the server - only those, since everything older was
 * already delivered by a poll and resending it would only spend airtime.
 *
 * Runs inside a transaction that is always rolled back.
 */
final class MeshAutoDownlinkTest extends TestCase
{
    private int $missionId;
    private int $shiftId;
    private int $adminId;

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->adminId = $this->makeUser('Auto Admin');
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Auto Downlink Mission', 'Heraklion', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$this->missionId, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 3600)]
        );
        forgetActionRoomParticipantIds($this->missionId);
    }

    protected function tearDown(): void
    {
        db()->rollBack();
        forgetActionRoomParticipantIds($this->missionId);
    }

    private function makeUser(string $name): int
    {
        return (int) dbInsert(
            "INSERT INTO users (name, email, password) VALUES (?, ?, ?)",
            [$name, 'autodl-' . uniqid('', true) . '@example.invalid', 'x']
        );
    }

    /** A participant, optionally with a node and with their page's last poll $secondsAgo (null = never). */
    private function person(string $name, ?int $node, ?int $secondsAgo): int
    {
        $id = $this->makeUser($name);
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)",
            [$this->shiftId, $id, PARTICIPATION_APPROVED]
        );
        setActionRoomParticipation($this->missionId, $id, true, $this->adminId);
        forgetActionRoomParticipantIds($this->missionId);
        if ($node !== null) {
            dbExecute("DELETE FROM mesh_nodes WHERE node_num = ?", [$node]);
            meshBindNode($node, $id, null, $this->adminId);
        }
        if ($secondsAgo !== null) {
            dbExecute(
                "INSERT INTO mission_presence (mission_id, user_id, last_seen_at) VALUES (?, ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
                [$this->missionId, $id, $secondsAgo]
            );
        }
        return $id;
    }

    /** An order for $userId created $secondsAgo. */
    private function orderFor(int $userId, int $secondsAgo): int
    {
        $orderId = (int) dbInsert(
            "INSERT INTO mission_orders (mission_id, order_type, task_text, created_by, created_at)
             VALUES (?, 'task', 'Go', ?, DATE_SUB(NOW(), INTERVAL ? SECOND))",
            [$this->missionId, $this->adminId, $secondsAgo]
        );
        dbInsert("INSERT INTO mission_order_recipients (order_id, user_id) VALUES (?, ?)", [$orderId, $userId]);
        return $orderId;
    }

    /** @return array<int,array> node => entry */
    private function pending(): array
    {
        $out = [];
        foreach (meshAutoPending($this->missionId) as $p) {
            $out[$p['node']] = $p;
        }
        return $out;
    }

    public function testOnlyWhatWasMadeAfterTheOfflinePhoneLastPolledIsSent(): void
    {
        $alice = $this->person('Alice', 0x11110001, 300); // offline for five minutes
        $old = $this->orderFor($alice, 600);              // her phone saw this one while online
        $new = $this->orderFor($alice, 30);               // made after she dropped off
        $p = $this->pending();
        $this->assertArrayHasKey(0x11110001, $p);
        $this->assertSame([$new], array_column($p[0x11110001]['orders'], 'id'));
        $this->assertNotContains($old, array_column($p[0x11110001]['orders'], 'id'));
        $this->assertGreaterThanOrEqual(MESH_AUTO_OFFLINE_SECONDS, $p[0x11110001]['offline_s']);
    }

    public function testAPhoneStillPollingGetsNothingByRadio(): void
    {
        $bob = $this->person('Bob', 0x11110002, 10);
        $this->orderFor($bob, 5);
        $this->assertArrayNotHasKey(0x11110002, $this->pending());
    }

    public function testSomebodyWithoutANodeIsNeverListed(): void
    {
        $carol = $this->person('Carol', null, 600);
        $this->orderFor($carol, 30);
        $this->assertSame([], $this->pending());
    }

    public function testAPhoneNeverSeenGetsTheLastHalfHourOnly(): void
    {
        $dan = $this->person('Dan', 0x11110003, null);
        $this->orderFor($dan, 3600);
        $recent = $this->orderFor($dan, 600);
        $p = $this->pending();
        $this->assertSame([$recent], array_column($p[0x11110003]['orders'], 'id'));
        $this->assertNull($p[0x11110003]['offline_s']);
    }

    public function testEachRoundIsCappedPerKind(): void
    {
        $eve = $this->person('Eve', 0x11110004, 900);
        for ($i = 0; $i < MESH_AUTO_MAX_PER_KIND + 2; $i++) {
            $this->orderFor($eve, 60 + $i);
        }
        $this->assertCount(MESH_AUTO_MAX_PER_KIND, $this->pending()[0x11110004]['orders']);
    }

    public function testAnAcknowledgedOrderIsNotSentAgain(): void
    {
        $fay = $this->person('Fay', 0x11110005, 300);
        $orderId = $this->orderFor($fay, 30);
        dbExecute("UPDATE mission_order_recipients SET acknowledged_at = NOW() WHERE order_id = ? AND user_id = ?", [$orderId, $fay]);
        $this->assertArrayNotHasKey(0x11110005, $this->pending());
    }

    public function testTheOldTwoArgumentCallsStillListEverythingPending(): void
    {
        $gus = $this->person('Gus', 0x11110006, 5);
        $this->orderFor($gus, 3 * 3600);
        $this->assertCount(1, meshPendingOrders($this->missionId, $gus));
    }
}
