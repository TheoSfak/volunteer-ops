<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/festive.php';

/**
 * The holiday decorations: when they show, where they never do, and that the
 * files they point at exist and cannot take a tap.
 */
final class FestiveTest extends TestCase
{
    private function at(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date . ' 12:00:00');
    }

    public function testTheSeasonRunsFromDecemberFirstToJanuarySeventh(): void
    {
        foreach (['2026-12-01', '2026-12-23', '2026-12-31', '2027-01-01', '2027-01-07'] as $in) {
            $this->assertTrue(festiveInSeason($this->at($in)), $in);
        }
        foreach (['2026-11-30', '2027-01-08', '2027-07-15'] as $out) {
            $this->assertFalse(festiveInSeason($this->at($out)), $out);
        }
    }

    public function testTheYearBeingWelcomedTurnsOverEveryDecember(): void
    {
        foreach (['2026-12-01' => 2027, '2026-12-31' => 2027, '2027-01-01' => 2027, '2027-01-07' => 2027,
                  '2027-03-10' => 2027, '2027-12-01' => 2028, '2029-01-03' => 2029] as $day => $year) {
            $this->assertSame($year, festiveNewYear($this->at($day)), $day);
        }
    }

    public function testTheShownDatesAreThisSeasonOrTheNextOne(): void
    {
        foreach (['2026-12-23', '2027-01-07'] as $day) {
            $this->assertSame(['1/12/2026', '7/1/2027'], festiveSeasonDates($this->at($day)), $day);
        }
        foreach (['2027-01-08', '2027-11-30', '2027-12-05'] as $day) {
            $this->assertSame(['1/12/2027', '7/1/2028'], festiveSeasonDates($this->at($day)), $day);
        }
    }

    public function testTheDashboardWishFollowsTheDecorationsAndLeavesAfterJanuarySeventh(): void
    {
        $this->assertSame(2027, festiveWishYear('santa', 'dashboard', $this->at('2026-12-23')));
        $this->assertSame(2027, festiveWishYear('lights', 'dashboard', $this->at('2027-01-07')));
        $this->assertSame(2028, festiveWishYear('snowy', 'dashboard', $this->at('2027-12-01')));
        $this->assertNull(festiveWishYear('santa', 'dashboard', $this->at('2027-01-08')));
        $this->assertNull(festiveWishYear('santa', 'dashboard', $this->at('2027-07-15')), 'decorations forced on in summer');
        $this->assertNull(festiveWishYear(null, 'dashboard', $this->at('2026-12-23')), 'decorations off');
        $this->assertNull(festiveWishYear('santa', 'missions', $this->at('2026-12-23')));
    }

    public function testTheAdminsModeDecidesWhetherTheSeasonMatters(): void
    {
        $summer = $this->at('2027-07-15');
        $xmas = $this->at('2026-12-23');

        $this->assertSame('santa', festiveThemeFor('dashboard', 'auto', 'santa', $xmas));
        $this->assertNull(festiveThemeFor('dashboard', 'auto', 'santa', $summer));
        $this->assertSame('snowy', festiveThemeFor('dashboard', 'on', 'snowy', $summer));
        $this->assertNull(festiveThemeFor('dashboard', 'off', 'lights', $xmas));
        $this->assertNull(festiveThemeFor('dashboard', 'on', 'no-such-theme', $xmas));
    }

    public function testMapsAndExamsStayPlain(): void
    {
        foreach (['war-room', 'ops-dashboard', 'mission-archive', 'exam-take', 'quiz-take'] as $page) {
            $this->assertNull(festiveThemeFor($page, 'on', 'santa', $this->at('2026-12-23')), $page);
            $this->assertFileExists(__DIR__ . "/../$page.php", 'an excluded page was renamed');
        }
    }

    public function testSantaVisitsTheDashboardOncePerSession(): void
    {
        $session = [];
        $this->assertFalse(festiveClaimSanta('santa', 'missions', $session));
        $this->assertFalse(festiveClaimSanta('lights', 'dashboard', $session));
        $this->assertFalse(festiveClaimSanta(null, 'dashboard', $session));
        $this->assertSame([], $session);

        $this->assertTrue(festiveClaimSanta('santa', 'dashboard', $session));
        $this->assertFalse(festiveClaimSanta('santa', 'dashboard', $session));
    }

    public function testTheThemeClassOnThePageIsNotAlsoADecorationClass(): void
    {
        // <html> carries fx-theme-<name>. When it carried fx-<name>, the rules
        // for the Santa element applied to the whole page and pushed it off screen.
        $header = file_get_contents(__DIR__ . '/../includes/header.php');
        $this->assertStringContainsString('class="fx fx-theme-', $header);
        $css = file_get_contents(__DIR__ . '/../assets/css/festive.css');
        foreach (array_keys(festiveThemes()) as $theme) {
            $this->assertStringNotContainsString(".fx-theme-$theme", festiveMarkup($theme, true, ''));
            $this->assertDoesNotMatchRegularExpression("/html\\.fx-$theme\\b/", $css);
        }
    }

    public function testThePictureBehindTheLogoFollowsTheDecorations(): void
    {
        $this->assertSame(' fx-banner fx-banner-forest', festiveBannerClass('santa', 'forest'));
        $this->assertSame('', festiveBannerClass(null, 'forest'), 'no theme, no picture');
        $this->assertSame('', festiveBannerClass('santa', 'none'));
        $this->assertSame('', festiveBannerClass('santa', 'no-such-picture'));
    }

    public function testEveryPictureOnOfferHasItsFileAndItsStyle(): void
    {
        $css = file_get_contents(__DIR__ . '/../assets/css/festive.css');
        foreach (array_keys(festiveBanners()) as $banner) {
            if ($banner === 'none') {
                continue;
            }
            $this->assertFileExists(__DIR__ . "/../assets/images/festive/bg-$banner.jpg");
            $this->assertStringContainsString(".fx-banner-$banner::before", $css);
            $this->assertStringContainsString("images/festive/bg-$banner.jpg", $css);
        }
    }

    public function testEveryDecorationIsHiddenFromScreenReaders(): void
    {
        foreach (array_keys(festiveThemes()) as $theme) {
            $html = festiveMarkup($theme, $theme === 'santa', '');
            preg_match_all('/<div[^>]*>/', $html, $divs);
            foreach ($divs[0] as $div) {
                $this->assertStringContainsString('aria-hidden="true"', $div);
            }
        }
    }

    public function testNothingDecorativeTakesATapAndEveryImageExists(): void
    {
        $css = file_get_contents(__DIR__ . '/../assets/css/festive.css');
        $this->assertStringContainsString('.fx-layer, .fx-garland, .fx-lights, .fx-santa { pointer-events: none; }', $css);
        $this->assertStringContainsString('prefers-reduced-motion', $css);

        preg_match_all('#images/festive/([\w-]+\.svg)#', $css, $m);
        $names = array_merge($m[1], ['santa-head.svg', 'santa-hand.svg']);
        foreach (array_unique($names) as $name) {
            $this->assertFileExists(__DIR__ . '/../assets/images/festive/' . $name);
        }
    }
}
