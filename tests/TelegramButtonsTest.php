<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TelegramButtonsTest extends TestCase
{
    protected function setUp(): void
    {
        db()->beginTransaction();
        dbExecute("DELETE FROM settings WHERE setting_key = 'telegram_webhook_updates'");
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    public function testOnlyBlockedOrMissingChatsAreDeadLinks(): void
    {
        $this->assertTrue(telegramLinkIsDead(['ok' => false, 'error_code' => 403]));
        $this->assertTrue(telegramLinkIsDead(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']));
        $this->assertFalse(telegramLinkIsDead(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: BUTTON_DATA_INVALID']));
        $this->assertFalse(telegramLinkIsDead(['ok' => true]));
        $this->assertFalse(telegramLinkIsDead(null));
    }

    public function testRegistersAgainOnlyWhileTheSettingIsMissing(): void
    {
        $calls = 0;
        $register = function () use (&$calls) { $calls++; return ['ok' => false]; };
        $this->assertFalse(telegramEnsureButtonUpdates($register));
        $this->assertSame(1, $calls);

        dbExecute("INSERT INTO settings (setting_key, setting_value, created_at, updated_at) VALUES ('telegram_webhook_updates', 'message,callback_query', NOW(), NOW())");
        $this->assertTrue(telegramEnsureButtonUpdates($register));
        $this->assertSame(1, $calls);
    }
}
