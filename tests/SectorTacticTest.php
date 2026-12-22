<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** How a sector is to be searched: validation, what coverage measures it as, what the team is told. */
final class SectorTacticTest extends TestCase
{
    public function testInput(): void
    {
        $this->assertSame(['ok' => true, 'tactic' => null, 'spacing_m' => null], sectorTacticInput(null, null));
        $this->assertSame(['ok' => true, 'tactic' => null, 'spacing_m' => null], sectorTacticInput('', '10'));
        $this->assertSame(['ok' => true, 'tactic' => 'village', 'spacing_m' => null], sectorTacticInput('village', '10'));
        $this->assertSame(['ok' => true, 'tactic' => 'sweep', 'spacing_m' => 10], sectorTacticInput('sweep', '10'));
        foreach ([['sweep', ''], ['sweep', '0'], ['sweep', '51'], ['sweep', 'x'], ['hasty', '10'], ['nonsense', null]] as [$t, $s]) {
            $this->assertFalse(sectorTacticInput($t, $s)['ok'], "$t/$s");
        }
    }

    public function testCoverageTerrain(): void
    {
        $this->assertSame('urban', sectorCoverageTerrain('village', 'mountain'));
        $this->assertSame('urban', sectorCoverageTerrain('village', null));
        $this->assertSame('rural', sectorCoverageTerrain('sweep', 'urban'));
        $this->assertSame('rural', sectorCoverageTerrain('sweep', null));
        $this->assertSame('mountain', sectorCoverageTerrain('sweep', 'mountain'));
        $this->assertSame('urban', sectorCoverageTerrain(null, 'urban'));
        $this->assertNull(sectorCoverageTerrain(null, null));
    }

    public function testInstruction(): void
    {
        $this->assertNull(sectorTacticInstruction(null, null));
        $this->assertStringContainsString('10', (string) sectorTacticInstruction('sweep', 10, 'el'));
        $this->assertSame(t('sector.tactic.village_instruction', [], 'en'), sectorTacticInstruction('village', null, 'en'));
    }

    public function testDefaultConfig(): void
    {
        $c = sectorSearchConfig();
        $this->assertSame(['clear', 'medium', 'dense'], array_keys($c['spacing']));
        $this->assertGreaterThan(0, $c['sweepSpeedKmh']);
        $this->assertGreaterThan(0, $c['warnM2']);
    }
}
