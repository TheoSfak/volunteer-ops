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
            'CASE WHEN s.start_time >= ? AND s.start_time < ? THEN pr.actual_hours ELSE 0 END',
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
}
