<?php
/**
 * VolunteerOps - Holiday decorations
 *
 * Purely decorative: an admin picks one of three looks in Settings, each person
 * can switch it off on their own device, and nothing here may ever get in the
 * way of reading or tapping. The Android apps load the live site, so they get
 * the decorations from here too, with no new APK.
 */

if (!defined('VOLUNTEEROPS')) {
    die('Direct access not permitted');
}

/** Theme key => the name the admin sees in Settings. */
function festiveThemes(): array
{
    return [
        'santa'  => 'Γιρλάντες & Άγιος Βασίλης',
        'lights' => 'Φωτάκια',
        'snowy'  => 'Χιονισμένα Χριστούγεννα',
    ];
}

/** off = never, auto = only during the holidays, on = until switched off. */
function festiveModes(): array
{
    return ['off', 'auto', 'on'];
}

function festiveModeSetting(): string
{
    $mode = (string) getSetting('festive_mode', 'auto');
    return in_array($mode, festiveModes(), true) ? $mode : 'auto';
}

function festiveThemeSetting(): string
{
    $theme = (string) getSetting('festive_theme', 'santa');
    return array_key_exists($theme, festiveThemes()) ? $theme : 'santa';
}

/** The picture behind the large logo: key => the name the admin sees. */
function festiveBanners(): array
{
    return [
        'none'    => 'Καμία εικόνα',
        'lights'  => 'Ζεστά φωτάκια',
        'forest'  => 'Χιονισμένο δάσος',
        'village' => 'Χωριό τα Χριστούγεννα',
    ];
}

function festiveBannerSetting(): string
{
    $banner = (string) getSetting('festive_banner', 'none');
    return array_key_exists($banner, festiveBanners()) ? $banner : 'none';
}

/**
 * Extra classes for the logo block. The picture is part of the decorations, so
 * it shows only while a theme does: same season, same excluded screens.
 */
function festiveBannerClass(?string $theme, string $banner): string
{
    if ($theme === null || $banner === 'none' || !array_key_exists($banner, festiveBanners())) {
        return '';
    }
    return ' fx-banner fx-banner-' . $banner;
}

/** 1 December to 7 January, both included. */
function festiveInSeason(DateTimeInterface $now): bool
{
    $monthDay = $now->format('md');
    return $monthDay >= '1201' || $monthDay <= '0107';
}

/**
 * The year these holidays welcome: next year all December, this year from
 * January on. Between the seasons it answers for the holidays just gone.
 */
function festiveNewYear(DateTimeInterface $now): int
{
    return (int) $now->format('Y') + ($now->format('n') === '12' ? 1 : 0);
}

/** First and last day of the season we are in, or else of the next one. */
function festiveSeasonDates(DateTimeInterface $now): array
{
    $first = (int) $now->format('Y') - ($now->format('md') <= '0107' ? 1 : 0);
    return ['1/12/' . $first, '7/1/' . ($first + 1)];
}

/**
 * The year the dashboard wishes people under the logo, or null for no wish.
 * It goes with the decorations, but never outside the season, even when they
 * are left on all year.
 */
function festiveWishYear(?string $theme, string $page, DateTimeInterface $now): ?int
{
    return $theme !== null && $page === 'dashboard' && festiveInSeason($now) ? festiveNewYear($now) : null;
}

/**
 * Screens that stay plain whatever the setting says: the operational maps,
 * where a decoration could be mistaken for, or hide, something that matters,
 * and the pages where somebody is being examined.
 */
function festiveExcludedPages(): array
{
    return ['war-room', 'ops-dashboard', 'mission-archive', 'exam-take', 'quiz-take'];
}

/** The theme to draw on this page right now, or null for none. */
function festiveThemeFor(string $page, string $mode, string $theme, DateTimeInterface $now): ?string
{
    if ($mode === 'off' || ($mode !== 'on' && !festiveInSeason($now))) {
        return null;
    }
    if (in_array($page, festiveExcludedPages(), true) || !array_key_exists($theme, festiveThemes())) {
        return null;
    }
    return $theme;
}

/**
 * Santa looks out once per login, on the dashboard only. Says yes at most once
 * for a session and remembers that it did.
 */
function festiveClaimSanta(?string $theme, string $page, array &$session): bool
{
    if ($theme !== 'santa' || $page !== 'dashboard' || !empty($session['festive_santa_seen'])) {
        return false;
    }
    $session['festive_santa_seen'] = true;
    return true;
}

/** The decoration layers, written right after the clock strip. */
function festiveMarkup(string $theme, bool $santa, string $base): string
{
    $html = '<div class="fx-layer fx-snow" aria-hidden="true"><i></i><i></i></div>';
    if ($theme === 'santa') {
        $html .= '<div class="fx-garland fx-garland-l" aria-hidden="true"></div>'
               . '<div class="fx-garland fx-garland-r" aria-hidden="true"></div>';
    }
    if ($theme === 'snowy') {
        $html .= '<div class="fx-layer fx-drift" aria-hidden="true"></div>';
    }
    if ($santa) {
        $img = h($base) . '/assets/images/festive/';
        $html .= '<div class="fx-santa" id="fxSanta" aria-hidden="true" hidden>'
               . '<img class="fx-santa-hand" src="' . $img . 'santa-hand.svg" alt="">'
               . '<img class="fx-santa-head" src="' . $img . 'santa-head.svg" alt="">'
               . '</div>';
    }
    return $html;
}
