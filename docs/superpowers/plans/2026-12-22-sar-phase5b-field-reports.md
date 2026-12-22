# SAR Phase 5b (field reports of impassable ground) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A team in its sector reports «Δεν περνιέται εδώ» (point, radius, reason, optional photo), also with no signal; the coordinator approves or rejects, and only an approved report counts as impassable.

**Architecture:** A report is a row of `mission_impassable_areas` with `status='pending'`; its circle is stored as an ordinary polygon, so the 5a figures need only a `status='approved'` filter. A report with a photo travels with the photo through `mission-photo.php` and the existing IndexedDB media queue; one without goes to `mission-impassable-report.php` and the existing text queue. Both call one idempotent function.

**Tech Stack:** PHP 8.2, MySQL, Leaflet 1.9.4, Bootstrap 5, PHPUnit, `node --test`.

## Global Constraints

- Spec (`docs/superpowers/specs/2026-12-22-sar-sectors-design.md`, Φάση 5): «σημείο με ακτίνα, αιτία και προαιρετική φωτογραφία. Μετρά ως άβατο μόνο αφού το εγκρίνει ο συντονιστής. Ως τότε μετρά ως «μένει»».
- Decided 22/12/2026: the point starts at the phone's GPS and a tap on the map moves it; reporting only from the sector screen; with no signal the report AND its photo wait on the phone.
- Radius: 25, 50 or 100 m. Reasons: `IMPASSABLE_REASONS` (cliff, fence, vegetation, water, other).
- Who may report: an approved participant whose team has at least one sector in the mission. A replay arriving after the sector finished is still accepted.
- UI strings in `includes/lang/war-room.php`, el and en.
- Version 3.551.0, `DB_SCHEMA_VERSION` 237, `sw.js` `CACHE_VERSION`, CHANGELOG. No AI attribution in commits or PRs. No push without the owner's go-ahead.

## Choices this plan makes where the spec is silent

- A rejected report is kept (`status='rejected'`) but shown nowhere; the reporter gets a notification either way.
- The photo is an ordinary field photo: it appears in the gallery, stays if the report is rejected or deleted, and does not fulfil a pending «στείλε φωτογραφία» order.
- Notifications use the existing configurable code `mission_sector_status`.
- A team sees on its sector screen every approved impassable shape and its own team's pending ones.
- Video is not accepted on a report.

## File Structure

| File | Responsibility |
|---|---|
| `includes/migrations.php`, `sql/schema.sql` | migration 237: report columns |
| `includes/functions-ring-area.php` | create, review, list reports; approved-only figures |
| `mission-impassable-report.php` (new) | team endpoint: GET shapes, POST a report without photo |
| `mission-photo.php` | report that carries a photo |
| `mission-ring-area.php` | coordinator `approve` / `reject` |
| `assets/js/media-queue.js` | report fields in a queued upload |
| `assets/js/war-room-impassable.js` (new) | the team's button, panel and shapes on the sector screen |
| `assets/js/war-room-ring-area.js` | coordinator's pending list and map circles |
| `war-room.php` | markup, CSS, script tag, queue kind `impassable` |

---

### Task 1: Reports in the database and the domain functions

**Files:**
- Modify: `includes/migrations.php`, `sql/schema.sql`, `config.php`, `includes/functions-ring-area.php`, `includes/lang/war-room.php`
- Test: `tests/RingAreaTest.php`

**Interfaces:**
- Produces:
  - `IMPASSABLE_RADII = [25, 50, 100]`
  - `impassableCircle(float $lat, float $lng, int $radiusM): array` (16 `[lat,lng]` points)
  - `impassableReportInput(string $reason, $radius, $lat, $lng): ?array` → `[reason, radius, lat, lng]` typed, or null
  - `impassableMayReport(int $missionId, int $userId): bool`
  - `createImpassableReport(array $mission, int $userId, array $input, ?int $photoId, string $uuid): array` → `['ok'=>bool,'id'=>int,'new'=>bool]` or `['ok'=>false,'error'=>string]`; `$input` is the output of `impassableReportInput`; `$mission` has `id`, `title`, `responsible_user_id`
  - `reviewImpassableReport(array $mission, int $actorId, int $id, bool $approve): bool`
  - `impassablePendingReports(int $missionId): array` → `[id, reason, geo, lat, lng, radius_m, photo_id, user_name, team_label, time]`
  - `impassableShapesForUser(int $missionId, int $userId): array` → `[id, reason, geo, pending]`
  - `computeMissionRingArea()` gains the key `reports`.

- [ ] **Step 1: Write the failing test**

Append to `tests/RingAreaTest.php`, inside the class.

```php
    public function testAReportCountsOnlyAfterApproval(): void
    {
        db()->beginTransaction();
        try {
            $user = (int) dbInsert("INSERT INTO users (name, email, password) VALUES ('rep', 'rep-5b@example.test', 'x')");
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert("INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('5b', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)", [$type]);
            dbInsert("INSERT INTO mission_missing_persons (mission_id, full_name, subject_category, last_seen_lat, last_seen_lng) VALUES (?, 'x', 'elderly', 35.0, 25.0)", [$mid]);
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'A', 1, ?)", [$mid, $user]);
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$team, $mid, $user]);
            $this->assertFalse(impassableMayReport($mid, $user), 'no sector yet');
            $area = (int) dbInsert("INSERT INTO mission_search_areas (mission_id, label, geo) VALUES (?, 'a', '[[35,25],[35.001,25],[35.001,25.001]]')", [$mid]);
            dbInsert("INSERT INTO mission_search_sectors (mission_id, area_id, team_id, label, geo) VALUES (?, ?, ?, 's', '[[35,25],[35.001,25],[35.001,25.001]]')", [$mid, $area, $team]);
            $this->assertTrue(impassableMayReport($mid, $user));

            $mission = ['id' => $mid, 'title' => '5b', 'responsible_user_id' => null];
            $in = impassableReportInput('cliff', '50', '35.0', '25.0');
            $made = createImpassableReport($mission, $user, $in, null, 'uuid-5b-0001');
            $this->assertTrue($made['ok'] && $made['new']);
            $again = createImpassableReport($mission, $user, $in, null, 'uuid-5b-0001');
            $this->assertFalse($again['new'], 'a replay is the same report');
            $this->assertSame($made['id'], $again['id']);

            $sig = ringAreaSignature($mid);
            $this->assertSame(0, computeMissionRingArea($mid)['rows'][0]['blocked_m2']);
            $this->assertCount(1, impassablePendingReports($mid));
            $this->assertTrue(impassableShapesForUser($mid, $user)[0]['pending']);

            $this->assertTrue(reviewImpassableReport($mission, $user, $made['id'], true));
            $this->assertFalse(reviewImpassableReport($mission, $user, $made['id'], false), 'already reviewed');
            $this->assertNotSame($sig, ringAreaSignature($mid));
            $blocked = computeMissionRingArea($mid)['rows'][0]['blocked_m2'];
            // 20 m cells under a 50 m circle: about 7.850 m2, give or take the cells on its edge.
            $this->assertEqualsWithDelta(M_PI * 2500, $blocked, 1600);
            $this->assertSame([], impassablePendingReports($mid));
        } finally {
            db()->rollBack();
        }
    }

    public function testBadReportInputIsRefused(): void
    {
        $this->assertNull(impassableReportInput('lava', 50, 35, 25));
        $this->assertNull(impassableReportInput('cliff', 30, 35, 25));
        $this->assertNull(impassableReportInput('cliff', 50, '', 25));
        $this->assertNull(impassableReportInput('cliff', 50, 0, 0));
    }
```

- [ ] **Step 2: Run it, expect failure**

Run: `C:\xampp\php\php.exe vendor/bin/phpunit --filter RingAreaTest`
Expected: FAIL, `Call to undefined function impassableMayReport()`.

- [ ] **Step 3: Migration 237**

Append after the entry with `'version' => 236` in `includes/migrations.php`:

```php
        [
            'version'     => 237,
            'description' => 'Field reports of impassable ground: a team reports a point, the coordinator approves or rejects. Rows drawn by the coordinator are approved from the start.',
            'up' => function () {
                if (dbFetchOne("SHOW COLUMNS FROM mission_impassable_areas LIKE 'status'")) return;
                dbExecute(
                    "ALTER TABLE mission_impassable_areas
                        ADD COLUMN status VARCHAR(8) NOT NULL DEFAULT 'approved',
                        ADD COLUMN lat DECIMAL(10,7) NULL, ADD COLUMN lng DECIMAL(10,7) NULL,
                        ADD COLUMN radius_m SMALLINT UNSIGNED NULL,
                        ADD COLUMN photo_id INT UNSIGNED NULL,
                        ADD COLUMN client_uuid VARCHAR(64) NULL,
                        ADD COLUMN reviewed_by INT UNSIGNED NULL,
                        ADD COLUMN reviewed_at DATETIME NULL,
                        ADD UNIQUE KEY uk_impassable_report (mission_id, created_by, client_uuid)"
                );
            },
        ],
```

In `sql/schema.sql`, directly after the `CREATE TABLE IF NOT EXISTS mission_impassable_areas (...)` statement add the same `ALTER TABLE ... ;`. In `config.php` set `DB_SCHEMA_VERSION` to 237.

Run: `C:\xampp\php\php.exe tests/migrate-fixture.php` → `236 -> 237`.

- [ ] **Step 4: Domain functions**

In `includes/functions-ring-area.php`, after `deleteImpassableArea()`:

```php
const IMPASSABLE_RADII = [25, 50, 100];

/** A reported point as ground: a 16-sided circle, so it counts like any drawn shape. */
function impassableCircle(float $lat, float $lng, int $radiusM): array {
    $mLng = 111320 * cos(deg2rad($lat));
    $points = [];
    for ($i = 0; $i < 16; $i++) {
        $a = 2 * M_PI * $i / 16;
        $points[] = [round($lat + $radiusM * cos($a) / 111320, 6), round($lng + $radiusM * sin($a) / $mLng, 6)];
    }
    return $points;
}

function impassableReportInput(string $reason, $radius, $lat, $lng): ?array {
    if (!in_array($reason, IMPASSABLE_REASONS, true) || !in_array((int) $radius, IMPASSABLE_RADII, true)) return null;
    if (!is_numeric($lat) || !is_numeric($lng)) return null;
    $lat = (float) $lat;
    $lng = (float) $lng;
    if (abs($lat) > 90 || abs($lng) > 180 || ($lat == 0.0 && $lng == 0.0)) return null;
    return ['reason' => $reason, 'radius' => (int) $radius, 'lat' => $lat, 'lng' => $lng];
}

/** A member of a team that was given a sector here. A queued report may land after the sector is done. */
function impassableMayReport(int $missionId, int $userId): bool {
    return (bool) dbFetchValue(
        "SELECT 1 FROM mission_team_members m
         JOIN mission_search_sectors s ON s.team_id = m.team_id AND s.mission_id = m.mission_id
         WHERE m.mission_id = ? AND m.user_id = ? LIMIT 1",
        [$missionId, $userId]
    );
}

function impassableNotify(array $mission, array $recipientIds, string $messageKey, string $reason, string $actorName): void {
    if (!$recipientIds) return;
    $url = rtrim(BASE_URL, '/') . '/war-room.php?id=' . (int) $mission['id'];
    $langs = getUserLanguages($recipientIds);
    foreach ($recipientIds as $id) {
        $lang = $langs[$id] ?? DEFAULT_LANGUAGE;
        sendNotification($id, t('ring_area.report_notify_title', ['mission' => $mission['title']], $lang),
            t($messageKey, ['name' => $actorName, 'reason' => t('ring_area.reason_' . $reason, [], $lang)], $lang),
            'info', 'mission_sector_status',
            ['url' => $url, 'tag' => 'impassable-' . (int) $mission['id'], 'bannerMission' => (int) $mission['id']]);
    }
}

/** Idempotent on the phone's uuid: a replayed upload or queue item is the same report. */
function createImpassableReport(array $mission, int $userId, array $input, ?int $photoId, string $uuid): array {
    $missionId = (int) $mission['id'];
    if (!preg_match('/^[A-Za-z0-9-]{8,64}$/', $uuid)) return ['ok' => false, 'error' => t('common.invalid_request')];
    $find = fn() => dbFetchValue("SELECT id FROM mission_impassable_areas WHERE mission_id = ? AND created_by = ? AND client_uuid = ?", [$missionId, $userId, $uuid]);
    if ($id = $find()) return ['ok' => true, 'id' => (int) $id, 'new' => false];
    if (!impassableMayReport($missionId, $userId)) return ['ok' => false, 'error' => t('ring_area.report_no_sector')];
    [$createdAt] = resolveEventTimestamp();
    try {
        $id = (int) dbInsert(
            "INSERT INTO mission_impassable_areas (mission_id, reason, geo, created_by, created_at, status, lat, lng, radius_m, photo_id, client_uuid)
             VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?, ?)",
            [$missionId, $input['reason'], json_encode(impassableCircle($input['lat'], $input['lng'], $input['radius'])), $userId, $createdAt,
             $input['lat'], $input['lng'], $input['radius'], $photoId, $uuid]
        );
    } catch (PDOException $e) {
        if ((int) ($e->errorInfo[1] ?? 0) === 1062) return ['ok' => true, 'id' => (int) $find(), 'new' => false];
        throw $e;
    }
    logAudit('report_impassable_area', 'mission_impassable_areas', $id, null, ['mission_id' => $missionId, 'reason' => $input['reason']]);
    $responsible = !empty($mission['responsible_user_id']) ? (int) $mission['responsible_user_id'] : null;
    impassableNotify($mission, getMissionCommandStaffIds($missionId, $responsible, $userId), 'ring_area.report_notify_new',
        $input['reason'], (string) dbFetchValue("SELECT name FROM users WHERE id = ?", [$userId]));
    return ['ok' => true, 'id' => $id, 'new' => true];
}

function reviewImpassableReport(array $mission, int $actorId, int $id, bool $approve): bool {
    $row = dbFetchOne("SELECT reason, created_by FROM mission_impassable_areas WHERE id = ? AND mission_id = ? AND status = 'pending'", [$id, (int) $mission['id']]);
    if (!$row) return false;
    $done = dbExecute(
        "UPDATE mission_impassable_areas SET status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'",
        [$approve ? 'approved' : 'rejected', $actorId, $id]
    );
    if (!$done) return false;
    logAudit($approve ? 'approve_impassable_report' : 'reject_impassable_report', 'mission_impassable_areas', $id, null, ['mission_id' => (int) $mission['id']]);
    if ($row['created_by'] && (int) $row['created_by'] !== $actorId) {
        impassableNotify($mission, [(int) $row['created_by']], $approve ? 'ring_area.report_notify_approved' : 'ring_area.report_notify_rejected', $row['reason'], '');
    }
    return true;
}

function impassablePendingReports(int $missionId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.reason, a.geo, a.lat, a.lng, a.radius_m, a.created_at, p.id AS photo_id, u.name AS user_name, mt.codename, mt.team_number
         FROM mission_impassable_areas a
         LEFT JOIN users u ON u.id = a.created_by
         LEFT JOIN mission_photos p ON p.id = a.photo_id
         LEFT JOIN mission_team_members m ON m.mission_id = a.mission_id AND m.user_id = a.created_by
         LEFT JOIN mission_teams mt ON mt.id = m.team_id
         WHERE a.mission_id = ? AND a.status = 'pending' ORDER BY a.created_at, a.id",
        [$missionId]
    );
    return array_map(fn($r) => [
        'id' => (int) $r['id'], 'reason' => $r['reason'], 'geo' => json_decode($r['geo'], true),
        'lat' => (float) $r['lat'], 'lng' => (float) $r['lng'], 'radius_m' => (int) $r['radius_m'],
        'photo_id' => $r['photo_id'] !== null ? (int) $r['photo_id'] : null, 'user_name' => (string) $r['user_name'],
        'team_label' => $r['team_number'] !== null ? teamLabel($r['codename'], $r['team_number']) : '',
        'time' => date('d/m H:i', strtotime($r['created_at'])),
    ], $rows);
}

/** What a team draws on its sector screen: everything approved, and its own team's reports still waiting. */
function impassableShapesForUser(int $missionId, int $userId): array {
    $rows = dbFetchAll(
        "SELECT a.id, a.reason, a.geo, a.status FROM mission_impassable_areas a
         WHERE a.mission_id = ? AND (a.status = 'approved' OR (a.status = 'pending' AND a.created_by IN (
             SELECT m2.user_id FROM mission_team_members m1
             JOIN mission_team_members m2 ON m2.team_id = m1.team_id
             WHERE m1.mission_id = ? AND m1.user_id = ?)))
         ORDER BY a.id",
        [$missionId, $missionId, $userId]
    );
    return array_map(fn($r) => ['id' => (int) $r['id'], 'reason' => $r['reason'], 'geo' => json_decode($r['geo'], true), 'pending' => $r['status'] === 'pending'], $rows);
}
```

Then, in the same file:
- `ringAreaSignature()`: replace `CRC32(CONCAT(id, reason, geo))` with `CRC32(CONCAT(id, reason, geo, status, COALESCE(photo_id, 0)))`.
- `computeMissionRingArea()`: in the query of `mission_impassable_areas` add `AND status = 'approved'`; add `'reports' => impassablePendingReports($missionId),` to the `$result` array literal.

- [ ] **Step 5: Strings**

In `includes/lang/war-room.php`, next to the `ring_area.*` keys, el then en:

```php
        'ring_area.report_btn' => 'Δεν περνιέται εδώ',
        'ring_area.report_hint' => 'Το σημείο είναι η θέση σας. Πατήστε στον χάρτη για να το μεταφέρετε.',
        'ring_area.report_radius' => 'Ακτίνα',
        'ring_area.report_photo' => 'Φωτογραφία (προαιρετική)',
        'ring_area.report_send' => 'Αποστολή στον συντονιστή',
        'ring_area.report_need_point' => 'Πατήστε στον χάρτη για να βάλετε το σημείο.',
        'ring_area.report_sent' => 'Στάλθηκε. Περιμένει έγκριση.',
        'ring_area.report_queued' => 'Κρατήθηκε στο κινητό. Θα σταλεί όταν βρεθεί σήμα.',
        'ring_area.report_no_sector' => 'Μόνο ομάδα με τομέα μπορεί να κάνει αναφορά.',
        'ring_area.report_photo_only' => 'Μόνο φωτογραφία, όχι βίντεο.',
        'ring_area.report_notify_title' => 'Άβατο έδαφος: {mission}',
        'ring_area.report_notify_new' => 'Ο/Η {name} αναφέρει: {reason}. Περιμένει έγκριση.',
        'ring_area.report_notify_approved' => 'Η αναφορά σας ({reason}) εγκρίθηκε.',
        'ring_area.report_notify_rejected' => 'Η αναφορά σας ({reason}) δεν εγκρίθηκε.',
        'ring_area.pending_title' => 'Αναφορές ομάδων προς έγκριση',
        'ring_area.approve' => 'Έγκριση',
        'ring_area.reject' => 'Απόρριψη',
        'ring_area.show' => 'Δείξε',
        'ring_area.photo' => 'Φωτογραφία',
        'ring_area.waiting' => 'Περιμένει έγκριση',
```

```php
        'ring_area.report_btn' => 'Impassable here',
        'ring_area.report_hint' => 'The point is your position. Tap the map to move it.',
        'ring_area.report_radius' => 'Radius',
        'ring_area.report_photo' => 'Photo (optional)',
        'ring_area.report_send' => 'Send to the coordinator',
        'ring_area.report_need_point' => 'Tap the map to set the point.',
        'ring_area.report_sent' => 'Sent. Waiting for approval.',
        'ring_area.report_queued' => 'Kept on the phone. It will be sent when there is signal.',
        'ring_area.report_no_sector' => 'Only a team with a sector can report.',
        'ring_area.report_photo_only' => 'Photo only, no video.',
        'ring_area.report_notify_title' => 'Impassable ground: {mission}',
        'ring_area.report_notify_new' => '{name} reports: {reason}. Waiting for approval.',
        'ring_area.report_notify_approved' => 'Your report ({reason}) was approved.',
        'ring_area.report_notify_rejected' => 'Your report ({reason}) was not approved.',
        'ring_area.pending_title' => 'Team reports to approve',
        'ring_area.approve' => 'Approve',
        'ring_area.reject' => 'Reject',
        'ring_area.show' => 'Show',
        'ring_area.photo' => 'Photo',
        'ring_area.waiting' => 'Waiting for approval',
```

- [ ] **Step 6: Run the tests, then commit**

Run: `C:\xampp\php\php.exe vendor/bin/phpunit` → all pass.
`git add -A && git commit -m "feat: team reports of impassable ground, counted after approval"`

---

### Task 2: Endpoints

**Files:**
- Create: `mission-impassable-report.php`
- Modify: `mission-photo.php`, `mission-ring-area.php`, `includes/auth.php`
- Test: `tests/RingAreaTest.php` (and `tests/GuestAccessTest.php` must stay green)

**Interfaces:**
- Consumes: Task 1.
- Produces:
  - `GET mission-impassable-report.php?mission_id=` → `{ok, shapes:[{id,reason,geo,pending}]}`
  - `POST mission-impassable-report.php` `mission_id, csrf_token, reason, radius, lat, lng, client_uuid, reported_at` → `{ok, shapes}` / `{ok:false, error, csrf?}`
  - `POST mission-photo.php` upload with extra `imp_reason, imp_radius, imp_lat, imp_lng`
  - `POST mission-ring-area.php` `action=approve|reject, id`

- [ ] **Step 1: Failing test**

```php
    public function testTheReportEndpointsAreWired(): void
    {
        $root = dirname(__DIR__);
        $this->assertContains('mission-impassable-report.php', WAR_ROOM_ACTION_SCRIPTS);
        $this->assertStringContainsString('createImpassableReport(', file_get_contents("$root/mission-impassable-report.php"));
        $this->assertStringContainsString('createImpassableReport(', file_get_contents("$root/mission-photo.php"));
        $this->assertStringContainsString('reviewImpassableReport(', file_get_contents("$root/mission-ring-area.php"));
    }
```

Run, expect FAIL.

- [ ] **Step 2: `mission-impassable-report.php`**

```php
<?php
/**
 * VolunteerOps - «Δεν περνιέται εδώ» (SAR phase 5b). A team reads the impassable shapes
 * and sends a report without a photo; one with a photo goes through mission-photo.php.
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/includes/functions-ring-area.php';
requireLogin();

header('Content-Type: application/json');
header('Cache-Control: no-store');

$userId = (int) getCurrentUserId();
$missionId = (int) (isPost() ? post('mission_id') : get('mission_id'));
$mission = dbFetchOne(
    "SELECT id, title, status, show_in_ops, responsible_user_id FROM missions WHERE id = ? AND deleted_at IS NULL",
    [$missionId]
);
if (!$mission || $mission['status'] !== STATUS_OPEN || empty($mission['show_in_ops'])) {
    echo json_encode(['ok' => false, 'error' => t('common.mission_not_found_or_inactive')]);
    exit;
}
$approved = (bool) dbFetchValue(
    "SELECT COUNT(*) FROM participation_requests pr JOIN shifts s ON s.id = pr.shift_id
     WHERE s.mission_id = ? AND pr.volunteer_id = ? AND pr.status = ?",
    [$missionId, $userId, PARTICIPATION_APPROVED]
);
if (!$approved && !canManageActionRoom($mission['responsible_user_id'] ? (int) $mission['responsible_user_id'] : null, $userId)) {
    echo json_encode(['ok' => false, 'error' => t('common.no_access_action_room')]);
    exit;
}

if (isPost()) {
    if (!isValidCsrfToken($_SESSION['csrf_token'] ?? null, $_POST['csrf_token'] ?? null)) {
        // `csrf`: the offline queue keeps the report and sends it after a reload.
        echo json_encode(['ok' => false, 'csrf' => true, 'error' => t('common.invalid_request')]);
        exit;
    }
    $input = impassableReportInput((string) post('reason'), post('radius'), post('lat'), post('lng'));
    $made = $input ? createImpassableReport($mission, $userId, $input, null, (string) post('client_uuid'))
        : ['ok' => false, 'error' => t('common.invalid_request')];
    if (!$made['ok']) {
        echo json_encode($made);
        exit;
    }
}
echo json_encode(['ok' => true, 'shapes' => impassableShapesForUser($missionId, $userId)]);
```

In `includes/auth.php`, add `'mission-impassable-report.php',` to `WAR_ROOM_ACTION_SCRIPTS` after `'mission-sector-coverage.php',` with the comment `// «Δεν περνιέται εδώ» (SAR phase 5b): the sector screen's GET and POST.`

- [ ] **Step 3: `mission-photo.php`**

Add `require_once __DIR__ . '/includes/functions-ring-area.php';` after the bootstrap require.

Inside `if ($action === 'upload')`, immediately after `$clientUuid` has been validated (before `$storedByUuid`):

```php
    // «Δεν περνιέται εδώ» with a photo (SAR phase 5b): refused before anything is stored.
    $report = null;
    if ((string) post('imp_reason') !== '') {
        $report = impassableReportInput((string) post('imp_reason'), post('imp_radius'), post('imp_lat'), post('imp_lng'));
        if (!$report || $clientUuid === '') {
            echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
            exit;
        }
        if (!impassableMayReport($missionId, (int) $userId)) {
            echo json_encode(['ok' => false, 'error' => t('ring_area.report_no_sector')]);
            exit;
        }
    }
```

In the duplicate branch `if ($already) {` (the one before the file checks), before its `echo`:

```php
            // The photo landed but the report may not have: same uuid, so this is safe to repeat.
            if ($report) createImpassableReport($mission, (int) $userId, $report, (int) $already['id'], $clientUuid);
```

After `$mediaType` is decided:

```php
    if ($report && $mediaType !== 'photo') {
        echo json_encode(['ok' => false, 'error' => t('ring_area.report_photo_only')]);
        exit;
    }
```

Directly after the `logAudit('upload_mission_photo', ...)` line:

```php
    // A report's photo answers no «send a photo» order and is announced as a report.
    if ($report) {
        createImpassableReport($mission, (int) $userId, $report, (int) $photoId, $clientUuid);
    }
```

Change `$fulfilled = dbExecute(` to `$fulfilled = $report ? 0 : dbExecute(`, and `if ($isPoi) {` before `notifyPoiReported` to:

```php
    if ($report) {
        // createImpassableReport() has told command already.
    } elseif ($isPoi) {
```

- [ ] **Step 4: `mission-ring-area.php`**

Add `title` to the mission SELECT. Replace the `elseif (post('action') !== 'delete' ...)` branch with:

```php
    } elseif (in_array(post('action'), ['approve', 'reject'], true)) {
        // Somebody else may have decided it a moment ago: answer with what is true now.
        reviewImpassableReport($mission, $userId, (int) post('id'), post('action') === 'approve');
    } elseif (post('action') !== 'delete' || !deleteImpassableArea($missionId, (int) post('id'))) {
        echo json_encode(['ok' => false, 'error' => t('common.invalid_request')]);
        exit;
    }
```

- [ ] **Step 5: Run all PHP tests, commit**

Run: `C:\xampp\php\php.exe vendor/bin/phpunit` → all pass.
`git add -A && git commit -m "feat: endpoints for impassable reports and their approval"`

---

### Task 3: The offline queue carries a report

**Files:**
- Modify: `assets/js/media-queue.js`, `war-room.php`
- Test: `tests/js/media-queue.test.js`

**Interfaces:**
- Produces:
  - `VoMediaQueue.makeSpec({..., report: {reason, radius, lat, lng}})` → `spec.report` (null otherwise)
  - queue item `{kind:'media', ..., report: true}`
  - queue item `{kind:'impassable', reason, radius, lat, lng, uuid, at}`
  - global `impassableReportSent()` is called after a queued report goes out (Task 4 defines it).

- [ ] **Step 1: Failing test** (append; `entries`, `makeSpec`, `buildFormData` are already in the file)

```js
test('a report travels with its photo, first time and replayed', () => {
    const file = new Blob(['x'], {type: 'image/jpeg'});
    const report = {reason: 'cliff', radius: 50, lat: 35.1, lng: 25.2};
    const spec = makeSpec({missionId: 7, file, report});
    for (const queued of [false, true]) {
        const form = entries(buildFormData(spec, 'tok', queued));
        assert.equal(form.imp_reason, 'cliff');
        assert.equal(form.imp_radius, '50');
        assert.equal(form.imp_lat, '35.1');
        assert.equal(form.imp_lng, '25.2');
    }
    assert.equal(entries(buildFormData(makeSpec({missionId: 7, file}), 'tok', false)).imp_reason, undefined);
});
```

Run: `node --test tests/js/media-queue.test.js` → FAIL.

- [ ] **Step 2: `media-queue.js`**

In `makeSpec`, after `note: o.note || '',` add `report: o.report || null,`. In `buildFormData`, after the `if (spec.isPoi) {...}` block:

```js
        if (spec.report) {
            data.append('imp_reason', spec.report.reason);
            data.append('imp_radius', String(spec.report.radius));
            data.append('imp_lat', String(spec.report.lat));
            data.append('imp_lng', String(spec.report.lng));
        }
```

- [ ] **Step 3: `war-room.php`**

In `keepMediaForLater`, add `report: !!spec.report` to the `enqueueAction({kind: 'media', ...})` object.

In `afterQueuedMediaSent`, as its first statement:

```js
    // A report's photo is also an ordinary field photo: the gallery poll shows it.
    if (item.report) { if (typeof impassableReportSent === 'function') impassableReportSent(); return; }
```

In `sendQueuedItem`, next to the `case_found` line:

```js
    // «Δεν περνιέται εδώ» without a photo (SAR phase 5b); the uuid makes a replay harmless.
    if (item.kind === 'impassable') {
        return postQueuedForm('mission-impassable-report.php', {
            mission_id: String(WR_MISSION_ID), reason: item.reason, radius: String(item.radius),
            lat: String(item.lat), lng: String(item.lng), client_uuid: item.uuid, reported_at: item.at
        }).then(result => {
            if (result && result.csrf) return null;
            if (result && result.ok && typeof impassableReportSent === 'function') impassableReportSent(result.shapes);
            return result;
        });
    }
```

- [ ] **Step 4: Run tests, commit**

`node --test tests/js/*.test.js` → all pass. `git add -A && git commit -m "feat: queue impassable reports without signal"`

---

### Task 4: The team's button on the sector screen

**Files:**
- Create: `assets/js/war-room-impassable.js`
- Modify: `war-room.php` (markup `#sectorScreen`, CSS, script tag), `assets/js/war-room-sector-screen.js`
- Test: `tests/RingAreaTest.php`

**Interfaces:**
- Consumes: `sectorScreenState` (`.map`, `.fix`), `sendMediaOrQueue(spec, onProgress)`, `compressPhotoForUpload(file)`, `enqueueAction`, `postQueuedForm`, `opToast(text, {ms})`, `WR_IS_IOS`, `VoMediaQueue.newMediaId()`.
- Produces: `impassableScreenReset()`, `impassableScreenLoad()`, `impassableReportSent(shapes?)`.

- [ ] **Step 1: Failing test**

```php
    public function testTheSectorScreenHasTheReportButton(): void
    {
        $page = \WarRoomSource::full();
        foreach (['data-block="open"', 'id="sectorBlockForm"', 'data-block="send"', 'war-room-impassable.js'] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
    }
```

Run, expect FAIL.

- [ ] **Step 2: Markup, CSS, script**

In `war-room.php`, inside `#sectorScreenActions`, between the clue button and the step button:

```php
        <button type="button" class="btn btn-outline-warning" data-block="open"><i class="bi bi-slash-circle me-1"></i><?= t('ring_area.report_btn') ?></button>
```

After the `#sectorScreenActions` div:

```php
    <div class="wr-sector-block" id="sectorBlockForm" hidden>
        <div class="small mb-2"><?= t('ring_area.report_hint') ?></div>
        <select class="form-select mb-2" id="sectorBlockReason">
            <?php foreach (['cliff', 'fence', 'vegetation', 'water', 'other'] as $reason): ?>
                <option value="<?= $reason ?>"><?= t('ring_area.reason_' . $reason) ?></option>
            <?php endforeach; ?>
        </select>
        <div class="d-flex align-items-center gap-2 mb-2">
            <span class="small"><?= t('ring_area.report_radius') ?></span>
            <?php foreach ([25, 50, 100] as $radius): ?>
                <input type="radio" class="btn-check" name="sectorBlockRadius" id="sectorBlockRadius<?= $radius ?>" value="<?= $radius ?>" <?= $radius === 50 ? 'checked' : '' ?>>
                <label class="btn btn-outline-light flex-fill" for="sectorBlockRadius<?= $radius ?>"><?= $radius ?> m</label>
            <?php endforeach; ?>
        </div>
        <label class="form-label small mb-1" for="sectorBlockPhoto"><?= t('ring_area.report_photo') ?></label>
        <input type="file" class="form-control mb-2" id="sectorBlockPhoto" accept="image/*">
        <button type="button" class="btn btn-warning w-100" data-block="send"><?= t('ring_area.report_send') ?></button>
        <button type="button" class="btn btn-link text-light w-100" data-block="cancel"><?= t('sector.finish.back') ?></button>
    </div>
```

CSS: in the rule `.wr-sector[hidden], ... { display: none; }` add `.wr-sector-block[hidden]`; change `.wr-sector-actions .btn { flex: 1; min-height: 48px; }` to `.wr-sector-actions .btn { flex: 1; min-height: 48px; line-height: 1.2; }`; add:

```css
    /* The map stays above, so the point can be moved while the form is open. */
    .wr-sector-block { max-height: 55%; overflow-y: auto; padding: 8px 12px calc(env(safe-area-inset-bottom, 0px) + 12px); }
    .wr-sector-block .form-label { color: #fff; }
```

Script tag: after the `war-room-sector-screen.js` tag add the same line for `war-room-impassable.js`.

- [ ] **Step 3: `assets/js/war-room-impassable.js`**

```js
/*
 * «Δεν περνιέται εδώ» on the sector screen (SAR phase 5b): a point, a radius, a reason,
 * perhaps a photo. It waits on the phone when there is no signal.
 */
let impassableDraft = null;   // {point: [lat, lng] | null, layer}
let impassableShapes = [];
let impassableShapesLayer = null;

function impassableRadius() {
    return Number(document.querySelector('[name="sectorBlockRadius"]:checked').value);
}

function impassableDrawDraft() {
    const d = impassableDraft;
    if (!d) return;
    d.layer.clearLayers();
    if (!d.point) return;
    L.circle(d.point, {radius: impassableRadius(), color: '#ffc107', weight: 3, fillOpacity: 0.3, interactive: false}).addTo(d.layer);
    L.circleMarker(d.point, {radius: 6, color: '#000', weight: 2, fillColor: '#ffc107', fillOpacity: 1, interactive: false}).addTo(d.layer);
}

function impassableTap(e) {
    if (!impassableDraft) return;
    impassableDraft.point = [e.latlng.lat, e.latlng.lng];
    impassableDrawDraft();
}

function impassableOpen() {
    const st = sectorScreenState;
    if (!st) return;
    impassableScreenReset();
    impassableDraft = {point: st.fix ? [st.fix.latitude, st.fix.longitude] : null, layer: L.layerGroup().addTo(st.map), map: st.map};
    document.getElementById('sectorBlockForm').hidden = false;
    document.getElementById('sectorScreenActions').hidden = true;
    document.getElementById('sectorScreenNow').hidden = true;
    if (!WR_IS_IOS) document.getElementById('sectorBlockPhoto').setAttribute('capture', 'environment');
    st.map.invalidateSize();
    st.map.on('click', impassableTap);
    if (impassableDraft.point) st.map.setView(impassableDraft.point, Math.max(st.map.getZoom(), 17));
    impassableDrawDraft();
}

function impassableScreenReset() {
    const form = document.getElementById('sectorBlockForm');
    if (!form) return;
    const d = impassableDraft;
    impassableDraft = null;
    if (d) { d.map.off('click', impassableTap); d.layer.remove(); }
    if (!form.hidden) {
        form.hidden = true;
        document.getElementById('sectorScreenActions').hidden = false;
        document.getElementById('sectorScreenNow').hidden = false;
        if (sectorScreenState) sectorScreenState.map.invalidateSize();
    }
    document.getElementById('sectorBlockPhoto').value = '';
}

function impassableDrawShapes() {
    const st = sectorScreenState;
    if (!st) return;
    if (impassableShapesLayer) impassableShapesLayer.remove();
    impassableShapesLayer = L.layerGroup().addTo(st.map);
    impassableShapes.forEach(s => {
        L.polygon(s.geo, {color: s.pending ? '#ffc107' : '#adb5bd', weight: 2, dashArray: '4 4', fillOpacity: s.pending ? 0.15 : 0.45})
            .bindTooltip(escapeHtml(t('ring_area.reason_' + s.reason) + (s.pending ? ' · ' + t('ring_area.waiting') : '')), {sticky: true})
            .addTo(impassableShapesLayer);
    });
}

function impassableScreenLoad() {
    if (!sectorScreenState) return;
    impassableDrawShapes(); // the last known ones, also with no signal
    fetch('mission-impassable-report.php?mission_id=' + WR_MISSION_ID).then(r => r.json())
        .then(data => { if (data.ok) { impassableShapes = data.shapes; impassableDrawShapes(); } }).catch(() => {});
}

// Also called by the offline queue when a waiting report goes out.
function impassableReportSent(shapes) {
    if (shapes) { impassableShapes = shapes; impassableDrawShapes(); } else impassableScreenLoad();
}

function impassableDone(message) {
    impassableScreenReset();
    opToast(t(message), {ms: 6000});
}

function impassableSend() {
    const d = impassableDraft;
    const st = sectorScreenState;
    if (!d || !st) return;
    if (!d.point) { alert(t('ring_area.report_need_point')); return; }
    const report = {reason: document.getElementById('sectorBlockReason').value, radius: impassableRadius(), lat: d.point[0], lng: d.point[1]};
    const at = new Date().toISOString();
    const file = document.getElementById('sectorBlockPhoto').files[0];
    const button = document.querySelector('[data-block="send"]');
    button.disabled = true;
    const finish = () => { button.disabled = false; };

    if (file) {
        const fix = st.fix ? {lat: st.fix.latitude, lng: st.fix.longitude, acc: st.fix.accuracy} : null;
        compressPhotoForUpload(file).then(finalFile => {
            const spec = VoMediaQueue.makeSpec({missionId: WR_MISSION_ID, file: finalFile, fix, capturedAt: at, report});
            return sendMediaOrQueue(spec, () => {});
        }).then(outcome => {
            if (outcome.queued) impassableDone('ring_area.report_queued');
            else if (outcome.result && outcome.result.ok) { impassableDone('ring_area.report_sent'); impassableScreenLoad(); }
            else alert(outcome.saveFailed ? t('media.save_failed') : ((outcome.result && outcome.result.error) || t('common.send_failed')));
        }).finally(finish);
        return;
    }

    const item = {kind: 'impassable', ...report, uuid: VoMediaQueue.newMediaId(), at};
    const keep = () => { enqueueAction(item); impassableDone('ring_area.report_queued'); };
    if (navigator.onLine === false) { keep(); finish(); return; }
    postQueuedForm('mission-impassable-report.php', {
        mission_id: String(WR_MISSION_ID), reason: item.reason, radius: String(item.radius),
        lat: String(item.lat), lng: String(item.lng), client_uuid: item.uuid
    }).then(result => {
        if (!result || result.networkError || result.csrf) keep();
        else if (!result.ok) alert(result.error || t('common.send_failed'));
        else { impassableReportSent(result.shapes); impassableDone('ring_area.report_sent'); }
    }).finally(finish);
}

document.getElementById('sectorScreen')?.addEventListener('click', event => {
    const btn = event.target.closest('[data-block]');
    if (!btn) return;
    if (btn.dataset.block === 'open') impassableOpen();
    else if (btn.dataset.block === 'cancel') impassableScreenReset();
    else if (btn.dataset.block === 'send') impassableSend();
});
document.querySelectorAll('[name="sectorBlockRadius"]').forEach(r => r.addEventListener('change', impassableDrawDraft));
```

- [ ] **Step 4: Hooks in `war-room-sector-screen.js`**

- `sectorScreenClose()`: after `if (!st) return;` add `if (typeof impassableScreenReset === 'function') impassableScreenReset();` (before `sectorScreenState = null`).
- `sectorScreenCoverage()`: after `if (!st || document.hidden) return;` add `if (typeof impassableScreenLoad === 'function') impassableScreenLoad();`
- `sectorFinishOpen()`: before `sectorScreenShowForm(true);` add `if (typeof impassableScreenReset === 'function') impassableScreenReset();`

- [ ] **Step 5: Check and commit**

`node --check assets/js/war-room-impassable.js`; `C:\xampp\php\php.exe vendor/bin/phpunit`; `node --test tests/js/*.test.js` → pass.
`git add -A && git commit -m "feat: team reports impassable ground from the sector screen"`

---

### Task 5: The coordinator approves

**Files:**
- Modify: `war-room.php` (markup in `#ringAreaBox`), `assets/js/war-room-ring-area.js`
- Test: `tests/RingAreaTest.php`

**Interfaces:**
- Consumes: `data.reports` (Task 1), `action=approve|reject` (Task 2).

- [ ] **Step 1: Failing test**

In `testTheSectorScreenHasTheReportButton` add `'id="ringAreaReports"'` to the needles. Run, expect FAIL.

- [ ] **Step 2: Markup**

First child of `#ringAreaBox`: `<div id="ringAreaReports"></div>`

- [ ] **Step 3: `war-room-ring-area.js`**

In `ringAreaRender()`, at the start (after `const d = ringAreaData;`):

```js
    const reports = d.reports || [];
    document.getElementById('ringAreaReports').innerHTML = reports.length
        ? `<div class="alert alert-warning py-2 px-2 small mb-2"><div class="fw-semibold mb-1">${escapeHtml(t('ring_area.pending_title'))}</div>${reports.map(r => `
            <div class="border-top pt-1 mt-1">
                <div><strong>${escapeHtml(t('ring_area.reason_' + r.reason))}</strong> · ${r.radius_m} m · ${escapeHtml([r.team_label, r.user_name, r.time].filter(Boolean).join(' · '))}</div>
                <div class="d-flex gap-1 flex-wrap mt-1">
                    <button type="button" class="btn btn-sm btn-success" data-ring-review="approve" data-id="${r.id}">${escapeHtml(t('ring_area.approve'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-danger" data-ring-review="reject" data-id="${r.id}">${escapeHtml(t('ring_area.reject'))}</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-ring-show="${r.id}">${escapeHtml(t('ring_area.show'))}</button>
                    ${r.photo_id ? `<a class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener" href="mission-photo-view.php?id=${r.photo_id}">${escapeHtml(t('ring_area.photo'))}</a>` : ''}
                </div>
            </div>`).join('')}</div>` : '';
```

In `ringAreaRenderLayer()`, after the `blocked.forEach`:

```js
    (ringAreaData.reports || []).forEach(r => {
        L.polygon(r.geo, {color: '#fd7e14', weight: 3, dashArray: '6 4', fillOpacity: 0.15})
            .bindTooltip(escapeHtml(t('ring_area.reason_' + r.reason) + ' · ' + t('ring_area.waiting')), {sticky: true}).addTo(ringAreaLayer);
    });
```

Add:

```js
function ringAreaReview(action, id) {
    const body = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action, id});
    fetch('mission-ring-area.php', {method: 'POST', body}).then(r => r.json())
        .then(data => { if (data.ok) ringAreaApply(data); else alert(data.error || t('common.send_failed')); })
        .catch(() => alert(t('common.send_failed')));
}

function ringAreaShow(id) {
    const r = (ringAreaData.reports || []).find(x => x.id === id);
    if (!r || !map) return;
    map.fitBounds(L.latLngBounds(r.geo), {maxZoom: 17, padding: [40, 40]});
    document.getElementById('warRoomMap')?.scrollIntoView({block: 'center'});
}
```

Extend the `#ringAreaBox` click handler, first in its chain:

```js
    const review = event.target.closest('[data-ring-review]');
    const show = event.target.closest('[data-ring-show]');
    if (review) { ringAreaReview(review.dataset.ringReview, Number(review.dataset.id)); return; }
    if (show) { ringAreaShow(Number(show.dataset.ringShow)); return; }
```

Change `setInterval(ringAreaLoad, 60000);` to `setInterval(ringAreaLoad, 30000);` so a report shows soon after its notification.

- [ ] **Step 4: Tests, commit**

All PHP and JS tests pass. `git add -A && git commit -m "feat: coordinator approves or rejects impassable reports"`

---

### Task 6: Browser check and version 3.551.0

- [ ] **Step 1:** Copy the changed files to `C:\Users\user\Desktop\volunteerops` (XAMPP serves that copy). Create temporary local test data (admin, a two-person team with an assigned sector, a missing person, rings on) with throwaway passwords; delete it all afterwards.
- [ ] **Step 2:** As a member at 375 px: open the sector screen, «Δεν περνιέται εδώ», tap the map, send without photo → toast, orange dashed circle. Send with a photo → same, and the photo is in the gallery.
- [ ] **Step 3:** Offline (override `navigator.onLine` or block requests): send one with and one without photo → queue banner; restore → both arrive once.
- [ ] **Step 4:** As coordinator: both listed, figures unchanged; «Έγκριση» changes «Άβατο»; «Απόρριψη» removes the other; photo link opens. The member's screen shows the approved shape grey.
- [ ] **Step 5:** `config.php` 3.551.0, `sw.js` `vo-v3.551.0`, CHANGELOG:

```markdown
### v3.551.0 - 2026-12-22 (Latest)
- Feature: «Δεν περνιέται εδώ» on the sector screen. A team reports impassable ground (point, radius, reason, photo), also with no signal.
- Feature: the coordinator approves or rejects each report; only approved ones are counted out of the search rings.
- Database: migration 237 adds columns to one table; it runs on the first page load.
```

- [ ] **Step 6:** Full PHPUnit and `node --test`, commit `v3.551.0: team reports of impassable ground`.
