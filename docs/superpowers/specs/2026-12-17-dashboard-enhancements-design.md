# Dashboard — bug fix, visual polish, 4 new widgets — design

Status: design approved by the user 2026-12-17; spec awaiting review.

## Why

`dashboard.php` is the first thing everyone sees after login, but it has one broken widget (Τάσεις Μηνός shows no labels) and, for admins, no view of who is falling behind on the things the organization actually tracks per volunteer: the annual prerequisites, subscription payments, and onboarding of new members. This adds a small bug fix, an incremental visual pass that builds on the existing look, and four new admin-facing widgets plus one volunteer-facing one — all reusing data and helpers that already exist elsewhere in the app (subscriptions.php, the per-volunteer prerequisite bars, hoursRankTop/hoursRankPosition).

## Out of scope (explicitly)

- No new settings/config (no monthly-hours-goal setting, no "onboarding window" setting). Thresholds that need a number use a short literal constant in the PHP (documented inline), not a `getSetting()` key, to avoid growing Ρυθμίσεις for a dashboard convenience widget.
- No redesign of the chart library, color system, or page framework. Chart.js, Bootstrap, Bootstrap Icons and the existing `.ds-stat` / `.ds-widget` classes stay; new widgets and styling extend them.
- No change to the drag-to-reorder / show-hide widget persistence mechanism (`localStorage` `dashboardWidgetOrder` / `hiddenWidgets`) beyond registering the new widget ids in it — the mechanism itself is untouched.
- The existing Τάσεις Μηνός chart's "Ώρες (x10)" same-axis scaling hack is a pre-existing readability issue, not fixed here — only the empty-labels bug is in scope.

## 1. Bug fix: Τάσεις Μηνός shows no labels

`dashboard.php` builds `$monthlyStats[]` with key `'month'` (the already-formatted "Μήνας Έτος" string, e.g. "Δεκ 2026") — see the loop building `$monthlyStats`. The Chart.js init script instead reads `array_column($monthlyStats, 'month_label')`, a key that doesn't exist, so `json_encode()` of a column of nulls degrades to an empty label array while the three datasets still carry real data. Fix: change the chart's `labels:` line to read the `'month'` key that actually exists. One line, no data-shape change elsewhere.

## 2. Visual pass — evolve the existing look, don't replace it

The dashboard already has a gradient hero, `.ds-stat` stat cards with icon boxes and trend badges, `.ds-widget` cards with colored `accent-*` header borders, and Chart.js for the two existing charts. New CSS stays inside the same `<style>` block pattern already in `dashboard.php`, so this is additive:

- **Sparklines in the 4 admin stat cards** (Αποστολές / Ολοκληρωμένες / Ενεργοί Εθελοντές / Ώρες Μήνα): a tiny Chart.js line chart (`height: 28`, no axes, no legend, no tooltip, 1px line, the card's own icon-box gradient color at low opacity for the fill) rendered from the same 6-month data already fetched for `$monthlyStats` — reuses existing query data, no new query. Volunteer stat cards (`my_shifts`, `pending_requests`, `total_hours`, `total_points`) get no sparkline — there's no comparable per-volunteer monthly series fetched today and adding one is out of proportion for this pass.
- **Staggered entrance**: a CSS keyframe (`opacity: 0 → 1`, `translateY(8px) → 0`, ~250ms) applied to `.ds-stat` and `.widget-item`/`.ds-widget` with `animation-delay` stepped by DOM order (`nth-child` selectors, capped at ~8 steps so later items aren't delayed for long). Wrapped in `@media (prefers-reduced-motion: no-preference)` so it's skipped entirely for users who've asked for less motion — no JS needed.
- **Icon chip**: `.ds-widget .card-header h5 i` (the icon already placed first in every widget header) gets a small circular colored background at 12% opacity of the widget's own accent color, replacing the current bare icon. This is a CSS-only change to an existing selector pattern — no markup changes.
- **New accent colors**, same pattern as the existing six (`.ds-widget.accent-X .card-header { border-bottom-color: #hex }`):
  - `accent-indigo` `#6366f1` → Ανά Τμήμα
  - `accent-rose` `#f43f5e` → Συνδρομές προς λήξη
  - `accent-amber` `#d97706` → Πίσω στα Προαπαιτούμενα
  - `accent-teal` `#14b8a6` → Νέα Μέλη & Onboarding

## 3. New widget: Ανά Τμήμα (department breakdown)

**Who sees it:** `ROLE_SYSTEM_ADMIN` only. Department/branch admins already see only their own department's data everywhere else on this dashboard, so a cross-department breakdown has nothing to add for them.

**What it shows:** horizontal bar chart, one bar per department, value = total attended volunteer-hours this calendar year (`$year`, same variable the page already uses for its year selector — this widget moves with it). All bars share one flat accent color (`accent-indigo`'s hue) — departments are compared against each other as categories here, not ranked along a magnitude gradient, so a single-hue sequential ramp would add nothing. Sorted descending by hours. Direct value label at the end of each bar (hours, 1 decimal). No second axis, no legend (one series).

**Query:** one new query, admin-only branch:
```sql
SELECT d.name, COALESCE(SUM(pr.actual_hours), 0) AS hours
FROM departments d
LEFT JOIN users u ON u.department_id = d.id AND u.deleted_at IS NULL
LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
LEFT JOIN shifts s ON s.id = pr.shift_id AND s.start_time >= ? AND s.start_time < ?
WHERE d.is_active = 1
GROUP BY d.id, d.name
ORDER BY hours DESC
```
(bound to `$yearStart`/`$yearEnd`, already computed on the page). Departments with zero hours still show (a 0-length bar / "0.0" label) — that's useful signal, not noise, for a department breakdown.

**Empty state:** if there are no active departments at all, the widget shows the existing "Δεν υπάρχουν δεδομένα." pattern used elsewhere.

## 4. New widget: Συνδρομές προς λήξη/ληγμένες

**Who sees it:** any admin, scoped like the page's other admin widgets — `DEPARTMENT_ADMIN` filters to `u.department_id = $user['department_id']`, `BRANCH_ADMIN` to `u.warehouse_id = $user['warehouse_id']` (same columns `volunteers.php` already filters on), `SYSTEM_ADMIN` sees everyone.

**What it shows:** up to 8 volunteers, latest subscription per volunteer, where `expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)` (covers already-expired too), ordered by `expiry_date ASC` (most urgent first). Each row: name, expiry date, a badge — `bg-danger` "Ληγμένη"/"Λήγει σήμερα" for `expiry_date <= CURDATE()`, `bg-danger` "σε ≤7 μέρες" for ≤7, `bg-warning text-dark` "σε ≤30 μέρες" otherwise — reusing the exact day-bucket thresholds and label wording already used on the volunteer's own dashboard subscription card (`$dashboardSubscriptionColor` logic). A header count badge (like the existing swap-requests widget's count badge) shows the total matching count, which may exceed 8. "Όλες" link to `subscriptions.php`.

**Query:** mirrors the member filter `subscriptions.php` uses (`SUBSCRIPTION_MEMBER_WHERE`, duplicated inline here as a literal `AND` clause since `dashboard.php` doesn't include `subscriptions.php` — not worth including a whole page for one constant):
```sql
SELECT u.id, u.name, vs.expiry_date
FROM users u
JOIN volunteer_subscriptions vs ON vs.id = (
    SELECT vs2.id FROM volunteer_subscriptions vs2
    WHERE vs2.user_id = u.id ORDER BY vs2.expiry_date DESC, vs2.id DESC LIMIT 1
)
WHERE u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0 AND u.is_mission_visitor = 0
  AND vs.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)
  {dept/branch filter}
ORDER BY vs.expiry_date ASC
LIMIT 8
```
Plus a `COUNT(*)` of the same (minus the `LIMIT`) for the header badge.

**Empty state:** "Καμία συνδρομή προς λήξη." — treated as good news, not hidden.

## 5. New widget: Πίσω στα Προαπαιτούμενα

**Who sees it:** admin, same department/branch scoping as above.

**What it shows:** two stacked lists in one card (a small `<h6>` sub-header per group, like other multi-part widgets on the site), each capped at 8 rows, sorted by largest shortfall first:

- **Παρουσίες** — every active, non-external volunteer whose count of attended, non-training missions this year (`YEAR(m.start_datetime) = $currentYear`, mission type in `getAttendanceMissionTypeIds()`) is **less than** `prereq_attendance_goal` (same setting the per-volunteer card already reads). Row shows name, `attended / goal`, and a mini progress bar (reusing the `$attendanceColor` bucket logic: danger <4, warning <7, info otherwise, never success here since success means they already met the goal and wouldn't be behind).
- **Ώρες Τ.Ε.Π.** — every `volunteer_type = 'TRAINEE_RESCUER'` (same check `isTraineeRescuer()` makes) whose summed `actual_hours` on approved+attended, non-training, `mission_type_id = getTepMissionTypeId()` participations is **less than** `prereq_tep_hours_goal`. Row shows name, `hours / goal` (1 decimal), mini progress bar.

Each row links to `volunteer-view.php?id=`. Both lists reuse the exact goal-reading and color-bucketing already written for the per-volunteer progress bars further down `dashboard.php` — this widget is the admin-facing aggregate of logic that already exists, not new business rules.

**Query shape** — one aggregate query per list (not per-volunteer N+1):
```sql
-- Παρουσίες shortfall
SELECT u.id, u.name, COUNT(DISTINCT m.id) AS attended
FROM users u
LEFT JOIN participation_requests pr ON pr.volunteer_id = u.id AND pr.attended = 1 AND pr.is_training = 0
LEFT JOIN shifts s ON s.id = pr.shift_id
LEFT JOIN missions m ON m.id = s.mission_id AND YEAR(m.start_datetime) = ? AND m.mission_type_id IN (...)
WHERE u.role = 'VOLUNTEER' AND u.is_active = 1 AND u.deleted_at IS NULL AND u.is_external = 0
  {dept/branch filter}
GROUP BY u.id, u.name
HAVING attended < ?
ORDER BY attended ASC
LIMIT 8
```
and the analogous shape for Τ.Ε.Π. hours, filtered to `volunteer_type = 'TRAINEE_RESCUER'` and summing `actual_hours` instead of counting missions.

**Empty state per list:** "Όλοι καλύπτουν τον στόχο 🎉" shown independently for each of the two lists (one can be empty while the other isn't). If `prereq_attendance_goal` or `prereq_tep_hours_goal` is `0` (goal disabled), that list is skipped entirely rather than showing everyone as "behind".

## 6. New widget: Νέα Μέλη & Onboarding

**Who sees it:** admin, same department/branch scoping.

**What it shows:** two groups in one card:

- **Πρόσφατες εγγραφές** — volunteers with `created_at >= NOW() - INTERVAL 30 DAY`, newest first, each with a badge: `bg-success` "✓ έκανε βάρδια" if they have ≥1 `participation_requests.attended = 1` ever, else `bg-secondary` "καμία βάρδια ακόμα".
- **Χρειάζονται προσοχή** — volunteers with `created_at < NOW() - INTERVAL 14 DAY` (i.e. past the "still settling in" window) who **still** have zero `attended = 1` participations ever. This is the subset of not-yet-active members old enough that it's worth an admin following up, so it's shown even if they've scrolled out of the "last 30 days" group above.

Both capped at 8, both link to `volunteer-view.php?id=`. The 30-day / 14-day windows are literal constants in the PHP (commented), per the "no new settings" scope decision above.

A volunteer 15–30 days old with zero attendance appears in **both** groups at once — intentional, not a bug: "Πρόσφατες εγγραφές" shows everyone newly registered regardless of progress, while "Χρειάζονται προσοχή" is the persistent follow-up list that keeps showing them after they age out of the "recent" window too. The two lists answer different questions ("who just joined" vs. "who's stuck") and are allowed to overlap for that ~16-day band.

**Query:**
```sql
SELECT u.id, u.name, u.created_at,
       EXISTS(SELECT 1 FROM participation_requests pr WHERE pr.volunteer_id = u.id AND pr.attended = 1) AS has_attended
FROM users u
WHERE u.role = 'VOLUNTEER' AND u.deleted_at IS NULL AND u.is_external = 0
  AND (u.created_at >= NOW() - INTERVAL 30 DAY OR u.created_at < NOW() - INTERVAL 14 DAY)
  {dept/branch filter}
ORDER BY u.created_at DESC
```
split into the two groups in PHP from one fetch (at most a few dozen rows even on a large roster, so no need for two separate queries or a `LIMIT` before splitting — cap each group to 8 after splitting).

**Empty state per group:** "Καμία πρόσφατη εγγραφή." / "Κανείς δεν χρειάζεται προσοχή 🎉" independently.

## 7. New: Streak (volunteer-facing, personal)

**Who sees it:** every volunteer (non-admin branch of the page), placed as a small addition to the existing "Παρουσίες Αποστολών `$currentYear`" progress card (same card, not a new widget box) — a `🔥 N μήνες` badge next to the existing `$missionAttendance / $attendanceGoal` badge.

**Definition:** the number of consecutive calendar months, counting back from the current month, that have at least one `attended = 1`, non-training participation. An **incomplete current month with zero attendance so far never breaks or starts the streak** — the walk simply begins at the previous month instead (a volunteer isn't penalized on the 1st of the month for not having volunteered yet today). Once the walk starts (at the current month if it already has ≥1, otherwise at the previous month), the first month found with zero attendance stops the count. Computed in PHP from one query (not a stored counter — cheap enough to compute per page view, and always correct even if past attendance is edited later):
```sql
SELECT DISTINCT DATE_FORMAT(s.start_time, '%Y-%m') AS ym
FROM participation_requests pr
JOIN shifts s ON s.id = pr.shift_id
WHERE pr.volunteer_id = ? AND pr.attended = 1 AND pr.is_training = 0
ORDER BY ym DESC
```
walked in PHP month-by-month from the current month, stopping at the first gap. A volunteer who has never attended shows no streak badge (streak of 0 isn't worth displaying — the existing "Δεν πληρείτε..." messaging already covers that case).

## Placement & persistence

The four admin widgets join the existing `#draggableWidgets` grid as new `.widget-item` entries with their own `data-widget-id` (`department-breakdown`, `subscriptions-expiring`, `prereq-laggards`, `new-members`), so they're automatically draggable and show/hide-able through the existing Sortable.js + `localStorage` mechanism — no changes to that mechanism, just four more entries in the customize-modal checklist and the `hiddenWidgets` logic already iterating `[data-widget]` elements. The streak badge is not a separate widget (see §7) and isn't added to the customize modal.

## Testing

- PHPUnit test for the fixed Τάσεις Μηνός label (assert the chart script's `json_encode` output contains the expected month labels, not an empty array) — likely lives alongside existing dashboard-related tests.
- Each new query is straightforward enough to spot-check against the dev DB directly; no new pure-logic helpers are introduced that would need their own unit test beyond what already covers `hoursRankTop`/`isTraineeRescuer`/`getAttendanceMissionTypeIds` etc., which this reuses unchanged.
- Manual check in the browser for both an admin and a volunteer account: the four new admin widgets render, drag/hide/reset-layout still work, the streak badge appears for a volunteer with recent attendance and is absent for one with none.
