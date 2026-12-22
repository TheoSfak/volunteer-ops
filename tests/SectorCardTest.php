<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/war-room-layout.php';

use PHPUnit\Framework\TestCase;

/** The coordinator's sector card: draw, give to a team, see what was searched; the rest under «Περισσότερα». */
final class SectorCardTest extends TestCase
{
    private function card(): string
    {
        $page = \WarRoomSource::full();
        $from = strpos($page, 'data-card-id="sectorsCard"');
        $this->assertNotFalse($from);

        return substr($page, $from, strpos($page, 'data-card-id="restrictedAreasCard"') - $from);
    }

    public function testDrawAndTheListComeFirstAndTheRestIsFolded(): void
    {
        $card = $this->card();
        $more = strpos($card, 'id="sectorsMore"');
        $this->assertNotFalse($more);
        foreach (['id="ringAreaReports"', 'id="sectorDrawAreaBtn"', 'id="sectorsList"'] as $front) {
            $at = strpos($card, $front);
            $this->assertNotFalse($at, $front);
            $this->assertLessThan($more, $at, $front);
        }
        foreach (['id="sectorDrawLineBtn"', 'data-bs-target="#searchAreaMapModal"', 'id="sectorsCardDivideBtn"', 'id="ringAreaDrawBtn"',
                  'id="ringAreaSearchedBtn"', 'id="ringAreaTable"', 'id="searchDayBox"', 'id="searchSummaryLink"', 'id="sectorsCardClearAllBtn"'] as $folded) {
            $at = strpos($card, $folded);
            $this->assertNotFalse($at, $folded);
            $this->assertGreaterThan($more, $at, $folded);
        }
    }

    public function testCommandHasOneSectorCard(): void
    {
        $this->assertNotContains('sectorsListCard', warRoomAllCardIds());
        // The team member still reads every sector in a list of its own.
        $this->assertMatchesRegularExpression('/if \(!\$canManageWarRoom\): \?>\s*<div class="row g-4 mb-4 wr-legacy-row">/', \WarRoomSource::full());
    }
}
