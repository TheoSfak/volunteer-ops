# SAR Phase 2: Tactic per Sector Assignment, Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Giving a sector to a team happens in one window that says how to search it (sweep or village), how big it is and roughly how long it takes; a lookout post can be sent from the map menu.

**Architecture:** Two NULLable columns on `mission_search_sectors` (`tactic`, `spacing_m`), written through the existing `assignMissionSector()`. Pure helpers live in a new `includes/functions-sector-tactic.php`. The two inline team selects (map popup, sector list) are replaced by one "Assign" button that opens a modal. A lookout post is an ordinary point dispatch with a ready title.

**Tech Stack:** PHP 8.2, MySQL, Leaflet, Bootstrap 5 modal, vanilla JS in `war-room.php`, PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-22-sar-sectors-design.md`, Phase 2.

## Differences from the spec (decided while planning)

- **Hasty search moves to Phase 4** (Theodore, 2026-12-22): it needs the line drawing tool. So `hasty`, `path` and the hasty speed are not built here.
- `lane_width_m` and `lane_bearing` are added by Phase 3, which is the first to use them.
- A **sweep on an area marked "mountain" keeps "mountain"** for coverage. The spec says sweep counts as rural; rural's 25 m sweep radius would overstate coverage on a mountain (15 m).

## Global Constraints

- Every user-facing string exists in Greek and English (`includes/lang/war-room.php`). The settings page is Greek only, as it is today.
- Old sectors and scenario sectors (no `tactic`) behave exactly as today.
- Defaults, all assumptions to confirm in the field: spacing clear 15 m, medium 10 m, dense 5 m; sweep speed 1.5 km/h; warning above 490 stremmata. The warning never blocks.
- No time estimate for village.
- A new `WR_BOOT` key is read by exactly one variable (`tests/WarRoomBootTest.php`).
- Commit messages carry no AI attribution line.
- PHP is `C:\xampp\php\php.exe`. Before PHPUnit, after adding the migration: `C:\xampp\php\php.exe tests/migrate-fixture.php`.
- Branch: `feat/sar-sector-tactics` (cut from `origin/main` at v3.546.0; this plan is its first commit). `git fetch` and check `main` has not moved before starting.
- Baseline at v3.546.0: PHPUnit 2647 pass, `node --test tests/js/*.test.js` 727 pass.

## File Structure

| File | Responsibility |
|---|---|
| `includes/functions-sector-tactic.php` (new) | tactic validation, coverage terrain, instruction text, settings values |
| `includes/migrations.php`, `config.php`, `sql/schema.sql` | the two columns (migration 233) |
| `includes/functions-warroom.php` | assign, notify, sector payload, coverage |
| `includes/functions-coverage-heat.php` | coverage terrain per sector |
| `mission-sector.php` | `assign` reads `tactic`, `spacing_m` |
| `war-room.php` | boot value, assign modal, team card, post menu item |
| `assets/js/war-room-utils.js` | `sectorSweepMinutes()` |
| `settings.php` | five settings |
| `tests/SectorTacticTest.php` (new) | server behaviour |

---

### Task 1: Columns and pure helpers

**Files:**
- Create: `includes/functions-sector-tactic.php`, `tests/SectorTacticTest.php`
- Modify: `config.php:15`, `includes/migrations.php` (end of `$migrations`), `sql/schema.sql` (next to the `travel_mode` ALTERs, ~line 3754), `includes/functions-warroom.php` (top, with the other `require_once`), `includes/functions-coverage-heat.php` (top)

**Interfaces (produces):**
- `sectorTacticInput(?string $tactic, ?string $spacing): array` → `['ok'=>bool,'tactic'=>?string,'spacing_m'=>?int,'error'=>string]`
- `sectorCoverageTerrain(?string $tactic, ?string $areaTerrain): ?string`
- `sectorTacticInstruction(?string $tactic, $spacingM, ?string $lang = null): ?string`
- `sectorSearchConfig(): array` → `['spacing'=>['clear'=>int,'medium'=>int,'dense'=>int],'sweepSpeedKmh'=>float,'warnM2'=>int]`

- [ ] **Step 1: Write the failing test** `tests/SectorTacticTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** How a sector is to be searched: validation, what coverage measures it as, what the team is told. */
final class SectorTacticTest extends TestCase
{
    public function testInput(): void
    {
        $this->assertSame(['ok' => true, 'tactic' => null, 'spacing_m' => null], sectorTacticInput(null, null));
        $this->assertSame(['ok' => true, 'tactic' => null, 'spacing_m' => null], sectorTacticInput('', '10'));
        $this->assertSame(['ok' => true, 'tactic' => 'village', 'spacing_m' => null], sectorTacticInput('village', '10'));
        $this->assertSame(['ok' => true, 'tactic' => 'sweep', 'spacing_m' => 10], sectorTacticInput('sweep', '10'));
        foreach ([['sweep', ''], ['sweep', '0'], ['sweep', '51'], ['sweep', 'x'], ['hasty', '10'], ['nonsense', null]] as [$t, $s]) {
            $this->assertFalse(sectorTacticInput($t, $s)['ok'], "$t/$s");
        }
    }

    public function testCoverageTerrain(): void
    {
        $this->assertSame('urban', sectorCoverageTerrain('village', 'mountain'));
        $this->assertSame('urban', sectorCoverageTerrain('village', null));
        $this->assertSame('rural', sectorCoverageTerrain('sweep', 'urban'));
        $this->assertSame('rural', sectorCoverageTerrain('sweep', null));
        $this->assertSame('mountain', sectorCoverageTerrain('sweep', 'mountain'));
        $this->assertSame('urban', sectorCoverageTerrain(null, 'urban'));
        $this->assertNull(sectorCoverageTerrain(null, null));
    }

    public function testInstruction(): void
    {
        $this->assertNull(sectorTacticInstruction(null, null));
        $this->assertStringContainsString('10', (string) sectorTacticInstruction('sweep', 10, 'el'));
        $this->assertSame(t('sector.tactic.village_instruction', [], 'en'), sectorTacticInstruction('village', null, 'en'));
    }

    public function testDefaultConfig(): void
    {
        $c = sectorSearchConfig();
        $this->assertSame(['clear', 'medium', 'dense'], array_keys($c['spacing']));
        $this->assertGreaterThan(0, $c['sweepSpeedKmh']);
        $this->assertGreaterThan(0, $c['warnM2']);
    }
}
```

- [ ] **Step 2:** `C:\xampp\php\php.exe vendor/bin/phpunit tests/SectorTacticTest.php` → 4 errors, "Call to undefined function".

- [ ] **Step 3: Create** `includes/functions-sector-tactic.php`:

```php
<?php
/**
 * How a search sector is to be searched (SAR phase 2): the tactic, the gap between
 * searchers, what Verified Coverage measures it as, and the settings behind the window.
 */

const SECTOR_TACTICS = ['sweep', 'village'];
const SECTOR_SPACING_MAX_M = 50;

function sectorTacticInput(?string $tactic, ?string $spacing): array {
    if ($tactic === null || $tactic === '') {
        return ['ok' => true, 'tactic' => null, 'spacing_m' => null];
    }
    if (!in_array($tactic, SECTOR_TACTICS, true)) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    if ($tactic !== 'sweep') {
        return ['ok' => true, 'tactic' => $tactic, 'spacing_m' => null];
    }
    $metres = ctype_digit((string) $spacing) ? (int) $spacing : 0;
    if ($metres < 1 || $metres > SECTOR_SPACING_MAX_M) {
        return ['ok' => false, 'error' => t('common.invalid_request')];
    }
    return ['ok' => true, 'tactic' => 'sweep', 'spacing_m' => $metres];
}

/** The terrain coverage measures a sector as. Without a tactic, the area's own choice. */
function sectorCoverageTerrain(?string $tactic, ?string $areaTerrain): ?string {
    if ($tactic === 'village') {
        return 'urban';
    }
    if ($tactic === 'sweep') {
        // A mountain stays a mountain: rural's wider sweep radius would overstate the coverage.
        return $areaTerrain === 'mountain' ? 'mountain' : 'rural';
    }
    return $areaTerrain;
}

/** What the team is told to do, or null for a sector with no tactic. */
function sectorTacticInstruction(?string $tactic, $spacingM, ?string $lang = null): ?string {
    if ($tactic === 'sweep') {
        return t('sector.tactic.sweep_instruction', ['m' => (int) $spacingM], $lang);
    }
    if ($tactic === 'village') {
        return t('sector.tactic.village_instruction', [], $lang);
    }
    return null;
}

function sectorSearchConfig(): array {
    $metres = fn(string $key, int $default): int => max(1, min(SECTOR_SPACING_MAX_M, (int) getSetting($key, (string) $default) ?: $default));
    return [
        'spacing' => [
            'clear'  => $metres('war_room_spacing_clear_m', 15),
            'medium' => $metres('war_room_spacing_medium_m', 10),
            'dense'  => $metres('war_room_spacing_dense_m', 5),
        ],
        'sweepSpeedKmh' => max(0.5, min(6.0, (float) getSetting('war_room_sweep_speed_kmh', '1.5') ?: 1.5)),
        'warnM2'        => max(50, min(5000, (int) getSetting('war_room_sector_warn_stremmata', '490') ?: 490)) * 1000,
    ];
}
```

Add `require_once __DIR__ . '/functions-sector-tactic.php';` to `includes/functions-warroom.php` and `includes/functions-coverage-heat.php`.

Add to `includes/lang/war-room.php`, after `sector.assign_btn` in each language:

```php
        'sector.tactic.sweep' => 'Σάρωση',
        'sector.tactic.village' => 'Χωριό',
        'sector.tactic.sweep_instruction' => 'Σάρωση: ο ένας δίπλα στον άλλο, ανά {m} μ.',
        'sector.tactic.village_instruction' => 'Περπατήστε τους δρόμους, ελέγξτε αυλές και αποθήκες.',
```
```php
        'sector.tactic.sweep' => 'Sweep',
        'sector.tactic.village' => 'Village',
        'sector.tactic.sweep_instruction' => 'Sweep: walk side by side, {m} m apart.',
        'sector.tactic.village_instruction' => 'Walk the streets, check yards and sheds.',
```

- [ ] **Step 4: The columns.** In `config.php` set `DB_SCHEMA_VERSION` to `233`. Append to `$migrations`:

```php
        [
            'version'     => 233,
            'description' => 'Search sectors: how to search them. tactic (sweep|village) and spacing_m (metres between searchers, sweep only), both NULL for a sector nobody gave a tactic.',
            'up' => function () {
                $col = dbFetchOne(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mission_search_sectors' AND COLUMN_NAME = 'tactic'"
                );
                if (!$col) {
                    dbExecute("ALTER TABLE mission_search_sectors ADD COLUMN tactic VARCHAR(10) NULL DEFAULT NULL, ADD COLUMN spacing_m TINYINT UNSIGNED NULL DEFAULT NULL");
                }
            },
        ],
```

In `sql/schema.sql`, under the `mission_search_sectors` `travel_mode` ALTER:

```sql
ALTER TABLE `mission_search_sectors`  ADD COLUMN `tactic` VARCHAR(10) NULL DEFAULT NULL, ADD COLUMN `spacing_m` TINYINT UNSIGNED NULL DEFAULT NULL;
```

- [ ] **Step 5:** `C:\xampp\php\php.exe tests/migrate-fixture.php` (ends "-> 233"), then `C:\xampp\php\php.exe vendor/bin/phpunit` → 2651 pass.
- [ ] **Step 6:** `git add -A; git commit -m "feat: sector tactic columns and helpers"`

---

### Task 2: Assigning with a tactic

**Files:**
- Modify: `includes/functions-warroom.php` (`assignMissionSector` ~4796, `notifySectorAssigned` ~6392, `loadMissionSectorsForUser` ~1816, `computeMissionSectorCoverage` ~11349), `includes/functions-coverage-heat.php:361-364`, `mission-sector.php` (`assign`)
- Test: `tests/SectorTacticTest.php`

**Interfaces:**
- Produces: `assignMissionSector(array $mission, int $userId, int $sectorId, ?int $newTeamId, ?string $travelModeRaw, ?array $tactic = null): array` where `$tactic` is an ok result of `sectorTacticInput()`. Sector payload gains `tactic`, `spacing_m`, `tactic_label`, `tactic_instruction` (the last two null without a tactic).

- [ ] **Step 1: Add the failing test** (inside `SectorTacticTest`):

```php
    public function testAssigningWithATacticStoresItAndTellsTheTeamAgainWhenItChanges(): void
    {
        db()->beginTransaction();
        try {
            $admin = $this->user();
            $member = $this->user();
            $type = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
            $mid = (int) dbInsert(
                "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES ('Tactic', 'x', NOW(), NOW() + INTERVAL 2 HOUR, ?)",
                [$type]
            );
            $mission = ['id' => $mid, 'title' => 'Tactic'];
            $shift = (int) dbInsert("INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, NOW(), NOW() + INTERVAL 1 HOUR)", [$mid]);
            dbInsert("INSERT INTO participation_requests (shift_id, volunteer_id, status) VALUES (?, ?, ?)", [$shift, $member, PARTICIPATION_APPROVED]);
            dbInsert("INSERT INTO mission_action_room_participants (mission_id, user_id) VALUES (?, ?)", [$mid, $member]);
            $team = (int) dbInsert("INSERT INTO mission_teams (mission_id, codename, team_number, created_by) VALUES (?, 'ΑΛΦΑ', 1, ?)", [$mid, $admin]);
            dbInsert("INSERT INTO mission_team_members (team_id, mission_id, user_id) VALUES (?, ?, ?)", [$team, $mid, $member]);
            $area = (int) dbInsert(
                "INSERT INTO mission_search_areas (mission_id, label, geo, created_by, created_at) VALUES (?, 'Π', ?, ?, NOW())",
                [$mid, json_encode([[35.0, 24.8], [35.0, 25.0], [35.2, 25.0]]), $admin]
            );
            $id = createMissionSector($mission, $admin, ['label' => 'Α', 'area_id' => (string) $area, 'geo' => json_encode([[35.0, 24.8], [35.0, 24.9], [35.1, 24.9]])])['id'];
            $notes = fn(): int => (int) dbFetchValue("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND data LIKE ?", [$member, '%"sectorId":' . $id . '}%']);

            assignMissionSector($mission, $admin, $id, $team, null, sectorTacticInput('sweep', '10'));
            $row = dbFetchOne("SELECT tactic, spacing_m, status FROM mission_search_sectors WHERE id = ?", [$id]);
            $this->assertSame(['sweep', 10, 'assigned'], [$row['tactic'], (int) $row['spacing_m'], $row['status']]);
            $this->assertSame(1, $notes());
            $message = (string) dbFetchValue("SELECT message FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1", [$member]);
            $this->assertStringContainsString(sectorTacticInstruction('sweep', 10), $message);

            // Acknowledged, then the order changes: it has to be confirmed again.
            dbExecute("UPDATE mission_search_sectors SET acknowledged_at = NOW(), acknowledged_by = ? WHERE id = ?", [$member, $id]);
            assignMissionSector($mission, $admin, $id, $team, null, sectorTacticInput('sweep', '10'));
            $this->assertSame(1, $notes(), 'the same order again is not news');
            assignMissionSector($mission, $admin, $id, $team, null, sectorTacticInput('village', null));
            $this->assertSame(2, $notes());
            $this->assertNull(dbFetchValue("SELECT acknowledged_at FROM mission_search_sectors WHERE id = ?", [$id]));

            // No tactic sent (scenario, console): what was chosen stays.
            assignMissionSector($mission, $admin, $id, $team, null);
            $this->assertSame('village', dbFetchValue("SELECT tactic FROM mission_search_sectors WHERE id = ?", [$id]));

            $loaded = loadMissionSectorsForUser($mid, $admin, true, false)[0];
            $this->assertSame('village', $loaded['tactic']);
            $this->assertSame(t('sector.tactic.village'), $loaded['tactic_label']);
            $this->assertSame(t('sector.tactic.village_instruction'), $loaded['tactic_instruction']);
        } finally {
            db()->rollBack();
        }
    }

    private function user(): int
    {
        return (int) dbInsert("INSERT INTO users (name, email, password) VALUES ('Tactic', ?, 'x')", ['tac-' . uniqid('', true) . '@example.invalid']);
    }
```

- [ ] **Step 2:** run the file → 1 failure (`tactic` null after assigning).

- [ ] **Step 3: `assignMissionSector()`.** Add the parameter `?array $tactic = null`. Change the first SELECT to
`SELECT id, team_id, status, label, tactic, spacing_m FROM mission_search_sectors WHERE id = ? AND mission_id = ?`.
After the `if ($newTeamId && $newTeamId === $oldTeamId && !$modeSent) {...} else {...}` block add:

```php
    // How to search it, when the window said. A caller that sends nothing keeps what was chosen.
    $tacticChanged = false;
    if ($newTeamId && $tactic !== null && $tactic['tactic'] !== null) {
        $tacticChanged = $sector['tactic'] !== $tactic['tactic'] || (int) $sector['spacing_m'] !== (int) $tactic['spacing_m'];
        if ($tacticChanged) {
            dbExecute("UPDATE mission_search_sectors SET tactic = ?, spacing_m = ? WHERE id = ?", [$tactic['tactic'], $tactic['spacing_m'], $sectorId]);
        }
    }
```

Then change the two conditions further down:

```php
    if (($newTeamId !== $oldTeamId || $tacticChanged) && $resultingStatus === 'assigned') {
```
```php
    if ($newTeamId && ($newTeamId !== $oldTeamId || $tacticChanged)) {
```

(The body keeps `notifySectorAssigned($missionId, $mission['title'], $newTeamId, ...`; `CreateMissionSectorTest` reads that text.)

- [ ] **Step 4: Notification.** In `notifySectorAssigned()`, before the loop:

```php
    $how = dbFetchOne("SELECT tactic, spacing_m FROM mission_search_sectors WHERE id = ?", [$sectorId]);
```
and after `$message = t('sector.assigned_notify_message', ...)`:

```php
        $instruction = sectorTacticInstruction($how['tactic'] ?? null, $how['spacing_m'] ?? null, $lang);
        if ($instruction !== null) {
            $message .= ' ' . $instruction;
        }
```

- [ ] **Step 5: Payload.** In `loadMissionSectorsForUser()` add `s.tactic, s.spacing_m,` to the SELECT and these to the returned array:

```php
            'tactic'                 => $row['tactic'],
            'spacing_m'              => $row['spacing_m'] !== null ? (int) $row['spacing_m'] : null,
            'tactic_label'           => $row['tactic'] ? t('sector.tactic.' . $row['tactic']) : null,
            'tactic_instruction'     => sectorTacticInstruction($row['tactic'], $row['spacing_m']),
```

- [ ] **Step 6: Coverage.** In both queries select `s.tactic` too, and pass the combined terrain:

`computeMissionSectorCoverage()`:
```php
        $terrain = coverageEffectiveTerrain(sectorCoverageTerrain($sector['tactic'], $sector['terrain']), !empty($buildings));
```
`functions-coverage-heat.php` (~364):
```php
        $terrain = coverageEffectiveTerrain(sectorCoverageTerrain($row['tactic'], $row['terrain']), !empty($buildingsBySector[(int) $row['id']]));
```

- [ ] **Step 7: Endpoint.** In `mission-sector.php`, `if ($action === 'assign')`, before the call:

```php
    $tactic = sectorTacticInput(post('tactic'), post('spacing_m'));
    if (!$tactic['ok']) {
        echo json_encode($tactic);
        exit;
    }
```
and pass `$tactic` as the sixth argument, leaving `isset($_POST['travel_mode']) ? post('travel_mode') : null` as it is.

- [ ] **Step 8:** `C:\xampp\php\php.exe vendor/bin/phpunit` → all pass.
- [ ] **Step 9:** `git add -A; git commit -m "feat: assign a sector with a tactic"`

---

### Task 3: Settings

**Files:**
- Modify: `settings.php` (defaults ~65, `$actionRoomFields` ~534, clamps ~648, form ~2676)
- Test: `tests/SectorTacticTest.php`

- [ ] **Step 1: Failing test:**

```php
    public function testTheSettingsPageCarriesTheFiveValues(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../settings.php');
        foreach (['war_room_spacing_clear_m', 'war_room_spacing_medium_m', 'war_room_spacing_dense_m', 'war_room_sweep_speed_kmh', 'war_room_sector_warn_stremmata'] as $key) {
            // default, saved-field list, form control
            $this->assertGreaterThanOrEqual(3, substr_count($src, $key), $key);
        }
    }
```

- [ ] **Step 2:** run → 1 failure.

- [ ] **Step 3:** Defaults, after `'war_room_grid_max_cells' => '120',`:

```php
    'war_room_spacing_clear_m' => '15',
    'war_room_spacing_medium_m' => '10',
    'war_room_spacing_dense_m' => '5',
    'war_room_sweep_speed_kmh' => '1.5',
    'war_room_sector_warn_stremmata' => '490',
```

In `$actionRoomFields`, after `'war_room_grid_max_size_m', 'war_room_grid_max_cells',`:

```php
    'war_room_spacing_clear_m', 'war_room_spacing_medium_m', 'war_room_spacing_dense_m', 'war_room_sweep_speed_kmh', 'war_room_sector_warn_stremmata',
```

Clamps, after the `war_room_grid_max_cells` clamp (the same ranges `sectorSearchConfig()` applies on read):

```php
                    if (in_array($field, ['war_room_spacing_clear_m', 'war_room_spacing_medium_m', 'war_room_spacing_dense_m'], true)) {
                        $defaults = ['war_room_spacing_clear_m' => 15, 'war_room_spacing_medium_m' => 10, 'war_room_spacing_dense_m' => 5];
                        $value = (string) max(1, min(50, (int) $value ?: $defaults[$field]));
                    }
                    if ($field === 'war_room_sweep_speed_kmh') {
                        $value = (string) max(0.5, min(6.0, (float) str_replace(',', '.', (string) $value) ?: 1.5));
                    }
                    if ($field === 'war_room_sector_warn_stremmata') {
                        $value = (string) max(50, min(5000, (int) $value ?: 490));
                    }
```

Form, after the closing `</div>` of the "Μέγιστοι Τομείς ανά Αυτόματο Πλέγμα" block:

```php
                    <div class="mb-3">
                        <label class="form-label">Απόσταση ερευνητών στη σάρωση (μ.): καθαρό / μέτριο / πυκνό έδαφος</label>
                        <div class="d-flex gap-2" style="max-width:360px;">
                            <?php foreach (['war_room_spacing_clear_m' => '15', 'war_room_spacing_medium_m' => '10', 'war_room_spacing_dense_m' => '5'] as $key => $default): ?>
                                <input type="number" class="form-control" name="<?= $key ?>" value="<?= h($settings[$key] ?? $default) ?>" min="1" max="50">
                            <?php endforeach; ?>
                        </div>
                        <small class="text-muted">Ενδεικτικές τιμές, προς επιβεβαίωση στο πεδίο. Προεπιλογή 15 / 10 / 5.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Ταχύτητα σάρωσης (χλμ/ώρα)</label>
                        <input type="number" class="form-control" style="max-width:160px;" name="war_room_sweep_speed_kmh"
                               value="<?= h($settings['war_room_sweep_speed_kmh'] ?? '1.5') ?>" min="0.5" max="6" step="0.1">
                        <small class="text-muted">Για την εκτίμηση χρόνου κατά την ανάθεση. Προεπιλογή 1,5.</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Προειδοποίηση μεγάλου τομέα (στρέμματα)</label>
                        <input type="number" class="form-control" style="max-width:160px;" name="war_room_sector_warn_stremmata"
                               value="<?= h($settings['war_room_sector_warn_stremmata'] ?? '490') ?>" min="50" max="5000" step="10">
                        <small class="text-muted">Πάνω από αυτό η ανάθεση προειδοποιεί, χωρίς να εμποδίζει. Προεπιλογή 490.</small>
                    </div>
```

(The test counts each spacing key in the defaults, the field list, the clamp and the form loop.)

- [ ] **Step 4:** `C:\xampp\php\php.exe -l settings.php`; full PHPUnit → all pass.
- [ ] **Step 5:** `git add -A; git commit -m "feat: sector search settings"`

---

### Task 4: The assign window

**Files:**
- Modify: `assets/js/war-room-utils.js` (function + export list), `tests/js/war-room-utils.test.js`, `war-room.php` (WR_BOOT ~7141, a constant next to `AREA_UNIT_PREFERENCE` ~7283, modal markup before `splitSectorModal` ~6541, `sectorAdminSetTeam`/`sectorTravelChanged`, `renderSectorLayer` popup, `sectorListRowHtml`, the two listeners), `tests/TeamArcsTest.php:594`, `assets/js/war-room-console.js:1483` (comment)

**Interfaces:**
- Produces: `sectorSweepMinutes(areaM2, people, spacingM, speedKmh): number|null`; `openSectorAssignModal(sectorId)`.

- [ ] **Step 1: Failing JS test** (append; add `sectorSweepMinutes` to the import list):

```js
test('sectorSweepMinutes(): area over the strip the team covers, at walking speed', () => {
    assert.equal(sectorSweepMinutes(75000, 5, 10, 1.5), 60);
    assert.equal(sectorSweepMinutes(150000, 5, 10, 1.5), 120);
    for (const bad of [[0, 5, 10, 1.5], [75000, 0, 10, 1.5], [75000, 5, 0, 1.5], [75000, 5, 10, 0]]) {
        assert.equal(sectorSweepMinutes(...bad), null);
    }
});
```

- [ ] **Step 2:** `node --test tests/js/*.test.js` → 1 failure.

- [ ] **Step 3:** In `war-room-utils.js`, before the export block (and add the name to it):

```js
// Minutes for a team in line abreast to sweep an area: it clears a strip
// people × spacing wide. null when there is nothing to estimate from.
function sectorSweepMinutes(areaM2, people, spacingM, speedKmh) {
    if (!(areaM2 > 0 && people > 0 && spacingM > 0 && speedKmh > 0)) return null;
    return Math.round(areaM2 / (people * spacingM) / (speedKmh * 1000 / 60));
}
```

- [ ] **Step 4:** run → 728 pass.

- [ ] **Step 5: Boot value.** In `WR_BOOT` after `areaUnit`: `sectorSearch: <?= json_encode(sectorSearchConfig()) ?>,`. Next to `AREA_UNIT_PREFERENCE`: `const SECTOR_SEARCH = WR_BOOT.sectorSearch;`.

- [ ] **Step 6: Modal markup**, immediately before `<div class="modal fade" id="splitSectorModal"` (same permission block):

```php
<div class="modal fade" id="sectorAssignModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="sectorAssignTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="small text-muted mb-2" id="sectorAssignSize"></div>
                <label class="form-label small mb-1" for="sectorAssignTeam"><?= t('sector.assign.team') ?></label>
                <select class="form-select mb-2" id="sectorAssignTeam"></select>
                <div id="sectorAssignHow">
                    <div id="sectorAssignTravel" class="mb-2"></div>
                    <div class="btn-group w-100 mb-2" role="group">
                        <input type="radio" class="btn-check" name="sectorAssignTactic" id="sectorTacticSweep" value="sweep">
                        <label class="btn btn-outline-primary" for="sectorTacticSweep"><?= t('sector.tactic.sweep') ?></label>
                        <input type="radio" class="btn-check" name="sectorAssignTactic" id="sectorTacticVillage" value="village">
                        <label class="btn btn-outline-primary" for="sectorTacticVillage"><?= t('sector.tactic.village') ?></label>
                    </div>
                    <div id="sectorAssignSpacingRow" class="mb-2">
                        <label class="form-label small mb-1" for="sectorAssignSpacing"><?= t('sector.assign.visibility') ?></label>
                        <select class="form-select" id="sectorAssignSpacing"></select>
                    </div>
                    <div class="small" id="sectorAssignEstimate"></div>
                    <div class="alert alert-warning py-1 px-2 small mt-2 mb-0 d-none" id="sectorAssignWarn"></div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-success w-100" id="sectorAssignSend"><i class="bi bi-send-fill me-1"></i><?= t('sector.assign.send') ?></button>
            </div>
        </div>
    </div>
</div>
```

Strings, Greek then English:

```php
        'sector.assign.open' => 'Ανάθεση σε ομάδα',
        'sector.assign.team' => 'Ομάδα',
        'sector.assign.visibility' => 'Ορατότητα',
        'sector.assign.clear' => 'Καθαρό έδαφος ({m} μ.)',
        'sector.assign.medium' => 'Μέτριο ({m} μ.)',
        'sector.assign.dense' => 'Πυκνό ({m} μ.)',
        'sector.assign.estimate' => 'Εκτίμηση: {time} με {n} άτομα',
        'sector.assign.duration' => '{h} ώρ. {m} λ.',
        'sector.assign.no_members' => 'Η ομάδα δεν έχει μέλη, δεν βγαίνει εκτίμηση χρόνου.',
        'sector.assign.too_big' => 'Μεγάλος τομέας (πάνω από {size}). Σκεφτείτε να τον χωρίσετε.',
        'sector.assign.send' => 'Αποστολή',
```
```php
        'sector.assign.open' => 'Assign to a team',
        'sector.assign.team' => 'Team',
        'sector.assign.visibility' => 'Visibility',
        'sector.assign.clear' => 'Clear ground ({m} m)',
        'sector.assign.medium' => 'Medium ({m} m)',
        'sector.assign.dense' => 'Dense ({m} m)',
        'sector.assign.estimate' => 'Estimate: {time} with {n} people',
        'sector.assign.duration' => '{h} h {m} min',
        'sector.assign.no_members' => 'The team has no members, so there is no time estimate.',
        'sector.assign.too_big' => 'Large sector (over {size}). Consider splitting it.',
        'sector.assign.send' => 'Send',
```

- [ ] **Step 7: Script.** Replace the functions `sectorTravelChanged` and `sectorAdminSetTeam` (with their comments) with:

```js
// The one way a team is put on a sector (and how to search it) after it is drawn.
let sectorAssignId = null;
function openSectorAssignModal(id) {
    const item = sectors.find(s => String(s.id) === String(id));
    const modalEl = document.getElementById('sectorAssignModal');
    if (!item || !modalEl) return;
    sectorAssignId = item.id;
    if (map) map.closePopup();
    document.getElementById('sectorAssignTitle').textContent = item.label;
    document.getElementById('sectorAssignSize').textContent = t('sector.area_size', {size: formatAreaSquareMeters(polygonAreaSquareMeters(item.geo))});
    document.getElementById('sectorAssignTeam').innerHTML = `<option value="">${escapeHtml(t('sector.unassigned_option'))}</option>`
        + teams.map(tm => `<option value="${tm.id}"${String(tm.id) === String(item.team_id) ? ' selected' : ''}>${escapeHtml(tm.label)}</option>`).join('');
    document.getElementById('sectorAssignTravel').innerHTML = travelSelectHtml('sector-travel-select', item.travel_mode || travelDefaultFor(item.team_id), `onchange="this.dataset.touched='1'"`);
    // A sector with buildings is most likely a village; anything else a sweep.
    const tactic = item.tactic || (item.buildings.length ? 'village' : 'sweep');
    document.getElementById(tactic === 'village' ? 'sectorTacticVillage' : 'sectorTacticSweep').checked = true;
    const chosen = item.spacing_m || SECTOR_SEARCH.spacing.medium;
    document.getElementById('sectorAssignSpacing').innerHTML = Object.entries(SECTOR_SEARCH.spacing)
        .map(([key, m]) => `<option value="${m}"${m === chosen ? ' selected' : ''}>${escapeHtml(t('sector.assign.' + key, {m}))}</option>`).join('');
    sectorAssignRefresh();
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}
function sectorAssignRefresh() {
    const item = sectors.find(s => String(s.id) === String(sectorAssignId));
    if (!item) return;
    const teamId = document.getElementById('sectorAssignTeam').value;
    const sweep = document.getElementById('sectorTacticSweep').checked;
    document.getElementById('sectorAssignHow').classList.toggle('d-none', !teamId);
    document.getElementById('sectorAssignSpacingRow').classList.toggle('d-none', !sweep);
    const travelSel = document.querySelector('#sectorAssignTravel select');
    if (travelSel && travelSel.dataset.touched !== '1' && teamId) travelSel.value = travelDefaultFor(teamId);
    const area = polygonAreaSquareMeters(item.geo);
    const team = teams.find(tm => String(tm.id) === String(teamId));
    const people = team ? (team.members || []).length : 0;
    const minutes = sweep ? sectorSweepMinutes(area, people, Number(document.getElementById('sectorAssignSpacing').value), SECTOR_SEARCH.sweepSpeedKmh) : null;
    document.getElementById('sectorAssignEstimate').textContent = !sweep ? ''
        : minutes === null ? t('sector.assign.no_members')
        : t('sector.assign.estimate', {time: t('sector.assign.duration', {h: Math.floor(minutes / 60), m: minutes % 60}), n: people});
    const warn = document.getElementById('sectorAssignWarn');
    warn.textContent = t('sector.assign.too_big', {size: formatAreaSquareMeters(SECTOR_SEARCH.warnM2)});
    warn.classList.toggle('d-none', area <= SECTOR_SEARCH.warnM2);
}
document.getElementById('sectorAssignModal')?.addEventListener('change', sectorAssignRefresh);
document.getElementById('sectorAssignSend')?.addEventListener('click', event => {
    const btn = event.currentTarget;
    const teamId = document.getElementById('sectorAssignTeam').value;
    const data = new URLSearchParams({csrf_token: csrfToken, mission_id: WR_MISSION_ID, action: 'assign', id: sectorAssignId, team_id: teamId});
    if (teamId) {
        const sweep = document.getElementById('sectorTacticSweep').checked;
        data.append('travel_mode', document.querySelector('#sectorAssignTravel select').value);
        data.append('tactic', sweep ? 'sweep' : 'village');
        if (sweep) data.append('spacing_m', document.getElementById('sectorAssignSpacing').value);
    }
    btn.disabled = true;
    fetch('mission-sector.php', {method:'POST', body:data}).then(r => r.json()).then(result => {
        btn.disabled = false;
        if (result.ok) {
            bootstrap.Modal.getInstance(document.getElementById('sectorAssignModal')).hide();
            sectorRefreshAfter(result.sectors, result.areas);
        } else { alert(result.error || t('common.send_failed')); }
    }).catch(e => actionRequestFailed(btn, e));
});
```

- [ ] **Step 8: The buttons.** In the popup's `manageHtml` (`renderSectorLayer`) replace the team `<select>` (all four lines) and the `travelSelectHtml(...)` line with:

```js
                    <button type="button" class="btn btn-sm btn-primary w-100 mb-1 sector-assign-btn" data-id="${item.id}"><i class="bi bi-send-fill me-1"></i>${t('sector.assign.open')}</button>
```
Do the same in `sectorListRowHtml`, with `mt-1` instead of `mb-1`. In the popup line that shows `escapeHtml(item.team_label)`, append `${item.tactic_label ? ' · ' + escapeHtml(item.tactic_label) : ''}`; same in the list row's team line.

In `sectorLayer?.on('popupopen', ...)` replace the two `teamSelect` lines with:

```js
    const assignBtn = popupEl.querySelector('.sector-assign-btn');
    if (assignBtn) assignBtn.addEventListener('click', () => openSectorAssignModal(assignBtn.dataset.id));
```
In `renderSectorsList` replace the `.sector-team-select` line with:

```js
    list.querySelectorAll('.sector-assign-btn').forEach(btn => btn.addEventListener('click', e => { e.stopPropagation(); openSectorAssignModal(btn.dataset.id); }));
```

- [ ] **Step 9:** In `tests/TeamArcsTest.php:594` change the expected count from `2` to `1` (the travel choice now lives in the window only). In `war-room-console.js:1483` name `openSectorAssignModal()` instead of `sectorAdminSetTeam()`.

- [ ] **Step 10:** `git grep -nE "sectorAdminSetTeam|sectorTravelChanged|sector-team-select" -- "*.php" "*.js"` → only comments about the divide tool; reword them. `C:\xampp\php\php.exe -l war-room.php`; both test suites pass.
- [ ] **Step 11:** `git add -A; git commit -m "feat: assign window for search sectors"`

---

### Task 5: What the team sees, and the lookout post

**Files:**
- Modify: `war-room.php` (`renderMySectors` ~13863, sector popup, map right-click menu ~11627 and ~11665, next to `mapCommandDispatch` ~12436), `includes/lang/war-room.php`
- Test: `tests/SectorTacticTest.php`

- [ ] **Step 1: Failing test:**

```php
    public function testTheTeamSeesTheInstructionAndAPostCanBeSentFromTheMap(): void
    {
        $page = (string) file_get_contents(__DIR__ . '/../war-room.php');
        $this->assertGreaterThanOrEqual(2, substr_count($page, 'escapeHtml(item.tactic_instruction)'));
        $this->assertStringContainsString("item('cmd-post'", $page);
        $this->assertStringContainsString('function mapCommandPost(', $page);
    }
```

- [ ] **Step 2:** run → 1 failure.

- [ ] **Step 3:** In `renderMySectors` add before the template:

```js
        const howHtml = item.tactic_instruction ? `<div class="small fw-semibold text-primary mt-1">${escapeHtml(item.tactic_instruction)}</div>` : '';
```
and put `${howHtml}` in front of `${buildingsHtml}`. In the sector popup (`renderSectorLayer`) add after `sizeLine` in `popupHtml`:

```js
                (item.tactic_instruction ? `<div class="small fw-semibold mt-1">${escapeHtml(item.tactic_instruction)}</div>` : '') +
```
(`sizeLine + (...) + buildingsSummary`).

- [ ] **Step 4: Post.** In the menu, after the `cmd-route` line:

```js
            document.getElementById('dispatchMapModal') && !point.incident ? item('cmd-post', 'bi-binoculars-fill', t('measure.cmd_post')) : '',
```
in the click handler, after `cmd-route`:

```js
        else if (action === 'cmd-post') mapCommandPost(point);
```
and after `mapCommandDispatch()`:

```js
// A lookout post: an ordinary point dispatch that already says what it is for.
function mapCommandPost(point) {
    mapCommandDispatch({lat: point.lat, lng: point.lng, label: t('sector.post_label')});
}
```
Strings: `'measure.cmd_post' => 'Φυλάκιο εδώ'`, `'sector.post_label' => 'Φυλάκιο'`; English `'Lookout post here'`, `'Lookout post'`.

- [ ] **Step 5:** both suites pass. `git add -A; git commit -m "feat: team sees how to search, lookout post from the map"`

---

### Task 6: Browser check and release notes

- [ ] **Step 1:** Copy what changed since the local test site's version to it:

```powershell
git diff --name-only v3.545.5 HEAD | Where-Object { $_ -notmatch '^(tests|docs)/' -and (Test-Path $_) } | ForEach-Object { $to = Join-Path 'C:\Users\user\Desktop\volunteerops' $_; New-Item -ItemType Directory -Force (Split-Path $to) | Out-Null; Copy-Item $_ $to -Force }
```

(`config.local.php` is not tracked, so it is untouched.) The migration runs on the first page load.

- [ ] **Step 2:** With a temporary local admin, mission, team of two and one hand-drawn area with a sector (all deleted afterwards), confirm at desktop width and 375 px:
  1. Popup and list show "Assign to a team", no team select.
  2. The window shows size; sweep shows visibility and an estimate that changes with it; village hides both; a large sector shows the warning; "no team" hides the rest.
  3. Send: the sector is assigned, the popup shows tactic and instruction, the team card shows the instruction.
  4. Re-open: the stored choice is selected.
  5. Right-click the map: "Lookout post here" opens the dispatch window with the title filled.
  6. Settings, Action Room tab: the three new fields save and reload.
  7. No new console errors.

- [ ] **Step 3:** `APP_VERSION` `3.547.0`, `sw.js` `vo-v3.547.0`, and above the v3.546.0 entry in `CHANGELOG.md` (move `(Latest)`):

```markdown
### v3.547.0 - 2026-12-22 (Latest)
- Feature: a search sector is now given to a team in one window that says how to search it. Sweep (with the gap between searchers chosen by visibility, and a time estimate) or village (walk the streets, check yards and sheds). The team gets that instruction with the notification and on its sector card, and Verified Coverage measures a village sector as a town. Large sectors raise a warning. The map menu gains "Lookout post here". Spacing, speed and the warning size are settings.
```

Use the next free version and the day's date if `main` has moved.

- [ ] **Step 4:** full PHPUnit and `node --test`, then `git add -A; git commit -m "v3.547.0: tactic per sector assignment"`. No push or deploy without Theodore's go-ahead.
