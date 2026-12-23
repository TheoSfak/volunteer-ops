<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Migration 239: the columns call-out replies are stored in. */
final class MobilizationSchemaTest extends TestCase
{
    /** @return array<string,string> column name => type */
    private function columns(string $table): array
    {
        $out = [];
        foreach (dbFetchAll("SHOW COLUMNS FROM {$table}") as $c) {
            $out[$c['Field']] = $c['Type'];
        }
        return $out;
    }

    public function testRecipientsCanHoldAnAnswer(): void
    {
        $cols = $this->columns('mobilization_broadcast_recipients');
        foreach (['channel', 'token', 'answer', 'answered_at'] as $name) {
            $this->assertArrayHasKey($name, $cols);
        }
        $this->assertStringContainsString("'pending'", $cols['status']);
    }

    public function testBroadcastsCanBeClosed(): void
    {
        $cols = $this->columns('mobilization_broadcasts');
        $this->assertArrayHasKey('closed_at', $cols);
        $this->assertArrayHasKey('closed_by', $cols);
    }
}
