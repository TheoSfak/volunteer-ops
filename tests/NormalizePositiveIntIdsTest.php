<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers normalizePositiveIntIds(), which replaced
 * array_map('intval', post('mission_ids', [])) at dashboard.php's
 * bulk_complete_overdue action. The old code threw a PHP 8 TypeError on a
 * scalar POST value, and silently intval()'d a nested array element to 1,
 * targeting whatever row had that ID.
 */
final class NormalizePositiveIntIdsTest extends TestCase
{
    public function testNonArrayInputReturnsEmpty(): void
    {
        $this->assertSame([], normalizePositiveIntIds('5'));
        $this->assertSame([], normalizePositiveIntIds(5));
        $this->assertSame([], normalizePositiveIntIds(null));
        $this->assertSame([], normalizePositiveIntIds(true));
    }

    public function testNestedArrayElementIsRejectedNotCastToOne(): void
    {
        $this->assertSame([7], normalizePositiveIntIds(['7', ['5']]));
    }

    public function testNonNumericStringIsRejectedNotTruncated(): void
    {
        $this->assertSame([3], normalizePositiveIntIds(['1abc', '3']));
    }

    public function testZeroAndNegativeValuesAreDropped(): void
    {
        $this->assertSame([4], normalizePositiveIntIds(['0', '-1', '4', -5]));
    }

    public function testDuplicatesAreDeduped(): void
    {
        $this->assertSame([2, 9], normalizePositiveIntIds(['2', 9, '2', 9]));
    }

    public function testValidIdsAreKeptAndCastToInt(): void
    {
        $result = normalizePositiveIntIds(['12', 34, ' 56 ']);
        $this->assertSame([12, 34, 56], $result);
        foreach ($result as $id) {
            $this->assertIsInt($id);
        }
    }

    #[DataProvider('rejectedScalarsProvider')]
    public function testRejectedScalarElements($value): void
    {
        $this->assertSame([], normalizePositiveIntIds([$value]));
    }

    public static function rejectedScalarsProvider(): array
    {
        return [
            'empty string'    => [''],
            'float-ish string that is not an int' => ['1.5'],
            'array element'   => [['nested']],
        ];
    }
}
