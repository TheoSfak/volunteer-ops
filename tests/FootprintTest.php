<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Αποτύπωμα 2026 (migration 240, v3.560.0): whose video it is, where its numbers
 * come from, how often the popup insists, and what a shared link gives away.
 *
 * The seeded rows are dated 2001, a year no other test writes into.
 */
final class FootprintTest extends TestCase
{
    private const YEAR = 2001;

    private static function at(string $moment): DateTimeImmutable
    {
        return new DateTimeImmutable($moment);
    }

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/bootstrap.php';
        require_once __DIR__ . '/../includes/footprint.php';
    }

    protected function setUp(): void
    {
        db()->beginTransaction();
    }

    protected function tearDown(): void
    {
        db()->rollBack();
    }

    private static function row(array $over = []): array
    {
        return $over + [
            'volunteer_id' => 1, 'mission_id' => 1, 'title' => 'Αποστολή', 'latitude' => null, 'longitude' => null,
            'start_time' => '2001-03-07 10:00:00', 'hours' => 4, 'is_training' => 0, 'type_name' => 'Υγειονομική',
        ];
    }

    private function user(string $name = 'Μαρία Τεστ', array $columns = []): int
    {
        $columns += ['name' => $name, 'email' => 'fp-' . uniqid('', true) . '@example.invalid', 'password' => 'x'];
        return (int) dbInsert(
            'INSERT INTO users (' . implode(',', array_keys($columns)) . ') VALUES (' . rtrim(str_repeat('?,', count($columns)), ',') . ')',
            array_values($columns)
        );
    }

    private function missionType(): int
    {
        $name = 'FP κάλυψη';
        $id = (int) dbFetchValue('SELECT id FROM mission_types WHERE name = ?', [$name]);
        return $id ?: (int) dbInsert('INSERT INTO mission_types (name) VALUES (?)', [$name]);
    }

    private function attend(int $userId, string $start, float $hours, bool $training = false, ?array $at = null): int
    {
        $missionId = (int) dbInsert(
            "INSERT INTO missions (title, location, latitude, longitude, start_datetime, end_datetime, mission_type_id, status, is_training)
             VALUES (?, 'Ηράκλειο', ?, ?, ?, ?, ?, ?, ?)",
            [($training ? 'Άσκηση ' : 'Κάλυψη ') . $start, $at[0] ?? null, $at[1] ?? null, $start, $start, $this->missionType(), STATUS_OPEN, $training ? 1 : 0]
        );
        $shiftId = (int) dbInsert(
            'INSERT INTO shifts (mission_id, start_time, end_time) VALUES (?, ?, DATE_ADD(?, INTERVAL 1 HOUR))',
            [$missionId, $start, $start]
        );
        dbInsert(
            'INSERT INTO participation_requests (shift_id, volunteer_id, status, attended, actual_hours) VALUES (?, ?, ?, 1, ?)',
            [$shiftId, $userId, PARTICIPATION_APPROVED, $hours]
        );
        return $shiftId;
    }

    public function testHoursAndMissionsLeaveTrainingOut(): void
    {
        $s = footprintSummarise([
            self::row(),
            self::row(['mission_id' => 2, 'start_time' => '2001-08-01 09:00:00', 'hours' => 6.5]),
            self::row(['mission_id' => 3, 'title' => 'BLS', 'hours' => 8, 'is_training' => 1]),
        ]);

        $this->assertSame(10.5, $s['hours']);
        $this->assertSame(4.0, $s['months'][2]);
        $this->assertSame(6.5, $s['months'][7]);
        $this->assertSame(2, $s['missions']);
        $this->assertSame(1, $s['drills']);
        $this->assertSame(8.0, $s['drillHours']);
        $this->assertSame(['BLS'], $s['courses']);
    }

    public function testANightIsCountedOnceAndAWeekendOnce(): void
    {
        $s = footprintSummarise([
            self::row(['mission_id' => 1, 'start_time' => '2001-03-09 23:00:00']), // Friday night
            self::row(['mission_id' => 2, 'start_time' => '2001-03-10 03:00:00']), // same night, now Saturday
            self::row(['mission_id' => 3, 'start_time' => '2001-03-11 10:00:00']), // Sunday of that weekend
            self::row(['mission_id' => 4, 'start_time' => '2001-03-07 21:00:00']), // not yet night
        ]);

        $this->assertSame(1, $s['nights']);
        $this->assertSame(1, $s['weekends']);
    }

    public function testTheThreeCommonestKindsAndTheRest(): void
    {
        $rows = [];
        $mission = 0;
        foreach (['Α' => 4, 'Β' => 3, 'Γ' => 2, 'Δ' => 1, 'Ε' => 1] as $type => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = self::row(['mission_id' => ++$mission, 'type_name' => $type]);
            }
        }

        $this->assertSame([['Α', 4], ['Β', 3], ['Γ', 2], ['Λοιπές', 2]], footprintSummarise($rows)['kinds']);
    }

    public function testMapPointsOutsideCreteAreDropped(): void
    {
        $s = footprintSummarise([
            self::row(['mission_id' => 1, 'latitude' => '35.33870000', 'longitude' => '25.14420000']),
            self::row(['mission_id' => 2, 'latitude' => '37.98380000', 'longitude' => '23.72750000']),
        ]);

        $this->assertSame([[25.1442, 35.3387]], $s['points']);
    }

    public function testOnlyRescuersGetTheVideo(): void
    {
        $rescuer = ['id' => 5, 'is_active' => 1, 'volunteer_type' => VTYPE_RESCUER, 'is_external' => 0, 'is_mission_visitor' => 0];

        $this->assertTrue(footprintEligible($rescuer));
        $this->assertFalse(footprintEligible(['volunteer_type' => VTYPE_TRAINEE] + $rescuer));
        $this->assertFalse(footprintEligible(['is_external' => 1] + $rescuer));
        $this->assertFalse(footprintEligible(['is_mission_visitor' => 1] + $rescuer));
        $this->assertFalse(footprintEligible(['is_active' => 0] + $rescuer));
        $this->assertFalse(footprintEligible(null));
    }

    public function testPersonalNumbersComeFromTheYearsAttendedShifts(): void
    {
        $me = $this->user();
        $this->attend($me, self::YEAR . '-05-05 10:00:00', 5);
        $this->attend($me, self::YEAR . '-06-10 10:00:00', 3, true);
        $this->attend($me, (self::YEAR - 1) . '-12-31 10:00:00', 7);
        $type = (int) dbInsert("INSERT INTO certificate_types (name) VALUES (?)", ['FP ' . uniqid()]);
        dbInsert('INSERT INTO volunteer_certificates (user_id, certificate_type_id, issue_date) VALUES (?, ?, ?)', [$me, $type, self::YEAR . '-02-02']);

        $mine = footprintPersonal($me, self::YEAR);

        $this->assertSame(5.0, $mine['hours']);
        $this->assertSame(1, $mine['missions']);
        $this->assertSame(1, $mine['drills']);
        $this->assertSame(1, $mine['certs']);
    }

    public function testGpsTracksAreTheirOwnAndInsideTheMap(): void
    {
        $me = $this->user();
        $shift = $this->attend($me, self::YEAR . '-05-05 10:00:00', 5);
        foreach ([[35.33, 25.14], [35.34, 25.15], [0.0, 0.0]] as $i => $p) {
            dbInsert('INSERT INTO volunteer_pings (user_id, shift_id, lat, lng, created_at) VALUES (?, ?, ?, ?, ?)',
                [$me, $shift, $p[0], $p[1], self::YEAR . '-05-05 10:0' . $i . ':00']);
        }

        $this->assertSame([[[25.14, 35.33], [25.15, 35.34]]], footprintPersonal($me, self::YEAR)['tracks']);
    }

    public function testTeamTotalsLeaveOutExternalGuests(): void
    {
        $this->attend($this->user('Α'), self::YEAR . '-05-05 10:00:00', 5);
        $this->attend($this->user('Β', ['volunteer_type' => VTYPE_TRAINEE]), self::YEAR . '-05-06 10:00:00', 2);
        $this->attend($this->user('Γ', ['is_external' => 1]), self::YEAR . '-05-07 10:00:00', 9);

        $team = footprintTeam(self::YEAR);

        $this->assertSame(7.0, $team['hours']);
        $this->assertSame(2, $team['people']);
        $this->assertSame(2, $team['missions']);
    }

    public function testThePopupAsksOncePerLoginAndThreeTimesAtMost(): void
    {
        $me = $this->user();
        $session = [];
        $this->assertTrue(footprintClaimPopup($me, self::YEAR, $session));
        $this->assertFalse(footprintClaimPopup($me, self::YEAR, $session), 'same login');

        $logins = [];
        for ($i = 0; $i < 3; $i++) {
            $fresh = [];
            $logins[] = footprintClaimPopup($me, self::YEAR, $fresh);
        }

        $this->assertSame([true, true, false], $logins);
    }

    public function testAWatchedVideoStopsAsking(): void
    {
        $me = $this->user();
        footprintMarkWatched($me, self::YEAR);
        $session = [];

        $this->assertFalse(footprintClaimPopup($me, self::YEAR, $session));
    }

    public function testASharedCopyHasNoTracksAndOnlyRoughPlaces(): void
    {
        $data = ['year' => 2001, 'name' => 'Μαρία', 'org' => 'Ομάδα', 'team' => [],
                 'me' => ['points' => [[25.1442, 35.3387]], 'tracks' => [[[25.14, 35.33], [25.15, 35.34]]]]];

        $public = footprintPublicSnapshot($data);

        $this->assertSame([], $public['me']['tracks']);
        $this->assertSame([[25.1, 35.3]], $public['me']['points']);
    }

    public function testALinkKeepsItsAddressUntilItIsDeleted(): void
    {
        $me = $this->user();
        $first = footprintShareSave($me, self::YEAR, ['name' => 'Α'], null);
        $again = footprintShareSave($me, self::YEAR, ['name' => 'Β'], "\xFF\xD8binary\x00\xFF");

        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $first);
        $this->assertSame($first, $again);
        $share = footprintShareFind($first, true, self::at('2001-12-20'));
        $this->assertSame('Β', $share['data']['name']);
        $this->assertSame("\xFF\xD8binary\x00\xFF", $share['image']);

        footprintShareDelete($me, self::YEAR);

        $this->assertNull(footprintShareFind($first, true, self::at('2001-12-20')));
        $this->assertNotSame($first, footprintShareSave($me, self::YEAR, ['name' => 'Γ'], null));
    }

    public function testALinkDiesWithSharingSwitchedOffOrItsOwnerDeactivated(): void
    {
        $me = $this->user();
        $token = footprintShareSave($me, self::YEAR, ['name' => 'Α'], null);

        $this->assertNotNull(footprintShareFind($token, true, self::at('2001-12-20')));
        $this->assertNull(footprintShareFind($token, false, self::at('2001-12-20')), 'an admin switched sharing off');
        $this->assertNull(footprintShareFind("' OR 1=1 --", true, self::at('2001-12-20')));

        dbExecute('UPDATE users SET is_active = 0 WHERE id = ?', [$me]);
        $this->assertNull(footprintShareFind($token, true, self::at('2001-12-20')));
    }

    public function testTheVideoIsAboutTheYearWhoseHolidaysTheseAre(): void
    {
        foreach (['2026-12-01' => 2026, '2027-01-07' => 2026, '2027-01-08' => 2026, '2027-12-15' => 2027] as $day => $year) {
            $this->assertSame($year, footprintYear(self::at($day)), $day);
        }
    }

    public function testTheVideoLeavesAfterJanuarySeventhAndReturnsInDecember(): void
    {
        $this->assertTrue(footprintOnAir(true, self::at('2026-12-01 00:00')));
        $this->assertTrue(footprintOnAir(true, self::at('2027-01-07 23:59')));
        $this->assertFalse(footprintOnAir(true, self::at('2027-01-08 00:00')));
        $this->assertTrue(footprintOnAir(true, self::at('2027-12-01 00:00')));
        $this->assertFalse(footprintOnAir(false, self::at('2026-12-23')), 'the admin has it switched off');
    }

    public function testASharedLinkClosesWithItsSeason(): void
    {
        $token = footprintShareSave($this->user(), self::YEAR, ['name' => 'Α'], null);

        $this->assertNotNull(footprintShareFind($token, true, self::at('2002-01-07 23:59')));
        $this->assertNull(footprintShareFind($token, true, self::at('2002-01-08 00:00')));
        $this->assertNull(footprintShareFind($token, true, self::at('2002-12-10')), 'last year does not come back');
    }

    public function testOnlyACardSizedJpegIsAccepted(): void
    {
        $url = static function (int $w, int $h): string {
            $im = imagecreatetruecolor($w, $h);
            ob_start();
            imagejpeg($im);
            return 'data:image/jpeg;base64,' . base64_encode((string) ob_get_clean());
        };

        $this->assertNotNull(footprintCleanImage($url(1200, 630)));
        $this->assertNull(footprintCleanImage($url(100, 100)));
        $this->assertNull(footprintCleanImage('data:image/jpeg;base64,' . base64_encode('<?php echo 1;')));
        $this->assertNull(footprintCleanImage('data:image/svg+xml;base64,AAAA'));
    }
}
