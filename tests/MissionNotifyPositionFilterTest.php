<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * getMissionNotifyRecipients()'s "Ανά Θέση" (by position) branch, checked
 * against a real schema: a position filter that silently matched everyone
 * (or missed the base is_active/deleted/is_external gate) would blast a
 * mission-opened email to the wrong audience with no visible symptom short
 * of a user complaint, so this is worth pinning down directly rather than
 * trusting the static read of includes/email.php.
 */
final class MissionNotifyPositionFilterTest extends TestCase
{
    private int $posA;
    private int $posB;

    protected function setUp(): void
    {
        db()->beginTransaction();

        $this->posA = (int) dbInsert(
            "INSERT INTO volunteer_positions (name, is_active) VALUES (?, 1)",
            ['Test Θέση Α']
        );
        $this->posB = (int) dbInsert(
            "INSERT INTO volunteer_positions (name, is_active) VALUES (?, 1)",
            ['Test Θέση Β']
        );
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private function makeUser(string $name, array $overrides = []): int
    {
        $row = array_merge([
            'position_id'    => null,
            'role'           => ROLE_VOLUNTEER,
            'volunteer_type' => VTYPE_RESCUER,
            'is_active'      => 1,
            'is_external'    => 0,
            'deleted_at'     => null,
        ], $overrides);

        return (int) dbInsert(
            "INSERT INTO users (name, email, password, position_id, role, volunteer_type, is_active, is_external, deleted_at)
             VALUES (?, ?, 'x', ?, ?, ?, ?, ?, ?)",
            [
                $name,
                'mnpf-' . uniqid('', true) . '@example.invalid',
                $row['position_id'],
                $row['role'],
                $row['volunteer_type'],
                $row['is_active'],
                $row['is_external'],
                $row['deleted_at'],
            ]
        );
    }

    public function testOnlyMatchingActiveInternalUsersAreReturned(): void
    {
        $matching     = $this->makeUser('Matches A', ['position_id' => $this->posA]);
        $inactive     = $this->makeUser('Inactive A', ['position_id' => $this->posA, 'is_active' => 0]);
        $deleted      = $this->makeUser('Deleted A', ['position_id' => $this->posA, 'deleted_at' => date('Y-m-d H:i:s')]);
        $external     = $this->makeUser('External A', ['position_id' => $this->posA, 'is_external' => 1]);
        $otherPos     = $this->makeUser('Matches B', ['position_id' => $this->posB]);
        $noPosition   = $this->makeUser('No Position');

        $audience = getMissionNotifyRecipients([
            'notify_target'    => 'positions',
            'notify_positions' => [(string) $this->posA],
        ]);

        $ids = array_column($audience['volunteers'], 'id');

        $this->assertContains($matching, $ids, 'active internal user in the picked position must be included');
        $this->assertNotContains($inactive, $ids, 'inactive user must be excluded even if the position matches');
        $this->assertNotContains($deleted, $ids, 'soft-deleted user must be excluded even if the position matches');
        $this->assertNotContains($external, $ids, 'external/guest user must be excluded even if the position matches');
        $this->assertNotContains($otherPos, $ids, 'user in a different position must be excluded');
        $this->assertNotContains($noPosition, $ids, 'user with no position must be excluded');
        $this->assertSame('Test Θέση Α', $audience['label']);
    }

    public function testMultiplePositionsAreOredTogether(): void
    {
        $inA = $this->makeUser('In A', ['position_id' => $this->posA]);
        $inB = $this->makeUser('In B', ['position_id' => $this->posB]);

        $audience = getMissionNotifyRecipients([
            'notify_target'    => 'positions',
            'notify_positions' => [(string) $this->posA, (string) $this->posB],
        ]);

        $ids = array_column($audience['volunteers'], 'id');

        $this->assertContains($inA, $ids);
        $this->assertContains($inB, $ids);
        $this->assertStringContainsString('Test Θέση Α', $audience['label']);
        $this->assertStringContainsString('Test Θέση Β', $audience['label']);
    }

    public function testNonNumericAndZeroPositionIdsAreIgnored(): void
    {
        $inA = $this->makeUser('In A', ['position_id' => $this->posA]);

        // Mirrors what a tampered/odd POST could contain: intval() turns a
        // non-numeric string into 0, which the > 0 filter must then drop,
        // or the WHERE clause would end up with position_id IN (0, <A>)
        // instead of failing closed.
        $audience = getMissionNotifyRecipients([
            'notify_target'    => 'positions',
            'notify_positions' => ['not-a-number', (string) $this->posA, '0', '-5'],
        ]);

        $ids = array_column($audience['volunteers'], 'id');
        $this->assertContains($inA, $ids);

        // No user has position_id = NULL mistaken for 0, so this is really
        // asserting the query didn't degrade to "all users".
        $unrelated = $this->makeUser('No Position At All');
        $this->assertNotContains($unrelated, $ids);
    }

    public function testEmptyPositionsSelectionFailsClosed(): void
    {
        $this->makeUser('Someone', ['position_id' => $this->posA]);

        $audience = getMissionNotifyRecipients([
            'notify_target'    => 'positions',
            'notify_positions' => [],
        ]);

        $this->assertSame([], $audience['volunteers']);
        $this->assertTrue($audience['notify_blocked']);
        $this->assertSame('δεν επιλέχθηκε καμία έγκυρη θέση', $audience['label']);
    }

    public function testMissingAndAllInvalidPositionsSelectionFailClosed(): void
    {
        $this->makeUser('Someone', ['position_id' => $this->posA]);

        foreach ([
            ['notify_target' => 'positions'],
            ['notify_target' => 'positions', 'notify_positions' => ['0', '-5', 'abc']],
            ['notify_target' => 'positions', 'notify_positions' => 'not-a-number'],
            ['notify_target' => 'positions', 'notify_positions' => [['nested']]],
        ] as $post) {
            $audience = getMissionNotifyRecipients($post);
            $this->assertSame([], $audience['volunteers']);
            $this->assertTrue($audience['notify_blocked']);
            $this->assertSame('δεν επιλέχθηκε καμία έγκυρη θέση', $audience['label']);
        }
    }

    public function testRolesTargetingAndFailClosed(): void
    {
        $volunteer = $this->makeUser('Vol', ['role' => ROLE_VOLUNTEER]);
        $leader    = $this->makeUser('Lead', ['role' => ROLE_SHIFT_LEADER]);

        $audience = getMissionNotifyRecipients([
            'notify_target' => 'roles',
            'notify_roles'  => [ROLE_SHIFT_LEADER],
        ]);
        $ids = array_column($audience['volunteers'], 'id');
        $this->assertContains($leader, $ids);
        $this->assertNotContains($volunteer, $ids);
        $this->assertFalse($audience['notify_blocked']);

        foreach ([
            ['notify_target' => 'roles'],
            ['notify_target' => 'roles', 'notify_roles' => []],
            ['notify_target' => 'roles', 'notify_roles' => ['FAKE_ROLE']],
            ['notify_target' => 'roles', 'notify_roles' => 'FAKE_ROLE'],
        ] as $post) {
            $blocked = getMissionNotifyRecipients($post);
            $this->assertSame([], $blocked['volunteers']);
            $this->assertTrue($blocked['notify_blocked']);
            $this->assertSame('δεν επιλέχθηκε κανένας έγκυρος ρόλος', $blocked['label']);
        }
    }

    public function testVtypesTargetingAndFailClosed(): void
    {
        $rescuer = $this->makeUser('Rescuer', ['volunteer_type' => VTYPE_RESCUER]);
        $trainee = $this->makeUser('Trainee', ['volunteer_type' => VTYPE_TRAINEE]);

        $audience = getMissionNotifyRecipients([
            'notify_target' => 'vtypes',
            'notify_vtypes' => [VTYPE_TRAINEE],
        ]);
        $ids = array_column($audience['volunteers'], 'id');
        $this->assertContains($trainee, $ids);
        $this->assertNotContains($rescuer, $ids);
        $this->assertFalse($audience['notify_blocked']);

        foreach ([
            ['notify_target' => 'vtypes'],
            ['notify_target' => 'vtypes', 'notify_vtypes' => []],
            ['notify_target' => 'vtypes', 'notify_vtypes' => ['INVALID_VTYPE']],
            ['notify_target' => 'vtypes', 'notify_vtypes' => 'INVALID_VTYPE'],
        ] as $post) {
            $blocked = getMissionNotifyRecipients($post);
            $this->assertSame([], $blocked['volunteers']);
            $this->assertTrue($blocked['notify_blocked']);
            $this->assertSame('δεν επιλέχθηκε κανένας έγκυρος τύπος εθελοντή', $blocked['label']);
        }
    }

    public function testExplicitAllAndUnknownNotifyTarget(): void
    {
        $anyUser = $this->makeUser('Someone', ['position_id' => $this->posA]);

        $all = getMissionNotifyRecipients(['notify_target' => 'all']);
        $this->assertContains($anyUser, array_column($all['volunteers'], 'id'));
        $this->assertSame('όλους τους χρήστες', $all['label']);
        $this->assertFalse($all['notify_blocked']);

        foreach ([
            ['notify_target' => 'department'],
            ['notify_target' => ''],
            ['notify_target' => ['all']],
        ] as $post) {
            $blocked = getMissionNotifyRecipients($post);
            $this->assertSame([], $blocked['volunteers']);
            $this->assertTrue($blocked['notify_blocked']);
            $this->assertSame('μη έγκυρη επιλογή παραληπτών', $blocked['label']);
        }
    }

    public function testMissionNotifySummaryReportsBlockedTarget(): void
    {
        $summary = missionNotifySummary([
            'sent'           => 0,
            'failed'         => 0,
            'label'          => 'δεν επιλέχθηκε καμία έγκυρη θέση',
            'notify_blocked' => true,
        ]);

        $this->assertSame(' Δεν στάλθηκε email: δεν επιλέχθηκε καμία έγκυρη θέση.', $summary);
    }
}
