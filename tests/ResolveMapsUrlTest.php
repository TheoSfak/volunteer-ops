<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * URL allowlist and redirect-target resolution tests for api-resolve-maps.php.
 * Guards against SSRF bypasses like prefix-matched hosts, userinfo smuggling,
 * non-http(s) schemes, backslash parser differentials, and off-allowlist hops.
 */
final class ResolveMapsUrlTest extends TestCase
{
    #[DataProvider('validUrlsProvider')]
    public function testAllowsValidGoogleMapsUrls(string $url): void
    {
        $this->assertTrue(isAllowedMapsUrl($url), "Expected URL to be allowed: {$url}");
    }

    public static function validUrlsProvider(): array
    {
        return [
            'maps.app.goo.gl short link'     => ['https://maps.app.goo.gl/abc123XYZ'],
            'goo.gl short link'              => ['https://goo.gl/maps/abc123'],
            'http goo.gl short link'         => ['http://goo.gl/maps/abc123'],
            'maps.google.com place'          => ['https://maps.google.com/?q=35.3387,25.1442'],
            'maps.google.com uppercase host' => ['HTTPS://MAPS.GOOGLE.COM/maps/place/Heraklion'],
            'www.google.com/maps exact'      => ['https://www.google.com/maps'],
            'www.google.com/maps query'      => ['https://www.google.com/maps?q=35.3387,25.1442'],
            'www.google.com/maps/place'      => ['https://www.google.com/maps/place/Heraklion/@35.3387,25.1442,15z'],
            'consent.google.com GDPR hop'    => ['https://consent.google.com/ml?continue=https://maps.google.com/maps?q=35.3387,25.1442&gl=GR'],
            'explicit port 443'              => ['https://maps.google.com:443/?q=35.3,25.1'],
            'explicit port 80'               => ['http://goo.gl:80/maps/abc123'],
        ];
    }

    #[DataProvider('rejectedUrlsProvider')]
    public function testRejectsBypassAndDisallowedUrls(string $url): void
    {
        $this->assertFalse(isAllowedMapsUrl($url), "Expected URL to be rejected: {$url}");
    }

    public static function rejectedUrlsProvider(): array
    {
        return [
            'empty string'                    => [''],
            'prefix host bypass evil suffix'  => ['https://maps.google.com.evil.com/maps'],
            'prefix host bypass goo.gl'       => ['https://goo.gl.attacker.example/maps'],
            'prefix host bypass maps.app'     => ['https://maps.app.goo.gl.evil.com/x'],
            'prefix host bypass consent'      => ['https://consent.google.com.evil.com/ml'],
            'userinfo host smuggling'         => ['https://goo.gl@127.0.0.1:8080/secret'],
            'userinfo with password'          => ['https://user:pass@maps.google.com/'],
            'www.google.com non-maps path'    => ['https://www.google.com/notmaps'],
            'www.google.com root path'        => ['https://www.google.com/'],
            'www.google.com mapsfoo prefix'   => ['https://www.google.com/mapsfoo'],
            'www.google.com trailing dot'     => ['https://www.google.com./maps/place/x'],
            'non-standard port'               => ['https://maps.google.com:8080/'],
            'javascript scheme'               => ['javascript://maps.google.com/%0aalert(1)'],
            'file scheme'                     => ['file:///etc/passwd'],
            'ftp scheme'                      => ['ftp://maps.google.com/'],
            'gopher scheme'                   => ['gopher://127.0.0.1:6379/_INFO'],
            'backslash parser differential'   => ['https://evil.com\\@maps.google.com/'],
            'localhost'                       => ['http://127.0.0.1/admin'],
            'cloud metadata ip'               => ['http://169.254.169.254/latest/meta-data/'],
            'subdomain of google'             => ['https://evil.maps.google.com/'],
        ];
    }

    public function testResolveMapsRedirectUrlHandlesAbsoluteAndRelativeTargets(): void
    {
        $this->assertSame(
            'https://www.google.com/maps/place/Test',
            resolveMapsRedirectUrl('https://maps.app.goo.gl/abc', 'https://www.google.com/maps/place/Test')
        );
        $this->assertSame(
            'https://www.google.com/maps/dir/a/b',
            resolveMapsRedirectUrl('https://www.google.com/maps/place/Test', '/maps/dir/a/b')
        );
        $this->assertSame(
            'https://www.google.com/maps/place/Next',
            resolveMapsRedirectUrl('https://www.google.com/maps/place/Test', 'Next')
        );
        $this->assertSame(
            'https://maps.google.com/maps?q=1,2',
            resolveMapsRedirectUrl('https://goo.gl/maps/abc', '//maps.google.com/maps?q=1,2')
        );
        $this->assertSame(
            'javascript:alert(1)',
            resolveMapsRedirectUrl('https://goo.gl/maps/abc', 'javascript:alert(1)')
        );
        $this->assertNull(resolveMapsRedirectUrl('https://goo.gl/maps/abc', '   '));
    }

    public function testResolvedOffAllowlistRedirectIsRejected(): void
    {
        $targets = [
            resolveMapsRedirectUrl('https://maps.app.goo.gl/abc', 'https://evil.example.com/steal'),
            resolveMapsRedirectUrl('https://maps.app.goo.gl/abc', 'https://maps.google.com.evil.com/'),
            resolveMapsRedirectUrl('https://consent.google.com/ml?continue=x', 'https://evil.example.com/'),
            resolveMapsRedirectUrl('https://consent.google.com/ml?continue=x', 'https://consent.google.com.evil.com/'),
            resolveMapsRedirectUrl('https://maps.app.goo.gl/abc', 'http://127.0.0.1:80/'),
            resolveMapsRedirectUrl('https://www.google.com/maps/place/X', '/search?q=secret'),
            resolveMapsRedirectUrl('https://maps.app.goo.gl/abc', 'file:///etc/passwd'),
        ];

        foreach ($targets as $target) {
            $this->assertNotNull($target);
            $this->assertFalse(isAllowedMapsUrl($target), "Expected redirect target to be rejected: {$target}");
        }

        // Legitimate consent interstitial bounce back to Google Maps remains allowed.
        $returnToMaps = resolveMapsRedirectUrl(
            'https://consent.google.com/ml?continue=https://maps.google.com/maps?q=35.3387,25.1442&gl=GR',
            'https://www.google.com/maps?q=35.3387,25.1442&ucbcb=1'
        );
        $this->assertNotNull($returnToMaps);
        $this->assertTrue(isAllowedMapsUrl($returnToMaps));
    }
}
