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
 * Course-module level dates: preview write set equals execution; stale values are refused (#42).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\local\analysis\date_collector;
use local_coursectrl\local\shift\availability_dates;

#[\PHPUnit\Framework\Attributes\CoversClass(batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(preview_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(availability_dates::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(date_collector::class)]
/**
 * Write-set tests for completionexpected and availability date conditions.
 *
 * @covers \local_coursectrl\manager\batch_manager
 * @covers \local_coursectrl\manager\preview_manager
 * @covers \local_coursectrl\local\shift\availability_dates
 * @covers \local_coursectrl\local\analysis\date_collector
 */
final class cm_level_write_set_test extends \advanced_testcase {
    /** @var int Base timestamp. */
    private const BASE = 1893456000;

    /**
     * A page with completionexpected and three availability dates; the first condition has no date.
     *
     * @return array [courseid, cmid]
     */
    private function page(): array {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $availability = json_encode(['op' => '&', 'showc' => [true, true, true, true], 'c' => [
            ['type' => 'date', 'd' => '>=', 't' => 0],
            ['type' => 'date', 'd' => '>=', 't' => self::BASE],
            ['op' => '|', 'c' => [['type' => 'date', 'd' => '<', 't' => self::BASE + 10 * DAYSECS]]],
            ['type' => 'date', 'd' => '<', 't' => self::BASE + 20 * DAYSECS],
        ]]);
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id,
            'completion' => COMPLETION_TRACKING_MANUAL, 'completionexpected' => self::BASE + 5 * DAYSECS,
            'availability' => $availability]);
        return [(int) $course->id, (int) $page->cmid];
    }

    /**
     * Targets for every course-module level date of a course module, as the timeline sends them.
     *
     * @param int $courseid Course id.
     * @param int $cmid Course module id.
     * @return array
     */
    private function targets(int $courseid, int $cmid): array {
        $snapshot = (new \local_coursectrl\local\inventory\inventory_service())->build_for_course($courseid);
        $targets = [];
        foreach ((new date_collector())->collect($snapshot->cms) as $entry) {
            if ((int) $entry['cmid'] === $cmid && in_array($entry['source'], ['cm', 'availability'], true)) {
                $targets[] = ['cmid' => $cmid, 'source' => $entry['source'], 'field' => $entry['field'],
                    'timestamp' => (int) $entry['timestamp']];
            }
        }
        return $targets;
    }

    /**
     * Current course-module level dates.
     *
     * @param int $cmid Course module id.
     * @return array<string, int>
     */
    private function current(int $cmid): array {
        global $DB;
        $cm = $DB->get_record('course_modules', ['id' => $cmid], 'completionexpected, availability', MUST_EXIST);
        return ['completionexpected' => (int) $cm->completionexpected] + availability_dates::list($cm->availability);
    }

    /**
     * Collector, preview and execution use the same keys; the executed values equal the preview.
     */
    public function test_preview_write_set_equals_execution(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$courseid, $cmid] = $this->page();
        $targets = $this->targets($courseid, $cmid);
        $this->assertEqualsCanonicalizing(['completionexpected', 'availability_from_0', 'availability_until_1',
            'availability_until_2'], array_column($targets, 'field'));

        $preview = (new preview_manager())->build(
            $courseid,
            'shift_dates',
            ['delta' => 2 * DAYSECS, 'targets' => $targets],
            [$cmid]
        );
        $planned = [];
        $expected = [];
        foreach ($preview['changes'] as $change) {
            foreach ($change->get_fields() as $field => $fd) {
                $planned[$field] = $fd['new'];
                $expected[$cmid][$field] = $fd['old'];
            }
        }
        $this->assertEqualsCanonicalizing(array_column($targets, 'field'), array_keys($planned));

        (new batch_manager())->execute(
            $courseid,
            'shift_dates',
            $preview['payload'] + ['expected' => $expected],
            [$cmid],
            2
        );
        $after = $this->current($cmid);
        foreach ($planned as $field => $value) {
            $this->assertSame($value, $after[$field], $field);
        }
    }

    /**
     * A completionexpected or availability change after the preview is refused without any write.
     *
     * @dataProvider stale_provider
     * @param string $change 'completion' or 'availability'.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('stale_provider')]
    public function test_stale_cm_level_values_are_refused(string $change): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$courseid, $cmid] = $this->page();
        $targets = $this->targets($courseid, $cmid);
        $expected = [$cmid => []];
        foreach ($targets as $t) {
            $expected[$cmid][$t['field']] = $t['timestamp'];
        }
        if ($change === 'completion') {
            $DB->set_field('course_modules', 'completionexpected', self::BASE + 6 * DAYSECS, ['id' => $cmid]);
        } else {
            $json = $DB->get_field('course_modules', 'availability', ['id' => $cmid]);
            $DB->set_field(
                'course_modules',
                'availability',
                str_replace((string) (self::BASE + 20 * DAYSECS), (string) (self::BASE + 21 * DAYSECS), $json),
                ['id' => $cmid]
            );
        }
        $before = $this->current($cmid);
        try {
            (new batch_manager())->execute(
                $courseid,
                'shift_dates',
                ['delta' => DAYSECS, 'targets' => $targets, 'expected' => $expected],
                [$cmid],
                2
            );
            $this->fail('outdated preview executed');
        } catch (\moodle_exception $e) {
            $this->assertSame('stale_preview', $e->errorcode);
        }
        $this->assertSame($before, $this->current($cmid));
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch'));
    }

    /**
     * Stale-check cases.
     *
     * @return array
     */
    public static function stale_provider(): array {
        return ['completionexpected changed' => ['completion'], 'availability date changed' => ['availability']];
    }

    /**
     * A malformed preview map, a cmid of another course and an empty target list write nothing.
     */
    public function test_invalid_expected_foreign_cmid_and_empty_targets_write_nothing(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$courseid, $cmid] = $this->page();
        [, $othercmid] = $this->page();
        $before = [$this->current($cmid), $this->current($othercmid)];
        $manager = new batch_manager();
        $attempts = [
            [['delta' => DAYSECS, 'expected' => [$cmid => ['completionexpected' => '1e9']]], [$cmid]],
            [['delta' => DAYSECS, 'expected' => 'x'], [$cmid]],
            [['delta' => DAYSECS], [$othercmid]],
            [['delta' => DAYSECS, 'targets' => [['cmid' => $othercmid, 'source' => 'cm', 'field' => 'completionexpected',
                'timestamp' => 1]]], [$othercmid]],
        ];
        foreach ($attempts as [$payload, $cmids]) {
            try {
                $manager->execute($courseid, 'shift_dates', $payload, $cmids, 2);
                $this->fail('accepted: ' . json_encode($payload));
            } catch (\moodle_exception $e) {
                $this->assertNotEmpty($e->errorcode);
            }
        }
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch'));
        $this->assertSame($before, [$this->current($cmid), $this->current($othercmid)]);
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch_item', ['status' => 'success']));
    }

    /**
     * Property check with fixed seeds: for random deltas, modes and field subsets of an assignment,
     * every previewed value is written exactly and every other field stays untouched (#42 DoD3).
     */
    public function test_random_field_subsets_write_exactly_the_preview(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $fields = ['allowsubmissionsfromdate', 'duedate', 'cutoffdate', 'gradingduedate'];
        mt_srand(4242);
        for ($round = 0; $round < 12; $round++) {
            $course = $this->getDataGenerator()->create_course();
            $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
                'allowsubmissionsfromdate' => self::BASE, 'duedate' => self::BASE + 7 * DAYSECS,
                'cutoffdate' => self::BASE + 14 * DAYSECS, 'gradingduedate' => self::BASE + 21 * DAYSECS]);
            $subset = array_values(array_filter($fields, fn () => mt_rand(0, 1) === 1)) ?: ['duedate'];
            $payload = ['delta' => mt_rand(-30, 30) * HOURSECS * 7, 'fields' => $subset,
                'shiftmode' => mt_rand(0, 1) ? 'calendar' : 'seconds', 'timezone' => 'Europe/Berlin'];
            $cmid = (int) $assign->cmid;
            $before = (array) $DB->get_record('assign', ['id' => $assign->id], implode(',', $fields));

            $preview = (new preview_manager())->build((int) $course->id, 'shift_dates', $payload, [$cmid]);
            $planned = [];
            foreach ($preview['changes'] as $change) {
                foreach ($change->get_fields() as $field => $fd) {
                    if (!empty($fd['shifted']) && $fd['new'] !== $fd['old']) {
                        $planned[$field] = $fd['new'];
                    }
                }
            }
            try {
                (new batch_manager())->execute((int) $course->id, 'shift_dates', $preview['payload'], [$cmid], 2);
                $this->assertSame([], $preview['errors'], "round $round");
            } catch (\moodle_exception $e) {
                // The preview announced the invalid order; nothing is written.
                $this->assertSame(['date_order_violation'], array_column($preview['errors'], 'code'), "round $round");
                $this->assertSame([], $planned);
            }
            $after = (array) $DB->get_record('assign', ['id' => $assign->id], implode(',', $fields));

            foreach ($fields as $field) {
                $this->assertSame(
                    $planned[$field] ?? (int) $before[$field],
                    (int) $after[$field],
                    "round $round, field $field, payload " . json_encode($payload)
                );
            }
            $this->assertEmpty(array_diff(array_keys($planned), $subset), "round $round wrote outside the field list");
        }
    }
}
