<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MobilizationPageSourceTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(__DIR__ . '/../' . $file);
    }

    public function testThePageStaysSystemAdminOnlyAndChecksCsrf(): void
    {
        $src = $this->source('mobilization.php');
        $this->assertStringContainsString('requireRole([ROLE_SYSTEM_ADMIN])', $src);
        $this->assertStringContainsString('verifyCsrf()', $src);
    }

    public function testThePageSendsThroughTheSharedFunctions(): void
    {
        $src = $this->source('mobilization.php');
        $this->assertStringContainsString('mobilizationCreate(', $src);
        $this->assertStringContainsString('mobilizationSend(', $src);
        $this->assertStringNotContainsString('sendTelegramBroadcast', $src . $this->source('includes/telegram.php'));
    }
}
