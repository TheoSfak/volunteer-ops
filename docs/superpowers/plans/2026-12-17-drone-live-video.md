# Drone Live Video in the Action Room — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let the Action Room show live video from the Phantom 4 Advanced (via DJI GO 4's custom RTMP) exactly the way it already shows live video from a volunteer's phone, plus a per-mission "drone pilot" / "drone assistant" badge on Action Room teams.

**Architecture:** One fixed LiveKit RTMP Ingress per drone, configured once in `settings.php`, feeding a drone-specific LiveKit room that never changes. `mission-live-webhook.php` is extended to flip a `drone_live_sessions` row to `live`/`ended` purely from LiveKit's own webhook events — the app never tracks whether the drone physically took off. The Action Room's existing poll gains one synthetic row per live drone; a second, independent LiveKit viewer connection (parallel to the existing mission-room viewer) subscribes to the drone's room. A new pair of nullable columns on `mission_teams` (`drone_pilot_id`, `drone_assistant_id`) drives a 🚁/🧰 badge wired into the same call sites `k9BadgeHtml()`/`captainBadgeHtml()` already use.

**Tech Stack:** PHP 8 (no framework, PDO, no ORM), MySQL/MariaDB, vanilla JS + LiveKit JS client (`livekit-client@2.22.3` via CDN, already loaded in `war-room.php`), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-17-drone-live-video-design.md` — read it before starting; this plan does not repeat its rationale, only its implementation.

## Global Constraints

- No new Composer/npm runtime dependencies (project policy: "no vendor runtime deps" — see `includes/livekit.php`'s own docblock).
- Every SQL statement uses parameterised queries via `dbExecute`/`dbFetchAll`/`dbFetchOne`/`dbFetchValue`/`dbInsert` (`includes/db.php`) — never string-concatenated values.
- Every POST handler calls `verifyCsrf()` (or renders `csrfField()` in its form) and checks `canManageActionRoom()` before doing anything, matching every existing action in `war-room.php`/`mission-live.php`.
- All output goes through `h()`; all user-facing strings go through `t('key', [...])` with a Greek entry in `includes/lang/war-room.php`'s first (Greek) block and an English entry in its second (English) block — follow the existing `order.live.*` keys as the template for placement.
- New migration goes in `includes/migrations.php` as the next unused version number. At the time of writing the latest is **231**, so the new migration is **232**; if another migration landed first, use `max(existing) + 1` instead and update `DB_SCHEMA_VERSION` in `config.php` to match (checked by `tests/MigrationVersionsTest.php`).
- Any release-worthy change bumps `APP_VERSION` in `config.php` and `CACHE_VERSION` in `sw.js` together, to the same value (checked by `.github/workflows/ci.yml`'s "Version markers agree" step) — done once, in the last task.
- Run tests with `vendor/bin/phpunit tests/<File>.php` (Windows: `vendor\bin\phpunit.bat tests\<File>.php` also works from PowerShell). Before running ANY test for the first time in a session, bring the shared test DB forward: `php tests/migrate-fixture.php`.

---

### Task 1: Migration 232 — schema for drones, drone sessions, and team roles

**Files:**
- Modify: `includes/migrations.php` (append after the version-231 entry)
- Modify: `config.php:14` (`DB_SCHEMA_VERSION`)
- Test: `tests/DroneSchemaTest.php`

**Interfaces:**
- Produces: tables `drones`, `drone_live_sessions`; columns `mission_teams.drone_pilot_id`, `mission_teams.drone_assistant_id`; `mission_orders.order_type` ENUM gains `'live_drone'`; a `notification_settings` row with `code = 'mission_live_drone_request'`.

- [ ] **Step 1: Write the failing schema test**

```php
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
```

- [ ] **Step 2: Run it to verify it fails**

Run: `php tests/migrate-fixture.php && vendor/bin/phpunit tests/DroneSchemaTest.php`
Expected: FAIL — tables/columns don't exist yet.

- [ ] **Step 3: Append the migration**

In `includes/migrations.php`, immediately after the `'version' => 231,` entry's closing `],`, add:

```php
        [
            'version'     => 232,
            'description' => 'Drone live video in the Action Room (Phantom 4 Advanced, RTMP via DJI GO 4). A drones registry with one fixed LiveKit Ingress per drone (settings.php), drone_live_sessions for request/live/ended history, order_type "live_drone", and a per-mission drone pilot/assistant role on mission_teams (same shape as leader_id — re-picked every mission, not a standing profile property). Spec: docs/superpowers/specs/2026-12-17-drone-live-video-design.md',
            'up' => function () {
                dbExecute("ALTER TABLE mission_orders MODIFY COLUMN order_type ENUM('location','photo','video','task','message','return_to_base','route','charge_phone','live','live_drone') NOT NULL");

                dbExecute("CREATE TABLE IF NOT EXISTS drones (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(100) NOT NULL,
                    model VARCHAR(100) NULL,
                    livekit_ingress_id VARCHAR(100) NULL,
                    livekit_rtmp_url VARCHAR(255) NULL,
                    livekit_stream_key VARCHAR(255) NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    created_by INT UNSIGNED NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                dbExecute("CREATE TABLE IF NOT EXISTS drone_live_sessions (
                    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    drone_id INT UNSIGNED NOT NULL,
                    requested_for_mission_id INT UNSIGNED NULL,
                    pilot_user_id INT UNSIGNED NULL,
                    order_id INT UNSIGNED NULL,
                    status ENUM('requested','live','ended') NOT NULL DEFAULT 'requested',
                    started_at TIMESTAMP NULL,
                    ended_at TIMESTAMP NULL,
                    end_reason VARCHAR(30) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (drone_id) REFERENCES drones(id) ON DELETE CASCADE,
                    FOREIGN KEY (requested_for_mission_id) REFERENCES missions(id) ON DELETE SET NULL,
                    FOREIGN KEY (pilot_user_id) REFERENCES users(id) ON DELETE SET NULL,
                    FOREIGN KEY (order_id) REFERENCES mission_orders(id) ON DELETE SET NULL,
                    INDEX idx_drone_status (drone_id, status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

                $hasPilotCol = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_teams' AND COLUMN_NAME = 'drone_pilot_id'"
                );
                if (!$hasPilotCol) {
                    dbExecute("ALTER TABLE mission_teams
                        ADD COLUMN drone_pilot_id INT UNSIGNED NULL AFTER leader_id,
                        ADD COLUMN drone_assistant_id INT UNSIGNED NULL AFTER drone_pilot_id,
                        ADD FOREIGN KEY (drone_pilot_id) REFERENCES users(id) ON DELETE SET NULL,
                        ADD FOREIGN KEY (drone_assistant_id) REFERENCES users(id) ON DELETE SET NULL");
                }

                $ns = dbFetchOne("SELECT id FROM notification_settings WHERE code = 'mission_live_drone_request'");
                if (!$ns) {
                    dbInsert(
                        "INSERT INTO notification_settings (code, name, description, email_enabled, email_template_id)
                         VALUES (?, ?, ?, 1, NULL)",
                        [
                            'mission_live_drone_request',
                            'Ζήτηση Ζωντανής Εικόνας Drone',
                            'Το επιχειρησιακό σας ζητά να ξεκινήσετε ζωντανή εικόνα από το drone (μόνο push/εντός εφαρμογής, όχι email)',
                        ]
                    );
                }
            },
        ],
```

- [ ] **Step 4: Bump `DB_SCHEMA_VERSION`**

In `config.php:14`, change `define('DB_SCHEMA_VERSION', 231);` to `define('DB_SCHEMA_VERSION', 232);`.

- [ ] **Step 5: Run migrations and the test**

Run: `php tests/migrate-fixture.php && vendor/bin/phpunit tests/DroneSchemaTest.php tests/MigrationVersionsTest.php`
Expected: PASS — both files green, including the pre-existing `testNewestMigrationMatchesTheSchemaVersionConstant`.

- [ ] **Step 6: Commit**

```bash
git add includes/migrations.php config.php tests/DroneSchemaTest.php
git commit -m "feat: migration 232 - drones, drone_live_sessions, team drone roles"
```

---

### Task 2: LiveKit Ingress helpers

**Files:**
- Modify: `includes/livekit.php`
- Test: `tests/LivekitDroneRoomTest.php`

**Interfaces:**
- Consumes: `livekitCreds()`, `livekitB64Url()`, `livekitBuildToken()`, `livekitApiBase()` (all existing in `includes/livekit.php`).
- Produces: `livekitDroneRoomName(int $droneId): string`, `livekitCreateIngress(string $roomName, string $identity, string $name): ?array` (returns `['ingressId' => string, 'url' => string, 'streamKey' => string]` or `null`), `livekitDeleteIngress(string $ingressId): bool`.

- [ ] **Step 1: Write the failing test (room-name derivation only — Create/DeleteIngress make real network calls and are not unit-tested, consistent with `livekitRemoveParticipant()`/`livekitTestConnection()` having no test file today)**

```php
<?php

declare(strict_types=1);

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
```

- [ ] **Step 2: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/LivekitDroneRoomTest.php`
Expected: FAIL with "Call to undefined function livekitDroneRoomName()".

- [ ] **Step 3: Implement the three functions**

In `includes/livekit.php`, add after `livekitRoomName()`:

```php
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
    // RoomService; IngressService is a sibling Twirp service under the same
    // project, signed the same way. Verify ingressAdmin is the grant
    // IngressService actually checks against the LiveKit version in use
    // before relying on this in production — confirm against
    // https://docs.livekit.io/home/server/managing-ingress/ during this task.
    $token = livekitBuildToken(
        $creds['key'], $creds['secret'], 'server', 'server',
        ['roomAdmin' => true, 'room' => $roomName, 'ingressAdmin' => true],
        60
    );
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.IngressService/CreateIngress');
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
    curl_close($ch);

    if ($code !== 200) {
        error_log('livekitCreateIngress failed (' . $code . '): ' . $body);
        return null;
    }
    $decoded = json_decode((string) $body, true);
    if (!is_array($decoded) || empty($decoded['ingressId']) || empty($decoded['url']) || empty($decoded['streamKey'])) {
        error_log('livekitCreateIngress: unexpected response shape: ' . $body);
        return null;
    }
    return [
        'ingressId' => (string) $decoded['ingressId'],
        'url'       => (string) $decoded['url'],
        'streamKey' => (string) $decoded['streamKey'],
    ];
}

/** Deletes a drone's Ingress — only ever called from the "Νέο κλειδί" settings action, never on ordinary stop. */
function livekitDeleteIngress(string $ingressId): bool {
    $creds = livekitCreds();
    if ($creds === null) {
        return false;
    }
    $token = livekitBuildToken($creds['key'], $creds['secret'], 'server', 'server', ['ingressAdmin' => true], 60);
    $ch = curl_init(livekitApiBase($creds['host']) . '/twirp/livekit.IngressService/DeleteIngress');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode(['ingress_id' => $ingressId]),
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) {
        error_log('livekitDeleteIngress failed (' . $code . '): ' . $body);
        return false;
    }
    return true;
}
```

- [ ] **Step 4: Run the test**

Run: `vendor/bin/phpunit tests/LivekitDroneRoomTest.php`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add includes/livekit.php tests/LivekitDroneRoomTest.php
git commit -m "feat: LiveKit Ingress helpers for a drone's permanent RTMP room"
```

---

### Task 3: Drone registry — CRUD functions + settings.php UI

**Files:**
- Create: `includes/functions-drones.php`
- Modify: `bootstrap.php` (require the new file, next to the other `includes/functions-*.php` requires)
- Modify: `settings.php` (new "Drones" card in the `livekit` tab, new POST actions)
- Test: `tests/DroneRegistryTest.php`

**Interfaces:**
- Consumes: `livekitCreateIngress()`, `livekitDeleteIngress()`, `livekitDroneRoomName()`, `livekitIdentity()` is NOT reused (that's for mission publishers) — drones get their own identity scheme, `'drone' . $droneId`.
- Produces: `activeDrones(): array` (rows: id, name, model, is_active), `allDrones(): array` (includes inactive, for settings), `deactivateDrone(int $id): void`, `reactivateDrone(int $id): void`.

- [ ] **Step 1: Write the failing test (DB-level only — `createDrone()`'s Ingress call needs live LiveKit creds, so it is exercised manually via the settings page, not here; `deactivateDrone`/`reactivateDrone`/`activeDrones` are pure DB logic and are what this test covers)**

```php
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
```

- [ ] **Step 2: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/DroneRegistryTest.php`
Expected: FAIL with "Call to undefined function activeDrones()".

- [ ] **Step 3: Create `includes/functions-drones.php`**

```php
<?php
/**
 * VolunteerOps - Drone registry (Action Room live video, v3.544.0)
 *
 * A drone's row never changes its LiveKit room: see livekitDroneRoomName()
 * and the design doc's §2 accepted trade-off. createDrone() is the only
 * place that calls livekitCreateIngress() — it is a one-time provisioning
 * step, not something any live-video request path touches.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/** Every drone, active or not — for the settings.php management list. */
function allDrones(): array {
    return dbFetchAll("SELECT id, name, model, is_active, livekit_rtmp_url, livekit_stream_key, created_at FROM drones ORDER BY name");
}

/** Drones the request-video picker and the Action Room's poll may surface. */
function activeDrones(): array {
    return dbFetchAll("SELECT id, name, model FROM drones WHERE is_active = 1 ORDER BY name");
}

function deactivateDrone(int $id): void {
    dbExecute("UPDATE drones SET is_active = 0 WHERE id = ?", [$id]);
}

function reactivateDrone(int $id): void {
    dbExecute("UPDATE drones SET is_active = 1 WHERE id = ?", [$id]);
}

/**
 * Provisions a brand-new drone: inserts the row, then calls LiveKit once to
 * create its permanent Ingress and stores the returned URL/key. If the
 * Ingress call fails, the drone row is deleted again rather than left with
 * no RTMP destination — a drone with nothing to give the pilot is worse than
 * no drone at all, because it would show up as a request option that can
 * never go live.
 *
 * @return array{ok:bool,error?:string,id?:int}
 */
function createDrone(string $name, ?string $model, int $createdBy): array {
    $name = trim($name);
    if ($name === '') {
        return ['ok' => false, 'error' => t('drone.name_required')];
    }
    if (!livekitConfigured()) {
        return ['ok' => false, 'error' => t('live.not_configured')];
    }

    $id = (int) dbInsert(
        "INSERT INTO drones (name, model, is_active, created_by, created_at) VALUES (?, ?, 1, ?, NOW())",
        [$name, $model !== null ? trim($model) : null, $createdBy]
    );

    $ingress = livekitCreateIngress(livekitDroneRoomName($id), 'drone' . $id, $name);
    if ($ingress === null) {
        dbExecute("DELETE FROM drones WHERE id = ?", [$id]);
        return ['ok' => false, 'error' => t('drone.ingress_failed')];
    }

    dbExecute(
        "UPDATE drones SET livekit_ingress_id = ?, livekit_rtmp_url = ?, livekit_stream_key = ? WHERE id = ?",
        [$ingress['ingressId'], $ingress['url'], $ingress['streamKey'], $id]
    );
    logAudit('create_drone', 'drones', $id, null, ['name' => $name, 'model' => $model]);
    return ['ok' => true, 'id' => $id];
}

/**
 * "Νέο κλειδί": deletes the old Ingress (if any — a half-provisioned drone
 * from a prior failed createDrone() may have none) and provisions a fresh
 * one. Only ever called by an explicit admin action, never automatically.
 *
 * @return array{ok:bool,error?:string}
 */
function rotateDroneKey(int $id): array {
    $drone = dbFetchOne("SELECT id, name, livekit_ingress_id FROM drones WHERE id = ?", [$id]);
    if (!$drone) {
        return ['ok' => false, 'error' => t('drone.not_found')];
    }
    if (!empty($drone['livekit_ingress_id'])) {
        livekitDeleteIngress($drone['livekit_ingress_id']);
    }
    $ingress = livekitCreateIngress(livekitDroneRoomName($id), 'drone' . $id, $drone['name']);
    if ($ingress === null) {
        return ['ok' => false, 'error' => t('drone.ingress_failed')];
    }
    dbExecute(
        "UPDATE drones SET livekit_ingress_id = ?, livekit_rtmp_url = ?, livekit_stream_key = ? WHERE id = ?",
        [$ingress['ingressId'], $ingress['url'], $ingress['streamKey'], $id]
    );
    logAudit('rotate_drone_key', 'drones', $id);
    return ['ok' => true];
}
```

- [ ] **Step 4: Require the new file from `bootstrap.php`**

Find the line requiring `includes/functions-warroom.php` (or any neighbouring `functions-*.php` require) and add immediately after it:

```php
require_once __DIR__ . '/includes/functions-drones.php';
```

- [ ] **Step 5: Run the test**

Run: `vendor/bin/phpunit tests/DroneRegistryTest.php`
Expected: PASS.

- [ ] **Step 6: Add the lang keys**

In `includes/lang/war-room.php`'s Greek block, immediately after the `'order.live.card_title'` line, add:

```php
        'drone.name_required' => 'Δώσε όνομα στο drone.',
        'drone.ingress_failed' => 'Απέτυχε η δημιουργία RTMP στο LiveKit. Ελέγξτε τη σύνδεση LiveKit.',
        'drone.not_found' => 'Το drone δεν βρέθηκε.',
```

In the English block, immediately after the English `'order.live.card_title'` line, add:

```php
        'drone.name_required' => 'Give the drone a name.',
        'drone.ingress_failed' => 'Failed to create the RTMP ingress in LiveKit. Check the LiveKit connection.',
        'drone.not_found' => 'Drone not found.',
```

- [ ] **Step 7: Wire the settings.php UI**

In `settings.php`, add a new `elseif` branch right after the existing `} elseif ($action === 'test_livekit') { ... }` block (around line 1160):

```php
    } elseif ($action === 'add_drone') {
        $result = createDrone(post('drone_name'), post('drone_model') ?: null, (int) $user['id']);
        setFlash($result['ok'] ? 'success' : 'error', $result['ok'] ? t('drone.added_flash') : $result['error']);
        redirect('settings.php?tab=livekit');

    } elseif ($action === 'rotate_drone_key') {
        $result = rotateDroneKey((int) post('drone_id'));
        setFlash($result['ok'] ? 'success' : 'error', $result['ok'] ? t('drone.rotated_flash') : $result['error']);
        redirect('settings.php?tab=livekit');

    } elseif ($action === 'deactivate_drone') {
        deactivateDrone((int) post('drone_id'));
        logAudit('deactivate_drone', 'drones', (int) post('drone_id'));
        setFlash('success', t('drone.deactivated_flash'));
        redirect('settings.php?tab=livekit');

    } elseif ($action === 'reactivate_drone') {
        reactivateDrone((int) post('drone_id'));
        logAudit('reactivate_drone', 'drones', (int) post('drone_id'));
        setFlash('success', t('drone.reactivated_flash'));
        redirect('settings.php?tab=livekit');
```

Add the three new flash-message keys to both lang blocks the same way as step 6:

```php
        'drone.added_flash' => 'Το drone προστέθηκε.',
        'drone.rotated_flash' => 'Νέο κλειδί RTMP δημιουργήθηκε.',
        'drone.deactivated_flash' => 'Το drone απενεργοποιήθηκε.',
        'drone.reactivated_flash' => 'Το drone ενεργοποιήθηκε ξανά.',
```
(English block: "Drone added.", "New RTMP key created.", "Drone deactivated.", "Drone reactivated." respectively.)

In the `livekit` tab's HTML, right after the `<?php if ($lkConfigured): ?> ... <?php endif; ?>` "Δοκιμή σύνδεσης" block (around line 3770, still inside the `col-lg-8` div), add:

```php
                <?php if ($lkConfigured): ?>
                <hr>
                <h6 class="mt-4"><i class="bi bi-cpu me-1"></i>Drones</h6>
                <p class="text-muted small">
                    Κάθε drone παίρνει ΜΙΑ φορά ένα δικό του RTMP URL/Key. Ρύθμισέ το στο
                    DJI GO 4 (Live Broadcast → Custom RTMP) ή στο DJI Pilot και μην το ξαναλλάξεις ανά αποστολή.
                </p>
                <?php foreach (allDrones() as $drone): ?>
                <div class="border rounded p-2 mb-2<?= $drone['is_active'] ? '' : ' opacity-50' ?>">
                    <div class="d-flex justify-content-between align-items-center">
                        <strong><?= h($drone['name']) ?></strong>
                        <span class="text-muted small"><?= h($drone['model'] ?? '') ?></span>
                    </div>
                    <?php if (!empty($drone['livekit_rtmp_url'])): ?>
                    <div class="small mt-1">
                        <div>URL: <code><?= h($drone['livekit_rtmp_url']) ?></code></div>
                        <div>Key: <code><?= h($drone['livekit_stream_key']) ?></code></div>
                    </div>
                    <?php endif; ?>
                    <div class="mt-2 d-flex gap-2">
                        <form method="post" class="mb-0" onsubmit="return confirm('<?= h(t('drone.rotate_confirm')) ?>');">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="rotate_drone_key">
                            <input type="hidden" name="drone_id" value="<?= (int) $drone['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat me-1"></i>Νέο κλειδί</button>
                        </form>
                        <form method="post" class="mb-0">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="<?= $drone['is_active'] ? 'deactivate_drone' : 'reactivate_drone' ?>">
                            <input type="hidden" name="drone_id" value="<?= (int) $drone['id'] ?>">
                            <button type="submit" class="btn btn-sm btn-outline-<?= $drone['is_active'] ? 'danger' : 'success' ?>">
                                <?= $drone['is_active'] ? 'Απενεργοποίηση' : 'Επανενεργοποίηση' ?>
                            </button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
                <form method="post" class="mt-3">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_drone">
                    <div class="row g-2">
                        <div class="col-6"><input type="text" class="form-control form-control-sm" name="drone_name" placeholder="Όνομα (π.χ. Phantom 4 Advanced)" required></div>
                        <div class="col-4"><input type="text" class="form-control form-control-sm" name="drone_model" placeholder="Μοντέλο (προαιρετικό)"></div>
                        <div class="col-2"><button type="submit" class="btn btn-sm btn-primary w-100">Προσθήκη</button></div>
                    </div>
                </form>
                <?php endif; ?>
```

Add `'drone.rotate_confirm'` to both lang blocks: Greek `'Το παλιό κλειδί θα σταματήσει να δουλεύει αμέσως. Σίγουρα;'`, English `'The old key will stop working immediately. Are you sure?'`.

- [ ] **Step 8: Commit**

```bash
git add includes/functions-drones.php bootstrap.php settings.php includes/lang/war-room.php tests/DroneRegistryTest.php
git commit -m "feat: drone registry CRUD and settings.php management UI"
```

---

### Task 4: Webhook — detect a drone's RTMP feed going live/ending

**Files:**
- Modify: `mission-live-webhook.php`
- Test: `tests/DroneLiveWebhookTest.php`

**Interfaces:**
- Consumes: `drones` / `drone_live_sessions` tables (Task 1), `livekitDroneRoomName()` (Task 2).
- Produces: nothing new consumed elsewhere — this task's effect is entirely the DB state transition, verified by the test.

- [ ] **Step 1: Read the current room-name regex so the new branch doesn't collide with it**

`mission-live-webhook.php` currently derives `$missionId` from `$roomName` with
`'/^' . preg_quote($siteKey, '/') . '-mission-(\d+)$/'`. A drone room name is
`<siteKey>-drone-<id>` — a different, non-overlapping suffix, so both regexes
can be tried in sequence without ambiguity.

- [ ] **Step 2: Write the failing test**

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * mission-live-webhook.php's drone branch. Posts directly at the file with a
 * forged (but validly signed) LiveKit webhook payload — the same approach
 * would be used for the phone branch if it had a test; there isn't one to
 * copy from, so this follows the webhook's own HMAC scheme directly.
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
}
```

- [ ] **Step 3: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/DroneLiveWebhookTest.php`
Expected: FAIL with "Call to undefined function handleDroneLiveWebhookEvent()".

- [ ] **Step 4: Extract the handler and add the drone branch**

`mission-live-webhook.php` currently derives the mission id inline and
`exit`s via `webhookDone()` before any testable function boundary exists.
Add a standalone function the test (and the file itself) can call, and have
the file call it before falling through to the existing mission-room logic.
Insert this **above** the `switch ($type)` block that handles mission rooms
(i.e., right after the existing `$missionId`/room-name derivation, before the
`if ($missionId <= 0) { webhookDone(...); }` check — the drone check must run
even when the room is NOT a mission room):

```php
/**
 * The drone side of this webhook: no "requested -> live" transition is ever
 * driven by anything our own code did (there is no browser accept step for a
 * drone — see mission-live.php's request_drone_video flow), so this is the
 * ONLY place a drone session ever becomes 'live'. An unsolicited stream (the
 * pilot started Live Broadcast without being asked) still creates a 'live'
 * row — the feed is never hidden for want of a request, matching the rest of
 * this app's field-truth-first philosophy (see the Μαζικό Συμβάν triage
 * comment in mission-triage.php).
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
            // Nobody asked - still goes live.
            dbInsert(
                "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
                [$droneId]
            );
        }
        logAudit('drone_live_started', 'drone_live_sessions', null, null, ['drone_id' => $droneId]);
        return true;
    }

    if (in_array($type, ['participant_left', 'track_unpublished', 'room_finished'], true)) {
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

    return true; // recognised as a drone room, event just isn't one we act on
}
```

Then, in `mission-live-webhook.php`, right after the line that computes
`$roomName` (before the existing `$siteKey`/mission regex block), add:

```php
if (handleDroneLiveWebhookEvent($event, $roomName)) {
    webhookDone('drone event handled');
}
```

- [ ] **Step 5: Run the test**

Run: `vendor/bin/phpunit tests/DroneLiveWebhookTest.php`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add mission-live-webhook.php tests/DroneLiveWebhookTest.php
git commit -m "feat: webhook detects a drone RTMP feed going live/ending"
```

---

### Task 5: Request flow — "Ζήτα βίντεο Drone" card + order creation

**Files:**
- Modify: `includes/functions-warroom.php` (new function)
- Modify: `war-room.php` (new POST action + new card, pilot pre-filter)
- Modify: `includes/lang/war-room.php`
- Test: `tests/DroneLiveRequestTest.php`

**Interfaces:**
- Consumes: `activeDrones()` (Task 3), `createMissionOrderAndNotify()` (existing, `includes/functions-warroom.php:8566`).
- Produces: `createDroneLiveRequest(array $mission, int $byUserId, int $droneId, int $pilotUserId): array` returning `['ok'=>bool,'error'?=>string]`.
- Produces: `missionDroneTeamPilotIds(int $missionId): array` (used again by Task 8's badge work — defined here since the request card needs it first).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneLiveRequestTest extends TestCase
{
    private int $missionId;
    private int $shiftId;
    private int $adminId;
    private int $pilotId;
    private int $droneId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->adminId = $this->makeUser('Drone Admin');
        $this->pilotId = $this->makeUser('Drone Pilot');
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Drone Request Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$this->missionId, date('Y-m-d H:i:s', time() - 3600), date('Y-m-d H:i:s', time() + 3600)]
        );
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)",
            [$this->shiftId, $this->pilotId, PARTICIPATION_APPROVED]
        );
        $this->droneId = (int) dbInsert("INSERT INTO drones (name, is_active, created_at) VALUES ('TESTDRONE', 1, NOW())");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(string $name): int
    {
        return (int) dbInsert("INSERT INTO users (name, email, password) VALUES (?, ?, ?)", [$name, 'dlr-' . uniqid('', true) . '@example.invalid', 'x']);
    }

    public function test_requesting_from_an_active_participant_creates_a_requested_session_and_an_order(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $result = createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        $this->assertTrue($result['ok']);
        $row = dbFetchOne(
            "SELECT status, pilot_user_id, requested_for_mission_id, order_id FROM drone_live_sessions WHERE drone_id = ? ORDER BY id DESC LIMIT 1",
            [$this->droneId]
        );
        $this->assertSame('requested', $row['status']);
        $this->assertSame($this->pilotId, (int) $row['pilot_user_id']);
        $this->assertSame($this->missionId, (int) $row['requested_for_mission_id']);
        $this->assertNotNull($row['order_id']);
    }

    public function test_requesting_from_someone_not_an_active_participant_is_refused(): void
    {
        $outsider = $this->makeUser('Not On Shift');
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $result = createDroneLiveRequest($mission, $this->adminId, $this->droneId, $outsider);

        $this->assertFalse($result['ok']);
    }

    public function test_a_second_request_closes_the_first_open_session_for_the_same_drone(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);

        $this->assertSame(
            1,
            (int) dbFetchValue("SELECT COUNT(*) FROM drone_live_sessions WHERE drone_id = ? AND status <> 'ended'", [$this->droneId])
        );
    }

    public function test_pilot_prefilter_reads_the_teams_drone_pilot_id_for_this_mission(): void
    {
        $teamId = (int) dbInsert(
            "INSERT INTO mission_teams (mission_id, codename, team_number, drone_pilot_id, created_by) VALUES (?, 'ALPHA', 1, ?, ?)",
            [$this->missionId, $this->pilotId, $this->adminId]
        );
        dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$teamId, $this->missionId, $this->pilotId]);

        $ids = missionDroneTeamPilotIds($this->missionId);

        $this->assertSame([$this->pilotId], $ids);
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/DroneLiveRequestTest.php`
Expected: FAIL with "Call to undefined function createDroneLiveRequest()".

- [ ] **Step 3: Implement both functions in `includes/functions-warroom.php`**

Add right after `createMissionOrderAndNotify()` (which ends around line 8566 + its body — append immediately after its closing `}`):

```php
/** user ids currently tagged drone_pilot_id on any team of this mission — the request card's pre-filter. */
function missionDroneTeamPilotIds(int $missionId): array {
    return array_map('intval', array_column(
        dbFetchAll("SELECT DISTINCT drone_pilot_id FROM mission_teams WHERE mission_id = ? AND drone_pilot_id IS NOT NULL", [$missionId]),
        'drone_pilot_id'
    ));
}

/**
 * Pings a pilot to start a drone's live feed. There is no "accept" for a
 * drone the way there is for a phone — the pilot's only action is physical
 * (fly, open DJI GO 4, toggle Live Broadcast) — so this only creates the
 * order + a 'requested' row; mission-live-webhook.php's
 * handleDroneLiveWebhookEvent() is the only thing that ever moves it to
 * 'live'. Closes any prior non-ended session for the SAME drone first,
 * mirroring the "only one live session" rule war-room.php already applies
 * to phone requests (see its request_live action).
 *
 * @return array{ok:bool,error?:string}
 */
function createDroneLiveRequest(array $mission, int $byUserId, int $droneId, int $pilotUserId): array {
    $missionId = (int) $mission['id'];
    $isActiveParticipant = (bool) dbFetchValue(
        "SELECT COUNT(*) FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?
           AND s.start_time <= NOW() AND s.end_time > NOW()",
        [$missionId, $pilotUserId, PARTICIPATION_APPROVED]
    );
    if (!$isActiveParticipant) {
        return ['ok' => false, 'error' => t('live.not_active_participant')];
    }

    $orderId = createMissionOrderAndNotify(
        $missionId, (string) $mission['title'], 'live_drone', $byUserId, [$pilotUserId],
        'order.live_drone.title', [], null, 'order.live_drone.message', ['mission' => (string) $mission['title']]
    );

    dbExecute(
        "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'command'
         WHERE drone_id = ? AND status <> 'ended'",
        [$droneId]
    );
    dbInsert(
        "INSERT INTO drone_live_sessions (drone_id, requested_for_mission_id, pilot_user_id, order_id, status, created_at)
         VALUES (?, ?, ?, ?, 'requested', NOW())",
        [$droneId, $missionId, $pilotUserId, $orderId]
    );
    logAudit('request_drone_live', 'drones', $droneId, null, ['mission_id' => $missionId, 'pilot_user_id' => $pilotUserId]);
    return ['ok' => true];
}
```

- [ ] **Step 4: A drone request that's never answered also expires (spec §9) — extend `expireStaleLiveStreams()`**

`includes/functions-warroom.php`'s `expireStaleLiveStreams(int $missionId)`
already closes a phone's unanswered `mission_live_streams` row after
`MISSION_LIVE_REQUEST_EXPIRY_SECONDS`. Add the same rule for a drone request
made from this mission, right after that function's existing
`mission_live_streams` "asked but never answered" `dbExecute()` call (just
before its closing `}`):

```php
    // Same "asked but never answered" rule, for a drone request made from
    // this mission. A drone session that went LIVE is never touched here —
    // only mission-live-webhook.php (or an explicit stop) ends a live one,
    // since this function has no way to know whether the feed is still
    // flowing and must not guess.
    dbExecute(
        "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'timeout'
         WHERE requested_for_mission_id = ? AND status = 'requested'
           AND created_at < DATE_SUB(NOW(), INTERVAL ? SECOND)",
        [$missionId, MISSION_LIVE_REQUEST_EXPIRY_SECONDS]
    );
```

This function is already called on every Action Room poll
(`war-room.php` line ~1348, `if (livekitConfigured()) { expireStaleLiveStreams($missionId); }`),
so no new call site is needed.

Add a test for this to `tests/DroneLiveRequestTest.php`, right after
`test_a_second_request_closes_the_first_open_session_for_the_same_drone`:

```php
    public function test_an_unanswered_drone_request_expires_like_a_phone_request_does(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        createDroneLiveRequest($mission, $this->adminId, $this->droneId, $this->pilotId);
        dbExecute(
            "UPDATE drone_live_sessions SET created_at = DATE_SUB(NOW(), INTERVAL ? SECOND) WHERE drone_id = ?",
            [MISSION_LIVE_REQUEST_EXPIRY_SECONDS + 10, $this->droneId]
        );

        expireStaleLiveStreams($this->missionId);

        $this->assertSame('ended', dbFetchValue("SELECT status FROM drone_live_sessions WHERE drone_id = ? ORDER BY id DESC LIMIT 1", [$this->droneId]));
    }
```

- [ ] **Step 5: Add the lang keys**

Greek block, after `'order.live.admin_fyi'`:
```php
        'order.live_drone.title' => '🚁 Ζητείται ζωντανή εικόνα drone',
        'order.live_drone.message' => 'Το επιχειρησιακό της αποστολής «{mission}» ζητά να ανοίξεις ζωντανή εικόνα drone (Live Broadcast στο DJI).',
        'order.live_drone.admin_fyi' => '{actor} ζήτησε ζωντανή εικόνα drone από: {recipients} (αποστολή «{mission}»).',
        'request.drone_video.card_title' => 'Ζωντανή εικόνα Drone',
        'request.drone_video.note' => 'Ο πιλότος θα ειδοποιηθεί. Δεν χρειάζεται να πατήσει τίποτα τεχνικό — απλώς να ανοίξει Live Broadcast στο drone όταν πετάξει.',
        'request.drone_video.drone_label' => 'Drone',
        'request.drone_video.pilot_label' => 'Πιλότος',
        'request.drone_video.sent_flash' => 'Στάλθηκε αίτημα ζωντανής εικόνας drone.',
        'request.drone_video.no_drones' => 'Δεν υπάρχει ρυθμισμένο drone. Πρόσθεσε ένα στις Ρυθμίσεις → Ζωντανή Μετάδοση.',
```
English block, after the English `'order.live.admin_fyi'`:
```php
        'order.live_drone.title' => '🚁 Drone live video requested',
        'order.live_drone.message' => 'The mission "{mission}" ops room is asking you to start drone live video (Live Broadcast on the DJI).',
        'order.live_drone.admin_fyi' => '{actor} requested drone live video from: {recipients} (mission "{mission}").',
        'request.drone_video.card_title' => 'Drone live video',
        'request.drone_video.note' => 'The pilot will be notified. There is nothing technical to tap — just open Live Broadcast on the drone once airborne.',
        'request.drone_video.drone_label' => 'Drone',
        'request.drone_video.pilot_label' => 'Pilot',
        'request.drone_video.sent_flash' => 'Drone live video request sent.',
        'request.drone_video.no_drones' => 'No drone is configured. Add one in Settings → Live Streaming.',
```

Also add `'live_drone' => 'order.live_drone.admin_fyi'` to the `$adminFyiKeys` static array inside `createMissionOrderAndNotify()` (`includes/functions-warroom.php`, the array that currently ends with `'speak' => 'order.speak.admin_fyi',`).

- [ ] **Step 6: Add the POST action in `war-room.php`**

Immediately after the `request_live` action block (after its `redirect('war-room.php?id=' . $missionId);` and before `} elseif (post('action') === 'request_task')`), add:

```php
    } elseif (post('action') === 'request_drone_video') {
        if (!$canManageWarRoom) {
            setFlash('error', t('wr.perm.request_live'));
            redirect('war-room.php?id=' . $missionId);
        }
        if (!livekitConfigured()) {
            setFlash('error', t('live.not_configured'));
            redirect('war-room.php?id=' . $missionId);
        }
        $droneId = (int) post('drone_id');
        $pilotId = (int) post('pilot_id');
        if ($droneId <= 0 || $pilotId <= 0) {
            setFlash('warning', t('common.select_active_volunteer'));
            redirect('war-room.php?id=' . $missionId);
        }
        $result = createDroneLiveRequest($mission, (int) $user['id'], $droneId, $pilotId);
        setFlash($result['ok'] ? 'success' : 'error', $result['ok'] ? t('request.drone_video.sent_flash') : $result['error']);
        redirect('war-room.php?id=' . $missionId);
```

- [ ] **Step 7: Add the card**

Find where `$activeParticipants` is computed (feeding `requestLocationCard`/`requestVideoCard`/`requestLiveCard`) and add right after it:

```php
$activeDronesForRequest = livekitConfigured() ? activeDrones() : [];
$droneTeamPilotIds = $activeDronesForRequest ? missionDroneTeamPilotIds($missionId) : [];
// Pre-filter to whoever a team already tags as drone_pilot_id for THIS
// mission; fall back to the full active-participant list when no team has
// tagged anyone yet, same eligibility rule mission-live.php already enforces.
$dronePilotCandidates = $droneTeamPilotIds
    ? array_values(array_filter($activeParticipants, fn($p) => in_array((int) $p['volunteer_id'], $droneTeamPilotIds, true)))
    : $activeParticipants;
```

Then, inside the `<?php if ($liveEnabled): ?>` block, immediately after the `requestLiveCard` `</div>` (right before the `liveStreamsCard` div that follows it), add a third card:

```php
            <?php if (!empty($activeDronesForRequest)): ?>
            <div class="col-12 col-md-6">
                <div class="card shadow-sm h-100 border-danger" data-card-id="requestDroneVideoCard">
                    <div class="card-header bg-danger bg-opacity-10 wr-collapsible-header" data-bs-toggle="collapse" data-bs-target="#requestDroneVideoCollapse" role="button" aria-expanded="false" aria-controls="requestDroneVideoCollapse">
                        <h5 class="mb-0 d-flex justify-content-between align-items-center"><span><i class="bi bi-camera-reels me-1"></i><?= t('request.drone_video.card_title') ?></span><i class="bi bi-chevron-down wr-collapsible-chevron"></i></h5>
                    </div>
                    <div class="card-body collapse" id="requestDroneVideoCollapse">
                        <p class="small text-muted"><?= t('request.drone_video.note') ?></p>
                        <?php if (empty($dronePilotCandidates)): ?>
                            <p class="text-muted mb-0"><?= $noActiveMsg ?></p>
                        <?php else: ?>
                        <form method="post">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="request_drone_video">
                            <div class="mb-2">
                                <label class="form-label small fw-semibold" for="droneVideoDroneSelect"><?= t('request.drone_video.drone_label') ?></label>
                                <select class="form-select form-select-sm" id="droneVideoDroneSelect" name="drone_id">
                                    <?php foreach ($activeDronesForRequest as $drone): ?>
                                    <option value="<?= (int) $drone['id'] ?>"><?= h($drone['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold" for="droneVideoPilotSelect"><?= t('request.drone_video.pilot_label') ?></label>
                                <select class="form-select form-select-sm" id="droneVideoPilotSelect" name="pilot_id">
                                    <?php foreach ($dronePilotCandidates as $p): ?>
                                    <option value="<?= (int) $p['volunteer_id'] ?>"><?= h($p['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-danger w-100 fw-semibold"><i class="bi bi-broadcast me-1"></i><?= t('common.save') ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
```

- [ ] **Step 8: Run the test**

Run: `vendor/bin/phpunit tests/DroneLiveRequestTest.php`
Expected: PASS.

- [ ] **Step 9: Commit**

```bash
git add includes/functions-warroom.php war-room.php includes/lang/war-room.php tests/DroneLiveRequestTest.php
git commit -m "feat: drone live-video request card, pilot pre-filter, and request timeout"
```

---

### Task 6: `mission-live.php` — drone viewer tokens and stop

**Files:**
- Modify: `mission-live.php`
- Test: `tests/DroneViewerTokenTest.php`

**Interfaces:**
- Consumes: `livekitDroneRoomName()` (Task 2), `livekitToken()` (existing — but that function hardcodes `livekitRoomName($missionId)`; this task adds a sibling instead of changing its signature, to avoid touching the phone flow at all).
- Produces: `livekitDroneViewerToken(int $droneId, string $displayName): ?array` (returns `['url'=>string,'token'=>string,'room'=>string]` or `null`).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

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

    public function test_returns_a_token_scoped_to_the_drones_own_room_not_any_mission_room(): void
    {
        $result = livekitDroneViewerToken(42, 'Command');

        $this->assertNotNull($result);
        $this->assertSame('sitekey1-drone-42', $result['room']);
        $this->assertSame('wss://example.invalid', $result['url']);
    }

    public function test_returns_null_when_livekit_is_not_configured(): void
    {
        dbExecute("DELETE FROM settings WHERE setting_key = 'livekit_api_secret'");
        clearSettingsCache();

        $this->assertNull(livekitDroneViewerToken(42, 'Command'));
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/DroneViewerTokenTest.php`
Expected: FAIL with "Call to undefined function livekitDroneViewerToken()".

- [ ] **Step 3: Implement in `includes/livekit.php`** (right after `livekitToken()`)

```php
/** Viewer-only token for a drone's own permanent room — command staff only, checked by the caller. */
function livekitDroneViewerToken(int $droneId, string $displayName): ?array {
    $creds = livekitCreds();
    if ($creds === null) {
        return null;
    }
    $room = livekitDroneRoomName($droneId);
    $token = livekitBuildToken(
        $creds['key'], $creds['secret'], 'cdrone' . $droneId, $displayName,
        ['room' => $room, 'roomJoin' => true, 'canPublish' => false, 'canSubscribe' => true, 'canPublishData' => false],
        3600
    );
    return ['url' => $creds['host'], 'token' => $token, 'room' => $room];
}
```

- [ ] **Step 4: Wire it into `mission-live.php`'s `viewer_token` and `stop` actions**

In the existing `viewer_token` action (after its `canManageWarRoom` check), branch on a new optional param:

```php
if ($action === 'viewer_token') {
    if (!$canManageWarRoom) {
        echo json_encode(['ok' => false, 'error' => t('live.no_view_permission')]);
        exit;
    }
    $droneId = (int) post('drone_id');
    if ($droneId > 0) {
        $me = getCurrentUser();
        $result = livekitDroneViewerToken($droneId, (string) ($me['name'] ?? 'command'));
        if ($result === null) {
            echo json_encode(['ok' => false, 'error' => t('live.not_configured')]);
            exit;
        }
        echo json_encode(['ok' => true, 'url' => $result['url'], 'token' => $result['token'], 'room' => $result['room']]);
        exit;
    }
    if (!livekitConfigured()) {
        echo json_encode(['ok' => false, 'error' => t('live.not_configured')]);
        exit;
    }
    // ... existing mission-room branch below, unchanged ...
```

In the existing `stop` action, add a drone branch at the very top (before it looks up `mission_live_streams`, since a drone session lives in a different table):

```php
if ($action === 'stop') {
    $droneId = (int) post('drone_id');
    if ($droneId > 0) {
        if (!$canManageWarRoom) {
            echo json_encode(['ok' => false, 'error' => t('live.no_stop_permission')]);
            exit;
        }
        $session = dbFetchOne(
            "SELECT id, status FROM drone_live_sessions WHERE drone_id = ? AND status <> 'ended' ORDER BY id DESC LIMIT 1",
            [$droneId]
        );
        $kicked = true;
        if ($session && $session['status'] === 'live') {
            $kicked = livekitRemoveParticipant(0, 'drone' . $droneId); // mission_id unused by livekitRemoveParticipant's room derivation here — see step 5
        }
        if ($session) {
            dbExecute(
                "UPDATE drone_live_sessions SET status = 'ended', ended_at = NOW(), end_reason = 'command' WHERE id = ? AND status <> 'ended'",
                [$session['id']]
            );
        }
        echo json_encode($kicked ? ['ok' => true] : ['ok' => true, 'warning' => t('live.stop_unconfirmed')]);
        exit;
    }
    // ... existing mission-room branch below, unchanged ...
```

- [ ] **Step 5: `livekitRemoveParticipant()` takes a mission id and derives the room from it — add a room-aware sibling instead of overloading it**

In `includes/livekit.php`, add next to `livekitRemoveParticipant()`:

```php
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
```

Go back and fix Step 4's `stop` action to call this instead:
`$kicked = livekitRemoveParticipantFromRoom(livekitDroneRoomName($droneId), 'drone' . $droneId);`

- [ ] **Step 6: Run the test**

Run: `vendor/bin/phpunit tests/DroneViewerTokenTest.php`
Expected: PASS.

- [ ] **Step 7: Commit**

```bash
git add includes/livekit.php mission-live.php tests/DroneViewerTokenTest.php
git commit -m "feat: drone-scoped viewer token and stop in mission-live.php"
```

---

### Task 7: Auto-appearing drone tile in the Action Room

**Files:**
- Modify: `includes/functions-warroom.php` (new wrapper function)
- Modify: `war-room.php` (both call sites + frontend JS: second viewer room)
- Test: `tests/DroneLiveStreamRowTest.php`

**Interfaces:**
- Consumes: `activeDrones()` (Task 3), `loadActiveLiveStreamsForMission()` (existing).
- Produces: `loadActiveLiveStreamsForMissionWithDrones(int $missionId): array` — same shape as `loadActiveLiveStreamsForMission()`'s rows, plus synthetic rows carrying `is_drone: true`.

This is the one place this plan deviates from a literal reading of the
design doc's §7: the doc describes a per-row "watch" button fetching a fresh
`viewer_token`, but the existing frontend (`war-room.php`'s `ensureViewer()`)
in fact keeps exactly ONE shared LiveKit `Room` connection for the whole
mission and subscribes to every publisher in it automatically — there is no
per-row token fetch today. Since a drone lives in a **different** LiveKit
room than the mission, the existing single `viewRoom` can never receive its
track. This task adds a second, independent viewer connection
(`droneViewRoom`) dedicated to drone rooms, following the exact same
connect/subscribe/attach pattern `ensureViewer()` already uses. The
auto-appearing-tile behaviour the design doc promises is unchanged; only this
one plumbing detail is corrected.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneLiveStreamRowTest extends TestCase
{
    private int $missionId;
    private int $droneId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Drone Row Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->droneId = (int) dbInsert("INSERT INTO drones (name, is_active, created_at) VALUES ('TESTDRONE', 1, NOW())");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    public function test_a_live_drone_appears_regardless_of_which_mission_requested_it(): void
    {
        dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, created_at) VALUES (?, 'live', NOW(), NOW())",
            [$this->droneId]
        );

        $rows = loadActiveLiveStreamsForMissionWithDrones($this->missionId);

        $droneRows = array_values(array_filter($rows, fn($r) => !empty($r['is_drone'])));
        $this->assertCount(1, $droneRows);
        $this->assertSame('live', $droneRows[0]['status']);
        $this->assertSame($this->droneId, (int) $droneRows[0]['drone_id']);
    }

    public function test_an_ended_drone_session_produces_no_row(): void
    {
        dbInsert(
            "INSERT INTO drone_live_sessions (drone_id, status, started_at, ended_at, created_at) VALUES (?, 'ended', NOW(), NOW(), NOW())",
            [$this->droneId]
        );

        $rows = loadActiveLiveStreamsForMissionWithDrones($this->missionId);

        $this->assertCount(0, array_filter($rows, fn($r) => !empty($r['is_drone'])));
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/DroneLiveStreamRowTest.php`
Expected: FAIL with "Call to undefined function loadActiveLiveStreamsForMissionWithDrones()".

- [ ] **Step 3: Implement the wrapper, right after `loadActiveLiveStreamsForMission()`**

```php
/**
 * loadActiveLiveStreamsForMission() plus one synthetic row per drone that is
 * currently live or requested, REGARDLESS of mission_id — a drone's video is
 * not mission-scoped (design doc §2's accepted trade-off: one physical drone
 * is in one place, so whichever mission is open sees it). The synthetic row
 * is shaped to match renderLiveStreams()'s JS expectations for the fields it
 * actually reads (id, status, name, started_at, seconds_left), plus
 * is_drone/drone_id for the two fields the JS needs to route differently.
 */
function loadActiveLiveStreamsForMissionWithDrones(int $missionId): array {
    $rows = loadActiveLiveStreamsForMission($missionId);
    $droneRows = dbFetchAll(
        "SELECT dls.id, dls.drone_id, dls.status, dls.started_at, d.name
         FROM drone_live_sessions dls
         JOIN drones d ON d.id = dls.drone_id
         WHERE dls.status <> 'ended'
         ORDER BY dls.id ASC"
    );
    foreach ($droneRows as $row) {
        $rows[] = [
            'id'           => 'drone-' . $row['id'],
            'user_id'      => 'drone' . $row['drone_id'],
            'drone_id'     => (int) $row['drone_id'],
            'is_drone'     => true,
            'status'       => $row['status'],
            'started_at'   => $row['started_at'],
            'name'         => $row['name'],
            'is_external'  => 0,
            'guest_country_code' => null,
            'home_team_name'  => null,
            'home_team_color' => null,
            'seconds_left' => null, // a drone's feed has no MISSION_LIVE_MAX_SECONDS cap
        ];
    }
    return $rows;
}
```

- [ ] **Step 4: Switch both `war-room.php` call sites**

Line ~1350: change
`$liveStreams = ($canManageWarRoom && livekitConfigured()) ? loadActiveLiveStreamsForMission($missionId) : [];`
to
`$liveStreams = ($canManageWarRoom && livekitConfigured()) ? loadActiveLiveStreamsForMissionWithDrones($missionId) : [];`

Line ~1657: same substitution.

- [ ] **Step 5: Frontend — second viewer connection for drone rooms**

In `war-room.php`'s live-video `<script>` block, right after the existing
`ensureViewer()` function and its `setInterval` (the block that starts
`async function ensureViewer() { ... }` and ends with the 4000ms
`setInterval`), add a parallel block:

```javascript
    let droneViewRooms = {}; // drone_id -> LK.Room

    function attachDroneRemote(droneId, track) {
        const vid = document.querySelector('video[data-live-video="drone' + droneId + '"]');
        if (vid) liveAttach(track, vid);
        liveAttachTile(track, 'drone' + droneId);
    }

    async function ensureDroneViewer(droneId) {
        if (droneViewRooms[droneId]) return;
        droneViewRooms[droneId] = 'connecting';
        try {
            const r = await post('viewer_token', {drone_id: droneId});
            if (!r.ok) { dbg('drone viewer_token refused: ' + (r.error || '?')); delete droneViewRooms[droneId]; return; }
            const LK = window.LivekitClient;
            const room = new LK.Room({adaptiveStream: true});
            room.on(LK.RoomEvent.TrackSubscribed, (track) => attachDroneRemote(droneId, track));
            room.on(LK.RoomEvent.Disconnected, () => { delete droneViewRooms[droneId]; });
            await room.connect(r.url, r.token);
            room.remoteParticipants.forEach(p => p.trackPublications.forEach(tp => { if (tp.track) attachDroneRemote(droneId, tp.track); }));
            droneViewRooms[droneId] = room;
        } catch (e) {
            dbg('drone viewer connect failed: ' + (e && e.message ? e.message : e));
            delete droneViewRooms[droneId];
        }
    }

    setInterval(function () {
        document.querySelectorAll('.live-stream-item[data-status="live"][data-drone-id]').forEach(item => {
            ensureDroneViewer(item.dataset.droneId);
        });
        const liveDroneIds = new Set(
            Array.from(document.querySelectorAll('.live-stream-item[data-status="live"][data-drone-id]')).map(el => el.dataset.droneId)
        );
        Object.keys(droneViewRooms).forEach(id => {
            if (!liveDroneIds.has(id) && droneViewRooms[id] && droneViewRooms[id] !== 'connecting') {
                try { droneViewRooms[id].disconnect(); } catch (e) {}
                delete droneViewRooms[id];
            }
        });
    }, 4000);
```

(Verified: `function post(action, extra)` at `war-room.php:32598` builds its
body with `Object.assign({csrf_token, mission_id, action}, extra || {})`, so
`post('viewer_token', {drone_id: droneId})` above is exactly the existing
calling convention, unchanged.)

- [ ] **Step 6: Mark drone rows in `renderLiveStreams()`**

In the existing `renderLiveStreams` function, the line that sets
`item.dataset.userId = r.user_id;` gains a sibling right after it:

```javascript
                item.dataset.userId = r.user_id;
                if (r.is_drone) item.dataset.droneId = r.drone_id;
```

And the `<video>` element's `data-live-video` attribute, currently
`'" + r.user_id + '"'`, is already correct unchanged — it already uses
`r.user_id`, which for a drone row is `'drone' + droneId` (set in Step 3),
matching `attachDroneRemote()`'s selector in Step 5. No change needed there.

- [ ] **Step 7: Run the test**

Run: `vendor/bin/phpunit tests/DroneLiveStreamRowTest.php`
Expected: PASS.

- [ ] **Step 8: Manual verification (no automated frontend test exists in this codebase for LiveKit JS — see Task 2's note on the same gap)**

With LiveKit credentials configured and a drone added (Task 3), open the
Action Room as command staff, start an RTMP push into the drone's URL/key
from OBS or `ffmpeg -re -i test.mp4 -c copy -f flv <rtmp_url>/<stream_key>`,
and confirm a tile appears within ~5s (next poll) without any request having
been sent, and disappears within ~5s of stopping the push.

- [ ] **Step 9: Commit**

```bash
git add includes/functions-warroom.php war-room.php tests/DroneLiveStreamRowTest.php
git commit -m "feat: drone tile auto-appears in the Action Room via its own viewer room"
```

---

### Task 8: Drone pilot / assistant team roles and badges

**Files:**
- Modify: `includes/functions-mission-teams.php` (`updateMissionTeam()`)
- Modify: `mission-teams.php` (`update_team` action)
- Modify: `assets/js/mission-teams.js` (edit form)
- Modify: `includes/functions-warroom.php` (new `missionDroneRoles()`, `dronePilotBadgeHtml()`, `droneAssistantBadgeHtml()`)
- Modify: `war-room.php` (wire the two badge functions at the same call sites `k9BadgeHtml()`/`captainBadgeHtml()` already appear — see the list at `war-room.php:2281`'s comment: participants list, team rosters, map marker labels, chat, SOS, shortage, incidents, voice messages)
- Modify: `includes/lang/war-room.php`
- Test: `tests/DroneTeamRoleTest.php`

**Interfaces:**
- Consumes: `updateMissionTeam()` (existing, `includes/functions-mission-teams.php:604`).
- Produces: `missionDroneRoles(int $missionId): array` (`[userId => 'pilot'|'assistant']`), `dronePilotBadgeHtml(?int $userId, bool $compact = false): string`, `droneAssistantBadgeHtml(?int $userId, bool $compact = false): string`.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DroneTeamRoleTest extends TestCase
{
    private int $missionId;
    private int $teamId;
    private int $pilotId;
    private int $assistantId;
    private int $adminId;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
        $this->adminId = $this->makeUser('DTR Admin');
        $this->pilotId = $this->makeUser('DTR Pilot');
        $this->assistantId = $this->makeUser('DTR Assistant');
        $missionTypeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id, status, show_in_ops)
             VALUES (?, ?, ?, ?, ?, ?, 1)",
            ['Drone Role Mission', 'Ηράκλειο', date('Y-m-d H:i:s', time() - 7200), date('Y-m-d H:i:s', time() + 7200), $missionTypeId, STATUS_OPEN]
        );
        $this->teamId = (int) dbInsert(
            "INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'ALPHA', 1, ?)",
            [$this->missionId, $this->adminId]
        );
        foreach ([$this->pilotId, $this->assistantId] as $id) {
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$this->teamId, $this->missionId, $id]);
        }
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(string $name): int
    {
        return (int) dbInsert("INSERT INTO users (name, email, password) VALUES (?, ?, ?)", [$name, 'dtr-' . uniqid('', true) . '@example.invalid', 'x']);
    }

    public function test_setting_drone_pilot_and_assistant_together_persists_both(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $error = updateMissionTeam($mission, $this->teamId, [
            'drone_pilot_id' => $this->pilotId,
            'drone_assistant_id' => $this->assistantId,
        ]);

        $this->assertNull($error);
        $team = dbFetchOne("SELECT drone_pilot_id, drone_assistant_id FROM mission_teams WHERE id = ?", [$this->teamId]);
        $this->assertSame($this->pilotId, (int) $team['drone_pilot_id']);
        $this->assertSame($this->assistantId, (int) $team['drone_assistant_id']);
    }

    public function test_a_pilot_who_is_not_a_team_member_is_refused(): void
    {
        $outsider = $this->makeUser('DTR Outsider');
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);

        $error = updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => $outsider]);

        $this->assertNotNull($error);
    }

    public function test_clearing_the_pilot_sets_it_back_to_null(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => $this->pilotId]);

        updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => 0]);

        $this->assertNull(dbFetchValue("SELECT drone_pilot_id FROM mission_teams WHERE id = ?", [$this->teamId]));
    }

    public function test_mission_drone_roles_maps_user_to_pilot_or_assistant(): void
    {
        $mission = dbFetchOne("SELECT * FROM missions WHERE id = ?", [$this->missionId]);
        updateMissionTeam($mission, $this->teamId, ['drone_pilot_id' => $this->pilotId, 'drone_assistant_id' => $this->assistantId]);

        $roles = missionDroneRoles($this->missionId);

        $this->assertSame('pilot', $roles[$this->pilotId]);
        $this->assertSame('assistant', $roles[$this->assistantId]);
    }

    public function test_pilot_badge_is_empty_for_someone_with_no_role(): void
    {
        $this->assertSame('', dronePilotBadgeHtml($this->assistantId));
    }
}
```

- [ ] **Step 2: Run it to verify it fails**

Run: `vendor/bin/phpunit tests/DroneTeamRoleTest.php`
Expected: FAIL with "Call to undefined function missionDroneRoles()" (and the `updateMissionTeam` assertions failing since it doesn't recognise the new keys yet).

- [ ] **Step 3: Extend `updateMissionTeam()`**

In `includes/functions-mission-teams.php`, inside `updateMissionTeam()`,
right after the existing `leader_id` block (after its closing `}` at line
631) and before the `transport` block, add:

```php
    foreach (['drone_pilot_id' => 'team.drone_pilot_must_be_member', 'drone_assistant_id' => 'team.drone_assistant_must_be_member'] as $field => $errorKey) {
        if (!array_key_exists($field, $input)) {
            continue;
        }
        // Unlike leader_id, these are clearable: 0/empty means "remove the
        // role", not "leave it alone" — a team can go from having a pilot
        // back to having none, which the leader never can.
        $value = (int) $input[$field];
        if ($value === 0) {
            if (($team[$field] ?? null) !== null) {
                $set[$field] = null;
            }
            continue;
        }
        if (!in_array($value, $team['member_ids'], true)) {
            return t($errorKey);
        }
        if ((int) ($team[$field] ?? 0) !== $value) {
            $set[$field] = $value;
        }
    }
```

This requires `missionTeamWithMembers()`'s row to already carry
`drone_pilot_id`/`drone_assistant_id` — check its `SELECT` (it currently
selects `leader_id` among other columns) and add the two new columns to that
same `SELECT` list.

- [ ] **Step 4: Add `missionDroneRoles()` and the two badge functions**

In `includes/functions-warroom.php`, right after `captainBadgeHtml()`'s
closing `}`, add:

```php
/**
 * [userId => 'pilot'|'assistant'] for this mission only — unlike
 * k9Handlers()/teamCaptains(), this is NOT an org-wide standing property: it
 * is re-picked every mission on mission_teams.drone_pilot_id/
 * drone_assistant_id (same lifecycle as leader_id). Request-scoped cache
 * keyed by mission id, since a single request only ever renders one mission.
 */
function missionDroneRoles(int $missionId): array {
    static $cache = [];
    if (!isset($cache[$missionId])) {
        $roles = [];
        try {
            $rows = dbFetchAll("SELECT drone_pilot_id, drone_assistant_id FROM mission_teams WHERE mission_id = ?", [$missionId]);
            foreach ($rows as $row) {
                if (!empty($row['drone_pilot_id'])) { $roles[(int) $row['drone_pilot_id']] = 'pilot'; }
                if (!empty($row['drone_assistant_id'])) { $roles[(int) $row['drone_assistant_id']] = 'assistant'; }
            }
        } catch (Throwable $e) {
            $roles = [];
        }
        $cache[$missionId] = $roles;
    }
    return $cache[$missionId];
}

/** 🚁 badge for this mission's drone pilot. Mirrors k9BadgeHtml()'s signature so it slots into the same call sites. */
function dronePilotBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string {
    global $missionId; // every call site that already renders k9BadgeHtml() has $missionId in scope
    if (!$userId || missionDroneRoles((int) $missionId)[$userId] ?? null !== 'pilot') {
        return '';
    }
    $tooltip = t('drone.pilot_badge_tooltip', [], $lang);
    return '<span class="drone-pilot-badge" title="' . h($tooltip) . '">🚁' . ($compact ? '' : ' ' . h(t('drone.pilot_label', [], $lang))) . '</span>';
}

/** 🧰 badge for this mission's drone assistant. */
function droneAssistantBadgeHtml(?int $userId, bool $compact = false, ?string $lang = null): string {
    global $missionId;
    if (!$userId || (missionDroneRoles((int) $missionId)[$userId] ?? null) !== 'assistant') {
        return '';
    }
    $tooltip = t('drone.assistant_badge_tooltip', [], $lang);
    return '<span class="drone-assistant-badge" title="' . h($tooltip) . '">🧰' . ($compact ? '' : ' ' . h(t('drone.assistant_label', [], $lang))) . '</span>';
}
```

**Caution on the `global $missionId` line above:** verify this during
implementation. `k9BadgeHtml()`/`captainBadgeHtml()` take no mission context
at all because their lookup is org-wide; these two functions are the first
badges in this family that need THIS mission's id, which none of the
existing call sites pass in explicitly. If any call site is in a scope
without a `$missionId` variable (e.g. a function with its own parameter of a
different name), `global` will silently read the wrong thing or nothing —
check each call site's enclosing scope and pass the mission id as an explicit
third-from-last parameter instead of relying on `global` wherever that scope
doesn't already have a plain `$missionId` in it. Prefer an explicit parameter
over `global` wherever the refactor is cheap; the `global` fallback above is
a shortcut, not the preferred shape.

- [ ] **Step 5: Wire the two new badges at every existing k9/captain call site in `war-room.php`**

Every place matching `k9BadgeHtml(...)${...}captainBadgeHtml(...)` (the grep
from the research phase found these exact lines: 5366, 9455, 9662, 11237,
15495, 15496, 19491, 19582, 21484, 22520, 28904, plus the PHP-rendered one at
line 5192's participant row and line 5129's team roster chip) gets both new
calls appended immediately after the existing `captainBadgeHtml(...)` call,
with the same arguments:

```php
<?= k9BadgeHtml(...) ?><?= captainBadgeHtml(...) ?><?= dronePilotBadgeHtml(...) ?><?= droneAssistantBadgeHtml(...) ?>
```

```javascript
${k9BadgeHtml(m.user_id, true)}${captainBadgeHtml(m.user_id, true)}${dronePilotBadgeHtml(m.user_id, true)}${droneAssistantBadgeHtml(m.user_id, true)}
```

The JS-side `dronePilotBadgeHtml`/`droneAssistantBadgeHtml` mirrored
functions (client-side twins, the same relationship `k9BadgeHtml()` in JS
already has to its PHP namesake per the comment at `war-room.php:9352`) need
the mission's drone-role map passed to the page once, the same way
`WR_BOOT` already carries other per-mission data read once at boot — add
`droneRoles: <?= json_encode(missionDroneRoles($missionId)) ?>` to the
`WR_BOOT` object literal (find it by searching for `const WR_BOOT` near
where `CAN_MANAGE_WAR_ROOM = WR_BOOT.canManage` is read, war-room.php:14405),
and define the two JS functions next to the existing `k9BadgeHtml` JS
function (war-room.php:9356) reading `WR_BOOT.droneRoles[userId]` instead of
a server-fetched registry.

- [ ] **Step 6: Add the lang keys**

Greek block:
```php
        'drone.pilot_badge_tooltip' => 'Χειριστής drone αυτής της αποστολής',
        'drone.pilot_label' => 'Χειριστής Drone',
        'drone.assistant_badge_tooltip' => 'Βοηθός χειριστή drone αυτής της αποστολής',
        'drone.assistant_label' => 'Βοηθός Drone',
        'team.drone_pilot_must_be_member' => 'Ο χειριστής drone πρέπει να είναι μέλος της ομάδας.',
        'team.drone_assistant_must_be_member' => 'Ο βοηθός χειριστή drone πρέπει να είναι μέλος της ομάδας.',
        'teamsp.edit_drone_pilot_label' => 'Χειριστής Drone',
        'teamsp.edit_drone_pilot_choose' => '— Κανένας —',
        'teamsp.edit_drone_assistant_label' => 'Βοηθός Drone',
        'teamsp.edit_drone_assistant_choose' => '— Κανένας —',
```
English block:
```php
        'drone.pilot_badge_tooltip' => 'This mission\'s drone pilot',
        'drone.pilot_label' => 'Drone Pilot',
        'drone.assistant_badge_tooltip' => 'This mission\'s drone assistant',
        'drone.assistant_label' => 'Drone Assistant',
        'team.drone_pilot_must_be_member' => 'The drone pilot must be a member of the team.',
        'team.drone_assistant_must_be_member' => 'The drone assistant must be a member of the team.',
        'teamsp.edit_drone_pilot_label' => 'Drone Pilot',
        'teamsp.edit_drone_pilot_choose' => '— None —',
        'teamsp.edit_drone_assistant_label' => 'Drone Assistant',
        'teamsp.edit_drone_assistant_choose' => '— None —',
```

- [ ] **Step 7: `mission-teams.php`'s `update_team` action**

Add the two fields to the existing array (lines 85-89):

```php
    $error = updateMissionTeam($mission, $teamId, [
        'name'      => (string) post('name'),
        'leader_id' => (int) post('leader_id'),
        'transport' => (string) post('transport'),
        'drone_pilot_id'     => (int) post('drone_pilot_id'),
        'drone_assistant_id' => (int) post('drone_assistant_id'),
    ]);
```

- [ ] **Step 8: `assets/js/mission-teams.js`'s edit form**

In `editForm()`, right after the `leader_id` `</select></div>` (the block at
lines 193-197), add two more sibling `<select>`s with an unconditional "None"
option (unlike the leader select, which only shows it when nobody is
leader):

```javascript
            + `<div class="col-6 mt-2"><label class="form-label small fw-semibold mb-1" for="mtEditDronePilot${team.id}"><i class="bi bi-cpu text-primary me-1"></i>${esc(t('teamsp.edit_drone_pilot_label'))}</label>`
            + `<select class="form-select form-select-sm" id="mtEditDronePilot${team.id}" name="drone_pilot_id">`
            + `<option value="0">${esc(t('teamsp.edit_drone_pilot_choose'))}</option>`
            + members.map((person) => `<option value="${person.id}"${person.id === team.drone_pilot_id ? ' selected' : ''}>${esc(person.name)}</option>`).join('')
            + `</select></div>`
            + `<div class="col-6 mt-2"><label class="form-label small fw-semibold mb-1" for="mtEditDroneAssistant${team.id}"><i class="bi bi-cpu me-1"></i>${esc(t('teamsp.edit_drone_assistant_label'))}</label>`
            + `<select class="form-select form-select-sm" id="mtEditDroneAssistant${team.id}" name="drone_assistant_id">`
            + `<option value="0">${esc(t('teamsp.edit_drone_assistant_choose'))}</option>`
            + members.map((person) => `<option value="${person.id}"${person.id === team.drone_assistant_id ? ' selected' : ''}>${esc(person.name)}</option>`).join('')
            + `</select></div>`
```

And add the two fields to the `update_team` call payload (the block starting
`} else if (kind === 'edit') {` around line 502-509):

```javascript
            const data = await call('update_team', {
                team_id: form.dataset.team,
                name: form.elements.name.value,
                leader_id: form.elements.leader_id.value || '0',
                transport: form.elements.transport.value,
                drone_pilot_id: form.elements.drone_pilot_id.value || '0',
                drone_assistant_id: form.elements.drone_assistant_id.value || '0',
            });
```

The team object read back from the server (wherever `state.teams` is
populated from the AJAX response, same place `leader_id` is already read)
must also carry `drone_pilot_id`/`drone_assistant_id` — check the `SELECT` in
`includes/functions-mission-teams.php` around line 856 (the one already
listing `leader_id` for the page's own team list) and add the two columns
there too.

- [ ] **Step 9: Run the test**

Run: `vendor/bin/phpunit tests/DroneTeamRoleTest.php`
Expected: PASS.

- [ ] **Step 10: Manual verification**

Open a mission's Action Room, edit a team, set a drone pilot and assistant,
save, and confirm the 🚁/🧰 badges show next to that person's name in the
team roster, the participants list, and the map marker popup.

- [ ] **Step 11: Commit**

```bash
git add includes/functions-mission-teams.php mission-teams.php assets/js/mission-teams.js includes/functions-warroom.php war-room.php includes/lang/war-room.php tests/DroneTeamRoleTest.php
git commit -m "feat: per-mission drone pilot/assistant team roles with badges"
```

---

### Task 9: Version bump and full suite

**Files:**
- Modify: `config.php` (`APP_VERSION`)
- Modify: `sw.js` (`CACHE_VERSION`)
- Modify: `CHANGELOG.md`

**Interfaces:** none — this task only touches version markers.

- [ ] **Step 1: Bump both version markers together**

In `config.php:14`: `define('APP_VERSION', '3.544.0');`
In `sw.js:28`: `const CACHE_VERSION = 'vo-v3.544.0';`

- [ ] **Step 2: Add a `CHANGELOG.md` entry**

Follow the existing most-recent-entry format at the top of the file; one
line per user-facing change, e.g.:

```markdown
## 3.544.0
- Live video from the Phantom 4 Advanced drone in the Action Room (RTMP via DJI GO 4), on-demand request to the pilot, auto-detected without tracking takeoff.
- Per-mission drone pilot / drone assistant team roles with 🚁/🧰 badges.
```

- [ ] **Step 3: Run the full test suite**

Run: `php tests/migrate-fixture.php && vendor/bin/phpunit`
Expected: PASS, including every test file from Tasks 1–8 and the pre-existing suite (`MigrationVersionsTest`, `ActionRoomParticipantsTest`, etc.) unaffected.

- [ ] **Step 4: Commit**

```bash
git add config.php sw.js CHANGELOG.md
git commit -m "chore: v3.544.0 - drone live video in the Action Room"
```
