# SAR Phase 1: Search Rings Become Information Only, Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** The LPB rings on the Action Room map only say where to look first; they no longer create dispatches, routes, areas or sectors.

**Architecture:** Deletion, not replacement. The ring popup keeps only "percent within distance"; the five ring actions, the geometry helpers only they used, their strings and the guide section describing the radial route are removed. Data already created from rings stays, and so does everything that cleans it up.

**Tech Stack:** PHP 8.2, Leaflet, vanilla JS inside `war-room.php`, PHPUnit, `node --test`.

**Spec:** `docs/superpowers/specs/2026-12-22-sar-sectors-design.md` (this plan covers Phase 1 only; see "Following plans" at the end).

## Global Constraints

- Kept: the "Reset search zones" button (`#ringResetBtn`), the `clear_ring_generated` server actions, `ringRoutesTiedTo()`, `offerCancelRingRoutes()`, the `ring_index` columns and validation.
- Kept: `computeMissionRingCoverage()` (the AI digest in `includes/ai-live.php` calls it; Phase 5 replaces it).
- Kept: `pendingRouteSeed` / `pendingDispatchSeed` (also used by `assets/js/war-room-console.js`).
- Every user-facing string exists in Greek and English.
- Commit messages carry no AI attribution line.
- Commands run from `C:\Users\user\Desktop\Projects\volunteer-ops`. PHP is `C:\xampp\php\php.exe`.
- Work on a new branch: `git checkout -b feat/sar-rings-info-only docs/sar-sectors-design`.

## File Structure

| File | Change |
|---|---|
| `war-room.php` | ring rendering simplified; ring actions and ring coverage badge deleted |
| `assets/js/war-room-utils.js` | six ring-only geometry helpers deleted |
| `tests/js/war-room-utils.test.js` | their 19 tests deleted |
| `mission-sector-coverage.php` | no longer computes ring percentages for the page |
| `includes/lang/war-room.php` | 15 ring keys and 4 guide keys deleted, per language |
| `missing-person-guide.php` | "Sector Search" card deleted |
| `tests/SearchRingsInfoOnlyTest.php` | new, guards all of the above |

---

### Task 0: Baseline

- [ ] **Step 1: Branch and record the baseline**

```powershell
git fetch; git checkout -b feat/sar-rings-info-only docs/sar-sectors-design
```
```powershell
node --test tests/js/*.test.js
```
Expected: 746 pass, 0 fail.
```powershell
C:\xampp\php\php.exe vendor/bin/phpunit
```
Expected (measured 2026-12-22 at v3.545.11): 2642 tests, 0 failures, 2 PHPUnit deprecations. The deletion scripts of Tasks 1-3 were dry-run on a copy of that version: all 2642 still passed.

---

### Task 1: Rings lose their actions

**Files:**
- Modify: `war-room.php` (`renderSearchRingsLayer`, the `searchRingsLayer` popup listener, the ring action block before `areaDelete`, the ring coverage badge)
- Modify: `mission-sector-coverage.php:52,61`
- Test: `tests/SearchRingsInfoOnlyTest.php`

**Interfaces:**
- Produces: `renderSearchRingsLayer(item)` with the same signature; each circle still has `.ringIndex` and is still registered with `markMapPickable(circle, {kind: 'ring', ...})`.

- [ ] **Step 1: Write the failing test**

Create `tests/SearchRingsInfoOnlyTest.php`:

```php
<?php

use PHPUnit\Framework\TestCase;

/** The search rings say where to look first. Work is given out as sectors, routes and posts, never from a ring. */
final class SearchRingsInfoOnlyTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    }

    public function testTheRingActionsAreGone(): void
    {
        $page = $this->source('war-room.php');
        foreach (['openDispatchForRing', 'openRouteForRing', 'openInteriorSweepForRing', 'openDivideRingIntoSectors',
                  'openAutoAssignForRing', 'clearRingGenerated', 'ringPolygonPointCount', 'ringCoverageBadgeHtml'] as $name) {
            $this->assertDoesNotMatchRegularExpression('/(function\s+' . $name . '\b|var\s+' . $name . '\s*=)/', $page, $name);
        }
        foreach (['ring-team-select', 'ring-dispatch-btn', 'ring-route-btn', 'ring-interior-sweep-btn',
                  'ring-divide-sectors-btn', 'ring-auto-assign-btn', 'ringCoverageById'] as $needle) {
            $this->assertStringNotContainsString($needle, $page, $needle);
        }
    }

    public function testWhatCleansUpOldRingDataStays(): void
    {
        $page = $this->source('war-room.php');
        foreach (['ringResetBtn', 'function ringRoutesTiedTo', 'function offerCancelRingRoutes'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
        foreach (['mission-sector.php', 'mission-dispatch.php', 'mission-route.php'] as $endpoint) {
            $this->assertStringContainsString('clear_ring_generated', $this->source($endpoint), $endpoint);
        }
    }

    public function testRingsAreDrawnDashedAndThePageAsksForNoRingPercentages(): void
    {
        $this->assertStringContainsString("dashArray: '6 6'", $this->source('war-room.php'));
        $this->assertStringNotContainsString('computeMissionRingCoverage', $this->source('mission-sector-coverage.php'));
    }
}
```

- [ ] **Step 2: Run it, expect failure**

```powershell
C:\xampp\php\php.exe vendor/bin/phpunit tests/SearchRingsInfoOnlyTest.php
```
Expected: 2 failures (actions present, no dashArray), 1 pass.

- [ ] **Step 3: Replace the renderer and delete the actions**

Save this as a throwaway script **outside the repository** (scratchpad), then run it with the repository root as the current directory: `python <scratchpad>\phase1.py`.

```python
import io

P = 'war-room.php'
s = io.open(P, encoding='utf-8', newline='').read()
nl = '\r\n' if '\r\n' in s else '\n'
s = s.replace('\r\n', '\n')

def cut(s, start, end, new=''):
    """Replace from `start` (included) to `end` (excluded). Both must occur exactly once."""
    assert s.count(start) == 1, start
    assert s.count(end) == 1, end
    a, b = s.index(start), s.index(end)
    assert a < b, start
    return s[:a] + new + s[b:]

def once(s, old, new=''):
    assert s.count(old) == 1, old
    return s.replace(old, new)

renderer = r"""function renderSearchRingsLayer(item) {
    if (!searchRingsLayer) return;

    const stillValid = searchRingsEnabled && item && item.last_seen_lat !== null && item.last_seen_lat !== undefined
        && item.last_seen_lng !== null && item.last_seen_lng !== undefined && LPB_RING_TABLE[item.subject_category];
    // The hide/show button only has a job while there are rings to hide.
    document.getElementById('mapRingsToggle')?.classList.toggle('d-none', !stillValid);
    const key = stillValid ? [item.subject_category, item.last_seen_lat, item.last_seen_lng].join('|') : '';

    // The poll comes every few seconds: a ring whose popup is open is left as it is, or it would close mid-read.
    let open = null;
    searchRingsLayer.eachLayer(layer => {
        if (layer.ringKey === key && layer.isPopupOpen && layer.isPopupOpen()) open = layer;
    });
    searchRingsLayer.eachLayer(layer => { if (layer !== open) searchRingsLayer.removeLayer(layer); });
    if (!stillValid) return;

    const radii = LPB_RING_TABLE[item.subject_category];
    const center = [item.last_seen_lat, item.last_seen_lng];
    const pct = [25, 50, 75, 95];
    const byIndex = {};
    if (open) byIndex[open.ringIndex] = open;

    // Largest first, so a click inside the 25% ring answers for the 25% ring.
    for (let i = 3; i >= 0; i--) {
        if (byIndex[i]) continue;
        const km = (radii[i] / 1000).toLocaleString(jsLocale, {minimumFractionDigits: 1, maximumFractionDigits: 1});
        const ringText = t('missing_person.ring_tooltip', {pct: pct[i], km});
        // Faint and dashed: a ring is background, not somebody's ground.
        const circle = L.circle(center, {
            radius: radii[i],
            color: '#7c3aed',
            weight: 1.5,
            opacity: [0.7, 0.55, 0.45, 0.35][i],
            dashArray: '6 6',
            fillColor: '#7c3aed',
            fillOpacity: 0.015,
        }).addTo(searchRingsLayer);
        circle.ringIndex = i;
        circle.ringKey = key;
        circle.bindPopup(ringText);
        markMapPickable(circle, {kind: 'ring', id: i, color: '#7c3aed', title: ringText, sub: t('map_pick.kind_ring')});
        if (i === 3) {
            // Outermost ring only: an always-visible caption, so the circles explain themselves. Bounds come from
            // the geography, not circle.getBounds(), which throws while the rings layer is hidden.
            bindTieredPolygonLabel(circle, `${ringText} — ${t('missing_person.ring_caption')}`, L.latLng(center).toBounds(radii[i] * 2),
                'search-rings-caption', {short: ringText, suffix: '', direction: 'top'});
        } else {
            circle.bindTooltip(ringText, {sticky: true});
        }
        byIndex[i] = circle;
    }

    // Smallest on top: the preserved layer kept its old place in the SVG.
    for (let i = 3; i >= 0; i--) { byIndex[i]?.bringToFront(); }

    applyPolygonLabelTiers(searchRingsLayer);
}
"""

# 1. the renderer, and with it the popup listener that wired the five buttons
s = cut(s, 'function renderSearchRingsLayer(item) {',
        "// Updates only the read-only #missingPersonDisplay block", renderer + '\n')

# 2. the five actions and their helpers
s = cut(s, "// How many boundary points to sample a ring's circumference into", 'function areaDelete(id) {')

# 3. the ring coverage badge
s = cut(s, "// Same badge idiom as sectorCoverageBadgeHtml(), reusing the same generic\n// coverage.badge_tooltip key",
        "// The kind of ground a search area lies on")
s = cut(s, "// Same idea as sectorCoverageById, but for the 4 LPB search rings", 'let media = WR_BOOT.media;')
s = once(s, "        ringCoverageById = result.rings || {};\n")
s = once(s, "    ringCoverageById = {};\n")

io.open(P, 'w', encoding='utf-8', newline='').write(s.replace('\n', nl))

P = 'mission-sector-coverage.php'
s = io.open(P, encoding='utf-8', newline='').read()
s = once(s, ", 'rings' => []]);", ']);')
line = [l for l in s.splitlines(True) if 'computeMissionRingCoverage($missionId)' in l]
assert len(line) == 1
s = s.replace(line[0], '')
io.open(P, 'w', encoding='utf-8', newline='').write(s)
```

- [ ] **Step 4: Fix comments that name deleted functions**

```powershell
git grep -nE "openDispatchForRing|openRouteForRing|openInteriorSweepForRing|openDivideRingIntoSectors|openAutoAssignForRing|ringPolygonPointCount|ringDiscPolygonPoints" -- "*.php" "*.js"
```
Every remaining hit is a comment. In each, remove the clause naming the function (the seed now comes only from `war-room-console.js`; `ring_index` is now set only on old rows). Run the command again: no output except `tests/SearchRingsInfoOnlyTest.php` and `tests/js/` (handled in Task 2).

- [ ] **Step 5: Verify**

```powershell
C:\xampp\php\php.exe -l war-room.php
```
```powershell
C:\xampp\php\php.exe -l mission-sector-coverage.php
```
```powershell
C:\xampp\php\php.exe vendor/bin/phpunit
```
Expected: no syntax errors; the 3 new tests pass; no failure that was not in the baseline. A source test that asserted removed text is updated to the new behaviour, not deleted.

- [ ] **Step 6: Commit**

```powershell
git add -A; git commit -m "feat: search rings are information only"
```

---

### Task 2: Delete the ring geometry helpers

**Files:**
- Modify: `assets/js/war-room-utils.js`
- Modify: `tests/js/war-room-utils.test.js`
- Test: `tests/SearchRingsInfoOnlyTest.php`

**Interfaces:**
- Consumes: Task 1 (no caller is left).
- Produces: `destinationPoint()` stays exported; `circleToPolygonPoints`, `sectorSearchLegPoints`, `sectorSearchLegCount`, `ringDiscPolygonPoints`, `weightedWedgePolygonPoints`, `annularWedgePolygonPoints` no longer exist.

- [ ] **Step 1: Add the failing test** to `SearchRingsInfoOnlyTest`:

```php
    public function testTheRingGeometryIsGone(): void
    {
        $utils = $this->source('assets/js/war-room-utils.js');
        foreach (['circleToPolygonPoints', 'sectorSearchLegPoints', 'sectorSearchLegCount', 'ringDiscPolygonPoints',
                  'weightedWedgePolygonPoints', 'annularWedgePolygonPoints'] as $name) {
            $this->assertStringNotContainsString('function ' . $name, $utils, $name);
        }
        $this->assertStringContainsString('function destinationPoint', $utils);
    }
```

- [ ] **Step 2: Run it, expect 1 failure**

```powershell
C:\xampp\php\php.exe vendor/bin/phpunit tests/SearchRingsInfoOnlyTest.php
```

- [ ] **Step 3: Delete the code and its tests** (throwaway script, same way as Task 1):

```python
import io, re

NAMES = ['circleToPolygonPoints', 'sectorSearchLegPoints', 'sectorSearchLegCount',
         'ringDiscPolygonPoints', 'weightedWedgePolygonPoints', 'annularWedgePolygonPoints']

def edit(path, start, end):
    s = io.open(path, encoding='utf-8', newline='').read()
    assert s.count(start) == 1, start
    assert s.count(end) == 1, end
    s = s[:s.index(start)] + s[s.index(end):]
    for n in NAMES:  # export list / import list: one name per line
        s = re.sub(r'(?m)^[ \t]+%s,\r?\n' % n, '', s)
    io.open(path, 'w', encoding='utf-8', newline='').write(s)

edit('assets/js/war-room-utils.js',
     '// Approximates a circle as an N-point polygon', '// ── Automatic sector grid')
edit('tests/js/war-room-utils.test.js',
     "test('circleToPolygonPoints() returns numPoints points", "test('escapeHtml() escapes all five")
```

In `tests/js/war-room-utils.test.js`, change the comment above `haversineMeters` from `destinationPoint()/circleToPolygonPoints()` to `destinationPoint()`.

- [ ] **Step 4: Verify**

```powershell
node --test tests/js/*.test.js
```
Expected: 727 pass, 0 fail.
```powershell
C:\xampp\php\php.exe vendor/bin/phpunit
```
Expected: no new failure.

- [ ] **Step 5: Commit**

```powershell
git add -A; git commit -m "refactor: remove ring-only geometry helpers"
```

---

### Task 3: Strings and the guide page

**Files:**
- Modify: `includes/lang/war-room.php`
- Modify: `missing-person-guide.php:123-128`
- Test: `tests/SearchRingsInfoOnlyTest.php`

- [ ] **Step 1: Add the failing test**:

```php
    public function testTheRemovedStringsAndTheRadialRouteGuideAreGone(): void
    {
        $lang = $this->source('includes/lang/war-room.php');
        foreach (['missing_person.ring_dispatch_btn', 'missing_person.ring_route_btn', 'missing_person.ring_interior_sweep_btn',
                  'missing_person.ring_divide_sectors_btn', 'missing_person.ring_auto_assign_btn', 'guide.sector_search_'] as $key) {
            $this->assertStringNotContainsString("'" . $key, $lang, $key);
        }
        foreach (['missing_person.ring_tooltip', 'missing_person.ring_reset_confirm', 'guide.rings_explainer'] as $key) {
            $this->assertSame(2, substr_count($lang, "'" . $key . "'"), $key . ' in Greek and English');
        }
        $this->assertStringNotContainsString('sector_search', $this->source('missing-person-guide.php'));
    }
```

- [ ] **Step 2: Run it, expect 1 failure**

```powershell
C:\xampp\php\php.exe vendor/bin/phpunit tests/SearchRingsInfoOnlyTest.php
```

- [ ] **Step 3: Delete** (throwaway script):

```python
import io, re

KEYS = ['missing_person.ring_' + k for k in (
    'dispatch_btn', 'route_btn', 'interior_sweep_btn', 'generated_label', 'interior_generated_label',
    'divide_sectors_btn', 'sectors_area_label', 'team_select_label', 'auto_assign_btn',
    'auto_assign_no_eligible_teams', 'auto_assign_area_label', 'auto_assign_route_label',
    'auto_assign_partial_failure', 'clear_failed', 'replace_confirm')]
KEYS += ['guide.sector_search_' + k for k in ('section_title', 'explainer', 'why', 'caveat')]

P = 'includes/lang/war-room.php'
lines = io.open(P, encoding='utf-8', newline='').read().splitlines(True)
pattern = re.compile(r"^\s*'(%s)'\s*=>" % '|'.join(map(re.escape, KEYS)))
kept = [l for l in lines if not pattern.match(l)]
assert len(lines) - len(kept) == 2 * len(KEYS), len(lines) - len(kept)
io.open(P, 'w', encoding='utf-8', newline='').write(''.join(kept))

P = 'missing-person-guide.php'
s = io.open(P, encoding='utf-8', newline='').read()
new, n = re.subn(r'[ \t]*<div class="guide-card">\s*<h2><i class="bi bi-diagram-3 me-1"></i> <\?= t\(\'guide\.sector_search_section_title\'\).*?</div>\s*</div>\r?\n(\r?\n)?',
                 '', s, flags=re.S)
assert n == 1
io.open(P, 'w', encoding='utf-8', newline='').write(new)
```

- [ ] **Step 4: Verify**

```powershell
C:\xampp\php\php.exe -l includes/lang/war-room.php
```
```powershell
C:\xampp\php\php.exe -l missing-person-guide.php
```
```powershell
C:\xampp\php\php.exe vendor/bin/phpunit
```
Expected: no syntax errors, no new failure.

- [ ] **Step 5: Commit**

```powershell
git add -A; git commit -m "chore: drop ring action strings and the radial route guide"
```

---

### Task 4: Browser check and release notes

**Files:**
- Modify: `config.php:14`, `sw.js:28`, `CHANGELOG.md`

- [ ] **Step 1: Check in the browser.** Copy `war-room.php`, `mission-sector-coverage.php`, `assets/js/war-room-utils.js`, `includes/lang/war-room.php` and `missing-person-guide.php` to `C:\Users\user\Desktop\volunteerops` (the non-git copy XAMPP serves). Open a missing-person mission in the Action Room with search rings enabled; ask Theodore to sign in if needed. Confirm:
  1. Four faint dashed rings, outer caption visible.
  2. Clicking a ring shows one line of text and no button.
  3. "Reset search zones" is still there.
  4. Coverage mode turns on and off with no console error.
  5. New Dispatch and New Route from the console still open (they share the seed variables).
  6. The guide page has no "Sector Search" card.
  7. Same map on a 375 px wide viewport.

- [ ] **Step 2: Version.** In `config.php` set `APP_VERSION` to `3.546.0`; in `sw.js` set `CACHE_VERSION` to `vo-v3.546.0`. In `CHANGELOG.md`, remove `(Latest)` from the v3.545.11 heading and add above it:

```markdown
### v3.546.0 - 2026-12-22 (Latest)
- Change: the missing-person search rings are now information only. They are drawn faint and dashed and their popup gives the percentage and distance. The five ring actions (send team, perimeter route, interior sweep, divide into sectors, auto-assign) are gone: their routes put up to 30 numbered points on the map and their radial legs left kilometres of ground between them. Work is given out as sectors, routes and dispatches. Data created from rings earlier stays and "Reset search zones" still clears it.
```

(If `origin/main` has moved past v3.545.11 by then, take the next free minor version and today's date.)

- [ ] **Step 3: Final run and commit**

```powershell
node --test tests/js/*.test.js
```
```powershell
C:\xampp\php\php.exe vendor/bin/phpunit
```
```powershell
git add -A; git commit -m "v3.546.0: search rings are information only"
```

Do not push or deploy without Theodore's go-ahead.

---

## Following plans

One plan per phase, written when the previous phase has shipped, so that it describes the code as it then is:

2. Tactic per assignment, time estimate, large-sector warning.
3. Lanes and the team's phone screen.
4. Drawing sectors by hand with snapping.
5. Area per ring and impassable ground.
6. Multi-day search.
