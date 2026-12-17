# Dashboard Enhancements Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Fix the broken Τάσεις Μηνός chart, give the dashboard an incremental visual polish pass, and add four new admin widgets (department breakdown, subscriptions expiring, prerequisite laggards, new-members onboarding) plus a volunteer streak badge — all in `dashboard.php`, reusing data and helpers the app already has.

**Architecture:** Everything lives in the existing single-file `dashboard.php` (the app's established pattern — no page is split into includes beyond the ones already there), following the same `if (isAdmin()) { ...queries... } else { ...queries... }` → `include header.php` → HTML/Chart.js structure the file already has. The one piece of new *logic* worth unit testing (the streak calculation) becomes a small pure function in `includes/functions-core.php`, next to `hoursRankTop()`/`hoursRankPosition()`, which it mirrors in style. Everything else is additive HTML/CSS/query blocks verified with source-level tests, matching this codebase's existing `*SourceTest.php` convention (e.g. `tests/FinancePagesSourceTest.php`) for page-level, non-extracted logic.

**Tech Stack:** PHP 8, MySQL, Bootstrap 5, Bootstrap Icons, Chart.js (CDN, already loaded by `includes/header.php`), Sortable.js (already loaded, untouched), PHPUnit (`vendor/bin/phpunit`, bootstrap `tests/bootstrap.php`, test DB `volunteer_ops_test`).

## Global Constraints

- No new `settings` keys / `getSetting()` entries. Literal day-window constants (30-day "recent", 14-day "stuck") are PHP literals with a comment, per the spec's "no new settings" decision.
- No change to the drag/hide persistence mechanism (`localStorage` `dashboardWidgetOrder` / `hiddenWidgets`, Sortable.js init) beyond adding new `data-widget-id` values and customize-modal checkboxes for the new widgets.
- No new Chart.js plugins/dependencies (e.g. no datalabels plugin) — only chart types/options Chart.js ships with already.
- Every new admin query that aggregates a column from a table joined *before* the filtered join must guard the aggregate with `CASE WHEN <condition> THEN <column> ELSE 0 END` inside the `SUM`, not rely on filtering inside a later `LEFT JOIN ... ON` clause — the latter silently drops zero-rows, not just non-matching aggregates (concrete examples in Tasks 5 and 7 below).
- Department/branch admin scoping for the four new admin widgets reuses the exact column convention `volunteers.php` already uses: `DEPARTMENT_ADMIN` → `u.department_id = $user['department_id']`, `BRANCH_ADMIN` → `u.warehouse_id = $user['warehouse_id']`, `SYSTEM_ADMIN` → no filter.
- Greek strings throughout (this app's UI is entirely in Greek); match existing wording conventions (e.g. "Δεν υπάρχουν δεδομένα." for empty states) where an equivalent already exists.

---

### Task 1: Fix the Τάσεις Μηνός chart label bug

**Files:**
- Modify: `dashboard.php:1993`
- Test: `tests/DashboardWidgetsSourceTest.php` (create)

**Interfaces:**
- Consumes: the existing `$monthlyStats` array built at `dashboard.php:321-330`, each element shaped `['month' => string, 'missions' => int, 'volunteers' => int, 'hours' => float]`.
- Produces: nothing new consumed by later tasks (this task only fixes existing behavior). Later tasks (3) build their own `array_column($monthlyStats, ...)` calls using the same, already-correct keys (`missions`, `volunteers`, `hours`).

- [ ] **Step 1: Write the failing test**

Create `tests/DashboardWidgetsSourceTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Source-level checks for dashboard.php additions — this file has no isolated,
 *  testable functions of its own (it requires a logged-in session), so these
 *  tests assert on its PHP/HTML/JS source the same way tests/FinancePagesSourceTest.php
 *  checks finance pages. */
final class DashboardWidgetsSourceTest extends TestCase
{
    private static function src(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/dashboard.php');
    }

    public function test_monthly_trends_chart_reads_the_month_key_that_actually_exists(): void
    {
        $s = self::src();
        $this->assertStringContainsString(
            "array_column(\$monthlyStats, 'month')",
            $s,
            'the chart must read the "month" key $monthlyStats actually has'
        );
        $this->assertStringNotContainsString(
            "array_column(\$monthlyStats, 'month_label')",
            $s,
            '"month_label" does not exist in $monthlyStats and must not be referenced'
        );
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: FAIL — `test_monthly_trends_chart_reads_the_month_key_that_actually_exists` fails because `dashboard.php` still contains `'month_label'`.

- [ ] **Step 3: Fix the bug**

In `dashboard.php`, find (inside the `monthlyTrendsChart` `Chart(...)` call, around line 1993):

```php
                labels: <?= json_encode(array_column($monthlyStats, 'month_label')) ?>,
```

Replace with:

```php
                labels: <?= json_encode(array_column($monthlyStats, 'month')) ?>,
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "fix: dashboard Monthly Trends chart read a key that never existed"
```

---

### Task 2: Visual polish pass (CSS only — icon chips, new accent colors, entrance animation)

**Files:**
- Modify: `dashboard.php` (the `<style>` block ending at `dashboard.php:754`)
- Test: `tests/DashboardWidgetsSourceTest.php` (modify — add one test method)

**Interfaces:**
- Produces: four new CSS classes — `accent-indigo`, `accent-rose`, `accent-amber`, `accent-teal` — that Tasks 5–8 attach to their widgets' `.card.ds-widget` wrapper, exactly like the six existing `accent-*` classes.

- [ ] **Step 1: Write the failing test**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_new_accent_colors_and_motion_css_are_present(): void
    {
        $s = self::src();
        foreach (['.ds-widget.accent-indigo', '.ds-widget.accent-rose', '.ds-widget.accent-amber', '.ds-widget.accent-teal',
                  '@keyframes dashFadeUp', 'prefers-reduced-motion'] as $needle) {
            $this->assertStringContainsString($needle, $s, $needle);
        }
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php --filter test_new_accent_colors_and_motion_css_are_present`
Expected: FAIL — none of those strings exist yet.

- [ ] **Step 3: Add the CSS**

In `dashboard.php`, find the end of the existing `<style>` block (just before the closing `</style>` at line 754 — **careful:** there is a second, unrelated `<style>...</style>` block further down at lines 1950-1982 whose own closing also reads `}\n</style>`, so match on this exact longer snippet, not just `}\n</style>` alone):

```css
    .overdue-mission-actions .btn { min-width: 0; white-space: normal; }
}
</style>
```

Replace with:

```css
    .overdue-mission-actions .btn { min-width: 0; white-space: normal; }
}

/* ===== New accent colors (department / subscriptions / prerequisites / onboarding widgets) ===== */
.ds-widget.accent-indigo .card-header { border-bottom-color: #6366f1; }
.ds-widget.accent-rose .card-header { border-bottom-color: #f43f5e; }
.ds-widget.accent-amber .card-header { border-bottom-color: #d97706; }
.ds-widget.accent-teal .card-header { border-bottom-color: #14b8a6; }

/* ===== Icon "chip": a light circular backdrop behind each widget header icon ===== */
.ds-widget .card-header h5 i {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 26px;
    height: 26px;
    border-radius: 50%;
    margin-right: .4rem;
    font-size: .92rem;
}
.ds-widget.accent-blue .card-header h5 i { background: rgba(102,126,234,.12); }
.ds-widget.accent-gold .card-header h5 i { background: rgba(245,158,11,.14); }
.ds-widget.accent-green .card-header h5 i { background: rgba(16,185,129,.12); }
.ds-widget.accent-red .card-header h5 i { background: rgba(239,68,68,.12); }
.ds-widget.accent-cyan .card-header h5 i { background: rgba(6,182,212,.12); }
.ds-widget.accent-purple .card-header h5 i { background: rgba(139,92,246,.12); }
.ds-widget.accent-swap .card-header h5 i { background: rgba(142,68,173,.12); }
.ds-widget.accent-indigo .card-header h5 i { background: rgba(99,102,241,.12); }
.ds-widget.accent-rose .card-header h5 i { background: rgba(244,63,94,.12); }
.ds-widget.accent-amber .card-header h5 i { background: rgba(217,119,6,.14); }
.ds-widget.accent-teal .card-header h5 i { background: rgba(20,184,166,.12); }

/* ===== Sparkline canvases inside stat cards (Task 3) ===== */
.stat-sparkline { max-height: 28px; width: 100%; }

/* ===== Staggered entrance; skipped entirely for reduced-motion users ===== */
@keyframes dashFadeUp {
    from { opacity: 0; transform: translateY(8px); }
    to   { opacity: 1; transform: translateY(0); }
}
@media (prefers-reduced-motion: no-preference) {
    #statsCards .ds-stat, #draggableWidgets .widget-item > .ds-widget {
        animation: dashFadeUp .35s ease both;
    }
    #statsCards > *:nth-child(1) .ds-stat { animation-delay: .02s; }
    #statsCards > *:nth-child(2) .ds-stat { animation-delay: .06s; }
    #statsCards > *:nth-child(3) .ds-stat { animation-delay: .10s; }
    #statsCards > *:nth-child(4) .ds-stat { animation-delay: .14s; }
    #draggableWidgets .widget-item:nth-child(1) > .ds-widget { animation-delay: .04s; }
    #draggableWidgets .widget-item:nth-child(2) > .ds-widget { animation-delay: .08s; }
    #draggableWidgets .widget-item:nth-child(3) > .ds-widget { animation-delay: .12s; }
    #draggableWidgets .widget-item:nth-child(4) > .ds-widget { animation-delay: .16s; }
    #draggableWidgets .widget-item:nth-child(5) > .ds-widget { animation-delay: .20s; }
    #draggableWidgets .widget-item:nth-child(6) > .ds-widget { animation-delay: .24s; }
    #draggableWidgets .widget-item:nth-child(7) > .ds-widget { animation-delay: .28s; }
    #draggableWidgets .widget-item:nth-child(8) > .ds-widget { animation-delay: .32s; }
}
</style>
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: PASS (both tests)

- [ ] **Step 5: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "style: dashboard icon chips, 4 new accent colors, reduced-motion-safe entrance animation"
```

---

### Task 3: Sparklines in the 3 admin stat cards that have a matching monthly series

**Files:**
- Modify: `dashboard.php:1314-1331` (Αποστολές card), `dashboard.php:1350-1367` (Ενεργοί Εθελοντές card), `dashboard.php:1368-1393` (Ώρες Μήνα card), `dashboard.php` chart-init `<script>` block (after the completion-rate doughnut, before the Sortable.js init, inside the block starting at `dashboard.php:1984`)
- Test: `tests/DashboardWidgetsSourceTest.php` (modify — add one test method)

**Note on scope:** the spec's 4th admin stat card, "Ολοκληρωμένες" (completed missions), has **no** matching per-month series in `$monthlyStats` (which only has `missions`/`volunteers`/`hours`) and adding one would mean a new query, which the spec explicitly ruled out for this pass ("reuses existing query data, no new query"). Only the 3 cards with a real matching series get a sparkline; "Ολοκληρωμένες" keeps its current doughnut-chart-elsewhere treatment unchanged.

**Interfaces:**
- Consumes: `$monthlyStats` (same shape as Task 1).
- Produces: three `<canvas>` elements (`dashSparkMissions`, `dashSparkVolunteers`, `dashSparkHours`) that the new chart-init code renders into; nothing later depends on these ids.

- [ ] **Step 1: Write the failing test**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_three_stat_cards_have_sparkline_canvases(): void
    {
        $s = self::src();
        foreach (['id="dashSparkMissions"', 'id="dashSparkVolunteers"', 'id="dashSparkHours"'] as $needle) {
            $this->assertStringContainsString($needle, $s, $needle);
        }
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php --filter test_three_stat_cards_have_sparkline_canvases`
Expected: FAIL

- [ ] **Step 3: Add the three canvases**

In `dashboard.php`, inside the Αποστολές card (around line 1314-1331), find:

```php
                        <div class="flex-grow-1">
                            <div class="stat-label">Αποστολές</div>
                            <div class="stat-number"><?= $stats['missions_total'] ?></div>
                            <span class="stat-trend up">
                                <i class="bi bi-arrow-up-short"></i><?= $stats['missions_open'] ?> ανοιχτές
                            </span>
                        </div>
```

Replace with:

```php
                        <div class="flex-grow-1">
                            <div class="stat-label">Αποστολές</div>
                            <div class="stat-number"><?= $stats['missions_total'] ?></div>
                            <span class="stat-trend up">
                                <i class="bi bi-arrow-up-short"></i><?= $stats['missions_open'] ?> ανοιχτές
                            </span>
                            <canvas id="dashSparkMissions" class="stat-sparkline mt-2" height="28"></canvas>
                        </div>
```

Find the Ενεργοί Εθελοντές card:

```php
                        <div class="flex-grow-1">
                            <div class="stat-label">Ενεργοί Εθελοντές</div>
                            <div class="stat-number"><?= $stats['volunteers_active'] ?></div>
                            <span class="stat-trend neutral">
                                <?= $stats['volunteers_active'] ?> / <?= $stats['volunteers_total'] ?> σύνολο
                            </span>
                        </div>
```

Replace with:

```php
                        <div class="flex-grow-1">
                            <div class="stat-label">Ενεργοί Εθελοντές</div>
                            <div class="stat-number"><?= $stats['volunteers_active'] ?></div>
                            <span class="stat-trend neutral">
                                <?= $stats['volunteers_active'] ?> / <?= $stats['volunteers_total'] ?> σύνολο
                            </span>
                            <canvas id="dashSparkVolunteers" class="stat-sparkline mt-2" height="28"></canvas>
                        </div>
```

Find the Ώρες Μήνα card's trend `<span>` (it's the last thing in its `flex-grow-1` div):

```php
                    <span class="stat-trend <?= $hoursTrendCls ?>">
                        <i class="bi bi-arrow-<?= $hoursDiff >= 0 ? 'up' : 'down' ?>-short"></i>
                        <?= abs($hoursPercent) ?>% vs προηγ.
                    </span>
                        </div>
```

Replace with:

```php
                    <span class="stat-trend <?= $hoursTrendCls ?>">
                        <i class="bi bi-arrow-<?= $hoursDiff >= 0 ? 'up' : 'down' ?>-short"></i>
                        <?= abs($hoursPercent) ?>% vs προηγ.
                    </span>
                            <canvas id="dashSparkHours" class="stat-sparkline mt-2" height="28"></canvas>
                        </div>
```

(The indentation in that last snippet matches the file's existing mixed indentation around that specific `<span>` — copy the surrounding lines from the file as they stand rather than re-indenting.)

- [ ] **Step 4: Add the sparkline chart-init code**

In `dashboard.php`, inside the `<script>` block, find the end of the Completion Rate Doughnut Chart block (right after its closing, before the `// Initialize Sortable.js for draggable widgets` comment):

```php
                legend: {
                        position: 'bottom'
                    }
                }
            }
        });
    }
    
    // Initialize Sortable.js for draggable widgets
```

Replace with:

```php
                legend: {
                        position: 'bottom'
                    }
                }
            }
        });
    }

    // Sparklines for the 3 stat cards that have a matching monthly series —
    // reuses $monthlyStats (Task 1), no extra query.
    [
        ['dashSparkMissions', <?= json_encode(array_column($monthlyStats, 'missions')) ?>, '#667eea'],
        ['dashSparkVolunteers', <?= json_encode(array_column($monthlyStats, 'volunteers')) ?>, '#f59e0b'],
        ['dashSparkHours', <?= json_encode(array_column($monthlyStats, 'hours')) ?>, '#ef4444']
    ].forEach(function (row) {
        var id = row[0], data = row[1], color = row[2];
        var ctx = document.getElementById(id);
        if (!ctx) return;
        new Chart(ctx, {
            type: 'line',
            data: {
                labels: data.map(function () { return ''; }),
                datasets: [{
                    data: data,
                    borderColor: color,
                    backgroundColor: color + '22',
                    borderWidth: 1.5,
                    pointRadius: 0,
                    fill: true,
                    tension: 0.35
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                animation: false,
                scales: { x: { display: false }, y: { display: false } },
                plugins: { legend: { display: false }, tooltip: { enabled: false } }
            }
        });
    });

    // Initialize Sortable.js for draggable widgets
```

- [ ] **Step 5: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: PASS (all 3 tests so far)

- [ ] **Step 6: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "feat: sparklines in Αποστολές / Ενεργοί Εθελοντές / Ώρες Μήνα stat cards"
```

---

### Task 4: Volunteer streak — helper function + DB-backed test + UI badge

**Files:**
- Modify: `includes/functions-core.php` (add function near `hoursRankTop()`/`hoursRankPosition()`, around line 1199)
- Modify: `dashboard.php` (volunteer branch: compute `$volunteerStreak` near line 496-501; UI: the attendance progress card around line 2342-2373)
- Test: `tests/VolunteerAttendanceStreakTest.php` (create)

**Interfaces:**
- Produces: `function volunteerAttendanceStreak(int $userId): int` in `includes/functions-core.php` — returns the count of consecutive calendar months (counting back from the current month, or from last month if the current month has no attendance yet) with at least one `attended = 1`, non-training participation; returns `0` if there is none even for last month.
- Consumes (in `dashboard.php`): `$user['id']` (already available in the volunteer branch).

- [ ] **Step 1: Write the failing test**

Create `tests/VolunteerAttendanceStreakTest.php`:

```php
<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class VolunteerAttendanceStreakTest extends TestCase
{
    private int $missionId;
    private int $shiftId;

    protected function setUp(): void
    {
        db()->beginTransaction();
        $typeId = (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1");
        $this->missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES (?, ?, ?, ?, ?)",
            ['Streak Test Mission', 'Ηράκλειο', date('Y-m-d H:i:s', strtotime('-3 months')), date('Y-m-d H:i:s', strtotime('-3 months +1 hour')), $typeId]
        );
        $this->shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$this->missionId, date('Y-m-d H:i:s', strtotime('-3 months')), date('Y-m-d H:i:s', strtotime('-3 months +1 hour'))]
        );
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(): int
    {
        return (int) dbInsert(
            "INSERT INTO users (name, email, password, role, is_active) VALUES (?, ?, 'x', 'VOLUNTEER', 1)",
            ['Streak Test User', 'streak-' . uniqid('', true) . '@example.invalid']
        );
    }

    /** Inserts an attended participation on a shift whose start_time is $monthsAgo calendar months before now. */
    private function attendMonthsAgo(int $userId, int $monthsAgo, bool $training = false): void
    {
        $start = date('Y-m-d H:i:s', strtotime("first day of -$monthsAgo months 10:00:00"));
        $end = date('Y-m-d H:i:s', strtotime("first day of -$monthsAgo months 11:00:00"));
        $missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, start_datetime, end_datetime, mission_type_id) VALUES (?, ?, ?, ?, ?)",
            ['Streak Mission -' . $monthsAgo, 'Ηράκλειο', $start, $end, (int) dbFetchValue("SELECT id FROM mission_types ORDER BY id LIMIT 1")]
        );
        $shiftId = (int) dbInsert(
            "INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, ?)",
            [$missionId, $start, $end]
        );
        dbInsert(
            "INSERT INTO participation_requests (shift_id, volunteer_id, status, attended, is_training) VALUES (?, ?, ?, 1, ?)",
            [$shiftId, $userId, PARTICIPATION_APPROVED, $training ? 1 : 0]
        );
    }

    public function testNoAttendanceEverIsZero(): void
    {
        $userId = $this->makeUser();
        $this->assertSame(0, volunteerAttendanceStreak($userId));
    }

    public function testThreeConsecutiveMonthsIncludingThisOne(): void
    {
        $userId = $this->makeUser();
        $this->attendMonthsAgo($userId, 0);
        $this->attendMonthsAgo($userId, 1);
        $this->attendMonthsAgo($userId, 2);
        $this->assertSame(3, volunteerAttendanceStreak($userId));
    }

    public function testGapTwoMonthsAgoStopsTheCountAtTwo(): void
    {
        $userId = $this->makeUser();
        $this->attendMonthsAgo($userId, 0);
        $this->attendMonthsAgo($userId, 1);
        // month -2 has nothing
        $this->attendMonthsAgo($userId, 3);
        $this->assertSame(2, volunteerAttendanceStreak($userId));
    }

    public function testIncompleteCurrentMonthDoesNotBreakOrStartTheStreak(): void
    {
        $userId = $this->makeUser();
        // Nothing this month yet, but last month and the one before both have attendance.
        $this->attendMonthsAgo($userId, 1);
        $this->attendMonthsAgo($userId, 2);
        $this->assertSame(2, volunteerAttendanceStreak($userId));
    }

    public function testTrainingParticipationsDoNotCount(): void
    {
        $userId = $this->makeUser();
        $this->attendMonthsAgo($userId, 0, true);
        $this->assertSame(0, volunteerAttendanceStreak($userId));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/VolunteerAttendanceStreakTest.php`
Expected: FAIL with "Call to undefined function volunteerAttendanceStreak()"

- [ ] **Step 3: Write the function**

In `includes/functions-core.php`, immediately after `hoursRankTop()` (around line 1199-1220, right after that function's closing `}`), add:

```php
/**
 * Consecutive calendar months, counting back from the current month, with at
 * least one attended non-training participation. An incomplete current month
 * with zero attendance so far never breaks or starts the streak — the walk
 * begins at the previous month instead, so a volunteer isn't penalized on the
 * 1st of the month for not having volunteered yet today.
 */
function volunteerAttendanceStreak(int $userId): int {
    $months = dbFetchAll(
        "SELECT DISTINCT DATE_FORMAT(s.start_time, '%Y-%m') AS ym
         FROM participation_requests pr
         JOIN shifts s ON s.id = pr.shift_id
         WHERE pr.volunteer_id = ? AND pr.attended = 1 AND pr.is_training = 0",
        [$userId]
    );
    $attendedSet = array_flip(array_column($months, 'ym'));

    $cursor = new DateTime('first day of this month');
    if (!isset($attendedSet[$cursor->format('Y-m')])) {
        $cursor->modify('-1 month');
    }

    $streak = 0;
    while (isset($attendedSet[$cursor->format('Y-m')])) {
        $streak++;
        $cursor->modify('-1 month');
    }
    return $streak;
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/VolunteerAttendanceStreakTest.php`
Expected: PASS (all 5 tests)

- [ ] **Step 5: Wire it into the dashboard UI**

In `dashboard.php`, find the line computing `$hoursPosition` in the volunteer branch (around line 498):

```php
    $hoursPosition = hoursRankPosition((int) $user['id']);
```

Add right after it:

```php
    $hoursPosition = hoursRankPosition((int) $user['id']);
    $volunteerStreak = volunteerAttendanceStreak((int) $user['id']);
```

Then find the attendance-progress card's badge row (around line 2351-2357):

```php
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-<?= $attendanceColor ?> fs-6"><?= $missionAttendance ?> / <?= $attendanceGoal ?></span>
                        <?php if ($missionAttendance >= $attendanceGoal): ?>
                            <i class="bi bi-check-circle-fill text-success" title="Πληροίτε τον στόχο!"></i>
                        <?php endif; ?>
                        <a href="profile.php" class="btn btn-sm btn-outline-secondary">Προφίλ</a>
                    </div>
```

Replace with:

```php
                    <div class="d-flex align-items-center gap-2">
                        <span class="badge bg-<?= $attendanceColor ?> fs-6"><?= $missionAttendance ?> / <?= $attendanceGoal ?></span>
                        <?php if ($volunteerStreak > 0): ?>
                            <span class="badge bg-dark fs-6" title="Συνεχόμενοι μήνες με τουλάχιστον 1 παρουσία">🔥 <?= $volunteerStreak ?> <?= $volunteerStreak === 1 ? 'μήνας' : 'μήνες' ?></span>
                        <?php endif; ?>
                        <?php if ($missionAttendance >= $attendanceGoal): ?>
                            <i class="bi bi-check-circle-fill text-success" title="Πληροίτε τον στόχο!"></i>
                        <?php endif; ?>
                        <a href="profile.php" class="btn btn-sm btn-outline-secondary">Προφίλ</a>
                    </div>
```

- [ ] **Step 6: Add a source check that the badge is wired up**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_streak_badge_is_wired_into_the_attendance_card(): void
    {
        $s = self::src();
        $this->assertStringContainsString('volunteerAttendanceStreak((int) $user[\'id\'])', $s);
        $this->assertStringContainsString('$volunteerStreak > 0', $s);
    }
```

- [ ] **Step 7: Run both test files to verify everything passes**

Run: `vendor/bin/phpunit tests/VolunteerAttendanceStreakTest.php tests/DashboardWidgetsSourceTest.php`
Expected: PASS (all tests in both files)

- [ ] **Step 8: Commit**

```bash
git add includes/functions-core.php dashboard.php tests/VolunteerAttendanceStreakTest.php tests/DashboardWidgetsSourceTest.php
git commit -m "feat: volunteer attendance streak badge on the dashboard"
```

---

### Task 5: Admin widget — Ανά Τμήμα (department breakdown chart, SYSTEM_ADMIN only)

**Files:**
- Modify: `dashboard.php` (admin query block after line 228; new widget markup inside `#draggableWidgets` before its closing `</div>` at line 1948; chart-init script; customize-modal checklist before line 2224)
- Test: `tests/DashboardWidgetsSourceTest.php` (modify)

**Interfaces:**
- Consumes: `$yearStart`, `$yearEnd` (already defined at the top of `dashboard.php`, lines 15-16).
- Produces: `$departmentBreakdown` (array of `['name' => string, 'hours' => float]`), consumed only within this task.

- [ ] **Step 1: Write the failing test**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_department_breakdown_widget_exists_and_sums_hours_with_a_case_guard(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="department-breakdown"', $s);
        $this->assertStringContainsString("ROLE_SYSTEM_ADMIN", $s);
        $this->assertStringContainsString(
            'CASE WHEN s.start_time >= ? AND s.start_time < ? THEN pr.actual_hours ELSE 0 END',
            $s,
            'the hours SUM must be guarded by CASE, not filtered in the shifts JOIN ON clause (that would drop zero-hour departments)'
        );
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php --filter test_department_breakdown_widget_exists_and_sums_hours_with_a_case_guard`
Expected: FAIL

- [ ] **Step 3: Add the query**

In `dashboard.php`, find (right after the admin `$departmentFilter`/`$params` setup, around line 228, just before `$stats = [`):

```php
    } elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $departmentFilter = 'AND m.branch_id = ? AND m.is_training = 0';
        $params = [$user['warehouse_id']];
    }
    
    $stats = [
```

Replace with:

```php
    } elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $departmentFilter = 'AND m.branch_id = ? AND m.is_training = 0';
        $params = [$user['warehouse_id']];
    }

    // User-level department/branch scoping for the new admin widgets below —
    // same column convention volunteers.php uses for u.department_id / u.warehouse_id.
    $userDeptFilter = '';
    $userDeptParams = [];
    if ($user['role'] === ROLE_DEPARTMENT_ADMIN && $user['department_id']) {
        $userDeptFilter = ' AND u.department_id = ?';
        $userDeptParams = [$user['department_id']];
    } elseif ($user['role'] === ROLE_BRANCH_ADMIN && $user['warehouse_id']) {
        $userDeptFilter = ' AND u.warehouse_id = ?';
        $userDeptParams = [$user['warehouse_id']];
    }

    // Department breakdown (Ανά Τμήμα widget) — SYSTEM_ADMIN only; department/
    // branch admins already see only their own department everywhere else.
    $departmentBreakdown = [];
    if ($user['role'] === ROLE_SYSTEM_ADMIN) {
        $departmentBreakdown = dbFetchAll(
            "SELECT d.name,
                    COALESCE(SUM(CASE WHEN s.start_time >= ? AND s.start_time < ? THEN pr.actual_hours ELSE 0 END), 0) AS hours
             FROM departments d
             LEFT JOIN users u ON u.department_id = d.id AND u.deleted_at IS NULL
             LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
             LEFT JOIN shifts s ON s.id = pr.shift_id
             WHERE d.is_active = 1
             GROUP BY d.id, d.name
             ORDER BY hours DESC",
            [$yearStart, $yearEnd]
        );
    }

    $stats = [
```

- [ ] **Step 4: Add the widget markup**

In `dashboard.php`, find the end of the `#draggableWidgets` container (the "Pending Requests" widget's closing tags right before the container's own closing `</div>`, around line 1946-1948):

```php
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
```

Replace with (this closes the Pending Requests widget-item and opens the new one right after, still inside `#draggableWidgets`):

```php
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
    <!-- Department Breakdown Chart (SYSTEM_ADMIN only) -->
    <div class="widget-item mb-4" data-widget-id="department-breakdown">
        <div class="card ds-widget accent-indigo h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-diagram-3 me-2" style="color:#6366f1"></i>Ανά Τμήμα
                </h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <?php if (empty($departmentBreakdown)): ?>
                    <p class="text-muted text-center py-4">Δεν υπάρχουν δεδομένα.</p>
                <?php else: ?>
                    <canvas id="departmentBreakdownChart" height="<?= max(120, count($departmentBreakdown) * 36) ?>"></canvas>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
```

- [ ] **Step 5: Add the chart-init script**

In `dashboard.php`, inside the `<script>` block, find the sparkline block added in Task 3 and the `// Initialize Sortable.js for draggable widgets` comment right after it:

```php
    });

    // Initialize Sortable.js for draggable widgets
```

Replace with:

```php
    });

    // Department Breakdown bar chart (SYSTEM_ADMIN only — the canvas simply
    // doesn't exist in the DOM for anyone else, so this safely no-ops for them).
    const deptCtx = document.getElementById('departmentBreakdownChart');
    if (deptCtx) {
        new Chart(deptCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode(array_column($departmentBreakdown, 'name')) ?>,
                datasets: [{
                    label: 'Ώρες',
                    data: <?= json_encode(array_map('floatval', array_column($departmentBreakdown, 'hours'))) ?>,
                    backgroundColor: '#6366f1',
                    borderRadius: 4
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: { callbacks: { label: function (c) { return c.parsed.x.toFixed(1) + ' ώρες'; } } }
                },
                scales: { x: { beginAtZero: true } }
            }
        });
    }

    // Initialize Sortable.js for draggable widgets
```

- [ ] **Step 6: Register the widget in the customize modal**

In `dashboard.php`, find the customize-modal checklist's last existing checkbox (Εκκρεμείς Αιτήσεις, right before `<h6 class="mb-3">Ρυθμίσεις</h6>`):

```php
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="pending-requests" checked>
                        <div>
                            <i class="bi bi-person-check text-danger me-2"></i>
                            <strong>Εκκρεμείς Αιτήσεις</strong>
                        </div>
                    </label>
                </div>
                
                <h6 class="mb-3">Ρυθμίσεις</h6>
```

Replace with:

```php
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="pending-requests" checked>
                        <div>
                            <i class="bi bi-person-check text-danger me-2"></i>
                            <strong>Εκκρεμείς Αιτήσεις</strong>
                        </div>
                    </label>
                    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="department-breakdown" checked>
                        <div>
                            <i class="bi bi-diagram-3 text-primary me-2"></i>
                            <strong>Ανά Τμήμα</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                </div>
                
                <h6 class="mb-3">Ρυθμίσεις</h6>
```

- [ ] **Step 7: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: PASS (all tests so far)

- [ ] **Step 8: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "feat: Ανά Τμήμα department-hours breakdown widget (SYSTEM_ADMIN)"
```

---

### Task 6: Admin widget — Συνδρομές προς λήξη/ληγμένες

**Files:**
- Modify: `dashboard.php` (admin query block, right after Task 5's `$departmentBreakdown` block; widget markup inside `#draggableWidgets`, right after Task 5's widget-item; customize-modal checklist, right after Task 5's checkbox)
- Test: `tests/DashboardWidgetsSourceTest.php` (modify)

**Interfaces:**
- Consumes: `$userDeptFilter`, `$userDeptParams` (from Task 5).
- Produces: `$subscriptionsExpiring` (array of `['id' => int, 'name' => string, 'expiry_date' => string]`, max 8 rows) and `$subscriptionsExpiringTotal` (int), consumed only within this task.

- [ ] **Step 1: Write the failing test**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_subscriptions_expiring_widget_exists_and_excludes_guests(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="subscriptions-expiring"', $s);
        $this->assertStringContainsString('is_external = 0 AND u.is_mission_visitor = 0', $s);
        $this->assertStringContainsString("DATE_ADD(CURDATE(), INTERVAL 30 DAY)", $s);
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php --filter test_subscriptions_expiring_widget_exists_and_excludes_guests`
Expected: FAIL

- [ ] **Step 3: Add the query**

In `dashboard.php`, find the end of the `$departmentBreakdown` block added in Task 5 (right after its closing `}` and before `$stats = [`):

```php
    }

    $stats = [
```

Replace with:

```php
    }

    // Subscriptions expiring within 30 days or already expired (Συνδρομές widget).
    $subscriptionsExpiring = dbFetchAll(
        "SELECT u.id, u.name, vs.expiry_date
         FROM users u
         JOIN volunteer_subscriptions vs ON vs.id = (
             SELECT vs2.id FROM volunteer_subscriptions vs2
             WHERE vs2.user_id = u.id ORDER BY vs2.expiry_date DESC, vs2.id DESC LIMIT 1
         )
         WHERE u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0 AND u.is_mission_visitor = 0
           AND vs.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
           $userDeptFilter
         ORDER BY vs.expiry_date ASC
         LIMIT 8",
        $userDeptParams
    );
    $subscriptionsExpiringTotal = (int) dbFetchValue(
        "SELECT COUNT(*)
         FROM users u
         JOIN volunteer_subscriptions vs ON vs.id = (
             SELECT vs2.id FROM volunteer_subscriptions vs2
             WHERE vs2.user_id = u.id ORDER BY vs2.expiry_date DESC, vs2.id DESC LIMIT 1
         )
         WHERE u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0 AND u.is_mission_visitor = 0
           AND vs.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
           $userDeptFilter",
        $userDeptParams
    );

    $stats = [
```

- [ ] **Step 4: Add the widget markup**

In `dashboard.php`, find the end of Task 5's widget-item (its closing, right before the outer `</div>` closing `#draggableWidgets`):

```php
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
```

Replace with:

```php
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Subscriptions expiring/expired -->
    <div class="widget-item mb-4" data-widget-id="subscriptions-expiring">
        <div class="card ds-widget accent-rose h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5>
                    <i class="bi bi-cash-coin me-2" style="color:#f43f5e"></i>Συνδρομές προς λήξη
                    <?php if ($subscriptionsExpiringTotal > 0): ?>
                        <span class="badge rounded-pill ms-1" style="background:#f43f5e"><?= $subscriptionsExpiringTotal ?></span>
                    <?php endif; ?>
                </h5>
                <div>
                    <a href="subscriptions.php" class="btn btn-sm btn-outline-danger me-1">Όλες</a>
                    <button type="button" class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this, event)">
                        <i class="bi bi-eye-slash"></i>
                    </button>
                </div>
            </div>
            <div class="card-body p-0">
                <?php if (empty($subscriptionsExpiring)): ?>
                    <p class="text-muted text-center py-4">Καμία συνδρομή προς λήξη.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($subscriptionsExpiring as $sub):
                            $subDays = (int) floor((strtotime($sub['expiry_date']) - strtotime(date('Y-m-d'))) / 86400);
                            $subBadgeClass = $subDays <= 7 ? 'bg-danger' : 'bg-warning text-dark';
                            $subLabel = $subDays < 0 ? 'Ληγμένη' : ($subDays === 0 ? 'Λήγει σήμερα' : ('σε ' . $subDays . ' ημέρες'));
                        ?>
                            <a href="volunteer-view.php?id=<?= (int) $sub['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-3 py-2">
                                <div>
                                    <strong style="font-size:.9rem"><?= h($sub['name']) ?></strong>
                                    <br><small class="text-muted"><?= formatDate($sub['expiry_date']) ?></small>
                                </div>
                                <span class="badge <?= $subBadgeClass ?>"><?= h($subLabel) ?></span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
```

- [ ] **Step 5: Register the widget in the customize modal**

In `dashboard.php`, find the end of Task 5's new checkbox block:

```php
                    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="department-breakdown" checked>
                        <div>
                            <i class="bi bi-diagram-3 text-primary me-2"></i>
                            <strong>Ανά Τμήμα</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                </div>
```

Replace with:

```php
                    <?php if ($user['role'] === ROLE_SYSTEM_ADMIN): ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="department-breakdown" checked>
                        <div>
                            <i class="bi bi-diagram-3 text-primary me-2"></i>
                            <strong>Ανά Τμήμα</strong>
                        </div>
                    </label>
                    <?php endif; ?>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="subscriptions-expiring" checked>
                        <div>
                            <i class="bi bi-cash-coin text-danger me-2"></i>
                            <strong>Συνδρομές προς λήξη</strong>
                        </div>
                    </label>
                </div>
```

- [ ] **Step 6: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: PASS (all tests so far)

- [ ] **Step 7: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "feat: Συνδρομές προς λήξη/ληγμένες dashboard widget"
```

---

### Task 7: Admin widget — Πίσω στα Προαπαιτούμενα

**Files:**
- Modify: `dashboard.php` (admin query block, right after Task 6's subscriptions queries; widget markup, right after Task 6's widget-item; customize-modal checklist)
- Test: `tests/DashboardWidgetsSourceTest.php` (modify)

**Interfaces:**
- Consumes: `$userDeptFilter`, `$userDeptParams` (Task 5), `getAttendanceMissionTypeIds()`, `getTepMissionTypeId()` (existing, `includes/functions-core.php`).
- Produces: `$prereqAttendanceLaggards`, `$prereqTepLaggards` (arrays), `$attendanceGoal`, `$tepGoal`, `$currentYear` (ints — note these three names are **new in the admin branch**; they already exist with the same meaning in the volunteer branch further down the file, but that branch is never reached when `isAdmin()` is true, so there's no collision), consumed only within this task.

- [ ] **Step 1: Write the failing test**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_prereq_laggards_widget_exists_and_guards_the_tep_hours_sum(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="prereq-laggards"', $s);
        $this->assertStringContainsString('HAVING attended <', $s);
        $this->assertStringContainsString(
            'CASE WHEN m.mission_type_id = ? THEN pr.actual_hours ELSE 0 END',
            $s,
            'the Τ.Ε.Π. hours SUM must be guarded by CASE, not filtered in the missions JOIN ON clause'
        );
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php --filter test_prereq_laggards_widget_exists_and_guards_the_tep_hours_sum`
Expected: FAIL

- [ ] **Step 3: Add the queries**

In `dashboard.php`, find the end of the subscriptions queries added in Task 6 (right after `$subscriptionsExpiringTotal = ...;` and before `$stats = [`):

```php
        $userDeptParams
    );

    $stats = [
```

Replace with:

```php
        $userDeptParams
    );

    // Πίσω στα Προαπαιτούμενα: who is below this year's attendance goal, and
    // which trainee rescuers are below the Τ.Ε.Π. hours goal. Same settings
    // and bucket thresholds the per-volunteer progress bars already use
    // further down this file (volunteer branch) — this is their admin rollup.
    $currentYear = (int) date('Y');
    $attendanceGoal = (int) getSetting('prereq_attendance_goal', '10');
    $tepGoal = (int) getSetting('prereq_tep_hours_goal', '40');

    $prereqAttendanceLaggards = [];
    if ($attendanceGoal > 0) {
        $attTypeIds = getAttendanceMissionTypeIds();
        $attPlaceholders = implode(',', array_fill(0, count($attTypeIds), '?'));
        $prereqAttendanceLaggards = dbFetchAll(
            "SELECT u.id, u.name, COUNT(DISTINCT m.id) AS attended
             FROM users u
             LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
             LEFT JOIN shifts s ON s.id = pr.shift_id
             LEFT JOIN missions m ON m.id = s.mission_id AND YEAR(m.start_datetime) = ? AND m.mission_type_id IN ($attPlaceholders)
             WHERE u.role = ? AND u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0
               $userDeptFilter
             GROUP BY u.id, u.name
             HAVING attended < ?
             ORDER BY attended ASC
             LIMIT 8",
            array_merge([$currentYear], $attTypeIds, [ROLE_VOLUNTEER], $userDeptParams, [$attendanceGoal])
        );
    }

    $prereqTepLaggards = [];
    if ($tepGoal > 0) {
        $prereqTepLaggards = dbFetchAll(
            "SELECT u.id, u.name,
                    COALESCE(SUM(CASE WHEN m.mission_type_id = ? THEN pr.actual_hours ELSE 0 END), 0) AS hours
             FROM users u
             LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.status = ? AND pr.attended = 1 AND pr.is_training = 0
             LEFT JOIN shifts s ON s.id = pr.shift_id
             LEFT JOIN missions m ON m.id = s.mission_id
             WHERE u.role = ? AND u.volunteer_type = ? AND u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0
               $userDeptFilter
             GROUP BY u.id, u.name
             HAVING hours < ?
             ORDER BY hours ASC
             LIMIT 8",
            array_merge([getTepMissionTypeId(), PARTICIPATION_APPROVED, ROLE_VOLUNTEER, VTYPE_TRAINEE], $userDeptParams, [$tepGoal])
        );
    }

    $stats = [
```

- [ ] **Step 4: Add the widget markup**

In `dashboard.php`, find the end of Task 6's widget-item (right before `</div>` closing `#draggableWidgets`):

```php
                <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
```

Replace with:

```php
                <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Πίσω στα Προαπαιτούμενα -->
    <div class="widget-item mb-4" data-widget-id="prereq-laggards">
        <div class="card ds-widget accent-amber h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-flag-fill me-2" style="color:#d97706"></i>Πίσω στα Προαπαιτούμενα</h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <h6 class="text-muted small text-uppercase mb-2">Παρουσίες <?= $currentYear ?></h6>
                <?php if ($attendanceGoal <= 0): ?>
                    <p class="text-muted small mb-3">Ο στόχος παρουσιών είναι απενεργοποιημένος.</p>
                <?php elseif (empty($prereqAttendanceLaggards)): ?>
                    <p class="text-success small mb-3"><i class="bi bi-check-circle me-1"></i>Όλοι καλύπτουν τον στόχο.</p>
                <?php else: ?>
                    <div class="mb-3">
                        <?php foreach ($prereqAttendanceLaggards as $lag):
                            $lagAttended = (int) $lag['attended'];
                            $lagPct = min(100, round(($lagAttended / $attendanceGoal) * 100));
                            $lagColor = $lagAttended >= 7 ? 'info' : ($lagAttended >= 4 ? 'warning' : 'danger');
                        ?>
                            <a href="volunteer-view.php?id=<?= (int) $lag['id'] ?>" class="d-block text-decoration-none text-reset mb-2">
                                <div class="d-flex justify-content-between small mb-1">
                                    <span><?= h($lag['name']) ?></span>
                                    <span class="text-muted"><?= $lagAttended ?> / <?= $attendanceGoal ?></span>
                                </div>
                                <div class="progress" style="height:6px">
                                    <div class="progress-bar bg-<?= $lagColor ?>" style="width:<?= $lagPct ?>%"></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h6 class="text-muted small text-uppercase mb-2">Ώρες Τ.Ε.Π.</h6>
                <?php if ($tepGoal <= 0): ?>
                    <p class="text-muted small mb-0">Ο στόχος ωρών Τ.Ε.Π. είναι απενεργοποιημένος.</p>
                <?php elseif (empty($prereqTepLaggards)): ?>
                    <p class="text-success small mb-0"><i class="bi bi-check-circle me-1"></i>Όλοι καλύπτουν τον στόχο.</p>
                <?php else: ?>
                    <?php foreach ($prereqTepLaggards as $lag):
                        $lagHours = (float) $lag['hours'];
                        $lagPct = min(100, round(($lagHours / $tepGoal) * 100));
                        $lagColor = $lagHours >= 25 ? 'info' : ($lagHours >= 10 ? 'warning' : 'danger');
                    ?>
                        <a href="volunteer-view.php?id=<?= (int) $lag['id'] ?>" class="d-block text-decoration-none text-reset mb-2">
                            <div class="d-flex justify-content-between small mb-1">
                                <span><?= h($lag['name']) ?></span>
                                <span class="text-muted"><?= number_format($lagHours, 1) ?> / <?= $tepGoal ?> ώρες</span>
                            </div>
                            <div class="progress" style="height:6px">
                                <div class="progress-bar bg-<?= $lagColor ?>" style="width:<?= $lagPct ?>%"></div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
```

- [ ] **Step 5: Register the widget in the customize modal**

In `dashboard.php`, find the end of Task 6's new checkbox:

```php
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="subscriptions-expiring" checked>
                        <div>
                            <i class="bi bi-cash-coin text-danger me-2"></i>
                            <strong>Συνδρομές προς λήξη</strong>
                        </div>
                    </label>
                </div>
```

Replace with:

```php
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="subscriptions-expiring" checked>
                        <div>
                            <i class="bi bi-cash-coin text-danger me-2"></i>
                            <strong>Συνδρομές προς λήξη</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="prereq-laggards" checked>
                        <div>
                            <i class="bi bi-flag-fill text-warning me-2"></i>
                            <strong>Πίσω στα Προαπαιτούμενα</strong>
                        </div>
                    </label>
                </div>
```

- [ ] **Step 6: Run test to verify it passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php`
Expected: PASS (all tests so far)

- [ ] **Step 7: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "feat: Πίσω στα Προαπαιτούμενα admin widget (attendance + Τ.Ε.Π. hours)"
```

---

### Task 8: Admin widget — Νέα Μέλη & Onboarding

**Files:**
- Modify: `dashboard.php` (admin query block, right after Task 7's prereq queries; widget markup, right after Task 7's widget-item; customize-modal checklist)
- Test: `tests/DashboardWidgetsSourceTest.php` (modify)

**Interfaces:**
- Consumes: `$userDeptFilter`, `$userDeptParams` (Task 5).
- Produces: `$recentMembers`, `$stuckMembers` (arrays of `['id' => int, 'name' => string, 'created_at' => string, 'has_attended' => int]`, max 8 each), consumed only within this task.

- [ ] **Step 1: Write the failing test**

Add to `tests/DashboardWidgetsSourceTest.php`:

```php
    public function test_new_members_widget_exists_and_the_two_groups_overlap_intentionally(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="new-members"', $s);
        $this->assertStringContainsString('$recentMembers', $s);
        $this->assertStringContainsString('$stuckMembers', $s);
        $this->assertStringContainsString("has_attended", $s);
    }
```

- [ ] **Step 2: Run test to verify it fails**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php --filter test_new_members_widget_exists_and_the_two_groups_overlap_intentionally`
Expected: FAIL

- [ ] **Step 3: Add the query**

In `dashboard.php`, find the end of Task 7's queries (right after the `$prereqTepLaggards` block's closing `}` and before `$stats = [`):

```php
    }

    $stats = [
```

Replace with:

```php
    }

    // Νέα Μέλη & Onboarding — two literal day-window constants (no new
    // setting, per the design spec): 30 days = "recent", 14 days = "still
    // settling in, not yet worth a follow-up".
    $newMembersThreshold = date('Y-m-d H:i:s', strtotime('-30 days'));
    $stuckThreshold = date('Y-m-d H:i:s', strtotime('-14 days'));
    $newMembersRows = dbFetchAll(
        "SELECT u.id, u.name, u.created_at,
                EXISTS(SELECT 1 FROM participation_requests pr WHERE pr.volunteer_id = u.id AND pr.attended = 1) AS has_attended
         FROM users u
         WHERE u.role = ? AND u.deleted_at IS NULL AND u.is_external = 0
           AND (u.created_at >= ? OR u.created_at < ?)
           $userDeptFilter
         ORDER BY u.created_at DESC",
        array_merge([ROLE_VOLUNTEER, $newMembersThreshold, $stuckThreshold], $userDeptParams)
    );
    $recentMembers = [];
    $stuckMembers = [];
    foreach ($newMembersRows as $newMemberRow) {
        if ($newMemberRow['created_at'] >= $newMembersThreshold) {
            $recentMembers[] = $newMemberRow;
        }
        if ($newMemberRow['created_at'] < $stuckThreshold && !$newMemberRow['has_attended']) {
            $stuckMembers[] = $newMemberRow;
        }
    }
    $recentMembers = array_slice($recentMembers, 0, 8);
    $stuckMembers = array_slice($stuckMembers, 0, 8);

    $stats = [
```

- [ ] **Step 4: Add the widget markup**

In `dashboard.php`, find the end of Task 7's widget-item (right before `</div>` closing `#draggableWidgets`):

```php
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
```

Replace with:

```php
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- Νέα Μέλη & Onboarding -->
    <div class="widget-item mb-4" data-widget-id="new-members">
        <div class="card ds-widget accent-teal h-100 draggable-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h5><i class="bi bi-person-plus-fill me-2" style="color:#14b8a6"></i>Νέα Μέλη &amp; Onboarding</h5>
                <button class="btn btn-sm btn-link widget-toggle" onclick="toggleWidget(this)">
                    <i class="bi bi-eye-slash"></i>
                </button>
            </div>
            <div class="card-body">
                <h6 class="text-muted small text-uppercase mb-2">Πρόσφατες εγγραφές</h6>
                <?php if (empty($recentMembers)): ?>
                    <p class="text-muted small mb-3">Καμία πρόσφατη εγγραφή.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush mb-3">
                        <?php foreach ($recentMembers as $member): ?>
                            <a href="volunteer-view.php?id=<?= (int) $member['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-2 py-2">
                                <div>
                                    <strong style="font-size:.88rem"><?= h($member['name']) ?></strong>
                                    <br><small class="text-muted"><?= formatDate($member['created_at']) ?></small>
                                </div>
                                <?php if ($member['has_attended']): ?>
                                    <span class="badge bg-success">✓ έκανε βάρδια</span>
                                <?php else: ?>
                                    <span class="badge bg-secondary">καμία βάρδια ακόμα</span>
                                <?php endif; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <h6 class="text-muted small text-uppercase mb-2">Χρειάζονται προσοχή</h6>
                <?php if (empty($stuckMembers)): ?>
                    <p class="text-success small mb-0"><i class="bi bi-check-circle me-1"></i>Κανείς δεν χρειάζεται προσοχή.</p>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($stuckMembers as $member): ?>
                            <a href="volunteer-view.php?id=<?= (int) $member['id'] ?>" class="list-group-item list-group-item-action d-flex justify-content-between align-items-center px-2 py-2">
                                <div>
                                    <strong style="font-size:.88rem"><?= h($member['name']) ?></strong>
                                    <br><small class="text-muted">Εγγραφή: <?= formatDate($member['created_at']) ?></small>
                                </div>
                                <span class="badge bg-warning text-dark">καμία βάρδια ακόμα</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
```

- [ ] **Step 5: Register the widget in the customize modal**

In `dashboard.php`, find the end of Task 7's new checkbox:

```php
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="prereq-laggards" checked>
                        <div>
                            <i class="bi bi-flag-fill text-warning me-2"></i>
                            <strong>Πίσω στα Προαπαιτούμενα</strong>
                        </div>
                    </label>
                </div>
```

Replace with:

```php
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="prereq-laggards" checked>
                        <div>
                            <i class="bi bi-flag-fill text-warning me-2"></i>
                            <strong>Πίσω στα Προαπαιτούμενα</strong>
                        </div>
                    </label>
                    <label class="list-group-item d-flex align-items-center">
                        <input type="checkbox" class="form-check-input me-3" data-widget="new-members" checked>
                        <div>
                            <i class="bi bi-person-plus-fill text-info me-2"></i>
                            <strong>Νέα Μέλη &amp; Onboarding</strong>
                        </div>
                    </label>
                </div>
```

- [ ] **Step 6: Run the full test file to verify everything passes**

Run: `vendor/bin/phpunit tests/DashboardWidgetsSourceTest.php tests/VolunteerAttendanceStreakTest.php`
Expected: PASS (every test across both files)

- [ ] **Step 7: Commit**

```bash
git add dashboard.php tests/DashboardWidgetsSourceTest.php
git commit -m "feat: Νέα Μέλη & Onboarding admin widget"
```

---

## Final manual check (not a task of its own — do this after Task 8)

Open the app in a browser as a `SYSTEM_ADMIN`:
- Τάσεις Μηνός shows real month labels.
- The 3 sparklines render inside their stat cards.
- All 4 new widgets render, including Ανά Τμήμα.
- Drag-reorder, hide/show, and "Επαναφορά Διάταξης" in the customize modal still work and now include the new widgets.

Then as a `DEPARTMENT_ADMIN` or `BRANCH_ADMIN`:
- The same 3 new widgets (not Ανά Τμήμα) render, scoped to that department/branch only.

Then as a `VOLUNTEER`:
- A volunteer with recent attendance sees the 🔥 streak badge; one with none does not.
