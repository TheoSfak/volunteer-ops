<?php

use PHPUnit\Framework\TestCase;

/** The search rings say where to look first. Work is given out as sectors, routes and posts, never from a ring. */
final class SearchRingsInfoOnlyTest extends TestCase
{
    private function source(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    }

    public function testTheRingActionsAreGone(): void
    {
        $page = $this->source('war-room.php');
        foreach (['openDispatchForRing', 'openRouteForRing', 'openInteriorSweepForRing', 'openDivideRingIntoSectors',
                  'openAutoAssignForRing', 'clearRingGenerated', 'ringPolygonPointCount', 'ringCoverageBadgeHtml'] as $name) {
            $this->assertDoesNotMatchRegularExpression('/(function\s+' . $name . '\b|var\s+' . $name . '\s*=)/', $page, $name);
        }
        foreach (['ring-team-select', 'ring-dispatch-btn', 'ring-route-btn', 'ring-interior-sweep-btn',
                  'ring-divide-sectors-btn', 'ring-auto-assign-btn', 'ringCoverageById'] as $needle) {
            $this->assertStringNotContainsString($needle, $page, $needle);
        }
    }

    public function testTheRingGeometryIsGone(): void
    {
        $utils = $this->source('assets/js/war-room-utils.js');
        foreach (['circleToPolygonPoints', 'sectorSearchLegPoints', 'sectorSearchLegCount', 'ringDiscPolygonPoints',
                  'weightedWedgePolygonPoints', 'annularWedgePolygonPoints'] as $name) {
            $this->assertStringNotContainsString('function ' . $name, $utils, $name);
        }
        $this->assertStringContainsString('function destinationPoint', $utils);
    }

    public function testTheRemovedStringsAndTheRadialRouteGuideAreGone(): void
    {
        $lang = $this->source('includes/lang/war-room.php');
        foreach (['missing_person.ring_dispatch_btn', 'missing_person.ring_route_btn', 'missing_person.ring_interior_sweep_btn',
                  'missing_person.ring_divide_sectors_btn', 'missing_person.ring_auto_assign_btn', 'guide.sector_search_'] as $key) {
            $this->assertStringNotContainsString("'" . $key, $lang, $key);
        }
        foreach (['missing_person.ring_tooltip', 'missing_person.ring_reset_confirm', 'guide.rings_explainer'] as $key) {
            $this->assertSame(2, substr_count($lang, "'" . $key . "'"), $key . ' in Greek and English');
        }
        $this->assertStringNotContainsString('sector_search', $this->source('missing-person-guide.php'));
    }

    public function testWhatCleansUpOldRingDataStays(): void
    {
        $page = $this->source('war-room.php');
        foreach (['ringResetBtn', 'function ringRoutesTiedTo', 'function offerCancelRingRoutes'] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
        foreach (['mission-sector.php', 'mission-dispatch.php', 'mission-route.php'] as $endpoint) {
            $this->assertStringContainsString('clear_ring_generated', $this->source($endpoint), $endpoint);
        }
    }

    public function testRingsAreDrawnDashedAndThePageAsksForNoRingPercentages(): void
    {
        $this->assertStringContainsString("dashArray: '6 6'", $this->source('war-room.php'));
        $this->assertStringNotContainsString('computeMissionRingCoverage', $this->source('mission-sector-coverage.php'));
    }
}
