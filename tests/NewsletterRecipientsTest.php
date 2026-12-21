<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Covers normalizeAllowedStrings() and the hardening added to
 * buildRecipientQuery() in includes/newsletter-functions.php: a scalar
 * $_GET['roles']/$_POST['filter_roles'] used to throw a PHP 8 TypeError at
 * the buildRecipientQuery(array $roles, ...) call boundary (fixed at the
 * newsletter-form.php call sites, not testable here since it's a type-hint
 * violation outside the function), and a nested array element (e.g.
 * filter_roles[][]=x) reached the SQL bind and threw "Array to string
 * conversion" (fixed inside buildRecipientQuery itself, covered below).
 *
 * The deptId>0 + empty roles "all roles in that department" behavior is
 * intentionally left untouched and untested here - see the docblock on
 * buildRecipientQuery() for why.
 */
final class NewsletterRecipientsTest extends TestCase
{
    protected function setUp(): void
    {
        db()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (db()->inTransaction()) {
            db()->rollBack();
        }
    }

    private function makeUser(string $role): int
    {
        return (int) dbInsert(
            "INSERT INTO users (name, email, password, role, is_active) VALUES (?, ?, ?, ?, 1)",
            ['Newsletter test ' . $role, 'nl-' . uniqid('', true) . '@example.invalid', 'x', $role]
        );
    }

    // -- normalizeAllowedStrings() --------------------------------------

    public function testNonArrayInputReturnsEmpty(): void
    {
        $allowlist = [ROLE_VOLUNTEER, ROLE_SHIFT_LEADER];
        $this->assertSame([], normalizeAllowedStrings('VOLUNTEER', $allowlist));
        $this->assertSame([], normalizeAllowedStrings(null, $allowlist));
    }

    public function testNestedArrayElementIsDropped(): void
    {
        $allowlist = [ROLE_VOLUNTEER];
        $this->assertSame([ROLE_VOLUNTEER], normalizeAllowedStrings([ROLE_VOLUNTEER, ['nested']], $allowlist));
    }

    public function testStringNotInAllowlistIsDropped(): void
    {
        $allowlist = [ROLE_VOLUNTEER, ROLE_SHIFT_LEADER];
        $this->assertSame([ROLE_VOLUNTEER], normalizeAllowedStrings([ROLE_VOLUNTEER, 'NOT_A_REAL_ROLE'], $allowlist));
    }

    public function testDuplicatesAreDeduped(): void
    {
        $allowlist = [ROLE_VOLUNTEER];
        $this->assertSame([ROLE_VOLUNTEER], normalizeAllowedStrings([ROLE_VOLUNTEER, ROLE_VOLUNTEER], $allowlist));
    }

    // -- buildRecipientQuery() hardening ----------------------------------

    public function testNestedArrayElementDoesNotCrashAndIsIgnored(): void
    {
        $volunteer = $this->makeUser(ROLE_VOLUNTEER);

        [$count, $users] = buildRecipientQuery([ROLE_VOLUNTEER, ['nested', 'array']], 0, false);

        $this->assertSame(1, $count);
        $this->assertSame([$volunteer], array_column($users, 'id'));
    }

    public function testAllNonStringRolesWithNoDeptFallsBackToManualOnly(): void
    {
        $this->makeUser(ROLE_VOLUNTEER);

        [$count, $users] = buildRecipientQuery([['nested'], ['also', 'nested']], 0, true);

        $this->assertSame(0, $count);
        $this->assertSame([], $users);
    }

    public function testValidRoleStillMatchesOnlyThatRole(): void
    {
        $volunteer = $this->makeUser(ROLE_VOLUNTEER);
        $this->makeUser(ROLE_SHIFT_LEADER);

        [$count, $users] = buildRecipientQuery([ROLE_VOLUNTEER], 0, false);

        $this->assertSame(1, $count);
        $this->assertSame([$volunteer], array_column($users, 'id'));
    }
}
