<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Covers isValidCsrfToken(), extracted from verifyCsrf() in
 * includes/functions-core.php. The old check was a bare
 * hash_equals($_SESSION['csrf_token'] ?? '', (string) $_POST['csrf_token']):
 * hash_equals('', '') === true, so a session that never got a token (a
 * state-changing request landing before any page called csrfToken()) would
 * accept an attacker-submitted empty csrf_token. training-case.php and
 * api-push-subscribe.php had already found and fixed this locally; this
 * helper closes the same gap in verifyCsrf() itself, used by ~100 other
 * endpoints.
 */
final class IsValidCsrfTokenTest extends TestCase
{
    public function testBothEmptyIsRejected(): void
    {
        $this->assertFalse(isValidCsrfToken('', ''));
    }

    public function testMissingSessionTokenIsRejected(): void
    {
        $this->assertFalse(isValidCsrfToken(null, 'whatever-the-attacker-sends'));
    }

    public function testMissingPostTokenIsRejected(): void
    {
        $this->assertFalse(isValidCsrfToken('a-real-session-token', null));
    }

    public function testNonStringPostTokenIsRejected(): void
    {
        // e.g. a tampered csrf_token[]=x — must not reach hash_equals() or a (string) cast.
        $this->assertFalse(isValidCsrfToken('a-real-session-token', ['nested']));
    }

    public function testNonStringSessionTokenIsRejected(): void
    {
        $this->assertFalse(isValidCsrfToken(['nested'], 'a-real-session-token'));
    }

    public function testMismatchedTokensAreRejected(): void
    {
        $this->assertFalse(isValidCsrfToken('token-a', 'token-b'));
    }

    public function testMatchingNonEmptyTokensAreAccepted(): void
    {
        $this->assertTrue(isValidCsrfToken('same-token', 'same-token'));
    }

    #[DataProvider('rejectedPairsProvider')]
    public function testRejectedPairs($session, $post): void
    {
        $this->assertFalse(isValidCsrfToken($session, $post));
    }

    public static function rejectedPairsProvider(): array
    {
        return [
            'both null'             => [null, null],
            'session empty, post set' => ['', 'anything'],
            'session set, post empty' => ['anything', ''],
            'both arrays'           => [['x'], ['x']],
        ];
    }
}
