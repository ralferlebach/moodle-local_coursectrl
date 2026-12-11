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
 * Restore status contract of the real adapter implementation (Local #41, DoD1).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

#[\PHPUnit\Framework\Attributes\CoversClass(\coursectrlmod_assign\adapter::class)]
/**
 * shift_dates_executor::restore_state() with the assignment adapter.
 *
 * Every failure is reported with status "failed" and its code, never as restored, and
 * nothing is written.
 *
 * @covers \coursectrlmod_assign\adapter
 */
final class shift_dates_executor_restore_test extends \advanced_testcase {
    /**
     * An assignment with a due date.
     *
     * @return \stdClass Module record with cmid and id.
     */
    private function assignment(): \stdClass {
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        return $this->getDataGenerator()->create_module('assign', ['course' => $course->id,
            'duedate' => mktime(12, 0, 0, 6, 1, 2026)]);
    }

    /**
     * A valid snapshot is restored.
     */
    public function test_restores_valid_snapshot(): void {
        global $DB;
        $assign = $this->assignment();
        $old = mktime(12, 0, 0, 5, 1, 2026);

        $result = (new \coursectrlmod_assign\adapter())->restore_state(['component' => 'mod_assign',
            'cmid' => (int) $assign->cmid, 'instanceid' => (int) $assign->id, 'fields' => ['duedate' => $old]]);

        $this->assertSame(restore_result::RESTORED, $result['status']);
        $this->assertSame(['duedate' => $old], $result['restored']);
        $this->assertSame($old, (int) $DB->get_field('assign', 'duedate', ['id' => $assign->id]));
    }

    /**
     * Snapshots that must fail, with their code.
     *
     * @return array
     */
    public static function failing_snapshot_provider(): array {
        return [
            'invalid_component' => [['component' => 'mod_quiz'], 'invalid_component'],
            'invalid_snapshot: no fields' => [['component' => 'mod_assign'], 'invalid_snapshot'],
            'invalid_snapshot: fields not a list' => [['component' => 'mod_assign', 'fields' => 'x'], 'invalid_snapshot'],
            'cmid_unresolved' => [['component' => 'mod_assign', 'cmid' => 999999, 'fields' => ['duedate' => 1]],
                'cmid_unresolved'],
            'instance_mismatch' => [['component' => 'mod_assign', 'instanceid' => 999999, 'fields' => ['duedate' => 1]],
                'instance_mismatch'],
            'no_restorable_fields' => [['component' => 'mod_assign', 'fields' => ['name' => 'x', 'grade' => 5]],
                'no_restorable_fields'],
        ];
    }

    /**
     * Malformed or foreign snapshots fail with their code and write nothing.
     *
     * @dataProvider failing_snapshot_provider
     * @param array $state Snapshot (cmid is added when missing and needed).
     * @param string $code Expected code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failing_snapshot_provider')]
    public function test_failures_are_reported(array $state, string $code): void {
        global $DB;
        $assign = $this->assignment();
        if ($code !== 'invalid_snapshot' && !isset($state['cmid'])) {
            $state['cmid'] = (int) $assign->cmid;
        }
        $before = $DB->get_record('assign', ['id' => $assign->id]);

        $result = (new \coursectrlmod_assign\adapter())->restore_state($state);

        $this->assertSame(restore_result::FAILED, $result['status']);
        $this->assertSame($code, $result['code']);
        $this->assertArrayNotHasKey('restored', $result);
        $this->assertEquals($before, $DB->get_record('assign', ['id' => $assign->id]));
    }

    /**
     * A failing database write is reported as db_write_failed, not as an exception.
     */
    public function test_db_write_failure_is_reported(): void {
        $assign = $this->assignment();
        $adapter = new class extends \coursectrlmod_assign\adapter {
            /**
             * A table that does not exist, so the update fails.
             *
             * @return string
             */
            protected function get_table_name(): string {
                return 'local_coursectrl_no_such_table';
            }
        };

        $result = $adapter->restore_state(['component' => 'mod_assign', 'cmid' => (int) $assign->cmid,
            'fields' => ['duedate' => 1]]);

        $this->assertSame(restore_result::FAILED, $result['status']);
        $this->assertSame('db_write_failed', $result['code']);
    }
}
