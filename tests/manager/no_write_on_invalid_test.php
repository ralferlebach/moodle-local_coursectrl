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
 * A fully invalid action must not write anything (Local #43 B2.2, B1.4).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\manager;

use local_coursectrl\external\apply_text_changes;
use local_coursectrl\external\execute_bulk_action;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\manager\batch_manager::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\external\apply_text_changes::class)]
/**
 * Invalid raw input and fully invalid actions leave no batch, event or data change behind.
 *
 * @covers \local_coursectrl\manager\batch_manager
 * @covers \local_coursectrl\external\apply_text_changes
 */
final class no_write_on_invalid_test extends \advanced_testcase {
    /** @var int Reference due date. */
    private const DUE = 1800000000;

    /**
     * Course with one assign and its cmid.
     *
     * @return array [courseid, cmid, instanceid]
     */
    private function setup_course(): array {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $assign = $this->getDataGenerator()->create_module('assign', ['course' => $course->id, 'duedate' => self::DUE]);
        return [(int) $course->id, (int) $assign->cmid, (int) $assign->id];
    }

    /**
     * Assert that nothing was written: no batch rows, no CourseCtrl events, unchanged due date.
     *
     * @param \phpunit_event_sink $sink Event sink started before the call.
     * @param int $instanceid Assign instance id.
     */
    private function assert_no_write(\phpunit_event_sink $sink, int $instanceid): void {
        global $DB;
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch'));
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch_item'));
        $events = array_filter($sink->get_events(), fn ($e) => $e->component === 'local_coursectrl');
        $this->assertSame([], array_values($events));
        $this->assertSame(self::DUE, (int) $DB->get_field('assign', 'duedate', ['id' => $instanceid]));
    }

    /**
     * Invalid payloads through the manager.
     *
     * @return array
     */
    public static function invalid_payload_provider(): array {
        return [
            'exponent delta' => [['delta' => '1e2']],
            'fraction delta' => [['delta' => '1.5']],
            'padded delta' => [['delta' => ' 86400']],
            'unknown field only' => [['delta' => 86400, 'fields' => ['nosuchfield']]],
            'empty field list' => [['delta' => 86400, 'fields' => []]],
            'unknown shift mode' => [['delta' => 86400, 'shiftmode' => 'weeks']],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_payload_provider')]
    /**
     * batch_manager refuses before writing.
     *
     * @dataProvider invalid_payload_provider
     * @param array $payload Invalid payload.
     */
    public function test_manager_refuses_without_write(array $payload): void {
        [$courseid, $cmid, $instanceid] = $this->setup_course();
        $sink = $this->redirectEvents();
        try {
            (new batch_manager())->execute($courseid, 'shift_dates', $payload, [$cmid], 2);
            $this->fail('invalid payload accepted');
        } catch (\moodle_exception $e) {
            $this->assertContains($e->errorcode, ['invalid_delta', 'error_nothing_executable', 'invalid_shiftmode']);
        }
        $this->assert_no_write($sink, $instanceid);
    }

    /**
     * An action no adapter supports leaves no trace.
     */
    public function test_unsupported_action_without_write(): void {
        [$courseid, $cmid, $instanceid] = $this->setup_course();
        $sink = $this->redirectEvents();
        try {
            (new batch_manager())->execute($courseid, 'set_visibility', ['visible' => 0], [$cmid], 2);
            $this->fail('unsupported action accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_nothing_executable', $e->errorcode);
        }
        $this->assert_no_write($sink, $instanceid);
    }

    /**
     * The AJAX execute path refuses a non-integer raw delta inside the JSON payload.
     */
    public function test_ajax_execute_refuses_raw_exponent(): void {
        [$courseid, $cmid, $instanceid] = $this->setup_course();
        $sink = $this->redirectEvents();
        $this->expectException(\moodle_exception::class);
        try {
            execute_bulk_action::execute($courseid, 'shift_dates', '{"delta":"1e2"}', [$cmid]);
        } finally {
            $this->assert_no_write($sink, $instanceid);
        }
    }

    /**
     * apply_text_changes refuses deltas that the loose PARAM_INT check would accept.
     *
     * @return array
     */
    public static function text_delta_provider(): array {
        return ['exponent' => ['1e2'], 'fraction' => ['1.5'], 'padded' => [' 60'], 'newline' => ["60\n"]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('text_delta_provider')]
    /**
     * apply_text_changes validates the raw delta before doing anything.
     *
     * @dataProvider text_delta_provider
     * @param string $delta Raw delta.
     */
    public function test_text_changes_refuse_raw_delta(string $delta): void {
        [$courseid, , $instanceid] = $this->setup_course();
        $sink = $this->redirectEvents();
        $this->expectException(\invalid_parameter_exception::class);
        try {
            apply_text_changes::execute($courseid, [], $delta);
        } finally {
            $this->assert_no_write($sink, $instanceid);
        }
    }
}
