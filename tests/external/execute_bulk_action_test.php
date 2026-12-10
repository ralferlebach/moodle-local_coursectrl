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
 * Tests for the execute_bulk_action external function.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\external;

use core_external\external_api;
use local_coursectrl\local\persistent\batch;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/cross_course_test_trait.php');


#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\external\execute_bulk_action::class)]
/**
 * Integration tests for execute_bulk_action including capability
 * enforcement, DB mutation verification and result structure validation.
 *
 * @runTestsInSeparateProcesses
 * @covers \local_coursectrl\external\execute_bulk_action
 */
final class execute_bulk_action_test extends \advanced_testcase {
    use cross_course_test_trait;


    /** @var int Reference timestamp. */
    private const BASE_TIME = 1700000000;

    /** @var int One-day delta in seconds. */
    private const ONE_DAY = 86400;

    /**
     * An editing teacher must be able to execute and get a valid result.
     */
    public function test_execute_returns_batch_for_teacher(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $assign = $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_instance([
            'course'  => $course->id,
            'name'    => 'A1',
            'duedate' => self::BASE_TIME,
        ]);

        $this->setUser($teacher);
        $result = execute_bulk_action::execute(
            (int)$course->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY]),
            [(int)$assign->cmid]
        );
        $result = external_api::clean_returnvalue(execute_bulk_action::execute_returns(), $result);

        $this->assertGreaterThan(0, $result['batchid']);
        $this->assertSame('executed', $result['status']);
        $this->assertSame(1, $result['summary']['total']);
        $this->assertSame(1, $result['summary']['success']);
        $this->assertSame(0, $result['summary']['error']);
    }

    /**
     * The DB must reflect the shifted dates after a successful execute call.
     */
    public function test_execute_mutates_db_state(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $assign = $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_instance([
            'course'  => $course->id,
            'duedate' => self::BASE_TIME,
        ]);

        $this->setUser($teacher);
        execute_bulk_action::execute(
            (int)$course->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY]),
            [(int)$assign->cmid]
        );

        $record = $DB->get_record('assign', ['id' => $assign->id]);
        $this->assertSame(self::BASE_TIME + self::ONE_DAY, (int)$record->duedate);
    }

    /**
     * An enrolled student without the bulkaction cap must be rejected.
     */
    public function test_execute_rejects_student(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');

        $this->setUser($student);
        $this->expectException(\core\exception\required_capability_exception::class);
        execute_bulk_action::execute(
            (int)$course->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY]),
            []
        );
    }

    /**
     * A non-enrolled user must be rejected by validate_context.
     */
    public function test_execute_rejects_unenrolled_user(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $user = $this->getDataGenerator()->create_user();

        $this->setUser($user);
        $this->expectException(\core\exception\require_login_exception::class);
        execute_bulk_action::execute(
            (int)$course->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY]),
            []
        );
    }

    /**
     * The batch row persisted by execute must be reloadable by id.
     */
    public function test_batch_row_is_persisted(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_instance([
            'course'    => $course->id,
            'timeopen'  => self::BASE_TIME,
            'timeclose' => self::BASE_TIME + self::ONE_DAY,
        ]);

        $this->setUser($teacher);
        $result = execute_bulk_action::execute(
            (int)$course->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY]),
            []
        );
        $result = external_api::clean_returnvalue(execute_bulk_action::execute_returns(), $result);

        $batchrow = new batch($result['batchid']);
        $this->assertSame((int)$course->id, $batchrow->get('courseid'));
        $this->assertSame('shift_dates', $batchrow->get('action'));
        $this->assertSame((int)$teacher->id, $batchrow->get('userid'));
    }

    /**
     * execute_bulk_action must reject a CMID that belongs to a different course.
     */
    public function test_execute_rejects_cmid_from_foreign_course(): void {
        $this->resetAfterTest();

        ['course1' => $course1, 'teacher' => $teacher, 'assign2' => $assign2] =
            $this->setup_cross_course_teacher_assign(self::BASE_TIME);

        $this->setUser($teacher);
        $this->expectException(\moodle_exception::class);
        execute_bulk_action::execute(
            (int) $course1->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY]),
            [(int) $assign2->cmid]
        );
    }

    /**
     * Invalid deltas sent through the AJAX entry point are refused before anything is written (#43, AK4/DoD5/DoD6).
     *
     * @dataProvider invalid_ajax_delta_provider
     * @param mixed $delta Delta as the client sends it.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid_ajax_delta_provider')]
    public function test_invalid_delta_via_ajax_writes_nothing($delta): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $assign = $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_instance([
            'course' => $course->id, 'name' => 'A1', 'duedate' => self::BASE_TIME,
        ]);
        $this->setUser($teacher);
        try {
            execute_bulk_action::execute((int) $course->id, 'shift_dates', json_encode(['delta' => $delta]), [(int) $assign->cmid]);
            $this->fail('An invalid delta must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame('invalid_delta', $e->errorcode);
        }
        $this->assertSame(self::BASE_TIME, (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
        $this->assertSame(0, $DB->count_records('local_coursectrl_batch', ['courseid' => $course->id]));
        $this->assertSame(0, $DB->count_records('local_coursectrl_snapshot'));
    }

    /**
     * Deltas the AJAX client could send that must be refused.
     *
     * @return array
     */
    public static function invalid_ajax_delta_provider(): array {
        return [
            'exponent' => ['1e200'],
            'fraction string' => ['1.5'],
            'fraction' => [1.5],
            'above maximum' => [\local_coursectrl\local\shift\shift_plan::MAX_DELTA + 1],
            'below minimum' => [-\local_coursectrl\local\shift\shift_plan::MAX_DELTA - 1],
            'missing' => [null],
        ];
    }

    /**
     * The extreme allowed delta passes validation; a duplicated CMID is processed once (#43, DoD5/DoD7).
     */
    public function test_limit_delta_and_duplicate_cmids(): void {
        global $DB;
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $assign = $this->getDataGenerator()->get_plugin_generator('mod_assign')->create_instance([
            'course' => $course->id, 'name' => 'A1', 'duedate' => self::BASE_TIME,
        ]);
        $this->setUser($teacher);
        $cmid = (int) $assign->cmid;
        $result = execute_bulk_action::execute(
            (int) $course->id,
            'shift_dates',
            json_encode(['delta' => self::ONE_DAY, 'shiftmode' => 'seconds']),
            [$cmid, $cmid, $cmid]
        );
        $result = external_api::clean_returnvalue(execute_bulk_action::execute_returns(), $result);
        $this->assertSame(1, $result['summary']['total']);
        $this->assertSame(self::BASE_TIME + self::ONE_DAY, (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));

        // The largest allowed shift is accepted by the validation; the resulting date beyond the
        // supported range is then refused per item without a write.
        $max = \local_coursectrl\local\shift\shift_plan::MAX_DELTA;
        $result = execute_bulk_action::execute(
            (int) $course->id,
            'shift_dates',
            json_encode(['delta' => $max, 'shiftmode' => 'seconds']),
            [$cmid]
        );
        $result = external_api::clean_returnvalue(execute_bulk_action::execute_returns(), $result);
        $this->assertSame(1, $result['summary']['total']);
        $expected = self::BASE_TIME + self::ONE_DAY + $max;
        $actual = (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]);
        if (\local_coursectrl\local\shift\shift_plan::in_range($expected)) {
            $this->assertSame($expected, $actual);
        } else {
            $this->assertSame(self::BASE_TIME + self::ONE_DAY, $actual);
            $this->assertSame(0, $result['summary']['success']);
        }
    }
}
