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

    public function test_streak_badge_is_wired_into_the_attendance_card(): void
    {
        $s = self::src();
        $this->assertStringContainsString('volunteerAttendanceStreak((int) $user[\'id\'])', $s);
        $this->assertStringContainsString('$volunteerStreak > 0', $s);
    }

    public function test_three_stat_cards_have_sparkline_canvases(): void
    {
        $s = self::src();
        foreach (['id="dashSparkMissions"', 'id="dashSparkVolunteers"', 'id="dashSparkHours"'] as $needle) {
            $this->assertStringContainsString($needle, $s, $needle);
        }
    }

    public function test_new_accent_colors_and_motion_css_are_present(): void
    {
        $s = self::src();
        foreach (['.ds-widget.accent-indigo', '.ds-widget.accent-rose', '.ds-widget.accent-amber', '.ds-widget.accent-teal',
                  '@keyframes dashFadeUp', 'prefers-reduced-motion'] as $needle) {
            $this->assertStringContainsString($needle, $s, $needle);
        }
    }

    public function test_department_breakdown_widget_exists_and_sums_hours_with_a_case_guard(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="department-breakdown"', $s);
        $this->assertStringContainsString("ROLE_SYSTEM_ADMIN", $s);
        $this->assertStringContainsString(
            'CASE WHEN m.id IS NOT NULL AND s.start_time >= ? AND s.start_time < ? THEN pr.actual_hours ELSE 0 END',
            $s,
            'the hours SUM must be guarded by CASE, not filtered in the shifts JOIN ON clause (that would drop zero-hour departments)'
        );
    }

    public function test_department_chart_script_reads_are_inside_the_system_admin_gate(): void
    {
        $s = self::src();
        $gate = "<?php if (\$user['role'] === ROLE_SYSTEM_ADMIN): ?>";
        $endif = '<?php endif; ?>';

        $chartPos = strpos($s, "getElementById('departmentBreakdownChart')");
        $this->assertNotFalse($chartPos, 'departmentBreakdownChart chart-init must exist');

        $gateOpen = strrpos(substr($s, 0, $chartPos), $gate);
        $this->assertNotFalse($gateOpen, 'chart-init must be preceded by a SYSTEM_ADMIN gate');

        $gateClose = strpos($s, $endif, $chartPos);
        $this->assertNotFalse($gateClose, 'chart-init must be followed by an endif closing its gate');

        // No endif may close some other block between the gate opener and the chart init,
        // otherwise the gate does not actually wrap the chart script.
        $this->assertSame(
            0,
            substr_count(substr($s, $gateOpen, $chartPos - $gateOpen), $endif),
            'the SYSTEM_ADMIN gate must not be closed before the department chart script'
        );

        $gated = substr($s, $gateOpen, $gateClose - $gateOpen);
        $this->assertStringContainsString("array_column(\$departmentBreakdown, 'name')", $gated, 'labels read must be gated');
        $this->assertStringContainsString("array_column(\$departmentBreakdown, 'hours')", $gated, 'data read must be gated');
    }

    public function test_subscriptions_expiring_widget_exists_and_excludes_guests(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="subscriptions-expiring"', $s);
        $this->assertStringContainsString('is_external = 0 AND u.is_mission_visitor = 0', $s);
        $this->assertStringContainsString("DATE_ADD(CURDATE(), INTERVAL 30 DAY)", $s);
    }

    /** Byte offset of the <?php endif/endforeach/endwhile that closes the block opened at $openPos
     *  (depth-aware, so nested blocks are skipped). Returns false when unmatched. */
    private static function matchingEndPos(string $s, int $openPos): int|false
    {
        preg_match_all('/<\?php\s+(if\s*\(|foreach\s*\(|while\s*\(|end(?:if|foreach|while)\b)/', $s, $m, PREG_OFFSET_CAPTURE, $openPos);
        $depth = 0;
        foreach ($m[1] as [$token, $pos]) {
            if (str_starts_with($token, 'end')) {
                $depth--;
                if ($depth === 0) {
                    return $pos;
                }
            } else {
                $depth++;
            }
        }
        return false;
    }

    public function test_subscriptions_widget_markup_sits_inside_the_is_admin_gate(): void
    {
        $s = self::src();
        $gate = '<?php if (isAdmin()): ?>';

        $containerPos = strpos($s, 'id="draggableWidgets"');
        $this->assertNotFalse($containerPos, '#draggableWidgets container must exist');
        $gateOpen = strrpos(substr($s, 0, $containerPos), $gate);
        $this->assertNotFalse($gateOpen, '#draggableWidgets must be preceded by an isAdmin() gate');
        $gateClose = self::matchingEndPos($s, $gateOpen);
        $this->assertNotFalse($gateClose, 'the isAdmin() gate must have a matching endif');
        $this->assertGreaterThan($containerPos, $gateClose, 'the isAdmin() gate must enclose #draggableWidgets');

        $widgetPos = strpos($s, 'data-widget-id="subscriptions-expiring"');
        $this->assertNotFalse($widgetPos);
        $this->assertGreaterThan($gateOpen, $widgetPos, 'subscriptions widget must be inside the isAdmin() gate');
        $this->assertLessThan($gateClose, $widgetPos, 'subscriptions widget must be inside the isAdmin() gate');
    }

    public function test_subscriptions_customize_checkbox_is_wrapped_in_its_own_is_admin_gate(): void
    {
        $s = self::src();
        $gate = '<?php if (isAdmin()): ?>';

        $checkboxPos = strpos($s, 'data-widget="subscriptions-expiring"');
        $this->assertNotFalse($checkboxPos, 'customize-modal checkbox must exist');

        $gateOpen = strrpos(substr($s, 0, $checkboxPos), $gate);
        $this->assertNotFalse($gateOpen, 'customize-modal checkbox must be preceded by an isAdmin() gate');
        $gateClose = self::matchingEndPos($s, $gateOpen);
        $this->assertNotFalse($gateClose);
        $this->assertGreaterThan($checkboxPos, $gateClose, 'checkbox must be inside its isAdmin() gate');

        $gated = substr($s, $gateOpen, $gateClose - $gateOpen);
        $this->assertStringNotContainsString('data-widget="monthly-trends"', $gated, 'the gate must wrap only the subscriptions checkbox, not the shared list');
        $this->assertStringContainsString('</label>', $gated);
    }

    public function test_subscriptions_queries_use_latest_subscription_correlated_subquery_and_dept_filter(): void
    {
        $s = self::src();
        $start = strpos($s, '$subscriptionsExpiring = dbFetchAll(');
        // Stop at the Πίσω στα Προαπαιτούμενα block (added after the subscriptions queries)
        // so the slice covers only the subscriptions queries.
        $end = strpos($s, '$currentYear = (int) date(\'Y\');', $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);
        $block = substr($s, $start, $end - $start);

        $this->assertSame(
            2,
            substr_count($block, 'ORDER BY vs2.expiry_date DESC, vs2.id DESC LIMIT 1'),
            'both list and count queries must pick each user\'s latest subscription via the correlated subquery'
        );
        $this->assertStringNotContainsString('GROUP BY', $block, 'latest-subscription lookup must not use GROUP BY + MAX');
        $this->assertStringNotContainsString('MAX(', $block, 'latest-subscription lookup must not use GROUP BY + MAX');
        $this->assertSame(2, substr_count($block, '$userDeptFilter'), 'department filter must be applied in both queries');
        $this->assertSame(2, substr_count($block, '$userDeptParams'), 'department params must be passed to both queries');
    }

    public function test_subscriptions_badge_buckets_seven_days_or_less_as_danger(): void
    {
        $s = self::src();
        $this->assertStringContainsString(
            "\$subBadgeClass = \$subDays <= 7 ? 'bg-danger' : 'bg-warning text-dark';",
            $s,
            'badge must be bg-danger for <= 7 days and bg-warning otherwise'
        );
    }

    public function test_prereq_laggards_widget_exists_and_guards_the_tep_hours_sum(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="prereq-laggards"', $s);
        $this->assertStringContainsString('HAVING attended <', $s);
        $this->assertStringContainsString(
            'CASE WHEN COALESCE(pr.override_mission_type_id, m.mission_type_id) = ? THEN COALESCE(pr.actual_hours, TIMESTAMPDIFF(HOUR, s.start_time, s.end_time)) ELSE 0 END',
            $s,
            'the Τ.Ε.Π. hours SUM must be guarded by CASE, not filtered in the missions JOIN ON clause'
        );
    }

    public function test_prereq_attendance_query_is_guarded_against_empty_in_list(): void
    {
        $s = self::src();
        $guardPos = strpos($s, 'if ($attendanceGoal > 0 && !empty($attTypeIds))');
        $this->assertNotFalse($guardPos, 'attendance-laggards query must skip when the mission-type list is empty');
        $queryPos = strpos($s, 'HAVING attended <');
        $this->assertNotFalse($queryPos);
        $this->assertLessThan($queryPos, $guardPos, 'the empty-list guard must come before the attendance-laggards query');

        // The query must sit inside the guard's braces, not merely after the guard text.
        $open = strpos($s, '{', $guardPos);
        $depth = 0;
        $close = false;
        for ($i = $open; $i < strlen($s); $i++) {
            if ($s[$i] === '{') {
                $depth++;
            } elseif ($s[$i] === '}' && --$depth === 0) {
                $close = $i;
                break;
            }
        }
        $this->assertNotFalse($close, 'the guard block must have a closing brace');
        $this->assertGreaterThan($queryPos, $close, 'the attendance-laggards query must be inside the guard block');
    }

    public function test_prereq_attendance_widget_shows_a_distinct_message_when_mission_types_are_missing(): void
    {
        $s = self::src();
        $msg = 'Δεν έχουν οριστεί είδη αποστολών για τις παρουσίες.';
        $this->assertStringContainsString('$attendanceMisconfigured = $attendanceGoal > 0 && empty($attTypeIds);', $s);

        $disabledPos = strpos($s, 'Ο στόχος παρουσιών είναι απενεργοποιημένος.');
        $msgPos = strpos($s, $msg);
        $successPos = strpos($s, '<?php elseif (empty($prereqAttendanceLaggards)): ?>');
        $this->assertNotFalse($disabledPos);
        $this->assertNotFalse($msgPos, 'the misconfiguration message must be rendered');
        $this->assertNotFalse($successPos);
        $this->assertLessThan($msgPos, $disabledPos, 'goal-disabled branch must come before the misconfiguration branch');
        $this->assertLessThan($successPos, $msgPos, 'misconfiguration branch must come before the success branch');
        $this->assertStringContainsString('elseif ($attendanceMisconfigured):', $s);
    }

    public function test_prereq_laggards_widget_sits_inside_the_is_admin_gate(): void
    {
        $s = self::src();
        $gate = '<?php if (isAdmin()): ?>';

        $containerPos = strpos($s, 'id="draggableWidgets"');
        $this->assertNotFalse($containerPos);
        $gateOpen = strrpos(substr($s, 0, $containerPos), $gate);
        $this->assertNotFalse($gateOpen, '#draggableWidgets must be preceded by an isAdmin() gate');
        $gateClose = self::matchingEndPos($s, $gateOpen);
        $this->assertNotFalse($gateClose, 'the isAdmin() gate must have a matching endif');
        $this->assertGreaterThan($containerPos, $gateClose, 'the isAdmin() gate must enclose #draggableWidgets');

        $widgetPos = strpos($s, 'data-widget-id="prereq-laggards"');
        $this->assertNotFalse($widgetPos);
        $this->assertGreaterThan($gateOpen, $widgetPos, 'prereq widget must be inside the isAdmin() gate');
        $this->assertLessThan($gateClose, $widgetPos, 'prereq widget must be inside the isAdmin() gate');
    }

    public function test_prereq_customize_checkbox_is_wrapped_in_its_own_is_admin_gate(): void
    {
        $s = self::src();
        $gate = '<?php if (isAdmin()): ?>';

        $checkboxPos = strpos($s, 'data-widget="prereq-laggards"');
        $this->assertNotFalse($checkboxPos, 'customize-modal checkbox must exist');

        $gateOpen = strrpos(substr($s, 0, $checkboxPos), $gate);
        $this->assertNotFalse($gateOpen, 'customize-modal checkbox must be preceded by an isAdmin() gate');
        $gateClose = self::matchingEndPos($s, $gateOpen);
        $this->assertNotFalse($gateClose);
        $this->assertGreaterThan($checkboxPos, $gateClose, 'checkbox must be inside its isAdmin() gate');

        $gated = substr($s, $gateOpen, $gateClose - $gateOpen);
        $this->assertStringNotContainsString('data-widget="monthly-trends"', $gated, 'the gate must wrap only the prereq checkbox, not the shared list');
        $this->assertStringContainsString('</label>', $gated);
    }

    public function test_new_members_widget_exists_and_the_two_groups_overlap_intentionally(): void
    {
        $s = self::src();
        $this->assertStringContainsString('data-widget-id="new-members"', $s);
        $this->assertStringContainsString('$recentMembers', $s);
        $this->assertStringContainsString('$stuckMembers', $s);
        $this->assertStringContainsString("has_attended", $s);

        // Overlap is intentional (15-30 day-old members can be in both lists): the
        // two lists are independent queries, never one query split/deduped in PHP.
        $this->assertStringNotContainsString('$newMembersRows', $s, 'the combined tautological query must be gone');
        $this->assertStringNotContainsString('(u.created_at >= ? OR u.created_at < ?)', $s);
    }

    public function test_new_members_queries_are_bounded_and_independent(): void
    {
        $s = self::src();

        $recentPos = strpos($s, '$recentMembers = dbFetchAll(');
        $stuckPos = strpos($s, '$stuckMembers = dbFetchAll(');
        $this->assertNotFalse($recentPos);
        $this->assertNotFalse($stuckPos);

        $statsPos = strpos($s, '$stats = [', $stuckPos);
        $this->assertNotFalse($statsPos);
        $recentSql = substr($s, $recentPos, $stuckPos - $recentPos);
        $stuckSql = substr($s, $stuckPos, $statsPos - $stuckPos);

        // Recent: only the 30-day lower bound, bounded by SQL LIMIT.
        $this->assertStringContainsString('AND u.created_at >= ?', $recentSql);
        $this->assertStringNotContainsString('u.created_at < ?', $recentSql);
        $this->assertStringContainsString('ORDER BY u.created_at DESC', $recentSql);
        $this->assertStringContainsString('LIMIT 8', $recentSql);

        // Stuck: only the 14-day upper bound plus never-attended, bounded by SQL LIMIT.
        $this->assertStringContainsString('AND u.created_at < ?', $stuckSql);
        $this->assertStringContainsString('NOT EXISTS(SELECT 1 FROM participation_requests pr', $stuckSql);
        $this->assertStringNotContainsString('u.created_at >= ?', $stuckSql);
        $this->assertStringContainsString('LIMIT 8', $stuckSql);

        // Both reuse the department filter with matching params.
        $this->assertStringContainsString('array_merge([ROLE_VOLUNTEER, $stuckThreshold], $userDeptParams)', $s);
        $this->assertStringContainsString('array_merge([ROLE_VOLUNTEER, $newMembersThreshold], $userDeptParams)', $s);
    }

    public function test_prereq_laggards_have_tie_breaker_and_total_count_badges(): void
    {
        $s = self::src();
        $this->assertStringContainsString('ORDER BY attended ASC, u.name ASC', $s);
        $this->assertStringContainsString('ORDER BY hours ASC, u.name ASC', $s);
        $this->assertStringContainsString('$prereqAttendanceTotal = count($prereqAttendanceLaggards);', $s);
        $this->assertStringContainsString('$prereqTepTotal = count($prereqTepLaggards);', $s);
        $this->assertStringContainsString('array_slice($prereqAttendanceLaggards, 0, 8)', $s);
        $this->assertStringContainsString('array_slice($prereqTepLaggards, 0, 8)', $s);
        $this->assertStringContainsString('$prereqAttendanceTotal', $s);
        $this->assertStringContainsString('$prereqTepTotal', $s);
    }

    public function test_entrance_stagger_covers_ten_draggable_widgets(): void
    {
        $s = self::src();
        $this->assertStringContainsString('#draggableWidgets .widget-item:nth-child(9) > .ds-widget { animation-delay: .36s; }', $s);
        $this->assertStringContainsString('#draggableWidgets .widget-item:nth-child(10) > .ds-widget { animation-delay: .40s; }', $s);
    }

    public function test_new_members_widget_sits_inside_the_is_admin_gate(): void
    {
        $s = self::src();
        $gate = '<?php if (isAdmin()): ?>';

        $containerPos = strpos($s, 'id="draggableWidgets"');
        $this->assertNotFalse($containerPos);
        $gateOpen = strrpos(substr($s, 0, $containerPos), $gate);
        $this->assertNotFalse($gateOpen, '#draggableWidgets must be preceded by an isAdmin() gate');
        $gateClose = self::matchingEndPos($s, $gateOpen);
        $this->assertNotFalse($gateClose, 'the isAdmin() gate must have a matching endif');
        $this->assertGreaterThan($containerPos, $gateClose, 'the isAdmin() gate must enclose #draggableWidgets');

        $widgetPos = strpos($s, 'data-widget-id="new-members"');
        $this->assertNotFalse($widgetPos);
        $this->assertGreaterThan($gateOpen, $widgetPos, 'new-members widget must be inside the isAdmin() gate');
        $this->assertLessThan($gateClose, $widgetPos, 'new-members widget must be inside the isAdmin() gate');
    }

    public function test_new_members_customize_checkbox_is_wrapped_in_its_own_is_admin_gate(): void
    {
        $s = self::src();
        $gate = '<?php if (isAdmin()): ?>';

        $checkboxPos = strpos($s, 'data-widget="new-members"');
        $this->assertNotFalse($checkboxPos, 'customize-modal checkbox must exist');

        $gateOpen = strrpos(substr($s, 0, $checkboxPos), $gate);
        $this->assertNotFalse($gateOpen, 'customize-modal checkbox must be preceded by an isAdmin() gate');
        $gateClose = self::matchingEndPos($s, $gateOpen);
        $this->assertNotFalse($gateClose);
        $this->assertGreaterThan($checkboxPos, $gateClose, 'checkbox must be inside its isAdmin() gate');

        $gated = substr($s, $gateOpen, $gateClose - $gateOpen);
        $this->assertStringNotContainsString('data-widget="prereq-laggards"', $gated, 'the gate must wrap only the new-members checkbox');
        $this->assertStringContainsString('</label>', $gated);
    }

    public function test_prereq_laggards_respect_the_per_participation_mission_type_override(): void
    {
        $s = self::src();

        // Attendance laggards: the attendance-type filter uses the effective (override-aware) type.
        $attPos = strpos($s, '$prereqAttendanceLaggards = dbFetchAll(');
        $tepPos = strpos($s, '$prereqTepLaggards = dbFetchAll(');
        $this->assertNotFalse($attPos);
        $this->assertNotFalse($tepPos);
        $attSql = substr($s, $attPos, $tepPos - $attPos);
        $this->assertStringContainsString('COALESCE(pr.override_mission_type_id, m.mission_type_id) IN ($attPlaceholders)', $attSql);
        $this->assertStringNotContainsString('m.mission_type_id IN ($attPlaceholders)', $attSql);

        // Τ.Ε.Π. laggards: type guard and hours both align with the volunteer profile page.
        $tepEnd = strpos($s, '$prereqTepTotal = count($prereqTepLaggards);', $tepPos);
        $this->assertNotFalse($tepEnd);
        $tepSql = substr($s, $tepPos, $tepEnd - $tepPos);
        $this->assertStringContainsString(
            'CASE WHEN COALESCE(pr.override_mission_type_id, m.mission_type_id) = ? THEN COALESCE(pr.actual_hours, TIMESTAMPDIFF(HOUR, s.start_time, s.end_time)) ELSE 0 END',
            $tepSql
        );
        $this->assertStringNotContainsString('CASE WHEN m.mission_type_id = ?', $tepSql);
    }

    public function test_stuck_members_list_excludes_deactivated_accounts_but_recent_list_does_not(): void
    {
        $s = self::src();

        $recentPos = strpos($s, '$recentMembers = dbFetchAll(');
        $stuckPos = strpos($s, '$stuckMembers = dbFetchAll(');
        $this->assertNotFalse($recentPos);
        $this->assertNotFalse($stuckPos);
        $statsPos = strpos($s, '$stats = [', $stuckPos);
        $this->assertNotFalse($statsPos);
        $recentSql = substr($s, $recentPos, $stuckPos - $recentPos);
        $stuckSql = substr($s, $stuckPos, $statsPos - $stuckPos);

        // Stuck: deactivated accounts are excluded.
        $this->assertStringContainsString('AND u.is_active = 1', $stuckSql);
        // Recent: must keep surfacing pending (is_active = 0) new registrations.
        $this->assertStringNotContainsString('is_active', $recentSql);
    }

    public function test_department_breakdown_excludes_soft_deleted_missions(): void
    {
        $s = self::src();

        $start = strpos($s, '$departmentBreakdown = dbFetchAll(');
        $this->assertNotFalse($start);
        $end = strpos($s, '// Subscriptions expiring', $start);
        $this->assertNotFalse($end);
        $deptSql = substr($s, $start, $end - $start);

        $this->assertStringContainsString('LEFT JOIN missions m ON m.id = s.mission_id AND m.deleted_at IS NULL', $deptSql);
        $this->assertStringContainsString('CASE WHEN m.id IS NOT NULL AND s.start_time >= ?', $deptSql);
    }
}
