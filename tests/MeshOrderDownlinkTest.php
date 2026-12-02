<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * M4 (project_lora_meshtastic_fallback_brainstorm): an order sent to a bound
 * node over LoRa, and its "Ελήφθη" coming back the same way. The radio bytes
 * (ORDER_MSG, PORT.PRIVATE) are assets/js/mesh-protocol.js's business and
 * pinned in tests/js/mesh-protocol.test.js; this covers only what the server
 * does once the gateway (assets/js/mesh-gateway.js) has decoded a packet and
 * asks mesh-ingest.php to act on it: which orders are offered to send, and
 * that an ack arriving with via='mesh' behaves exactly like any other
 * receiveMissionOrder() caller (see tests/OrderReceiptTest.php for the
 * shared rules - idempotent, refuses a stranger's order, records who/how).
 *
 * M5 (2026-11-30): a route order's first waypoint travels as NOTIFY's `dest`,
 * and a sector assignment is its own kind (SECTOR_ASSIGN/SECTOR_ACK) acking
 * through receiveMissionSector() instead - never mission_orders, since a
 * sector was never one.
 *
 * M6 (2026-11-30): a dispatch point ("Στείλε ομάδα εδώ") is a THIRD such
 * kind (DISPATCH_ASSIGN/DISPATCH_ACK, receiveMissionDispatch(),
 * mission_dispatch_points/_receipts) - found missing entirely the first time
 * someone actually tried sending one over the radio in the field: only
 * orders and sectors had been wired in, so there was nothing in the gateway's
 * picker to send for a plain dispatch point at all.
 *
 * Runs inside a transaction that is always rolled back.
 */
final class MeshOrderDownlinkTest extends TestCase
{
    private int $missionId;
    private int $shiftId;
    private int $adminId;
    private int $alice;
    private int $outsider;

    private const NODE_ALICE = 0x570dee8c;

    protected function setUp(): void
    {
        db()->beginTransaction();

        $this->adminId = $this->makeUser('Downlink Admin');
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Downlink Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$this->missionId, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 3600)]
        );
        forgetActionRoomParticipantIds($this->missionId);
        $this->alice = $this->makeParticipant('Alice A.');
        $this->outsider = $this->makeUser('Not On Mission');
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
            [$name, 'downlink-' . uniqid('', true) . '@example.invalid', 'x']
        );
    }

    private function makeParticipant(string $name): int
    {
        $id = $this->makeUser($name);
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)",
            [$this->shiftId, $id, PARTICIPATION_APPROVED]
        );
        setActionRoomParticipation($this->missionId, $id, true, $this->adminId);
        return $id;
    }

    private function orderFor(int $userId, string $type = 'task', ?string $text = 'Έλεγξε το ρέμα'): int
    {
        $orderId = (int) dbInsert(
            "INSERT INTO mission_orders (mission_id, order_type, task_text, created_by) VALUES (?, ?, ?, ?)",
            [$this->missionId, $type, $text, $this->adminId]
        );
        dbInsert("INSERT INTO mission_order_recipients (order_id, user_id) VALUES (?, ?)", [$orderId, $userId]);
        return $orderId;
    }

    /** A 'route' order with two waypoints, for $userId - meshPendingOrders() offers its first one as dest. */
    private function routeOrderFor(int $userId, float $firstLat, float $firstLng): int
    {
        $orderId = (int) dbInsert(
            "INSERT INTO mission_orders (mission_id, order_type, created_by) VALUES (?, 'route', ?)",
            [$this->missionId, $this->adminId]
        );
        dbInsert("INSERT INTO mission_order_recipients (order_id, user_id) VALUES (?, ?)", [$orderId, $userId]);
        $routeId = (int) dbInsert(
            "INSERT INTO mission_routes (mission_id, order_id, created_by) VALUES (?, ?, ?)",
            [$this->missionId, $orderId, $this->adminId]
        );
        dbInsert(
            "INSERT INTO mission_route_waypoints (route_id, seq, lat, lng) VALUES (?, 1, ?, ?)",
            [$routeId, $firstLat, $firstLng]
        );
        dbInsert(
            "INSERT INTO mission_route_waypoints (route_id, seq, lat, lng) VALUES (?, 2, ?, ?)",
            [$routeId, $firstLat + 0.01, $firstLng + 0.01]
        );
        return $orderId;
    }

    private int $nextTeamNumber = 1;

    private function makeTeam(string $codename = 'Alpha'): int
    {
        return (int) dbInsert(
            "INSERT INTO mission_teams (mission_id, codename, team_number, color, created_by) VALUES (?, ?, ?, '#ff0000', ?)",
            [$this->missionId, $codename, $this->nextTeamNumber++, $this->adminId]
        );
    }

    private function sectorFor(int $teamId, string $label = 'Τομέας Ε'): int
    {
        $areaId = (int) dbInsert(
            "INSERT INTO mission_search_areas (mission_id, label, geo, created_by) VALUES (?, ?, ?, ?)",
            [$this->missionId, 'Ζώνη', json_encode([[35.1, 25.1], [35.2, 25.1], [35.2, 25.2]]), $this->adminId]
        );
        return (int) dbInsert(
            "INSERT INTO mission_search_sectors (mission_id, area_id, team_id, label, geo, status, status_updated_at, created_by)
             VALUES (?, ?, ?, ?, ?, 'assigned', NOW(), ?)",
            [$this->missionId, $areaId, $teamId, $label, json_encode([[35.30, 25.10], [35.30, 25.12], [35.32, 25.12], [35.32, 25.10]]), $this->adminId]
        );
    }

    /** A point dispatch ("Στείλε ομάδα εδώ") for $teamId. */
    private function dispatchPointFor(int $teamId, float $lat = 35.34, float $lng = 25.15, ?string $label = 'Σημείο Α'): int
    {
        return (int) dbInsert(
            "INSERT INTO mission_dispatch_points (mission_id, team_id, type, geo, label, created_by)
             VALUES (?, ?, 'point', ?, ?, ?)",
            [$this->missionId, $teamId, json_encode(['lat' => $lat, 'lng' => $lng]), $label, $this->adminId]
        );
    }

    /** A dispatch *area* (polygon) - never carries a dest of its own. */
    private function dispatchAreaFor(int $teamId): int
    {
        return (int) dbInsert(
            "INSERT INTO mission_dispatch_points (mission_id, team_id, type, geo, label, created_by)
             VALUES (?, ?, 'polygon', ?, ?, ?)",
            [$this->missionId, $teamId, json_encode([[35.30, 25.10], [35.30, 25.12], [35.32, 25.12]]), 'Ζώνη Β', $this->adminId]
        );
    }

    public function testPendingOrdersListsOnlyWhatThisPersonHasNotAcknowledgedYet(): void
    {
        $pending = $this->orderFor($this->alice, 'location', null);
        $already = $this->orderFor($this->alice, 'task', 'done already');
        receiveMissionOrder($already, $this->alice, 'Alice A.');

        $orders = meshPendingOrders($this->missionId, $this->alice);

        $this->assertCount(1, $orders);
        $this->assertSame($pending, $orders[0]['id']);
        $this->assertSame('Θέση', $orders[0]['label']);
    }

    public function testPendingOrdersIgnoresAnotherMissionsOrderForTheSamePerson(): void
    {
        $otherMissionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, (SELECT id FROM mission_types ORDER BY id LIMIT 1), ?, 1)",
            ['Other Mission', 'Χανιά', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), STATUS_OPEN]
        );
        $orderId = (int) dbInsert(
            "INSERT INTO mission_orders (mission_id, order_type, created_by) VALUES (?, 'location', ?)",
            [$otherMissionId, $this->adminId]
        );
        dbInsert("INSERT INTO mission_order_recipients (order_id, user_id) VALUES (?, ?)", [$orderId, $this->alice]);

        $this->assertSame([], meshPendingOrders($this->missionId, $this->alice));
    }

    public function testOrderLabelTruncatesTaskTextAndTranslatesTheType(): void
    {
        $this->assertSame('Θέση', meshOrderLabel('location', null));
        $this->assertSame(
            'Εργασία: ' . str_repeat('α', 40),
            meshOrderLabel('task', str_repeat('α', 60)),
            'the label carries only a lookup hint, never the full instructions a volunteer would need over LoRa'
        );
        $this->assertSame('Φόρτιση κινητού', meshOrderLabel('charge_phone', null));
    }

    public function testAnAckWithViaMeshIsIndistinguishableFromAnyOtherReceipt(): void
    {
        $orderId = $this->orderFor($this->alice, 'location', null);

        $error = receiveMissionOrder($orderId, $this->alice, 'Alice A.', MESH_ACK_VIA);

        $this->assertNull($error);
        $row = dbFetchOne(
            "SELECT acknowledged_at FROM mission_order_recipients WHERE order_id = ? AND user_id = ?",
            [$orderId, $this->alice]
        );
        $this->assertNotNull($row['acknowledged_at']);
    }

    public function testAnAckForSomebodyOffTheMissionIsRefusedBeforeItEverReachesReceiveMissionOrder(): void
    {
        // mesh-ingest.php's own gate (meshBoundUsers() + actionRoomParticipantIds()
        // intersected): the same shape as the position funnel's 'refused' case, just
        // checked here at the function it is actually made of.
        $this->assertSame([], meshBoundUsers([self::NODE_ALICE]), 'nothing bound yet');
        meshBindNode(self::NODE_ALICE, $this->outsider, null, $this->adminId);

        $owner = meshBoundUsers([self::NODE_ALICE])[self::NODE_ALICE] ?? null;
        $this->assertSame($this->outsider, $owner);
        $this->assertNotContains($owner, actionRoomParticipantIds($this->missionId), 'the outsider is not a participant of this mission');
    }

    // ── M5 (2026-11-30): a route order's first waypoint, and sector assignment downlink ──

    public function testPendingOrdersCarriesARouteOrdersFirstWaypointAsDestButNoOtherTypeDoes(): void
    {
        $routeId = $this->routeOrderFor($this->alice, 35.3387, 25.1442);
        $taskId = $this->orderFor($this->alice, 'task', 'κάτι');

        $orders = meshPendingOrders($this->missionId, $this->alice);
        $byId = [];
        foreach ($orders as $o) { $byId[$o['id']] = $o; }

        $this->assertSame(['kind' => 'point', 'lat' => 35.3387, 'lng' => 25.1442], $byId[$routeId]['dest'], 'the FIRST waypoint, not the second');
        $this->assertNull($byId[$taskId]['dest'], 'a task order has nowhere to point to');
    }

    public function testPendingSectorsListsOnlyThisPersonsOwnTeamsUnacknowledgedSectors(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        $otherTeam = $this->makeTeam('Bravo');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);

        $mine = $this->sectorFor($myTeam, 'Τομέας Α');
        $alreadyAcked = $this->sectorFor($myTeam, 'Τομέας Β');
        dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ?", [$this->alice, $alreadyAcked]);
        $this->sectorFor($otherTeam, 'Τομέας Γ'); // another team's - never offered to alice

        $sectors = meshPendingSectors($this->missionId, $this->alice);

        $this->assertCount(1, $sectors);
        $this->assertSame($mine, $sectors[0]['id']);
        $this->assertSame('Τομέας Α', $sectors[0]['label']);
        // v3.518.0: the outline rides along for the radio.
        $this->assertIsArray($sectors[0]['geo']);
        $this->assertGreaterThanOrEqual(3, count($sectors[0]['geo']));
    }

    public function testPendingSectorsIsEmptyForSomebodyOnNoTeamAtAll(): void
    {
        $this->assertSame([], meshPendingSectors($this->missionId, $this->outsider));
    }

    public function testASectorAckWithViaMeshIsIndistinguishableFromAnyOtherReceipt(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);
        $sectorId = $this->sectorFor($myTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        $error = receiveMissionSector($mission, $sectorId, $this->alice, 'Alice A.', false, true, MESH_ACK_VIA);

        $this->assertNull($error);
        $row = dbFetchOne("SELECT acknowledged_at, acknowledged_by FROM mission_search_sectors WHERE id = ?", [$sectorId]);
        $this->assertNotNull($row['acknowledged_at']);
        $this->assertSame($this->alice, (int) $row['acknowledged_by']);
    }

    public function testASectorAckForAnotherTeamsSectorIsRefused(): void
    {
        $otherTeam = $this->makeTeam('Bravo');
        $sectorId = $this->sectorFor($otherTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        // Alice is on no team at all here, so this is certainly not hers.
        $error = receiveMissionSector($mission, $sectorId, $this->alice, 'Alice A.', false, true, MESH_ACK_VIA);

        $this->assertNotNull($error);
        $row = dbFetchOne("SELECT acknowledged_at FROM mission_search_sectors WHERE id = ?", [$sectorId]);
        $this->assertNull($row['acknowledged_at']);
    }

    // ── M6 (2026-11-30): dispatch points ("Στείλε ομάδα εδώ") - a third thing, not an order or a sector ──

    public function testPendingDispatchesCarriesAPointsOwnCoordinatesAsDestButAnAreaNeverDoes(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);
        $pointId = $this->dispatchPointFor($myTeam, 35.3387, 25.1442);
        $areaId = $this->dispatchAreaFor($myTeam);

        $dispatches = meshPendingDispatches($this->missionId, $this->alice);
        $byId = [];
        foreach ($dispatches as $d) { $byId[$d['id']] = $d; }

        $this->assertSame(['kind' => 'point', 'lat' => 35.3387, 'lng' => 25.1442], $byId[$pointId]['dest']);
        $this->assertNull($byId[$areaId]['dest'], 'an area has no single point to send this way');
    }

    public function testPendingDispatchesListsOnlyThisPersonsOwnTeamsUnreceivedPoints(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        $otherTeam = $this->makeTeam('Bravo');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);

        $mine = $this->dispatchPointFor($myTeam, 35.1, 25.1, 'Σημείο Α');
        $alreadyReceived = $this->dispatchPointFor($myTeam, 35.2, 25.2, 'Σημείο Β');
        dbInsert("INSERT INTO mission_dispatch_receipts (dispatch_id, team_id, user_id) VALUES (?, ?, ?)", [$alreadyReceived, $myTeam, $this->alice]);
        $this->dispatchPointFor($otherTeam, 35.3, 25.3, 'Σημείο Γ'); // another team's - never offered to alice

        $dispatches = meshPendingDispatches($this->missionId, $this->alice);

        $this->assertCount(1, $dispatches);
        $this->assertSame($mine, $dispatches[0]['id']);
        $this->assertSame('Σημείο Α', $dispatches[0]['label']);
    }

    public function testPendingDispatchesIsEmptyForSomebodyOnNoTeamAtAll(): void
    {
        $this->assertSame([], meshPendingDispatches($this->missionId, $this->outsider));
    }

    public function testADispatchAckWithViaMeshIsIndistinguishableFromAnyOtherReceipt(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);
        $dispatchId = $this->dispatchPointFor($myTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        $error = receiveMissionDispatch($mission, $dispatchId, $this->alice, 'Alice A.', MESH_ACK_VIA);

        $this->assertNull($error);
        $row = dbFetchOne("SELECT user_id FROM mission_dispatch_receipts WHERE dispatch_id = ? AND user_id = ?", [$dispatchId, $this->alice]);
        $this->assertNotNull($row);
    }

    public function testADispatchAckForAnotherTeamsPointIsRefused(): void
    {
        $otherTeam = $this->makeTeam('Bravo');
        $dispatchId = $this->dispatchPointFor($otherTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        // Alice is on no team at all here, so this is certainly not hers.
        $error = receiveMissionDispatch($mission, $dispatchId, $this->alice, 'Alice A.', MESH_ACK_VIA);

        $this->assertNotNull($error);
        $row = dbFetchOne("SELECT user_id FROM mission_dispatch_receipts WHERE dispatch_id = ? AND user_id = ?", [$dispatchId, $this->alice]);
        $this->assertNull($row);
    }

    // v3.517.0: «Ξεκινάω» by radio (mesh-ingest.php dispatch_step) records the
    // step, and the phone's own offline queue replaying the same press later
    // is harmless.
    public function testADispatchStepByRadioRecordsItAndAQueueReplayIsANoOp(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);
        $dispatchId = $this->dispatchPointFor($myTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        $this->assertNull(advanceMissionDispatch($mission, $dispatchId, $this->alice, 'Alice A.', 'depart', MESH_ACK_VIA));
        $this->assertNull(advanceMissionDispatch($mission, $dispatchId, $this->alice, 'Alice A.', 'depart'));

        $rows = dbFetchAll("SELECT departed_at, arrived_at FROM mission_dispatch_progress WHERE dispatch_id = ?", [$dispatchId]);
        $this->assertCount(1, $rows);
        $this->assertNotNull($rows[0]['departed_at']);
        $this->assertNull($rows[0]['arrived_at']);
    }

    public function testADispatchStepByRadioForAnotherTeamsPointIsRefused(): void
    {
        $otherTeam = $this->makeTeam('Bravo');
        $dispatchId = $this->dispatchPointFor($otherTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        $this->assertNotNull(advanceMissionDispatch($mission, $dispatchId, $this->alice, 'Alice A.', 'depart', MESH_ACK_VIA));
        $this->assertSame(0, (int) dbFetchValue("SELECT COUNT(*) FROM mission_dispatch_progress WHERE dispatch_id = ?", [$dispatchId]));
    }

    // v3.519.0: a sector step pressed offline (radio, then the phone's queue).
    public function testASectorStepByRadioReceivesMovesOnAndAQueueReplayIsANoOp(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);
        $sectorId = $this->sectorFor($myTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        // Not yet received: an offline step (from set) counts as receiving it.
        $this->assertNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'en_route', null, 'assigned', MESH_ACK_VIA));
        $this->assertNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'in_progress', null, 'en_route', MESH_ACK_VIA));
        // The queue replays both after the radio delivered them.
        $this->assertNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'en_route', null, 'assigned'));
        $this->assertNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'in_progress', null, 'en_route'));

        $row = dbFetchOne("SELECT status, acknowledged_at FROM mission_search_sectors WHERE id = ?", [$sectorId]);
        $this->assertSame('in_progress', $row['status']);
        $this->assertNotNull($row['acknowledged_at']);
        $this->assertSame(2, (int) dbFetchValue("SELECT COUNT(*) FROM mission_sector_status_log WHERE sector_id = ?", [$sectorId]));
    }

    public function testAnOnlineSectorStepStillNeedsReceivingFirstAndAStaleOneIsRefused(): void
    {
        $myTeam = $this->makeTeam('Alpha');
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$myTeam, $this->missionId, $this->alice]);
        $sectorId = $this->sectorFor($myTeam);
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);

        $this->assertNotNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'en_route'));
        dbExecute("UPDATE mission_search_sectors SET status = 'completed', acknowledged_at = NOW() WHERE id = ?", [$sectorId]);
        // Pressed offline from 'en_route', but command has since closed it: a real conflict.
        $this->assertNotNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'in_progress', null, 'en_route'));
        $this->assertSame('completed', dbFetchValue("SELECT status FROM mission_search_sectors WHERE id = ?", [$sectorId]));
    }

    public function testASectorStepByRadioForAnotherTeamsSectorIsRefused(): void
    {
        $sectorId = $this->sectorFor($this->makeTeam('Bravo'));
        $mission = dbFetchOne("SELECT id, title, responsible_user_id FROM missions WHERE id = ?", [$this->missionId]);
        $this->assertNotNull(selfAdvanceMissionSector($mission, $sectorId, $this->alice, 'Alice A.', 'en_route', null, 'assigned', MESH_ACK_VIA));
        $this->assertSame('assigned', dbFetchValue("SELECT status FROM mission_search_sectors WHERE id = ?", [$sectorId]));
    }

    // v3.522.0: an SOS heard by radio opens the same ticket as online, and the
    // radio's resends plus the phone's queue replay of the same tap add nothing.
    public function testAnSosByRadioOpensOneAlertAndItsRepeatsAreNoOps(): void
    {
        $pr = dbFetchOne(
            "SELECT pr.id, pr.shift_id, m.title AS mission_title, m.id AS mission_id, m.responsible_user_id
               FROM participation_requests pr JOIN shifts s ON s.id = pr.shift_id JOIN missions m ON m.id = s.mission_id
              WHERE pr.volunteer_id = ? AND m.id = ?",
            [$this->alice, $this->missionId]
        );
        [$eventTs, $reportedAtTs] = resolveEventTimestampFrom(date('c', time() - 30));

        $first = recordFieldStatus($pr, $this->alice, 'Alice A.', 'needs_help', 35.16, 24.94, 8.0, $eventTs, $reportedAtTs, MESH_ACK_VIA);
        $resend = recordFieldStatus($pr, $this->alice, 'Alice A.', 'needs_help', 35.16, 24.94, 8.0, $eventTs, $reportedAtTs, MESH_ACK_VIA);
        $replay = recordFieldStatus($pr, $this->alice, 'Alice A.', 'needs_help', 35.16, 24.94, 8.0, $eventTs, $reportedAtTs);

        $this->assertTrue($first['ok']);
        $this->assertTrue($resend['ok']);
        $this->assertTrue($replay['ok']);
        $alerts = dbFetchAll("SELECT lat, created_at FROM mission_sos_alerts WHERE pr_id = ? AND resolved_at IS NULL", [(int) $pr['id']]);
        $this->assertCount(1, $alerts);
        $this->assertEqualsWithDelta(35.16, (float) $alerts[0]['lat'], 1e-6);
        $this->assertSame(strtotime($eventTs), strtotime($alerts[0]['created_at']));
        $this->assertSame('needs_help', dbFetchValue("SELECT field_status FROM participation_requests WHERE id = ?", [(int) $pr['id']]));
        $this->assertSame(1, (int) dbFetchValue(
            "SELECT COUNT(*) FROM audit_logs WHERE action = 'needs_help' AND table_name = 'participation_requests' AND record_id = ?", [(int) $pr['id']]
        ));
    }
}
