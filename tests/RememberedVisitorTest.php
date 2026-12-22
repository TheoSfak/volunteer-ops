<?php

use PHPUnit\Framework\TestCase;

/**
 * A mission visitor who left the Action Room by mistake gets straight back in:
 * the phone is remembered for as long as their one mission is open.
 */
final class RememberedVisitorTest extends TestCase
{
    private function row(array $over = []): array
    {
        return $over + ['is_active' => 1, 'is_mission_visitor' => 0, 'approval_status' => 'APPROVED', 'mission_visitor_mission_id' => null];
    }

    public function testVisitorIsAllowedWhileTheMissionIsOpen(): void
    {
        $this->assertTrue(rememberedLoginAllowed($this->row(['is_mission_visitor' => 1]), true));
    }

    public function testVisitorIsRefusedOnceTheMissionIsNotOpen(): void
    {
        $this->assertFalse(rememberedLoginAllowed($this->row(['is_mission_visitor' => 1]), false));
    }

    public function testRemovedVisitorIsRefused(): void
    {
        $this->assertFalse(rememberedLoginAllowed($this->row(['is_mission_visitor' => 1, 'is_active' => 0]), true));
    }

    public function testOrdinaryAccountKeepsTheSameGates(): void
    {
        $this->assertTrue(rememberedLoginAllowed($this->row(), false));
        $this->assertFalse(rememberedLoginAllowed($this->row(['approval_status' => 'PENDING']), false));
        $this->assertFalse(rememberedLoginAllowed($this->row(['is_active' => 0]), false));
    }

    public function testVisitorIsRememberedEvenWhenRememberMeIsTurnedOff(): void
    {
        $this->assertSame(VISITOR_REMEMBER_DAYS, rememberDaysFor(true, 0));
        $this->assertSame(0, rememberDaysFor(false, 0));
        $this->assertSame(14, rememberDaysFor(false, 14));
    }

    public function testQrOfAnotherMissionIsNotSwallowedByTheOldOne(): void
    {
        $this->assertTrue(visitorScannedAnotherMission('visitor-join.php', 8, 5));
        $this->assertFalse(visitorScannedAnotherMission('visitor-join.php', 5, 5));
        $this->assertFalse(visitorScannedAnotherMission('visitor-join.php', null, 5));
        $this->assertFalse(visitorScannedAnotherMission('dashboard.php', 8, 5));
    }

    public function testRegistrationRemembersThePhone(): void
    {
        $src = file_get_contents(__DIR__ . '/../includes/auth.php');
        $fn = substr($src, strpos($src, 'function establishMissionVisitorSession'));
        $fn = substr($fn, 0, strpos($fn, "\n}\n"));
        $this->assertStringContainsString('issueRememberToken($userId, VISITOR_REMEMBER_DAYS)', $fn);
    }

    public function testVisitorLogoutAsksFirst(): void
    {
        $src = file_get_contents(__DIR__ . '/../includes/header.php');
        $this->assertStringContainsString("t('visitor.logout_confirm')", $src);
    }
}
