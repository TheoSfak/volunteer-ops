<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regression for the single-mission create INSERT in mission-form.php: the
 * VALUES clause once had one fewer `?` than the column list had columns
 * (missing the created_by slot before the two NOW() calls), which MySQL
 * only caught at insert time as "Column count doesn't match value count"
 * (error 1136) — a mismatch php -l can't see. Pinned at the source level
 * since the INSERT isn't behind a callable function.
 */
final class MissionFormCreateInsertColumnCountTest extends TestCase
{
    public function test_single_mission_insert_has_as_many_value_slots_as_columns(): void
    {
        $s = file_get_contents(__DIR__ . '/../mission-form.php');
        $this->assertNotFalse($s, 'cannot read mission-form.php');

        $this->assertSame(
            1,
            preg_match('/\/\/ ── SINGLE MISSION.*?INSERT INTO missions\s*\(([^)]*)\)\s*VALUES \((.*?)\)";/s', $s, $m),
            'single-mission create INSERT not found in its expected shape'
        );
        [, $columns, $values] = $m;

        $columnCount = count(array_filter(array_map('trim', explode(',', $columns)), fn($c) => $c !== ''));
        $valueSlotCount = substr_count($values, '?') + substr_count($values, 'NOW()');

        $this->assertSame(
            $columnCount,
            $valueSlotCount,
            "column list has {$columnCount} columns but VALUES has {$valueSlotCount} slots"
        );
    }
}
