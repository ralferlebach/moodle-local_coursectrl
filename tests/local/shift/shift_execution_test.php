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
 * Preview and execution of shift_dates write the same set (#42) and reject invalid input (#43).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\shift;

use coursectrlmod_assign\adapter as assign_adapter;
use local_coursectrl\manager\batch_manager;
use local_coursectrl\manager\preview_manager;

#[\PHPUnit\Framework\Attributes\CoversTrait(\local_coursectrl\local\contract\shift_dates_executor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\preview_manager::class)]
/**
 * Integration tests for the shared shift plan.
 *
 * @covers \local_coursectrl\local\contract\shift_dates_executor
 * @covers \local_coursectrl\manager\batch_manager
 * @covers \local_coursectrl\manager\preview_manager
 */
final class shift_execution_test extends \advanced_testcase {
    /** @var int Base timestamp. */
    private const BASE = 1780300800;

    /**
     * Create an assignment with opening, due and cut-off dates.
     *
     * @return array [course, assign record]
     */
    private function assignment(): array {
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', [
            'course' => $course->id,
            'allowsubmissionsfromdate' => self::BASE,
            'duedate' => self::BASE + 7 * DAYSECS,
            'cutoffdate' => self::BASE + 14 * DAYSECS,
            'gradingduedate' => 0,
        ]);
        return [$course, $assign];
    }

    /**
     * Current dates of an assignment.
     *
     * @param int $id Assignment id.
     * @return array
     */
    private function dates(int $id): array {
        global $DB;
        $r = $DB->get_record('assign', ['id' => $id], 'allowsubmissionsfromdate, duedate, cutoffdate', MUST_EXIST);
        return array_map('intval', (array) $r);
    }

    /**
     * Only duedate selected: neither preview nor execution touches cutoffdate.
     */
    public function test_field_selection_is_identical_in_preview_and_execution(): void {
        $this->resetAfterTest();
        [, $assign] = $this->assignment();
        $adapter = new assign_adapter();
        $payload = ['delta' => DAYSECS, 'fields' => ['duedate'], 'shiftmode' => 'seconds'];

        $preview = $adapter->preview_action('shift_dates', $payload, [(int) $assign->cmid]);
        $fields = $preview['items'][0]['fields'];
        $this->assertTrue($fields['duedate']['shifted']);
        $this->assertSame(self::BASE + 8 * DAYSECS, $fields['duedate']['new']);
        $this->assertFalse($fields['cutoffdate']['shifted']);
        $this->assertFalse($fields['allowsubmissionsfromdate']['shifted']);

        $result = $adapter->execute_action('shift_dates', $payload, [(int) $assign->cmid], 2);
        $this->assertSame(['duedate'], $result['items'][0]['changed']);
        $after = $this->dates((int) $assign->id);
        $this->assertSame($fields['duedate']['new'], $after['duedate']);
        $this->assertSame(self::BASE + 14 * DAYSECS, $after['cutoffdate']);
        $this->assertSame(self::BASE, $after['allowsubmissionsfromdate']);
    }

    /**
     * Both fields selected: both move, in preview and execution.
     */
    public function test_two_selected_fields_both_move(): void {
        $this->resetAfterTest();
        [, $assign] = $this->assignment();
        $adapter = new assign_adapter();
        $payload = ['delta' => DAYSECS, 'fields' => ['duedate', 'cutoffdate'], 'shiftmode' => 'seconds'];
        $preview = $adapter->preview_action('shift_dates', $payload, [(int) $assign->cmid]);
        $shifted = array_keys(array_filter($preview['items'][0]['fields'], fn ($f) => $f['shifted']));
        sort($shifted);
        $this->assertSame(['cutoffdate', 'duedate'], $shifted);
        $result = $adapter->execute_action('shift_dates', $payload, [(int) $assign->cmid], 2);
        $changed = $result['items'][0]['changed'];
        sort($changed);
        $this->assertSame($shifted, $changed);
    }

    /**
     * Invalid deltas never reach the database, neither via the adapter nor via the managers.
     *
     * @dataProvider invalid_delta_provider
     * @param mixed $delta Invalid delta.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_delta_provider')]
    public function test_invalid_delta_writes_nothing($delta): void {
        global $DB;
        $this->resetAfterTest();
        [$course, $assign] = $this->assignment();
        $before = $this->dates((int) $assign->id);
        $adapter = new assign_adapter();

        $this->assertFalse($adapter->validate_action('shift_dates', ['delta' => $delta], [(int) $assign->cmid])['valid']);
        $preview = $adapter->preview_action('shift_dates', ['delta' => $delta], [(int) $assign->cmid]);
        $this->assertSame('invalid_delta', $preview['errors'][0]['code']);
        $this->assertSame([], $preview['items']);
        $exec = $adapter->execute_action('shift_dates', ['delta' => $delta], [(int) $assign->cmid], 2);
        $this->assertSame('invalid_delta', $exec['errors'][0]['code']);

        $batches = $DB->count_records('local_coursectrl_batch');
        try {
            (new batch_manager())->execute((int) $course->id, 'shift_dates', ['delta' => $delta], [(int) $assign->cmid], 2);
            $this->fail('batch_manager accepted an invalid delta');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalid_delta', $e->errorcode);
        }
        $preview = (new preview_manager())->build(
            (int) $course->id,
            'shift_dates',
            ['delta' => $delta],
            [(int) $assign->cmid]
        );
        $this->assertSame([], $preview['changes']);
        $this->assertSame('invalid_delta', $preview['errors'][0]['code']);
        $targets = (new preview_manager())->build((int) $course->id, 'shift_dates', ['delta' => $delta,
            'targets' => [['cmid' => (int) $assign->cmid, 'source' => 'cm', 'field' => 'completionexpected',
            'timestamp' => 0]]], []);
        $this->assertSame([], $targets['changes']);
        $this->assertSame('invalid_delta', $targets['errors'][0]['code']);
        $this->assertSame($batches, $DB->count_records('local_coursectrl_batch'), 'No batch row for an invalid delta');
        $this->assertSame($before, $this->dates((int) $assign->id));
    }

    /**
     * Invalid deltas.
     *
     * @return array
     */
    public static function invalid_delta_provider(): array {
        return [
            'exponent' => ['1e200'],
            'float' => [0.5],
            'float string' => ['0.5'],
            'too far' => [shift_plan::MAX_DELTA + 1],
            'too far back' => [-shift_plan::MAX_DELTA - 1],
            'text' => ['tomorrow'],
        ];
    }

    /**
     * A shift that would put the opening after the due date is blocked for that activity.
     */
    public function test_order_violation_is_blocked_in_preview_and_execution(): void {
        $this->resetAfterTest();
        [, $assign] = $this->assignment();
        $adapter = new assign_adapter();
        $payload = ['delta' => 10 * DAYSECS, 'fields' => ['allowsubmissionsfromdate'], 'shiftmode' => 'seconds'];
        $before = $this->dates((int) $assign->id);

        $preview = $adapter->preview_action('shift_dates', $payload, [(int) $assign->cmid]);
        $this->assertSame([], $preview['items']);
        $this->assertSame('date_order_violation', $preview['errors'][0]['code']);

        $exec = $adapter->execute_action('shift_dates', $payload, [(int) $assign->cmid], 2);
        $this->assertSame('failed', $exec['items'][0]['status']);
        $this->assertSame('date_order_violation', $exec['items'][0]['code']);
        $this->assertSame($before, $this->dates((int) $assign->id));
    }

    /**
     * Dates changed after the preview are not overwritten.
     */
    public function test_stale_preview_is_refused(): void {
        global $DB;
        $this->resetAfterTest();
        [, $assign] = $this->assignment();
        $adapter = new assign_adapter();
        $cmid = (int) $assign->cmid;
        $expected = [$cmid => ['duedate' => self::BASE + 7 * DAYSECS]];
        // Someone else moves the due date after the preview.
        $DB->set_field('assign', 'duedate', self::BASE + 9 * DAYSECS, ['id' => $assign->id]);

        $exec = $adapter->execute_action('shift_dates', ['delta' => DAYSECS, 'expected' => $expected], [$cmid], 2);
        $this->assertSame('failed', $exec['items'][0]['status']);
        $this->assertSame('stale_preview', $exec['items'][0]['code']);
        $this->assertSame(self::BASE + 9 * DAYSECS, $this->dates((int) $assign->id)['duedate']);

        // With the current values the shift goes through.
        $fresh = [$cmid => ['duedate' => self::BASE + 9 * DAYSECS]];
        $exec = $adapter->execute_action('shift_dates', ['delta' => DAYSECS, 'expected' => $fresh,
            'shiftmode' => 'seconds'], [$cmid], 2);
        $this->assertSame('ok', $exec['items'][0]['status']);
        $this->assertSame(self::BASE + 10 * DAYSECS, $this->dates((int) $assign->id)['duedate']);
    }

    /**
     * Calendar-day shifts move module dates and completionexpected identically across DST.
     */
    public function test_calendar_days_apply_to_module_and_completion_dates(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $USER->timezone = 'Europe/Berlin';
        $tz = new \DateTimeZone('Europe/Berlin');
        $due = (new \DateTimeImmutable('2026-03-27 09:00', $tz))->getTimestamp();
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => 1]);
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => $due, 'completion' => COMPLETION_TRACKING_MANUAL, 'completionexpected' => $due]);

        (new batch_manager())->execute(
            (int) $course->id,
            'shift_dates',
            ['delta' => 7 * DAYSECS, 'shiftmode' => 'calendar'],
            [(int) $assign->cmid],
            (int) $USER->id
        );

        $newdue = (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]);
        $newexp = (int) $DB->get_field('course_modules', 'completionexpected', ['id' => $assign->cmid]);
        $this->assertSame('2026-04-03 09:00', (new \DateTimeImmutable('@' . $newdue))->setTimezone($tz)->format('Y-m-d H:i'));
        $this->assertSame($newdue, $newexp);
    }

    /**
     * Every registered adapter can describe its fields (the feedback adapter had no field map).
     */
    public function test_every_adapter_has_a_field_map(): void {
        $this->resetAfterTest();
        foreach ((new \local_coursectrl\manager\registry())->get_all() as $component => $adapter) {
            $fields = $adapter->get_supported_fields();
            $this->assertIsArray($fields, $component);
            if (in_array('shift_dates', $adapter->get_supported_actions(), true)) {
                $this->assertNotEmpty($fields, $component . ' supports shift_dates without fields');
            }
        }
    }
}
