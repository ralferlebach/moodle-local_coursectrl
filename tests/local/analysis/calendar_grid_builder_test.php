<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tests for calendar_grid_builder.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\analysis;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\analysis\calendar_grid_builder::class)]
/**
 * Unit tests for calendar_grid_builder::build().
 *
 * @covers \local_coursectrl\local\analysis\calendar_grid_builder
 */
final class calendar_grid_builder_test extends \advanced_testcase {
    /**
     * Build a sample entry for testing.
     *
     * @param int    $ts      Timestamp.
     * @param int    $cmid    Course module id.
     * @param string $name    Activity name.
     * @return array
     */
    private function entry(int $ts, int $cmid = 100, string $name = 'Task'): array {
        return [
            'cmid' => $cmid,
            'name' => $name,
            'modname' => 'assign',
            'component' => 'mod_assign',
            'field' => 'duedate',
            'fieldlabel' => 'duedate',
            'timestamp' => $ts,
            'source' => 'adapter',
        ];
    }

    /**
     * A course over 3 months must produce 3 month blocks.
     * @return void
     */
    public function test_month_count(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $start = strtotime('2026-04-01');
        $end = strtotime('2026-06-15');

        $months = $builder->build($start, $end, [], $start);

        $this->assertCount(3, $months);
        $this->assertSame(2026, $months[0]['year']);
        $this->assertSame(4, $months[0]['month']);
        $this->assertSame(6, $months[2]['month']);
    }

    /**
     * No end date with no entries — calendar covers at least now + 3 months.
     * @return void
     */
    public function test_default_end_date_no_entries(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $now   = strtotime('2026-04-01');

        // No entries: must show at least April + 3 months ahead.
        $months = $builder->build($now, null, [], $now);

        $this->assertGreaterThanOrEqual(4, count($months));
    }

    /**
     * No end date with a late entry — calendar reaches end of month+2 of that entry.
     * @return void
     */
    public function test_default_end_date_with_late_entry(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $now   = strtotime('2026-01-01');

        // Entry in April 2026 — calendar must reach at least end of June 2026.
        $entry = [
            'timestamp'  => strtotime('2026-04-15'),
            'cmid'       => 1,
            'name'       => 'Test',
            'modname'    => 'assign',
            'fieldlabel' => 'Due date',
        ];
        $months = $builder->build($now, null, [$entry], $now);

        $last    = end($months);
        $lastkey = $last['monthkey'];
        $this->assertGreaterThanOrEqual(
            '2026-06',
            $lastkey,
            'Calendar must reach at least June 2026 when last entry is April 2026.'
        );
    }

    /**
     * Days with entries must be marked with count and entry list.
     * @return void
     */
    public function test_day_with_entries(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $start = strtotime('2026-04-01');
        $end = strtotime('2026-04-30');
        $entryts = strtotime('2026-04-15 14:00');

        $months = $builder->build($start, $end, [$this->entry($entryts)], $start);

        $this->assertCount(1, $months);
        $april = $months[0];

        // Find the cell for day 15.
        $targetday = null;
        foreach ($april['weeks'] as $week) {
            foreach ($week['days'] as $cell) {
                if ($cell['inmonth'] && $cell['day'] === 15) {
                    $targetday = $cell;
                    break 2;
                }
            }
        }

        $this->assertNotNull($targetday);
        $this->assertSame(1, $targetday['count']);
        $this->assertTrue($targetday['hasentries']);
        $this->assertCount(1, $targetday['entries']);
    }

    /**
     * Each week row must contain exactly 7 cells.
     * @return void
     */
    public function test_week_has_seven_cells(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $start = strtotime('2026-04-01');
        $end = strtotime('2026-04-30');

        $months = $builder->build($start, $end, [], $start);

        foreach ($months[0]['weeks'] as $week) {
            $this->assertCount(7, $week['days']);
        }
    }

    /**
     * Padding cells before/after the month must be inmonth=false.
     * @return void
     */
    public function test_padding_cells(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        // April 2026: 1st is a Wednesday (ISO dow 3), so 2 leading pad cells.
        $start = strtotime('2026-04-01');
        $end = strtotime('2026-04-30');

        $months = $builder->build($start, $end, [], $start);

        $firstweek = $months[0]['weeks'][0];
        $this->assertFalse($firstweek['days'][0]['inmonth']);
        $this->assertFalse($firstweek['days'][1]['inmonth']);
        $this->assertTrue($firstweek['days'][2]['inmonth']);
        $this->assertSame(1, $firstweek['days'][2]['day']);
    }

    /**
     * Past days must be marked ispast=true.
     * @return void
     */
    public function test_past_flag(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $start = strtotime('2026-04-01');
        $end = strtotime('2026-04-30');
        // Simulated "now" is in the middle of the month.
        $now = strtotime('2026-04-20');

        $months = $builder->build($start, $end, [], $now);

        // Day 10 must be past, day 25 must be future.
        foreach ($months[0]['weeks'] as $week) {
            foreach ($week['days'] as $cell) {
                if ($cell['inmonth'] && $cell['day'] === 10) {
                    $this->assertTrue($cell['ispast']);
                }
                if ($cell['inmonth'] && $cell['day'] === 25) {
                    $this->assertFalse($cell['ispast']);
                }
            }
        }
    }

    /**
     * Today flag must be set correctly.
     * @return void
     */
    public function test_today_flag(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $start = strtotime('2026-04-01');
        $end = strtotime('2026-04-30');
        $now = strtotime('2026-04-15 12:00');

        $months = $builder->build($start, $end, [], $now);

        foreach ($months[0]['weeks'] as $week) {
            foreach ($week['days'] as $cell) {
                if ($cell['inmonth'] && $cell['day'] === 15) {
                    $this->assertTrue($cell['istoday']);
                }
            }
        }
    }

    /**
     * Zero startdate must fall back to "now" for the first month.
     * @return void
     */
    public function test_zero_startdate_fallback(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $now = strtotime('2026-04-15');

        $months = $builder->build(0, null, [], $now);

        $this->assertNotEmpty($months);
        $this->assertSame(2026, $months[0]['year']);
        $this->assertSame(4, $months[0]['month']);
    }

    /**
     * A course running for a century is cut to MAX_MONTHS around today (Local #75).
     */
    public function test_long_course_is_bounded_around_today(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $now = strtotime('2026-12-09 12:00');

        $months = $builder->build(strtotime('2000-01-01'), strtotime('2100-12-31'), [$this->entry($now)], $now);

        $this->assertCount(calendar_grid_builder::MAX_MONTHS, $months);
        $this->assertTrue($builder->was_truncated());
        $keys = array_column($months, 'monthkey');
        $this->assertContains('2026-12', $keys);
        $this->assertSame('2026-09', $keys[0]);
    }

    /**
     * A far-future date without course end does not explode the range either.
     */
    public function test_far_future_entry_is_bounded(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $now = strtotime('2026-12-09');

        $months = $builder->build($now, null, [$this->entry(strtotime('2199-05-01'))], $now);

        $this->assertCount(calendar_grid_builder::MAX_MONTHS, $months);
        $this->assertTrue($builder->was_truncated());
        $this->assertSame('2026-12', $months[0]['monthkey']);
    }

    /**
     * A course entirely in the past shows its last MAX_MONTHS months.
     */
    public function test_long_past_course_shows_its_end(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();

        $months = $builder->build(strtotime('1990-01-01'), strtotime('2000-06-30'), [], strtotime('2026-12-09'));

        $this->assertCount(calendar_grid_builder::MAX_MONTHS, $months);
        $this->assertSame('2000-06', end($months)['monthkey']);
    }

    /**
     * Ranges within the limit are not cut, and the flag resets between builds.
     */
    public function test_range_at_limit_is_not_truncated(): void {
        $this->resetAfterTest();
        $builder = new calendar_grid_builder();
        $start = strtotime('2026-01-01');
        $builder->build(strtotime('2000-01-01'), strtotime('2100-01-01'), [], $start);
        $this->assertTrue($builder->was_truncated());

        $months = $builder->build($start, strtotime('2027-12-31'), [], $start);

        $this->assertCount(calendar_grid_builder::MAX_MONTHS, $months);
        $this->assertFalse($builder->was_truncated());
    }

    /**
     * Holidays are only requested for the months shown.
     */
    public function test_holidays_requested_for_shown_months_only(): void {
        $this->resetAfterTest();
        $calman = new class extends \local_coursectrl\manager\calendar_manager {
            /** @var int[] Requested range. */
            public array $range = [];

            /**
             * Record the range.
             *
             * @param int $from Range start.
             * @param int $to Range end.
             * @return array
             */
            public function get_holidays_for_range(int $from, int $to): array {
                $this->range = [$from, $to];
                return [];
            }
        };
        $now = strtotime('2026-12-09');
        (new calendar_grid_builder())->build(strtotime('2000-01-01'), strtotime('2100-01-01'), [], $now, $calman);

        [$from, $to] = $calman->range;
        $this->assertSame('2026-09-01', date('Y-m-d', $from));
        $this->assertSame('2028-08-31', date('Y-m-d', $to));
    }

    /**
     * Edge cases of course periods and settings, all bounded (Local #75, AK5/DoD1).
     *
     * @return array
     */
    public static function edge_case_provider(): array {
        return [
            'course start 1970, end 2100' => ['1970-01-01', '2100-12-31', null, '3', 24],
            'end far in the future, no entries' => ['2026-12-01', '2999-01-01', null, '3', 24],
            'missing end date' => ['2026-01-01', null, null, '3', null],
            'last activity far in the future' => ['2026-12-01', null, '2400-06-01', '3', 24],
            'negative lookahead' => ['2026-12-01', null, null, '-5', null],
            'non-numeric lookahead' => ['2026-12-01', null, null, 'abc', null],
            'huge lookahead' => ['2026-12-01', null, null, '9999', 24],
        ];
    }

    /**
     * Every edge case yields at most MAX_MONTHS months and contains today.
     *
     * @dataProvider edge_case_provider
     * @param string $start Course start.
     * @param string|null $end Course end.
     * @param string|null $entry Date of the last activity.
     * @param string $lookahead Lookahead setting.
     * @param int|null $exact Expected exact count, or null for "at most MAX_MONTHS".
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('edge_case_provider')]
    public function test_edge_cases_are_bounded(
        string $start,
        ?string $end,
        ?string $entry,
        string $lookahead,
        ?int $exact
    ): void {
        $this->resetAfterTest();
        set_config('calendar_lookahead_months', $lookahead, 'local_coursectrl');
        $now = strtotime('2026-12-09 12:00');
        $entries = $entry ? [$this->entry(strtotime($entry))] : [];

        $months = (new calendar_grid_builder())->build(strtotime($start), $end ? strtotime($end) : null, $entries, $now);

        $this->assertLessThanOrEqual(calendar_grid_builder::MAX_MONTHS, count($months));
        $this->assertGreaterThanOrEqual(1, count($months));
        if ($exact !== null) {
            $this->assertCount($exact, $months);
        }
        $this->assertContains('2026-12', array_column($months, 'monthkey'));
    }

    /**
     * Without enabled providers the bounded calendar still builds, with no holiday markers.
     */
    public function test_disabled_providers(): void {
        $this->resetAfterTest();
        $manager = new \local_coursectrl\manager\calendar_manager();
        $reflection = new \ReflectionClass($manager);
        $reflection->getProperty('providers')->setValue($manager, []);
        $reflection->getProperty('discovered')->setValue($manager, true);
        $now = strtotime('2026-12-09');

        $months = (new calendar_grid_builder())->build(strtotime('1970-01-01'), strtotime('2100-01-01'), [], $now, $manager);

        $this->assertCount(calendar_grid_builder::MAX_MONTHS, $months);
        $this->assertSame([], $manager->get_failures());
    }

    /**
     * The calendar uses the days of the viewer, like the lists next to it, not those of the server.
     *
     * @dataProvider timezone_provider
     * @param string $timezone Time zone of the viewer.
     * @param string $day Day on which 2026-11-30 23:30 UTC falls there.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('timezone_provider')]
    public function test_days_of_the_viewer(string $timezone, string $day): void {
        $this->resetAfterTest();
        $this->setTimezone('Europe/Berlin');
        $this->setUser($this->getDataGenerator()->create_user(['timezone' => $timezone]));
        $time = gmmktime(23, 30, 0, 11, 30, 2026);
        $months = (new calendar_grid_builder())->build($time - 10 * DAYSECS, $time + 10 * DAYSECS, [$this->entry($time)], $time);
        $found = [];
        foreach ($months as $month) {
            $this->assertSame(userdate(strtotime($month['monthkey'] . '-15'), '%B %Y'), $month['monthlabel']);
            foreach ($month['weeks'] as $week) {
                $this->assertCount(7, $week['days']);
                foreach ($week['days'] as $cell) {
                    if (!empty($cell['hasentries'])) {
                        $found[] = [$cell['daykey'], $cell['istoday'], $cell['entries'][0]['time']];
                        $this->assertTrue($month['iscurrentmonth']);
                    }
                }
            }
        }
        $this->assertSame([[$day, true, userdate($time, '%H:%M', $timezone)]], $found);
        $this->assertSame(userdate($time, '%Y-%m-%d', 99, false), $day);
    }

    /**
     * Time zones on both sides of the server's.
     *
     * @return array[]
     */
    public static function timezone_provider(): array {
        return ['west' => ['America/Los_Angeles', '2026-11-30'], 'server' => ['99', '2026-12-01'],
            'east' => ['Pacific/Auckland', '2026-12-01']];
    }
}
